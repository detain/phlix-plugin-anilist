<?php

/**
 * AniList Settings.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\AniList;

use Phlix\Shared\Security\SodiumTokenCipher;
use Phlix\Shared\Security\TokenCipherInterface;
use Psr\Log\LoggerInterface;

/**
 * Settings for the AniList metadata provider plugin's account.
 *
 * The account is SERVER-WIDE, not per-user: one AniList account (its API
 * token, username and sync preferences) is configured by the admin and
 * serves every Phlix user. There is no per-user dimension anywhere in this
 * class or in the host settings path that loads it, so every user's
 * watchlist activity syncs through the single account stored here.
 * Settings are serialized to JSON and stored in the plugins.settings_json
 * column, loaded via Plugin::configure() on enable.
 *
 * TOKEN CUSTODY AT REST (finding anilist-018, closed by S-anilist-039): the
 * stored `access_token` may be a `v1:` envelope written by the estate cipher
 * SSOT ({@see SodiumTokenCipher} — the same libsodium secretbox format the
 * sibling trakt/lastfm custody paths and the phlix-server original use; the
 * envelope bytes are interchangeable across them by design). The key rides
 * the SAME settings document as the `token_encryption_key` setting, so
 * {@see self::fromArray()} resolves the cipher and opens the envelope in one
 * pass: there is no cross-tier resolve order here, and therefore none of the
 * re-hydrate-after-onEnable dance the trakt plugin needs because its key
 * arrives from a separate host-config tier.
 *
 * A stored value WITHOUT the marker is legacy plaintext and passes through
 * unchanged, so an install that predates the cipher keeps working until its
 * operator stores an encrypted value (fail-soft migration). An envelope that
 * cannot be opened — no key, a rotated key, a corrupt payload — fails CLOSED to
 * "no token": this boundary never hands a marked envelope downstream as a
 * bearer credential, because a ciphertext replayed in `Authorization: Bearer …`
 * answers 401 forever with no path back (the estate's decrypt law).
 *
 * @package Phlix\Plugins\Metadata\AniList
 */
final class AniListSettings
{
    /**
     * Accepted shape for a bearer token: printable ASCII, no whitespace,
     * no control characters.
     *
     * The value is concatenated verbatim into the Authorization header, so
     * an embedded CR/LF or space is a header-splitting primitive, and
     * ANSI/bidi characters poison every later render of the value. AniList
     * tokens are opaque printable-ASCII strings; anything that fails this
     * pattern cannot be a real token and will never be stored or replayed.
     *
     * Anchored with `\z`, not `$`: PCRE's `$` also matches just before a
     * final "\n", so a `$`-anchored pattern admitted "token\n" — a trailing
     * LF straight into the header line.
     *
     * Single source of truth: every site that admits a bearer value — this
     * class's constructor and parse boundary, and the header site in
     * {@see AniListApi::__construct()} — tests it through
     * {@see self::isWellFormedToken()}, never a private copy of the pattern.
     */
    private const TOKEN_PATTERN = '/^[\x21-\x7E]+\z/';

    /**
     * Marker prefix of an at-rest ciphertext envelope.
     *
     * Mirrors the frozen `v1:` wire format of the estate cipher SSOT
     * ({@see SodiumTokenCipher}), which the phlix-server original and the
     * sibling trakt/lastfm custody paths share byte-for-byte — a value written
     * by any of them is a value this boundary can open. The SSOT keeps its
     * prefix private, so this is the read-side mirror: it decides only
     * "is this stored value one of OURS" (and therefore custody-bound), never
     * how to open it. A stored value lacking the marker is legacy plaintext.
     */
    private const TOKEN_ENVELOPE_PREFIX = 'v1:';

    /**
     * Accepted shape for the admin-supplied AniList username: 1-64
     * printable ASCII characters, no whitespace, no control characters.
     *
     * The username is projected into every sync log line and addresses the
     * GraphQL list query, so an embedded CR/LF forges log lines, ANSI/bidi
     * characters spoof every later render, and an unbounded value floods
     * the log stream. AniList usernames are short alphanumeric handles;
     * the 64-character ceiling is a generous flood bound, not the
     * service's own limit. Anchored with `\z` for the same reason as
     * {@see self::TOKEN_PATTERN}: `$` admits a trailing "\n".
     */
    private const USERNAME_PATTERN = '/^[\x21-\x7E]{1,64}\z/';

    /**
     * Loud-diagnostic lines emitted (warning level) when the parse boundary
     * refuses a seemingly-present value (phlix-anilist-024).
     *
     * The fail-closed arms below silently project "unconfigured" to the host
     * UI, which still shows whatever the admin pasted — without a log line the
     * refusal is invisible. These warnings close that gap. They are
     * content-free by law: the refused raw value is a bearer secret and a log
     * injection primitive, so no message or context here ever carries it —
     * only its type or its byte length.
     */
    private const TOKEN_DIRTY_WARNING = 'AniList: stored access_token refused at the settings boundary '
        . '(dirty paste - a token must be printable ASCII and must contain no whitespace '
        . 'or control characters); '
        . 'nothing is stored and the plugin reports unconfigured until a clean token is saved';

    private const TOKEN_TYPE_WARNING = 'AniList: stored access_token refused at the settings boundary '
        . '(expected a string); nothing is stored and the plugin reports unconfigured '
        . 'until a clean token is saved';

    /**
     * Custody refusals (S-anilist-039, anilist-018). Like the parse warnings
     * above these are content-free by law: neither the envelope nor the key
     * material is ever echoed — only byte counts and the reason.
     */
    private const TOKEN_NO_CIPHER_WARNING = 'AniList: stored access_token is a v1 ciphertext envelope but no '
        . 'usable token_encryption_key is configured (or the PHP sodium extension is unavailable); '
        . 'the envelope is NOT replayed as a bearer token - nothing is stored and the plugin reports '
        . 'unconfigured until a key that opens it is saved';

    private const TOKEN_UNOPENABLE_WARNING = 'AniList: stored access_token carries the v1 envelope marker but '
        . 'failed to decrypt with the configured token_encryption_key (rotated key, foreign key, or corrupt '
        . 'payload); the envelope is NOT replayed as a bearer token - re-save the token to restore sync';

    private const KEY_UNUSABLE_WARNING = 'AniList: the configured token_encryption_key could not be used for '
        . 'at-rest token encryption (a usable key decodes to exactly 32 bytes as raw, 64-char hex or base64, and '
        . 'the shared cipher must be loadable on a PHP with sodium); encryption stays OFF and any v1 envelope '
        . 'already in storage is refused at the settings boundary';

    private const USERNAME_DIRTY_WARNING = 'AniList: stored username refused at the settings boundary '
        . '(dirty paste - a username must be 1-64 printable ASCII characters and must contain '
        . 'no whitespace or control characters); '
        . 'nothing is stored and AniList sync stays off until a clean handle is saved';

    private const USERNAME_TYPE_WARNING = 'AniList: stored username refused at the settings boundary '
        . '(expected a string); nothing is stored and AniList sync stays off '
        . 'until a clean handle is saved';

    /**
     * Fastest sync interval the plugin admits, in minutes (phlix-anilist-003).
     *
     * The value reaches us from admin input and arms a repeating Workerman
     * timer inside a resident worker; a zero or negative interval would arm a
     * runaway timer there, so the parse boundary fails any such value UP to
     * this floor rather than reverting to the default hour.
     */
    public const MIN_SYNC_INTERVAL_MINUTES = 1;

    /**
     * Slowest sync interval the plugin admits: 525600 minutes, one year.
     *
     * Before the clamp the boundary admitted ANY int, and PHP_INT_MAX * 60
     * overflowed to float, so the timer resolver's int return type threw a
     * TypeError from onEnable in every forked worker — the repo's own boot
     * law ("WIRE step must not throw at boot") broken by a pasted number.
     * The ceiling keeps the seconds product at 31,536,000, far inside int
     * range on every arch, so the timer arithmetic is total by construction.
     */
    public const MAX_SYNC_INTERVAL_MINUTES = 525600;

    /**
     * Interval used when the setting is absent or not an int (README law:
     * default 60 minutes).
     */
    public const DEFAULT_SYNC_INTERVAL_MINUTES = 60;

    /**
     * @param string|null $accessToken AniList API access token (null when not connected)
     * @param string $username AniList username for watchlist sync
     * @param bool $syncEnabled Whether watchlist sync is enabled
     * @param int $syncIntervalMinutes How often to run sync, in minutes;
     *                                 bounds 1..525600 are enforced by
     *                                 {@see self::fromArray()} at the parse
     *                                 boundary (clamped, never rejected), so
     *                                 values arriving from persisted blobs can
     *                                 never arm a runaway or overflowing timer
     * @param bool $autoMatch Whether to auto-match local media to AniList entries
     * @param bool $enabled Master on/off toggle — the same `enabled` key
     *                      {@see AniListPlugin::configure()} reads from the
     *                      settings map; carried here so the export shape
     *                      round-trips it (phlix-anilist-028). Off by default,
     *                      matching the configure() law: a missing or non-bool
     *                      value means disabled.
     *
     * @throws \InvalidArgumentException When a non-empty token violates {@see self::TOKEN_PATTERN}
     */
    public function __construct(
        private readonly ?string $accessToken = null,
        public readonly string $username = '',
        public readonly bool $syncEnabled = true,
        public readonly int $syncIntervalMinutes = self::DEFAULT_SYNC_INTERVAL_MINUTES,
        public readonly bool $autoMatch = true,
        public readonly bool $enabled = false,
    ) {
        // Class invariant, loud at construction: a dirty bearer value must
        // be unrepresentable. {@see fromArray()} sanitizes first — the
        // constructor is where API consumers that skip the parse boundary
        // get the refusal.
        if ($accessToken !== null && $accessToken !== '' && self::isWellFormedToken($accessToken) === false) {
            throw new \InvalidArgumentException(
                'AniList access token must be printable ASCII with no whitespace or control characters'
                . ' (a bearer value rides the Authorization header verbatim)'
            );
        }
    }

    /**
     * The raw AniList access token, or null when not connected.
     *
     * CUSTODY (M-ANILIST-11): this is a bearer secret. The property is private,
     * so the serializers that respect visibility — `json_encode()`, `(array)`
     * casts — cannot carry it; `print_r`/`var_export` dump ALL properties by
     * language design and are developer-only tools (nothing in this plugin
     * pipes them to logs or a wire). {@see toArray()} omits the token unless
     * the caller explicitly
     * asks for the persisted shape. Only {@see toSpaArray()} may reach a wire
     * response, and it never carries the token (existence is signaled via
     * `has_token`). Prefer {@see hasToken()} for existence checks; read the
     * token itself only where the Authorization header is built.
     *
     * @return string|null The access token, or null when unset
     */
    public function accessToken(): ?string
    {
        return $this->accessToken;
    }

    /**
     * Create settings from an array (as loaded from DB settings JSON).
     *
     * The token and the username pass the parse-boundary guards below;
     * `sync_interval_minutes` passes {@see self::parseSyncIntervalMinutes()}
     * and every other field keeps its type-fallback law. No arm of this
     * method ever throws: it runs on persisted blobs at enable time inside
     * every forked worker, and its output is what the sync timer is armed
     * from — so the interval bounds are enforced here, in the boot-safe path.
     *
     * The `access_token` leg is custody-aware (S-anilist-039): a
     * {@see self::resolveCipher()}-built cipher from the same document opens a
     * `v1:` envelope before the shape guards see it, and an envelope that
     * cannot be opened is refused rather than replayed. `token_encryption_key`
     * is read ONLY there — it never reaches
     * {@see self::toArray()} or {@see self::toSpaArray()}.
     *
     * @param array<string, mixed>  $data   Key-value array from settings_json
     * @param LoggerInterface|null  $logger Optional listener for parse-boundary
     *                                      refusals (phlix-anilist-024). The
     *                                      host wires it from
     *                                      {@see AniListPlugin::configure()},
     *                                      which runs exactly once per change
     *                                      or boot — so every warning is
     *                                      once-per-change by construction, no
     *                                      process latch. Omitting it keeps the
     *                                      silent-parse behavior for callers
     *                                      that build settings off a hot path
     *                                      (e.g. AniListApi's per-request
     *                                      username re-parse, which already
     *                                      throws loudly downstream).
     *
     * @return self
     */
    public static function fromArray(array $data, ?LoggerInterface $logger = null): self
    {
        $cipher = self::resolveCipher($data, $logger);

        return new self(
            accessToken: self::parseToken($data['access_token'] ?? null, $logger, $cipher),
            username: self::parseUsername($data['username'] ?? null, $logger),
            syncEnabled: is_bool($data['sync_enabled'] ?? null) === true ? $data['sync_enabled'] : true,
            syncIntervalMinutes: self::parseSyncIntervalMinutes($data['sync_interval_minutes'] ?? null),
            autoMatch: is_bool($data['auto_match'] ?? null) === true ? $data['auto_match'] : true,
            // Master toggle keeps the configure() fail-closed law: anything
            // that is not literal true (missing key, non-bool) is disabled.
            enabled: is_bool($data['enabled'] ?? null) === true ? $data['enabled'] : false,
        );
    }

    /**
     * Parse-boundary guard for the admin-supplied sync interval.
     *
     * A non-int is the documented type-fallback to the 60-minute default
     * (same law as the other boolean fields). An int — even PHP_INT_MAX or
     * PHP_INT_MIN — is CLAMPED into
     * [{@see self::MIN_SYNC_INTERVAL_MINUTES}, {@see self::MAX_SYNC_INTERVAL_MINUTES}]
     * rather than rejected: throwing here would crash-loop worker boot on a
     * persisted blob (the reason {@see self::parseToken()} also fails closed
     * instead of throwing), and silently reverting out-of-range values to the
     * default would let an admin's deliberate extreme input change meaning.
     * Clamping keeps every admitted value a legal timer interval: never a
     * zero/negative arm, never an int-overflowing one.
     *
     * @param mixed $raw Raw `sync_interval_minutes` candidate
     *
     * @return int A minute count inside {@see self::clampSyncIntervalMinutes()}
     */
    private static function parseSyncIntervalMinutes(mixed $raw): int
    {
        if (is_int($raw) === false) {
            return self::DEFAULT_SYNC_INTERVAL_MINUTES;
        }

        return self::clampSyncIntervalMinutes($raw);
    }

    /**
     * The one clamp every sync-interval consumer consults.
     *
     * {@see self::fromArray()} runs it at the parse boundary and
     * AniListPlugin::syncIntervalSeconds() runs it again at the timer site, so
     * even a settings object built by direct construction (skipping the parse
     * boundary) arms a finite, positive, non-overflowing interval. Total by
     * construction: pure arithmetic, never throws.
     *
     * @param int $minutes Candidate interval in minutes
     *
     * @return int $minutes held inside
     *             [{@see self::MIN_SYNC_INTERVAL_MINUTES}, {@see self::MAX_SYNC_INTERVAL_MINUTES}]
     */
    public static function clampSyncIntervalMinutes(int $minutes): int
    {
        if ($minutes < self::MIN_SYNC_INTERVAL_MINUTES) {
            return self::MIN_SYNC_INTERVAL_MINUTES;
        }

        if ($minutes > self::MAX_SYNC_INTERVAL_MINUTES) {
            return self::MAX_SYNC_INTERVAL_MINUTES;
        }

        return $minutes;
    }

    /**
     * Parse-boundary guard for the pasted (and host-persisted) token.
     *
     * Trim first — a paste carries a trailing newline more often than not,
     * and trimming it is not a security weakening (whitespace is not part
     * of any valid token). A value that is still dirty after trimming —
     * embedded control character, interior space, header-splitting payload
     * — is NOT stored: this fails CLOSED to "no token" rather than
     * throwing, because fromArray runs on persisted blobs at enable time
     * inside every forked worker, and a throw there crash-loops the host
     * boot. Fail-closed means the plugin reports itself unconfigured
     * (`has_token` false in the SPA projection) and dials nothing until
     * the admin pastes a clean token — never replay. Because that silence
     * is indistinguishable from success in the host UI, a refusal of a
     * seemingly-present value also emits one warning through the optional
     * logger (phlix-anilist-024); a blank/absent value is "no token" by
     * contract and stays silent. The raw value never reaches the log.
     *
     * A value carrying {@see self::TOKEN_ENVELOPE_PREFIX} is custody-bound:
     * it is opened through $cipher BEFORE the shape guards run, so an
     * encrypted token is judged on the plaintext it decrypts to. Two arms fail
     * CLOSED to "no token" — a marked value with no usable cipher, and a
     * marked value the cipher cannot open — and neither ever falls through to
     * the pattern check. That is the whole point of the marker: a `v1:`
     * envelope is not a credential, and admitting it verbatim would hand
     * {@see AniListApi} ciphertext to dial as `Authorization: Bearer …`, which
     * answers 401 forever with no operator path back (the estate decrypt law,
     * phlix-server finding -043). A value WITHOUT the marker is legacy
     * plaintext and takes the unchanged pre-S-039 path, so an install that
     * predates the cipher keeps syncing.
     *
     * @param mixed                       $raw    Raw `access_token` candidate
     * @param LoggerInterface|null        $logger Optional refusal listener
     * @param TokenCipherInterface|null   $cipher Cipher resolved from the same
     *                                            settings document by
     *                                            {@see self::resolveCipher()};
     *                                            null when no usable key is
     *                                            configured
     *
     * @return string|null A token that satisfies {@see self::TOKEN_PATTERN}, or null
     */
    private static function parseToken(
        mixed $raw,
        ?LoggerInterface $logger = null,
        ?TokenCipherInterface $cipher = null,
    ): ?string {
        if (is_string($raw) === false) {
            if ($raw !== null && $logger !== null) {
                $logger->warning(self::TOKEN_TYPE_WARNING, ['type' => get_debug_type($raw)]);
            }

            return null;
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, self::TOKEN_ENVELOPE_PREFIX)) {
            $opened = self::openEnvelope($trimmed, $cipher, $logger);
            if ($opened === null) {
                return null;
            }

            $trimmed = $opened;
        }

        if (self::isWellFormedToken($trimmed) === false) {
            if ($logger !== null) {
                $logger->warning(self::TOKEN_DIRTY_WARNING, ['bytes' => strlen($trimmed)]);
            }

            return null;
        }

        return $trimmed;
    }

    /**
     * Open a marked ciphertext envelope at the parse boundary.
     *
     * The one place this class talks to a cipher, and it has exactly one
     * permitted outcome shape: the plaintext token, or null after a loud
     * content-free warning. Never the envelope, never a silent drop.
     *
     * @param string                  $envelope Stored value carrying {@see self::TOKEN_ENVELOPE_PREFIX}
     * @param TokenCipherInterface|null $cipher  Cipher bound to this settings document, if any
     * @param LoggerInterface|null    $logger   Optional refusal listener
     *
     * @return string|null The decrypted token, or null when it cannot be opened
     */
    private static function openEnvelope(
        string $envelope,
        ?TokenCipherInterface $cipher,
        ?LoggerInterface $logger,
    ): ?string {
        if ($cipher === null) {
            // The cipher-null arm is the key-rotation-blind boot shape this
            // estate already knows (PG-126 in trakt's words): storage holds
            // envelopes, this process has no key. Fail closed, name the cause,
            // and say what to fix — restoring the key that wrote the row, not
            // re-pasting a secret the operator may no longer be able to read.
            if ($logger !== null) {
                $logger->warning(self::TOKEN_NO_CIPHER_WARNING, ['bytes' => strlen($envelope)]);
            }

            return null;
        }

        $opened = $cipher->decrypt($envelope);
        if (is_string($opened) === false || $opened === '') {
            if ($logger !== null) {
                $logger->warning(self::TOKEN_UNOPENABLE_WARNING, ['bytes' => strlen($envelope)]);
            }

            return null;
        }

        return $opened;
    }

    /**
     * Resolve the at-rest cipher from the settings document itself.
     *
     * The AniList key is a plugin setting (`token_encryption_key`), not a host
     * config tier, so the cipher is always available to the boundary that
     * needs it — there is no resolve-after-configure ordering to get wrong.
     * Arms, all of which yield "no cipher" WITHOUT touching the shared class:
     *  - key absent, null, non-string or blank: nothing was configured, so
     *    encryption is simply off. This is the steady state of every install
     *    predating S-039, and it stays SILENT — a plugin that warns on every
     *    boot of an unconfigured-by-design setting is noise, and the README
     *    carries the operator-facing posture instead;
     *  - key present but the shared class is not loadable: the host autoloader
     *    shadows detain/phlix-shared (anilist-021 measured byte-compatibility
     *    down to ~0.18), so an older host-provided copy may predate the v0.60.0
     *    security namespace entirely. A hard call would fatal ~14 forked
     *    workers at boot; the guard degrades instead;
     *  - key present but rejected (wrong length/encoding, or no sodium):
     *    {@see SodiumTokenCipher::fromConfig()} returns null. Its own
     *    once-per-worker notice is deliberately NOT routed through the plugin
     *    logger — that latch is process-wide, and this repo's refusal law is
     *    once-per-change (see {@see self::fromArray()}), so the shared line
     *    would go missing on every save after the first. {@see
     *    self::KEY_UNUSABLE_WARNING} replaces it per change.
     *
     * @param array<string, mixed>  $data   Key-value array from settings_json
     * @param LoggerInterface|null  $logger Optional refusal listener
     *
     * @return TokenCipherInterface|null The cipher to open envelopes with, or null
     */
    private static function resolveCipher(array $data, ?LoggerInterface $logger): ?TokenCipherInterface
    {
        $rawKey = $data['token_encryption_key'] ?? null;

        // Passed to the cipher verbatim — a raw 32-byte key may legitimately
        // carry whitespace bytes, so only the PRESENCE test trims.
        if (is_string($rawKey) === false || trim($rawKey) === '') {
            return null;
        }

        if (class_exists(SodiumTokenCipher::class) === false) {
            if ($logger !== null) {
                $logger->warning(self::KEY_UNUSABLE_WARNING, ['reason' => 'shared-cipher-class-unavailable']);
            }

            return null;
        }

        // Boot-safety belt: fromConfig() is documented never to throw, but this
        // boundary runs inside every forked worker at enable time and the class
        // it calls is host-shadowed, so a vendor surprise degrades to
        // plaintext-at-rest (loud) rather than crash-looping the host.
        try {
            $cipher = SodiumTokenCipher::fromConfig($rawKey, null, null);
        } catch (\Throwable) {
            if ($logger !== null) {
                $logger->warning(self::KEY_UNUSABLE_WARNING, ['reason' => 'cipher-construction-failed']);
            }

            return null;
        }

        if ($cipher === null && $logger !== null) {
            $logger->warning(self::KEY_UNUSABLE_WARNING, ['bytes' => strlen($rawKey)]);
        }

        return $cipher;
    }

    /**
     * Parse-boundary guard for the admin-supplied username.
     *
     * Mirrors {@see self::parseToken()}: trim paste whitespace first, then
     * refuse anything that is not short printable ASCII. A dirty value
     * (embedded CR/LF, control or bidi character, interior space, flood) is
     * NOT stored — it fails CLOSED to "" rather than throwing, for the same
     * enable-time crash-loop reason as the token guard. An empty username
     * leaves the plugin unconfigured ({@see self::isConfigured()}), so
     * nothing dials AniList until the admin enters a clean handle. Like
     * {@see self::parseToken()}, a refusal of a seemingly-present value
     * emits one content-free warning through the optional logger
     * (phlix-anilist-024); a blank/absent value is "no username" by
     * contract and stays silent.
     *
     * @param mixed                $raw    Raw `username` candidate
     * @param LoggerInterface|null $logger Optional refusal listener
     *
     * @return string A username that satisfies {@see self::USERNAME_PATTERN}, or ""
     */
    private static function parseUsername(mixed $raw, ?LoggerInterface $logger = null): string
    {
        if (is_string($raw) === false) {
            if ($raw !== null && $logger !== null) {
                $logger->warning(self::USERNAME_TYPE_WARNING, ['type' => get_debug_type($raw)]);
            }

            return '';
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return '';
        }

        if (preg_match(self::USERNAME_PATTERN, $trimmed) !== 1) {
            if ($logger !== null) {
                $logger->warning(self::USERNAME_DIRTY_WARNING, ['bytes' => strlen($trimmed)]);
            }

            return '';
        }

        return $trimmed;
    }

    /**
     * Whether a candidate bearer value satisfies {@see self::TOKEN_PATTERN}.
     *
     * The one predicate every bearer-admitting site consults (settings
     * construction, the parse boundary, and the Authorization header site
     * in {@see AniListApi}), so the accepted shape cannot drift between a
     * stored token and the header it is replayed into. The empty string is
     * NOT well-formed — callers that treat "" as "no token" check that first.
     *
     * @param string $token Candidate bearer value (untrimmed; no normalization is applied)
     *
     * @return bool True when the value is non-empty printable ASCII with no whitespace or control characters
     */
    public static function isWellFormedToken(string $token): bool
    {
        return preg_match(self::TOKEN_PATTERN, $token) === 1;
    }

    /**
     * Convert settings to an array representation.
     *
     * INTERNAL EXPORT/TEST SHAPE, not a host contract: the host stores the
     * admin settings map directly (zero host callers of {@see toArray()} or
     * of the `$includeSecret` arm were found by grep), so this shape exists
     * for round-tripping the settings within the plugin and its tests.
     * Completeness therefore means "every key {@see AniListPlugin::configure()}
     * reads" — which includes the `enabled` master toggle. It used to be
     * omitted, so a round-trip through the documented host-persistence shape
     * silently reset the toggle (phlix-anilist-028); the key is emitted here
     * and no host wiring is invented.
     *
     * The bearer token is OMITTED by default (M-ANILIST-11): this general
     * shape is what callers log, diff and hand to generic serializers, and a
     * secret must not ride along unasked. The `$includeSecret: true` arm is
     * exercised by this plugin's own tests to pin the persisted shape.
     * Wire/UI projection remains {@see toSpaArray()}.
     *
     * @param bool $includeSecret Include the raw access_token (internal
     *                            export/test shape only)
     *
     * @return array<string, mixed>
     */
    public function toArray(bool $includeSecret = false): array
    {
        $data = [
            'enabled' => $this->enabled,
            'username' => $this->username,
            'sync_enabled' => $this->syncEnabled,
            'sync_interval_minutes' => $this->syncIntervalMinutes,
            'auto_match' => $this->autoMatch,
        ];

        if ($includeSecret === true) {
            $data['access_token'] = $this->accessToken;
        }

        return $data;
    }

    /**
     * Convert settings to a REDACTED projection safe to return to the admin SPA.
     *
     * The raw API token is NEVER included. `has_token` is a stored-credential
     * signal only: it says a token is present in the settings, nothing about
     * whether AniList accepts it — live reachability is the connection
     * circuit's verdict, projected separately as `connection_failed` by
     * {@see AniListPlugin::getSettingsForSpa()}. A token can be present and
     * dead; the two keys must be read together, never as one state.
     *
     * `enabled` (the master toggle) is part of the shape so the SPA can
     * distinguish "disabled" from "enabled-but-unconfigured" without
     * guessing (phlix-anilist-011).
     *
     * @return array<string, mixed>
     */
    public function toSpaArray(): array
    {
        return [
            'enabled' => $this->enabled,
            'username' => $this->username,
            'sync_enabled' => $this->syncEnabled,
            'sync_interval_minutes' => $this->syncIntervalMinutes,
            'auto_match' => $this->autoMatch,
            'has_token' => $this->hasToken(),
        ];
    }

    /**
     * Whether the master on/off toggle is on.
     *
     * The one accessor for the `enabled` law: {@see AniListPlugin::configure()}
     * reads the toggle back through here from the parsed settings object, so
     * the fail-closed rule (anything that is not literal true is disabled)
     * lives in exactly one place instead of being re-implemented against the
     * raw request array (phlix-anilist-042).
     *
     * @return bool True only when the setting parsed to literal true
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /**
     * Whether an API token is present.
     *
     * @return bool True when an access token is present
     */
    public function hasToken(): bool
    {
        return $this->accessToken !== null && $this->accessToken !== '';
    }

    /**
     * Whether the plugin is fully configured and ready to sync.
     *
     * @return bool True when hasToken() and username is non-empty
     */
    public function isConfigured(): bool
    {
        return $this->hasToken() && $this->username !== '';
    }
}
