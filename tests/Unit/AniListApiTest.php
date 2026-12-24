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
            ['data' => ['Page' => ['media' => $expectedMedia]]]],);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->searchAnime('Cowboy Bebop');

        $this->assertCount(1, $result);
        $this->assertSame(1, $result[0]['id']);
        $title = $this->titleMap($result[0]['title'] ?? null);
        $this->assertSame('Cowboy Bebop', $title['romaji'] ?? null);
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
            ['data' => ['Page' => ['media' => $expectedMedia]]]],);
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
            ['data' => ['Media' => $expectedEntry]]],);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->getMediaById(1);

        $this->assertNotNull($result);
        $this->assertSame(1, $result['id']);
        $title = $this->titleMap($result['title'] ?? null);
        $this->assertSame('Cowboy Bebop', $title['romaji'] ?? null);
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
            ['data' => ['Media' => $expectedEntry]]],);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->getMediaByMalId(1);

        $this->assertNotNull($result);
        $this->assertSame(1, $result['idMal']);
    }

    public function testGetMediaByMalIdsDispatchesOnePageQueryForTheWholeIdSet(): void
    {
        $http = new MockHttpClient([[
            'data' => ['Page' => ['media' => [
                ['id' => 100, 'idMal' => 1, 'title' => ['romaji' => 'A']],
                ['id' => 200, 'idMal' => 2, 'title' => ['romaji' => 'B']],
            ]]],
        ]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $entries = $api->getMediaByMalIds([1, 2]);

        $query = $this->queryOf($http);
        $this->assertSame(1, $http->postCount, 'a page of ids is ONE round trip (phlix-anilist-017)');
        $this->assertStringContainsString('query GetMediaByMalIds($ids: [Int], $perPage: Int) {', $query);
        $this->assertStringContainsString('Page(perPage: $perPage) {', $query);
        $this->assertStringContainsString('media(idMal_in: $ids) {', $query);
        // A page answer IS a media projection: the shared selection rides verbatim.
        $this->assertStringContainsString('averageScore', $query);
        $this->assertStringContainsString('coverImage', $query);
        $this->assertStringContainsString('nextAiringEpisode', $query);
        $this->assertSame(['ids' => [1, 2], 'perPage' => 2], $this->variablesOf($http));
        $this->assertSame([1, 2], array_keys($entries), 'the answer is keyed by idMal, not by list order');
        $this->assertSame(100, $entries[1]['id']);
        $this->assertSame(200, $entries[2]['id']);
    }

    public function testGetMediaByMalIdsKeysByAnswerIdMalAndSkipsJunkRows(): void
    {
        $http = new MockHttpClient([[
            'data' => ['Page' => ['media' => [
                ['id' => 100, 'idMal' => 1],
                ['id' => 200, 'idMal' => 'two'],
                'not-an-array',
            ]]],
        ]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $entries = $api->getMediaByMalIds([1, 2, 3]);

        $this->assertSame([1], array_keys($entries), 'a row without an int idMal cannot poison the map');
        $this->assertArrayNotHasKey(3, $entries, 'an id absent from the page is absence, not a fault');
    }

    public function testBatchLookupsWithAnEmptyListNeverDial(): void
    {
        $http = new MockHttpClient([]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $this->assertSame([], $api->getMediaByMalIds([]));
        $this->assertSame([], $api->getMediaByIds([]));
        $this->assertSame(0, $http->postCount, 'an empty page must never reach the transport');
    }

    public function testGetMediaByMalIdsCollapsesDuplicatesIntoOneVariableEntry(): void
    {
        $http = new MockHttpClient([[
            'data' => ['Page' => ['media' => [['id' => 7, 'idMal' => 7]]]],
        ]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $entries = $api->getMediaByMalIds([7, 7, 7]);

        $this->assertSame(['ids' => [7], 'perPage' => 1], $this->variablesOf($http));
        $this->assertSame([7], array_keys($entries));
    }

    public function testGetMediaByMalIdsRejectsAListBeyondThePageCeiling(): void
    {
        $api = new AniListApi(new MockHttpClient([]), self::ACCESS_TOKEN, new NullLogger());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('exceed');

        $api->getMediaByMalIds(range(1, AniListApi::MAX_BATCH_IDS + 1));
    }

    public function testGetMediaByMalIdsRejectsNonIntegerMembers(): void
    {
        $api = new AniListApi(new MockHttpClient([]), self::ACCESS_TOKEN, new NullLogger());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must all be integers');

        $api->getMediaByMalIds([1, 'two', 3]);
    }

    public function testGetMediaByIdsIsTheIdKeyedTwinPage(): void
    {
        $http = new MockHttpClient([[
            'data' => ['Page' => ['media' => [
                ['id' => 5, 'idMal' => 55],
                ['id' => 6],
            ]]],
        ]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $entries = $api->getMediaByIds([5, 6]);

        $query = $this->queryOf($http);
        $this->assertStringContainsString('query GetMediaByIds($ids: [Int], $perPage: Int) {', $query);
        $this->assertStringContainsString('media(id_in: $ids) {', $query);
        $this->assertSame(['ids' => [5, 6], 'perPage' => 2], $this->variablesOf($http));
        $this->assertSame([5, 6], array_keys($entries), 'the id twin keys by id');
        $this->assertSame(55, $entries[5]['idMal']);
    }

    public function testBatchLookupsPropagateAFailedPageVerbatim(): void
    {
        // ANL-009: a thrown page proves nothing about the individual ids —
        // unlike the single lookups' documented null-not-found, a batch fault
        // must never launder itself into a per-id miss.
        $http = new MockHttpClient([['errors' => [['message' => 'Internal server error']]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $this->expectException(AniListApiException::class);
        $api->getMediaByMalIds([1, 2]);
    }

    public function testGetMediaByIdsPropagatesAFailedPageToo(): void
    {
        $http = new MockHttpClient([['errors' => [['message' => 'Internal server error']]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $this->expectException(AniListApiException::class);
        $api->getMediaByIds([1]);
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
            ['data' => ['Page' => ['mediaList' => $expectedList]]]],);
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
            ['data' => ['SaveMediaListEntry' => $expectedResponse]]],);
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
            ['data' => ['Page' => ['mediaList' => $expectedList]]]],);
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
            ['data' => ['Page' => ['mediaList' => $expectedList]]]],);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->getUserMangaList('testuser');

        $this->assertCount(1, $result);
        $this->assertSame('PLANNING', $result[0]['status']);
    }

    public function testToggleFavoriteMutationIsPinnedToTheRecordedUpstreamSchema(): void
    {
        $http = new MockHttpClient([['data' => []]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());
        $api->toggleFavorite(42, 'ANIME');

        $mutation = $this->queryOf($http);
        $operation = self::parseMutationOperation($mutation);
        $types = self::recordedSchemaTypes();
        $anchor = self::recordedToggleFavourite($types);

        self::assertSame(
            'ToggleFavourite',
            $operation['rootField'],
            'the root field must be the upstream-cased ToggleFavourite'
        );

        foreach ($operation['rootArgs'] as $argument => $variable) {
            self::assertArrayHasKey(
                $argument,
                $anchor['args'],
                sprintf(
                    'ToggleFavourite(%s:) is not an upstream argument (recorded args: %s)',
                    $argument,
                    implode(', ', array_keys($anchor['args']))
                )
            );
            self::assertArrayHasKey(
                $variable,
                $operation['variables'],
                'root argument references an undeclared variable'
            );
            self::assertSame(
                $anchor['args'][$argument],
                $operation['variables'][$variable],
                sprintf(
                    '$%s is declared %s but upstream %s takes %s',
                    $variable,
                    $operation['variables'][$variable],
                    $argument,
                    $anchor['args'][$argument]
                )
            );
        }

        self::assertSame(
            ['animeId', 'mangaId'],
            array_keys($operation['rootArgs']),
            'the plugin must route exactly the two media id arguments upstream '
            . 'offers (character/staff/studio ids are not media)'
        );
        self::assertSame(
            [],
            array_diff(array_keys($operation['variables']), array_values($operation['rootArgs'])),
            'every declared mutation variable must reach a checked root argument; a dead declaration is shape drift'
        );
        self::assertDoesNotMatchRegularExpression(
            '/\bmediaId\b/',
            $mutation,
            'the fabricated mediaId argument must never return (phlix-anilist-005)'
        );

        self::assertSelectionAgainstSchema($types, $anchor['returns'], $operation['selection'], 'ToggleFavourite');
    }

    public function testTheAnchorConvictsTheSupersededFabricatedSelection(): void
    {
        $types = self::recordedSchemaTypes();
        $anchor = self::recordedToggleFavourite($types);

        $this->expectException(\PHPUnit\Framework\ExpectationFailedException::class);

        // Regression probe for the anchor itself: the superseded selection
        // asked ToggleFavourite for `media { id }`, which the recorded
        // Favourites type does not define. If the checker ever stops
        // descending, this reddens before any pin can drift back to the
        // plugin's own string.
        self::assertSelectionAgainstSchema($types, $anchor['returns'], ['media' => ['id' => true]], 'regression probe');
    }

    public function testToggleFavoriteAnimeRoutesTheIdToAnimeIdAndReadsTheFavouritesPayload(): void
    {
        // Envelope per the recorded anchor: Favourites -> MediaConnection
        // -> nodes (id) + pageInfo (total).
        $payload = [
            'anime' => [
                'nodes' => [['id' => 42]],
                'pageInfo' => ['total' => 1],
            ],
            'manga' => [
                'nodes' => [],
                'pageInfo' => ['total' => 0],
            ],
        ];

        $http = new MockHttpClient([['data' => ['ToggleFavourite' => $payload]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->toggleFavorite(42, 'ANIME');

        self::assertSame(
            ['animeId' => 42],
            $http->lastData['variables'],
            'exactly one upstream id argument is sent: GraphQL coerces the '
            . 'absent nullable variable to null, so upstream can never '
            . 'double-toggle two entities from one call'
        );
        self::assertSame($payload, $result);
    }

    public function testToggleFavoriteMangaRoutesTheIdToMangaId(): void
    {
        $payload = [
            'anime' => [
                'nodes' => [],
                'pageInfo' => ['total' => 0],
            ],
            'manga' => [
                'nodes' => [['id' => 42]],
                'pageInfo' => ['total' => 1],
            ],
        ];

        $http = new MockHttpClient([['data' => ['ToggleFavourite' => $payload]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $result = $api->toggleFavorite(42, 'MANGA');

        self::assertSame(['mangaId' => 42], $http->lastData['variables']);
        self::assertSame($payload, $result);
    }

    public function testToggleFavoriteRefusesMediaTypesUpstreamCannotRoute(): void
    {
        $http = new MockHttpClient([]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/ANIME or MANGA/');

        $api->toggleFavorite(42, 'CHARACTER');
    }

    public function testToggleFavoriteIsCaseStrictAboutTheMediaTypeAndRefusesBeforeDialing(): void
    {
        $http = new MockHttpClient([]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        try {
            $api->toggleFavorite(42, 'anime');
            $this->fail(
                'lowercase media types must be refused: the upstream enum '
                . 'values are uppercase and the id argument name is derived from them'
            );
        } catch (\InvalidArgumentException $exception) {
            self::assertSame([], $http->lastData, 'refusal must happen before any request is dialed');
        }
    }

    public function testTheDirectionalLieSurfaceStaysDeleted(): void
    {
        $this->assertFalse(
            method_exists(AniListApi::class, 'setFavorite'),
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
        $sentVariables = $this->variablesOf($http);
        $this->assertSame(90, $sentVariables['score'] ?? null);
        $this->assertSame('COMPLETED', $sentVariables['status'] ?? null);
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

    public function testFormatGraphQLErrorsNamesMalformedDropsDistinctly(): void
    {
        // phlix-anilist-041: a shape problem used to report through the SAME
        // '(+N more errors)' tail as a MAX overflow, so an operator reading
        // "2 more errors" could not tell a two-entry junk envelope from a
        // two-hundred-entry flood. Malformed entries (non-array / message-
        // less) get their own named tail and never borrow the overflow's.
        $http = new MockHttpClient([[
            'errors' => [
                ['message' => 'Real error'],
                'junk-not-an-array',
                ['status' => 500],
            ],
        ]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        try {
            $api->getMediaById(1);
            $this->fail('expected AniListApiException for the GraphQL error envelope');
        } catch (AniListApiException $e) {
            $message = $e->getMessage();
        }

        $this->assertStringContainsString('Real error', $message);
        $this->assertStringContainsString('(+2 malformed errors dropped)', $message, 'the shape drop is named');
        $this->assertStringNotContainsString('more errors)', $message, 'no overflow tail without an overflow');
    }

    public function testFormatGraphQLErrorsReportsOverflowAndShapeDropsSeparately(): void
    {
        // Both classes at once: 12 well-formed messages overflow the cap by
        // 7 and 2 junk entries are dropped for shape — the two counts ride
        // their own tails and never collapse into one number.
        $errors = [];
        for ($i = 0; $i < 12; $i++) {
            $errors[] = ['message' => "err $i"];
        }
        $errors[] = 'junk-not-an-array';
        $errors[] = ['status' => 500];

        $http = new MockHttpClient([['errors' => $errors]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        try {
            $api->getMediaById(1);
            $this->fail('expected AniListApiException for the GraphQL error envelope');
        } catch (AniListApiException $e) {
            $message = $e->getMessage();
        }

        $this->assertStringContainsString('(+7 more errors)', $message, 'the overflow is named');
        $this->assertStringContainsString('(+2 malformed errors dropped)', $message, 'the shape drop is named');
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
            $api->execute('query { Media { id } }');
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
            $api->execute('query { Media { id } }');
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

        $query = $this->queryOf($http);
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
        $selection = (new \ReflectionClass(AniListApi::class))->getConstant('MEDIA_FIELDS');
        if (!is_string($selection)) {
            $this->fail('MEDIA_FIELDS must be a string constant');
        }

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
        $query = $this->queryOf($http);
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
        $twins = [
            'getUserAnimeList' => static fn (AniListApi $api): array => $api->getUserAnimeList('testuser'),
            'getUserMangaList' => static fn (AniListApi $api): array => $api->getUserMangaList('testuser'),
        ];

        foreach ($twins as $name => $call) {
            $http = new MockHttpClient([['data' => ['Page' => ['mediaList' => []]]]]);
            $call(new AniListApi($http, self::ACCESS_TOKEN, new NullLogger()));
            $query = $this->queryOf($http);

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
        $searched = $this->variablesOf($http);
        $this->assertSame(1, $searched['page'] ?? null);
        $this->assertSame(25, $searched['perPage'] ?? null);

        $api->getUserAnimeList('testuser');
        $listed = $this->variablesOf($http);
        $this->assertSame(1, $listed['page'] ?? null);
        $this->assertSame(50, $listed['perPage'] ?? null);
    }

    // ---------------------------------------------------------------
    // External-anchor machinery (phlix-anilist-005): GraphQL shapes are
    // verified against the recorded upstream introspection under
    // tests/Fixtures/, never against the plugin's own strings. The
    // grammar accepted here is exactly the shape AniListApi emits; any
    // other text fails loudly instead of checking nothing.
    // ---------------------------------------------------------------

    /**
     * The introspection fragment recorded live from graphql.anilist.co
     * (provenance + re-record command: tests/Fixtures/anilist-toggle-
     * favourite-schema.meta.json).
     *
     * @return array<string, array<array-key, mixed>> recorded type name => type record
     */
    private static function recordedSchemaTypes(): array
    {
        $path = dirname(__DIR__) . '/Fixtures/anilist-toggle-favourite-schema.json';
        self::assertFileExists($path);

        /** @var array<array-key, mixed> $fixture */
        $fixture = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        /** @var mixed $data */
        $data = $fixture['data'] ?? null;
        self::assertIsArray($data, 'the recorded anchor must carry a data envelope');

        /** @var array<string, array<array-key, mixed>> $data */
        return $data;
    }

    /**
     * The upstream ToggleFavourite field as recorded.
     *
     * @param array<string, array<array-key, mixed>> $types
     *
     * @return array{args: array<string, string|null>, returns: string}
     */
    private static function recordedToggleFavourite(array $types): array
    {
        $fields = self::recordedFields($types, 'Mutation');
        self::assertArrayHasKey('ToggleFavourite', $fields, 'the recorded Mutation carries no ToggleFavourite field');

        $arguments = [];
        /** @var mixed $args */
        $args = $fields['ToggleFavourite']['args'] ?? null;
        self::assertIsArray($args);
        foreach ($args as $arg) {
            self::assertIsArray($arg);
            /** @var mixed $name */
            $name = $arg['name'] ?? null;
            self::assertIsString($name);
            $arguments[$name] = self::recordedTypeName(is_array($arg['type'] ?? null) ? $arg['type'] : []);
        }

        /** @var mixed $toggleType */
        $toggleType = $fields['ToggleFavourite']['type'] ?? null;
        $returns = self::recordedTypeName(is_array($toggleType) === true ? $toggleType : []);
        self::assertNotNull($returns, 'the recorded ToggleFavourite carries no resolvable return type');

        return ['args' => $arguments, 'returns' => $returns];
    }

    /**
     * A recorded type's fields keyed by name; values are the fields' full
     * records (leaf types were recorded without type refs — a nested
     * selection under such a field fails loudly, exactly as intended).
     *
     * @param array<string, array<array-key, mixed>> $types
     *
     * @return array<string, array<array-key, mixed>>
     */
    private static function recordedFields(array $types, string $typeName): array
    {
        self::assertArrayHasKey($typeName, $types, 'the anchor records no type ' . $typeName);

        /** @var array<array-key, mixed> $type */
        $type = $types[$typeName];
        /** @var mixed $fields */
        $fields = $type['fields'] ?? null;
        self::assertIsArray($fields, 'recorded type ' . $typeName . ' carries no field list');

        $byName = [];
        foreach ($fields as $field) {
            self::assertIsArray($field);
            /** @var mixed $name */
            $name = $field['name'] ?? null;
            self::assertIsString($name);
            $byName[$name] = $field;
        }

        return $byName;
    }

    /**
     * Unwrap LIST/NON_NULL wrappers down to the underlying named type.
     *
     * @param array<array-key, mixed> $typeRef
     */
    private static function recordedTypeName(array $typeRef): ?string
    {
        /** @var array<array-key, mixed> $ref */
        $ref = $typeRef;
        while (true) {
            /** @var mixed $name */
            $name = $ref['name'] ?? null;
            if (is_string($name) === true) {
                return $name;
            }
            /** @var mixed $next */
            $next = $ref['ofType'] ?? null;
            if (is_array($next) === false) {
                return null;
            }
            /** @var array<array-key, mixed> $ref */
            $ref = $next;
        }
    }

    /**
     * Boundary read of the query text carried by the dispatched payload.
     */
    private function queryOf(MockHttpClient $http): string
    {
        $query = $http->lastData['query'] ?? null;
        if (!is_string($query)) {
            $this->fail('the dispatched payload must carry a string query, got ' . get_debug_type($query));
        }

        return $query;
    }

    /**
     * Boundary read of the variables map carried by the dispatched payload.
     *
     * @return array<mixed, mixed>
     */
    private function variablesOf(MockHttpClient $http): array
    {
        $variables = $http->lastData['variables'] ?? null;
        if (!is_array($variables)) {
            $this->fail('the dispatched payload must carry a variables map, got ' . get_debug_type($variables));
        }

        return $variables;
    }

    /**
     * Boundary read of a projected media title: the wire shape is untyped
     * JSON, so the title map is narrowed through here (fail loud on drift).
     *
     * @return array<mixed, mixed>
     */
    private function titleMap(mixed $node): array
    {
        if (!is_array($node)) {
            $this->fail('a projected media entry must carry a title map, got ' . get_debug_type($node));
        }

        return $node;
    }

    /**
     * Parse the emitted operation: named `mutation Op($v: T, ...) { Field(a:
     * $v, ...) { field-only selection } }`.
     *
     * @return array{rootField: string, variables: array<string, string>,
     *     rootArgs: array<string, string>, selection: array<string, mixed>}
     */
    private static function parseMutationOperation(string $mutation): array
    {
        $source = trim($mutation);
        if (preg_match('/^mutation\s+([A-Za-z0-9_]*)\s*\((.*?)\)\s*\{\s*(.*)$/s', $source, $header) !== 1) {
            self::fail('emitted operation is not a `mutation Name($var: Type, ...) { ... }` the anchor can parse');
        }

        $variables = [];
        $declarations = array_filter(array_map('trim', explode(',', $header[2])), static fn (string $line): bool => $line !== '');
        foreach ($declarations as $declaration) {
            if (preg_match('/^\$([A-Za-z0-9_]+):\s*([A-Za-z0-9_!]+)$/', $declaration, $match) !== 1) {
                self::fail('variable declaration outside the anchor grammar: ' . $declaration);
            }

            $variables[$match[1]] = rtrim($match[2], '!');
        }

        if (preg_match('/\A([A-Za-z0-9_]+)\((.*?)\)\s*\{/s', $header[3], $root) !== 1) {
            self::fail('emitted operation must carry exactly one root field with inline $-variable arguments');
        }

        $rootArgs = [];
        $arguments = array_filter(array_map('trim', explode(',', $root[2])), static fn (string $line): bool => $line !== '');
        foreach ($arguments as $argument) {
            if (preg_match('/\A([A-Za-z0-9_]+):\s*\$([A-Za-z0-9_]+)\z/', $argument, $match) !== 1) {
                self::fail('root-field argument outside the anchor grammar (literal arguments are not checked): ' . $argument);
            }

            $rootArgs[$match[1]] = $match[2];
        }

        $selectionSource = rtrim(substr($header[3], strlen($root[0])));
        self::assertStringEndsWith('}', $selectionSource, 'the root selection never closed');
        $rootSelection = rtrim(substr($selectionSource, 0, -1));
        self::assertStringEndsWith(
            '}',
            $rootSelection,
            'the operation must close immediately after the single root selection'
        );
        $inner = rtrim(substr($rootSelection, 0, -1));

        $split = preg_split('/\s+/', str_replace(['{', '}'], [' { ', ' } '], $inner), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($split)) {
            self::fail('tokenising the root selection failed');
        }

        $tokens = $split;

        return [
            'rootField' => $root[1],
            'variables' => $variables,
            'rootArgs' => $rootArgs,
            'selection' => self::readSelectionTree($tokens),
        ];
    }

    /**
     * Stack-parse a brace-delimited field-only selection into a tree of
     * name => true (leaf) | nested map. Any token that is not a plain field
     * name (an inline selection argument, for example) fails loudly: the
     * anchor only certifies what it can resolve against the recorded schema.
     *
     * @param list<string> $tokens
     *
     * @return array<string, mixed>
     */
    private static function readSelectionTree(array $tokens): array
    {
        $levels = [[]];
        $names = [];
        $pending = null;

        foreach ($tokens as $token) {
            if ($token === '{') {
                self::assertNotNull($pending, 'a selection block opened without a field name');
                $levels[] = [];
                $names[] = (string) $pending;
                $pending = null;
                continue;
            }

            if ($token === '}') {
                self::assertTrue(count($levels) >= 2, 'unbalanced } in the emitted selection');
                $closed = array_pop($levels);
                if ($pending !== null) {
                    $closed[(string) $pending] = true;
                    $pending = null;
                }
                $levels[count($levels) - 1][(string) array_pop($names)] = $closed;
                continue;
            }

            self::assertSame(
                1,
                preg_match('/\A[A-Za-z_][A-Za-z0-9_]*\z/', $token),
                'token ' . $token . ' is not a plain field name: the anchor checks field-only selections'
            );
            if ($pending !== null) {
                $levels[count($levels) - 1][(string) $pending] = true;
            }
            $pending = $token;
        }

        self::assertNull($pending, 'selection ended on a dangling field name');
        self::assertCount(1, $levels, 'the emitted selection is not a single balanced tree');

        /** @var array<string, mixed> */
        return $levels[0];
    }

    /**
     * Descend the selection tree strictly along recorded types: every field
     * must exist on its parent type upstream, and nested selections may only
     * follow recorded object/list element types.
     *
     * @param array<string, array<array-key, mixed>> $types
     * @param array<string, mixed>                   $tree
     */
    private static function assertSelectionAgainstSchema(
        array $types,
        string $typeName,
        array $tree,
        string $context
    ): void {
        $fields = self::recordedFields($types, $typeName);

        foreach ($tree as $field => $subtree) {
            self::assertArrayHasKey(
                $field,
                $fields,
                sprintf(
                    '%s selects %s.%s, which the recorded upstream schema does not define',
                    $context,
                    $typeName,
                    $field
                )
            );

            if ($subtree === true) {
                continue;
            }

            self::assertIsArray($subtree);
            /** @var array<array-key, mixed> $fieldRecord */
            $fieldRecord = $fields[$field];
            /** @var mixed $fieldType */
            $fieldType = $fieldRecord['type'] ?? null;
            $child = self::recordedTypeName(is_array($fieldType) === true ? $fieldType : []);
            self::assertNotNull($child, sprintf('%s.%s is not a recorded object/list field', $typeName, $field));
            self::assertSelectionAgainstSchema($types, $child, $subtree, $context);
        }
    }
}

/**
 * Minimal mock HTTP client for testing AniListApi without real network calls.
 */
final class MockHttpClient implements HttpClientInterface
{
    public string $lastMethod = '';
    public string $lastUrl = '';

    /** @var array<string, mixed> */
    public array $lastData = [];

    /** @var array<string, string> */
    public array $lastHeaders = [];

    public int $postCount = 0;

    /** @var list<array<string, mixed>> */
    private array $responses;

    private int $responseIndex = 0;

    /**
     * @param list<array<string, mixed>> $responses Queue of responses to return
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
        $this->postCount++;

        return $this->getNextResponse();
    }

    /**
     * @return array<string, mixed>
     */
    private function getNextResponse(): array
    {
        if ($this->responseIndex >= count($this->responses)) {
            return [];
        }

        return $this->responses[$this->responseIndex++];
    }
}
