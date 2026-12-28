# Changelog

All notable changes to `phlix-plugin-anilist` are documented here. Dates are
commit dates; SHAs point at the introducing commits on `master`.

## Semver-era disclosure

`plugin.json` currently declares version **0.4.0**, but **no 0.3.x or 0.4.x
release has ever been tagged**: the published git tags stop at `v0.2.0`
(2026-07-10, `64e61a9`; before that `v0.1.0`, 2026-07-09, `766a834`). The
phlix-plugins catalog pins release entries by tag with the version read from
`plugin.json` at that tag, so 0.3.0 (introduced untagged by `7f8bbf7`,
2026-07-20) and 0.4.0 (introduced untagged by `1ddf29a`, 2026-07-22) are only
ever resolvable through the dev channel (default-branch HEAD pin, version
`"dev"`, verified:false) until the owner cuts matching tags.

## [Unreleased]

- [S-anilist-023] 2026-12-28 — Provider identity ruling recorded and executed
  (anilist-010, identity half; owner ruling `go`, n22 2026-12-27): the seat put
  two arms on the table — implement `Phlix\Shared\Metadata\MetadataSourceInterface`
  and enter the host's `provider_priority` pipeline (the siblings' pattern), or
  retype the declared identity and document why adoption is deliberate. The
  owner ruled `go` on the first arm, so the manifest's `type:
  metadata-provider` declaration is now backed by the shared contract instead
  of standing unimplemented: `AniListPlugin` declares
  `implements LifecycleInterface, ConfigurableInterface, MetadataSourceInterface`,
  which is what the host `PluginLoader`'s `$instance instanceof
  MetadataSourceInterface` gate (phlix-server src/Plugins/PluginLoader.php:559,
  deregistered at :635) keys on, so `anilist` enters the metadata
  `SourceRegistry` on enable and leaves it on disable. Identity is the new
  public constant `SOURCE_NAME = 'anilist'` (a persisted ordering key, single-
  source like the UA-constant law) and `supportedMediaTypes()` answers
  `['series', 'movie']` — `anime` is a scanner/library label, never an item
  type, so a source indexed under it would never be consulted (the same law the
  anidb/myanimelist entries state). The triad is a READ-ONLY surface: it never
  persists (enrichment writes stay the throttled drain's job), it answers only
  the host's canonical merge vocabulary built BY OMISSION (`external_ids`
  always; `title`/`overview`/`poster_url`/`backdrop_url`/`genres`/`year`/
  `runtime` only when usable — absent keys signal "no value", a null would be
  read back as one), and all three legs decline WITHOUT HTTP when
  `isConfigured()` is closed or the auth circuit is latched — the drain's two
  refusals reused on the host-facing surface, so a registered-but-dead plugin
  cannot spend the shared per-account request budget. A dial that fails degrades
  to the contract's empty shape with one warning line rather than throwing into
  the host's resolution path, and every dial rides the same `HttpClient` so it
  claims a budget slot first. Scope stated honestly: registration buys registry
  membership plus the admin source list and the gap-fill consult by
  `PluginMetadataEnricher` (eligible types `movie`/`series`, merged UNDER the
  built-ins, gated by the due-check and `SourceRateLimiter`); it does NOT
  replace the event-driven drain, and the AniList `averageScore` is deliberately
  NOT surfaced as a host rating because `metadata_ratings.source` is a closed
  ENUM with no `anilist` member, so a `ratings` row would be dropped by the
  matcher's non-ENUM guard rather than stored. README gains a **Provider
  identity** section stating all of the above; the `enabled` setting's one-line
  purpose sentence in `plugin.json` and its README lore bullet now name the
  pipeline the master switch also gates. Ships under a new release, never under
  a published tag: the `v0.5.0` tag is still pending owner tag-wave work
  (S-anilist-030), so nothing published carries this behavior change. Gates at
  this tip: full suite OK, phpstan level 9 clean, phpcs PSR-12 clean.

## 0.5.0 — 2026-12-28 (plugin.json 0.5.0 at cut; tag pending owner tag-wave)

Release-cut decision recorded (S-anilist-030, owner `go` ruling 2026-12-28):
the post-`v0.4.0` stream — 130 commits from the `v0.4.0` peel `62dad86` to
HEAD at cut time; the plan body counted 81 at authoring, the stream kept
growing — ships as **0.5.0**, not 0.4.1. The stream adds public surface
(batch lookups `getMediaByMalIds()`/`getMediaByIds()`, the shared per-account
request-budget ledger, the auth circuit with the `connection_failed` SPA
projection, watermark delta sync and removal convergence, PHP 8.5 support
across the estate); under this repo's semver posture that is a minor bump,
and a patch number would misdescribe it. Forward-correction to the
Semver-era disclosure at the head of this file: from this cut `plugin.json`
declares **0.5.0** (the disclosure's "currently declares version 0.4.0"
stays verbatim as history). `composer.json` carries no version field and is
unchanged by this cut. The annotated tag `v0.5.0`, its push to origin and
the phlix-plugins catalog re-pin remain owner release-ritual work (tag-wave
authorization, as for `v0.4.0`); this section header says "tag pending"
until that lands.

### Changed
- Dependencies: dev toolchain upgraded to PHPUnit ^12.5 (was ^10.0; 343 tests pass unchanged) and PHPStan 2.3.5; `detain/phlix-shared` pin left at ^0.54.0 by design. GitHub Actions were already on current majors (checkout v6, SHA-pinned setup-php). Lock-only refresh (`d7ef02e`, `composer.lock` the sole file moved): PHPStan 2.3.5 → 2.3.7 and PHPUnit 12.5.44 → 12.5.45, both inside the stated constraints.
- Audit gate (MAL-17): `scripts/security-audit-check.php` messages no longer print the slash-stem plurals "advisory/ies" / "repository/ies"; they pluralise correctly (1 advisory, 2 advisories). Estate family wave; test mirrors updated in lockstep.
- Dependencies pin-history: `detain/phlix-shared` re-pinned `^0.52.0` →
  `^0.54.0` (`878fda0`, PG-210 estate re-pin wave LW-101) — the record step
  between the W94 manifest truth below and the `^0.54.0` posture in the
  Dependencies bullet above. Targeted `composer update detain/phlix-shared`
  rotated exactly one lock node (v0.52.0 → v0.54.0, the tagged peel
  `55f3e68`); the era-pin test `testTheSharedConstraintLeftTheCaret021Trap`
  rotated its literal in the same commit (the `^0.21.0` anti-trap arm
  untouched); the resolved set held at 33 packages; the lock's
  plugin-api-version writer stamp moved 2.11.0 → 2.9.0 as this host's
  composer 2.10.1 rewrote its own tool-stamp (matching every sibling lock
  in the family).
- Review-campaign majors batch W94 — analysis posture: PHPStan level 9 now
  analyses the host-supplied classes against reality instead of around them
  — `tests/Stub/` carries four analysis-only signature mirrors (the server
  `MediaItem`/`ItemRepository`, Workerman `Timer` v5.2.3 and
  `Http\Client` v3.1.3, wired via `phpstan.neon` `bootstrapFiles`, never
  composer-autoloaded), and `phpstan.baseline.neon` is re-derived: the whole
  12-family `class.notFound` block is cleared (23 entries / 33 errors to
  13 entries / 16), each residual now a justified mixed-JSON or
  deliberate-defense site with per-entry attribution (M-ANILIST-07);
- The composer manifest tells the truth (M-ANILIST-05/07):
  `detain/phlix-shared` is pinned to the consumed API surface at `^0.52.0`
  as of this batch (since re-pinned `^0.54.0` by `878fda0` — see the
  pin-history entry above; the stale `^0.21.0` let every fresh install drift
  the vendored contract layer), `ext-mbstring` is declared for the `mb_*`
  calls the plugin actually makes, and `workerman/http-client` moved to
  `suggest` — the transport is host-supplied at runtime and the plugin must
  not claim it as its own dependency. `/composer.lock` is no longer
  git-ignored: the lock is committed so CI installs exactly the audited
  graph.
- `AniListApi::setFavorite()` (bool argument the API never echoed back) is
  replaced by `toggleFavorite(int $mediaId)`, issuing the single AniList
  `ToggleFavourite` mutation whose result is the toggled entry (M-ANILIST-18).
- `AniListSettings::$accessToken` is private and read through the explicit
  `accessToken()` accessor; `toArray()` omits the bearer token unless the
  caller passes `$includeSecret`, and only `toSpaArray()` (which never
  carries it) may reach a wire — the host contract is now documented at the
  holder (M-ANILIST-11).


- **Watchlist walk batches its local-id resolution (phlix-anilist-007).**
  Each walked page now resolves its DISTINCT MyAnimeList ids once up front
  instead of dialling the host's single-value `findByMetadataField()` once
  per entry — a scan that is an unindexed `JSON_EXTRACT` full-table scan on
  the host, so a worst-case walk (5 statuses x 100 pages x 50 entries) cost
  ~25k table scans per tick. Repeated ids within a page now cost zero dials;
  the per-entry inline path is preserved for 4-arg callers.
- **Set-lookup seam arm.** When the host exposes the batch form
  `findManyByMetadataField()` — a seam REQUESTED of phlix-server, absent from
  host master today — one page is answered by a single set dial behind a
  runtime `method_exists()` probe (deploy-matrix law: probed, never called
  blind, phlix-anilist-002). A faulting seam is reported once per page and
  degrades to the per-id fallback; `hostSetLookupByMalIds()` is the protected
  seam the offline suites drive.
- **Degrade and miss laws ride the batch.** An old host (pre-bfd4af98) still
  gets exactly one warning per worker (same latch); genuine misses keep their
  per-id debug lines; the unwired-repository leg stays silent.
  REPORT (phlix-server, not executed here): the schema leg — a generated
  column + index on `metadata_json.mal_id` — plus the set-lookup seam itself
  are what collapse the walk to one indexed scan per page. The remaining
  per-scan cost reduction is only provable against a live host
  (needs-live-environment); correctness and dial-counting are offline-pinned
  (AniListBatchLocalIdTest, 9 tests: one set dial per page, per-distinct-id
  fallback counting, cross-page non-memoisation, carried rows, fault/old-host
  legs, and source pins for the probe + optional-parameter contract).
- **Release-history forward-correction (2026-11-02): `v0.4.0` is now a
  published git tag** (anilist-012). The Semver-era disclosure at the head
  of this file is kept verbatim as history and corrected forward-only,
  never rewritten: its "the published git tags stop at `v0.2.0`" premise
  went stale when the owner tag-wave authorization cut annotated tag
  `v0.4.0` (tag object `a5fdeb0`, tagger date 2026-11-02, peeling to the
  release-discipline commit `62dad86` of 2026-10-30 — "plugin.json 0.4.0
  at tag; S440 guard suite + phpstan gate live"). 0.4.0 is therefore
  resolvable from the phlix-plugins catalog release channel by tag, not
  only through the dev channel. 0.3.x remains genuinely untagged — the
  manifest jumped 0.2.0 → 0.3.0 (`7f8bbf7`, 2026-07-20) → 0.4.0
  (`1ddf29a`, 2026-07-22) inside two days with no 0.3.x release ritual, so
  no 0.3.x tag will be backfilled. The release-cut decision for the
  post-v0.4.0 commit stream (bump `plugin.json` / re-tag) is owner work
  tracked separately (S-anilist-030), not recorded as fact here.
- **Dependencies re-pin (2026-12-16): `detain/phlix-shared` `^0.54.0` →
  `^0.60.0` (`6a29ebf`)** (anilist-013) — the estate re-pin wave this file
  never recorded. The Dependencies bullet above ("pin left at ^0.54.0 by
  design", PHPStan 2.3.5 / PHPUnit 12.5.45, lock refresh `d7ef02e` at
  2.3.7 / 12.5.45) was true when written and stays verbatim as history;
  this row is the forward-only correction. Current tracked-lock posture:
  `detain/phlix-shared` `v0.60.0`, `phpstan/phpstan` `2.4.0`,
  `phpunit/phpunit` `12.5.50`; the manifest-truth lock-era pin in
  `AniListManifestTruthTest` rotated to `v0.60.0` in the same commit.
  Superseded `^0.52.0`/`^0.54.0` prose above stays as written; the one
  machine-readable current statement lives on its own line below and is
  tripwired against `composer.json` by
  `testTheChangelogStatedSharedPinMatchesComposer`:
  CHANGELOG-stated pin: `detain/phlix-shared: ^0.60.0`

### Fixed
- PHP 8.5 compatibility (estate upgrade wave, owner directive 2026-12-27): the
  manifest already told the truth (`require.php` `>=8.3`, no `config.platform`
  pin, PHPUnit `^12.5`) and the lock resolves on 8.5 unchanged, so no manifest
  moved. Runtime cures: `src/HttpClient.php` drops both `curl_close()` calls —
  the handle has been a reference-counted object since PHP 8.0 and the function
  is a deprecated no-op since 8.5, so the destructor and the throwaway release
  leg now free by reference drop (`AniListHttpClientTlsTest` re-pinned from
  "exactly two close sites" to "zero close calls may return"). Tests: the 55
  `ReflectionMethod/Property::setAccessible(true)` calls (no-ops since 8.1,
  deprecated since 8.5) are removed; three `gmdate(DATE_RFC7231, …)` header
  fixtures become the byte-identical literal format (the constant is deprecated
  since 8.5); `AniListStubDriftTest` normalizes a resolved declaring-class name
  back to the literal `self` — 8.5's `ReflectionNamedType::getName()` resolves
  `self` where 8.3/8.4 reported the literal. CI matrix extended to
  8.3/8.4/8.5. Full suite green on both local legs: 727 tests, 14790 (8.3) /
  14789 (8.5) assertions, zero deprecations; PHPStan level 9 holds at its
  23 pre-existing findings (identical set on 8.3 and 8.5); PHPCS src+tests and
  the security-audit gate pass on both.
- PHP 8.5 gate re-verification (r2-1, diff_skeptic): the green claim above was
  made with `phpunit.xml` set only failOnRisky/failOnWarning, and `8162edb`
  added the `failOnDeprecation` gate without a saved post-gate log behind its
  exit-0 claim. Both legs re-run under the committed gate, output saved to
  `/tmp/px-85-phlix-plugin-anilist/`: PHP 8.5.14 OK (727 tests, 14789
  assertions), exit 0 (`tests85-postgate.log`); PHP 8.3.38 OK (727 tests,
  14790 assertions), exit 0 (`tests83-postgate.log`). Zero deprecation lines
  on either leg; the counts match the pre-gate runs digit for digit.
- ANL-2 — single-syncer flock election per tick + 0.7s page-walk pacing (d4dcc45).
- ANL-12/13/14/21 — public-copy accuracy (anime-only wording, per-worker election clause, favourites-count re-word, sentence-case labels) (c7a0160).
- ANL-20 — one spelling camp (British "favourite", matching the AniList wire vocabulary) across README and AniListApi docblocks; `toggleFavorite()` public name, the `ToggleFavorite` operation label and the `favourites` wire keys are unchanged.
- ANL-3 — AniListApi re-checks the bearer token at construction via shared AniListSettings::isWellFormedToken() (throws InvalidArgumentException on CR/LF/space/control/non-ASCII); TOKEN_PATTERN now \z-anchored so a trailing LF is refused at direct construction (fromArray() still trims) (f562d55).
- ANL-4 — dispatch.yml passes github.ref/sha/repository to the gh api call via env: (REF/SHA/REPO, quoted) instead of inlining ${{ }} into the run script (f6b5404).
- ANL-5 — the admin AniList username is guarded at the AniListSettings::fromArray() parse boundary (trim, then 1-64 printable ASCII via USERNAME_PATTERN, mirroring parseToken(); a dirty value fails closed to "" = unconfigured), and every sync log line carrying it (start/completed/status-list failure/pagination cap) projects it through usernameForLog() = scrubRemoteText() + CR/LF/TAB drop + boundedForLog(), so a direct-construction consumer cannot forge or flood a log line either.
- ANL-6 — HttpClient::safeErrorBodySnippet() byte-caps a remote error body at MAX_ERROR_BODY_SCAN_BYTES (500 chars x 4 UTF-8 bytes + 16 = 2016) BEFORE the control-char scrub, via mb_strcut() so the cut never splits a multibyte sequence; the >= 400 throw (which precedes the 8 MiB success-path ceiling, unchanged) no longer regex-walks a hostile body of any size, a cut body is always `[truncated]` marked, and 4xx/5xx envelopes are byte-identical for clean bodies (tests/Unit/AniListErrorBodyCapTest.php).
- ANL-7 — AniListApi::saveEpisodeProgress()/toggleFavorite()/updateStatus() narrow their mutation payload through the private readMutationPayload() boundary reader (readMedia() posture) instead of a decorative `@var array<string, mixed>` over the mixed `$data[<field>] ?? []` read: a non-array fragment under the key answers as [] rather than escaping as a TypeError, and only string-keyed members survive so the declared array<string, mixed> return is earned; well-formed payloads are unchanged and no baseline entry is added (tests/Unit/AniListMutationNarrowingTest.php).
- ANL-8 — AniListPlugin::buildMetadataFromEntry() narrows the `title` and `coverImage` sub-objects through the private fragment() boundary reader (is_array, else []) instead of reading offsets off the mixed json_decode values; a null/scalar/list fragment answers as absent fields, well-formed entries project unchanged, and the five "Cannot access offset ... on mixed" phpstan.baseline.neon suppressions are retired in the same commit (tests/Unit/AniListFragmentNarrowingTest.php).
- ANL-9 — the enrichment drain chain is gated on disable explicitly instead of by the null-repository accident: AniListPlugin::onDisable() drops the backlog and the lookup memo, clears drainArmed honestly and bumps a drain generation captured by each one-shot tick's closure, so a tick in flight at disable no-ops (it no longer rebuilds the API client — re-holding the bearer secret onDisable() dropped — nor runs beside a re-enabled cycle's chain); onDrainTick() re-checks the full isConfigured() gate so a configure() that master-disables mid-chain ends it with no dial and no re-arm. The one-shot arm moves behind a protected addOneShotTimer() seam (addRepeatingTimer() posture) (tests/Unit/AniListDrainGateTest.php).
- ANL-10/ANL-11/ANL-22 — admin-facing log prose: every AniListPlugin warning carries the `AniList: ` prefix (`AniList: periodic sync failed`), plain-concept wording replaces code-path jargon (`AniList: enable-time wiring failed`, `AniList: enrichment queue drain failed`), the MAL lookup warning uses the one `MAL id` spelling, and the HttpClient success-path refusal names its unit (`... exceeded the 8 MiB response ceiling`, derived from MAX_RESPONSE_BYTES) instead of a raw byte count; log context keys are unchanged.
- ANL-15 — the shared AniListApi MEDIA_FIELDS selection drops the unconsumed tags { name rank } / externalLinks { url site } fields (never read by buildMetadataFromEntry()); format/status/season and each genres element pass the same scrubRemoteText() control/bidi scrub as titles (no-op for clean enum values) (2ee9218).
- ANL-17/ANL-18 — HttpClient 429 discipline: retry exhaustion throws AniListApiException with httpStatus 429 (typed, no longer statusless), and a negative/non-finite Retry-After falls through to the exponential ladder while a literal `0` stays a legitimate immediate retry.
- ANL-16 — ACCEPTED TRADEOFF (no code change): the monotonic progress guard in AniListPlugin::syncProgressToAniList() fails OPEN — when the getMediaListProgress() probe throws, the write proceeds without the monotonic check (logged at debug), so a probe outage can let an out-of-order/replayed stop event move saved progress backwards. Reviewer-accepted: dropping the sync on a probe blip would lose legitimate progress, and the method docblock already states this. Registered here so it is not re-litigated; a skip-write-behind-flag (fail-closed) mode remains a future option.
- Review-campaign batch W14-L8 (estate lane `w14L8`, register anchors
  `plugin-anilist__srphp.md` #6/#7/#16, `plugin-anilist__secaudit.md`
  #1/#4/#5/#7; items PG-165…PG-170):
  - **PG-165 — not-found is a typed signal, never message prose.**
    `AniListApiException` now carries the answering HTTP status and an
    explicit not-found flag (`src/AniListApiException.php`), the transport
    attaches the status on every 4xx throw
    (`src/HttpClient.php request()`), and the GraphQL-envelope arm sets the
    flag only when a message EQUALS the documented `Not found` answer
    (`AniListApi::graphQLErrorsReportNotFound()`). The lookup wrappers
    classify through `$e->isNotFound()`
    (`src/AniListApi.php:getMediaById()/getMediaByMalId()`); the retired
    prose scan (`isNotFoundFailure()`) matched `not found` case-insensitively
    across messages that embed remote-controlled error text, so a
    revoked-token notice or CDN miss blurb containing the words was memoized
    as definitive absence and enrichment went silently quiet. A transport
    error answered with no HTTP status can never classify as not-found, and
    the ceiling refusal below deliberately carries no status.
  - **PG-166 — the four media queries share one field selection.** The
    ~26-field `Media` projection was copied four times and had already
    drifted (`searchManga` lacked `season`/`seasonYear`/`nextAiringEpisode`
    its twins carried); it is now `AniListApi::MEDIA_FIELDS`, interpolated by
    `searchAnime`/`searchManga`/`getMediaById`/`getMediaByMalId`
    (equivalence pinned in `tests/Unit/AniListW14L8Test.php`). Fields an
    entry type cannot answer return null — the same shape the mismatched
    copies already produced. The list queries' type-appropriate media
    sub-projections stay separate by design.
  - **PG-167 — typed boundary readers replace decorative `@var`s.** The four
    Page-list returns and two `Media` object returns carried `@var` shape
    promises over unchecked `json_decode` offset reads (with matching phpstan
    baseline suppressions). `readPageList()`/`readMedia()` narrow with real
    `is_array` guards (`src/AniListApi.php`), the cooperative-wait `$state`
    literal in `src/HttpClient.php` declares its shape and narrows
    `Retry-After` at the seam, and the decorative `(string)` cast at the
    transport-error throw is gone. Five `AniListApi.php` entries retired from
    `phpstan.baseline.neon`; the remaining plugin-side fragment entries are
    untouched.
  - **PG-168 — GraphQL error prose enters the log channel scrubbed and
    capped.** The HTTP-200 errors envelope used to compose raw remote prose
    into the exception message every catch site logs: newlines forged log
    entries, ANSI/bidi characters poisoned terminal viewers, size was
    unbounded. Each message now passes the transport's scrub-and-cap (now
    shared: `HttpClient::safeErrorBodySnippet()`), and the envelope carries
    at most `MAX_GRAPHQL_ERROR_MESSAGES` (5) messages with the overflow named
    as `(+N more errors)` (`src/AniListApi.php formatGraphQLErrors()`).
  - **PG-169 — the bearer token is guarded at the settings boundary.** A
    bearer value rides the Authorization header verbatim, so an embedded
    CR/LF or space is a header-splitting primitive. `AniListSettings` now
    enforces a printable-ASCII pattern (`TOKEN_PATTERN`): the constructor
    refuses a dirty token loudly, and the `fromArray()` parse boundary trims
    paste whitespace then fails CLOSED to "no token" (the plugin reports
    itself unconfigured instead of crash-looping a boot on a bad persisted
    blob) instead of ever replaying the value (`src/AniListSettings.php`).
  - **PG-170 — success-path response bodies have a ceiling.** The 4xx/5xx
    path worried about flood-capable payloads; the success path decoded
    anything. `HttpClient::MAX_RESPONSE_BYTES` (8 MiB) now refuses an
    oversized 200 body before `json_decode`, as an API failure that can
    never classify as absence (`src/HttpClient.php request()`).
  - Folded review rows: the decorative arm-path pin
    `test_periodic_timer_never_arms_while_disabled` was rebuilt through the
    timer spy (a gate-strip now reddens it — proven by mutation; the plain
    plugin form could not fail because the real `addRepeatingTimer()` seam
    catch-nulls in a test process). The W06-L5 lane digest attributed its
    suite delta as "+2A seam-pin rotation" where the split is +1A rotation
    and +1A mechanical file count of the namespace-parity sweep — the
    committed entry's own wording ("One disclosed golden move") was accurate,
    so nothing is rewritten; this batch's figures are simply taken from the
    measured red.
- Review-campaign batch W06-L5 (estate lane `w06L5`, register anchors
  `plugin-anilist__srphp.md` #1–#5, `plugin-anilist__secaudit.md` #2,
  `plugin-anilist__copywriter.md` #11; items PG-160…PG-164, PG-055):
  - **PG-160 — the master enable now gates every timer path.** The
    periodic-sync arm and tick consulted only the settings pair
    (`AniListSettings::isConfigured()` — token + username), so with
    `enabled=false` a resident worker whose timer predated the flip kept
    walking the watchlist forever. `onEnable()` now arms only behind the
    toggle (`src/AniListPlugin.php:228`), the arming site moved onto the
    plugin-level `isConfigured()` — enabled AND token AND username
    (`:1051`, `:977`) — and the tick re-checks on every fire (`:1115`),
    so a reconfigure that flips `enabled` off lands no later than the
    next tick. Forward-corrects this file's W05-L5 entry ("the host-armed
    periodic sync checks only token+username+`sync_enabled` (:943/:963)" —
    true when written, cured here) and flips the README gate sentence that
    carried the same split (`README.md:29-32`).
  - **PG-161 — reconfigure and disable drop the cached API client.**
    `configure()` swapped the settings object but left the lazily built
    `AniListApi` in place — that client signs every request with the OLD
    bearer token, so a rotated `access_token` on a resident worker 401'd
    until restart. Both paths now release it (`src/AniListPlugin.php:192`,
    `:251`); `ensureApi()` rebuilds lazily on next use, and its
    early-return-while-set law is untouched.
  - **PG-162 — the periodic timer is tracked and removable.** The id from
    `Timer::add()` was discarded, so `onDisable()` could not remove the
    repeating timer and an enable/disable cycle stacked another
    full-walk timer on the event loop. The id lives in `$periodicTimerId`
    (`src/AniListPlugin.php:154`), arming is refused while a timer is
    outstanding (the drainArmed discipline, `:1055`), and disable removes
    and clears it (`:246-249`). The raw Workerman calls moved behind new
    protected seams `addRepeatingTimer()`/`removeRepeatingTimer()`
    (`:1078`, `:1095`) — the HttpClient sendOnce/tick posture, since no
    Workerman runtime exists in a test process. Disclosed design change:
    `AniListPlugin` is no longer `final` (nothing pinned the finality; the
    lifecycle laws are now pinned behaviorally through the seams rather
    than through reflection into the vendor class).
  - **PG-163 — half-point scores reach the database.** AniList's
    `MediaList.score` is a Float (users score in halves); the watchlist
    projection ran it through an `is_int()`-only boundary, so every real
    score of 8.5 stored as null — the authoritative write carried no
    score at all. The boundary accepts the numeric types the JSON decoder
    produces, nothing looser (`src/AniListPlugin.php:1243-1248`);
    non-numerics still contribute nothing (the gap-fill merge never
    stores empties).
  - **PG-164 — remote-derived log fields are scrubbed and bounded.** The
    enrichment info line logged the RAW `title.romaji` (AniList titles are
    user-editable upstream — bidi/control characters spoof text wherever
    logs render) and the progress-sync info line attached the whole
    decoded mutation answer unbounded. Enrichment now logs the scrubbed
    stored projection (`src/AniListPlugin.php:481-485`), the answer
    becomes a bounded JSON projection via `remoteJsonForLog()` (`:961`),
    and the shared display ceiling `MAX_LOG_FIELD_CHARS` = 200 bounds
    both (`:103`, helpers `:664-697`). The same channel got the same
    treatment in `HttpClient`: vendor transport error text now flows
    through `safeErrorBodySnippet()` exactly like 4xx/5xx bodies already
    did (`src/HttpClient.php:306`), because every caller logs the
    exception message verbatim.
  - **PG-055 (info) — tagline truth.** README and `composer.json` lead
    with the two things the plugin actually does — "anime/manga metadata
    and watchlist sync, over the AniList GraphQL API" (`README.md:6-7`,
    `composer.json:4`) — replacing "GraphQL integration", which named the
    transport instead of the work.

  New regression surface: `tests/Unit/AniListW06L5Test.php` (19 cases —
  dial-while-disabled refusal, client invalidation and rebuild,
  arm-once/remove-on-disable/re-arm through the seams, the score boundary
  dataset, log scrub/cap probes, the transport-cap pin; 15 of the 19 red
  or fatal at the parent commit first — the four exceptions are deliberate
  positive controls: sync still walking when enabled, and the int/string/
  null score datasets). One disclosed golden move:
  `tests/Unit/AniListSyncIntervalTest.php`'s source-scan pin follows the
  call into the new seam — it still pins the variable-interval
  `Timer::add($intervalSeconds` and still refuses the hardcoded constant,
  and the interval law now also has behavioral proof through the seams.
  The phpstan-only `tests/Stub/WorkermanTimer.php` mirror gained a
  `remove()` signature beside `add()`, and the phpstan baseline's
  `Cannot access offset 'romaji' on mixed` suppression retired from
  count 2 to count 1 — the second raw fragment read was the very log
  site this batch scrubbed (the surviving one is the narrowed
  `buildMetadataFromEntry` boundary).

- S-anilist-41 (phlix-anilist-056) — canonical tagline: `composer.json`
  description narrowed from "anime/manga metadata and watchlist sync" to
  "anime metadata and watchlist sync, over the AniList GraphQL API", now
  byte-identical in sense to the README lead ANL-12 set (the AniList manga
  API twins have zero production callers; the plugin's live paths are anime
  enrichment, watchlist sync and episode progress). The historical PG-055
  entry above quoted the old "anime/manga" wording — left verbatim as
  history; this row is the forward-only correction.

- Review-campaign copy batch W05-L5 (estate lane `w05L5`, register
  `plugin-anilist__copywriter.md`; items PG-049…PG-054) — README/`plugin.json`
  copy truth, code untouched:
  - the bare `bfd4af98` hash in the README now names its repository
    (pre-`phlix-server bfd4af98`), matching the in-product phrasing at
    `resolveMediaItemIdByMalId()` — the hash lives in phlix-server history and
    an admin reading this repo alone could not resolve it (PG-049);
  - "using external IDs" (both `auto_match` surfaces) overstated the key set:
    `findExternalId()` reads only the `mal_id` metadata key
    (`src/AniListPlugin.php:440-447`), so both now say "the item's
    MyAnimeList id (mal_id)" — the same honesty the code docblock gained in
    the minors wave (PG-050);
  - "Sync watched/progress" slash-jargon expanded to "Sync your watched
    status and episode progress" on the `sync_enabled` settings surfaces, and
    the README episode-progress bullet gained its missing determiner
    ("for each series") (PG-051);
  - the invented term "configured-gate" (and README's rival label "one shared
    gate") replaced everywhere with one plain formulation: every AniList
    feature requires the token AND the username
    (`AniListSettings::isConfigured()` at `src/AniListSettings.php:147-150`,
    enforced at every gate site). The Overview sentence also stopped claiming
    the master toggle gates EVERY feature — it gates the event-driven paths
    (`AniListPlugin.php:232/:354` via `isConfigured()` at :875-877), while the
    host-armed periodic sync checks only token+username+`sync_enabled`
    (:943/:963) — and the README settings table now carries the sibling
    (trakt) column set: Setting|Type|Required|Secret|Tier|Default|Description,
    secretness in its own column instead of "string (secret)" (PG-052, PG-054);
  - the `access_token` tooltip trimmed to the paste instruction plus the
    linked developer-settings page; the joint token-and-username gate is now
    stated once, under `username`, instead of duplicated verbatim-in-substance
    on both rows (PG-053).

- Review-campaign minors/info batch W03-L10 (estate lane `w03L10`, register
  `plugin-anilist__srphp.md`; items PG-037…PG-042):
  - the periodic sync timer is documented honestly as PER-WORKER: the host
    forks ~14 resident workers and `onEnable()` arms the timer in every one,
    so the aggregate sync rate is the worker count times the configured
    interval — N full page walks per tick against AniList's ~90 req/min
    budget. The class header, `schedulePeriodicSync()`, the `onEnable()` arm
    site and the README `sync_interval_minutes` row now all say so; electing
    a single designated syncer would need a host-side coordination seam this
    plugin does not have (PG-037);
  - `formatGraphQLErrors()` no longer lets `json_encode()`'s `false` implode
    an unserializable remote message (e.g. INF from a `1e999` literal) into
    EMPTY prose while `@return string` promised text; the segment now reads
    `(unserializable)`, pinned by a new regression test (PG-038);
  - `getUserMangaList()` carries `sort: [MEDIA_ID]` exactly like its anime
    twin: M-ANILIST-05 proved page-stitching is unsound without a fixed
    order, and the public manga twin handed any paging host consumer the
    same duplicate/drop hazard; pinned by a query-shape test (PG-039);
  - `AniListSettings::toArray()`'s docblock stops writing as if an in-repo
    path performed the persistence round-trip: the `$includeSecret: true`
    shape exists solely for the HOST settings-persistence contract — no
    caller inside this plugin passes it, and the tests exercise the branch
    directly (PG-040);
  - `AniListPlugin::$logger` is declared non-nullable — the constructor
    already guarantees a `NullLogger` fallback, so 23 nullsafe call sites
    collapse to plain arrows and the dead `?? new NullLogger()` in
    `ensureApi()` is gone; the property stays reassignable (not `readonly`)
    because `onEnable()` may still adopt the host logger (PG-041);
  - `tests/bootstrap.php` drops the dead `PlaybackStopped` stub branch: the
    class ships in `vendor/detain/phlix-shared` (`class_exists()` true at
    runtime), so the alias never fired and the tests already build the real
    6-argument event. The genuinely host-only `MediaItem` branch stays and
    now documents that boundary (a stub for a shipped class is misleading
    dead code); its stale cross-reference to an `AniListApiTest`
    `MediaItemStub` that does not exist was corrected in the same pass
    (PG-042, register premise partially stale — the second "dead branch" it
    counted, `MediaItemAdded`, has no stub in this file in ANY revision).

- Review-campaign majors batch W94 (estate `anilist` majors program):
  - requirements scoping in README and `plugin.json` told users the token
    was "required for list sync" and the username merely "used to pull your
    lists": the configured-gate (`isConfigured()`: token AND username, on
    top of `enabled`) actually refuses EVERY feature — enrichment included —
    so both settings' docs and a new Overview sentence now state the shared
    gate truthfully; the gate itself deliberately stays as strict as the
    code has it (M-ANILIST-02);
  - the enrichment drain can no longer strand its queue: the one-shot timer
    callback ran `drainOne()` unguarded, so any item-level fault (a host
    read error was enough) escaped after the timer was already spent — no
    re-arm, backlog frozen until an unrelated event armed a new timer. The
    tick is now a named `onDrainTick()` that logs-and-drops the faulting
    item and always continues the walk (re-arm while backlog remains, memo
    reset when it empties) — mirroring the protection the periodic sync
    tick has always had (M-ANILIST-06);
  - watchlist sync now walks PAGES: `syncStatusList()` fetched exactly
    page 1 × 50 per status, silently truncating every watchlist beyond 50
    entries; it iterates until a short page under a stable server-side
    `sort: [MEDIA_ID]` (added to the anime list query — the page-stitching
    walk is unsound without a fixed order) with a 100-page backstop whose
    breach is a loud warning, and a mid-walk API failure keeps the per-list
    warning while preserving the pages already synced (M-ANILIST-05);
  - watchlist sync finally WRITES BACK: `resolveMediaItemIdByMalId()` was a
    `return null` stub behind README/composer claims of status sync "back to
    Phlix". It now maps entries through the host repository's
    `findByMetadataField('mal_id', …)` (host master bfd4af98; a runtime
    method_exists probe keeps pre-hook release hosts degrading to a logged
    skip), and the watchlist's own AniList fields merge AUTHORITATIVELY —
    the shared gap-fill path could never move a stored status, so a
    CURRENT→COMPLETED tick silently no-oped even once resolvable
    (M-ANILIST-01);
  - remote 4xx/5xx response bodies no longer ride unbounded into exception
    messages — and from there verbatim into server logs via every caller's
    `'error' => $e->getMessage()`; `HttpClient` now carries only a
    control-char-stripped, newline-free excerpt capped at 500 characters with
    a `[truncated]` marker (placeholder `(no printable body)` when nothing was
    displayable; invalid UTF-8 falls back to printable ASCII), preserving the
    `HTTP <status>` prefix that `AniListApi::isNotFoundFailure()` keys the
    404-to-null mapping on (M-ANILIST-04);
- Review-campaign minors batch W-min7 (estate `anilist minors` program):
  - the phantom `@since 0.14.0` era tags — 19 across all 6 `src/` files, a
    number copied from the old `phlix_min_server_version` — are deleted; the
    plugin has only ever been v0.1.0/v0.2.0 tagged with 0.3.x/0.4.x manifest
    versions (this section is the first honest in-repo era record);
  - `getMediaById()`/`getMediaByMalId()` now honor their documented contract:
    a not-found answer (GraphQL "Not found" or HTTP 404) maps to `null` with a
    debug log instead of throwing and logging a WARNING on the enrichment path;
  - remote values are parsed at the boundary before reaching `metadata_json`:
    `genres` is filtered element-wise to strings, `startDate`/`endDate` are
    shape-checked FuzzyDates, `nextAiringEpisode` is shape-checked, C0/C1 and
    bidi control characters are scrubbed from stored titles/descriptions, and
    cover/banner URLs are constrained to `https:` (M-ANILIST-10/13);
  - `lookupAniListEntry()` drops the never-read `$type` parameter and the
    docblock no longer claims AniList-ID resolution it does not perform;
  - the floating docblock (wrongly documenting a container parameter) above
    `syncIntervalSeconds()` is gone, and `schedulePeriodicSync()` gained a
    truthful one;
  - README and class docs list the five synced statuses
    (CURRENT/COMPLETED/PLANNING/PAUSED/DROPPED; REPEATING is deliberately not
    synced) instead of the old three-name shorthand.
- Review-campaign minors batch W-min8:
  - `HttpClient` reuses one `Workerman\Http\Client` per destination host
    instead of constructing a fresh vendor client (and connection pool) on
    every dispatch; the strict TLS stream context is still built per URL so
    `peer_name` stays correct per host (M-ANILIST-16);
  - `tests/Unit/AniListSyncIntervalTest.php` now declares the PSR-4
    namespace `Phlix\Tests\Unit\Plugins\Metadata\AniList` the composer
    autoload map expects — under its old name it was silently excluded from
    autoload (M-ANILIST-19).
- Review-campaign minors batch W-min9:
  - a numeric `Retry-After` above the 60s ceiling is no longer obeyed
    (misconfigured proxy or hostile header would park the resident cooperative
    worker for minutes); such attempts fall back to the plugin's own
    exponential ladder (M-ANILIST-09);
  - the watchlist write no longer hardcodes the AniList favourite flag to
    `false` although no path ever fetches it — and gap-fill preserves existing
    values, so the lie could never be corrected (rows already carrying the
    stale key are untouched data history; new writes omit it) (M-ANILIST-14);
  - progress sync is monotonic-safe: the viewer's saved `progress` is probed
    via `Media.mediaListEntry` (field verified against the live schema) and a
    non-newer local episode skips the write instead of walking AniList's
    progress backwards; a failed probe fail-softs to the old write (M-ANILIST-15);
  - `mal_id` → entry lookups are memoized for the lifetime of one enrichment
    drain cycle (definitive not-found answers memoized, transient failures
    are not; memo resets when the queue runs dry) (M-ANILIST-15);
  - the cooperative request wait deadlines against monotonic wall time
    (`hrtime(true)`) instead of counting nominal 1ms ticks, which understated
    elapsed time on a loaded worker and stretched the real wait by the tick
    overrun factor (M-ANILIST-17).


- **HttpClient transport law (phlix-anilist-001, phlix-anilist-023).** The
  async-only Swoole gate was dead-on-arrival on deployed hosts:
  `get_class_vars()` reports the *declared* value of
  `Workerman\Worker::$eventLoopClass`, never the runtime-assigned loop class,
  so `coroutineRuntimeAvailable()` returned false in production and every
  AniList request threw "requires a Swoole coroutine runtime". Where the gate
  did open (Swoole loop selected), https is the regime the host documents as
  broken (phlix-server `EventLoopTls`): `Swoole\Event` epolls the raw socket
  while OpenSSL buffers TLS records, so async reads never see bytes and every
  request false-times out. `sendOnce()` now routes per the host law: blocking
  cURL is the default transport; the cooperative `Workerman\Http\Client` path
  is chosen only inside a live Swoole coroutine whose runtime hooks make the
  1ms tick yield (`SWOOLE_HOOK_SLEEP` checked via
  `Swoole\Runtime::getHookFlags`, phlix-anilist-023), and never for https
  under Workerman's Swoole event loop (host branch mirrored via
  current-value reflection). The cURL transport pins the same TLS law
  (`CURLOPT_SSL_VERIFYPEER`, `VERIFYHOST=2`, HTTPS-only protocols, no
  redirect following) and enforces the 8 MiB ceiling streaming. POST body
  encoding moved into the router (anilist-026 law unchanged). `composer.json`
  now declares `ext-curl` (the default transport) and suggests `ext-swoole`
  honestly (async only); README gains a Requirements section.
- Disclosure for the fold: `composer.lock` was NOT regenerated in-lane
  (content hash stale vs the new require/suggest keys) — regen at publish time
  via the normal release ritual.

- fix(anilist): stop-event progress writes no longer dial AniList inline (phlix-anilist-006). `onPlaybackStopped()` now resolves the write locally (config guards + one repository read) and enqueues it onto a bounded, coalesced backlog — one slot per AniList series, newest completed episode wins, cap 100 distinct series with a loud drop warning — drained by a throttled one-shot timer (3s between dials, enrichQueue shape). The probe+mutation ladder (`syncProgressToAniList()`) keeps its inline semantics but now runs only from the drain tick. The shared drain generation makes one `onDisable()` bump end both chains; a stale tick never dials after a disable, and the sync gate is re-read at every tick so a closed gate drops the backlog instead of holding writes hostage. A throwing drain loses only its own entry and the chain continues.
- fix(anilist): watchlist page pacing can no longer block the worker for ~69s per status walk (phlix-anilist-040). `pageSleep()` keeps the cooperative `Workerman\Timer::sleep()` path for coroutine hosts (full pacing interval, unchanged), but the non-yielding fallback is now bounded to 0.05s per page (worst sleep-induced block ~5s per 100-page status walk, down from ~70s; election-lock holder too) with the degradation announced once per enable cycle through the pacing latch. Cooperative-capability probing and the bounded blocking floor sit behind new protected seam pairs (`cooperativeSleepAvailable()`/`microSleep()`) mirroring the timer-seam test posture; strict rate discipline on non-yielding hosts stays with the transport's 429 ladder.
- tests: `AniListPluginLifecycleTest` progress test updated to the off-event-path law (event enqueues with zero dials, backlog pinned, direct tick performs the write). New `AniListProgressPacingTest` pins the chain offline: burst coalescing, one-per-tick drain with re-arm, stale-tick-after-disable silence, closed-gate backlog drop, cap drop warning (coalesce still admitted at cap), arm-failure deferral, throwing-drain continuation, and every `pageSleep()` branch including the block cap and once-only degradation latch.
- docs: class-header and walk docblocks made true — progress write-back joins the never-inline law, the blocking-cURL transport default (phlix-anilist-001) is named as the reason, and the checkpoint yield sentence reflects the bounded fallback.

- Added a shared per-account request-budget ledger: every dial of every chain (enrichment drain, progress ladder, watchlist walk, token-account check) first claims a slot in a flock-guarded, username-keyed ledger file, so all workers and all families of one AniList account compose under the published ~90 req/min instead of each family privately spending the whole budget; per-chain intervals are now floors UNDER the ledger, a starved chain is deferred without popping or billing, a ledger that cannot run is announced once per enable cycle and fails open to the floor intervals (phlix-anilist-011).
- Replaced the pop-before-work drain law in both chains: an enrichment head or progress entry whose dial throws now stays queued for a bounded number of retries (MAX_DRAIN_ATTEMPTS) with escalating backoff and is only dropped LOUDLY after the bound is exhausted, so a 429-ladder exhaustion no longer loses an event that fired once and was never retried (phlix-anilist-011, curing M-ANILIST-06).
- syncProgressToAniList now reports PROGRESS_DONE/PROGRESS_FAILED/PROGRESS_DEFERRED outcomes so the drain tick, not the ladder, owns the pop; probe/mutation budget pauses requeue without billing an attempt.
- Watchlist walk claims the shared budget at every page seam: a positive wait stretches SYNC_PAGE_PACING_SEC pacing, and a starved walk (wait > WALK_BUDGET_WAIT_MAX_SEC) aborts at the page seam like a checkpoint abort instead of holding the election lock while starved.
- Documented the volatile, best-effort queue semantics in the README: disable/gate-close clears both backlogs, queue caps drop the newest items, a restart loses everything queued, and nothing converges missed items retroactively (phlix-anilist-049).
- Tests: four new ledger/requeue convictions in AniListDrainGateTest (slot arithmetic incl. the exact %.6F stored value, starvation deferral without pop or attempt billing, bounded loud drop after exhausted retries, once-announced fail-open), three in AniListSyncElectionPacingTest (walk abort at the page seam, wait stretching page pacing, cross-chain spacing composition); old-law drain tests rewritten for the requeue law; every existing plugin factory now overrides budgetSlotPath() to null (ledger-off venue) and parent-private reflection anchors were re-cut to hierarchy walkers.

- fix(anilist): refused-bearer answers now trip an operator-resettable connection circuit instead of re-dialing forever (phlix-anilist-016). 401/403 are classified from the typed HTTP status only (`AniListApi::isAuthFailure()` — the envelope arms carry no status and can never classify as auth, this class's no-prose law honored); every dial call site (pairing check, list pages, MAL lookups, progress probe+save) counts consecutive auth answers, and three of them latch `connection_failed`. While latched the periodic tick and BOTH drain chains stop dialing — drain backlogs drop in the established gate-close posture, later events re-enqueue after a fix — and `getSettingsForSpa()` projects the verdict so the admin UI stops showing "connected" (has_token=true) on a dead token. The only resets are operator actions: a settings save reaching `configure()` and the `onDisable()`/enable cycle clear the latch so the next dial re-proves the connection honestly; a non-auth failure or any answered success resets the pre-trip streak but cannot un-latch. The trip is announced once at warning level carrying the streak count. REPORT ROW: rendering `connection_failed` is host-SPA work outside this repo (phlix-server/phlix-ui admin view).
- fix(anilist): throwing periodic-sync ticks are counted and a permanent stall is named (phlix-anilist-041). The per-tick warning carries `consecutive_failures`, and the first tick past five announces a named "the watchlist sync is stalled until the cause is fixed" escalation ONCE per episode (warning level, counted — the class's once-per-cycle latch idiom); a completed tick ends the episode.
- tests: new `AniListAuthCircuitTest` pins the circuit offline through the scripted API double (counted dials as the no-network oracle): trip at three consecutive answers with once-only announcement, dial-silence across all three chains while latched, configure()/onDisable() clears with re-dial, non-auth and success resets (adjacency law), mid-walk once-only trip, the counted stall escalation with episode reset and re-announce, and the typed-status classification table.

- **Performance:** the enrichment drain now walks page-sized id batches. New
  `AniListApi::getMediaByMalIds()` / `getMediaByIds()` send one paged GraphQL
  request for up to `MAX_BATCH_IDS` (50) ids via `media(idMal_in:)` /
  `media(id_in:)`; the drain tick spends exactly ONE dial per page instead of
  one per queued item (phlix-anilist-017 — the per-item chain needed ~83
  minutes for a full 5000 backlog at the budget floor).
- **Performance:** resolved rows are carried through the write paths. The
  drain hands the metadata blob it already read into the enrichment apply,
  and the watchlist resolve hands its hydrated row to the writer
  (`updateMediaItemMetadata()` gained an explicit carried-metadata parameter;
  `resolveMediaItemRowByMalId()` now returns the row, replacing the id-only
  `resolveMediaItemIdByMalId()`). The hydrate-discard-refetch triple round
  trip per enriched entry is one DB read (phlix-anilist-018).
- **Fixed:** a failed batch page no longer laundered a transport/API fault
  into per-item "no entry found" misses. A thrown page is no answer: every
  carried item stays queued with its attempt billed, nothing is memoized, and
  the existing bounded-retry / loud-drop law runs unchanged (ANL-009).
- Admission is explicit: non-integer id members and beyond-a-page lists throw;
  an empty list never dials. Single-id lookups keep their documented
  not-found-to-null answers.

- Watchlist delta sync: elected walks now dial `updated_at_ge` from a per-account
  watermark file (private, identity-bound to username+token), advance it only after
  a fully-covered pass, and fall back to the full walk on account change or any
  doubt about the stored file — replacing the every-tick five-status full re-walk
  once a clean baseline exists; the stored watermark keeps a five-minute host-clock
  skew margin so a forward-skewed clock cannot bury edits below it, and the store
  re-asserts the private file mode so an externally chmod-ed cursor heals on the
  next clean pass instead of silently disarming the delta [phlix-anilist-019]

- **Performance:** the per-drain-cycle `mal_id` lookup memo (M-ANILIST-15) held
  the whole raw AniList entry — nested `title` / `coverImage` /
  `nextAiringEpisode` fragments and every `MEDIA_FIELDS` byte beyond what the
  consumers read — for each id a cycle resolved, up to a full backlog of
  distinct series (tens of MB, phlix-anilist-046). Both write sites now
  memoize `buildMetadataFromEntry()`'s output: the capped, scrubbed projection
  the writer persists, keyed by `mal_id`, `null` still a definitive not-found.
- Semantics preserved: `array_key_exists` memo hits resolve queued items
  without any dial exactly as before, transient failures are still never
  memoized, and the empty-queue cycle reset is untouched.
  `lookupAniListEntry()` is renamed `lookupAniListMetadata()` to match what it
  now returns (the projection, so `enrichMediaItem()` no longer rebuilds it);
  `anilistIdFromMemo()` reads the projection's `anilist_id` instead of the raw
  `id` key.
- **Tests:** the batch-drain memo law is pinned shape-first: after a batched
  page the memoized answer carries `anilist_id` / `mal_id` / `title_romaji`
  and never a raw `id` / `idMal` / `title` / `coverImage` key (red-first on the
  pre-fix source). Existing memo-hit, mal-fallback, sync-progress and lifecycle
  seeds rotate to the projection shape; assertions unchanged.

- Election lock hardened (phlix-anilist-027): the per-tick single-syncer flock moved from a world-visible predictable `/tmp` name into a `0700` per-UID `phlix-anilist-<uid>` directory with `0600` lockfiles, an optional `PHLIX_ANILIST_LOCK_SALT` path segment (set once host-wide so forked workers agree), and owner/mode verification before flocking — a planted or permissive file is now refused loudly instead of granting silent sync suppression or invisibly multiplying requests.
- Election failure policy is now branch-distinguishing and visible: losing to a live sibling stays a quiet debug skip; an unusable election path warns once per enable cycle naming the directory (fail-open default kept) and honors `PHLIX_ANILIST_ELECTION_FAIL_CLOSED=1` to skip ticks instead.
- Lock lifecycle (phlix-anilist-053): the lockfile unlinks itself at every release (while still holding the flock barrier) and `onDisable()` sweeps residue — zero between-tick leftovers; README gained an "Election lock" operator section and an "Uninstall & cleanup" section documenting the retained `anilist_*` metadata keys and the self-cleaning temp namespace.
- Tests: election pins moved onto an offline temp-fs seam (`syncLockDir()` override) and cover the false-vs-null branch split — fail-open proceeds with exactly one warning per cycle, fail-closed skips, a foreign-mode plant is refused before flocking, release/disable leave no residue, and the salt only extends the per-UID directory digest-named.

- Watchlist write-back on a host predating the metadata lookup hook (pre-phlix-server bfd4af98) now logs ONE warning per worker when the skip first fires instead of a debug line per list entry; genuine "no local item carries this MAL id" misses stay per-entry debug with an honest message. Latch clears on disable; protected hostHasMetadataLookup() seam makes the degrade testable offline (phlix-anilist-020).
- README/plugin.json: per-feature host-requirement statement for the sync write-back leg (no release tag through v1.2.3 carries bfd4af98; phlix_min_server_version stays 1.2.0 until the first tagged release that does — bump leg held per plan).

- **AniList username/token pairing guard (phlix-anilist-022, medium)** — list
  sync read whichever username the settings carried (the GraphQL `userName`
  argument — any token can read any public list) while progress writes followed
  the token's OWNER account, so a typo'd or foreign name pulled a stranger's
  list into the local library while playback writes silently landed on the real
  account — split-brain. The plugin now verifies the pairing with one `Viewer`
  query per client (case-insensitively, mirroring upstream `userName`
  resolution) before either sync path runs, and refuses the walk or the
  write-back on mismatch, on an unauthenticated/no-answer token, and on
  transport failure — loudly logged, re-checked on the next path rather than
  latched on refusal, and reset whenever the client is rebuilt (configure) or
  disabled. The Viewer projection is pinned against the recorded live
  introspection (tests/Fixtures/anilist-viewer-schema.json).

- No wire changes, no new settings keys, no storage changes.
- Test-side collateral only: five sync-path doubles in the plugin tests grew a
  Viewer answer matching their settings username (they never received that
  dial before); the SyncProgress transport recorder answers Viewer requests
  without consuming its response queue — the first guard-red run exposed two
  write-path assertions that had gone vacuous, and the interception restored
  their teeth.

- Loud diagnostics at the dirty-paste settings boundary: `AniListSettings::fromArray()` now accepts an optional PSR-3 logger and `AniListPlugin::configure()` passes its own, so a pasted `access_token` or `username` that the parse boundary refuses (dirty paste or non-string) emits exactly one warning per settings change instead of failing silently while the admin UI still shows the pasted value. The warning lines are content-free — they carry only the refused value's byte length or PHP type, never the bearer secret or a log-injection payload. Blank/absent values stay silent (that is the documented "unconfigured" state), and callers that pass no logger keep the pre-existing silent-parse behavior (phlix-anilist-024).
- README gains a Troubleshooting section covering the three operational failure shapes an admin sees without an explanation — a dirty paste refused at the settings boundary (symptom: `has_token: false` despite a filled field; the warning line names it), a roughly-one-year personal-access-token expiry with no OAuth and no host-side renewal (symptom: periodic `AniList: periodic sync failed` warnings on a token that still looks configured; cure is a fresh token paste), and the rate-limit give-up ladder (AniList's ~90 req/min shared budget vs. the plugin's 1 s enrichment throttle, 0.7 s sync page pacing, single elected syncer per tick, and a 429 retry budget of three — `Retry-After` honored clamped to 1-60 s, else 2/4/8 s backoff — after which the request gives up loudly and the next scheduled tick retries).

- HttpClient::sendOnce() now encodes the POST body at the boundary and fails loud: an invalid-UTF-8 payload used to make json_encode return false, the `(string)` cast turned it into an empty body, and the request was dispatched anyway (opaque upstream GraphQL parse error hiding the real fault). The encode + is_string guard runs before any vendor client / connection-pool construction, throwing AniListApiException naming the encode error and refusing the empty dispatch (phlix-anilist-026).
- remoteJsonForLog() projections pass through the shared printableForLog() scrub instead of the raw cap: json_encode escapes most C0 controls but leaves DEL (0x7F) raw in its output, so the encoded form now gets the full control/bidi scrub, line-break strip, and 200-char cap; usernameForLog() delegates to the same projector (phlix-anilist-035).
- The "no external ID found for media item" debug line no longer logs the raw filesystem-derived item name; it goes through printableForLog() like the remote fields (phlix-anilist-039).

- Public-API pagination inputs are clamped at both ends: `searchAnime()`, `searchManga()`, `getUserAnimeList()` and `getUserMangaList()` now send `max(1, $page)` and `max(1, min($perPage, 50))`, so 0/negative values can no longer ride into the GraphQL variables (previously perPage carried only the 50 ceiling and page was unguarded) (phlix-anilist-037).
- The client guards its own username admission: `getUserAnimeList()`/`getUserMangaList()` refuse, loudly before dispatch, any non-empty username the `AniListSettings` parse boundary would not store verbatim (sanitize-and-compare through the boundary — one pattern, no private copy in the client); `""` remains the documented no-username arm (phlix-anilist-038).

- Removal convergence for deleted upstream entries (phlix-anilist-050): a fully covered FULL watchlist walk now retracts the mirrored `anilist_status` on rows whose AniList/MAL identities the walk never witnessed; delta, capped and faulted walks never sweep (absence proves nothing), identity and score fields are retained, and hosts without the metadata set-lookup seam degrade behind a once-per-cycle warning until the requested `findManyByMetadataField` seam lands. The clear-keys merge arm makes an explicitly named key the only way a write deletes anything. [S-anilist-37]

- Progress writes no longer require prior enrichment to have stamped `anilist_id`: a stop event whose item carries a `mal_id` now resolves the AniList media id from the per-cycle lookup memo (a pure local read — the event path still never dials AniList, phlix-anilist-006). Both the fallback-proceeds and the eventual skip are logged at warning level; the skip was a silent debug line before, so progress lost to an unmapped item was invisible (phlix-anilist-051). README spells out the full stop-write requirement chain (reached end + episode type + integer episode_number + resolvable media id).

- Fixed the enrichment drain chain ignoring the `auto_match` toggle mid-backlog: the setting was enforced only at enqueue, so a configure() that turned auto-match OFF while a drain tick was outstanding kept dialing AniList and writing metadata for the whole queued backlog. Every drain tick now re-reads the toggle (the master-enable posture): the outstanding tick ends the chain, drops the backlog, and never re-arms (phlix-anilist-010)
- Clamped the progress mutation paths: an episode number below 1 is now refused loudly at queue admission (a 0/negative number on a completed stop is corrupt metadata, and SaveMediaListEntry persists whatever it receives — the old unclamped path let such values clobber real remote progress), and the API layer floors the wire at 1 as a belt; a failed monotonic-guard probe no longer falls through to a blind save — remote state unknown means nothing is written, and the next stop of the same series re-enqueues so a transient probe fault self-heals (phlix-anilist-055)

- docs: README/plugin.json admin-facing prose pass — settings table split into a spec table with a Required/Tier semantics legend and per-setting descriptions mirroring plugin.json; mal_id provenance section added (who populates the key, fresh-library behavior); the pre-bfd4af98 write-back skip sentence rewritten to read unambiguously; the gate paragraph's dangling "behave the same way" clause completed; "sync/matching" slash-jargon replaced with plain wording on both surfaces; all six settings descriptions carry a consistent "Optional; default X" tail; username copy rewritten on both surfaces; sync_interval_minutes wording converged to one mirrored sentence in README and plugin.json; "Auto-match"/"Automatically match" drift unified; long lines wrapped (no README line exceeds 120 chars); new Attribution & AniList terms section (trademark, independent-consumer status, live-ToS-review operator duty) [S-anilist-43] (phlix-anilist-052, -057, -059, -060, -061, -063, -064, -065, -066, -067, -068)

### Added
- This CHANGELOG (`anilist minors` docs-truth batch).
- `tests/Unit/AniListMinorsW8Test.php` pins the composer-manifest truths,
  the `toggleFavorite` shape, and the public-API docblock annotations;
  `AniListHttpClientTlsTest` gained a per-host client-reuse pin (W-min8).
- `tests/Unit/AniListMinorsW9Test.php` pins the Retry-After ceiling, the
  token-custody law, the monotonic progress guard, the drain-cycle lookup
  memo, and the wall-time wait deadline (W-min9).

## 0.4.x era (untagged on master)

- TLS certificate verification is on by default on the outbound AniList
  transport: every request carries a strict full `ssl` stream context
  (`strictTlsContext()`) overriding the vendor pool's lax defaults —
  `983a6e7` (2026-10).
- Dead `Workerman\MySQL` stub removed — the plugin persists through the host
  `ItemRepository` seam only — `f67b76a` (2026-10).
- S440 whole-lock security-audit gate plus its guard test suite ported from the
  sample theme (`scripts/security-audit-check.php`,
  `tests/Unit/SecurityAuditCheckTest.php`) — `a5aea53`, `8391950` (2026-08/10).

## v0.3.x era (2026-07-20 – 2026-07-22, untagged)

- `sync_interval_minutes` is actually honored: the periodic timer stopped
  using the hardcoded 3600s constant — `7f8bbf7` (2026-07-20).
- Real persistence and non-blocking HTTP: metadata writes reach
  `ItemRepository::update()`, the synchronous cURL client was replaced by the
  cooperative Workerman client with transparent HTTP-429 backoff honoring
  `Retry-After`, and the token became a manually-pasted personal access token
  (no host OAuth flow) — `23a821b` (2026-07-21).
- Per-field settings tier classifications (`standard`/`advanced`) and the
  manifest bump to 0.4.0 — `1ddf29a` (2026-07-22).

## v0.2.0 — 2026-07-10 (`64e61a9`, tag `v0.2.0`)

- `ConfigurableInterface` implementation: settings are persisted by the host
  and re-fed to the plugin through `configure()`; enriched settings help text.

## v0.1.0 — 2026-07-09 (`766a834`, tag `v0.1.0`)

- Initial release: AniList GraphQL metadata provider — search, media lookups
  by AniList/MyAnimeList id, watchlist sync, episode progress, synchronous
  cURL transport.
