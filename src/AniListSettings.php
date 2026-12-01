<?php

/**
 * AniList Settings.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\AniList;

/**
 * Per-user settings for the AniList metadata provider plugin.
 *
 * Stores API tokens, sync preferences, and user identity.
 * Settings are serialized to JSON and stored in the plugins.settings_json
 * column, loaded via Plugin::configure() on enable.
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
     * @param string|null $accessToken AniList API access token (null when not authenticated)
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
     * @param array<string, mixed> $data Key-value array from settings_json
     *
     * @return self
     */
    public static function fromArray(array $data): self
    {
        return new self(
            accessToken: self::parseToken($data['access_token'] ?? null),
            username: self::parseUsername($data['username'] ?? null),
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
     * the admin pastes a clean token — never replay.
     *
     * @param mixed $raw Raw `access_token` candidate
     *
     * @return string|null A token that satisfies {@see self::TOKEN_PATTERN}, or null
     */
    private static function parseToken(mixed $raw): ?string
    {
        if (is_string($raw) === false) {
            return null;
        }

        $trimmed = trim($raw);

        if ($trimmed === '') {
            return null;
        }

        if (self::isWellFormedToken($trimmed) === false) {
            return null;
        }

        return $trimmed;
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
     * nothing dials AniList until the admin enters a clean handle.
     *
     * @param mixed $raw Raw `username` candidate
     *
     * @return string A username that satisfies {@see self::USERNAME_PATTERN}, or ""
     */
    private static function parseUsername(mixed $raw): string
    {
        if (is_string($raw) === false) {
            return '';
        }

        $trimmed = trim($raw);

        if (preg_match(self::USERNAME_PATTERN, $trimmed) !== 1) {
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
     * The raw API token is NEVER included; instead a `has_token` boolean
     * signals whether the account is connected.
     *
     * @return array<string, mixed>
     */
    public function toSpaArray(): array
    {
        return [
            'username' => $this->username,
            'sync_enabled' => $this->syncEnabled,
            'sync_interval_minutes' => $this->syncIntervalMinutes,
            'auto_match' => $this->autoMatch,
            'has_token' => $this->hasToken(),
        ];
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
