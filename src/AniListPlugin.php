<?php

/**
 * AniList Plugin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\AniList;

use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\MediaItem;
use Phlix\Shared\Metadata\MetadataSourceInterface;
use Phlix\Shared\Plugin\ConfigurableInterface;
use Phlix\Shared\Plugin\LifecycleInterface;
use Phlix\Shared\Events\Library\MediaItemAdded;
use Phlix\Shared\Events\Playback\PlaybackStopped;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * AniList metadata provider plugin entry class.
 *
 * Subscribes to MediaItemAdded and PlaybackStopped events to:
 * - Enrich media items with AniList metadata (titles, descriptions, scores, covers)
 * - Sync watchlist status (CURRENT/COMPLETED/PLANNING/PAUSED/DROPPED; the
 *   rarely-used REPEATING status is deliberately not synced) from AniList
 * - Track episode progress on completion
 *
 * Enrichment is never performed inline in the event handler — each new item is
 * pushed onto a bounded in-worker queue drained by a throttled one-shot timer
 * (one item per {@see self::ENRICH_INTERVAL_SEC}, a per-chain FLOOR under the
 * shared per-account budget ledger — every dial first passes through
 * {@see claimBudgetSlot()}, phlix-anilist-011). A failed dial now requeues
 * its head item for a bounded number of retries and only then drops it loudly
 * — the pop-before-work law lost 429-exhausted items with the event fired
 * once and never retried. Progress write-back follows the same law
 * (phlix-anilist-006): a stop event resolves the write locally (repository
 * read only) and enqueues it; the probe+mutation ladder runs on its own
 * throttled drain timer ({@see self::PROGRESS_INTERVAL_SEC}), never inside the
 * request-serving worker. All network I/O flows through the {@see HttpClient}
 * — whose default transport is deadline-bounded blocking cURL since
 * phlix-anilist-001, which is exactly why nothing may dial from an event path.
 *
 * Timers are process-local, and that is load-bearing for sizing: the host
 * forks a pool of resident Workerman workers (~14) and {@see onEnable()}
 * runs in EVERY one of them, so each worker arms its own periodic sync
 * timer. The `sync_interval_minutes` setting is therefore a PER-WORKER
 * interval, not a server-global one — with N workers every tick performs N
 * full five-status page walks (up to {@see self::MAX_SYNC_PAGES} pages per
 * status each), multiplying the request pressure on AniList's ~90 req/min
 * budget by the worker count. The filesystem is the coordination seam, and
 * it carries two of them. Each tick elects a single syncer per host by
 * taking a non-blocking exclusive flock() on a per-username lockfile inside
 * a 0700 per-UID election directory under the temp dir (path optionally
 * salted via {@see self::LOCK_SALT_ENV}); workers that
 * lose the election skip the tick, and an election that cannot run at all
 * is announced and settled by the fail-open/fail-closed policy in
 * {@see runScheduledSync()} (phlix-anilist-027). Beside the lock, one
 * username-keyed slot file implements the shared per-account request budget:
 * every dial of every chain — enrichment drain, progress ladder, watchlist
 * walk, token-account check — first claims a slot through
 * {@see claimBudgetSlot()}, so ALL workers and ALL families of one AniList
 * account compose under the published ~90 req/min instead of each family
 * privately spending the whole budget (phlix-anilist-011; a ledger that
 * cannot run is announced once per enable cycle and fails open to the
 * per-chain floor intervals). The walk
 * itself is paced ({@see self::SYNC_PAGE_PACING_SEC}) between page fetches,
 * and it re-reads the {@see self::syncGateOpen()} gate at every page
 * boundary: a disable or reconfigure that lands mid-walk stops the walk
 * before its next fetch instead of letting the captured client keep dialing
 * (phlix-anilist-015). When the shared budget owes a wait this host cannot
 * sleep in-process (a non-yielding transport), the walk does NOT burn its
 * starvation budget under-paying it page after page — it saves the page
 * cursor and hands the owed page to a one-shot scheduler tick that resumes
 * the same walk under the same delta filter (anilist-069, S-anilist-018).
 *
 * The periodic timer's lifecycle is explicit: {@see configure()} reconciles
 * the live timer to the settings just applied (arm when the sync gate
 * opens, disarm when it closes, re-arm through the del+add seam when the
 * interval changes — phlix-anilist-004, phlix-anilist-012), one arm per
 * enable cycle stands (the id is kept and repeat arming is refused), and
 * {@see onDisable()} removes it — an untracked repeating timer would
 * survive disable and stack a new
 * full-walk timer on every enable/disable cycle. Both drain chains
 * (enrichment and progress) are ended by onDisable() too (backlogs dropped,
 * the shared drain generation bumped so any outstanding one-shot tick
 * no-ops). The Workerman calls sit
 * behind the protected {@see addRepeatingTimer()} /
 * {@see removeRepeatingTimer()} / {@see addOneShotTimer()} seams (same
 * posture as HttpClient's sendOnce/tick seams) because the Workerman
 * runtime does not exist in a test process; that is why this class is not
 * `final`.
 *
 * ## Provider identity (S-anilist-023, owner ruling `go`)
 *
 * The manifest declares `type: metadata-provider`, and the class now backs
 * that declaration with the shared contract: it implements
 * {@see MetadataSourceInterface} alongside the lifecycle/configurable pair,
 * so the host `PluginLoader`'s `$instance instanceof MetadataSourceInterface`
 * gate (phlix-server src/Plugins/PluginLoader.php :559 / :635) registers
 * `anilist` into the metadata `SourceRegistry` on enable and deregisters it
 * on disable — the same first-class pattern the anidb and myanimelist
 * siblings ship, and the ruling this seat records (adoption, not a retype of
 * the declared identity). The triad is a READ-ONLY surface: it never
 * persists, and it declines WITHOUT HTTP when the plugin is unconfigured or
 * the auth circuit is latched. The registered identity does not replace the
 * event-driven drain: that chain remains the plugin's own enrichment path,
 * and the consult order the host applies to registered sources is the host's
 * `metadata.provider_priority` pipeline (see the README's "Provider
 * identity" section for what registration does and does not buy).
 *
 * @package Phlix\Plugins\Metadata\AniList
 */
class AniListPlugin implements LifecycleInterface, ConfigurableInterface, MetadataSourceInterface
{
    /**
     * Plugin type identifier used in the plugin manifest.
     */
    public const PLUGIN_TYPE = 'metadata-provider';

    /**
     * Canonical source name — the identity string the host keys this source
     * on in its {@see MetadataSourceInterface} registry, the value an admin
     * adds to a `metadata.provider_priority` list, and the name a resolved
     * record's provenance carries. A persisted ordering key: constant for the
     * lifetime of the source (phlix-shared contract, {@see self::sourceName()}).
     */
    public const SOURCE_NAME = 'anilist';

    /**
     * Floor throttle between enrichment lookups, in seconds.
     *
     * The interval bounds ONE chain inside ONE worker; the shared
     * per-account budget ledger ({@see claimBudgetSlot()}, phlix-anilist-011)
     * is what holds the TOTAL dial rate of all chains and all workers under
     * AniList's ~90 req/min. A saturated account can stretch each dial's real
     * spacing past this floor via the ledger's wait; it can never shrink it.
     */
    private const ENRICH_INTERVAL_SEC = 1;

    /**
     * Hard cap on the enrichment backlog so a runaway scan cannot grow the queue
     * without bound inside a resident worker.
     */
    private const MAX_ENRICH_QUEUE = 5000;

    /**
     * Hard cap on the per-cycle mal_id lookup memo (phlix-anilist-035).
     *
     * A drain cycle spans thousands of distinct series before the queue runs
     * dry, and every definitive answer — including the cheap not-found nulls
     * — is retained for the cycle. The cap bounds that retention: past it the
     * LEAST-RECENTLY-USED id (the array head) is evicted on each new write,
     * so the memo keeps the working set of the current drain window instead
     * of every id the cycle ever resolved.
     */
    private const LOOKUP_MEMO_CAP = 2000;

    /**
     * Floor throttle between progress-drain ticks, in seconds. One queued
     * series per tick costs at most three dials (token-account check while
     * unverified, progress probe, save mutation); the shared per-account
     * budget ledger spacing, not this interval alone, keeps the composite
     * rate of every chain under AniList's ~90 req/min per account
     * (phlix-anilist-006, phlix-anilist-011).
     */
    private const PROGRESS_INTERVAL_SEC = 3;

    /**
     * Hard cap on the pending progress backlog. Entries COALESCE per series
     * (one slot per AniList media ID), so this bounds distinct series stopped
     * inside one drain window, not raw stop events.
     */
    private const MAX_PROGRESS_QUEUE = 100;

    /**
     * Page size for one watchlist fetch (AniList's own perPage maximum).
     */
    private const SYNC_PAGE_SIZE = 50;

    /**
     * The canonical set of statuses the watchlist walk syncs.
     *
     * One list, two consumers (S-anilist-37 / phlix-anilist-050): the walk
     * dials each status in turn, and the removal sweep treats the same set
     * as the COMPLETE upstream vocabulary — a stamp outside it is not a
     * membership claim this plugin synced. REPEATING is deliberately not
     * walked (it rides the progress path), so an entry moved there upstream
     * loses its mirrored status like any absent entry: the mirror only ever
     * asserts statuses it actually walks.
     *
     * @var list<string>
     */
    private const SYNC_STATUSES = ['CURRENT', 'COMPLETED', 'PLANNING', 'PAUSED', 'DROPPED'];

    /**
     * Backstop on the watchlist page walk: 100 pages x 50 = 5000 entries per
     * status. Real AniList lists walk out well below this; the cap bounds the
     * request budget of one sync tick against a flood-prone or pathological
     * answer, and hitting it is LOUD (never a silent truncation).
     */
    private const MAX_SYNC_PAGES = 100;

    /**
     * Ceiling on per-id local lookups per walk page (phlix-anilist-006).
     *
     * On a host without the findManyByMetadataField set-lookup seam the
     * batch resolver falls back to the single-value API, and every dial
     * there is an unindexed JSON_EXTRACT full-table scan. Uncapped, a full
     * page costs SYNC_PAGE_SIZE scans per page per status — up to ~25k
     * scans per worst-case tick, recurring every interval forever on
     * accounts the walk cap cannot finish. This bounds the page to at most
     * this many distinct-id scans: ids past the cap answer null for the
     * page (the same skip a genuine miss produces) and the first overflow
     * in a worker is announced once, never silent. The cure is the host
     * seam itself (S-anilist-036), not a bigger number here.
     */
    private const FALLBACK_LOOKUP_MAX_IDS = 20;

    /**
     * Floor pause between consecutive page fetches of the watchlist walk, in
     * seconds. The per-page budget claim ({@see claimBudgetSlot()}) may
     * stretch it under cross-chain load but never undercut it, so the walk
     * composes WITH (not beside) every other dial family on the account
     * (phlix-anilist-011).
     */
    private const SYNC_PAGE_PACING_SEC = 0.7;

    /**
     * Host-clock safety margin subtracted from a walk watermark before it
     * is stored (phlix-anilist-019, r1 cure).
     *
     * The watermark filters AniList-SERVER updatedAt stamps, but it is
     * stamped on THIS host's clock. If the host runs ahead of upstream by
     * D seconds, a walk-start stamp can sit above stamps the server has
     * not issued yet, and edits in that sliver would hide below the
     * watermark forever. Paying at most this many seconds of re-fetch per
     * walk removes the loss window for any host leading upstream by less
     * than the margin; a behind-skew host merely over-fetches, which is
     * the harmless direction.
     */
    private const WATERMARK_SKEW_MARGIN_SEC = 300;

    /**
     * Hard size ceiling for the small state files of the election
     * directory — the walk-watermark cursor AND the budget slot ledger, in
     * bytes (S-anilist-014 / phlix-anilist-027, phlix-anilist-028; the
     * slot half is the r1 cure of this step's own verdict).
     *
     * A trusted cursor is a fixed-shape JSON pair — a 64-hex identity plus
     * one integer — and a trusted slot is one %.6F float, so a real payload
     * is ~100 bytes at most. Anything past this cap was not written by
     * storeSyncCursor() or reserveBudgetSlot(): it is a plant or rot, and
     * each reader refuses it from the fstat size already in hand, WITHOUT
     * reading the file body. The doubt answer stays the site's own — no
     * watermark (full walk) for the cursor, fail-open for the ledger — but
     * the refusal costs no slurp either way.
     */
    private const MAX_CURSOR_BYTES = 4096;

    /**
     * Ceiling for ONE blocking page-pacing sleep, in seconds
     * (phlix-anilist-040).
     *
     * Outside a coroutine runtime {@see \Workerman\Timer::sleep()} cannot
     * yield, and the old fallback usleep()ed the FULL pacing interval per
     * page — a 100-page walk blocked the resident worker ~70s per status
     * (~350s per tick, holding the election lock). The fallback is now
     * bounded to this cap: worst case ~5s of sleep-induced block per status
     * walk. Cooperative hosts (live coroutine, sleep hook) still pace the
     * full interval, and on non-yielding hosts the blocking-cURL fetch
     * latency itself dominates the 50ms floor; strict rate discipline there
     * stays with the shared budget ledger — whose wait past this cap is not
     * slept at all but handed to the scheduler ({@see self::WALK_RESUME_TICK_SEC},
     * anilist-069) — and with the transport's 429 ladder.
     */
    private const PAGE_SLEEP_BLOCK_CAP_SEC = 0.05;

    /**
     * Scheduler hop that pays a pacing wait the worker itself cannot sleep
     * (anilist-069 / S-anilist-018), in seconds.
     *
     * On a host with no coroutine to yield into, {@see pageSleep()} refuses
     * any wait past {@see self::PAGE_SLEEP_BLOCK_CAP_SEC}. The old posture let
     * the unpaid remainder re-present at the next dial, so the ledger debt
     * grew by (spacing − page latency) per page until it crossed
     * {@see self::WALK_BUDGET_WAIT_MAX_SEC} and the walk aborted at the page
     * seam — from page 1 of the next tick, because nothing remembered where
     * it stopped. The walk now saves its position and hands the owed page to
     * a one-shot timer armed this many seconds out, rounded up past the wait
     * the deferred claim reported: the claim already advanced the shared slot
     * one spacing beyond that wait, so the extra second arrives with the slot
     * come due and one hop walks exactly one page. Workerman's timer
     * granularity is a whole second, hence a whole second here.
     */
    private const WALK_RESUME_TICK_SEC = 1;

    /**
     * Ceiling (characters) for one remote-derived value entering a log
     * context — the plugin-side twin of HttpClient's error-snippet cap, for
     * content (titles, mutation answers) rather than error bodies.
     */
    private const MAX_LOG_FIELD_CHARS = 200;

    /**
     * Byte ceiling on the json_encode inside remoteJsonForLog().
     *
     * The projection keeps at most MAX_LOG_FIELD_CHARS of the encoded
     * form, so materializing a multi-megabyte encode buys nothing but a
     * memory spike the cap then throws away: beyond this ceiling the
     * payload is refused outright and the line logs the '<oversized>'
     * marker instead (anilist-026).
     */
    private const MAX_LOG_ENCODE_BYTES = 16384;

    /**
     * Ceiling (characters) for a remote title stored into metadata_json.
     *
     * The 8 MiB whole-response ceiling bounds one fetch, not one field: a
     * hostile upstream can answer with a single multi-megabyte title. The
     * per-field ceiling caps what actually gets persisted (phlix-anilist-014).
     * Overlong text is CUT, not dropped — the prefix carries the real title.
     */
    private const MAX_STORED_TITLE_CHARS = 300;

    /**
     * Ceiling (characters) for the enum-backed display fields AniList sends
     * as free strings (format, status, season). Legitimate answers are words;
     * the ceiling is generous headroom, never a reached limit in practice.
     */
    private const MAX_STORED_ENUM_CHARS = 100;

    /**
     * Per-element ceiling (characters) for genres stored through
     * {@see self::stringListOrEmpty()}.
     */
    private const MAX_STORED_GENRE_CHARS = 100;

    /**
     * Ceiling on the number of stored genres. AniList's genre enum runs to
     * a dozen members; the cap bounds a flood-shaped list walk (the loop
     * stops consuming once it is reached, phlix-anilist-014).
     */
    private const MAX_STORED_GENRES = 30;

    /**
     * Ceiling (bytes) for a remote image URL stored into metadata_json.
     * An over-ceiling URL is REJECTED whole, never truncated — half a URL
     * resolves nowhere, and the ceiling exists to bound storage, not to
     * preserve a hostile value's prefix.
     */
    private const MAX_STORED_URL_BYTES = 2048;

    /**
     * Lowest remote `FuzzyDate.year` this plugin will store (inclusive).
     *
     * FuzzyDate.year is a plain GraphQL Int, so `is_int()` says nothing about
     * whether the value is a year at all: a degenerate feed can post 999999999
     * or -500 and have it ride into the projection, where downstream date
     * construction reads it. AniList titles live in the modern era and the
     * window is generous on both sides, so anything outside it is noise, not
     * data (phlix-anilist-025).
     */
    private const MIN_STORED_DATE_YEAR = 1900;

    /**
     * Highest remote `FuzzyDate.year` this plugin will store (inclusive).
     *
     * The ceiling sits past any scheduled release so the guard rejects junk
     * rather than legitimate future-dated entries.
     */
    private const MAX_STORED_DATE_YEAR = 2100;

    /**
     * Highest remote `airingAt` this plugin will store (inclusive).
     *
     * airingAt is a Unix timestamp in seconds and 2^31-1 is the largest value
     * every consumer of it can represent; a negative or wider int is not a
     * timestamp this plugin will vouch for (phlix-anilist-025).
     */
    private const MAX_STORED_AIRING_AT = 2147483647;

    /**
     * Environment variable adding an unpredictable salt segment to the
     * election-lock PATH (phlix-anilist-027).
     *
     * It must be set once for the whole host process tree — e.g. a systemd
     * `Environment=PHLIX_ANILIST_LOCK_SALT=…` line or an EnvironmentFile —
     * so every forked worker reads the SAME value. A per-worker random salt
     * would give each worker a different lock path, dissolve the election,
     * and re-create exactly the N-fold request amplification the election
     * exists to prevent; that is why the salt is inherited environment, not
     * process-random bytes. Unset means no salt segment: the 0700 per-UID
     * lock directory alone then carries the pre-creation defense.
     */
    private const LOCK_SALT_ENV = 'PHLIX_ANILIST_LOCK_SALT';

    /**
     * Environment variable opting the election into FAIL-CLOSED behavior:
     * when the lock path is unavailable (directory or file refused, temp dir
     * read-only), a set value makes every worker skip the tick instead of
     * all of them syncing unsynchronized. Truthy form: any value other than
     * unset, empty, or '0'. Default (unset) stays fail OPEN — sync is the
     * feature — but the open is now logged, not silent (phlix-anilist-027).
     */
    private const LOCK_FAIL_CLOSED_ENV = 'PHLIX_ANILIST_ELECTION_FAIL_CLOSED';

    /**
     * Consecutive refused-bearer answers that trip the connection circuit
     * (phlix-anilist-016). Counted per answered request at the dial call
     * sites via {@see AniListApi::isAuthFailure()} — the transport never
     * retries a 401/403, so crossing this limit means three separate
     * requests the token was refused on: a firm, quick verdict that stops
     * a revoked token from being re-dialed forever, while one transient
     * edge/proxy auth blip cannot latch the circuit by itself.
     */
    private const AUTH_FAILURE_STREAK_LIMIT = 3;

    /**
     * Consecutive throwing periodic-sync ticks after which the per-tick
     * warnings gain a named stall escalation (phlix-anilist-041). Ticks run
     * at the configured interval, so the limit reads "the sync has failed
     * for N intervals in a row" — past which every further walk is a stall,
     * not a hiccup, and the log stream must say so.
     */
    private const TICK_FAILURE_STALL_LIMIT = 5;

    /**
     * AniList's published per-ACCOUNT request budget, requests per minute
     * (phlix-anilist-011). The budget belongs to the account, not to a
     * request family: enrichment, the progress ladder, the watchlist walk
     * and the token-account check each sized their own interval against the
     * whole ~90/min figure and cited it as if it were theirs — a pool of
     * workers and families then reached well past it on one shared token.
     * The ledger derived from this constant is the single denominator all
     * dials now share, across processes (the slot file lives beside the
     * election lock, keyed by username).
     */
    private const ACCOUNT_REQUEST_BUDGET_PER_MIN = 90;

    /**
     * Minimum spacing between two dials of one account under the shared
     * budget ledger: one sixty-second minute divided by the account request
     * budget (60/90 ≈ 0.667 s).
     */
    private const SHARED_SPACING_SEC = 60.0 / self::ACCOUNT_REQUEST_BUDGET_PER_MIN;

    /**
     * Bounded-retry law (phlix-anilist-011): how many DIALED-AND-FAILED
     * attempts a queued drain item gets before it is dropped LOUDLY.
     * Deferrals (budget pauses) never bill an attempt — starvation must not
     * consume the retry budget of an item that was never dialed.
     */
    private const MAX_DRAIN_ATTEMPTS = 3;

    /**
     * Ceiling for the per-attempt retry backoff of both drain chains, in
     * seconds: a kept head re-arms at interval x attempts, capped here.
     */
    private const MAX_DRAIN_RETRY_DELAY_SEC = 15;

    /**
     * A watchlist walk waits at most this long for one page slot under the
     * shared budget (seconds); past it the walk aborts at the page seam the
     * same way a closed gate aborts it, instead of holding the election lock
     * while the account saturates behind other chains.
     */
    private const WALK_BUDGET_WAIT_MAX_SEC = 30.0;

    /**
     * Ceiling on the budget claim's lock spin (phlix-anilist-007): on a
     * yielding runtime the retries wait by cooperative yield; on a
     * non-yielding host the claim spends its ONE non-blocking try and
     * degrades at once, so a rival's held slot can never block the resident
     * worker for the full ceiling. Between yields, a rival's microsecond
     * critical section falls and the ledger runs.
     */
    private const BUDGET_LOCK_RETRIES = 50;

    /**
     * Cooperative yield between budget-lock retries, in seconds. Never
     * slept on a non-yielding host — that regime degrades after its single
     * try (phlix-anilist-007).
     */
    private const BUDGET_LOCK_RETRY_SLEEP_SEC = 0.002;

    /**
     * Fail-open streak cadence (phlix-anilist-007): the budget-ledger
     * degrade is announced on the FIRST fail-open of an episode and again
     * on every multiple of this many CONSECUTIVE fail-opens — sustained
     * exhaustion (a wedged flock holder, 50+ worker churn) keeps
     * announcing instead of latching silent for the rest of the enable
     * cycle, the auth-circuit idiom. A granted claim ends the episode and
     * resets the streak.
     */
    private const BUDGET_LEDGER_REANNOUNCE_EVERY = 20;

    /**
     * Progress ladder wrote or legitimately skipped — pop the entry.
     */
    private const PROGRESS_DONE = 1;

    /**
     * Progress ladder dialed and failed — requeue within MAX_DRAIN_ATTEMPTS.
     */
    private const PROGRESS_FAILED = 0;

    /**
     * Progress ladder paused under the shared budget — keep the entry
     * un-billed and try again on the next tick.
     */
    private const PROGRESS_DEFERRED = -1;

    /**
     * Token-account pairing check (phlix-anilist-022) answered: the sync
     * paths may proceed (confirmed and latched, or nothing to confirm).
     */
    private const PAIRING_MATCHES = 1;

    /**
     * The pairing check ran and declined — an answered mismatch, a nameless
     * viewer, or a transport failure on the dial. A refusal is never latched
     * and bills the bounded-retry law where one is in force.
     */
    private const PAIRING_REFUSED = 0;

    /**
     * The pairing check never dialed: the shared per-account budget paused it
     * before its viewer() call (phlix-anilist-011). This is NOT a refusal —
     * callers treat it as a pause (the watchlist retries next tick exactly as
     * a declined check would; the progress ladder reports an un-billed
     * PROGRESS_DEFERRED) so starvation can never consume an entry's retry
     * budget for a dial that never happened.
     */
    private const PAIRING_PAUSED = -1;

    private ?ItemRepository $itemRepository = null;

    /**
     * Latch for the pre-hook host degrade report: set the first time an
     * old-host skip fires in this worker, so a full watchlist walk reports
     * the missing metadata lookup hook ONCE (at warning level — the whole
     * write-back feature is off) instead of one line per list entry.
     * Cleared by {@see onDisable()} so a later enable cycle reports afresh.
     */
    private bool $metadataHookDegradeLogged = false;

    /**
     * Latch for the fail-open election warning: set the first time a tick
     * proceeds without a lock in this enable cycle, so the multiplication is
     * announced loudly exactly once per cycle instead of one line per tick
     * (phlix-anilist-027). Cleared by {@see onDisable()} so a later enable
     * cycle re-announces if the lock path is still broken.
     */
    private bool $electionFailOpenWarned = false;

    /**
     * Latch for the token-account check (phlix-anilist-022): set once the
     * configured username has been CONFIRMED to address the same account
     * the bearer token owns ({@see usernameMatchesTokenAccount()}). A
     * refusal is deliberately NOT latched — the check re-runs on every sync
     * path so a corrected setting self-heals without a client rebuild, and
     * the disagreement stays loud. Cleared with the client it certifies
     * (configure()/onDisable() null the api and this flag together, so a
     * new token/username pair is never trusted on the old confirmation).
     */
    private bool $viewerVerified = false;

    /**
     * Latch for the degraded page-pacing notice (phlix-anilist-040): set the
     * first time a watchlist page sleep falls back to the bounded micro-sleep
     * in this enable cycle, so a non-yielding host announces the degradation
     * once instead of one line per page. Cleared by {@see onDisable()} so a
     * later enable cycle re-reports if the runtime still cannot yield.
     */
    private bool $pacingDegradeLogged = false;

    /**
     * Set by {@see pageSleep()} when the wait it was handed could NOT be paid
     * in full on this host (anilist-069 / S-anilist-018): a non-yielding
     * runtime whose requested interval exceeds
     * {@see self::PAGE_SLEEP_BLOCK_CAP_SEC}, so only the cap was blocked and
     * the remainder is owed. Re-assigned on every call. The walk consults it
     * ONLY after a shared-budget wait, to hand the owed page to the scheduler
     * instead of under-paying it and compounding the ledger debt; the fixed
     * floor pacing is deliberately NOT gated on it (that under-payment is the
     * documented S-040 degradation, whose rate discipline the ledger owns).
     * A test spy that overrides pageSleep() never sets it, so a spy that
     * models a yielding host keeps walking.
     */
    private bool $pacingWaitUnpaid = false;

    /**
     * Latch for the removal-convergence degrade report (S-anilist-37 /
     * phlix-anilist-050): set the first time the sweep cannot run in this
     * enable cycle — host seam missing or the enumeration faulted — so the
     * operator learns stale mirrors are NOT being converged exactly once
     * instead of once per full walk. Cleared by {@see onDisable()} so a
     * later enable cycle re-reports if the seam is still absent.
     */
    private bool $removalDegradeLogged = false;

    /**
     * Latch for the per-id fallback cap report (phlix-anilist-006): set the
     * first time a walk page carries more distinct ids than the cap in this
     * enable cycle, so the operator learns entries are being skipped to
     * bound local scan cost exactly once per worker instead of once per
     * page. Cleared by {@see onDisable()} so a later enable cycle
     * re-announces while the host still lacks the set-lookup seam.
     */
    private bool $fallbackCapDegradeLogged = false;

    /**
     * mal_ids witnessed on the CURRENT watchlist walk (S-anilist-37).
     *
     * Reset at the top of every walk and filled page by page inside
     * {@see syncStatusList()}; consulted ONLY by the full-walk removal
     * sweep. A stamped row whose mal_id appears here is still upstream —
     * its status (even a changed one) was authored by the walk itself.
     *
     * @var array<int, true>
     */
    private array $walkSeenMalIds = [];

    /**
     * AniList media ids witnessed on the CURRENT watchlist walk
     * (S-anilist-37) — the second identity of the survivor check, for rows
     * whose MAL binding drifted or never resolved while the list entry
     * itself stayed present.
     *
     * @var array<int, true>
     */
    private array $walkSeenAnilistIds = [];

    /**
     * Position of a watchlist walk the shared budget owed but this host could
     * not pay in-process (anilist-069 / S-anilist-018).
     *
     * Written at a page seam on a non-yielding regime by
     * {@see deferWalkPage()} and consumed once by the next walk, which picks
     * the page list up at `page` inside `status` under the ORIGINAL walk's
     * `watermark`, `cursor`, `full_set_trusted` and `covered_so_far`: the delta
     * law stamps a walk before its first dial, and a resumed pass that
     * re-stamped it would let entries changed between the two hops hide below a
     * later filter — and a resumed pass that re-seeded the coverage verdict to
     * true would let a capped or API-faulted status advance that watermark and
     * feed the removal sweep (S-anilist-018 r1).
     * Worker-local by law — the survivor sets the removal sweep reads live in
     * this process — so a position carrying another account's fingerprint is
     * dropped rather than resumed, and {@see configure()} /
     * {@see onDisable()} clear it with the rest of the cycle's state.
     *
     * @var array{status: string, page: int, watermark: int, cursor: int|null,
     *             full_set_trusted: bool, covered_so_far?: bool,
     *             identity: string|null}|null
     */
    private ?array $walkResume = null;

    /**
     * The pre-walk watermark of the CURRENT walk (anilist-069): captured by
     * {@see syncWatchlistFromAniList()} before its first dial and read by
     * {@see deferWalkPage()} when a hop owes a page, so the saved resume
     * position carries the SAME stamp a completed pass would store. Walk-scope
     * state, like the survivor sets below.
     */
    private int $walkWatermark = 0;

    /**
     * Whether the CURRENT walk pulled the complete upstream set (its cursor
     * was null at entry), per the full-set trust law (S-anilist-37). Carried
     * into a deferred position so a resumed pass keeps the ORIGINAL walk's
     * removal-sweep verdict rather than re-deriving it from a healed cursor.
     */
    private bool $walkFullSetTrusted = false;

    /**
     * Coverage verdict accumulated over the statuses of the CURRENT walk that
     * ran BEFORE the page now owed (anilist-069 / S-anilist-018 r1 cure).
     *
     * The skip at the top of the status loop trusts that every status ahead of
     * the saved one has been walked; that trust is only lawful if none of them
     * hit the pagination cap or an API fault. The verdict lives in a loop-local
     * which the deferral return throws away, so the accumulated answer is
     * mirrored here for {@see deferWalkPage()} to read and carried in the saved
     * position — otherwise a capped or faulted status would be skipped by the
     * resume hop with the walk reporting full coverage, advancing the delta
     * watermark over pages nobody fetched and letting the removal sweep
     * retract live entries. Walk-scope state, like the stamps above.
     */
    private bool $walkCoveredSoFar = true;

    /**
     * Count of consecutive refused-bearer answers observed at the dial
     * call sites (phlix-anilist-016). Advanced by {@see noteApiFailure()}
     * on each auth-classified failure and reset by an answered call or an
     * intervening non-auth failure — "consecutive" means adjacent auth
     * answers, and a 5xx/transport fault in between proves nothing about
     * the token. Cleared by operator action only (configure()/onDisable(),
     * the same lifecycle as the latch it feeds).
     */
    private int $authFailureStreak = 0;

    /**
     * Connection-circuit latch (phlix-anilist-016): true from the moment
     * {@see self::$authFailureStreak} crosses
     * {@see self::AUTH_FAILURE_STREAK_LIMIT} until the OPERATOR acts. The
     * pre-fix posture caught every 401/403 per call with a warning and
     * null, then the sync timer and both drain chains re-dialed the dead
     * bearer forever while the SPA still read has_token=true as
     * "connected". While latched, the periodic tick and both drain ticks
     * stop dialing, and {@see getSettingsForSpa()} projects
     * `connection_failed`. The only resets are operator-side: a settings
     * save reaches configure() (possibly with a fresh token) and a
     * disable/enable cycle starts a clean slate — either way the next dial
     * re-proves the connection honestly, so a suppression can never strand
     * silently without an action being taken.
     */
    private bool $connectionFailed = false;

    /**
     * Count of consecutive THROWING periodic-sync ticks, whatever the cause
     * (phlix-anilist-041): carried into every per-tick warning so a
     * permanent stall reads as an escalating count in the log stream
     * instead of N identical one-line warnings. Reset by any tick that
     * completes without throwing.
     */
    private int $tickFailureStreak = 0;

    /**
     * Latch for the stall escalation (phlix-anilist-041): set when
     * {@see self::$tickFailureStreak} first crosses
     * {@see self::TICK_FAILURE_STALL_LIMIT} in one failure episode, so the
     * named "sync is stalled" warning fires ONCE per episode (carrying the
     * count) while the plain per-tick warnings continue at their own level.
     * Cleared by a completed tick, configure(), and onDisable() — the
     * once-per-cycle latch idiom of this class.
     */
    private bool $tickStallAnnounced = false;

    /**
     * Enable-time wiring outcome (phlix-anilist-054): true when the last
     * onEnable() could NOT wire a usable ItemRepository — the container
     * entry threw, or it answered with a foreign/absent instance. The
     * plugin keeps running (the must-not-throw-at-boot law pins that one
     * plugin's wiring gap never aborts the ~14 forked workers), but every
     * watchlist write and id resolve null-skips silently; this flag makes
     * that state VISIBLE — warned once per boot and projected as
     * `wiring_degraded` by {@see getSettingsForSpa()} beside the
     * phlix-anilist-016 `connection_failed` circuit state. Set only by
     * onEnable(); cleared by a successfully wired onEnable() or by
     * onDisable()'s fresh-cycle reset. configure() deliberately does NOT
     * clear it: a settings save cannot re-wire the container, so clearing
     * there would lie about the wiring.
     */
    private bool $wiringDegraded = false;

    /**
     * Never null after construction: the constructor falls back to a
     * NullLogger, so call sites take a plain arrow rather than nullsafe
     * noise. Reassignable (not readonly) — onEnable() may adopt the host
     * logger from the container when the caller injected none.
     */
    private LoggerInterface $logger;

    private ?AniListApi $api = null;

    /**
     * Bounded FIFO of media item IDs awaiting enrichment, keyed by the ID
     * itself (phlix-anilist-047/048). The key set IS the pending set, so
     * enqueue dedup is an O(1) isset, head peek is O(1) array_key_first,
     * and pop is an O(1) unset — the old `list<string>` shape re-indexed
     * the whole backlog on every array_shift and let a repeated event
     * stack duplicate dials onto the same item. Insertion order of the
     * keys preserves the FIFO law; an item re-added after a pop re-enters
     * at the tail (same discipline as the {@see self::$progressQueue}
     * coalesced backlog).
     *
     * @var array<string, true> mediaItemId => pending
     */
    private array $enrichQueue = [];

    /** Whether a drain timer is currently armed (prevents double-arming). */
    private bool $drainArmed = false;

    /**
     * Drain-chain generation, bumped by {@see onDisable()}.
     *
     * The drain timer is a one-shot Workerman timer whose closure captures
     * the generation current at arming; a tick whose captured generation no
     * longer matches is a stale leftover from a disabled cycle and no-ops.
     * Without it, a tick already in flight at disable would rebuild the API
     * client (re-holding the bearer secret {@see onDisable()} just dropped)
     * and only miss the network because the repository happened to be null —
     * and after a re-enable it would run beside the new cycle's chain,
     * doubling the enrichment rate.
     */
    private int $drainGeneration = 0;

    /**
     * Bounded backlog of pending progress writes, coalesced per series:
     * AniList media ID => newest completed episode, in FIFO insertion order.
     *
     * The stop-event path (phlix-anilist-006) only ever enqueues here;
     * {@see onProgressDrainTick()} performs the actual dial. Newest-wins is
     * the user-visible law (later stop = further along); the remote monotonic
     * guard in {@see syncProgressToAniList()} is the belt either way.
     *
     * @var array<int, int>
     */
    private array $progressQueue = [];

    /** Whether the progress drain timer is armed (prevents double-arming). */
    private bool $progressDrainArmed = false;

    /**
     * mediaItemId => dialed-failure count for the enrichment chain's
     * bounded-retry law (phlix-anilist-011). Cleared per item on success or
     * loud bounded drop, cleared whole on disable / gate close / circuit.
     *
     * @var array<string, int>
     */
    private array $enrichAttempts = [];

    /**
     * Consecutive fail-open budget claims this enable cycle
     * (phlix-anilist-007): drives the degrade re-announcement cadence.
     * A granted claim ends the episode and resets the count; onDisable()
     * clears it whole (the fresh-cycle reset idiom of the election and
     * pacing latches).
     */
    private int $budgetLedgerFailOpenStreak = 0;

    /**
     * mal_id => the BUILT metadata projection for that id (null = definitive
     * not-found), scoped to one drain cycle (M-ANILIST-15).
     *
     * A burst of stop events can carry several items of the SAME series (same
     * mal_id), and each queued item re-hit getMediaByMalId() for it. Transient
     * failures are deliberately NOT memoized — a transport hiccup is not a
     * definitive absence — and the memo resets when the queue runs dry so a
     * later cycle re-resolves fresh.
     *
     * What a cycle RETAINS is the projection produced by
     * buildMetadataFromEntry(), never the raw MEDIA_FIELDS row (phlix-anilist-046):
     * a page of thousands of answers would otherwise pin tens of MB of graph
     * payload (nested title/coverImage/nextAiringEpisode objects) for the whole
     * cycle even though every consumer reads only the capped, scrubbed fields
     * the projection already carries.
     *
     * Retention is bounded too (phlix-anilist-035): at most
     * {@see self::LOOKUP_MEMO_CAP} ids, evicted least-recently-used first via
     * {@see self::rememberLookupMemo()}, so a cycle spanning tens of thousands
     * of distinct series keeps the working set of the current drain window
     * instead of every id it ever resolved.
     *
     * @var array<int, array<string, mixed>|null>
     */
    private array $lookupMemo = [];

    /**
     * anilistId => dialed-failure count for queued progress writes
     * (phlix-anilist-011 requeue law), same clearing discipline as
     * {@see self::$enrichAttempts}.
     *
     * @var array<int, int>
     */
    private array $progressAttempts = [];

    /**
     * Master on/off (the `enabled` setting). False disables EVERY AniList
     * path — event-driven enrichment and progress write-back as well as the
     * host-armed periodic sync (the gate is {@see isConfigured()}).
     */
    private bool $enabled = false;

    /**
     * Workerman timer id of the repeating periodic-sync timer, or null when
     * no timer is armed. Kept so {@see onDisable()} can remove the timer:
     * Workerman timers repeat until removed, and an untracked id strands a
     * live full-walk sync closure behind a disabled plugin.
     */
    private ?int $periodicTimerId = null;

    /**
     * The interval, in seconds, the outstanding periodic timer was armed
     * with. The Workerman id alone is opaque: {@see reconcilePeriodicTimer()}
     * needs the armed cadence to tell a genuine `sync_interval_minutes`
     * change from a no-op re-save, so an interval edit can re-arm the live
     * timer through the confirmed del+add seam (phlix-anilist-012). Null
     * means nothing is armed (or an arm attempt failed outside Workerman).
     */
    private ?int $periodicIntervalSeconds = null;

    /** Server-wide AniList account settings (token, username, prefs). */
    private AniListSettings $settings;

    /**
     * @param AniListSettings|null $settings Initial settings (loaded from DB on enable)
     * @param LoggerInterface|null $logger Optional PSR-3 logger
     * @param AniListApi|null $api Pre-built API client (test seam)
     */
    public function __construct(
        ?AniListSettings $settings = null,
        ?LoggerInterface $logger = null,
        ?AniListApi $api = null,
    ) {
        $this->settings = $settings ?? new AniListSettings();
        $this->logger = $logger ?? new NullLogger();
        $this->api = $api;
    }

    /**
     * Configure the plugin from a settings array (persisted in the DB
     * by the plugin loader and passed back on enable).
     *
     * A reconfigure swaps the settings object, so the lazily built API
     * client is dropped with it: that client signed every request with the
     * OLD bearer token, and on a resident worker a rotated `access_token`
     * would otherwise 401 forever with only a restart as the cure. The
     * next call rebuilds it through {@see ensureApi()} on the new token.
     *
     * The plugin logger rides into the parse boundary, so a dirty-paste
     * token or username refused there warns once per change/boot instead of
     * failing silently while the host UI still shows the pasted value
     * (phlix-anilist-024). The host calls configure() exactly once per
     * change, which is the once-per-change bound — no process latch.
     *
     * Handing the WHOLE settings map to that boundary is also what makes
     * at-rest token custody work (S-anilist-039, anilist-018): the
     * `token_encryption_key` setting travels in the same document as the
     * `access_token` it protects, so {@see AniListSettings::fromArray()}
     * resolves the cipher and opens a stored `v1:` envelope here without this
     * method knowing anything about crypto. Nothing is decrypted eagerly and
     * nothing is ever re-persisted: the plugin has no settings-write seam (the
     * host's PluginLoader::updateSettings owns that leg), which is why a token
     * the admin pastes lands as plaintext and stays that way until something
     * writes the envelope form — see the README's backup warning.
     *
     * A reconfigure also reconciles the periodic sync timer to the new
     * settings through {@see reconcilePeriodicTimer()}: an interval edit
     * re-arms the live timer, a gate that closes disarms it, and a gate that
     * opens arms it even when the enable happened before the settings ever
     * existed (the install → toggle-on → paste-token → Save flow that used to
     * leave the plugin permanently inert — phlix-anilist-004). HONEST SCOPE:
     * this heals every host that actually re-invokes configure() on a
     * settings save; the current host's PluginLoader::updateSettings persists
     * to the DB only and re-invokes configure() solely at wire/enable time,
     * so on today's hosts an edit lands on the next disable+enable or server
     * restart (the host-side hot-apply half is tracked separately).
     *
     * @param array<string, mixed> $settings Key-value settings from plugins.settings_json
     *
     * @return void
     */
    public function configure(array $settings): void
    {
        $this->settings = AniListSettings::fromArray($settings, $this->logger);
        // The master toggle comes back from the PARSED settings object, not a
        // second read of the raw array: the fail-closed is_bool law lives in
        // AniListSettings alone (phlix-anilist-042).
        $this->enabled = $this->settings->isEnabled();
        $this->api = null;
        // The client is gone, so is the confirmation it carried: a new
        // token/username generation must re-prove the pairing before either
        // sync path trusts it (phlix-anilist-022). configure() itself stays
        // network-free — the proof happens on the first sync path.
        $this->viewerVerified = false;
        // Connection-circuit lifecycle (phlix-anilist-016): a settings save
        // reaching configure() IS the operator action the latch waits for —
        // it may carry a fresh token — so the circuit and both failure
        // counters reset here and the next dial re-proves the connection.
        // A save that did not fix the token simply re-trips the circuit
        // after the next AUTH_FAILURE_STREAK_LIMIT answered refusals; the
        // suppression never persists without an operator action.
        $this->authFailureStreak = 0;
        $this->connectionFailed = false;
        $this->tickFailureStreak = 0;
        $this->tickStallAnnounced = false;
        // A deferred walk page (anilist-069) is worker state bound to the
        // account that saved it; a reconfigure may swap the token/username, so
        // the saved position is dropped and the next walk starts clean under
        // the new settings rather than resuming a foreign account's page list.
        $this->walkResume = null;
        $this->reconcilePeriodicTimer();
    }

    /**
     * @param ContainerInterface $container Host PSR-11 container
     *
     * @return void
     */
    public function onEnable(ContainerInterface $container): void
    {
        // WIRE step — cheap, no network, must not throw at boot (~14 workers).
        // Only pulls collaborators out of the container and arms a timer; the
        // AniList API client and any HTTP are deferred to first use (the LAZY
        // "connect" step, {@see ensureApi()}).
        //
        // Failure posture (phlix-anilist-054): a wiring miss must not ABORT
        // boot — the runtime law that one plugin's container gap never takes
        // down all ~14 workers stands (the LifecycleInterface throw-to-abort
        // expectation is the other half of the recorded collision, reported
        // for owner ratification). What the resolution keeps is the warning;
        // what it adds is that no failed enable may stay SILENT or invisible:
        // every miss now marks {@see self::$wiringDegraded}, warns once at
        // boot, and the flag ships to the SPA via getSettingsForSpa() beside
        // the phlix-anilist-016 circuit verdict — "watchlist sync is inert
        // because the repository never wired" becomes a visible operator
        // fact instead of an absence.
        try {
            if ($this->logger instanceof NullLogger) {
                $logger = $container->get(LoggerInterface::class);
                $this->logger = $logger instanceof LoggerInterface ? $logger : new NullLogger();
            }

            $itemRepo = $container->get(ItemRepository::class);
            if ($itemRepo instanceof ItemRepository) {
                $this->itemRepository = $itemRepo;
                $this->wiringDegraded = false;
            } else {
                // Container answered with a foreign (or absent) instance:
                // the pre-fix code nulled the slot without a single word and
                // every watchlist write and id resolve has null-skipped in
                // silence from then on. Degraded, loudly, and visible.
                $this->itemRepository = null;
                $this->wiringDegraded = true;
                $this->logger->warning(
                    'AniList: enable-time wiring degraded — container returned no usable ItemRepository',
                    [
                        'reason' => 'foreign-instance',
                        'consequence' => 'watchlist writes and id resolves are inert until a clean re-enable',
                        'spa' => 'wiring_degraded',
                    ]
                );
            }
        } catch (\Throwable $e) {
            // Never let a container miss take down worker boot — but never
            // let it pass unseen either (phlix-anilist-054): mark the state
            // and warn once, per worker boot.
            $this->wiringDegraded = true;
            $this->logger->warning('AniList: enable-time wiring failed', [
                'error' => $e->getMessage(),
                'consequence' => 'watchlist writes and id resolves are inert until a clean re-enable',
                'spa' => 'wiring_degraded',
            ]);
        }

        // Arming a Workerman timer is non-blocking; the sync callback connects lazily.
        // NOTE: this whole method runs inside EVERY forked worker, so each
        // worker arms its own periodic sync timer below — the interval is
        // per-worker, not server-global (see schedulePeriodicSync()). The
        // master enable gates arming (schedulePeriodicSync() re-checks the
        // full isConfigured() gate): with enabled=false nothing here may
        // leave a timer that later dials AniList.
        if ($this->enabled && $this->settings->syncEnabled) {
            $this->schedulePeriodicSync();
        }
    }

    /**
     * Release resources on disable.
     *
     * Disarms the repeating periodic-sync timer (an armed Workerman timer
     * fires until explicitly removed — leaving it would keep walking the
     * watchlist behind a disabled plugin) and drops the lazily built API
     * client, which holds the bearer token and the vendor TLS connection
     * pools. A later enable() re-arms and reconnects lazily.
     *
     * Confirmed-disarm law (phlix-anilist-002): the timer id is nulled
     * ONLY when the {@see removeRepeatingTimer()} seam returns without
     * throwing — i.e. when the runtime really executed the disarm. When
     * the seam throws, the id is deliberately KEPT: the stacking guard in
     * schedulePeriodicSync() reads that id, so a later enable cannot arm a
     * twin timer on top of one that may still be alive (the old code
     * swallowed the failed disarm and nulled the id anyway, which is how
     * N enable/disable cycles produced N concurrent sync schedules). A
     * failed disarm additionally clears the master enable flag, so the
     * surviving tick fails the isConfigured() gate instead of rebuilding
     * the token-holding client and churning the election lock behind a
     * disabled plugin. A cleanly disarmed plugin has no live timer to
     * gate; its enable flag moves with the host's next configure() — the
     * settings round-trip the loader performs on every enable.
     *
     * The enrichment drain chain is ended explicitly rather than by the
     * accident of a null repository: the backlog, the per-cycle lookup
     * memo and both bounded-retry attempt maps are dropped, the drain-armed
     * flag is cleared honestly (any
     * outstanding one-shot tick is now stale), and the drain generation is
     * bumped so that stale tick no-ops instead of rebuilding the client or
     * running beside a later cycle's chain. The old-host degrade latch is
     * cleared too: a later enable cycle re-reports the missing metadata
     * lookup hook once if the host still predates it. Disable also sweeps
     * the election-lock residue and re-arms the fail-open election latch
     * (phlix-anilist-053) — see the body.
     *
     * @return void
     */
    public function onDisable(): void
    {
        if ($this->periodicTimerId !== null && !$this->disarmPeriodicTimer()) {
            // Confirmed-disarm law (phlix-anilist-002): the seam threw, the
            // id is KEPT (loudly — the helper warns) so the stacking guard in
            // schedulePeriodicSync() can never be fooled into a twin arm,
            // and the master enable flag is cleared here so a surviving tick
            // fails the isConfigured() gate instead of rebuilding the
            // token-holding client and churning the election lock behind a
            // disabled plugin.
            $this->enabled = false;
        }

        $this->enrichQueue = [];
        $this->enrichAttempts = [];
        $this->resetLookupMemo();
        $this->drainArmed = false;
        // Both drain chains end here (phlix-anilist-006): the progress
        // backlog is dropped alongside the enrichment one, and the shared
        // generation bump below makes any outstanding progress tick stale.
        $this->progressQueue = [];
        $this->progressAttempts = [];
        $this->progressDrainArmed = false;
        $this->drainGeneration++;
        // A deferred watchlist page (anilist-069) is dropped with the rest of
        // the cycle's chain state: the generation bump above already no-ops an
        // outstanding resume tick, and clearing the position stops a later
        // enable cycle from resuming a walk the disabled cycle abandoned.
        $this->walkResume = null;

        $this->api = null;
        $this->itemRepository = null;
        $this->metadataHookDegradeLogged = false;
        $this->pacingDegradeLogged = false;
        $this->removalDegradeLogged = false;
        $this->fallbackCapDegradeLogged = false;
        $this->budgetLedgerFailOpenStreak = 0;
        // Latch lifecycle (phlix-anilist-022): the client carrying the
        // token-account confirmation is dropped, so the confirmation goes
        // with it — a later enable cycle re-proves the pairing.
        $this->viewerVerified = false;

        // Connection-circuit lifecycle (phlix-anilist-016): the latched
        // suppression is worker state, not operator state — a later enable
        // cycle starts clean and re-proves the connection from scratch (a
        // token still revoked re-trips the circuit within
        // AUTH_FAILURE_STREAK_LIMIT answered refusals; the tick-stall
        // counters follow the same fresh-cycle reset).
        $this->connectionFailed = false;
        $this->authFailureStreak = 0;
        $this->tickFailureStreak = 0;
        $this->tickStallAnnounced = false;
        // Wiring-degraded flag (phlix-anilist-054): enable-time state, not
        // operator state — the fresh-cycle reset lets a later enable re-probe
        // the container and report its own honest wiring outcome.
        $this->wiringDegraded = false;

        // Election-directory lifecycle (phlix-anilist-053, sweep widened by
        // S-anilist-015): the per-tick release normally unlinks the lock
        // name itself, but a disable that lands between an acquire and its
        // release — or a crashed walk whose finally never completed — can
        // leave the name behind. Best-effort sweep so a disabled plugin
        // holds nothing in the temp dir, and clearing the fail-open latch
        // lets a later enable cycle re-announce an election that still
        // cannot run. Unlinking a name a sibling still flocks only detaches
        // the name from that sibling's live lock (POSIX inode semantics);
        // the sibling's own release unlink then no-ops — idempotent, no
        // sync-correctness loss either way. The two 0600 state files that
        // live beside the lock follow the same law: the shared budget slot
        // ledger and the walk-watermark cursor. A swept slot costs at most
        // one immediate grant when a later claim recreates the name, and a
        // swept cursor answers the doubt the cursor reader already knows —
        // no watermark, full walk. Both paths are null on an unconfigured
        // install (nothing was ever written under those names), so the
        // sweep skips them there; the private directory itself stays put —
        // the sweep removes residue, not the shared base other workers
        // still key into.
        @unlink($this->syncLockPath());
        $sweptSlot = $this->budgetSlotPath();
        if ($sweptSlot !== null) {
            @unlink($sweptSlot);
        }

        $sweptCursor = $this->syncCursorPath();
        if ($sweptCursor !== null) {
            @unlink($sweptCursor);
        }

        $this->electionFailOpenWarned = false;
    }

    /**
     * Return the event subscriptions for this plugin.
     *
     * @return array<class-string, string|callable>
     */
    public function subscribedEvents(): array
    {
        return [
            MediaItemAdded::class => 'onMediaItemAdded',
            PlaybackStopped::class => 'onPlaybackStopped',
        ];
    }

    /**
     * Handle a newly added media item — queue it for throttled enrichment.
     *
     * NOTE: this deliberately does NOT call AniList inline. `MediaItemAdded`
     * fires once per file during a scan, so enriching here would flood the API.
     * Instead the ID is enqueued and drained one item per
     * {@see self::ENRICH_INTERVAL_SEC} by {@see armDrainTimer()}.
     *
     * @param MediaItemAdded $event The media item added event
     *
     * @return void
     */
    public function onMediaItemAdded(MediaItemAdded $event): void
    {
        if ($this->isConfigured() === false) {
            return;
        }

        if ($this->settings->autoMatch === false) {
            return;
        }

        $this->enqueueForEnrichment($event->mediaItemId);
    }

    /**
     * Push a media item ID onto the bounded enrichment queue and ensure the
     * throttled drain timer is running.
     *
     * Dedup law (phlix-anilist-047): an ID already pending is ignored — the
     * key set is the pending set, so the check is O(1) and a repeated
     * MediaItemAdded (rescan, re-add) can never stack a second dial onto
     * the same item. Requeued items (the bounded-retry head of
     * phlix-anilist-011) stay in the queue and therefore stay deduped.
     *
     * @param string $mediaItemId Media item UUID
     *
     * @return void
     */
    private function enqueueForEnrichment(string $mediaItemId): void
    {
        if (isset($this->enrichQueue[$mediaItemId])) {
            $this->logger->debug('AniList: enrichment item already pending, deduped', [
                'media_item_id' => $mediaItemId,
                'queue_size' => count($this->enrichQueue),
            ]);
            return;
        }

        if (count($this->enrichQueue) >= self::MAX_ENRICH_QUEUE) {
            $this->logger->warning('AniList: enrichment queue full, dropping item', [
                'media_item_id' => $mediaItemId,
                'queue_size' => count($this->enrichQueue),
            ]);
            return;
        }

        $this->enrichQueue[$mediaItemId] = true;
        $this->armDrainTimer();
    }

    /**
     * Arm a one-shot, throttled timer that drains a single queued item and
     * re-arms itself while the queue is non-empty.
     *
     * A one-shot (re-arming) timer is used rather than a repeating one so the
     * worker isn't left with an idle tick firing forever once the backlog is
     * cleared (Workerman timers repeat by default).
     *
     * The closure captures the current {@see self::$drainGeneration}; a tick
     * that fires after {@see onDisable()} bumped it is stale and returns
     * without touching the queue, the flag or the API client.
     *
     * @param int $delaySeconds re-arm delay, the floor interval by default;
     *                          the tick raises it for budget waits and
     *                          retry backoff (phlix-anilist-011)
     *
     * @return void
     */
    private function armDrainTimer(int $delaySeconds = self::ENRICH_INTERVAL_SEC): void
    {
        if ($this->drainArmed) {
            return;
        }

        $generation = $this->drainGeneration;
        $armed = $this->addOneShotTimer($delaySeconds, function () use ($generation): void {
            if ($generation !== $this->drainGeneration) {
                return; // stale tick from a disabled cycle — never dial
            }

            $this->onDrainTick();
        });

        if ($armed === true) {
            $this->drainArmed = true;

            return;
        }

        // Timer unavailable (not inside a Workerman worker). Leave the items
        // queued rather than draining inline; events are only dispatched in
        // resident workers where the timer is available.
        $this->logger->debug('AniList: enrichment timer unavailable, deferring drain');
    }

    /**
     * Run one drain-timer tick: drain up to one PAGE of items through a
     * single batched lookup dial, then re-arm while the queue still has
     * backlog.
     *
     * The tick is extracted from the timer callback (and the drain guarded)
     * because the timer is one-shot: if a throwing item escaped the callback,
     * the spent timer would never re-arm and every queued item behind it would
     * strand until some unrelated event happened to arm a new one. A faulting
     * item is therefore requeued for a bounded number of retries and only then
     * dropped LOUDLY (phlix-anilist-011 cures the old pop-before-work loss,
     * M-ANILIST-06), and the walk always continues.
     *
     * The full {@see isConfigured()} gate AND the auto_match toggle are
     * re-checked at every tick (the runScheduledSync() posture): a
     * configure() that turns the master enable off, clears the
     * token/username, or flips auto_match off while a tick is outstanding
     * ends the chain here — the backlog is dropped (event paths refuse new
     * items while unconfigured or auto_match-off anyway) and nothing
     * re-arms or dials (phlix-anilist-010).
     *
     * @return void
     */
    private function onDrainTick(): void
    {
        $this->drainArmed = false;

        if ($this->isConfigured() === false || $this->settings->autoMatch === false) {
            $this->enrichQueue = [];
            $this->enrichAttempts = [];
            $this->resetLookupMemo();

            return;
        }

        if ($this->connectionFailed === true) {
            // Auth circuit open (phlix-anilist-016): end the chain WITHOUT
            // re-dialing the refused bearer. The backlog cannot enrich behind
            // a dead token, and dropping it matches the established posture
            // of the gate closing mid-chain just above (later events
            // re-enqueue once an operator fix clears the latch). No re-arm —
            // a tripped circuit also stops the one-shot timer's per-second
            // no-op spin, not just the HTTP.
            $this->enrichQueue = [];
            $this->enrichAttempts = [];
            $this->resetLookupMemo();

            return;
        }

        // Page-sized drain (phlix-anilist-017): the tick's one budget claim
        // buys ONE dial carrying up to a full page of queued ids — the
        // one-id-per-dial walk crawled a 5000 backlog for ~83 minutes at the
        // budget floor. The slice starts at the queue head, so every
        // starvation and retry law below keeps holding the same head it
        // held before batching. The slice is O(page) (phlix-anilist-038):
        // array_slice copies the head page FIRST, so array_keys never
        // materialises the whole backlog's key list on every tick.
        $batchIds = array_keys(array_slice($this->enrichQueue, 0, AniListApi::MAX_BATCH_IDS, true));

        if ($batchIds === []) {
            $this->resetLookupMemo();

            return;
        }

        $wait = $this->claimBudgetSlot();
        if ($wait > 0.0) {
            // Shared-budget pause (phlix-anilist-011): the claim already
            // reserved the next slot for THIS page's dial, so each contended
            // claim costs the chain at most one spacing. Re-arm WITHOUT
            // popping and WITHOUT billing an attempt — starvation only pauses
            // chains; it never consumes a dialed item's retry budget.
            $this->armDrainTimer(max(self::ENRICH_INTERVAL_SEC, (int) ceil($wait)));

            return;
        }

        $retryDelay = $this->drainEnrichmentBatch($batchIds);

        if ($this->enrichQueue === []) {
            $this->resetLookupMemo();

            return;
        }

        $this->armDrainTimer($retryDelay);
    }

    /**
     * Drain one page of queued items through a single batched lookup dial.
     *
     * Each id walks a local pre-flight first — its row is resolved ONCE and
     * the resolved metadata is carried to the later UPDATE
     * (phlix-anilist-018) — and the ids still without a resolved entry are
     * grouped into one page of `idMal_in` ids dialed once. Definitive
     * answers, present or absent, land in the lookup memo the progress path
     * reads (M-ANILIST-15 shape unchanged: failures are never memoized).
     *
     * A failed dial is never laundered into misses (ANL-009): a thrown page
     * proves nothing about any id inside it, so the grouped items stay
     * queued under the established per-item bounded-retry law
     * ({@see self::noteDrainFailure()} — requeue with a warning, drop LOUDLY
     * only past MAX_DRAIN_ATTEMPTS, phlix-anilist-011/M-ANILIST-06). Items
     * whose local pre-flight threw (a broken host row read) fail the same
     * law, exactly as the single-item walk already applied it.
     *
     * @param list<string> $batchIds Queue-head slice, at most one page
     *
     * @return int The re-arm delay the following tick should honour
     */
    private function drainEnrichmentBatch(array $batchIds): int
    {
        $retryDelay = self::ENRICH_INTERVAL_SEC;

        /** @var array<int, list<array{item: string, metadata: array<string, mixed>}>> $pending */
        $pending = [];

        foreach ($batchIds as $mediaItemId) {
            // Bill the attempt up front: EVERY failure path below — including
            // a throwing local pre-flight — consumes the same bounded budget
            // the single-item walk billed before its dial.
            $attempts = ($this->enrichAttempts[$mediaItemId] ?? 0) + 1;
            $this->enrichAttempts[$mediaItemId] = $attempts;

            try {
                $prepared = $this->prepareEnrichmentItem($mediaItemId);
            } catch (\Throwable $e) {
                $retryDelay = $this->noteDrainFailure($mediaItemId, $e, $retryDelay);

                continue;
            }

            if ($prepared === null) {
                // Row vanished, or a logged no-dial skip (already enriched,
                // nothing carries a MAL id): decided without any dial.
                $this->popDrainedItem($mediaItemId);

                continue;
            }

            if (array_key_exists($prepared['mal_id'], $this->lookupMemo) === true) {
                // A definitive answer from this cycle's memo resolves locally;
                // the read refreshes the entry's LRU rank (phlix-anilist-035).
                $this->rememberLookupMemo($prepared['mal_id'], $this->lookupMemo[$prepared['mal_id']]);
                $this->enrichMediaItem($mediaItemId, $prepared['metadata']);
                $this->popDrainedItem($mediaItemId);

                continue;
            }

            $pending[$prepared['mal_id']][] = [
                'item' => $mediaItemId,
                'metadata' => $prepared['metadata'],
            ];
        }

        if ($pending === []) {
            return $retryDelay;
        }

        $malIds = array_keys($pending);

        try {
            $this->ensureApi();

            if ($this->api === null) {
                // ensureApi() seats the handle or throws; reaching a null
                // handle here would be a wiring fault, never an absence.
                throw new \LogicException('AniList: api handle missing after ensureApi');
            }

            $entries = $this->api->getMediaByMalIds($malIds);
            $this->noteApiSuccess();
        } catch (\Throwable $e) {
            if ($e instanceof AniListApiException) {
                $this->noteApiFailure($e);
            }

            $this->logger->warning('AniList: batched lookup failed; carried items stay queued for bounded retry', [
                'mal_ids' => $malIds,
                'error' => $e->getMessage(),
            ]);

            foreach ($malIds as $malId) {
                foreach ($pending[$malId] as $grouped) {
                    $retryDelay = $this->noteDrainFailure($grouped['item'], $e, $retryDelay);
                }
            }

            return $retryDelay;
        }

        foreach ($malIds as $malId) {
            // The page is a definitive answer for every id it was asked
            // about: a present entry memoizes as its BUILT PROJECTION (never
            // the raw MEDIA_FIELDS row — phlix-anilist-046), an absent one as
            // the not-found it is.
            $entry = $entries[$malId] ?? null;
            $this->rememberLookupMemo($malId, $entry === null ? null : $this->buildMetadataFromEntry($entry));

            foreach ($pending[$malId] as $grouped) {
                $this->enrichMediaItem($grouped['item'], $grouped['metadata']);
                $this->popDrainedItem($grouped['item']);
            }
        }

        return $retryDelay;
    }

    /**
     * Remove one settled item and its retry bill from the drain backlog.
     *
     * @param string $mediaItemId Media item UUID
     *
     * @return void
     */
    private function popDrainedItem(string $mediaItemId): void
    {
        unset($this->enrichQueue[$mediaItemId]);
        unset($this->enrichAttempts[$mediaItemId]);
    }

    /**
     * Apply the bounded-retry law to one drain failure: requeue with a
     * warning, or drop LOUDLY past MAX_DRAIN_ATTEMPTS (phlix-anilist-011,
     * M-ANILIST-06) — the same two outcomes, in the same words, the
     * single-item walk recorded.
     *
     * @param string $mediaItemId Media item UUID
     * @param \Throwable $e The fault that failed this item's drain
     * @param int $retryDelay The tick's running re-arm delay (raised on requeue)
     *
     * @return int The re-arm delay to honour afterwards
     */
    private function noteDrainFailure(string $mediaItemId, \Throwable $e, int $retryDelay): int
    {
        $attempts = $this->enrichAttempts[$mediaItemId] ?? 0;

        if ($attempts >= self::MAX_DRAIN_ATTEMPTS) {
            // Bounded drop, announced LOUDLY: the item spent its whole
            // retry budget dialing. The old pop-before-work law lost it
            // on the FIRST failure — event fired once, never retried.
            $this->popDrainedItem($mediaItemId);
            $this->logger->warning('AniList: enrichment item dropped after exhausted retries', [
                'error' => $e->getMessage(),
                'media_item_id' => $mediaItemId,
                'attempts' => $attempts,
                'queue_size' => count($this->enrichQueue),
            ]);

            return $retryDelay;
        }

        $this->logger->warning('AniList: enrichment dial failed; item stays queued for bounded retry', [
            'error' => $e->getMessage(),
            'media_item_id' => $mediaItemId,
            'attempt' => $attempts,
        ]);

        return min(
            self::MAX_DRAIN_RETRY_DELAY_SEC,
            self::ENRICH_INTERVAL_SEC * $attempts
        );
    }

    /**
     * Local pre-flight for one queued enrichment item: resolve its row and
     * report what the drain walk should do next — no dial, no write.
     *
     * Returns the item's MAL id beside the resolved row's metadata — the
     * CARRIED row, so the caller's later work never re-fetches what this
     * read already answered (phlix-anilist-018) — or null when the item
     * should leave the queue without a dial: the row vanished, the item is
     * already enriched, or nothing carries a MAL id. The skip reasons log
     * here, in the single-item walk's words.
     *
     * @param string                   $mediaItemId Media item UUID
     * @param array<string, mixed>|null $carriedMetadata Metadata of a row already resolved upstream (never re-read)
     *
     * @return array{mal_id: int, metadata: array<string, mixed>}|null
     */
    private function prepareEnrichmentItem(string $mediaItemId, ?array $carriedMetadata = null): ?array
    {
        if ($carriedMetadata !== null) {
            // The row is already in hand; only the MAL id is re-derived.
            $carriedMalId = $carriedMetadata['mal_id'] ?? null;

            if (is_int($carriedMalId) === true) {
                return ['mal_id' => $carriedMalId, 'metadata' => $carriedMetadata];
            }

            return null;
        }

        $mediaItem = $this->findMediaItem($mediaItemId);
        if ($mediaItem === null) {
            return null;
        }

        // Already-enriched pre-check (phlix-anilist-047): a re-fired
        // MediaItemAdded (rescan, re-add) for an item this plugin already
        // matched pops with ZERO AniList dials — the anilist_id metadata
        // key is written only by the successful path below, so its
        // presence proves a past enrichment, and the local read costs
        // nothing beside the network lookup it skips.
        if (is_int($mediaItem->metadata['anilist_id'] ?? null)) {
            $this->logger->debug('AniList: media item already enriched, skipping dial', [
                'media_item_id' => $mediaItemId,
                'anilist_id' => $mediaItem->metadata['anilist_id'],
            ]);
            return null;
        }

        $externalId = $this->findExternalId($mediaItem);
        if ($externalId === null) {
            $this->logger->debug('AniList: no external ID found for media item', [
                'media_item_id' => $mediaItemId,
                // Filesystem-derived like the remote fields: it gets the
                // same single-line scrub before reaching the log stream
                // (phlix-anilist-039).
                'name' => self::printableForLog($mediaItem->name),
            ]);
            return null;
        }

        return ['mal_id' => $externalId, 'metadata' => $mediaItem->metadata];
    }

    /**
     * Push a resolved progress write onto the bounded backlog and ensure the
     * throttled drain timer is running (phlix-anilist-006).
     *
     * Coalescing law: one slot per AniList media ID, newest episode wins.
     * Successive stops of the same series describe one forward walk, so
     * draining each separately would re-probe and re-save progress the remote
     * monotonic guard in {@see syncProgressToAniList()} would (correctly)
     * refuse anyway — the coalesce keeps the backlog honest about how many
     * DISTINCT series are pending.
     *
     * Admission law (phlix-anilist-055): a progress write must name at least
     * episode 1. A 0 or negative episode_number on a completed stop is corrupt
     * metadata, and SaveMediaListEntry persists whatever it is sent — the old
     * unclamped path let such values clobber real remote progress. The queue
     * refuses them loudly (the -051 law: progress losses must be visible) and
     * {@see AniListApi::saveEpisodeProgress()} floors the wire as a belt.
     */
    private function enqueueProgressSync(int $anilistId, int $episodeNumber): void
    {
        if ($episodeNumber < 1) {
            $this->logger->warning('AniList: progress write refused — episode number below 1', [
                'anilist_id' => $anilistId,
                'episode' => $episodeNumber,
            ]);

            return;
        }

        if (array_key_exists($anilistId, $this->progressQueue)) {
            $this->progressQueue[$anilistId] = max(
                $this->progressQueue[$anilistId],
                $episodeNumber
            );
            $this->armProgressDrainTimer();

            return;
        }

        if (count($this->progressQueue) >= self::MAX_PROGRESS_QUEUE) {
            $this->logger->warning('AniList: progress queue full, dropping write', [
                'anilist_id' => $anilistId,
                'episode' => $episodeNumber,
                'queue_size' => count($this->progressQueue),
            ]);

            return;
        }

        $this->progressQueue[$anilistId] = $episodeNumber;
        $this->armProgressDrainTimer();
    }

    /**
     * Arm the throttled one-shot progress drain (armDrainTimer() shape).
     *
     * One chain at a time: while {@see self::$progressDrainArmed} is set the
     * tick owns pacing. The closure captures the shared
     * {@see self::$drainGeneration}; onDisable() bumps it once and BOTH
     * outstanding chains go stale together, so a stale tick never dials AniList
     * after a disable or steals the armed flag from a live sibling chain.
     * A failed arm leaves the backlog queued: the next enqueue re-arms.
     *
     * @param int $delaySeconds re-arm delay, the floor interval by default;
     *                          raised for bounded-retry backoff
     *                          (phlix-anilist-011)
     */
    private function armProgressDrainTimer(int $delaySeconds = self::PROGRESS_INTERVAL_SEC): void
    {
        if ($this->progressDrainArmed) {
            return;
        }

        $generation = $this->drainGeneration;
        $armed = $this->addOneShotTimer($delaySeconds, function () use ($generation): void {
            if ($generation !== $this->drainGeneration) {
                return;
            }

            $this->onProgressDrainTick();
        });

        if ($armed === true) {
            $this->progressDrainArmed = true;

            return;
        }

        $this->logger->debug('AniList: progress timer unavailable, deferring drain');
    }

    /**
     * Run one progress-drain tick: dial a single queued series, then re-arm
     * while the backlog remains (onDrainTick() shape; the one-shot re-arm law
     * and the throwing-item guard both carry over).
     *
     * The SYNC gate — not merely isConfigured() — is re-read at every tick:
     * progress write-back belongs to the sync path, so a settings change that
     * closes sync (or the master enable) ends this chain and drops its backlog
     * instead of holding writes hostage to a closed gate.
     *
     * Requeue-before-pop law (phlix-anilist-011): the entry is dialed first
     * and only removed on a DONE outcome; a FAILED entry stays at the head
     * for a bounded number of retries (then a LOUD drop), and a DEFERRED one
     * stays un-billed for the next tick — the old shape unset the entry
     * before dialing, so a 429-exhausted ladder lost the write with the
     * event already fired once and nothing left to retry.
     */
    private function onProgressDrainTick(): void
    {
        $this->progressDrainArmed = false;

        if ($this->syncGateOpen() === false) {
            $this->progressQueue = [];
            $this->progressAttempts = [];

            return;
        }

        if ($this->connectionFailed === true) {
            // Auth circuit open (phlix-anilist-016): the drop-without-re-arm
            // posture of onDrainTick() for the progress backlog — a refused
            // bearer cannot accept writes, and the next playback stop
            // re-enqueues the newest episode after an operator fix.
            $this->progressQueue = [];
            $this->progressAttempts = [];

            return;
        }

        $anilistId = array_key_first($this->progressQueue);
        if ($anilistId === null) {
            return;
        }

        $episodeNumber = $this->progressQueue[$anilistId];

        try {
            $outcome = $this->syncProgressToAniList($anilistId, $episodeNumber);
        } catch (\Throwable $e) {
            // The ladder reports its own outcomes; escaping to here is the
            // chain's last defense — it counts as a dialed failure so the
            // bounded-retry law still applies to the entry.
            $this->logger->warning('AniList: progress queue drain failed', [
                'error' => $e->getMessage(),
                'queue_size' => count($this->progressQueue),
            ]);
            $outcome = self::PROGRESS_FAILED;
        }

        $retryDelay = self::PROGRESS_INTERVAL_SEC;
        if ($outcome === self::PROGRESS_DONE) {
            unset($this->progressQueue[$anilistId], $this->progressAttempts[$anilistId]);
        } elseif ($outcome === self::PROGRESS_FAILED) {
            $attempts = ($this->progressAttempts[$anilistId] ?? 0) + 1;
            $this->progressAttempts[$anilistId] = $attempts;
            if ($attempts >= self::MAX_DRAIN_ATTEMPTS) {
                unset($this->progressQueue[$anilistId], $this->progressAttempts[$anilistId]);
                $this->logger->warning('AniList: progress write dropped after exhausted retries', [
                    'anilist_id' => $anilistId,
                    'episode' => $episodeNumber,
                    'attempts' => $attempts,
                    'queue_size' => count($this->progressQueue),
                ]);
            } else {
                $this->logger->warning('AniList: progress write failed; entry stays queued for bounded retry', [
                    'anilist_id' => $anilistId,
                    'episode' => $episodeNumber,
                    'attempt' => $attempts,
                ]);
                $retryDelay = min(
                    self::MAX_DRAIN_RETRY_DELAY_SEC,
                    self::PROGRESS_INTERVAL_SEC * $attempts
                );
            }
        }
        // PROGRESS_DEFERRED (the shared budget paused the pairing check or a
        // ladder dial): the entry stays queued and un-billed; the plain floor
        // interval below is already longer than one spacing, so the next tick
        // re-claims.

        if ($this->progressQueue === []) {
            return;
        }

        $this->armProgressDrainTimer($retryDelay);
    }

    /**
     * Handle playback stop — queue an AniList progress write if completed.
     *
     * Every guard below is LOCAL (config flags, one repository read, and at
     * most one read of the drain cycle's mal_id lookup memo). The
     * outbound probe+mutation ladder is never dialed from this handler — it
     * runs inside the request-serving worker, where even one bounded blocking
     * transport call would stall request serving for seconds and the full
     * retry ladder for minutes (phlix-anilist-006). The resolved write goes
     * onto the coalesced progress backlog instead.
     *
     * @param PlaybackStopped $event The playback stopped event
     *
     * @return void
     */
    public function onPlaybackStopped(PlaybackStopped $event): void
    {
        if (!$this->isConfigured()) {
            return;
        }

        if ($this->settings->syncEnabled === false) {
            return;
        }

        if (!$event->reachedEnd) {
            return;
        }

        $mediaItem = $this->findMediaItem($event->mediaItemId);
        if ($mediaItem === null) {
            return;
        }

        if ($mediaItem->type !== 'episode') {
            return;
        }

        // The host scanner's canonical key is `episode` (and it may arrive
        // as a numeric string, MediaScanner's own is_numeric admission);
        // `episode_number` is only ever stamped by the sibling anidb plugin,
        // so requiring it made this flagship write-back silently inert on
        // every deployment without anidb (phlix-anilist-001). Canonical key
        // first, secondary spelling after; either wins as an int or a
        // numeric string. A stop carrying neither is loud — an invisible
        // lost write is indistinguishable from a disabled feature, the
        // phlix-anilist-051 law applied to this guard.
        $episodeNumber = null;
        foreach (['episode', 'episode_number'] as $episodeKey) {
            $episodeCandidate = $mediaItem->metadata[$episodeKey] ?? null;
            if (is_numeric($episodeCandidate)) {
                $episodeNumber = (int) $episodeCandidate;

                break;
            }
        }
        if ($episodeNumber === null) {
            $this->logger->warning('AniList: no episode number on media item, skipping progress sync', [
                'media_item_id' => $event->mediaItemId,
            ]);

            return;
        }

        // Resolve the AniList media id locally: the item's own stamped
        // anilist_id wins; an un-enriched item falls back to the per-cycle
        // mal_id lookup memo (a pure array read — reading it never dials
        // AniList, phlix-anilist-006). The skip is loud: it used to be a
        // silent debug line, so progress lost to an unmappable stop was
        // invisible (phlix-anilist-051). A memo hit is the normal success
        // leg, not a degraded one, and stays at debug (phlix-anilist-040).
        $anilistId = $mediaItem->metadata['anilist_id'] ?? null;
        $malId = $mediaItem->metadata['mal_id'] ?? null;

        if (is_int($anilistId) === false && is_int($malId)) {
            $anilistId = $this->anilistIdFromMemo($malId);
            if (is_int($anilistId)) {
                $this->logger->debug('AniList: progress write resolved from mal_id lookup memo', [
                    'media_item_id' => $event->mediaItemId,
                    'mal_id' => $malId,
                    'anilist_id' => $anilistId,
                ]);
            }
        }

        if (is_int($anilistId) === false) {
            $this->logger->warning('AniList: no anilist_id on media item, skipping progress sync', [
                'media_item_id' => $event->mediaItemId,
                'mal_id' => is_int($malId) ? $malId : null,
            ]);
            return;
        }

        // phlix-anilist-006: nothing dials AniList from an event path. The
        // resolved write goes on the bounded coalesced backlog and the
        // throttled drain timer performs the probe+mutation ladder.
        $this->enqueueProgressSync($anilistId, $episodeNumber);
    }

    /**
     * Enrich a media item with AniList metadata — the single-item walk.
     *
     * When the drain batch already resolved this item's row, its metadata
     * rides in as `$carriedMetadata` and the walk never re-reads it
     * (phlix-anilist-018). The composition stays intact for direct
     * callers: pre-flight, one lookup (memo-checked), gap-fill UPDATE.
     *
     * @param string $mediaItemId Media item UUID
     * @param array<string, mixed>|null $carriedMetadata Metadata of a row already resolved upstream (never re-read)
     *
     * @return void
     */
    private function enrichMediaItem(string $mediaItemId, ?array $carriedMetadata = null): void
    {
        $prepared = $this->prepareEnrichmentItem($mediaItemId, $carriedMetadata);
        if ($prepared === null) {
            return;
        }

        $externalId = $prepared['mal_id'];

        $metadata = $this->lookupAniListMetadata($externalId);
        if ($metadata === null) {
            $this->logger->debug('AniList: no entry found for external ID', [
                'media_item_id' => $mediaItemId,
                'external_id' => $externalId,
            ]);
            return;
        }

        $this->updateMediaItemMetadata($mediaItemId, $metadata, false, $prepared['metadata']);

        // Log the SCRUBBED stored projection, not the raw entry field:
        // AniList titles are upstream user-editable and the raw value can
        // carry bidi/control characters that spoof text wherever the log
        // renders (the storage copy already went through scrubRemoteText());
        // the log copy is additionally length-capped for display.
        $this->logger->info('AniList: enriched media item', [
            'media_item_id' => $mediaItemId,
            'anilist_id' => $metadata['anilist_id'],
            'title' => self::titleForLog(self::optionalString($metadata['title_romaji'])),
        ]);
    }

    /**
     * Find an external ID (MyAnimeList ID) from a media item.
     *
     * @param MediaItem $mediaItem The media item to check
     *
     * @return int|null The MAL ID if found
     */
    private function findExternalId(MediaItem $mediaItem): ?int
    {
        $malId = $mediaItem->metadata['mal_id'] ?? null;
        if (is_int($malId)) {
            return $malId;
        }

        return null;
    }

    /**
     * Resolve the built metadata projection for a MyAnimeList ID.
     *
     * The body only ever resolves `mal_id` values via getMediaByMalId(); the
     * former `$type` parameter and the "or AniList ID" claim in the old docblock
     * were never honored and are gone. Definitive answers are memoized AS the
     * projection (phlix-anilist-046): the drain cycle retains the capped,
     * scrubbed shape every consumer reads, never the raw MEDIA_FIELDS row.
     *
     * @param int $externalId MyAnimeList ID (from the item's `mal_id` metadata)
     *
     * @return array<string, mixed>|null The built projection, a definitive
     *         not-found as null, or null when nothing could be resolved
     *         (missing handle, transport failure)
     */
    private function lookupAniListMetadata(int $externalId): ?array
    {
        if ($this->api === null) {
            return null;
        }

        // Within one drain cycle an ID resolves once (M-ANILIST-15):
        // array_key_exists (not ??) so a memoized definitive not-found
        // (null) hit still counts.
        if (array_key_exists($externalId, $this->lookupMemo) === true) {
            $projection = $this->lookupMemo[$externalId];
            // The hit refreshes the entry's LRU rank (phlix-anilist-035).
            $this->rememberLookupMemo($externalId, $projection);

            return $projection;
        }

        try {
            $entry = $this->api->getMediaByMalId($externalId);
            $this->noteApiSuccess();
            $projection = $entry === null ? null : $this->buildMetadataFromEntry($entry);
            $this->rememberLookupMemo($externalId, $projection);

            return $projection;
        } catch (AniListApiException $e) {
            $this->noteApiFailure($e);
            $this->logger->warning('AniList: failed to look up entry by MAL id', [
                'mal_id' => $externalId,
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * Read a previously memoized AniList media id for a MAL id — local only.
     *
     * Coexists with the phlix-anilist-006 event-path law: this consults the
     * per-drain-cycle lookup memo as a pure array read and NEVER dials the
     * API, so a stop event can reuse an id the enrichment path already
     * resolved without introducing a blocking transport call. Every miss
     * (no projection, definitive not-found, or a projection without an
     * integer anilist_id) answers null and the caller decides how loudly to
     * report the loss (phlix-anilist-051).
     *
     * @param int $malId MyAnimeList ID from the item's metadata
     *
     * @return int|null The memoized AniList media id, or null
     */
    private function anilistIdFromMemo(int $malId): ?int
    {
        $projection = $this->lookupMemo[$malId] ?? null;
        if (is_array($projection) === false) {
            return null;
        }

        $id = $projection['anilist_id'] ?? null;

        return is_int($id) ? $id : null;
    }

    /**
     * Drop the per-drain-cycle mal_id lookup memo.
     *
     * Called by the drain timer once the queue runs dry, and when the chain is
     * ended (onDisable() / an unconfigured tick), so the next enrichment burst
     * resolves fresh (M-ANILIST-15).
     *
     * @return void
     */
    private function resetLookupMemo(): void
    {
        $this->lookupMemo = [];
    }

    /**
     * Insert or refresh one lookup-memo entry, holding the memo under its cap.
     *
     * PHP arrays keep insertion order, so re-inserting a key moves it to the
     * tail (most-recently-used) and the head is always the least-recently-used
     * id. Past {@see self::LOOKUP_MEMO_CAP} the head is evicted on each new
     * write (phlix-anilist-035): a long drain cycle keeps the working set of
     * the current window instead of every id it ever resolved. Eviction only
     * costs a later re-resolve — it never launders a definitive answer into
     * anything, and the coalescing laws (one dial per shared id, hits never
     * re-dial) hold unchanged under the cap.
     *
     * @param int $malId MyAnimeList ID
     * @param array<string, mixed>|null $projection The built projection, or
     *        null for a definitive not-found
     *
     * @return void
     */
    private function rememberLookupMemo(int $malId, ?array $projection): void
    {
        unset($this->lookupMemo[$malId]);
        $this->lookupMemo[$malId] = $projection;

        if (count($this->lookupMemo) > self::LOOKUP_MEMO_CAP) {
            $head = array_key_first($this->lookupMemo);
            if ($head !== null) {
                unset($this->lookupMemo[$head]);
            }
        }
    }

    /**
     * Build a metadata array from an AniList entry.
     *
     * Every stored remote string passes the scrub-then-cap boundary
     * ({@see self::storedText()}, {@see self::descriptionText()},
     * {@see self::httpsUrlOrNull()}): the 8 MiB response ceiling alone let a
     * single field carry megabytes into metadata_json (phlix-anilist-014).
     * This built projection — not the raw row — is also what the drain-cycle
     * lookup memo retains (phlix-anilist-046).
     *
     * @param array<array-key, mixed> $entry AniList media entry (raw decoded
     *        graph payload: every read below is guarded, the shape is not
     *        trusted)
     *
     * @return array<string, mixed> Metadata key-value array
     */
    private function buildMetadataFromEntry(array $entry): array
    {
        $title = self::fragment($entry['title'] ?? null);
        $coverImage = self::fragment($entry['coverImage'] ?? null);

        return [
            'anilist_id' => is_int($entry['id'] ?? null) ? $entry['id'] : null,
            'mal_id' => is_int($entry['idMal'] ?? null) ? $entry['idMal'] : null,
            'title_romaji' => self::storedTitle($title['romaji'] ?? null),
            'title_english' => self::storedTitle($title['english'] ?? null),
            'title_native' => self::storedTitle($title['native'] ?? null),
            'description' => self::scrubRemoteText(self::descriptionText($entry['description'] ?? null)),
            'average_score' => is_int($entry['averageScore'] ?? null) ? $entry['averageScore'] : null,
            'popularity' => is_int($entry['popularity'] ?? null) ? $entry['popularity'] : null,
            'favourites' => is_int($entry['favourites'] ?? null) ? $entry['favourites'] : null,
            'genres' => self::stringListOrEmpty($entry['genres'] ?? null),
            'format' => self::storedEnum($entry['format'] ?? null),
            'status' => self::storedEnum($entry['status'] ?? null),
            'episodes' => is_int($entry['episodes'] ?? null) ? $entry['episodes'] : null,
            'duration' => is_int($entry['duration'] ?? null) ? $entry['duration'] : null,
            'chapters' => is_int($entry['chapters'] ?? null) ? $entry['chapters'] : null,
            'volumes' => is_int($entry['volumes'] ?? null) ? $entry['volumes'] : null,
            'season' => self::storedEnum($entry['season'] ?? null),
            'season_year' => is_int($entry['seasonYear'] ?? null) ? $entry['seasonYear'] : null,
            'cover_image_large' => self::httpsUrlOrNull(self::optionalString($coverImage['large'] ?? null)),
            'cover_image_extralarge' => self::httpsUrlOrNull(self::optionalString($coverImage['extraLarge'] ?? null)),
            'banner_image' => self::httpsUrlOrNull(self::optionalString($entry['bannerImage'] ?? null)),
            'start_date' => $this->parseFuzzyDate($entry['startDate'] ?? null, 'startDate'),
            'end_date' => $this->parseFuzzyDate($entry['endDate'] ?? null, 'endDate'),
            'next_airing_episode' => $this->parseNextAiringEpisode($entry['nextAiringEpisode'] ?? null),
        ];
    }

    /**
     * Narrow a nested remote object fragment (`title`, `coverImage`) to an
     * array at the trust boundary.
     *
     * The entry's sub-objects arrive as mixed json_decode values; reading
     * `['romaji']` / `['large']` straight off them was offset access on
     * mixed (five baseline suppressions). Same posture as
     * AniListApi::readMedia(): NARROW instead of annotate. A missing, null
     * or non-array fragment answers as the empty array (a list passes
     * through; its named-member reads miss), so every member read below
     * falls through to null exactly as an absent field did.
     *
     * @param mixed $value Raw fragment decoded from the AniList response
     *
     * @return array<array-key, mixed>
     */
    private static function fragment(mixed $value): array
    {
        return is_array($value) === true ? $value : [];
    }

    /**
     * Narrow a raw remote value to string-or-null at the trust boundary.
     *
     * @param mixed $value Raw value decoded from the AniList response
     *
     * @return string|null
     */
    private static function optionalString(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    /**
     * Reduce a remote (asHtml: false) description to plain text.
     *
     * Markup is stripped, the result is truncated to 2000 characters, and a
     * value that cannot be decoded is dropped rather than stored raw.
     *
     * @param mixed $value Raw remote `description` value
     *
     * @return string|null
     */
    private static function descriptionText(mixed $value): ?string
    {
        if (is_string($value) === false) {
            return null;
        }

        $plain = preg_replace('/<[^>]+>/', '', $value);

        return $plain === null ? null : mb_substr($plain, 0, 2000);
    }

    /**
     * Scrub C0/C1 and bidi control characters out of a remote display string.
     *
     * AniList titles and descriptions are upstream user-editable content;
     * invisible control or right-to-left override characters are payload that
     * can spoof text wherever the stored value renders. Tab/LF/CR survive;
     * undecodable input is dropped rather than stored raw.
     *
     * @param string|null $value Already-narrowed string candidate
     *
     * @return string|null
     */
    private static function scrubRemoteText(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $scrubbed = preg_replace(
            '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{0080}-\x{009F}'
            . '\x{200E}-\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]/u',
            '',
            $value
        );

        return is_string($scrubbed) ? $scrubbed : null;
    }

    /**
     * Trust-boundary for stored remote display strings: scrub, then cap.
     *
     * The scrub runs first — it can only shorten — so the value that passes
     * the field ceiling is both control/bidi-free and length-bounded. An
     * undecodable value is dropped whole (the scrub answers null) rather
     * than stored raw. Titles, enum-backed fields and genres all enter
     * metadata_json through here (phlix-anilist-014).
     *
     * @param string|null $value Already-narrowed string candidate
     * @param int $maxChars Field ceiling in characters
     *
     * @return string|null
     */
    private static function storedText(?string $value, int $maxChars): ?string
    {
        $scrubbed = self::scrubRemoteText($value);

        if ($scrubbed === null) {
            return null;
        }

        return mb_strlen($scrubbed) > $maxChars ? mb_substr($scrubbed, 0, $maxChars) : $scrubbed;
    }

    /**
     * Stored-title boundary: narrow, scrub, cap (phlix-anilist-014).
     *
     * @param mixed $value Raw remote title member
     *
     * @return string|null
     */
    private static function storedTitle(mixed $value): ?string
    {
        return self::storedText(self::optionalString($value), self::MAX_STORED_TITLE_CHARS);
    }

    /**
     * Enum-backed display-field boundary (format/status/season): narrow,
     * scrub, cap (phlix-anilist-014).
     *
     * @param mixed $value Raw remote field value
     *
     * @return string|null
     */
    private static function storedEnum(mixed $value): ?string
    {
        return self::storedText(self::optionalString($value), self::MAX_STORED_ENUM_CHARS);
    }

    /**
     * Project a scrubbed remote title for one log line.
     *
     * Input is the value the storage copy already scrubbed (control/bidi
     * families removed); this only adds the display cap and the missing
     * placeholder the old raw-field fallback provided.
     */
    private static function titleForLog(?string $scrubbedTitle): string
    {
        if ($scrubbedTitle === null || $scrubbedTitle === '') {
            return 'unknown';
        }

        return self::boundedForLog($scrubbedTitle);
    }

    /**
     * Project the admin-supplied AniList username for one log line.
     *
     * {@see AniListSettings::fromArray()} already refuses a dirty username
     * at the parse boundary; this is the log-site half for consumers that
     * construct settings directly. The scrub, line-break strip and cap all
     * live in {@see self::printableForLog()}.
     */
    private static function usernameForLog(string $username): string
    {
        return self::printableForLog($username);
    }

    /**
     * Project an arbitrary string as a single-line, log-safe value.
     *
     * The shared log scrub: control/bidi families (including the raw DEL
     * byte) go through {@see self::scrubRemoteText()}; the tab/LF/CR that
     * helper keeps for stored prose are dropped here — a line break in a
     * log value forges a line — and the result is capped by
     * {@see self::boundedForLog()}.
     */
    private static function printableForLog(string $value): string
    {
        $scrubbed = str_replace(["\r", "\n", "\t"], '', self::scrubRemoteText($value) ?? '');

        return self::boundedForLog($scrubbed);
    }

    /**
     * Render a remote answer (mutation result, decoded payload fragment) for
     * a log line as a bounded string.
     *
     * json_encode escapes most C0 control characters, but DEL (0x7F) passes
     * through the encoder raw — some log consumers treat it as a delete
     * command — so the encoded form still runs through the shared
     * {@see self::printableForLog()} scrub, which also drops any stray line
     * breaks and applies the cap that bounds the flood axis. An
     * unserializable value is named, never imploded into empty prose.
     *
     * A payload beyond MAX_LOG_ENCODE_BYTES never reaches the encoder:
     * the size guard runs the bounded walk first and the line logs the
     * '<oversized>' marker instead of the full encode (anilist-026).
     *
     * @param array<array-key, mixed> $value Remote-derived array
     */
    private static function remoteJsonForLog(array $value): string
    {
        if (self::logPayloadOversized($value) === true) {
            return '<oversized>';
        }

        $encoded = json_encode($value);

        return self::printableForLog(is_string($encoded) === true ? $encoded : '(unserializable)');
    }

    /**
     * Decide whether a remote payload would overflow the encode budget
     * — measured on a bounded walk, never on the encoded string.
     *
     * Sums a rough per-element byte estimate (key text, string-leaf
     * bytes, a fixed allowance for the other scalars plus JSON
     * punctuation) and stops at the first byte past the ceiling: the
     * walk costs at most the budget, never the whole flood. The
     * estimate is a guard, not a serializer — the scrub-then-cap
     * ordering in printableForLog() still does the bounding (ANL-6).
     *
     * @param array<array-key, mixed> $value Remote-derived array
     */
    private static function logPayloadOversized(array $value): bool
    {
        /** @var list<array<array-key, mixed>> $stack */
        $stack = [$value];
        $bytes = 0;

        while ($stack !== []) {
            /** @var array<array-key, mixed> $frame */
            $frame = array_pop($stack);
            foreach ($frame as $key => $element) {
                $bytes += strlen((string) $key) + 8;

                if (is_array($element) === true) {
                    $stack[] = $element;
                } elseif (is_string($element) === true) {
                    $bytes += strlen($element) + 4;
                } else {
                    $bytes += 8;
                }

                if ($bytes > self::MAX_LOG_ENCODE_BYTES) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Cut a printable projection to the log ceiling, marking the cut.
     */
    private static function boundedForLog(string $text): string
    {
        return mb_strlen($text) > self::MAX_LOG_FIELD_CHARS
            ? mb_substr($text, 0, self::MAX_LOG_FIELD_CHARS) . '[truncated]'
            : $text;
    }

    /**
     * Element-wise parse of a remote string list (AniList `genres`).
     *
     * JSON gives no guarantees about list element types; non-strings are
     * dropped so a malformed payload cannot inject typed garbage into
     * metadata_json. Each surviving element passes the same
     * {@see self::storedText()} scrub-and-cap as titles: genres are
     * enum-backed upstream, but the plugin does not vouch for that contract
     * at the trust boundary (ANL-15). The walk stops at
     * {@see self::MAX_STORED_GENRES} elements, bounding a flood-shaped list
     * without draining it (phlix-anilist-014).
     *
     * @param mixed $value Raw remote array-or-nothing value
     *
     * @return list<string>
     */
    private static function stringListOrEmpty(mixed $value): array
    {
        if (is_array($value) === false) {
            return [];
        }

        $list = [];
        foreach ($value as $item) {
            $stored = self::storedText(self::optionalString($item), self::MAX_STORED_GENRE_CHARS);
            if ($stored === null) {
                continue;
            }

            $list[] = $stored;
            if (count($list) >= self::MAX_STORED_GENRES) {
                break;
            }
        }

        return $list;
    }

    /**
     * Accept remote image URLs only as scrubbed, validated, capped `https:`.
     *
     * Covers and banners are rendered by the SPA and fetched by clients; an
     * `http:`, `javascript:` or unknown-scheme value from the API is not a
     * URL this plugin will vouch for. The old scheme-only match read
     * `parse_url(..., PHP_URL_SCHEME)` off the RAW string and stored it
     * unscrubbed (phlix-anilist-036): "https://" followed by zero-width or
     * bidi characters passed the check, and opaque `https:<text>` forms
     * slipped through as "urls". The boundary is now, in order: the byte
     * ceiling (an over-ceiling URL is storage-flood noise, rejected whole,
     * never truncated), the shared control/bidi scrub (invisible payload is
     * REMOVED — whatever still parses as a clean https URL is legitimate
     * text that passed through), FILTER_VALIDATE_URL (opaque and malformed
     * forms answer false), and finally the https scheme.
     *
     * @param string|null $value Already-narrowed string candidate
     *
     * @return string|null
     */
    private static function httpsUrlOrNull(?string $value): ?string
    {
        if ($value === null || strlen($value) > self::MAX_STORED_URL_BYTES) {
            return null;
        }

        $scrubbed = self::scrubRemoteText($value);

        if ($scrubbed === null || filter_var($scrubbed, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        return parse_url($scrubbed, PHP_URL_SCHEME) === 'https' ? $scrubbed : null;
    }

    /**
     * Parse an AniList FuzzyDate into a trusted shape before it is stored.
     *
     * Accepted: an array whose `year`/`month`/`day` sub-keys are each int or
     * null (AniList sends partial dates with null components). A string, a
     * non-array blob, or non-int components are contract violations: the field
     * is logged away and stored as null, never raw. A present `year` must
     * also lie inside the plausible-era window: `is_int()` alone let
     * 999999999 through, and a year outside it is noise no date consumer
     * downstream can build (phlix-anilist-025).
     *
     * @param mixed $value Raw remote `startDate`/`endDate` value
     * @param string $field Field name for the debug log
     *
     * @return array{year: int|null, month: int|null, day: int|null}|null
     */
    private function parseFuzzyDate(mixed $value, string $field): ?array
    {
        if (is_array($value) === true) {
            $year = $value['year'] ?? null;
            $month = $value['month'] ?? null;
            $day = $value['day'] ?? null;

            $componentsValid = (is_int($year) || $year === null)
                && (is_int($month) || $month === null)
                && (is_int($day) || $day === null);

            $yearInBounds = $year === null
                || ($year >= self::MIN_STORED_DATE_YEAR && $year <= self::MAX_STORED_DATE_YEAR);

            if (
                $componentsValid === true
                && $yearInBounds === true
                && ($year !== null || $month !== null || $day !== null)
            ) {
                return ['year' => $year, 'month' => $month, 'day' => $day];
            }
        }

        if ($value !== null) {
            $this->logger->debug('AniList: rejecting malformed date field', ['field' => $field]);
        }

        return null;
    }

    /**
     * Parse the selected `nextAiringEpisode` fields into a trusted shape.
     *
     * The queries fetch exactly `{ episode airingAt }`; anything else arriving
     * under that key is a contract violation and is dropped, not stored.
     * `airingAt` is additionally clamped to a representable Unix timestamp:
     * a negative or above-2^31-1 int passes is_int() but is not an airing
     * time any consumer can format (phlix-anilist-025).
     *
     * @param mixed $value Raw remote `nextAiringEpisode` value
     *
     * @return array{episode: int, airingAt: int}|null
     */
    private function parseNextAiringEpisode(mixed $value): ?array
    {
        if (is_array($value) === true) {
            $episode = $value['episode'] ?? null;
            $airingAt = $value['airingAt'] ?? null;

            if (
                is_int($episode) === true
                && is_int($airingAt) === true
                && $airingAt >= 0
                && $airingAt <= self::MAX_STORED_AIRING_AT
            ) {
                return ['episode' => $episode, 'airingAt' => $airingAt];
            }
        }

        if ($value !== null) {
            $this->logger->debug('AniList: rejecting malformed nextAiringEpisode payload');
        }

        return null;
    }

    /**
     * Read a host row's current metadata as a write-back merge baseline.
     *
     * Contract note (phlix-anilist-009 / S-anilist-010): the host hydrates the
     * `metadata_json` blob into the `metadata` key (ItemRepository::hydrateItem
     * — findById(), findByMetadataField() and the set-lookup seam all answer
     * hydrated rows), and EVERY metadata write this plugin makes replaces the
     * WHOLE `metadata_json` column with its merged array. The baseline is only
     * safe when it is the row's true current state, so a row whose `metadata`
     * is absent or not a decoded array — shaped `{metadata_json: string}`
     * (the blob exists but was never decoded) or carrying a JSON-scalar blob
     * that hydrated to a non-array — hides canonical keys this writer must
     * preserve and answers null: the caller refuses the write-back rather
     * than treating the unknown state as empty, because a merge against an
     * assumed-empty baseline would clobber exactly what the blob was holding.
     * A decoded EMPTY array is not this case — it is a genuinely empty blob,
     * and merges against it normally.
     *
     * @param array<string, mixed> $row Hydrated host row
     *
     * @return array<string, mixed>|null The decoded metadata, or null when the
     *                                   row carries no decoded metadata array
     */
    private static function readableRowMetadata(array $row): ?array
    {
        $metadata = $row['metadata'] ?? null;

        return is_array($metadata) === true ? $metadata : null;
    }

    /**
     * Update a media item's metadata in the repository.
     *
     * @param string $mediaItemId Media item UUID
     * @param array<string, mixed> $metadata New metadata to merge
     * @param bool $incomingWins When true the incoming values are authoritative
     *        and overwrite existing keys (watchlist ticks for their own
     *        namespace); when false the merge is gap-fill, never clobbering a
     *        value written by a higher-priority source (enrichment default).
     *        Empty incoming values never clear in either mode.
     * @param array<string, mixed>|null $carriedMetadata A row this writer already
     *        resolved upstream (the drain walk, the watchlist resolve): its metadata
     *        IS the current state, so the re-fetch is skipped
     *        (phlix-anilist-018) — one less DB round trip per write. Carriers pass
     *        the decoded array from {@see self::readableRowMetadata()}; a row that
     *        has none refuses at the carry site and never rides in as empty.
     * @param list<string> $clearKeys Keys to REMOVE from the stored blob after
     *        the merge (S-anilist-37 removal convergence). Named keys are the
     *        ONLY way this writer deletes anything: an absent or empty incoming
     *        value never clears, so a routine write can never wipe a stamp by
     *        accident.
     *
     * @return bool True only when the merged blob was actually written to the
     *         host (no-op merges, missing rows, rows without a decoded
     *         metadata array and faults all answer false — the removal sweep
     *         counts convergences on this, never assumes).
     */
    private function updateMediaItemMetadata(
        string $mediaItemId,
        array $metadata,
        bool $incomingWins = false,
        ?array $carriedMetadata = null,
        array $clearKeys = []
    ): bool {
        if ($this->itemRepository === null) {
            return false;
        }

        try {
            if ($carriedMetadata !== null) {
                // The carrier resolved the row on this same tick and proved it
                // readable (S-anilist-010); its metadata is the current state
                // (findById would answer identically).
                $existingMetadata = $carriedMetadata;
            } else {
                $row = $this->itemRepository->findById($mediaItemId);
                if ($row === null) {
                    return false;
                }

                // findById() hydrates the JSON blob into the `metadata` key;
                // a row that answers without one holds state this writer
                // cannot see — refuse the merge, never assume empty.
                $existingMetadata = self::readableRowMetadata($row);
                if ($existingMetadata === null) {
                    $this->logger->debug(
                        'AniList: host row carries no decoded metadata array; write-back refused',
                        ['media_item_id' => $mediaItemId]
                    );

                    return false;
                }
            }

            // Merge under the caller's authority mode (gap-fill for enrichment,
            // overwrite for the watchlist's own fields); foreign namespaces
            // written by higher-priority sources (TMDB/IMDb) survive either way.
            $mergedMetadata = $this->gapFillMerge($existingMetadata, $metadata, $incomingWins, $clearKeys);
            if ($mergedMetadata === $existingMetadata) {
                return false; // nothing new to contribute
            }

            // The host ItemRepository::update() takes a column => value map; the
            // metadata blob lives in the `metadata_json` column (it is
            // json-encoded and the derived columns re-synced inside update()).
            $this->itemRepository->update($mediaItemId, ['metadata_json' => $mergedMetadata]);
            return true;
        } catch (\Throwable $e) {
            // Now that the write actually reaches the DB, a failure is a real
            // fault — surface it at error level rather than swallowing it.
            $this->logger->error('AniList: failed to persist media item metadata', [
                'media_item_id' => $mediaItemId,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Merge new metadata into existing metadata.
     *
     * Gap-fill mode (default): never clobbers an existing non-empty value.
     * Authoritative mode (`$incomingWins`): the caller's keys overwrite what is
     * stored — used by watchlist ticks, whose AniList fields are the source of
     * truth for their own namespace. Either way an EMPTY incoming value never
     * contributes and never clears, and keys the merge does not carry survive.
     *
     * Removal law (S-anilist-37 / phlix-anilist-050): the ONLY way a merge
     * deletes a stored key is an explicit name in `$clearKeys` — this is what
     * lets the removal sweep retract a mirrored status without ever risking
     * an accidental wipe through an empty payload.
     *
     * @param array<string, mixed> $existing Current metadata blob
     * @param array<string, mixed> $incoming Candidate values from AniList
     * @param bool $incomingWins Overwrite existing keys with incoming values
     * @param list<string> $clearKeys Keys to remove from the merged blob
     *
     * @return array<string, mixed> Merged metadata
     */
    private function gapFillMerge(
        array $existing,
        array $incoming,
        bool $incomingWins = false,
        array $clearKeys = []
    ): array {
        $merged = $existing;

        foreach ($incoming as $key => $value) {
            if ($this->isEmptyValue($value)) {
                continue; // nothing to contribute
            }
            if (
                $incomingWins === false
                && array_key_exists($key, $existing)
                && !$this->isEmptyValue($existing[$key])
            ) {
                continue; // preserve the existing (higher-priority) value
            }
            $merged[$key] = $value;
        }

        foreach ($clearKeys as $key) {
            unset($merged[$key]);
        }

        return $merged;
    }

    /**
     * Whether a metadata value counts as "empty" for gap-fill purposes.
     *
     * @param mixed $value Value to test
     *
     * @return bool
     */
    private function isEmptyValue(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }

    /**
     * Sync episode progress to AniList.
     *
     * Monotonic guard (M-ANILIST-15): SaveMediaListEntry overwrites `progress`
     * blindly, so an older episode reaching this path (re-watched episode,
     * out-of-order stop event, replay) would walk the user's saved progress
     * BACKWARDS. The viewer's current progress is probed first and the write is
     * skipped unless it is strictly newer. A failed probe aborts the write
     * (phlix-anilist-055): the remote state is unknown and the mutation
     * overwrites blindly, so on uncertainty NOTHING is written — the old
     * fail-open arm ("write without the check") let every stop dial blind on
     * hosts where the probe always fails, which is the exact hazard the guard
     * exists to close.
     *
     * Off the event path (phlix-anilist-006): this ladder runs ONLY from the
     * progress drain timer ({@see onProgressDrainTick()}) or a direct test
     * call — onPlaybackStopped() enqueues the resolved pair and returns
     * without dialing, so the probe+mutation+retry cost never lands on a
     * request-serving worker.
     *
     * Outcome law (phlix-anilist-011): PROGRESS_DONE when the write landed
     * or was legitimately skipped (not newer, or no client to dial),
     * PROGRESS_FAILED when a dialed stage refused (probe or mutation threw,
     * or the token-account pairing check ran and truly declined) — the
     * caller keeps the entry queued for a bounded retry — and
     * PROGRESS_DEFERRED when the shared per-account budget paused the
     * pairing check or a dial stage before it dialed; deferrals never bill
     * an attempt against the entry's retry budget, so a starved ladder
     * simply retries on the next tick. Each dial — the pairing check while
     * unverified, the probe, the mutation — claims its own slot from the
     * ledger first.
     *
     * @param int $anilistId AniList media ID
     * @param int $episodeNumber Episode number completed
     *
     * @return int one of the PROGRESS_* outcome constants
     */
    private function syncProgressToAniList(int $anilistId, int $episodeNumber): int
    {
        $this->ensureApi();
        // Capture the client once for this write's probe+save ladder (the
        // local idiom of syncStatusList()/usernameMatchesTokenAccount()):
        // both dial stages run on the SAME client the pairing check just
        // authenticated, and the narrow type survives the intervening calls.
        $api = $this->api;
        if ($api === null) {
            return self::PROGRESS_DONE;
        }

        // Split-brain law (phlix-anilist-022): this write lands on the TOKEN
        // OWNER. Confirm before writing that the owner is the account the
        // admin configured; a refused check was already logged loudly here.
        // A genuine refusal — mismatch, nameless answer, or transport failure
        // — now bills the bounded-retry law instead of silently losing the
        // write, and a corrected setting self-heals within the entry's
        // remaining attempts. A shared-budget pause is NOT a refusal: the
        // check never dialed, so it reports an un-billed PROGRESS_DEFERRED
        // (phlix-anilist-011 — starvation must not spend a retry budget).
        $pairing = $this->usernameMatchesTokenAccount();
        if ($pairing === self::PAIRING_PAUSED) {
            return self::PROGRESS_DEFERRED;
        }

        if ($pairing !== self::PAIRING_MATCHES) {
            return self::PROGRESS_FAILED;
        }

        $wait = $this->claimBudgetSlot();
        if ($wait > 0.0) {
            $this->logger->debug('AniList: progress probe paused under the shared request budget', [
                'anilist_id' => $anilistId,
                'episode' => $episodeNumber,
                'wait_sec' => round($wait, 3),
            ]);

            return self::PROGRESS_DEFERRED;
        }

        try {
            $savedProgress = $api->getMediaListProgress($anilistId);
            $this->noteApiSuccess();
        } catch (AniListApiException $e) {
            // Never write blind (phlix-anilist-055): with no answer from the
            // probe the remote progress is unknown, and SaveMediaListEntry
            // overwrites it blindly — nothing is written on uncertainty. The
            // entry stays queued (phlix-anilist-011): the tick re-runs the
            // ladder within MAX_DRAIN_ATTEMPTS, so a transient probe fault
            // heals on its own chain instead of waiting for a later stop.
            $this->noteApiFailure($e);
            $this->logger->warning('AniList: progress probe failed; skipping write (remote state unknown)', [
                'anilist_id' => $anilistId,
                'episode' => $episodeNumber,
                'error' => $e->getMessage(),
            ]);

            return self::PROGRESS_FAILED;
        }

        if ($savedProgress !== null && $episodeNumber <= $savedProgress) {
            $this->logger->info('AniList: local progress is not newer than saved; skipping write', [
                'anilist_id' => $anilistId,
                'episode' => $episodeNumber,
                'saved_progress' => $savedProgress,
            ]);

            return self::PROGRESS_DONE;
        }

        $wait = $this->claimBudgetSlot();
        if ($wait > 0.0) {
            $this->logger->debug('AniList: progress mutation paused under the shared request budget', [
                'anilist_id' => $anilistId,
                'episode' => $episodeNumber,
                'wait_sec' => round($wait, 3),
            ]);

            return self::PROGRESS_DEFERRED;
        }

        try {
            $result = $api->saveEpisodeProgress($anilistId, $episodeNumber);
            $this->noteApiSuccess();

            // The SaveMediaListEntry answer is remote-controlled content:
            // log a bounded JSON projection, never the decoded array whole
            // (json_encode escapes most control characters, the shared
            // scrub removes the raw DEL byte it lets through, and the cap
            // keeps a pathological payload from flooding the log stream).
            $this->logger->info('AniList: synced episode progress', [
                'anilist_id' => $anilistId,
                'episode' => $episodeNumber,
                'result' => self::remoteJsonForLog($result),
            ]);
        } catch (AniListApiException $e) {
            $this->noteApiFailure($e);
            $this->logger->warning('AniList: failed to sync episode progress', [
                'anilist_id' => $anilistId,
                'episode' => $episodeNumber,
                'error' => $e->getMessage(),
            ]);

            return self::PROGRESS_FAILED;
        }

        return self::PROGRESS_DONE;
    }

    /**
     * Whether the plugin has all required configuration.
     *
     * @return bool
     */
    private function isConfigured(): bool
    {
        return $this->enabled && $this->settings->isConfigured();
    }

    /**
     * Record an exception caught at a dial call site (phlix-anilist-016).
     *
     * Only auth-classified answers feed the circuit: {@see
     * AniListApi::isAuthFailure()} reads the typed 401/403 status, never
     * message prose. Once the streak crosses
     * {@see self::AUTH_FAILURE_STREAK_LIMIT} the circuit latches
     * connection-failed — the periodic tick and both drain chains stop
     * dialing, the SPA projection gains `connection_failed`, and the trip
     * is announced ONCE at warning level carrying the streak count. A
     * non-auth failure RESETS the streak (an intervening 5xx or transport
     * fault breaks "consecutive auth answers") but never un-latches the
     * circuit: clearing belongs to the operator alone (configure() /
     * onDisable()), because re-dialing a refused bearer forever is exactly
     * what the finding condemns.
     */
    private function noteApiFailure(AniListApiException $e): void
    {
        if (AniListApi::isAuthFailure($e) === false) {
            $this->authFailureStreak = 0;

            return;
        }

        $this->authFailureStreak++;

        if (
            $this->authFailureStreak >= self::AUTH_FAILURE_STREAK_LIMIT
            && $this->connectionFailed === false
        ) {
            $this->connectionFailed = true;
            $this->logger->warning(
                'AniList: connection failed — token refused on ' . $this->authFailureStreak
                . ' consecutive requests (HTTP 401/403); outbound sync is suppressed until the '
                . 'access token or plugin settings are updated',
                ['consecutive_auth_failures' => $this->authFailureStreak]
            );
        }
    }

    /**
     * Record an answered call at a dial site (phlix-anilist-016): any
     * successful exchange with AniList — a page, a viewer record, a write,
     * even a definitive not-found answer — proves the bearer works, so the
     * pre-trip streak resets. Cannot un-latch: post-trip the guards in
     * runScheduledSync()/onDrainTick()/onProgressDrainTick() stop dialing
     * entirely, so this is inert while the circuit is open by construction.
     */
    private function noteApiSuccess(): void
    {
        $this->authFailureStreak = 0;
    }

    /**
     * Count and log a THROWING periodic-sync tick (phlix-anilist-041).
     *
     * The pre-fix form logged one identical generic warning per tick, so a
     * permanently broken sync read in the log stream exactly like a once-a-
     * week transient. The streak is counted into every per-tick warning,
     * and the first tick past {@see self::TICK_FAILURE_STALL_LIMIT} adds
     * the named stall escalation ONCE per episode (warning level, counted —
     * the escalation is the label and the number, not a level change).
     */
    private function noteTickFailure(\Throwable $e): void
    {
        $this->tickFailureStreak++;

        $this->logger->warning('AniList: periodic sync failed', [
            'error' => $e->getMessage(),
            'consecutive_failures' => $this->tickFailureStreak,
        ]);

        if (
            $this->tickFailureStreak >= self::TICK_FAILURE_STALL_LIMIT
            && $this->tickStallAnnounced === false
        ) {
            $this->tickStallAnnounced = true;
            $this->logger->warning(
                'AniList: periodic sync has failed ' . $this->tickFailureStreak
                . ' consecutive ticks — the watchlist sync is stalled until the cause is fixed '
                . '(check the access token, the username pairing, and the election lock directory)'
            );
        }
    }

    /**
     * The SYNC gate: the full {@see isConfigured()} master gate (enable flag
     * AND token AND username) plus the watchlist sync sub-toggle.
     *
     * Single source for the compound check every sync path runs on: refused
     * at arming, re-read at every tick entry, and re-read again at every
     * page checkpoint of an in-flight walk (phlix-anilist-015). A disable,
     * a master-toggle-off reconfigure, or a token/username clear therefore
     * takes effect no later than the walk's next page boundary — never after
     * it, with the stale client still dialing.
     */
    private function syncGateOpen(): bool
    {
        return $this->isConfigured() && $this->settings->syncEnabled !== false;
    }

    /**
     * Lazily build the AniList API client from the manually-configured personal
     * access token (the "connect" step, kept out of {@see onEnable()}).
     *
     * The token comes solely from the `access_token` plugin setting — AniList
     * OAuth is NOT implemented host-side, so there is no automatic token flow.
     * Constructing the client performs no network I/O.
     *
     * The client is handed the shared-budget re-claim seam (phlix-anilist-032):
     * the transport's 429 retries are extra dials of a rate-limited endpoint,
     * and until now they bypassed the per-account ledger every other chain
     * passes through, so a 429 storm spent uncounted requests on top of the
     * one slot the caller had claimed. Wiring the closure is what puts those
     * retries back under the same ~90 req/min allowance.
     *
     * @return void
     */
    private function ensureApi(): void
    {
        if ($this->api !== null) {
            return;
        }

        $accessToken = $this->settings->accessToken() ?? '';
        if ($accessToken === '') {
            return;
        }

        $this->api = new AniListApi(
            new HttpClient(
                $this->logger,
                fn (): float => $this->claimBudgetSlot(),
            ),
            $accessToken,
            $this->logger
        );
    }

    /**
     * Confirm — once per client — that the configured username addresses the
     * account the bearer token owns, refusing the sync when it does not.
     *
     * Split-brain law (phlix-anilist-022): the watchlist walk reads by the
     * admin-typed `userName` argument, which ANY token can query for ANY
     * public account, while SaveMediaListEntry writes land on the token
     * OWNER. A typo'd or foreign username therefore pulled a stranger's
     * list into the local library (authoritative anilist_* writes) while
     * the real account silently absorbed progress events under a name its
     * owner never configured. The Viewer root field is upstream's answer
     * to "whose token is this" ({@see AniListApi::viewer()}, pinned against
     * tests/Fixtures/anilist-viewer-schema.json), and it is asked exactly
     * once per client generation before either sync path touches a list.
     *
     * Comparison is case-insensitive: the userName list resolution the guard
     * mirrors is itself case-insensitive, so an account registered
     * "AnimeFan" legitimately answers a configured "animefan" — refusing
     * that would block a working setup on pure casing drift. Names that
     * differ beyond casing refuse.
     *
     * Postures that decline without latching (re-checked on the next path):
     * a transport/API throw on the check (a hiccup must not be laundered
     * into a pass), an answered-but-nameless Viewer fragment — the
     * unauthenticated `Viewer: null` arm and any malformed shape both mean
     * "no identity was proven", which is not the same as "the identity
     * matches". A shared-budget pause before the dial is a THIRD posture
     * (phlix-anilist-011): it declines the path without latching like a
     * refusal, but it is not one — nothing was dialed, so callers must not
     * bill it against any bounded-retry law. configure()-time validation is
     * impossible by this class's own WIRE law (onEnable/configure never touch
     * the network at boot on ~14 workers), which is why the check lands here
     * instead.
     *
     * @return int one self::PAIRING_MATCHES (proceed), self::PAIRING_REFUSED
     *              (a real decline — mismatch, nameless answer, or transport
     *              failure) or self::PAIRING_PAUSED (the shared budget never
     *              let the check dial)
     */
    private function usernameMatchesTokenAccount(): int
    {
        if ($this->viewerVerified === true) {
            return self::PAIRING_MATCHES; // confirmed once for this client; never re-dialed
        }

        $api = $this->api;
        $username = $this->settings->username;
        if ($api === null || $username === '') {
            // Nothing to confirm: the settings boundary fails a dirty
            // configured name closed to "", ensureApi() builds no client
            // without a token, and an unconfigured plugin never reaches a
            // sync path — stricter gates on the caller refuse first.
            return self::PAIRING_MATCHES;
        }

        $wait = $this->claimBudgetSlot();
        if ($wait > 0.0) {
            // Budget pause (phlix-anilist-011): decline WITHOUT latching and
            // report it as a pause, not a refusal — the same re-check posture
            // as a transport hiccup, except no dial happened and no retry
            // budget may be billed for it.
            $this->logger->debug('AniList: token-account check paused under the shared request budget', [
                'username' => self::usernameForLog($username),
                'wait_sec' => round($wait, 3),
            ]);

            return self::PAIRING_PAUSED;
        }

        try {
            $viewer = $api->viewer();
            $this->noteApiSuccess();
        } catch (AniListApiException $e) {
            $this->noteApiFailure($e);
            $this->logger->warning('AniList: token-account check could not run; refusing sync until it can', [
                'error' => $e->getMessage(),
            ]);

            return self::PAIRING_REFUSED;
        }

        /** @var mixed $viewerName */
        $viewerName = is_array($viewer) === true ? ($viewer['name'] ?? null) : null;
        if (is_string($viewerName) === false) {
            $this->logger->warning(
                'AniList: token answered no viewer account (unauthenticated or refused); refusing sync',
                ['username' => self::usernameForLog($username)]
            );

            return self::PAIRING_REFUSED;
        }

        if (strcasecmp($viewerName, $username) !== 0) {
            // Both names are remote- or admin-controlled content: log the
            // scrubbed projections only (Law 2 of this file's logging law).
            /** @var mixed $viewerId */
            $viewerId = $viewer['id'] ?? null;
            $this->logger->error('AniList: configured username does not address the token account; refusing sync', [
                'configured_username' => self::usernameForLog($username),
                'token_account_username' => self::usernameForLog($viewerName),
                'token_account_id' => is_int($viewerId) === true ? $viewerId : null,
            ]);

            return self::PAIRING_REFUSED;
        }

        $this->viewerVerified = true;

        return self::PAIRING_MATCHES;
    }

    /**
     * Resolve the configured sync interval, in seconds.
     *
     * The `sync_interval_minutes` setting was parsed into
     * {@see AniListSettings::$syncIntervalMinutes} and then IGNORED — the timer
     * used a hardcoded constant, so changing the setting in the admin UI did
     * nothing. This makes it real.
     *
     * Boot law: this runs inside EVERY forked worker's onEnable(), so it must
     * never throw and never overflow. The configured minutes pass through
     * {@see AniListSettings::clampSyncIntervalMinutes()} — the same 1..525600
     * clamp the parse boundary in {@see AniListSettings::fromArray()} applies
     * — so a direct-constructed settings object cannot smuggle a zero,
     * negative, or PHP_INT_MAX interval into the timer any more (the huge int
     * used to overflow * 60 to float and die on this method's int return
     * type, phlix-anilist-003). The ceiling's seconds product is 31,536,000,
     * comfortably inside int range.
     *
     * Floor law: a sub-one-minute value clamps UP to the one-minute floor —
     * the fastest legal sync — rather than reverting to a default hour. The
     * old code did the latter while its docblock promised the former; the
     * prose was wrong (phlix-anilist-029). Now prose, code, and tests agree
     * on the clamp.
     */
    private function syncIntervalSeconds(): int
    {
        $minutes = AniListSettings::clampSyncIntervalMinutes($this->settings->syncIntervalMinutes);

        return $minutes * 60;
    }

    /**
     * Arm the periodic watchlist sync timer.
     *
     * Takes no arguments: collaborators were moved to {@see onEnable()} long
     * ago and the timer interval is resolved by {@see syncIntervalSeconds()}.
     *
     * Gate law: the {@see syncGateOpen()} gate — full {@see isConfigured()}
     * master gate AND the sync sub-toggle — refuses arming, matching the
     * event paths; a disabled
     * plugin must never leave a live timer that dials AniList. Arming is
     * idempotent while a timer is outstanding (same discipline as the
     * drainArmed bool), so repeated enable() calls cannot stack timers.
     * The outstanding id is cleared only by a CONFIRMED disarm in
     * onDisable() (phlix-anilist-002), so the stacking guard cannot be
     * fooled by a disable whose disarm actually failed.
     *
     * HONEST SCOPE (phlix-anilist-021): one repeating timer per worker, one
     * elected walk per tick. The host forks a pool of resident Workerman
     * workers and onEnable() executes in every one of them, so each worker
     * arms its own timer and the configured interval is a PER-WORKER
     * cadence, not a server-global one. But the full watchlist walk is no
     * longer performed by every tick: {@see runScheduledSync()} elects a
     * single syncer through a non-blocking exclusive flock() on the
     * per-username lockfile inside the 0700 per-UID election directory
     * ({@see acquireSyncLock()}, phlix-anilist-027) — this docblock's
     * earlier denial of any election seam described the pre-ANL-2 codebase
     * and was stale. A worker whose tick finds the lock held skips it
     * quietly: that is the design working, not a fault.
     *
     * What genuinely still multiplies across the pool: the enrichment drain
     * chain is process-local (each worker queues its own items and drains
     * them on its own throttled one-shot timer, {@see armDrainTimer()},
     * never elected), and event handlers run in whichever worker receives
     * the event — {@see onPlaybackStopped()} writes episode progress inline
     * through {@see syncProgressToAniList()} outside any lock. And an
     * election that cannot run AT ALL (the lock path refused or unopenable)
     * admits every worker by default — fail OPEN, announced once per enable
     * cycle at warning level — or skips all ticks under
     * {@see self::LOCK_FAIL_CLOSED_ENV} (fail CLOSED); the branch policy
     * lives in {@see runScheduledSync()}.
     */
    private function schedulePeriodicSync(): void
    {
        if (!$this->syncGateOpen()) {
            return;
        }

        if ($this->periodicTimerId !== null) {
            return; // already armed this enable cycle — never stack
        }

        $this->armPeriodicTimer();
    }

    /**
     * Bring the periodic sync timer in line with freshly applied settings.
     *
     * Called by {@see configure()} after the settings swap, so a plugin whose
     * live state and settings diverge heals itself the moment the host hands
     * it new settings (phlix-anilist-004, phlix-anilist-012). Four cases:
     *
     * - gate closed, timer outstanding → disarm it. The master-off case has
     *   already had the enable flag (self::$enabled) cleared by the
     *   configure() above, and the sync-toggle/token-clear cases close the
     *   per-tick gate through the settings object, so — unlike the failed-
     *   disable case in onDisable() — no extra flag clearing is required even
     *   when the disarm throws: the surviving tick fails
     *   {@see syncGateOpen()} either way.
     * - gate open, nothing armed → arm. This is the flow the finding called
     *   permanently inert: enable ran while the settings were still empty,
     *   the token arrives later through configure(), and without this leg
     *   nothing would ever arm until disable+enable or a restart.
     * - gate open, armed, cadence unchanged → no-op, so a host that
     *   re-invokes configure() with unchanged settings (every plain Save,
     *   every enable-cycle round trip) never churns the live timer.
     * - gate open, armed, interval moved → re-arm through the S-02 seam
     *   pair: confirmed del, then add on the new cadence. A FAILED del keeps
     *   the possibly-alive old timer and its id (stacking guard,
     *   phlix-anilist-002 law) — no twin is armed, the loud warning names
     *   it, and the next configure() retries the swap.
     */
    private function reconcilePeriodicTimer(): void
    {
        if (!$this->syncGateOpen()) {
            if ($this->periodicTimerId !== null) {
                $this->disarmPeriodicTimer();
            }

            return;
        }

        if ($this->periodicTimerId === null) {
            $this->armPeriodicTimer();

            return;
        }

        if ($this->syncIntervalSeconds() === $this->periodicIntervalSeconds) {
            return; // same cadence — repeated saves must not churn the timer
        }

        if (!$this->disarmPeriodicTimer()) {
            return;
        }

        $this->armPeriodicTimer();
    }

    /**
     * Arm the repeating periodic-sync timer and record the cadence it was
     * armed at, in one place, so the id and {@see $periodicIntervalSeconds}
     * can never disagree.
     *
     * The cadence is deliberately NOT a parameter: the armed interval can
     * only ever be {@see syncIntervalSeconds()} — the clamped, resolved
     * value — flowing directly into the protected {@see addRepeatingTimer()}
     * seam (the law pinned by AniListSyncIntervalTest's source scan). The
     * resolver is a pure function of $this->settings + the clamp, so the
     * tracker assignment reading it again within this synchronous stretch
     * records exactly the value the seam received. A failed arm (no
     * Workerman runtime) leaves both tracker fields null, exactly as before
     * — nothing throws into the caller.
     */
    private function armPeriodicTimer(): void
    {
        $this->periodicTimerId = $this->addRepeatingTimer(
            $this->syncIntervalSeconds(),
            function (): void {
                $this->runScheduledSync();
            }
        );
        $this->periodicIntervalSeconds = $this->periodicTimerId !== null
            ? $this->syncIntervalSeconds()
            : null;
    }

    /**
     * Disarm the outstanding periodic timer under the confirmed-disarm law
     * (phlix-anilist-002): the id and the tracked cadence are cleared ONLY
     * when the {@see removeRepeatingTimer()} seam returns without throwing.
     * A throwing seam logs the failure loudly and keeps both, so no later
     * arm can stack a twin on top of a timer that may still be alive.
     *
     * @return bool true when the timer is confirmed disarmed (or none was
     *              outstanding), false when the disarm threw and the id was
     *              deliberately kept
     */
    private function disarmPeriodicTimer(): bool
    {
        $timerId = $this->periodicTimerId;
        if ($timerId === null) {
            return true;
        }

        try {
            $this->removeRepeatingTimer($timerId);
        } catch (\Throwable $e) {
            $this->logger->warning(
                'AniList: periodic sync timer could not be disarmed; '
                . 'keeping its id so no later arm can stack a twin',
                ['error' => $e->getMessage()]
            );

            return false;
        }

        $this->periodicTimerId = null;
        $this->periodicIntervalSeconds = null;

        return true;
    }

    /**
     * Arm one repeating Workerman timer.
     *
     * Protected seam (HttpClient sendOnce/tick posture): the Workerman
     * runtime exists only inside a host worker, so the raw call is pinned
     * here and the lifecycle laws are testable through an override. Returns
     * the timer id for {@see removeRepeatingTimer()}, or null when the arm
     * failed — outside a Workerman process the class is absent and the
     * Error is caught, leaving the plugin simply unarmed (nothing throws
     * into boot).
     */
    protected function addRepeatingTimer(int $intervalSeconds, callable $callback): ?int
    {
        try {
            return \Workerman\Timer::add($intervalSeconds, $callback);
        } catch (\Throwable) {
            // Timer not available outside Workerman process
            return null;
        }
    }

    /**
     * Arm one non-repeating Workerman timer (the enrichment drain tick).
     *
     * Protected seam, same posture as {@see addRepeatingTimer()}: the raw
     * Workerman call is pinned here so the drain-chain lifecycle laws are
     * testable through an override. Returns false when the arm failed —
     * outside a Workerman process the class is absent and the Error is
     * caught.
     */
    protected function addOneShotTimer(int $delaySeconds, callable $callback): bool
    {
        try {
            \Workerman\Timer::add($delaySeconds, $callback, [], false);

            return true;
        } catch (\Throwable) {
            // Timer not available outside Workerman process
            return false;
        }
    }

    /**
     * Disarm a timer armed through {@see addRepeatingTimer()}.
     *
     * The paired seam for onDisable(), calling the real vendor API: the
     * host Workerman surface (workerman/workerman src/Timer.php) exposes
     * del(), never remove() — the fabricated call, wrapped in a blanket
     * catch, made EVERY disarm a silent no-op and turned disable into
     * timer stacking (phlix-anilist-002). Nothing is swallowed here: when
     * the runtime cannot execute the disarm the Error propagates and
     * onDisable() decides — it keeps the id (stacking guard) and clears
     * the enable flag (tick gate). Disable itself still cannot break,
     * because the caller owns the catch.
     */
    protected function removeRepeatingTimer(int $timerId): void
    {
        \Workerman\Timer::del($timerId);
    }

    /**
     * Execute the periodic watchlist sync.
     *
     * The {@see syncGateOpen()} gate is re-checked at every tick (not just at
     * arming): a settings reconfigure can disable the plugin while its timer
     * is already outstanding on a resident worker. The walk this launches
     * re-reads the same gate at every page checkpoint, so a gate that closes
     * mid-walk stops the dialing there (phlix-anilist-015).
     *
     * Election policy (phlix-anilist-027): losing the election (another
     * worker holds the lock) skips the tick quietly — that is the design
     * working, and a log line per loser per tick would be pure noise. An
     * election that cannot run AT ALL (the lock path was refused or could
     * not be opened) used to proceed silently in every worker, multiplying
     * AniList traffic by the worker count invisibly. That branch now owns a
     * policy: by default the tick still proceeds (fail OPEN — a broken temp
     * dir must not disable the feature) but the multiplication is announced
     * once per enable cycle at warning level; an operator who would rather
     * burn the sync than the request budget sets
     * {@see self::LOCK_FAIL_CLOSED_ENV}, and the same refusal then skips the
     * tick with its own distinguishing warning. The two log lines name their
     * branch, so grepping the server log tells you which mode you are in.
     *
     * @return void
     */
    private function runScheduledSync(): void
    {
        if (!$this->syncGateOpen()) {
            return;
        }

        if ($this->connectionFailed === true) {
            // Auth circuit open (phlix-anilist-016): the token has been
            // refused on AUTH_FAILURE_STREAK_LIMIT answered requests in a
            // row; walking the watchlist would re-dial the dead bearer
            // every interval forever. The tick no-ops until the operator
            // acts (configure()/onDisable() clear the latch). The trip was
            // already announced once, counted, at warning level — no
            // per-tick re-announce here; that noise is finding -041's own
            // complaint.
            return;
        }

        $this->ensureApi();

        $lock = $this->acquireSyncLock();
        if ($lock === null) {
            $this->logger->debug('AniList: another worker holds the sync election; skipping tick');

            return;
        }

        if ($lock === false) {
            if ($this->electionFailClosed()) {
                $this->logger->warning(
                    'AniList: sync election lock unavailable; '
                    . self::LOCK_FAIL_CLOSED_ENV . ' is set, so this tick is skipped '
                    . '(fail-CLOSED: no worker syncs until the lock path works)'
                );

                return;
            }

            if (!$this->electionFailOpenWarned) {
                $this->electionFailOpenWarned = true;
                $this->logger->warning(
                    'AniList: sync election lock unavailable; election fails OPEN — every worker '
                    . 'will sync unsynchronized (request multiplication ~x worker-count). '
                    . 'Check the lock directory ' . $this->syncLockDir() . ' and set '
                    . self::LOCK_FAIL_CLOSED_ENV . '=1 to skip ticks instead.'
                );
            }
        }

        try {
            $this->syncWatchlistFromAniList();
            // A tick that completes without throwing is proof of life for
            // the stall counters (phlix-anilist-041): the failure episode
            // ends here. (Walks that refuse early — gate closed mid-walk,
            // split-brain check — also land here; they log their own loud
            // refusals and are not throwing ticks.)
            $this->tickFailureStreak = 0;
            $this->tickStallAnnounced = false;
        } catch (\Throwable $e) {
            $this->noteTickFailure($e);
        } finally {
            $this->releaseSyncLock($lock);
        }
    }

    /**
     * The election-lock DIRECTORY: a private, 0700, per-UID subdirectory of
     * the system temp dir, optionally carrying a salt segment.
     *
     * The directory permission is the primary defense against the
     * suppression attack (phlix-anilist-027): the lock name derived from the
     * PUBLIC AniList username used to sit directly in world-visible /tmp,
     * where any local user could pre-create it, own the flock, and silence
     * this install's syncing forever — or just watch which names appear.
     * Inside a directory owned by our UID with mode 0700, no other local
     * user can create, replace, or open anything, whatever the name is.
     *
     * The optional salt ({@see self::LOCK_SALT_ENV}, mixed in as a 16-hex
     * digest segment) additionally makes the path unpredictable to
     * same-UID observers and stale-shell sessions; it comes from the
     * environment so all forked workers of one host agree on it — see the
     * constant's docblock for why a per-process random salt would DISSOLVE
     * the election instead of hardening it.
     *
     * The UID segment uses getmyuid() (core, always resolvable to phpstan);
     * where it is unavailable the segment degrades to 'shared', which keeps
     * election function on a single-user host at the cost of the cross-UID
     * naming separation only.
     *
     * Protected seam so the election test pins can point it at a scratch
     * filesystem instead of the shared temp dir (offline temp-fs seam).
     */
    protected function syncLockDir(): string
    {
        $uid = getmyuid();
        $owner = $uid === false ? 'shared' : (string) $uid;

        $salt = getenv(self::LOCK_SALT_ENV);
        $salted = is_string($salt) && $salt !== ''
            ? '-' . substr(hash('sha256', $salt), 0, 16)
            : '';

        return sys_get_temp_dir() . '/phlix-anilist-' . $owner . $salted;
    }

    /**
     * State of the private election directory under the ONE law its three
     * writers share (S-anilist-014 / phlix-anilist-033).
     *
     * Creates the directory when missing (0700) and refuses a pre-existing
     * one that carries group/world permission bits or belongs to a foreign
     * UID: whoever planted that base can watch, replace or suppress
     * anything written inside it, so nothing may be added to it. The
     * CALLER owns the wording — the election lock reports a refusal as a
     * lock-path problem, the cursor store as unwritable, the budget ledger
     * as a fail-open — but the VERDICT is this single check, so no writer
     * can ever be more trusting of the shared directory than the election
     * lock itself (the mode/owner verification used to live only in
     * acquireSyncLock(), and the cursor and slot writers wrote beside it
     * unchecked).
     *
     * @return null|array{0: string, 1: string} null when the directory is
     *               usable; otherwise [reason code ('unwritable'|'mode'|'owner'),
     *               detail the caller can name in its own message]
     */
    private function electionDirProblem(string $dir): ?array
    {
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return ['unwritable', 'cannot create the election directory'];
        }

        $dirPerm = @fileperms($dir);
        if ($dirPerm !== false && ((int) $dirPerm & 0077) !== 0) {
            return ['mode', decoct((int) $dirPerm & 0777)];
        }

        $uid = getmyuid();
        if ($uid !== false) {
            $dirOwner = @fileowner($dir);
            if ($dirOwner !== false && $dirOwner !== $uid) {
                return ['owner', (string) $dirOwner];
            }
        }

        return null;
    }

    /**
     * Full path of this install's election lockfile: inside the private
     * election directory, named by a hash of the AniList username so
     * multiple configured installs on one host keep separate elections.
     */
    protected function syncLockPath(): string
    {
        return $this->syncLockDir() . '/phlix-anilist-sync-'
            . hash('sha256', $this->settings->username) . '.lock';
    }

    /**
     * Where this install keeps the shared per-account request-budget ledger.
     *
     * Beside the election lock, in the same private 0700 per-UID directory,
     * keyed by the same username hash the lock name uses: every worker that
     * can elect itself to dial an account can see — and must pass through —
     * one ledger for that account (phlix-anilist-011). Returns null when
     * there is nothing to pace (no token or no username): an unconfigured
     * plugin never dials, and callers treat a null path as an instant
     * grant — which is also the seam offline test doubles use to step the
     * ledger aside and pin dial sequences without a temp filesystem.
     */
    protected function budgetSlotPath(): ?string
    {
        if ($this->settings->username === '' || $this->settings->accessToken() === null) {
            return null;
        }

        return $this->syncLockDir() . '/phlix-anilist-budget-'
            . hash('sha256', $this->settings->username) . '.slot';
    }

    /**
     * The ledger's view of "now", in seconds since the epoch as a float.
     *
     * Protected seam for the offline pacing pins (a fake clock can walk the
     * minute forward); the real upstream ceiling is not verifiable offline,
     * which is exactly why the ledger arithmetic — not an unverifiable
     * live-rate claim — is what the tests pin here.
     */
    protected function budgetNow(): float
    {
        return microtime(true);
    }

    /**
     * The watermark's view of "now", in whole seconds since the epoch.
     *
     * Protected seam for the offline freshness pins (phlix-anilist-067),
     * mirroring {@see budgetNow()}: a scenario takes ONE clock value through
     * this seam, so the ±2 s watermark window is never measured against a
     * second, mixed real-clock read that a scheduler stall could drift away
     * from the walk's own stamp. Production reads the wall clock — the
     * walk-start-minus-margin delta law is unchanged either way.
     */
    protected function watermarkNow(): int
    {
        return time();
    }

    /**
     * Path of this install's per-account walk-watermark file.
     *
     * Beside the election lock and the budget slot, in the same private
     * 0700 per-UID directory, keyed by the same username hash under its
     * own prefix: the watermark is walk bookkeeping, not a secret. Null
     * when the account is not fully configured — no token or no username
     * means there is no trusted delta history to keep, the same posture
     * the budget ledger takes for the same reason.
     */
    protected function syncCursorPath(): ?string
    {
        if ($this->settings->username === '' || $this->settings->accessToken() === null) {
            return null;
        }

        return $this->syncLockDir() . '/phlix-anilist-cursor-'
            . hash('sha256', $this->settings->username) . '.json';
    }

    /**
     * Identity fingerprint the walk watermark is bound to.
     *
     * Username plus bearer token: a re-auth, token rotation or account
     * swap changes the fingerprint, the stored watermark stops
     * authenticating, and the next walk starts from zero — full, not
     * delta (phlix-anilist-019: a delta measured from another account's
     * watermark would silently miss everything it never walked).
     */
    private function cursorIdentity(): ?string
    {
        if ($this->settings->username === '' || $this->settings->accessToken() === null) {
            return null;
        }

        return hash(
            'sha256',
            'phlix-anilist-cursor-v1|' . $this->settings->username . '|' . $this->settings->accessToken()
        );
    }

    /**
     * Read the stored walk watermark for this account, if one can be
     * trusted.
     *
     * Every doubt reads as "no watermark": missing file, unopenable file,
     * wrong mode or foreign owner, a size past the cap, unreadable JSON, a
     * stale identity fingerprint, a non-positive stamp. The safe answer to
     * each is the full walk — the pre-delta behavior — and a clean pass
     * heals the file, so no doubt needs a log line to justify its own
     * repair.
     */
    private function readSyncCursor(): ?int
    {
        $path = $this->syncCursorPath();
        $identity = $this->cursorIdentity();
        if ($path === null || $identity === null) {
            return null;
        }

        $handle = @fopen($path, 'r');
        if ($handle === false) {
            return null;
        }

        try {
            $stat = fstat($handle);
            $mode = is_array($stat) ? ((int) $stat['mode'] & 0777) : -1;
            $myUid = getmyuid();
            $owned = $myUid === false || !is_array($stat) || (int) $stat['uid'] === $myUid;

            if ($mode !== 0600 || !$owned) {
                return null;
            }

            // Size cap read off the fstat ALREADY in hand, before any slurp
            // (S-anilist-014 / phlix-anilist-028): a trusted cursor is a
            // fixed-shape JSON pair, so anything past the cap is a plant or
            // rot and is refused without reading its body — the doubt answer
            // (full walk) costs nothing beyond the stat.
            if ((int) $stat['size'] > self::MAX_CURSOR_BYTES) {
                return null;
            }

            $raw = stream_get_contents($handle);
        } finally {
            fclose($handle);
        }

        if (!is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded)) {
            return null;
        }

        if (($decoded['identity'] ?? null) !== $identity) {
            return null;
        }

        $stamp = $decoded['updated_at_ge'] ?? null;

        return is_int($stamp) && $stamp >= 1 ? $stamp : null;
    }

    /**
     * Store the walk watermark after a fully covered pass.
     *
     * Written at 0600 in the private election directory — whose mode and
     * owner are verified by the same law the election lock applies to its
     * own path (S-anilist-014) — for new files and mode re-asserted on
     * every write, so a cursor file an outsider chmod-ed heals on the next
     * clean pass instead of silently disarming the delta forever (r1 cure).
     * An unwritable store costs the
     * next walk one full re-pass and nothing more, so every failure warns
     * in place and returns false — it never throws into the tick.
     */
    protected function storeSyncCursor(int $watermark): bool
    {
        $path = $this->syncCursorPath();
        $identity = $this->cursorIdentity();
        if ($path === null || $identity === null) {
            return false;
        }

        $dir = dirname($path);
        $problem = $this->electionDirProblem($dir);
        if ($problem !== null) {
            // The cursor lives in the election directory beside the lock and
            // the ledger slot, so it answers to their refusal law (r3
            // hardening, S-anilist-014 / phlix-anilist-033): nothing is
            // written into a base a local rival could watch or replace.
            $this->logger->warning('AniList: cursor store unwritable; the next walk repeats in full', [
                'reason' => match ($problem[0]) {
                    'mode' => 'election directory carries group/world bits (' . $problem[1] . '): ' . $dir,
                    'owner' => 'election directory is owned by another UID (' . $problem[1] . '): ' . $dir,
                    default => $problem[1],
                },
            ]);

            return false;
        }

        $payload = json_encode(['identity' => $identity, 'updated_at_ge' => $watermark]);
        if (!is_string($payload)) {
            return false;
        }

        $previous = umask(0077);
        $handle = @fopen($path, 'c+');
        umask($previous);
        if ($handle === false) {
            $this->logger->warning('AniList: cursor store unwritable; the next walk repeats in full', [
                'reason' => 'cannot open the cursor file',
            ]);

            return false;
        }

        // The umask only governs CREATION; an existing file whose mode
        // drifted must be pulled back to 0600, or the read-side trust
        // gate would reject it forever and the delta would die in
        // silence (r1 cure). A mode we cannot restore is a store that
        // cannot be read back — report it as unwritable.
        if (!@chmod($path, 0600)) {
            fclose($handle);
            $this->logger->warning('AniList: cursor store unwritable; the next walk repeats in full', [
                'reason' => 'cannot restore the cursor file mode',
            ]);

            return false;
        }

        try {
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, $payload);
            fflush($handle);
        } finally {
            fclose($handle);
        }

        return true;
    }

    /**
     * Reserve the next dial slot for this account under the shared budget.
     *
     * Every dial family of every worker arrives here BEFORE touching the
     * network: the enrichment head, the progress probe, the progress
     * mutation, the token-account viewer, and each page of the watchlist
     * walk. The claim reads a username-keyed slot file (the next-allowed
     * dial instant) under a short exclusive flock, answers how long THIS
     * dial must wait, and writes the next slot one
     * {@see self::SHARED_SPACING_SEC} after the instant it granted — so the
     * whole pool composes under ~90 req/min per ACCOUNT instead of each
     * family privately believing it owns that budget (phlix-anilist-011:
     * enrichment cited 60/min, the walk ~85/min, progress ~40/min, EACH
     * against the whole ~90 figure, while one shared token actually carried
     * the sum).
     *
     * The reservation is written even when the caller then defers the dial,
     * so a contended claim can never bill more than one spacing and
     * starvation only ever PAUSES chains — attempt budgets belong to dialed
     * failures, never to waits. A ledger that cannot run (unwritable temp
     * dir, foreign-owned, oddly-moded or oversized slot file, or a lock
     * that will not fall) fails open to the per-chain floor intervals:
     * sync is the feature, and the transport's 429 ladder is the last line
     * either way —
     * the same fail-open honesty law as the election lock. The announcement
     * is not once-latched (phlix-anilist-007): the first fail-open of an
     * episode is announced, and a sustained streak re-announces on the
     * {@see self::BUDGET_LEDGER_REANNOUNCE_EVERY} cadence, so a wedged slot
     * never degrades into a silent permanent fail-open for the rest of the
     * enable cycle.
     *
     * @return float seconds this caller must wait before dialing; 0.0
     *               means dial now (the slot is reserved for it)
     */
    protected function claimBudgetSlot(): float
    {
        $path = $this->budgetSlotPath();
        if ($path === null) {
            return 0.0;
        }

        try {
            return $this->reserveBudgetSlot($path);
        } catch (\Throwable $e) {
            return $this->noteBudgetLedgerUnavailable('claim faulted: ' . $e->getMessage());
        }
    }

    /**
     * The flock-guarded read-advance-write inside {@see claimBudgetSlot()},
     * split out so the catch there is one narrow boundary.
     *
     * @throws \Throwable on any filesystem surprise the caller fail-opens
     */
    private function reserveBudgetSlot(string $path): float
    {
        $dir = dirname($path);
        $problem = $this->electionDirProblem($dir);
        if ($problem !== null) {
            // The slot file shares the election directory with the lock, so
            // it shares the lock's refusal law (S-anilist-014 /
            // phlix-anilist-033): a ledger written into a directory a local
            // rival can watch or replace is no shared budget at all, and the
            // claim fail-opens to the per-chain floors instead.
            return $this->noteBudgetLedgerUnavailable($problem[0] === 'unwritable'
                ? $problem[1]
                : 'election directory refused (' . $problem[0] . '): ' . $dir);
        }

        // 0077 umask around the create so the open cannot birth a
        // group/world-readable file — same discipline as acquireSyncLock().
        // 'c+' (read/write, no truncate): the reserved time must be READ
        // back under the lock; a write-only 'c' handle reads empty and the
        // ledger would silently reset to "no reservations" on every claim.
        $previousUmask = umask(0077);
        $handle = @fopen($path, 'c+');
        umask($previousUmask);

        if ($handle === false) {
            return $this->noteBudgetLedgerUnavailable('cannot open ' . $path);
        }

        $stat = fstat($handle);
        $mode = is_array($stat) ? ((int) $stat['mode'] & 0777) : -1;
        $uid = getmyuid();
        $owned = $uid === false || !is_array($stat) || (int) $stat['uid'] === $uid;

        if ($mode !== 0600 || !$owned) {
            fclose($handle);

            return $this->noteBudgetLedgerUnavailable(
                'unexpected mode (want 0600, saw ' . decoct($mode) . ') or foreign owner on ' . $path
            );
        }

        // Size cap read off the fstat ALREADY in hand, before any slurp
        // (S-anilist-014 / phlix-anilist-027, the r1 cure): the slot payload
        // is one %.6F float — twenty bytes — so anything past the cap was
        // not written by this ledger and is refused unread. The doubt answer
        // is the ledger's own: fail open to the per-chain floors, loudly.
        if ((int) $stat['size'] > self::MAX_CURSOR_BYTES) {
            fclose($handle);

            return $this->noteBudgetLedgerUnavailable(
                'slot file past the ' . self::MAX_CURSOR_BYTES . '-byte cap ('
                . (int) $stat['size'] . ' bytes) on ' . $path
            );
        }

        // Transport-regime gate (phlix-anilist-007): the claim takes its
        // single non-blocking try first. A runtime that cannot yield the
        // worker to the event loop stops right there — the old law spun
        // plain usleep for up to ~100 ms of wall time per contended claim
        // (50 × 2 ms), pure starvation tax on a non-yielding host, since a
        // rival's critical section is microseconds and a blocking retry
        // loop cannot make it fall faster. A yielding runtime retries up to
        // the ceiling, waiting cooperatively between tries.
        $locked = flock($handle, LOCK_EX | LOCK_NB);
        for ($retry = 1; $locked === false && $retry <= self::BUDGET_LOCK_RETRIES; $retry++) {
            if ($this->cooperativeSleepAvailable(self::BUDGET_LOCK_RETRY_SLEEP_SEC) !== true) {
                break;
            }

            $locked = flock($handle, LOCK_EX | LOCK_NB);
        }

        if ($locked === false) {
            fclose($handle);

            return $this->noteBudgetLedgerUnavailable('budget slot lock stayed held on ' . $path);
        }

        try {
            $now = $this->budgetNow();
            $contents = @stream_get_contents($handle);
            $stored = trim(is_string($contents) ? $contents : '');
            $nextAllowed = is_numeric($stored) ? (float) $stored : $now;

            $wait = max(0.0, $nextAllowed - $now);
            $granted = max($nextAllowed, $now) + self::SHARED_SPACING_SEC;

            if (ftruncate($handle, 0) === false || rewind($handle) === false) {
                return $this->noteBudgetLedgerUnavailable('cannot rewrite the slot file ' . $path);
            }

            if (fwrite($handle, sprintf('%.6F', $granted)) === false) {
                return $this->noteBudgetLedgerUnavailable('cannot write the slot file ' . $path);
            }

            fflush($handle);

            // A granted claim ends the fail-open episode (phlix-anilist-007):
            // the re-announcement streak counts CONSECUTIVE fail-opens, so
            // recovery clears it and the next episode announces again on its
            // first fail-open.
            $this->budgetLedgerFailOpenStreak = 0;

            return $wait;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Hand the caller the fail-open answer: an instant grant (per-chain
     * floors and the 429 ladder then carry the pacing, exactly as before
     * this ledger existed — degraded, honest, and louder than silent).
     *
     * The episode is announced on the FIRST consecutive fail-open and again
     * every {@see self::BUDGET_LEDGER_REANNOUNCE_EVERY} fail-opens after it
     * (phlix-anilist-007, the auth-circuit streak idiom): the old once-per-
     * cycle latch meant sustained contention — a wedged flock holder or
     * heavy worker churn — paced every remaining claim of the enable cycle
     * as if the ledger never existed, with no further signal. A granted
     * claim resets the streak, so cadence means "still broken after N
     * consecutive attempts", never "N attempts since boot".
     */
    private function noteBudgetLedgerUnavailable(string $reason): float
    {
        $this->budgetLedgerFailOpenStreak++;

        if (
            $this->budgetLedgerFailOpenStreak === 1
            || $this->budgetLedgerFailOpenStreak % self::BUDGET_LEDGER_REANNOUNCE_EVERY === 0
        ) {
            $this->logger->warning(
                'AniList: shared request-budget ledger unavailable; pacing falls back to per-chain floor intervals',
                [
                    'reason' => $reason,
                    'consecutive_fail_opens' => $this->budgetLedgerFailOpenStreak,
                ]
            );
        }

        return 0.0;
    }

    /**
     * Is the operator's election policy fail-closed? See
     * {@see self::LOCK_FAIL_CLOSED_ENV}.
     */
    private function electionFailClosed(): bool
    {
        $value = getenv(self::LOCK_FAIL_CLOSED_ENV);

        return is_string($value) && $value !== '' && $value !== '0';
    }

    /**
     * Elect this worker as the single syncer for the tick.
     *
     * Non-blocking exclusive flock() on a per-username lockfile; the lock is
     * per open file description, so it excludes the sibling forked workers.
     * Returns the held handle, or null when another worker already holds it.
     *
     * Hardening laws (phlix-anilist-027, phlix-anilist-053):
     *  - the file lives inside the private 0700 per-UID directory from
     *    {@see syncLockDir()}, created here on demand; a pre-existing
     *    directory carrying group/world permission bits or NOT owned by our
     *    UID is a planted suppression base and is refused (fail-open/
     *    fail-closed then decides the tick); the verdict is the shared
     *    {@see electionDirProblem()} the budget slot and the cursor file
     *    answer to as well (S-anilist-014), so no writer trusts the base
     *    more than the election does;
     *  - newly created files are opened under a 0077 umask so they land
     *    0600 — world-writable /tmp neighbours can neither read the name's
     *    existence nor flock it afterwards;
     *  - the handle is fstat-verified BEFORE flocking: a file whose mode is
     *    not 0600 or whose UID is not ours cannot have been created by this
     *    law, so it is somebody else's plant on the (salted, if set) path.
     *    It is reported and refused, never flocked through and never
     *    chmod'd into compliance — taking ownership of a file we did not
     *    create is exactly the confusion this check ends;
     *  - a false return hands the tick to the policy branch in
     *    {@see runScheduledSync()} — fail OPEN with a visible warning by
     *    default (a read-only temp dir must not disable syncing; the old
     *    silent-proceed posture kept its outcome, lost its invisibility),
     *    fail CLOSED under {@see self::LOCK_FAIL_CLOSED_ENV}.
     *
     * No native return type: the success arm is a stream resource, and
     * resource is not a type a PHP signature can name — the docblock union
     * below is the signature truth for this method (phlix-anilist-046).
     *
     * @return resource|false|null handle, false = no usable lockfile (policy decides), null = lost election
     */
    protected function acquireSyncLock()
    {
        $dir = $this->syncLockDir();
        $problem = $this->electionDirProblem($dir);

        if ($problem !== null) {
            if ($problem[0] === 'mode') {
                $this->logger->warning(
                    'AniList: election lock directory refused — unexpected mode (want 0700, saw '
                    . $problem[1] . ' group/world bits set) on ' . $dir
                );
            } elseif ($problem[0] === 'owner') {
                $this->logger->warning(
                    'AniList: election lock directory is owned by another user — refusing it '
                    . '(pre-creation suppression?) instead of syncing on a contested path: ' . $dir
                );
            }

            return false;
        }

        $uid = getmyuid();
        $path = $this->syncLockPath();

        // 0077 umask around the create so mode 'c' cannot birth a 0666 file;
        // umask() is process-wide and restored immediately (workers are
        // single-threaded event loops; the window holds no await point).
        $previousUmask = umask(0077);
        $handle = @fopen($path, 'c');
        umask($previousUmask);

        if ($handle === false) {
            return false;
        }

        $stat = fstat($handle);
        $mode = is_array($stat) ? ((int) $stat['mode'] & 0777) : -1;
        $owned = $uid === false || !is_array($stat) || (int) $stat['uid'] === $uid;

        if ($mode !== 0600 || !$owned) {
            fclose($handle);
            $this->logger->warning(
                'AniList: election lockfile refused — unexpected mode (want 0600, saw '
                . decoct($mode) . ') or foreign owner on ' . $path
            );

            return false;
        }

        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return null;
        }

        return $handle;
    }

    /**
     * Release the election lock taken by {@see acquireSyncLock()}.
     *
     * The name is unlinked WHILE the flock is still held, then the lock is
     * dropped and the handle closed (phlix-anilist-053): a rival that opens
     * the path before the unlink blocks on the still-flocked old inode, so
     * holding the lock across the unlink NARROWS the window the unlink would
     * otherwise open — it does not close it. A rival that fopens after the
     * unlink returns but before the LOCK_UN below creates a FRESH inode it
     * can flock immediately; the next tick's election arbitrates that race
     * and the consequence is bounded (at most one duplicated sync pass).
     * No real waiter can block long here anyway: the election is
     * non-blocking, so losers skip the tick and only retry on the next
     * interval, seconds to minutes after this release completes.
     * The net effect is zero residue in the election directory between
     * ticks. A false or null (never-acquired) handle is a no-op.
     *
     * The name unlinked is the one THIS handle was opened on, read back off
     * the handle (S-anilist-014 / phlix-anilist-033): re-deriving it from
     * the current settings would unlink wherever the account moved to
     * mid-tick and leave the lock actually held sitting in the election
     * directory forever — residue a later election cannot even see, since
     * the name no longer matches any live settings.
     *
     * @param resource|false|null $handle handle from {@see acquireSyncLock()}; false/null are no-ops
     */
    protected function releaseSyncLock($handle): void
    {
        if (!is_resource($handle)) {
            return;
        }

        $meta = stream_get_meta_data($handle);
        $acquiredPath = is_string($meta['uri'] ?? null) && $meta['uri'] !== ''
            ? $meta['uri']
            : $this->syncLockPath();

        @unlink($acquiredPath);
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /**
     * Pace between watchlist page fetches (phlix-anilist-040).
     *
     * Prefers the cooperative {@see \Workerman\Timer::sleep()}: inside a live
     * coroutine it yields the worker to the event loop for the full interval.
     * When no coroutine can yield here the wait is REFUSED at full length —
     * the old fallback usleep()ed the whole pacing interval per page, so a
     * 100-page walk blocked the resident worker ~70s per status (~350s per
     * tick, election lock held). Now the block is bounded to
     * {@see self::PAGE_SLEEP_BLOCK_CAP_SEC} per page and the degradation is
     * announced once per enable cycle. The walk still completes: on such
     * hosts the blocking-cURL fetch latency itself dominates the 50ms floor,
     * and strict rate discipline belongs to the shared budget ledger and the
     * transport's 429 ladder, which already bound the dials beside it.
     *
     * The cooperativeSleepAvailable()/microSleep() seam pair mirrors the
     * addOneShotTimer() posture: the raw runtime questions sit where a test
     * can pin each branch without a real Workerman runtime.
     */
    protected function pageSleep(float $seconds): void
    {
        if ($seconds <= 0.0) {
            $this->pacingWaitUnpaid = false;

            return;
        }

        if ($this->cooperativeSleepAvailable($seconds) === true) {
            $this->pacingWaitUnpaid = false;

            return;
        }

        $this->notePacingDegraded();
        $this->microSleep(min($seconds, self::PAGE_SLEEP_BLOCK_CAP_SEC));
        // The degraded branch blocked at most the cap, so a request past it
        // leaves the remainder owed (anilist-069). The walk reads this flag
        // only after a shared-budget wait and hands that owed page to the
        // scheduler rather than under-paying it into a compounding debt.
        $this->pacingWaitUnpaid = $seconds > self::PAGE_SLEEP_BLOCK_CAP_SEC;
    }

    /**
     * Whether Timer::sleep() would actually yield this runtime.
     *
     * Workerman may be absent entirely (suggested-only dependency) or present
     * outside any coroutine (no event loop to hand back to); either way the
     * call throws and cannot pace cooperatively.
     */
    protected function cooperativeSleepAvailable(float $seconds): bool
    {
        if (class_exists(\Workerman\Timer::class) === false) {
            return false;
        }

        try {
            \Workerman\Timer::sleep($seconds);

            return true;
        } catch (\Throwable) {
            // No Workerman runtime, or no coroutine context to yield in.
            // A workerman build without sleep() lands here too (thrown
            // Error is a Throwable), so no method_exists() probe is needed.
            return false;
        }
    }

    /**
     * Bounded blocking floor for page pacing on non-yielding hosts.
     * Protected so tests pin the cap without burning real wall time.
     */
    protected function microSleep(float $seconds): void
    {
        usleep((int) ($seconds * 1_000_000));
    }

    /**
     * Announce degraded page pacing once per enable cycle (latch law shared
     * with the metadata-hook and election latches).
     */
    private function notePacingDegraded(): void
    {
        if ($this->pacingDegradeLogged === true) {
            return;
        }

        $this->pacingDegradeLogged = true;

        $this->logger->warning(
            'AniList: cooperative pacing unavailable on this host; page sleeps bounded to the block cap',
            ['block_cap_sec' => self::PAGE_SLEEP_BLOCK_CAP_SEC]
        );
    }

    /**
     * Sync watchlist status from AniList to Phlix.
     *
     * Walks the five synced statuses in order. When a status walk aborts at
     * its page checkpoint (the sync gate closed mid-walk) or under the shared
     * budget, the remaining
     * statuses are NOT started with the stale configuration, and the
     * completed line is never logged for a partial pass — the aborting seam
     * inside {@see syncStatusList()} owns the report.
     *
     * @return void
     */
    private function syncWatchlistFromAniList(): void
    {
        if ($this->api === null || $this->itemRepository === null) {
            return;
        }

        $username = $this->settings->username;
        if ($username === '') {
            return;
        }

        // Split-brain law (phlix-anilist-022): never walk a list that the
        // token's own account does not answer to — the reads below are
        // userName-addressed while every write-back follows the token. A
        // refusal was already logged loudly by the check; a shared-budget
        // pause (phlix-anilist-011) stops the walk the same way, to be
        // retried by the next scheduled tick.
        if ($this->usernameMatchesTokenAccount() !== self::PAIRING_MATCHES) {
            return;
        }

        $logUsername = self::usernameForLog($username);

        $this->logger->info('AniList: starting watchlist sync', [
            'username' => $logUsername,
        ]);

        $statuses = self::SYNC_STATUSES;

        // Resume law (anilist-069 / S-anilist-018): a prior hop on a
        // non-yielding host owed a page it could not pay for in-process and
        // saved its position instead of restarting the whole walk from page 1.
        // A saved position is consumed exactly once here and cleared, so a
        // completed pass never replays it; one carrying a DIFFERENT account
        // fingerprint is dropped (it belongs to a swapped account, and the
        // delta below re-derives cleanly for the live one). A position naming a
        // status this build does not walk is dropped on the same contract — the
        // loop below skips every status ahead of the saved one, so an
        // unresumable status name would skip the WHOLE walk and report it
        // covered. A resumed hop rides the ORIGINAL walk's watermark, cursor,
        // full-set-trust and coverage verdict: the delta law stamps a walk
        // before its first dial, and re-stamping mid-resume would let entries
        // changed between the hops hide below a later filter — while a coverage
        // verdict re-seeded to true would let a capped or faulted status ahead
        // of the saved page advance that watermark and feed the sweep (r1
        // cure). The survivor sets are kept intact across a resume so the
        // removal sweep still sees every id the walk witnessed earlier.
        $resume = $this->walkResume;
        $this->walkResume = null;
        $resuming = is_array($resume)
            && $this->cursorIdentity() === ($resume['identity'] ?? null)
            && in_array($resume['status'], $statuses, true);

        if ($resuming === true) {
            /** @var array{status: string, page: int, watermark: int, cursor: int|null, full_set_trusted: bool, covered_so_far?: bool, identity: string|null} $resume */
            $watermark = $resume['watermark'];
            $cursor = $resume['cursor'];
            $fullSetTrusted = $resume['full_set_trusted'];
            // A position written before this field existed carries no verdict;
            // "not covered" is the answer that holds the watermark, so doubt
            // costs one re-pass and never a silent sync loss.
            $walkCovered = $resume['covered_so_far'] ?? false;
        } else {
            $resume = null;

            // Delta law (phlix-anilist-019): the watermark is taken BEFORE the
            // first dial and pushed back by the skew margin, so an entry
            // changed while this walk runs — and anything the server stamped
            // before walk start at all — sits at or above it and the next
            // delta catches it; a walk-end clock would let mid-walk edits
            // vanish. The margin (WATERMARK_SKEW_MARGIN_SEC) is the belt for
            // a host clock running ahead of upstream, whose bare walk-start
            // stamp could outpace the server's own clock and bury edits below
            // the watermark. With no trusted cursor (first run, healed file,
            // account swap) this is the full walk of old; with one, every page
            // asks only for what changed since the stamp.
            $watermark = $this->watermarkNow() - self::WATERMARK_SKEW_MARGIN_SEC;
            $cursor = $this->readSyncCursor();

            // Full-set trust law (S-anilist-37 / phlix-anilist-050): a delta walk
            // answers CHANGES ONLY, so absence from its pages proves nothing.
            // Only a walk that started with no trusted cursor pulled the complete
            // upstream set — only that walk may treat an unseen stamp as a
            // removal. The cursor law itself is untouched either way.
            $fullSetTrusted = $cursor === null;
            $walkCovered = true;

            // Removal-convergence bookkeeping: the ids the walk witnesses are the
            // surviving entries; {@see syncStatusList()} fills both sets page by
            // page and the sweep below consults them only on a trusted full walk.
            $this->walkSeenMalIds = [];
            $this->walkSeenAnilistIds = [];
        }

        // Walk-scope stamps: deferWalkPage() reads these (not the locals) to
        // rebuild a resume position from deep inside the page loop.
        $this->walkWatermark = $watermark;
        $this->walkFullSetTrusted = $fullSetTrusted;
        $this->walkCoveredSoFar = $walkCovered;

        // One walk, one account (S-anilist-014): the fingerprint taken here
        // is what every page of every status is re-checked against, so a
        // configure() that swaps in a different token or username while this
        // walk is yielded stops the walk at its next page seam instead of
        // dialing the old list under the new account's ledger.
        $walkIdentity = $this->cursorIdentity();

        // Coverage accumulator for the whole walk: seeded above from the saved
        // verdict on a resume, from true on a fresh pass — never re-initialised
        // here, or a resume hop would overwrite the verdict it just inherited
        // (S-anilist-018 r1 cure).
        foreach ($statuses as $index => $status) {
            // A resumed walk skips the statuses ahead of the saved one and
            // picks the owed one up at its saved page. "Skipped" is lawful only
            // because the prior hops' verdict travels in
            // `$resume['covered_so_far']` (seeded into $walkCovered above): a
            // capped or API-faulted status ahead of the saved page stays
            // un-covered and holds the watermark instead of being waved past.
            $startPage = 1;
            if (is_array($resume)) {
                if ($status !== $resume['status']) {
                    continue; // walked by an earlier hop; verdict carried
                }

                $startPage = (int) $resume['page'];
                $resume = null; // consumed; later statuses run in full
            } elseif ($index > 0) {
                // Each status is its own userName+status query chain — pace
                // the walk between statuses the way pages pace inside one.
                $this->pageSleep(self::SYNC_PAGE_PACING_SEC);
            }

            $statusCovered = true;
            $statusDeferred = false;
            $statusWalked = $this->syncStatusList(
                $username,
                $status,
                $cursor,
                $statusCovered,
                $walkIdentity,
                $startPage,
                $statusDeferred
            );

            if ($statusWalked !== true) {
                return; // gate closed or account swapped; the abort logged itself
            }

            if ($statusDeferred === true) {
                // The page seam owed a wait this host cannot sleep; the
                // position is saved and the next hop armed. No cursor advance,
                // no completed line, no sweep — the walk is unfinished.
                return;
            }

            if ($statusCovered === false) {
                $walkCovered = false;
            }

            // Mirror the running verdict for the next page seam: a deferral
            // inside a LATER status has to carry what these statuses proved
            // (S-anilist-018 r1 cure).
            $this->walkCoveredSoFar = $walkCovered;
        }

        if ($walkCovered === true) {
            // Every status ended on a short page under this watermark's
            // filter: the delta is complete up to the pre-walk stamp, so
            // the cursor may advance. Partial walks hold it.
            $this->storeSyncCursor($watermark);

            // Removal sweep (S-anilist-37 / phlix-anilist-050): ONLY a fully
            // covered FULL walk has seen the complete upstream set, so only
            // here may a stamp the walk never witnessed be retracted. Delta
            // walks, capped walks and API-faulted walks must never sweep —
            // their pages are not proof of absence. Runs AFTER the cursor
            // store, owns its own fault handling, and never sleeps: the
            // S-17 cursor and pacing laws are untouched.
            if ($fullSetTrusted === true) {
                $this->convergeRemovedEntries();
            }
        }

        $this->logger->info('AniList: watchlist sync completed', [
            'username' => $logUsername,
        ]);
    }

    /**
     * Sync a specific status list from AniList.
     *
     * The list is walked page by page ({@see self::SYNC_PAGE_SIZE} per fetch,
     * stable MEDIA_ID order server-side) until a page comes back short — a
     * single page-1 fetch silently truncated every watchlist beyond 50
     * entries per status. The walk is capped at {@see self::MAX_SYNC_PAGES}
     * pages and hitting the cap warns loudly.
     *
     * Checkpoint law (phlix-anilist-015): the {@see syncGateOpen()} gate is
     * re-read at the top of every page, before the pacing sleep and before
     * the fetch. On a cooperative host the walk yields inside {@see pageSleep()}
     * (on a non-yielding host that sleep is bounded to the block cap —
     * phlix-anilist-040) and inside every
     * HTTP fetch on a resident worker, and a configure()/disable can run in
     * that gap; without the re-read the client captured at entry (old token,
     * or one behind a now-closed master gate) keeps dialing for minutes. A
     * closed gate aborts the walk loudly — entries already written stay
     * written, and the false result stops the remaining statuses and the
     * completed line. The same seam re-reads the account fingerprint
     * (S-anilist-014 / phlix-anilist-028): a gate can only say "still
     * configured", never "still the SAME account", and a swap that keeps
     * the gate open must not spend the new account's request budget to
     * advance the old account's watermark — so a fingerprint drift aborts
     * on the identical contract.
     *
     * @param string $username AniList username
     * @param string $status Status to sync
     * @param int|null $updatedAtGe Walk watermark passed through to every
     *                              page dial (delta walk); null dials the
     *                              full list unchanged.
     * @param bool|null $fullyCovered Out-param: true when this status ended
     *                                on a short page, false when the API
     *                                failed mid-list or the pagination cap
     *                                was hit — the walk ended under its own
     *                                rules either way, but it did not see
     *                                everything, so the cursor must hold
     *                                (phlix-anilist-019). Optional by-ref:
     *                                the pacing pins keep invoking this
     *                                with two args.
     * @param string|null $walkIdentity Identity fingerprint the WHOLE walk
     *                                was elected under, from
     *                                {@see cursorIdentity()}; null (the
     *                                two-arg pacing-pin shape) anchors on
     *                                this status's own entry fingerprint.
     *                                Either way every page re-reads the
     *                                current one and a mismatch aborts
     *                                (S-anilist-014).
     * @param int $startPage First page to dial: 1 for a fresh status walk, or
     *                       the saved page of a resumed hop (anilist-069). The
     *                       per-status page budget is measured from here, so a
     *                       resume continues the ORIGINAL walk's page count
     *                       rather than restarting it.
     * @param bool|null $deferred Out-param: true when the shared budget owed a
     *                       wait this non-yielding host could not pay in-process
     *                       and the page was handed to the scheduler
     *                       ({@see deferWalkPage()}) — the walk neither aborted
     *                       (gate/identity) nor finished; it paused with its
     *                       position saved. Optional by-ref like the others.
     *
     * @return bool False only when the walk aborted (the page checkpoint or a
     *              shared-budget pause past the starvation cap);
     *              true when it ended under its own rules (short page, cap,
     *              an API failure already logged in place, or a scheduler
     *              deferral — distinguish the last by $deferred).
     *
     * @param-out bool $fullyCovered
     * @param-out bool $deferred
     */
    private function syncStatusList(
        string $username,
        string $status,
        ?int $updatedAtGe = null,
        ?bool &$fullyCovered = null,
        ?string $walkIdentity = null,
        int $startPage = 1,
        ?bool &$deferred = null
    ): bool {
        $api = $this->api;
        $fullyCovered = true;
        $deferred = false;
        if ($api === null) {
            return true;
        }

        $identityAnchor = $walkIdentity ?? $this->cursorIdentity();

        for ($page = $startPage; $page <= self::MAX_SYNC_PAGES; $page++) {
            if (!$this->syncGateOpen()) {
                $this->logger->warning(
                    'AniList: watchlist sync aborted at the page checkpoint; configuration changed mid-walk',
                    [
                        'username' => self::usernameForLog($username),
                        'status' => $status,
                        'page' => $page,
                    ]
                );

                return false;
            }

            // Cursor-identity law at the page seam (S-anilist-014 /
            // phlix-anilist-028): the gate above refuses a CLEARED or
            // disabled account, but a SWAP to another fully-configured
            // account walks straight past it — the pages still dial the
            // username captured at walk start while the budget slot and the
            // watermark bind to whatever the settings hold NOW. That spends
            // one account's request budget to advance another account's
            // watermark, so a changed fingerprint aborts at the same seam,
            // loudly, on the same contract as the gate checkpoint.
            if ($this->cursorIdentity() !== $identityAnchor) {
                $this->logger->warning(
                    'AniList: watchlist sync aborted at the page checkpoint; account identity changed mid-walk',
                    [
                        'username' => self::usernameForLog($username),
                        'status' => $status,
                        'page' => $page,
                    ]
                );

                return false;
            }

            if ($page > 1) {
                $this->pageSleep(self::SYNC_PAGE_PACING_SEC);
            }

            // Every page of the walk is one dial against the shared per-account
            // budget (phlix-anilist-011): the claim stretches the floor pause
            // when other chains hold the slot, and a walk starved past the cap
            // aborts at the page seam — same contract as the gate checkpoint,
            // because holding the election lock while budget-starved would let
            // this worker monopolise the account with nobody dialing.
            $wait = $this->claimBudgetSlot();
            if ($wait > self::WALK_BUDGET_WAIT_MAX_SEC) {
                $this->logger->warning(
                    'AniList: watchlist sync paused under the shared request budget; '
                    . 'aborting the walk at the page seam',
                    [
                        'username' => self::usernameForLog($username),
                        'status' => $status,
                        'page' => $page,
                        'wait_sec' => round($wait, 3),
                    ]
                );

                return false;
            }

            if ($wait > 0.0) {
                $this->pageSleep($wait);

                // Deferral law (anilist-069 / S-anilist-018): on a host with
                // no coroutine to yield into, pageSleep() blocked only the cap
                // and the remainder is owed. The old posture under-paid it and
                // dialed on, so the unpaid floor re-presented at the next
                // claim and the ledger debt compounded by (spacing − page
                // latency) per page until a long walk crossed the starvation
                // cap above and aborted to page 1. Instead, hand THIS page to
                // the scheduler: save the position and arm a one-shot, then
                // return without dialing. Real wall-clock passes on the hop,
                // the slot comes due, and the debt drains instead of
                // compounding. A yielding host (or a wait inside the cap) paid
                // in full above, so it never lands here and keeps walking page
                // by page exactly as before.
                if ($this->pacingWaitUnpaid === true) {
                    $this->deferWalkPage($username, $status, $page, $updatedAtGe, $wait);
                    $fullyCovered = false;
                    $deferred = true;

                    return true;
                }
            }

            try {
                $entries = $api->getUserAnimeList($username, $status, $page, self::SYNC_PAGE_SIZE, $updatedAtGe);
                $this->noteApiSuccess();
            } catch (AniListApiException $e) {
                // Ended under its own rules — but the list is not fully
                // walked, and the watermark must not advance past an entry
                // this dial never saw (phlix-anilist-019).
                $fullyCovered = false;
                $this->noteApiFailure($e);
                $this->logger->warning('AniList: failed to sync status list', [
                    'username' => self::usernameForLog($username),
                    'status' => $status,
                    'page' => $page,
                    'error' => $e->getMessage(),
                ]);

                return true;
            }

            // Batch the local-id resolution for this page (S-anilist-16 /
            // phlix-anilist-007): one resolve pass over the page's DISTINCT
            // mal_ids replaces one host scan per entry — the single-value
            // metadata lookup is an unindexed JSON_EXTRACT full scan, so a
            // worst-case walk used to cost ~25k table scans per tick.
            $pageMalIds = [];
            foreach ($entries as $entry) {
                $entryMedia = $entry['media'] ?? null;
                if (is_array($entryMedia) === true) {
                    // Witness this entry as present upstream regardless of
                    // whether it resolves locally — the full-walk removal
                    // sweep (S-anilist-37) treats both identities as survival
                    // proof, and a MAL binding may be absent while the list
                    // entry itself is plainly there.
                    if (is_int($entryMedia['idMal'] ?? null) === true) {
                        $pageMalIds[(int) $entryMedia['idMal']] = true;
                        $this->walkSeenMalIds[(int) $entryMedia['idMal']] = true;
                    }
                    if (is_int($entryMedia['id'] ?? null) === true) {
                        $this->walkSeenAnilistIds[(int) $entryMedia['id']] = true;
                    }
                }
            }
            $pageRows = $this->resolveMediaItemRowsByMalIds(array_keys($pageMalIds));

            foreach ($entries as $entry) {
                $media = $entry['media'] ?? null;
                if (!is_array($media)) {
                    continue;
                }

                $malId = is_int($media['idMal'] ?? null) ? $media['idMal'] : null;
                if ($malId === null) {
                    continue;
                }

                $anilistId = is_int($media['id'] ?? null) ? $media['id'] : null;
                $this->updateWatchlistStatus($malId, $anilistId, $status, $entry, $pageRows);
            }

            if (count($entries) < self::SYNC_PAGE_SIZE) {
                return true; // short (or empty) page = end of this status's list
            }
        }

        // Cap hit with a page still owing: remainder unseen, so the
        // watermark holds even though the walk "completed" (019).
        $fullyCovered = false;
        $this->logger->warning('AniList: status list hit the pagination cap; remainder not synced', [
            'username' => self::usernameForLog($username),
            'status' => $status,
            'pages' => self::MAX_SYNC_PAGES,
        ]);

        return true;
    }

    /**
     * Save the position of a walk the shared budget owed but this host could
     * not pay for in-process, and hand the next hop to the scheduler
     * (anilist-069 / S-anilist-018).
     *
     * The claim already advanced the shared slot one spacing beyond the wait
     * it just reported, so the owed page is not lost — it is merely unpaid.
     * Storing {status, page, watermark, cursor, full_set_trusted,
     * covered_so_far, identity} lets {@see syncWatchlistFromAniList()} pick the
     * SAME walk up at the SAME delta filter, instead of the old
     * abort-and-restart-that-redialed every page from 1. The hop is armed
     * ceil(wait) + {@see self::WALK_RESUME_TICK_SEC}
     * seconds out: past the point where the slot the claim booked comes due,
     * so one hop walks exactly one page and the ledger debt drains rather than
     * compounding. No cursor is stored here — the walk is unfinished, and the
     * delta law holds the watermark until a status ends on a short page.
     *
     * @param int|null $cursor The trusted previous watermark the pages dial
     *                         under (the delta filter), distinct from the
     *                         pre-walk stamp the position also carries.
     */
    private function deferWalkPage(
        string $username,
        string $status,
        int $page,
        ?int $cursor,
        float $wait
    ): void {
        $this->walkResume = [
            'status' => $status,
            'page' => $page,
            'watermark' => $this->walkWatermark,
            'cursor' => $cursor,
            'full_set_trusted' => $this->walkFullSetTrusted,
            // The verdict of every status BEFORE this one (the status that
            // owes the page has no verdict yet — it is unfinished and is
            // re-entered at $page). Without this bit the resume hop would
            // re-seed coverage to true, skip a capped or faulted status ahead
            // of the saved page, advance the delta watermark over pages nobody
            // fetched and let the removal sweep retract live entries
            // (S-anilist-018 r1 cure).
            'covered_so_far' => $this->walkCoveredSoFar,
            'identity' => $this->cursorIdentity(),
        ];

        $delaySeconds = (int) ceil($wait) + self::WALK_RESUME_TICK_SEC;
        $this->armWalkResumeTimer($delaySeconds);

        $this->logger->info('AniList: watchlist walk deferred to the scheduler under the shared request budget', [
            'username' => self::usernameForLog($username),
            'status' => $status,
            'page' => $page,
            'wait_sec' => round($wait, 3),
            'resume_in_sec' => $delaySeconds,
        ]);
    }

    /**
     * Arm the one-shot that resumes a deferred walk page.
     *
     * Same generation-guard posture as {@see armDrainTimer()}: the closure
     * captures the current {@see self::$drainGeneration} and refuses to run if
     * it has moved (a disable bumps it) OR if the saved position was cleared
     * (configure()/onDisable() drop it, and a completed pass consumes it). The
     * tick simply re-enters {@see runScheduledSync()}, which re-elects, re-
     * checks the gate and the auth circuit, and resumes the saved walk — so a
     * deferred page is subject to every safety seam a periodic tick already is,
     * not a privileged path. When no timer can be armed (not a Workerman
     * worker) the position stays saved and the next periodic tick continues
     * the walk; the deferral never depends on the one-shot landing. The same
     * is true when the armed hop is REFUSED by one of those seams (gate closed,
     * auth circuit open, a rival holds the election lock): the one-shot is spent
     * and no replacement is armed, so the owed page waits for the next periodic
     * tick rather than being lost — degraded latency, never a lost position or
     * a re-dialed page.
     */
    private function armWalkResumeTimer(int $delaySeconds): void
    {
        $generation = $this->drainGeneration;
        $armed = $this->addOneShotTimer($delaySeconds, function () use ($generation): void {
            if ($generation !== $this->drainGeneration || $this->walkResume === null) {
                return; // stale hop, or the position was cleared — never dial
            }

            $this->runScheduledSync();
        });

        if ($armed !== true) {
            $this->logger->debug(
                'AniList: walk resume timer unavailable; the next sync tick continues the deferred walk'
            );
        }
    }

    /**
     * Read the list owner's score format from a media-list entry, gated
     * through the enum discipline at the write boundary (phlix-anilist-005).
     *
     * ScoreFormat is a GraphQL enum: every legal value is ASCII
     * uppercase letters, digits and underscores (POINT_100,
     * POINT_10_DECIMAL). The whitelist match IS the scrub and the cap in
     * one — a degenerate feed cannot store control-char soup, markup or a
     * megabyte payload into metadata_json, because anything not
     * enum-shaped is dropped whole (null) rather than stored raw. The
     * storedEnum scrub/cap idiom was NOT used here: it would keep a
     * 100-char residue of such a payload, and an enum slot holds one of
     * a closed set of short tokens, not prose. \z anchors at true string
     * end — PCRE $ alone also matches before a trailing newline.
     *
     * @param array<string, mixed> $entry Media list entry
     *
     * @return string|null e.g. POINT_100, POINT_10_DECIMAL; null when
     *                     absent or not enum-shaped
     */
    private static function readScoreFormat(array $entry): ?string
    {
        $user = $entry['user'] ?? null;
        $options = is_array($user) ? ($user['mediaListOptions'] ?? null) : null;
        $format = is_array($options) ? ($options['scoreFormat'] ?? null) : null;

        if (is_string($format) === false) {
            return null;
        }

        return preg_match('/^[A-Z0-9_]{1,64}\z/', $format) === 1 ? $format : null;
    }

    /**
     * Guard the remote score at the watchlist write boundary (S-anilist-008).
     *
     * MediaList.score is a Float and a degenerate feed can carry numerics
     * no JSON consumer survives: json_decode('1e999') answers INF, and both
     * INF and NAN pass is_float() — yet json_encode() REFUSES them by
     * default, so one stored non-finite score poisons the WHOLE merged
     * metadata blob and every later read of the item fails, not just the
     * score. Every AniList ScoreFormat caps at or below the POINT_100
     * scale, so a finite value outside [0, 100] cannot be a score in any
     * format either. Null is the only safe answer for all of them: the
     * gap-fill merge never stores empty, so the key is simply not written.
     *
     * @param mixed $rawScore Decoded remote score value
     *
     * @return int|float|null The score, or null when it is not one
     */
    private static function sanitizeRemoteScore(mixed $rawScore): int|float|null
    {
        if (is_int($rawScore) === false && is_float($rawScore) === false) {
            return null;
        }

        if (is_float($rawScore) === true && is_finite($rawScore) === false) {
            return null; // INF / NAN: unencodable into metadata_json
        }

        return $rawScore >= 0 && $rawScore <= 100 ? $rawScore : null;
    }

    /**
     * Update watchlist status for a media item.
     *
     * @param int $malId MyAnimeList ID
     * @param int|null $anilistId AniList ID
     * @param string $status AniList status
     * @param array<string, mixed> $entry Full list entry from AniList
     * @param array<int, array<string, mixed>|null>|null $pageRows Batch-resolved
     *        rows for the CURRENT walk page, keyed by mal_id: a hit is the row,
     *        a null entry is a DEFINITIVE miss (dialled once per page, never a
     *        skip reason) so an entry can be answered with zero further
     *        queries. A present map suppresses per-entry resolution entirely
     *        for its keys; an ABSENT map (plain 4-arg call) keeps the inline
     *        one-per-call contract intact.
     *
     * @return void
     */
    private function updateWatchlistStatus(
        int $malId,
        ?int $anilistId,
        string $status,
        array $entry,
        ?array $pageRows = null
    ): void {
        if ($this->itemRepository === null) {
            return;
        }

        // AniList's MediaList.score is a Float — users score in halves (8.5).
        // An is_int()-only boundary silently nulled every half-point score,
        // so the authoritative watchlist write carried no score at all.
        // Accept the decoded numeric (int|float); anything else is not a
        // score and contributes nothing (the merge never stores empty).
        // The numeric is additionally guarded against INF/NAN and values
        // outside the POINT_100 bounds — an unguarded one poisons the whole
        // metadata blob at json_encode (S-anilist-008 / phlix-anilist-004).
        $rawScore = $entry['score'] ?? null;

        $metadata = [
            'anilist_id' => $anilistId,
            'anilist_status' => $status,
            'anilist_score' => self::sanitizeRemoteScore($rawScore),
            // Stored alongside (not normalized): the raw score is only meaningful
            // with its scale (POINT_100 85 vs POINT_10_DECIMAL 8.5) — ANL-19.
            'anilist_score_format' => self::readScoreFormat($entry),
            'anilist_progress' => is_int($entry['progress'] ?? null) ? $entry['progress'] : null,
            // The AniList favourite flag is deliberately absent: this path
            // never fetches it, and hardcoding it false wrote a lie into
            // metadata_json — false is NON-empty to the gap-fill merge, so a
            // later enrichment pass preserves it and could never correct it;
            // an absent key is a gap a real value can still fill — M-ANILIST-14.
        ];

        // Map the entry back to a local row through the host metadata lookup,
        // then CARRY the resolved row into the write (phlix-anilist-018): the
        // row this resolve just read is the row the UPDATE needs — re-reading
        // it by id was the third DB round trip of an enriched entry. Every
        // skip reason (old-host degrade once-per-worker, genuine miss
        // per-entry) is logged inside resolveMediaItemRowByMalId() itself —
        // release-matrix notes there (phlix-anilist-020). A walked page hands
        // in its batch map (S-anilist-16): one set dial per page answers all
        // of it, and a null entry there is a definitive miss, not a reason to
        // dial again.
        $row = $pageRows !== null && array_key_exists($malId, $pageRows)
            ? $pageRows[$malId]
            : $this->resolveMediaItemRowByMalId($malId);
        if ($row === null) {
            return;
        }

        $mediaItemId = $row['id'] ?? null;

        if (is_string($mediaItemId) === false || $mediaItemId === '') {
            // The row carries no usable id: nothing to update. The resolve's
            // own logs stand; a malformed host row is not this writer's guess.
            return;
        }

        // S-anilist-010 / phlix-anilist-009: a row that answers without a
        // decoded `metadata` array (e.g. shaped `{metadata_json: string}`)
        // holds state this writer cannot see; carrying it as empty would let
        // the whole-column rewrite clobber its canonical keys. Refuse.
        $carriedMetadata = self::readableRowMetadata($row);
        if ($carriedMetadata === null) {
            $this->logger->debug(
                'AniList: resolved watchlist row carries no decoded metadata array; write-back refused',
                ['media_item_id' => $mediaItemId, 'mal_id' => $malId]
            );

            return;
        }

        // Watchlist fields are authoritative for the AniList namespace, so they
        // OVERWRITE previously stored anilist_* values — the gap-fill mode used
        // by enrichment could never move a stored status (M-ANILIST-01).
        $this->updateMediaItemMetadata($mediaItemId, $metadata, true, $carriedMetadata);
    }

    /**
     * Resolve the local media item ROW behind a MyAnimeList ID stored in the
     * item's metadata blob.
     *
     * Answers the whole hydrated row, not just its id, so the watchlist write
     * can carry it straight to its UPDATE (phlix-anilist-018).
     *
     * Uses the host {@see ItemRepository::findByMetadataField()}, which exists
     * on host master (phlix-server bfd4af98) but NOT in the released v1.2.x
     * tags — hence the runtime probe: calling it blind would fatal every
     * watchlist tick on a current release host. An old host degrades to the
     * documented skip, reported once per worker at warning level (never
     * silent, never per-entry); a modern host resolves exactly one row whose
     * `metadata_json.mal_id` matches, or null for a genuine per-entry miss
     * (a debug line — the feature works, this item simply has no local row).
     *
     * @param int $malId MyAnimeList ID
     *
     * @return array<string, mixed>|null The resolved row, or null when
     *                                   unresolvable (or the row carries no
     *                                   usable id)
     */
    private function resolveMediaItemRowByMalId(int $malId): ?array
    {
        if ($this->itemRepository === null) {
            return null;
        }

        if ($this->hostHasMetadataLookup() === false) {
            // Whole-feature degrade, not this entry's problem: one warning
            // per worker covers the entire walk (phlix-anilist-020).
            if ($this->metadataHookDegradeLogged === false) {
                $this->metadataHookDegradeLogged = true;
                $this->logger->warning(
                    'AniList: host predates the metadata lookup hook (watchlist write-back needs '
                    . 'a phlix-server release containing bfd4af98); status write-back skipped for '
                    . 'every entry until the host is updated - enrichment and progress sync unaffected',
                    ['mal_id' => $malId]
                );
            }

            return null;
        }

        $row = $this->itemRepository->findByMetadataField('mal_id', $malId);
        if ($row === null) {
            $this->logger->debug(
                'AniList: no local item carries this MAL id; watchlist status skipped',
                ['mal_id' => $malId]
            );

            return null;
        }

        $id = $row['id'] ?? null;

        // The ROW is the answer (phlix-anilist-018); only a row without a
        // usable id counts as unresolvable.
        return is_string($id) === true && $id !== '' ? $row : null;
    }

    /**
     * Resolve the local rows behind a WHOLE WALK PAGE of MyAnimeList IDs in
     * one pass (S-anilist-16 / phlix-anilist-007).
     *
     * The single-value {@see resolveMediaItemRowByMalId()} is one host scan
     * per dial — the host query behind it is an unindexed JSON_EXTRACT
     * predicate, and the watchlist walk used to dial it once per entry, up
     * to ~25k full-table scans for a worst-case tick (5 statuses x 100 pages
     * x 50 entries). This resolver takes the page's DISTINCT ids and answers
     * them through one set dial when the host exposes the requested seam
     * ({@see hostSetLookupByMalIds()}), falling back to one dial per
     * DISTINCT id through the existing API on every current host — capped at
     * {@see self::FALLBACK_LOOKUP_MAX_IDS} dials per page
     * (phlix-anilist-006): a 50-entry page costs at most that many
     * unindexed scans, ids past the cap answer null behind a once-per-worker
     * warning, and repeated ids within the page cost zero. (The full
     * reduction to one scan per page needs the host-side generated-column +
     * index schema leg and the set-lookup seam
     * itself, both REQUESTED of phlix-server and out of scope here; the
     * per-scan cost reduction is only provable against a live host.)
     *
     * Every requested id carries an entry in the answer: a row when a local
     * item matched with a usable id, null otherwise — a genuine miss, an
     * unwired repository, a host predating the hook, a row whose host id
     * was unusable, or an id past the per-page fallback cap. Skip reasons
     * log exactly where the single-id path logs
     * them (once-per-worker degrade warning, per-id miss debug); the
     * unwired-repo leg stays silent per the same law.
     *
     * @param list<int> $malIds Distinct MyAnimeList IDs, first-seen order
     *
     * @return array<int, array<string, mixed>|null> id => row|null, one entry
     *                                                per requested id
     */
    private function resolveMediaItemRowsByMalIds(array $malIds): array
    {
        if ($malIds === []) {
            return [];
        }

        if ($this->itemRepository === null) {
            return array_fill_keys($malIds, null);
        }

        if ($this->hostHasMetadataLookup() === false) {
            // Whole-feature degrade, not these entries' problem: one warning
            // per worker covers the entire walk (phlix-anilist-020 law, the
            // same latch the single-id path uses).
            if ($this->metadataHookDegradeLogged === false) {
                $this->metadataHookDegradeLogged = true;
                $this->logger->warning(
                    'AniList: host predates the metadata lookup hook (watchlist write-back needs '
                    . 'a phlix-server release containing bfd4af98); status write-back skipped for '
                    . 'every entry until the host is updated - enrichment and progress sync unaffected',
                    ['mal_id' => $malIds[0]]
                );
            }

            return array_fill_keys($malIds, null);
        }

        // Faults from either layer — a throwing seam implementation or a
        // host call that explodes mid-dial — are caught HERE, at the call
        // site, so both degrade on the same reported path.
        try {
            $set = $this->hostSetLookupByMalIds($malIds);
        } catch (\Throwable $e) {
            $this->logger->warning(
                'AniList: host set metadata lookup faulted; falls back to per-id lookup',
                ['error' => $e->getMessage(), 'count' => count($malIds)]
            );
            $set = null;
        }
        if ($set !== null) {
            // First row wins per mal_id — mirrors the single-value lookup's
            // LIMIT 1 semantics.
            $rowsByMalId = [];
            foreach ($set as $foundRow) {
                // S-anilist-010: a row without a decoded `metadata` array
                // cannot even prove its identity, so it never enters the
                // page map — and a row that DID enter one is guaranteed
                // readable for the write-back carry downstream.
                $foundMetadata = self::readableRowMetadata($foundRow);
                if ($foundMetadata === null) {
                    continue;
                }

                $foundMalId = $foundMetadata['mal_id'] ?? null;
                if (is_int($foundMalId) === false) {
                    continue;
                }

                if (array_key_exists($foundMalId, $rowsByMalId) === false) {
                    $rowsByMalId[$foundMalId] = $foundRow;
                }
            }

            $resolved = [];
            foreach ($malIds as $malId) {
                $row = $rowsByMalId[$malId] ?? null;
                $id = is_array($row) ? ($row['id'] ?? null) : null;
                if (is_string($id) === true && $id !== '') {
                    $resolved[$malId] = $row;

                    continue;
                }

                if ($row !== null) {
                    // Matched but unusable: same as the single-id path's
                    // malformed-row leg — silent, the resolve's shape stands.
                    $resolved[$malId] = null;

                    continue;
                }

                $this->logger->debug(
                    'AniList: no local item carries this MAL id; watchlist status skipped',
                    ['mal_id' => $malId]
                );
                $resolved[$malId] = null;
            }

            return $resolved;
        }

        // Safe local batch through the existing API: per-DISTINCT-id dials,
        // every skip/log semantic riding the single-id resolver unchanged —
        // but BOUNDED (phlix-anilist-006): each dial here is an unindexed
        // JSON_EXTRACT full-table scan, so one page may cost at most
        // FALLBACK_LOOKUP_MAX_IDS of them. Ids past the cap answer null for
        // the page — the same skip a genuine miss produces downstream — and
        // the first overflow in this worker is announced once at warning
        // level, never silent. The cure is the host seam itself
        // (S-anilist-036), not a bigger number here.
        $resolved = [];
        $dials = 0;
        foreach ($malIds as $malId) {
            if ($dials >= self::FALLBACK_LOOKUP_MAX_IDS) {
                if ($this->fallbackCapDegradeLogged === false) {
                    $this->fallbackCapDegradeLogged = true;
                    $this->logger->warning(
                        'AniList: per-id metadata fallback hit its per-page cap; entries past '
                        . self::FALLBACK_LOOKUP_MAX_IDS . ' distinct ids on a page are skipped '
                        . 'to bound unindexed local scans - the host set-lookup seam '
                        . '(findManyByMetadataField) lifts this limit',
                        ['mal_id' => $malId]
                    );
                }

                $resolved[$malId] = null;

                continue;
            }

            $dials++;
            $resolved[$malId] = $this->resolveMediaItemRowByMalId($malId);
        }

        return $resolved;
    }

    /**
     * Set form of the host metadata reverse lookup — the seam REQUESTED of
     * phlix-server by S-anilist-16 (host master has only the single-value
     * findByMetadataField()). Probed, never called blind: same release-matrix
     * law as {@see hostHasMetadataLookup()} (phlix-anilist-002). A host that
     * gains findManyByMetadataField() starts answering the whole page in one
     * scan with no plugin change; a faulting seam is reported once per page
     * and degrades to the per-id fallback.
     *
     * @param list<int> $malIds
     *
     * @return list<array<string, mixed>>|null Matching rows, or null when the
     *                                         host lacks the seam or it
     *                                         faulted (callers fall back)
     */
    protected function hostSetLookupByMalIds(array $malIds): ?array
    {
        if ($this->itemRepository === null) {
            return null;
        }

        if (method_exists($this->itemRepository, 'findManyByMetadataField') === false) {
            return null;
        }

        return $this->itemRepository->findManyByMetadataField('mal_id', $malIds);
    }

    /**
     * Removal convergence for deleted upstream entries (S-anilist-37 /
     * phlix-anilist-050).
     *
     * The walk only WRITES entries it meets; a list entry deleted upstream
     * simply stops appearing, and the merge law (phlix-anilist-020 lineage)
     * is that empty values never clear — so a cleared AniList list left the
     * local mirror asserting a membership the plugin never syncs away. Dialed
     * ONLY from a fully covered FULL walk (the caller owns the trust gate —
     * delta pages prove nothing by absence): every row still stamped with a
     * synced `anilist_status` whose mal_id AND anilist_id the walk never
     * witnessed is gone upstream, and its mirrored status is retracted.
     *
     * Scope of the retraction is exactly `anilist_status`. The identity cache
     * (`anilist_id`) and the value fields (score, score_format, progress)
     * survive: the id is stable identity, not a membership claim, and
     * re-adding upstream rewrites the rest authoritatively.
     *
     * Candidates come through the same probed host seam as the batch
     * reverse-lookup ({@see hostSetLookupByMalIds()} posture). A host without
     * it cannot enumerate stamps, so the sweep degrades behind a latched
     * warning — today's phlix-server master is exactly such a host (the
     * requested `findManyByMetadataField` seam is not in its release matrix
     * yet); legacy stamps converge the moment it lands. A row carrying NEITHER
     * id is unverifiable and stays untouched: absence of proof is not proof
     * of absence. Never throws — the cursor store has already run, and this
     * convergence is enhancement, not a crash surface for the tick.
     *
     * @return void
     */
    private function convergeRemovedEntries(): void
    {
        if ($this->itemRepository === null) {
            return;
        }

        try {
            $candidates = $this->hostSetLookupByStatuses(self::SYNC_STATUSES);
            if ($candidates === null) {
                if ($this->removalDegradeLogged === false) {
                    $this->removalDegradeLogged = true;
                    $this->logger->warning(
                        'AniList: removed-entry convergence skipped; the host metadata set-lookup seam is unavailable'
                    );
                }

                return;
            }

            $removed = 0;
            // The seam's declared row shape is trusted (the same contract
            // resolveMediaItemRowsByMalIds consumes); anything the seam
            // materially gets wrong travels to the catch below.
            foreach ($candidates as $candidate) {
                $mediaItemId = $candidate['id'] ?? null;
                if (!is_string($mediaItemId) || $mediaItemId === '') {
                    continue;
                }

                // S-anilist-010: an undecoded row's blob is invisible here,
                // so the retraction merge (which rewrites the WHOLE
                // metadata_json column from this carry) must refuse rather
                // than assume empty and clobber the canonical keys it holds.
                $carried = self::readableRowMetadata($candidate);
                if ($carried === null) {
                    $this->logger->debug(
                        'AniList: removed-entry convergence skipped an unstamped row; no decoded metadata array',
                        ['media_item_id' => $mediaItemId]
                    );

                    continue;
                }

                $malId = is_int($carried['mal_id'] ?? null) ? $carried['mal_id'] : null;
                $anilistId = is_int($carried['anilist_id'] ?? null) ? $carried['anilist_id'] : null;

                if (
                    ($malId !== null && isset($this->walkSeenMalIds[$malId]))
                    || ($anilistId !== null && isset($this->walkSeenAnilistIds[$anilistId]))
                ) {
                    continue; // witnessed upstream this walk — it survives
                }

                if ($malId === null && $anilistId === null) {
                    // No identity the walk could have matched: this stamp
                    // cannot be proven absent, so it is left as found.
                    $this->logger->debug('AniList: removed-entry convergence left an unverifiable stamped row', [
                        'media_item_id' => $mediaItemId,
                    ]);
                    continue;
                }

                $retracted = $this->updateMediaItemMetadata(
                    $mediaItemId,
                    [],
                    false,
                    $carried,
                    ['anilist_status']
                );
                if ($retracted === true) {
                    $removed++;
                    $this->logger->debug('AniList: mirrored watchlist status cleared for a removed upstream entry', [
                        'media_item_id' => $mediaItemId,
                        'mal_id' => $malId,
                        'anilist_id' => $anilistId,
                    ]);
                }
            }

            if ($removed > 0) {
                $this->logger->info('AniList: removed watchlist entries converged', [
                    'count' => $removed,
                ]);
            }
        } catch (\Throwable $e) {
            // A faulted enumeration is a degrade, not a tick failure: report
            // it once per enable cycle through the same latch.
            if ($this->removalDegradeLogged === false) {
                $this->removalDegradeLogged = true;
                $this->logger->warning(
                    'AniList: removed-entry convergence failed; mirrored statuses were not cleared',
                    ['error' => $e->getMessage()]
                );
            }
        }
    }

    /**
     * Enumerate rows whose metadata carries any of the given synced statuses,
     * through the probed host set-lookup seam (S-anilist-37). Mirrors
     * {@see hostSetLookupByMalIds()} posture exactly: null when the wired
     * repository lacks the seam (the caller degrades); faults travel to the
     * caller's catch.
     *
     * @param list<string> $statuses
     *
     * @return list<array<string, mixed>>|null Matching rows, or null when the
     *                                         host lacks the seam
     */
    protected function hostSetLookupByStatuses(array $statuses): ?array
    {
        if ($this->itemRepository === null) {
            return null;
        }

        if (method_exists($this->itemRepository, 'findManyByMetadataField') === false) {
            return null;
        }

        return $this->itemRepository->findManyByMetadataField('anilist_status', $statuses);
    }

    /**
     * Whether the wired host repository exposes the metadata reverse-lookup
     * hook ({@see ItemRepository::findByMetadataField()}).
     *
     * Split out of {@see resolveMediaItemRowByMalId()} as a protected seam so
     * the offline suites can simulate a release host that lacks the hook:
     * the runtime stub mirrors the modern host surface, so method_exists()
     * cannot be driven false through the object alone. The source pin in
     * AniListPluginOnEnableTest still asserts the real probe lives here.
     */
    protected function hostHasMetadataLookup(): bool
    {
        return $this->itemRepository !== null
            && method_exists($this->itemRepository, 'findByMetadataField');
    }

    /**
     * Look up a media item by ID.
     *
     * @param string $mediaItemId Media item UUID
     *
     * @return MediaItem|null
     */
    private function findMediaItem(string $mediaItemId): ?MediaItem
    {
        if ($this->itemRepository === null) {
            return null;
        }

        $row = $this->itemRepository->findById($mediaItemId);
        if ($row === null) {
            return null;
        }

        return MediaItem::fromRow($row);
    }

    /**
     * MetadataSourceInterface: the canonical source name.
     *
     * The identity string the host `SourceRegistry` keys this source on
     * (`PluginLoader::enable()` → `register($instance)` → `[$source->sourceName()]
     * = $instance`), the value an admin adds to a `metadata.provider_priority`
     * list to sequence AniList against the other plugin sources, and the name a
     * consulted record's provenance carries. A persisted ordering key, so it is
     * constant for the lifetime of the source.
     *
     * @return non-empty-string Always `anilist` ({@see self::SOURCE_NAME}).
     */
    public function sourceName(): string
    {
        return self::SOURCE_NAME;
    }

    /**
     * MetadataSourceInterface: the media types this source answers for.
     *
     * Anime is deliberately NOT its own media type: `anime` is not a member of
     * the host's item-type set (it is a scanner/library label only), so a
     * source indexed under `anime` would never be consulted — the same law the
     * anidb and myanimelist siblings state. AniList titles are stored as
     * ordinary `series` (TV/OVA/ONA/special) or `movie` items, so the source
     * answers for both.
     *
     * Answering for a type is not the same as being named in that type's
     * priority list: registration is what makes the host reach this source for
     * items of these types, and `metadata.provider_priority` only sequences it
     * against the other registered plugin sources, always BELOW the built-ins
     * (the resolvers append plugin records to the end of the merge order, so a
     * plugin value fills only fields the built-ins left empty). The shipped
     * `movie`/`series` defaults do not name `anilist`; the README's "Provider
     * identity" section carries the operator-facing form of that.
     *
     * @return list<non-empty-string> Always `['series', 'movie']`.
     */
    public function supportedMediaTypes(): array
    {
        return ['series', 'movie'];
    }

    /**
     * MetadataSourceInterface search: ranked candidates for a free-text title.
     *
     * One `Page.media(search:, type: ANIME)` round trip through the retained
     * public wrapper {@see AniListApi::searchAnime()}, narrowed to the host
     * triad's row shape: a usable non-empty `id` is mandatory (an id-less row
     * cannot feed `getDetails()`, so it drops rather than riding a cast of
     * junk), and the optional enrichments are carried ABSENT-not-null — a key
     * the upstream row has no value for is omitted, never emitted as `''`
     * (the host reads a present-empty back as "has value").
     *
     * The `year` hint is IGNORED, deliberately: the wrapper's request shape is
     * a pinned public contract (S-anilist-022) that carries no year argument,
     * and the shared contract permits an implementation to ignore an optional
     * hint. Order is upstream's relevance/popularity order, best-match first.
     *
     * Declines WITHOUT HTTP when the plugin is unconfigured or the auth
     * circuit is latched — the same two refusals the enrichment drain makes
     * before it dials (phlix-anilist-010, phlix-anilist-016), applied to the
     * host-facing surface so a registered-but-dead source cannot spend the
     * account's shared request budget.
     *
     * @param string               $query   Free-text title (e.g. parsed from a filename).
     * @param array<string, mixed> $options Optional hints; unknown keys ignored.
     *
     * @return list<array{id: non-empty-string, title?: string, overview?: string, poster_path?: string}>
     */
    public function search(string $query, array $options = []): array
    {
        $title = trim($query);
        if ($title === '' || $this->sourceGateOpen() === false) {
            return [];
        }

        $this->ensureApi();
        if ($this->api === null) {
            return [];
        }

        try {
            $rows = $this->api->searchAnime($title);
            $this->noteApiSuccess();
        } catch (AniListApiException $e) {
            $this->noteApiFailure($e);
            $this->logger->warning('AniList: source-registry search failed', [
                'error' => $e->getMessage(),
            ]);

            return [];
        }

        $results = [];
        foreach ($rows as $row) {
            $entry = self::searchRowFromEntry($row);
            if ($entry === null) {
                continue;
            }

            $results[] = $entry;
        }

        return $results;
    }

    /**
     * MetadataSourceInterface details for an AniList media id.
     *
     * The triad's external id is the AniList `Media.id` as a decimal string,
     * end to end: {@see self::search()} hands out that id, and a caller that
     * already holds one can feed it straight back. A non-numeric, zero or
     * negative id is a miss (`[]`), never a dial, and a genuine not-found
     * answers `[]` too — the wrapper's documented null arm.
     *
     * The map carries ONLY the host's canonical merge vocabulary
     * (`FieldMappers::fromGeneric()`'s read set), built BY OMISSION: every key
     * below appears only when it holds a usable value, because absent keys
     * signal "this source has no value" while a null would be read back as one
     * (the shared contract's rule, and the law this repo's own projection
     * already keeps for `metadata_json`). The plugin's richer drain projection
     * — `anilist_id`, `mal_id`, the three title legs, format/status/season,
     * chapters/volumes, the airing countdown — is a different surface written
     * by the drain through `updateMediaItemMetadata()`, and is deliberately
     * absent here: the host mapper has no read for those keys, so shipping them
     * through the triad would advertise a shape nothing consumes.
     *
     * The AniList `averageScore` is NOT emitted: the canonical rating slot is
     * `imdb_rating` (a source's headline score on the 0-10 IMDb scale) and the
     * host's `metadata_ratings.source` ENUM has no `anilist` member, so a
     * surfaced `ratings` row would be dropped by the matcher's non-enum guard
     * (phlix-server `LibraryMetadataMatcher::persistPluginRatings()`) rather
     * than stored. Stating that here rather than shipping an inert key is the
     * honest scope of what registration buys.
     *
     * @param string               $externalId AniList media id as a decimal string.
     * @param array<string, mixed> $options    Optional hints; unknown keys ignored.
     *
     * @return array<string, mixed> Canonical detail map, or `[]` when not found.
     */
    public function getDetails(string $externalId, array $options = []): array
    {
        $mediaId = self::parseAniListId($externalId);
        if ($mediaId === null || $this->sourceGateOpen() === false) {
            return [];
        }

        $entry = $this->fetchEntryForTriad($mediaId);
        if ($entry === null) {
            return [];
        }

        $details = [];

        // external_ids always rides: it is the one key a caller can count on,
        // and it carries the MAL cross-reference the drain matches on.
        $ids = [self::SOURCE_NAME => (string) $mediaId];
        $malId = $entry['idMal'] ?? null;
        if (is_int($malId) && $malId > 0) {
            $ids['mal'] = (string) $malId;
        }
        $details['external_ids'] = $ids;

        $title = self::storedTitle(self::fragment($entry['title'] ?? null)['romaji'] ?? null);
        if ($title !== null && $title !== '') {
            $details['title'] = $title;
        }

        $overview = self::scrubRemoteText(self::descriptionText($entry['description'] ?? null));
        if ($overview !== null && $overview !== '') {
            $details['overview'] = $overview;
        }

        $coverImage = self::fragment($entry['coverImage'] ?? null);
        $poster = self::httpsUrlOrNull(self::optionalString($coverImage['extraLarge'] ?? null))
            ?? self::httpsUrlOrNull(self::optionalString($coverImage['large'] ?? null));
        if ($poster !== null) {
            $details['poster_url'] = $poster;
        }

        $backdrop = self::httpsUrlOrNull(self::optionalString($entry['bannerImage'] ?? null));
        if ($backdrop !== null) {
            $details['backdrop_url'] = $backdrop;
        }

        $genres = self::stringListOrEmpty($entry['genres'] ?? null);
        if ($genres !== []) {
            $details['genres'] = $genres;
        }

        // seasonYear is AniList's headline release-year field; startDate.year
        // is the fallback. Either way the stored-date bounds apply (the same
        // 1900..2100 window S-anilist-011 clamps remote numerics to) so a
        // poisoned year can never ride into a merge as a real date.
        $year = self::triadYear($entry['seasonYear'] ?? null)
            ?? self::triadYear(self::fragment($entry['startDate'] ?? null)['year'] ?? null);
        if ($year !== null) {
            $details['year'] = $year;
        }

        $runtime = $entry['duration'] ?? null;
        if (is_int($runtime) && $runtime > 0) {
            $details['runtime'] = $runtime;
        }

        return $details;
    }

    /**
     * MetadataSourceInterface images: canonical groups for an AniList media id.
     *
     * AniList ships two image fields, and they are mapped to the host's two
     * canonical groups by role, not by size: `coverImage` is the poster (its
     * `extraLarge`/`large` renditions, largest first) and `bannerImage` is the
     * backdrop. An empty group is OMITTED rather than emitted as `[]`, per the
     * shared contract. A non-numeric id, a shut gate and a not-found answer all
     * give `[]`.
     *
     * @param string $externalId AniList media id as a decimal string.
     *
     * @return array<string, list<array{url: non-empty-string}>>
     */
    public function getImages(string $externalId): array
    {
        $mediaId = self::parseAniListId($externalId);
        if ($mediaId === null || $this->sourceGateOpen() === false) {
            return [];
        }

        $entry = $this->fetchEntryForTriad($mediaId);
        if ($entry === null) {
            return [];
        }

        $images = [];

        $coverImage = self::fragment($entry['coverImage'] ?? null);
        $posters = [];
        foreach (['extraLarge', 'large'] as $rendition) {
            $url = self::httpsUrlOrNull(self::optionalString($coverImage[$rendition] ?? null));
            if ($url === null || $url === '') {
                continue;
            }

            /** @var array{url: non-empty-string} $image */
            $image = ['url' => $url];
            $posters[] = $image;
        }
        if ($posters !== []) {
            $images['poster'] = $posters;
        }

        $backdrop = self::httpsUrlOrNull(self::optionalString($entry['bannerImage'] ?? null));
        if ($backdrop !== null && $backdrop !== '') {
            /** @var array{url: non-empty-string} $backdropImage */
            $backdropImage = ['url' => $backdrop];
            $images['backdrop'] = [$backdropImage];
        }

        return $images;
    }

    /**
     * The host-facing triad's dial gate: configured AND circuit-closed.
     *
     * Exactly the two refusals the enrichment drain makes before it dials
     * ({@see self::isConfigured()} and the latched {@see self::$connectionFailed},
     * phlix-anilist-010 / phlix-anilist-016), reused here so the registered
     * source cannot spend the shared per-account request budget behind a dead
     * or absent bearer. The `sync_enabled` sub-toggle deliberately does NOT
     * gate this: it scopes the watchlist WALK, not metadata reads — enrichment
     * reads answer to `auto_match` and the master gate, never to the sync
     * cadence switch.
     */
    private function sourceGateOpen(): bool
    {
        return $this->isConfigured() && $this->connectionFailed === false;
    }

    /**
     * One triad dial for one media id, degraded to null on any failure.
     *
     * Shares the drain's failure posture: the API's exception family never
     * crosses the host-facing surface — a failed lookup answers the contract's
     * empty shape with one warning line, so a rate-limited or unreachable
     * AniList cannot break the host's resolution of an item the way a throw
     * would (the per-source isolation in the host's consult loop logs and
     * moves on; the plugin's own law is to degrade quietly-but-loudly instead).
     * The dial rides the same client the drain uses, so it passes through the
     * shared per-account budget ledger ({@see claimBudgetSlot()}) and the
     * transport's deadline bound like every other chain.
     *
     * @return array<array-key, mixed>|null The raw entry, or null on miss/failure.
     */
    private function fetchEntryForTriad(int $mediaId): ?array
    {
        $this->ensureApi();
        if ($this->api === null) {
            return null;
        }

        try {
            $entry = $this->api->getMediaById($mediaId);
            $this->noteApiSuccess();

            return $entry;
        } catch (AniListApiException $e) {
            $this->noteApiFailure($e);
            $this->logger->warning('AniList: source-registry lookup failed', [
                'anilist_id' => $mediaId,
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    /**
     * Narrow one raw search row to the host triad's row shape, or null.
     *
     * A non-positive/non-int `id` has no usable external identity, so the whole
     * row drops. The enrichments ride ABSENT-not-null (the same law
     * phlix-myanimelist-047 pins for its triad): re-materialising an upstream
     * absence as `''` one frame later would read back as a value.
     *
     * @param mixed $row Raw MEDIA_FIELDS row from the search wrapper.
     *
     * @return array{id: non-empty-string, title?: string, overview?: string, poster_path?: string}|null
     */
    private static function searchRowFromEntry(mixed $row): ?array
    {
        if (is_array($row) === false) {
            return null;
        }

        $id = $row['id'] ?? null;
        if (is_int($id) === false || $id <= 0) {
            return null;
        }

        /** @var array{id: non-empty-string, title?: string, overview?: string, poster_path?: string} $entry */
        $entry = ['id' => (string) $id];

        $title = self::storedTitle(self::fragment($row['title'] ?? null)['romaji'] ?? null);
        if ($title !== null && $title !== '') {
            $entry['title'] = $title;
        }

        $overview = self::scrubRemoteText(self::descriptionText($row['description'] ?? null));
        if ($overview !== null && $overview !== '') {
            $entry['overview'] = $overview;
        }

        $coverImage = self::fragment($row['coverImage'] ?? null);
        $poster = self::httpsUrlOrNull(self::optionalString($coverImage['extraLarge'] ?? null))
            ?? self::httpsUrlOrNull(self::optionalString($coverImage['large'] ?? null));
        if ($poster !== null) {
            $entry['poster_path'] = $poster;
        }

        return $entry;
    }

    /**
     * Parse a triad external id: a positive AniList media id as a decimal string.
     *
     * Strictly digits (no sign, no whitespace, no leading `+`), then a positive
     * int that survived the cast, then an exact round-trip back to the SAME
     * digits — a value beyond PHP_INT_MAX saturates to the platform maximum
     * rather than failing the cast, and without the round-trip arm a
     * 22-digit junk id would dial `getMediaById(PHP_INT_MAX)`: a real request
     * for an id nobody asked for. An id the plugin could not faithfully dial is
     * a miss, not a request.
     */
    private static function parseAniListId(string $externalId): ?int
    {
        if (preg_match('/^[1-9][0-9]*$/', $externalId) !== 1) {
            return null;
        }

        $id = (int) $externalId;
        if ($id <= 0 || (string) $id !== $externalId) {
            return null;
        }

        return $id;
    }

    /**
     * A remote year narrowed to the stored-date bounds, or null.
     *
     * The same 1900..2100 window {@see self::parseFuzzyDate()} enforces for
     * stored dates (S-anilist-011), applied to the triad's canonical `year`
     * leg: out-of-bounds answers null (the key is then omitted) rather than
     * clamping a poisoned value into a plausible-looking date.
     *
     * @param mixed $value Raw remote year candidate.
     */
    private static function triadYear(mixed $value): ?int
    {
        if (is_int($value) === false) {
            return null;
        }

        return ($value >= self::MIN_STORED_DATE_YEAR && $value <= self::MAX_STORED_DATE_YEAR)
            ? $value
            : null;
    }

    /**
     * Get the current settings.
     *
     * @return AniListSettings
     */
    public function getSettings(): AniListSettings
    {
        return $this->settings;
    }

    /**
     * Get a REDACTED settings projection safe to return to the admin SPA.
     *
     * Carries the connection circuit's verdict alongside the settings
     * (phlix-anilist-016): has_token=true alone kept the SPA showing
     * "connected" while every call answered 401/403 — the token's PRESENCE
     * was reported, never its VERDICT. `connection_failed` is the latched
     * auth-failure state; rendering it is host-side work (the SPA lives
     * outside this repo — surfaced via this shape per the step and
     * reported for closeout).
     *
     * `wiring_degraded` (phlix-anilist-054) is the enable-time wiring
     * verdict: true when the last onEnable() never received a usable
     * ItemRepository, meaning watchlist writes and id resolves are inert
     * until a clean re-enable. It ships beside the circuit state so an
     * operator sees BOTH ways a fully configured plugin can be doing
     * nothing — the host renders from this shape (reported for closeout).
     *
     * @return array<string, mixed>
     */
    public function getSettingsForSpa(): array
    {
        return $this->settings->toSpaArray() + [
            'connection_failed' => $this->connectionFailed,
            'wiring_degraded' => $this->wiringDegraded,
        ];
    }
}
