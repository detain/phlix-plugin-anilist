<?php

/**
 * AniList API Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListApi;
use Phlix\Plugins\Metadata\AniList\AniListApiException;
use Phlix\Plugins\Metadata\AniList\AniListSettings;
use Phlix\Plugins\Metadata\AniList\HttpClientInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AniListApiTest extends TestCase
{
    private const ACCESS_TOKEN = 'test-access-token';

    public function testSearchAnimeReturnsResults(): void
    {
        $expectedMedia = [
            [
                'id' => 1,
                'title' => ['romaji' => 'Cowboy Bebop', 'english' => 'Cowboy Bebop'],
                'type' => 'ANIME',
                'format' => 'TV',
                'episodes' => 26,
                'averageScore' => 85,
            ],
        ];

        $http = new MockHttpClient([
            ['data' => ['Page' => ['media' => $expectedMedia]]]],
        );
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->searchAnime('Cowboy Bebop');

        $this->assertCount(1, $result);
        $this->assertSame(1, $result[0]['id']);
        $this->assertSame('Cowboy Bebop', $result[0]['title']['romaji']);
    }

    public function testSearchAnimeIncludesAuthHeader(): void
    {
        $http = new MockHttpClient([['data' => ['Page' => ['media' => []]]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $api->searchAnime('Test');

        $this->assertSame('Bearer test-access-token', $http->lastHeaders['Authorization'] ?? null);
    }

    public function testSearchAnimeWithoutTokenSucceeds(): void
    {
        $http = new MockHttpClient([['data' => ['Page' => ['media' => []]]]]);
        $api = new AniListApi($http, '', new NullLogger());

        $api->searchAnime('Test');

        $this->assertArrayNotHasKey('Authorization', $http->lastHeaders);
    }

    public function testSearchMangaReturnsResults(): void
    {
        $expectedMedia = [
            [
                'id' => 2,
                'title' => ['romaji' => 'Berserk', 'english' => 'Berserk'],
                'type' => 'MANGA',
                'format' => 'MANGA',
                'chapters' => 370,
                'averageScore' => 90,
            ],
        ];

        $http = new MockHttpClient([
            ['data' => ['Page' => ['media' => $expectedMedia]]]],
        );
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->searchManga('Berserk');

        $this->assertCount(1, $result);
        $this->assertSame(2, $result[0]['id']);
        $this->assertSame(370, $result[0]['chapters']);
    }

    public function testGetMediaByIdReturnsEntry(): void
    {
        $expectedEntry = [
            'id' => 1,
            'title' => ['romaji' => 'Cowboy Bebop'],
            'type' => 'ANIME',
            'episodes' => 26,
        ];

        $http = new MockHttpClient([
            ['data' => ['Media' => $expectedEntry]]],
        );
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->getMediaById(1);

        $this->assertNotNull($result);
        $this->assertSame(1, $result['id']);
        $this->assertSame('Cowboy Bebop', $result['title']['romaji']);
    }

    public function testGetMediaByIdReturnsNullWhenNotFound(): void
    {
        $http = new MockHttpClient([['data' => ['Media' => null]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->getMediaById(999999);

        $this->assertNull($result);
    }

    public function testGetMediaByMalIdReturnsEntry(): void
    {
        $expectedEntry = [
            'id' => 1,
            'idMal' => 1,
            'title' => ['romaji' => 'Cowboy Bebop'],
            'type' => 'ANIME',
        ];

        $http = new MockHttpClient([
            ['data' => ['Media' => $expectedEntry]]],
        );
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->getMediaByMalId(1);

        $this->assertNotNull($result);
        $this->assertSame(1, $result['idMal']);
    }

    public function testGetUserAnimeListReturnsEntries(): void
    {
        $expectedList = [
            [
                'id' => 1,
                'status' => 'CURRENT',
                'score' => 85,
                'progress' => 5,
                'media' => [
                    'id' => 1,
                    'idMal' => 1,
                    'title' => ['romaji' => 'Cowboy Bebop'],
                    'type' => 'ANIME',
                ],
            ],
        ];

        $http = new MockHttpClient([
            ['data' => ['Page' => ['mediaList' => $expectedList]]]],
        );
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->getUserAnimeList('testuser', 'CURRENT');

        $this->assertCount(1, $result);
        $this->assertSame('CURRENT', $result[0]['status']);
        $this->assertSame(5, $result[0]['progress']);
    }

    public function testSaveEpisodeProgress(): void
    {
        $expectedResponse = [
            'id' => 1,
            'mediaId' => 1,
            'status' => 'CURRENT',
            'score' => 0,
            'progress' => 5,
        ];

        $http = new MockHttpClient([
            ['data' => ['SaveMediaListEntry' => $expectedResponse]]],
        );
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->saveEpisodeProgress(1, 5);

        $this->assertSame(5, $result['progress']);
        $this->assertSame('CURRENT', $result['status']);
    }

    public function testGraphQLErrorsThrowException(): void
    {
        $http = new MockHttpClient([[
            'errors' => [
                ['message' => 'Variable "$id" of required type "Int!" was not provided'],
            ],
        ]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $this->expectException(AniListApiException::class);
        $api->getMediaById(1);
    }

    public function testQuerySendsCorrectHeaders(): void
    {
        $http = new MockHttpClient([['data' => ['Page' => ['media' => []]]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $api->searchAnime('Test');

        $this->assertSame('application/json', $http->lastHeaders['Content-Type'] ?? null);
        $this->assertSame('application/json', $http->lastHeaders['Accept'] ?? null);
        $this->assertSame('Bearer test-access-token', $http->lastHeaders['Authorization'] ?? null);
    }

    public function testGetUserMangaListReturnsEntries(): void
    {
        $expectedList = [
            [
                'id' => 1,
                'status' => 'COMPLETED',
                'score' => 90,
                'progress' => 0,
                'progressVolumes' => 10,
                'media' => [
                    'id' => 2,
                    'idMal' => 2,
                    'title' => ['romaji' => 'Berserk'],
                    'type' => 'MANGA',
                ],
            ],
        ];

        $http = new MockHttpClient([
            ['data' => ['Page' => ['mediaList' => $expectedList]]]],
        );
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->getUserMangaList('testuser', 'COMPLETED');

        $this->assertCount(1, $result);
        $this->assertSame('COMPLETED', $result[0]['status']);
        $this->assertSame(10, $result[0]['progressVolumes']);
    }

    public function testGetUserMangaListWithoutStatusReturnsEntries(): void
    {
        $expectedList = [
            [
                'id' => 1,
                'status' => 'PLANNING',
                'media' => [
                    'id' => 2,
                    'idMal' => 2,
                    'title' => ['romaji' => 'One Piece'],
                    'type' => 'MANGA',
                ],
            ],
        ];

        $http = new MockHttpClient([
            ['data' => ['Page' => ['mediaList' => $expectedList]]]],
        );
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->getUserMangaList('testuser');

        $this->assertCount(1, $result);
        $this->assertSame('PLANNING', $result[0]['status']);
    }

    public function testToggleFavoriteIssuesTheToggleMutation(): void
    {
        $expectedResponse = [
            'ToggleFavourite' => [
                'media' => ['id' => 1],
            ],
        ];

        $http = new MockHttpClient([['data' => $expectedResponse]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->toggleFavorite(1);

        $this->assertSame(['media' => ['id' => 1]], $result);
        $this->assertSame(
            'mutation ToggleFavorite($mediaId: Int) { ToggleFavourite(mediaId: $mediaId) { media { id } } }',
            $http->lastData['query']
        );
        $this->assertFalse(
            method_exists($api, 'setFavorite'),
            'the superseded directional surface lied (both arms toggled) and must not return'
        );
    }

    public function testUpdateStatus(): void
    {
        $expectedResponse = [
            'SaveMediaListEntry' => [
                'id' => 1,
                'mediaId' => 1,
                'status' => 'COMPLETED',
                'score' => 85,
                'progress' => 12,
            ],
        ];

        $http = new MockHttpClient([['data' => $expectedResponse]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->updateStatus(1, 'COMPLETED', 85, 12);

        $this->assertSame('COMPLETED', $result['status']);
        $this->assertSame(85, $result['score']);
        $this->assertSame(12, $result['progress']);
    }

    public function testUpdateStatusWithOnlyRequiredParams(): void
    {
        $expectedResponse = [
            'SaveMediaListEntry' => [
                'id' => 1,
                'mediaId' => 1,
                'status' => 'CURRENT',
                'score' => 0,
                'progress' => 0,
            ],
        ];

        $http = new MockHttpClient([['data' => $expectedResponse]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->updateStatus(1, 'CURRENT');

        $this->assertSame('CURRENT', $result['status']);
    }

    public function testSaveEpisodeProgressWithOptionalScoreAndStatus(): void
    {
        $expectedResponse = [
            'SaveMediaListEntry' => [
                'id' => 1,
                'mediaId' => 1,
                'status' => 'COMPLETED',
                'score' => 90,
                'progress' => 12,
            ],
        ];

        $http = new MockHttpClient([['data' => $expectedResponse]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->saveEpisodeProgress(1, 12, 90, 'COMPLETED');

        $this->assertSame(12, $result['progress']);
        $this->assertSame(90, $result['score']);
        $this->assertSame('COMPLETED', $result['status']);

        // Verify the mutation includes the optional variables
        $this->assertSame(90, $http->lastData['variables']['score']);
        $this->assertSame('COMPLETED', $http->lastData['variables']['status']);
    }

    public function testAniListApiExceptionCanBeThrownAndCaught(): void
    {
        $http = new MockHttpClient([[
            'errors' => [
                ['message' => 'Test error message'],
            ],
        ]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $this->expectException(AniListApiException::class);
        $this->expectExceptionMessage('Test error message');

        $api->searchAnime('Test');
    }

    public function testFormatGraphQLErrorsHandlesMultipleErrors(): void
    {
        $http = new MockHttpClient([[
            'errors' => [
                ['message' => 'Error 1'],
                ['message' => 'Error 2'],
                ['message' => 'Error 3'],
            ],
        ]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $this->expectException(AniListApiException::class);
        $this->expectExceptionMessage('Error 1; Error 2; Error 3');

        $api->getMediaById(1);
    }

    public function testFormatGraphQLErrorsHandlesNonStringMessage(): void
    {
        $http = new MockHttpClient([[
            'errors' => [
                ['message' => 12345],
            ],
        ]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $this->expectException(AniListApiException::class);

        $api->getMediaById(1);
    }

    public function testFormatGraphQLErrorsNamesAnUnserializableMessage(): void
    {
        // json_encode() is string|false. A remote-controlled non-string
        // message that cannot be serialized (json_decode('1e999') yields
        // INF, which json_encode refuses) used to implode toward an EMPTY
        // message while @return string promised prose; the segment must say
        // so instead of vanishing.
        $http = new MockHttpClient([[
            'errors' => [
                ['message' => json_decode('1e999')],
            ],
        ]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $this->expectException(AniListApiException::class);
        $this->expectExceptionMessage('(unserializable)');

        $api->getMediaById(1);
    }

    /**
     * ANL-009: a PRESENT `errors` key is a fault whatever its shape. The old
     * `isset() && is_array()` gate let every fragment below fall through as a
     * quiet success: empty data, null from the lookup wrappers, and the drain
     * memo caching that null as DEFINITIVE absence — a transport fault
     * laundered into "no such entry". Mutation law: restore the `&& is_array`
     * arm and each case here answers null/[] again.
     *
     * @return array<string, array{mixed}>
     */
    public static function malformedErrorsEnvelopeProvider(): array
    {
        return [
            'scalar string' => ['db down'],
            'scalar integer' => [503],
            'scalar float' => [1.5],
            'scalar boolean' => [true],
            'INF float (unserializable)' => [json_decode('1e999')],
            'documented word as scalar' => ['Not found'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('malformedErrorsEnvelopeProvider')]
    public function testMalformedErrorsEnvelopeFailsClosed(mixed $errors): void
    {
        $http = new MockHttpClient([['errors' => $errors]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        try {
            $api->query('query { Media { id } }');
            $this->fail('a present errors key is a fault, never a silent success');
        } catch (AniListApiException $e) {
            $this->assertStringContainsString('malformed errors envelope', $e->getMessage());
            $this->assertFalse($e->isNotFound(), 'absence is classified only from the structured arm');
        }
    }

    public function testScalarNotFoundLookingEnvelopeNeverAnswersAsAbsence(): void
    {
        // The crown-jewel shape of the fail-open. The documented absence is
        // the LIST arm ([['message' => 'Not found']], pinned in
        // AniListW14L8Test); the bare scalar is not. Treated as success the
        // wrapper returned null, the plugin memoized it for the whole drain
        // cycle, and enrichment went silently quiet over a live fault.
        $http = new MockHttpClient([['errors' => 'Not found']]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        try {
            $api->getMediaByMalId(4242);
            $this->fail('a malformed envelope must throw, not answer null for the memo to cache');
        } catch (AniListApiException $e) {
            $this->assertFalse($e->isNotFound());
        }
    }

    public function testMalformedErrorsProseEntersTheMessageScrubbed(): void
    {
        // Remote-controlled even when scalar: the class law that scrubs and
        // caps structured messages covers this arm too, or a forged
        // newline/ANSI payload would reach every plugin log through
        // $e->getMessage() unsanitized.
        $http = new MockHttpClient([['errors' => "db down\n\x1b[31mforged"]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        try {
            $api->query('query { Media { id } }');
            $this->fail('expected the malformed envelope to throw');
        } catch (AniListApiException $e) {
            $message = $e->getMessage();
        }

        $this->assertStringNotContainsString("\n", $message);
        $this->assertStringNotContainsString("\x1b", $message);
        $this->assertStringContainsString('db down', $message, 'clean prose must survive the treatment');
        $this->assertStringContainsString('malformed errors envelope', $message);
    }

    public function testErrorsNullIsAbsenceOfErrorsNotAFault(): void
    {
        // isset() semantics kept honest: GraphQL envelopes commonly ride
        // "errors": null beside valid data — that is the conventional
        // no-errors shape, not a malformed one. Only a SET errors key faults.
        $http = new MockHttpClient([['errors' => null, 'data' => ['Media' => ['id' => 7]]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $entry = $api->getMediaById(7);

        $this->assertNotNull($entry);
        $this->assertSame(7, $entry['id']);
    }

    public function testUserMangaListQueryCarriesAStableSortForPaging(): void
    {
        // M-ANILIST-05 added sort: [MEDIA_ID] to the anime twin because
        // page-stitching is unsound without a fixed order; the public manga
        // twin inherits exactly the same reorder/truncation hazard for any
        // host consumer that pages it.
        $http = new MockHttpClient([['data' => ['Page' => ['mediaList' => []]]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $api->getUserMangaList('testuser');

        $query = (string) ($http->lastData['query'] ?? '');
        $this->assertStringContainsString('mediaList(userName: $userName', $query);
        $this->assertStringContainsString('sort: [MEDIA_ID]', $query);
    }

    /**
     * phlix-anilist-013 (ANL-15 law): type, meanScore and the five-level
     * nested relations projection were requested by every media-shaped
     * query yet read by nothing — buildMetadataFromEntry() stores no
     * relations/meanScore/type. They stay out until a consumer reads them.
     */
    public function testMediaSelectionCarriesNoDeadTypeMeanScoreOrRelations(): void
    {
        $selection = (string) (new \ReflectionClass(AniListApi::class))->getConstant('MEDIA_FIELDS');

        $this->assertDoesNotMatchRegularExpression(
            '/\b(type|meanScore|relations|relationType)\b/',
            $selection,
            'the shared Media selection must carry only what a consumer reads'
        );

        // Control: the fields the metadata builder does read stay selected.
        $this->assertStringContainsString('averageScore', $selection);
        $this->assertStringContainsString('popularity', $selection);
        $this->assertStringContainsString('favourites', $selection);

        // And the pruned names must not ride a dispatched query either.
        $http = new MockHttpClient([['data' => ['Media' => []]]]);
        (new AniListApi($http, self::ACCESS_TOKEN, new NullLogger()))->getMediaById(1);
        $query = (string) ($http->lastData['query'] ?? '');
        $this->assertDoesNotMatchRegularExpression('/\b(meanScore|relations|relationType)\b/', $query);
        $this->assertDoesNotMatchRegularExpression('/\btype\b/', $query);
        $this->assertStringContainsString('nextAiringEpisode { episode airingAt }', $query);
    }

    /**
     * phlix-anilist-013 (ANL-15 law): the watchlist list-queries requested
     * entry id/status/repeat/notes/startedAt/completedAt, the manga twin's
     * progressVolumes and a twelve-field media sub-projection of which the
     * walk (syncStatusList() -> updateWatchlistStatus()) consumes only
     * score, scoreFormat, progress and media id/idMal. The unread half is
     * pruned on both twins; these pins keep it pruned.
     */
    public function testUserListSelectionsCarryOnlyTheFieldsTheWalkConsumes(): void
    {
        /** @var array<string, \Closure(AniListApi): array> $twins */
        $twins = [
            'getUserAnimeList' => static fn (AniListApi $api): array => $api->getUserAnimeList('testuser'),
            'getUserMangaList' => static fn (AniListApi $api): array => $api->getUserMangaList('testuser'),
        ];

        foreach ($twins as $name => $call) {
            $http = new MockHttpClient([['data' => ['Page' => ['mediaList' => []]]]]);
            $call(new AniListApi($http, self::ACCESS_TOKEN, new NullLogger()));
            $query = (string) ($http->lastData['query'] ?? '');

            $this->assertDoesNotMatchRegularExpression(
                '/\b(repeat|notes|startedAt|completedAt|progressVolumes)\b/',
                $query,
                "$name must not request unread list-entry fields"
            );
            $this->assertStringNotContainsString(
                'title { romaji english native }',
                $query,
                "$name media sub-projection must stay pruned to the mapping keys"
            );

            // Control: exactly what the walk reads is still selected.
            $this->assertStringContainsString('score', $query, "$name must keep the score field");
            $this->assertStringContainsString('progress', $query, "$name must keep the progress field");
            $this->assertStringContainsString('user { mediaListOptions { scoreFormat } }', $query);
            $this->assertMatchesRegularExpression(
                '/media \{\s*id\s+idMal\s*\}/',
                $query,
                "$name media projection must carry exactly id + idMal"
            );
        }
    }

    /**
     * ANL-3: header-site bearer re-check. The client concatenates the token
     * into the Authorization header verbatim, so a value that bypassed
     * AniListSettings (direct construction) must be refused loudly before
     * anything is dispatched — mutation test: drop the constructor guard
     * and each of these reaches the header.
     *
     * @return array<string, array{string}>
     */
    public static function dirtyTokenProvider(): array
    {
        return [
            'CRLF header split' => ["tok\r\nX-Injected: 1"],
            'bare LF' => ["tok\nen"],
            'interior space' => ['tok en'],
            'leading space' => [' tok3n'],
            'trailing newline (no silent trim)' => ["tok3n\n"],
            'tab' => ["tok\ten"],
            'ANSI escape' => ["\x1b[31mtok3n"],
            'DEL' => ["tok\x7Fen"],
            'non-ASCII' => ["tok\u{00E9}n"],
            'bidi override' => ["tok\u{202E}en"],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('dirtyTokenProvider')]
    public function testConstructorRefusesTokenThatWouldCorruptTheAuthorizationHeader(string $token): void
    {
        $http = new MockHttpClient([['data' => ['Page' => ['media' => []]]]]);

        try {
            new AniListApi($http, $token, new NullLogger());
            $this->fail('A dirty bearer token must be refused at construction');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('printable ASCII', $e->getMessage());
            // The refusal must not echo the secret back into the message.
            $this->assertStringNotContainsString($token, $e->getMessage());
        }

        $this->assertSame('', $http->lastMethod, 'No request may be dispatched for a refused token');
    }

    public function testConstructorAcceptsTokenAtThePrintableAsciiBounds(): void
    {
        // \x21 ('!') and \x7E ('~') are the inclusive edges of the shared
        // AniListSettings pattern; the header site must accept exactly what
        // settings accepts, no narrower.
        $token = "!" . 'eyJ0eXAiOiJKV1Qi.abc-_/+=' . "~";
        $http = new MockHttpClient([['data' => ['Page' => ['media' => []]]]]);
        $api = new AniListApi($http, $token, new NullLogger());

        $api->searchAnime('Test');

        $this->assertSame('Bearer ' . $token, $http->lastHeaders['Authorization'] ?? null);
    }

    public function testHeaderSiteAndSettingsShareOnePredicate(): void
    {
        // SSOT pin: the header site consults AniListSettings' predicate
        // rather than carrying a private copy of the pattern.
        $source = (string) file_get_contents(__DIR__ . '/../../src/AniListApi.php');

        $this->assertStringContainsString('AniListSettings::isWellFormedToken(', $source);
        $this->assertDoesNotMatchRegularExpression('/\\\\x21-\\\\x7E/', $source);
        $this->assertFalse(AniListSettings::isWellFormedToken(''));
        $this->assertFalse(AniListSettings::isWellFormedToken("a\r\nb"));
        $this->assertTrue(AniListSettings::isWellFormedToken('abc.DEF-123'));
    }

    /**
     * phlix-anilist-037: the public entry points clamped perPage at the top
     * only — `min($perPage, 50)` — so 0 or negative values rode straight
     * into the GraphQL variables (upstream schema error at best, and the
     * page counter was entirely unguarded). These are public API methods:
     * the author's own parse-boundary law applies, floor included. Pins the
     * clamp at BOTH ends for all four paginating sites, the two search
     * twins and the two user-list twins.
     */
    public function testPaginationInputsAreClampedAtBothEndsOnEveryPaginatingSite(): void
    {
        $http = new MockHttpClient([['data' => ['Page' => ['media' => [], 'mediaList' => []]]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        /** @var array<string, \Closure(int, int): void> $sites */
        $sites = [
            'searchAnime' => static fn (int $page, int $perPage) => $api->searchAnime('Test', $page, $perPage),
            'searchManga' => static fn (int $page, int $perPage) => $api->searchManga('Test', $page, $perPage),
            'getUserAnimeList' => static fn (int $page, int $perPage) => $api->getUserAnimeList('testuser', null, $page, $perPage),
            'getUserMangaList' => static fn (int $page, int $perPage) => $api->getUserMangaList('testuser', null, $page, $perPage),
        ];

        // [in-page, in-perPage, expected page, expected perPage]
        $cases = [
            'zero both' => [0, 0, 1, 1],
            'negative page' => [-5, 25, 1, 25],
            'negative perPage' => [3, -10, 3, 1],
            'flood perPage capped' => [2, 1000, 2, 50],
            'in-range untouched' => [4, 25, 4, 25],
            'large page passes (sound paging is unbounded above)' => [PHP_INT_MAX, 50, PHP_INT_MAX, 50],
        ];

        foreach ($sites as $name => $call) {
            foreach ($cases as [$page, $perPage, $wantPage, $wantPerPage]) {
                $call($page, $perPage);

                /** @var array<string, mixed> $variables */
                $variables = $http->lastData['variables'];
                $this->assertSame(
                    $wantPage,
                    $variables['page'],
                    "{$name}: page {$page} must ride as {$wantPage}"
                );
                $this->assertSame(
                    $wantPerPage,
                    $variables['perPage'],
                    "{$name}: perPage {$perPage} must ride as {$wantPerPage}"
                );
            }
        }
    }

    public function testPaginationDefaultsStillRideUnchanged(): void
    {
        $http = new MockHttpClient([['data' => ['Page' => ['media' => [], 'mediaList' => []]]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $api->searchAnime('Test');
        $this->assertSame(1, $http->lastData['variables']['page']);
        $this->assertSame(25, $http->lastData['variables']['perPage']);

        $api->getUserAnimeList('testuser');
        $this->assertSame(1, $http->lastData['variables']['page']);
        $this->assertSame(50, $http->lastData['variables']['perPage']);
    }
}

/**
 * Minimal mock HTTP client for testing AniListApi without real network calls.
 */
final class MockHttpClient implements HttpClientInterface
{
    public string $lastMethod = '';
    public string $lastUrl = '';
    public array $lastData = [];
    public array $lastHeaders = [];

    /** @var array<array> */
    private array $responses;
    private int $responseIndex = 0;

    /**
     * @param array<array> $responses Queue of responses to return
     */
    public function __construct(array $responses = [])
    {
        $this->responses = $responses;
    }

    public function get(string $url, array $params = [], array $headers = []): array
    {
        $this->lastMethod = 'GET';
        $this->lastUrl = $url;
        $this->lastHeaders = $headers;

        if (!empty($params)) {
            $this->lastUrl .= '?' . http_build_query($params);
        }

        return $this->getNextResponse();
    }

    public function post(string $url, array $data, array $headers = []): array
    {
        $this->lastMethod = 'POST';
        $this->lastUrl = $url;
        $this->lastData = $data;
        $this->lastHeaders = $headers;

        return $this->getNextResponse();
    }

    private function getNextResponse(): array
    {
        if ($this->responseIndex >= count($this->responses)) {
            return [];
        }

        return $this->responses[$this->responseIndex++];
    }
}
