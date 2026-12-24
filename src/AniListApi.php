<?php

/**
 * AniList API Client.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\AniList;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * AniList GraphQL API v2 client.
 *
 * Implements the AniList API for:
 * - Anime/manga search (full-text, by external ID)
 * - Media-list status management (CURRENT/COMPLETED/PLANNING/PAUSED/DROPPED;
 *   the rarely-used REPEATING status is deliberately not synced)
 * - Episode progress tracking
 * - Average score and favourites
 *
 * @package Phlix\Plugins\Metadata\AniList
 */
class AniListApi
{
    private const BASE_URL = 'https://graphql.anilist.co';

    /**
     * Ceiling on the number of GraphQL error messages composed into one
     * exception message (see {@see self::formatGraphQLErrors()}).
     */
    private const MAX_GRAPHQL_ERROR_MESSAGES = 5;

    /**
     * Ceiling on the number of ids one batch lookup carries in a single
     * request — AniList's own Page perPage maximum, the same bound the
     * search wrappers clamp to.
     *
     * A page, not an unbounded list: larger batches are the caller's
     * chunking problem, never a second request hidden inside this one
     * (phlix-anilist-017).
     */
    public const MAX_BATCH_IDS = 50;

    /**
     * The shared Media field selection requested by the six media lookups
     * (anime search, manga search, by-id, by-MAL-id, and the two batch
     * id-page lookups).
     *
     * Four near-verbatim copies of this field block had already drifted
     * — the manga search silently lacked season/seasonYear/
     * nextAiringEpisode that the id lookups carried — and every future
     * field addition was a four-site edit where one missed copy becomes a
     * response-shape bug. One const, interpolated by every query that
     * answers a Media:
     * fields a given entry type cannot answer (season on MANGA, chapters
     * on ANIME) come back null, which is what the duplicate copies already
     * produced for their mismatched halves and every consumer guards.
     *
     * The selection carries only what a consumer reads (ANL-15):
     * `tags { name rank }` and `externalLinks { url site }` were the first
     * pruning; `type`, `meanScore` and the five-level nested
     * `relations { edges { … } }` selection followed for the same reason
     * (phlix-anilist-013) — requested by the media selections yet read
     * by nothing in {@see AniListPlugin::buildMetadataFromEntry()} or
     * anywhere else, paying dead response weight and query complexity
     * against the rate budget on every call. A field joins this list in
     * the same change that teaches a consumer to read it.
     */
    private const MEDIA_FIELDS = <<<'GRAPHQL'
        id
        idMal
        title { romaji english native }
        format
        status
        episodes
        duration
        chapters
        volumes
        description(asHtml: false)
        averageScore
        popularity
        favourites
        genres
        startDate { year month day }
        endDate { year month day }
        season
        seasonYear
        coverImage { large extraLarge }
        bannerImage
        nextAiringEpisode { episode airingAt }
        GRAPHQL;

    private readonly LoggerInterface $logger;

    /**
     * The bearer value is re-checked HERE, at the class that concatenates
     * it into the Authorization header, against the same predicate
     * {@see AniListSettings} enforces ({@see AniListSettings::isWellFormedToken()}
     * — one pattern, no private copy). The production path only ever hands
     * this constructor a settings-vetted token, but the client is a public
     * class and a caller that builds it directly would otherwise ship a
     * CR/LF- or space-bearing value verbatim into a header: a
     * header-splitting primitive. A dirty token is refused loudly at
     * construction, before any request is dispatched — never trimmed or
     * silently dropped, since silently degrading to an unauthenticated
     * client would mask the caller's bug.
     *
     * @param HttpClientInterface $http HTTP client for API requests
     * @param string $accessToken AniList API access token (optional for queries, required for
     *                            mutations); '' means unauthenticated
     * @param LoggerInterface|null $logger Optional PSR-3 logger
     *
     * @throws \InvalidArgumentException When a non-empty token is not a well-formed bearer value
     */
    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly string $accessToken = '',
        ?LoggerInterface $logger = null,
    ) {
        if ($accessToken !== '' && AniListSettings::isWellFormedToken($accessToken) === false) {
            throw new \InvalidArgumentException(
                'AniList access token must be printable ASCII with no whitespace or control characters'
                . ' (a bearer value rides the Authorization header verbatim)'
            );
        }

        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Public-API admission guard for the username that addresses the
     * GraphQL list queries (phlix-anilist-038).
     *
     * The settings parse boundary ({@see AniListSettings::fromArray()})
     * already refuses a dirty username, but this client is a public class:
     * a caller that constructs it directly could otherwise push any string
     * into `userName`. The value is json-escaped into the GraphQL variables,
     * so the practical risk is an unbounded/garbage list address rather than
     * an injection — the finding's own verdict was "inconsistency, not hole"
     * — and this guard exists to make the username obey the same fail-loud
     * law the bearer value above obeys: refused at admission, never trimmed
     * or sanitized in place, because a silent fix-up would mask the caller's
     * bug. Admission is decided by the settings boundary ITSELF (sanitize-
     * and-compare against its trim + USERNAME_PATTERN), never a private copy
     * of the pattern — the same one-predicate law
     * {@see AniListSettings::isWellFormedToken()} pins for the bearer value.
     *
     * The empty string passes untouched: it is the documented "no username"
     * arm (the plugin gates syncing on {@see AniListSettings::isConfigured()}
     * and never forwards one), and rejecting it would turn today's upstream-
     * answered empty page into a new exception at call sites that already
     * treat "" as unset.
     *
     * @throws \InvalidArgumentException When the username is neither "" nor
     *                                   a value the settings boundary stores verbatim
     */
    private static function assertUsableUsername(string $username): void
    {
        if ($username === '') {
            return;
        }

        if (AniListSettings::fromArray(['username' => $username])->username !== $username) {
            throw new \InvalidArgumentException(
                'AniList username must be 1-64 printable ASCII characters with no whitespace or control characters'
                . ' (it addresses the GraphQL list query; the settings parse boundary is the admission pattern)'
            );
        }
    }

    /**
     * Build the standard AniList HTTP headers.
     *
     * @return array<string, string>
     */
    private function headers(): array
    {
        $headers = [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];

        if ($this->accessToken !== '') {
            $headers['Authorization'] = 'Bearer ' . $this->accessToken;
        }

        return $headers;
    }

    /**
     * Execute a GraphQL document — query or mutation — against the AniList API.
     *
     * Dual role, stated plainly (phlix-anilist-043): the read wrappers pass
     * query documents through here, and the write paths
     * ({@see self::saveEpisodeProgress()}, {@see self::toggleFavorite()} et
     * al.) pass mutation documents through the same transport entry. The
     * wire field is named `query` because the GraphQL protocol names it so;
     * that is the envelope key, not a claim about the operation of the
     * document riding inside it.
     *
     * @param string $document The GraphQL query or mutation document
     * @param array<string, mixed> $variables Document variables
     *
     * @return array<string, mixed> Decoded response data
     *
     * @throws AniListApiException On GraphQL errors
     */
    public function execute(string $document, array $variables = []): array
    {
        $response = $this->http->post(self::BASE_URL, [
            'query' => $document,
            'variables' => $variables,
        ], $this->headers());

        // ANL-009: isset alone = fault. A present `errors` key is an API
        // failure whatever its shape. The old `isset() && is_array()` gate
        // let a scalar envelope ("errors": "db down") fall through as a
        // quiet success: with no `data` the call answered the empty list,
        // the lookup wrappers mapped that to null, and the drain memo
        // cached the null as DEFINITIVE absence — a transport fault
        // laundered into "no such entry", the exact fault-as-absence this
        // class's own law forbids. Not-found is therefore classified ONLY
        // from the structured array arm (which itself still demands the
        // documented "Not found" message equality); a malformed envelope
        // throws and can never be an answer.
        if (isset($response['errors']) === true) {
            /** @var mixed $errors */
            $errors = $response['errors'];

            if (is_array($errors) === true) {
                throw new AniListApiException(
                    self::formatGraphQLErrors($errors),
                    notFound: self::graphQLErrorsReportNotFound($errors),
                );
            }

            throw new AniListApiException(self::formatMalformedGraphQLErrors($errors));
        }

        return is_array($response['data'] ?? null) === true ? $response['data'] : [];
    }

    /**
     * Classify a caught dial failure as a REFUSED BEARER (phlix-anilist-016).
     *
     * 401 and 403 are the transport's typed answer to a revoked, expired,
     * or otherwise invalid access token: the single auth-failure
     * classification the plugin's connection circuit counts from. Every
     * other arm is deliberately NOT auth — the 429/5xx ladder, transport
     * faults, and the HTTP-200 GraphQL error envelopes (which carry no
     * status at all, see {@see execute()} above) all leave a working token
     * working, and this file's own law forbids classifying from composed
     * message prose (a revoked-token notice merely quoted into an envelope
     * would otherwise launder transient faults into auth verdicts).
     *
     * @param \Throwable $e Exception caught at a dial call site
     *
     * @return bool True only when the answered HTTP status is 401 or 403
     */
    public static function isAuthFailure(\Throwable $e): bool
    {
        return $e instanceof AniListApiException
            && in_array($e->httpStatus(), [401, 403], true);
    }

    /**
     * Whether a GraphQL errors envelope is the documented not-found answer.
     *
     * AniList answers "no such entry" with an HTTP 200 body whose error
     * message is exactly "Not found". EQUALITY on that documented shape —
     * not a substring scan over composed prose — is the law: an upstream
     * fault that merely mentions the words (a revoked-token notice, a
     * schema complaint, a CDN miss page quoted into the body) must surface
     * as the failure it is, because the lookup wrappers memoize null as
     * definitive absence and enrichment goes silently quiet.
     *
     * @param array<mixed, mixed> $errors Raw decoded `errors` fragment
     */
    private static function graphQLErrorsReportNotFound(array $errors): bool
    {
        foreach ($errors as $error) {
            if (is_array($error) === false) {
                continue;
            }

            /** @var mixed $message */
            $message = $error['message'] ?? null;

            if (is_string($message) === true && trim($message) === 'Not found') {
                return true;
            }
        }

        return false;
    }

    /**
     * Format GraphQL error messages into the exception text.
     *
     * Every message is remote-controlled prose: embedded newlines forge log
     * entries, ANSI/bidi control characters poison terminal viewers, and the
     * size is otherwise unbounded — while every plugin catch site logs
     * `$e->getMessage()`. The HTTP-status path already got the transport's
     * scrub-and-cap (HttpClient); the HTTP-200 GraphQL errors envelope gets
     * the SAME treatment now, per message, and the number of composed
     * messages is capped, so a thousand-entry `errors` array cannot turn
     * one exception into a thousand log segments. Drops are counted in two
     * distinct classes (phlix-anilist-041): malformed entries (non-array or
     * message-less) and MAX overflow, each named by its own tail — one
     * shared counter told an operator "2 more errors" identically for a
     * 2-entry shape problem and a 200-entry flood.
     *
     * @param array<mixed, mixed> $errors Raw decoded `errors` fragment
     *
     * @return string
     */
    private static function formatGraphQLErrors(array $errors): string
    {
        $messages = [];
        $malformed = 0;
        $overflow = 0;

        foreach ($errors as $error) {
            if (is_array($error) === false || isset($error['message']) === false) {
                $malformed++;
                continue;
            }

            if (count($messages) >= self::MAX_GRAPHQL_ERROR_MESSAGES) {
                $overflow++;
                continue;
            }

            /** @var mixed $raw */
            $raw = $error['message'];

            if (is_string($raw) === true) {
                $messages[] = HttpClient::safeErrorBodySnippet($raw);

                continue;
            }

            // json_encode() is string|false. A remote-controlled non-string
            // message that cannot be serialized (INF from a `1e999` literal,
            // for instance) used to implode toward empty prose while @return
            // string promised text; name the failure in the message instead
            // of hiding it. The encoded form has its control characters
            // escaped, and it still passes the scrub-and-cap like any other.
            $encoded = json_encode($raw);
            $messages[] = HttpClient::safeErrorBodySnippet(
                is_string($encoded) === true ? $encoded : '(unserializable)'
            );
        }

        if ($messages === []) {
            return 'AniList GraphQL error';
        }

        if ($overflow > 0) {
            $messages[] = '(+' . $overflow . ' more errors)';
        }

        if ($malformed > 0) {
            $messages[] = '(+' . $malformed . ' malformed errors dropped)';
        }

        return implode('; ', $messages);
    }

    /**
     * Format a present-but-not-array `errors` fragment into exception text.
     *
     * A scalar where the schema promises a list is still remote-controlled
     * prose (a "db down" string, a CDN page serialized oddly), so it enters
     * the message through the same scrub-and-cap as the structured arm —
     * every plugin catch site logs `$e->getMessage()`. The not-found flag
     * is never consulted from here: absence is only ever the documented
     * structured shape, so a malformed envelope fails closed as a fault
     * and the callers' memo cannot cache it (ANL-009). Non-strings render
     * in their encoded form and an unserializable one is named instead of
     * vanishing, mirroring {@see self::formatGraphQLErrors()}'s discipline.
     *
     * @param mixed $errors Raw decoded `errors` fragment (non-array)
     *
     * @return string
     */
    private static function formatMalformedGraphQLErrors(mixed $errors): string
    {
        $prefix = 'AniList GraphQL error (malformed errors envelope): ';

        if (is_string($errors) === true) {
            return $prefix . HttpClient::safeErrorBodySnippet($errors);
        }

        $encoded = json_encode($errors);

        return $prefix . HttpClient::safeErrorBodySnippet(
            is_string($encoded) === true ? $encoded : '(unserializable)'
        );
    }

    /**
     * Read one `Page.<field>` list projection off a decoded envelope.
     *
     * json_decode hands back mixed. The four list readers used to carry a
     * decorative `@var array<array<string, mixed>>` promise over a raw
     * nested offset read — a shape claim nothing checked, with matching
     * phpstan offset suppressions in the baseline. This reader NARROWS:
     * a missing or non-object Page, a non-list field, or junk rows answer
     * as the empty/filtered list the docblock actually guarantees, and the
     * suppressions retired with the annotation (register PG-167).
     *
     * @param array<string, mixed> $data  Decoded `data` envelope
     * @param string               $field The Page child list ('media' or 'mediaList')
     *
     * @return list<array<array-key, mixed>>
     */
    private static function readPageList(array $data, string $field): array
    {
        $page = $data['Page'] ?? null;
        if (is_array($page) === false) {
            return [];
        }

        $rows = $page[$field] ?? null;
        if (is_array($rows) === false) {
            return [];
        }

        $entries = [];
        foreach ($rows as $row) {
            if (is_array($row) === true) {
                $entries[] = $row;
            }
        }

        return $entries;
    }

    /**
     * Read the `Media` object projection off a decoded envelope.
     *
     * Same posture as {@see self::readPageList()} for the single-object
     * twin: narrow with is_array instead of annotating an unchecked mixed
     * read. A junk fragment is absence (null), not a type error downstream.
     *
     * @param array<string, mixed> $data Decoded `data` envelope
     *
     * @return array<array-key, mixed>|null
     */
    private static function readMedia(array $data): ?array
    {
        $media = $data['Media'] ?? null;

        return is_array($media) === true ? $media : null;
    }

    /**
     * Read one mutation payload object (`SaveMediaListEntry`,
     * `ToggleFavourite`) off a decoded envelope.
     *
     * The three mutation methods used to return `$data[<field>] ?? []`
     * under a decorative `@var array<string, mixed>` — a shape promise over
     * a mixed json_decode read that nothing checked, so a non-null scalar
     * under the key escaped the declared array return as a TypeError at the
     * caller. Same posture as {@see self::readMedia()}: NARROW instead of
     * annotate. A missing or non-object fragment answers as the empty
     * payload (the pre-existing `?? []` absence semantics), and only
     * string-keyed members survive, so the array<string, mixed> return is
     * earned, not asserted (law source: phpstan.baseline.neon header —
     * narrowing, not annotation).
     *
     * @param array<string, mixed> $data  Decoded `data` envelope
     * @param string               $field The mutation root field
     *
     * @return array<string, mixed>
     */
    private static function readMutationPayload(array $data, string $field): array
    {
        $payload = $data[$field] ?? null;
        if (is_array($payload) === false) {
            return [];
        }

        $object = [];
        foreach ($payload as $key => $value) {
            if (is_string($key) === true) {
                $object[$key] = $value;
            }
        }

        return $object;
    }

    /**
     * Search for anime by title.
     *
     * Retained as public client API (no current consumers). Re-audited
     * 2026-12-01 for phlix-anilist-058: this wrapper has zero call sites
     * inside the plugin's own internals, and none were found in the host's
     * PHP or any sibling plugin. It is kept as public API surface on
     * purpose — documented contract, not unnoticed internal dead code
     * (adopted for S-anilist-022: request shape and error mapping are
     * pinned in tests/Unit/AniListPublicSurfaceContractTest.php).
     *
     * @param string $search Search query
     * @param int $page Page number (1-indexed; values below 1 clamp to 1)
     * @param int $perPage Results per page (clamped to 1-50; values below 1 clamp to 1)
     *
     * @return list<array<array-key, mixed>> List of anime entries
     *
     * @throws AniListApiException
     */
    public function searchAnime(string $search, int $page = 1, int $perPage = 25): array
    {
        $selection = self::MEDIA_FIELDS;
        $query = <<<GRAPHQL
        query SearchAnime(\$search: String, \$page: Int, \$perPage: Int) {
            Page(page: \$page, perPage: \$perPage) {
                media(search: \$search, type: ANIME) {
        {$selection}
                }
            }
        }
        GRAPHQL;

        $data = $this->execute($query, [
            'search' => $search,
            'page' => max(1, $page),
            'perPage' => max(1, min($perPage, 50)),
        ]);

        return self::readPageList($data, 'media');
    }

    /**
     * Search for manga by title.
     *
     * Retained as public client API (no current consumers). Re-audited
     * 2026-12-01 for phlix-anilist-058: this wrapper has zero call sites
     * inside the plugin's own internals, and none were found in the host's
     * PHP or any sibling plugin. It is kept as public API surface on
     * purpose — documented contract, not unnoticed internal dead code
     * (adopted for S-anilist-022: request shape and error mapping are
     * pinned in tests/Unit/AniListPublicSurfaceContractTest.php).
     *
     * @param string $search Search query
     * @param int $page Page number (1-indexed; values below 1 clamp to 1)
     * @param int $perPage Results per page (clamped to 1-50; values below 1 clamp to 1)
     *
     * @return list<array<array-key, mixed>> List of manga entries
     *
     * @throws AniListApiException
     */
    public function searchManga(string $search, int $page = 1, int $perPage = 25): array
    {
        $selection = self::MEDIA_FIELDS;
        $query = <<<GRAPHQL
        query SearchManga(\$search: String, \$page: Int, \$perPage: Int) {
            Page(page: \$page, perPage: \$perPage) {
                media(search: \$search, type: MANGA) {
        {$selection}
                }
            }
        }
        GRAPHQL;

        $data = $this->execute($query, [
            'search' => $search,
            'page' => max(1, $page),
            'perPage' => max(1, min($perPage, 50)),
        ]);

        return self::readPageList($data, 'media');
    }

    /**
     * Look up a media entry by AniList ID.
     *
     * Retained as public client API (no current consumers). Re-audited
     * 2026-12-01 for phlix-anilist-058: this wrapper has zero call sites
     * inside the plugin's own internals, and none were found in the host's
     * PHP or any sibling plugin. It is kept as public API surface on
     * purpose — documented contract, not unnoticed internal dead code
     * (adopted for S-anilist-022: request shape and error mapping are
     * pinned in tests/Unit/AniListPublicSurfaceContractTest.php).
     *
     * A not-found answer — the GraphQL "Not found" error or an HTTP 404 from
     * the transport — is the documented `null` outcome, not an exception;
     * every other API failure still throws.
     *
     * @param int $id AniList media ID
     *
     * @return array<array-key, mixed>|null Media entry, or null when no such entry exists
     *
     * @throws AniListApiException On any non-not-found API failure
     */
    public function getMediaById(int $id): ?array
    {
        $selection = self::MEDIA_FIELDS;
        $query = <<<GRAPHQL
        query GetMedia(\$id: Int) {
            Media(id: \$id) {
        {$selection}
            }
        }
        GRAPHQL;

        try {
            $data = $this->execute($query, ['id' => $id]);
        } catch (AniListApiException $e) {
            if ($e->isNotFound() === false) {
                throw $e;
            }

            $this->logger->debug('AniList: media not found', ['anilist_id' => $id]);

            return null;
        }

        return self::readMedia($data);
    }

    /**
     * Look up a media entry by MyAnimeList ID (idMal).
     *
     * A not-found answer — the GraphQL "Not found" error or an HTTP 404 from
     * the transport — is the documented `null` outcome, not an exception;
     * every other API failure still throws.
     *
     * @param int $malId MyAnimeList ID
     *
     * @return array<array-key, mixed>|null Media entry, or null when no such entry exists
     *
     * @throws AniListApiException On any non-not-found API failure
     */
    public function getMediaByMalId(int $malId): ?array
    {
        $selection = self::MEDIA_FIELDS;
        $query = <<<GRAPHQL
        query GetMediaByMalId(\$idMal: Int) {
            Media(idMal: \$idMal) {
        {$selection}
            }
        }
        GRAPHQL;

        try {
            $data = $this->execute($query, ['idMal' => $malId]);
        } catch (AniListApiException $e) {
            if ($e->isNotFound() === false) {
                throw $e;
            }

            $this->logger->debug('AniList: media not found for MyAnimeList id', ['mal_id' => $malId]);

            return null;
        }

        return self::readMedia($data);
    }

    /**
     * A page of Media entries for MyAnimeList ids in ONE request
     * (phlix-anilist-017).
     *
     * The per-item chain spent one GraphQL round trip per queued title —
     * at the budget floor a full backlog crawled; AniList's `idMal_in`
     * filter collapses a page of ids into a single dial. Absence is an
     * answer, not an error: an id the result map does not carry was not
     * found upstream.
     *
     * The deliberate difference from {@see self::getMediaByMalId()}: a
     * FAILED page throws as-is rather than translating into an empty map.
     * The single lookup can prove "Not found" for its one id; a thrown
     * batch request proves nothing about any id in it, and laundering that
     * into per-id absence would fabricate not-founds the upstream never
     * answered (ANL-009). The caller keeps those items queued for a real
     * retry.
     *
     * The batched selection's upstream complexity cost and alias behaviour
     * are accepted against the live AniList endpoint; this suite pins the
     * dispatched documents and the result-map contract offline.
     *
     * @param array<array-key, mixed> $malIds MyAnimeList ids; every member
     *                                        must be an int
     *
     * @return array<int, array<array-key, mixed>> Media entries keyed by
     *                                             their idMal; ids absent
     *                                             from the answer are
     *                                             absent from the map
     *
     * @throws \InvalidArgumentException If any member is not an int, or the
     *                                   distinct ids exceed one page
     *                                   ({@see self::MAX_BATCH_IDS})
     * @throws AniListApiException On ANY failed request — transport, auth,
     *                             rate, or a GraphQL error envelope. Never
     *                             caught and translated to absence here.
     */
    public function getMediaByMalIds(array $malIds): array
    {
        $ids = self::admitBatchIds($malIds);

        if ($ids === []) {
            return [];
        }

        $selection = self::MEDIA_FIELDS;
        $query = <<<GRAPHQL
        query GetMediaByMalIds(\$ids: [Int], \$perPage: Int) {
            Page(perPage: \$perPage) {
                media(idMal_in: \$ids) {
        {$selection}
                }
            }
        }
        GRAPHQL;

        $data = $this->execute($query, ['ids' => $ids, 'perPage' => count($ids)]);

        return self::keyPageList($data, 'media', 'idMal');
    }

    /**
     * A page of Media entries for AniList ids in ONE request — the
     * id_in twin of {@see self::getMediaByMalIds()}, carrying its admission,
     * absence-is-a-key, and failed-request-throws laws unchanged.
     *
     * Adopted for S-anilist-022: request shape and error mapping are pinned
     * in tests/Unit/AniListPublicSurfaceContractTest.php.
     *
     * @param array<array-key, mixed> $ids AniList media ids; every member
     *                                     must be an int
     *
     * @return array<int, array<array-key, mixed>> Media entries keyed by
     *                                             their id
     *
     * @throws \InvalidArgumentException If any member is not an int, or the
     *                                   distinct ids exceed one page
     * @throws AniListApiException On ANY failed request
     */
    public function getMediaByIds(array $ids): array
    {
        $admitted = self::admitBatchIds($ids);

        if ($admitted === []) {
            return [];
        }

        $selection = self::MEDIA_FIELDS;
        $query = <<<GRAPHQL
        query GetMediaByIds(\$ids: [Int], \$perPage: Int) {
            Page(perPage: \$perPage) {
                media(id_in: \$ids) {
        {$selection}
                }
            }
        }
        GRAPHQL;

        $data = $this->execute($query, ['ids' => $admitted, 'perPage' => count($admitted)]);

        return self::keyPageList($data, 'media', 'id');
    }

    /**
     * Admit a batch id list: every member must be an int, duplicates
     * collapse (first-seen order kept), and the distinct ids must fit one
     * page.
     *
     * @param array<array-key, mixed> $ids
     *
     * @return list<int>
     *
     * @throws \InvalidArgumentException
     */
    private static function admitBatchIds(array $ids): array
    {
        $seen = [];

        foreach ($ids as $id) {
            if (is_int($id) === false) {
                throw new \InvalidArgumentException('AniList: batch media ids must all be integers');
            }

            $seen[$id] = true;
        }

        if (count($seen) > self::MAX_BATCH_IDS) {
            throw new \InvalidArgumentException(
                'AniList: batch media ids exceed the ' . self::MAX_BATCH_IDS . '-id page size'
            );
        }

        return array_keys($seen);
    }

    /**
     * Key one Page-list answer by an int field, entry by entry.
     *
     * An entry whose key field is missing or non-int is skipped — a junk
     * row answers nothing about any id, the same posture
     * {@see self::readPageList()} takes toward junk rows.
     *
     * @param array<string, mixed> $data      Decoded `data` envelope
     * @param string               $listField Page field carrying the rows ('media')
     * @param string               $keyField  Entry field to key by ('idMal', 'id')
     *
     * @return array<int, array<array-key, mixed>>
     */
    private static function keyPageList(array $data, string $listField, string $keyField): array
    {
        $keyed = [];

        foreach (self::readPageList($data, $listField) as $entry) {
            $key = $entry[$keyField] ?? null;

            if (is_int($key) === false) {
                continue;
            }

            $keyed[$key] = $entry;
        }

        return $keyed;
    }

    /**
     * The account the bearer token actually owns, or null when the upstream
     * answers no viewer at all.
     *
     * This is the only trustworthy answer to "who does this token belong
     * to?". Every list read follows the admin-typed `userName` argument
     * (any token can read any public list) while every SaveMediaListEntry
     * write follows the token owner — a typo'd or foreign username used to
     * pull a stranger's list into the local library while progress landed
     * on the real account unnoticed (phlix-anilist-022).
     * {@see AniListPlugin::usernameMatchesTokenAccount()} asks this method
     * once per client generation and refuses the sync when the answers
     * disagree.
     *
     * The selection is pinned against a recorded live introspection —
     * tests/Fixtures/anilist-viewer-schema.json — which shows the root
     * field `Viewer` returns the (nullable) User OBJECT and that User.id
     * is Int! and User.name String!. The projection still narrows with
     * is_array like every other reader in this class: `Viewer: null` is
     * upstream's honest answer for an unauthenticated token, and a
     * non-array answer under any other shape is treated as no answer
     * rather than laundered into a match.
     *
     * @return array<array-key, mixed>|null Viewer fragment with at least the
     *                                       selected `id`/`name` members as
     *                                       upstream typed them, or null
     *                                       when unauthenticated/absent
     *
     * @throws AniListApiException Transport/API failure (the guard refuses
     *                             on this rather than proceeding unchecked)
     */
    public function viewer(): ?array
    {
        $query = <<<'GRAPHQL'
        query Viewer {
            Viewer {
                id
                name
            }
        }
        GRAPHQL;

        $data = $this->execute($query);

        /** @var mixed $viewer */
        $viewer = $data['Viewer'] ?? null;

        return is_array($viewer) === true ? $viewer : null;
    }

    /**
     * The authorized viewer's saved progress for a media entry, if any.
     *
     * AniList scopes `Media.mediaListEntry` to the token's owner (verified
     * against the live schema by introspection: Media.mediaListEntry →
     * MediaList.progress: Int), so this answers "how far has THIS user
     * watched" — the value the monotonic write guard in
     * {@see AniListPlugin::syncProgressToAniList()} compares against.
     *
     * @param int $mediaId AniList media ID
     *
     * @return int|null Current progress, or null when there is no entry or the
     *                  answer is malformed (a missing entry and junk shape are
     *                  both "nothing to compare against")
     *
     * @throws AniListApiException Transport/API failure (caller fail-safes)
     */
    public function getMediaListProgress(int $mediaId): ?int
    {
        $query = <<<'GRAPHQL'
        query GetMediaListProgress($id: Int) {
            Media(id: $id) {
                mediaListEntry {
                    progress
                }
            }
        }
        GRAPHQL;

        $data = $this->execute($query, ['id' => $mediaId]);

        /** @var mixed $media */
        $media = $data['Media'] ?? null;
        if (is_array($media) === false) {
            return null;
        }

        /** @var mixed $entry */
        $entry = $media['mediaListEntry'] ?? null;
        if (is_array($entry) === false) {
            return null;
        }

        $progress = $entry['progress'] ?? null;

        return is_int($progress) === true ? $progress : null;
    }

    /**
     * Get a user's anime list with status filtering.
     *
     * The one page fetched per call is sorted by MEDIA_ID: the watchlist walk
     * in {@see AniListPlugin::syncStatusList()} stitches pages together, and
     * page boundaries are only sound under a fixed order.
     *
     * The selection carries only what that walk consumes (ANL-15 law,
     * phlix-anilist-013): media.id + media.idMal for the row mapping, and
     * score, progress and the owner's scoreFormat for the watchlist write.
     * Entry id, status, repeat, notes, startedAt/completedAt and a
     * twelve-field media sub-projection rode every page unread — pruned,
     * exactly as tags/externalLinks were on the media selection. A field
     * joins this list in the same change that teaches a consumer to read it.
     *
     * @param string $username AniList username; "" dispatches unqueried (the
     *                         "no username" arm) and any value the settings
     *                         boundary would not store verbatim is refused
     * @param string|null $status Filter by status (CURRENT, COMPLETED, PLANNING, PAUSED, DROPPED)
     * @param int $page Page number (values below 1 clamp to 1)
     * @param int $perPage Items per page (clamped to 1-50; values below 1 clamp to 1)
     * @param int|null $updatedAtGe Walk watermark in unix seconds: when at
     *                              least 1 the page asks for entries touched
     *                              at or after it (updated_at_ge), turning a
     *                              delta walk into changed-entries-only
     *                              traffic; null or below 1 keeps the
     *                              full-list wire byte-identical. Filter
     *                              presence is offline fixture-pinned — the
     *                              live updatedAt semantics need a real
     *                              endpoint to confirm (phlix-anilist-019).
     *
     * @return list<array<array-key, mixed>> User's media list entries
     *
     * @throws AniListApiException
     * @throws \InvalidArgumentException When the username is neither "" nor settings-well-formed
     */
    public function getUserAnimeList(
        string $username,
        ?string $status = null,
        int $page = 1,
        int $perPage = 50,
        ?int $updatedAtGe = null
    ): array {
        self::assertUsableUsername($username);

        $variables = [
            'userName' => $username,
            'page' => max(1, $page),
            'perPage' => max(1, min($perPage, 50)),
        ];

        $typeFilter = 'type: ANIME';
        if ($status !== null) {
            $variables['status'] = $status;
            $typeFilter = 'type: ANIME, status: $status';
        }

        $deltaDecl = '';
        $deltaFilter = '';
        if ($updatedAtGe !== null && $updatedAtGe >= 1) {
            $variables['updatedAt'] = $updatedAtGe;
            $deltaDecl = ', $updatedAt: Int';
            $deltaFilter = ', updated_at_ge: $updatedAt';
        }

        $query = <<<GRAPHQL
        query GetUserAnimeList(\$userName: String, \$status: MediaListStatus, \$page: Int, \$perPage: Int{$deltaDecl}) {
            Page(page: \$page, perPage: \$perPage) {
                mediaList(userName: \$userName, {$typeFilter}{$deltaFilter}, sort: [MEDIA_ID]) {
                    score
                    progress
                    user { mediaListOptions { scoreFormat } }
                    media {
                        id
                        idMal
                    }
                }
            }
        }
        GRAPHQL;

        $data = $this->execute($query, $variables);

        return self::readPageList($data, 'mediaList');
    }

    /**
     * Get a user's manga list with status filtering.
     *
     * Retained as public client API (no current consumers). Re-audited
     * 2026-12-01 for phlix-anilist-058: this wrapper has zero call sites
     * inside the plugin's own internals, and none were found in the host's
     * PHP or any sibling plugin. It is kept as public API surface on
     * purpose — documented contract, not unnoticed internal dead code
     * (adopted for S-anilist-022: request shape and error mapping are
     * pinned in tests/Unit/AniListPublicSurfaceContractTest.php).
     *
     * The one page fetched per call is sorted by MEDIA_ID, mirroring
     * {@see self::getUserAnimeList()}: a host consumer that stitches pages
     * of this list inherits the same fixed-order requirement, and paging
     * without it silently duplicates or drops entries.
     *
     * The selection mirrors the anime twin's pruned shape (ANL-15 law,
     * phlix-anilist-013): entry id/status, progressVolumes, repeat, notes,
     * startedAt/completedAt and the twelve-field media sub-projection were
     * requested on every page with no reader on either side of the seam.
     *
     * @param string $username AniList username; "" dispatches unqueried (the
     *                         "no username" arm) and any value the settings
     *                         boundary would not store verbatim is refused
     * @param string|null $status Filter by status (CURRENT, COMPLETED, PLANNING, PAUSED, DROPPED)
     * @param int $page Page number (values below 1 clamp to 1)
     * @param int $perPage Items per page (clamped to 1-50; values below 1 clamp to 1)
     *
     * @return list<array<array-key, mixed>> User's media list entries
     *
     * @throws AniListApiException
     * @throws \InvalidArgumentException When the username is neither "" nor settings-well-formed
     */
    public function getUserMangaList(string $username, ?string $status = null, int $page = 1, int $perPage = 50): array
    {
        self::assertUsableUsername($username);

        $variables = [
            'userName' => $username,
            'page' => max(1, $page),
            'perPage' => max(1, min($perPage, 50)),
        ];

        $typeFilter = 'type: MANGA';
        if ($status !== null) {
            $variables['status'] = $status;
            $typeFilter = 'type: MANGA, status: $status';
        }

        $query = <<<GRAPHQL
        query GetUserMangaList(\$userName: String, \$status: MediaListStatus, \$page: Int, \$perPage: Int) {
            Page(page: \$page, perPage: \$perPage) {
                mediaList(userName: \$userName, {$typeFilter}, sort: [MEDIA_ID]) {
                    score
                    progress
                    user { mediaListOptions { scoreFormat } }
                    media {
                        id
                        idMal
                    }
                }
            }
        }
        GRAPHQL;

        $data = $this->execute($query, $variables);

        return self::readPageList($data, 'mediaList');
    }

    /**
     * Save (upsert) an anime episode progress entry.
     *
     * The progress floor is enforced HERE, on the wire (phlix-anilist-055):
     * SaveMediaListEntry overwrites `progress` with whatever it receives, and
     * 0 or negative values clobber the viewer's real progress. Values below
     * 1 clamp to 1 (the {@see self::getUserAnimeList()} page-clamp idiom), so
     * no caller — internal ladder or retained public consumer — can post a
     * progress the remote should never persist.
     *
     * @param int $mediaId AniList media ID
     * @param int $episode Episode number watched (values below 1 clamp to 1)
     * @param int|null $score Optional score (0-100)
     * @param string|null $status Optional status override
     *
     * @return array<string, mixed> Saved entry
     *
     * @throws AniListApiException
     */
    public function saveEpisodeProgress(int $mediaId, int $episode, ?int $score = null, ?string $status = null): array
    {
        $mutation = <<<'GRAPHQL'
        mutation SaveEpisodeProgress($mediaId: Int, $episode: Int, $score: Int, $status: MediaListStatus) {
            SaveMediaListEntry(mediaId: $mediaId, progress: $episode, score: $score, status: $status) {
                id
                mediaId
                status
                score
                progress
            }
        }
        GRAPHQL;

        $variables = [
            'mediaId' => $mediaId,
            'episode' => max(1, $episode),
        ];

        if ($score !== null) {
            $variables['score'] = $score;
        }

        if ($status !== null) {
            $variables['status'] = $status;
        }

        $data = $this->execute($mutation, $variables);

        return self::readMutationPayload($data, 'SaveMediaListEntry');
    }

    /**
     * Toggle the viewer's favourite flag for one anime or manga.
     *
     * Re-derived against the live AniList schema (recorded at
     * tests/Fixtures/anilist-toggle-favourite-schema.json, law source
     * phlix-anilist-005): upstream ToggleFavourite takes animeId/mangaId
     * (plus characterId/staffId/studioId) — there is no mediaId argument —
     * and answers a Favourites object whose anime/manga fields are
     * MediaConnection selections, so the superseded `{ media { id } }`
     * projection resolved against nothing. The media type is therefore an
     * explicit parameter: routing the same integer to the wrong id argument
     * targets a different entity.
     *
     * Toggle semantics, not set semantics: upstream has no SaveFavourites
     * mutation to rewrite the lists, so "remove" means calling again with
     * the same ids. The superseded setFavorite(int, bool) promised
     * directional control while BOTH of its branches issued the identical
     * mutation, so the bool was inert and "remove" could actually ADD; the
     * honest surface drops the lie.
     *
     * Retained as public client API (no current consumers). Re-audited
     * 2026-12-01 for phlix-anilist-058: this wrapper has zero call sites
     * inside the plugin's own internals, and none were found in the host's
     * PHP or any sibling plugin. It is kept as public API surface on
     * purpose — documented contract, not unnoticed internal dead code.
     *
     * @param int    $mediaId   AniList media ID
     * @param string $mediaType 'ANIME' or 'MANGA' (the upstream Media.type values)
     *
     * @return array<string, mixed> Viewer's favourite anime/manga connections
     *                               after the toggle (MediaConnection objects:
     *                               `nodes { id }` membership + `pageInfo { total }`)
     *
     * @throws AniListApiException
     * @throws \InvalidArgumentException When $mediaType is neither 'ANIME' nor 'MANGA'
     */
    public function toggleFavorite(int $mediaId, string $mediaType): array
    {
        $argument = match ($mediaType) {
            'ANIME' => 'animeId',
            'MANGA' => 'mangaId',
            default => throw new \InvalidArgumentException(
                // Caller-supplied text is untrusted input on the way into a
                // log line: it rides the shared scrub-and-cap so control
                // bytes never reach the log stream (anilist-039).
                'toggleFavorite() routes the media id to animeId or mangaId; '
                . '$mediaType must be ANIME or MANGA, got: '
                . HttpClient::safeErrorBodySnippet($mediaType)
            ),
        };

        $mutation = <<<'GRAPHQL'
        mutation ToggleFavorite($animeId: Int, $mangaId: Int) {
            ToggleFavourite(animeId: $animeId, mangaId: $mangaId) {
                anime {
                    nodes {
                        id
                    }
                    pageInfo {
                        total
                    }
                }
                manga {
                    nodes {
                        id
                    }
                    pageInfo {
                        total
                    }
                }
            }
        }
        GRAPHQL;

        $data = $this->execute($mutation, [$argument => $mediaId]);

        return self::readMutationPayload($data, 'ToggleFavourite');
    }

    /**
     * Update the overall status for a media entry.
     *
     * Retained as public client API (no current consumers). Re-audited
     * 2026-12-01 for phlix-anilist-058: this wrapper has zero call sites
     * inside the plugin's own internals, and none were found in the host's
     * PHP or any sibling plugin. It is kept as public API surface on
     * purpose — documented contract, not unnoticed internal dead code.
     *
     * @param int $mediaId AniList media ID
     * @param string $status New status (CURRENT, COMPLETED, PLANNING, PAUSED, DROPPED)
     * @param int|null $score Optional score (0-100)
     * @param int|null $progress Optional episode/chapter progress
     *
     * @return array<string, mixed> Updated entry
     *
     * @throws AniListApiException
     */
    public function updateStatus(int $mediaId, string $status, ?int $score = null, ?int $progress = null): array
    {
        $mutation = <<<'GRAPHQL'
        mutation UpdateStatus($mediaId: Int, $status: MediaListStatus, $score: Int, $progress: Int) {
            SaveMediaListEntry(mediaId: $mediaId, status: $status, score: $score, progress: $progress) {
                id
                mediaId
                status
                score
                progress
            }
        }
        GRAPHQL;

        $variables = [
            'mediaId' => $mediaId,
            'status' => $status,
        ];

        if ($score !== null) {
            $variables['score'] = $score;
        }

        if ($progress !== null) {
            $variables['progress'] = $progress;
        }

        $data = $this->execute($mutation, $variables);

        return self::readMutationPayload($data, 'SaveMediaListEntry');
    }
}
