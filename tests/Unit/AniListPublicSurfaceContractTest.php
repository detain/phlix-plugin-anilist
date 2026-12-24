<?php

/**
 * Contract tests for the retained public API wrappers of AniListApi.
 *
 * phlix-plugin-anilist::S-anilist-022 (finding anilist-010, wrapper half):
 * searchAnime(), searchManga(), getMediaById(), getMediaByIds() and
 * getUserMangaList() have zero call sites inside the plugin, the host or any
 * sibling plugin — the estate-wide grep proving that rides in the landing
 * commit. The adoption ruling keeps them as public client surface ON
 * PURPOSE, and a retained surface must answer to a contract: this file pins,
 * for each of the five, the exact request shape that goes on the wire
 * (operation signature, root arguments including the ANIME/MANGA
 * discriminator, and the variables map) and the documented error mapping
 * (failures throw AniListApiException; getMediaById's not-found arms answer
 * null; a failed batch page is never laundered into per-id misses; the
 * username guard refuses malformed names before anything dials).
 *
 * Behavior already pinned elsewhere (pagination clamps, selection pruning,
 * envelope readers) is not restated here; this is the shape-and-error
 * contract, one pair of pins per wrapper.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListApi;
use Phlix\Plugins\Metadata\AniList\AniListApiException;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AniListPublicSurfaceContractTest extends TestCase
{
    private const ACCESS_TOKEN = 'test-access-token';

    // ------------------------------------------------------------------
    // searchAnime — request shape, then error mapping
    // ------------------------------------------------------------------

    public function testSearchAnimeContractPinsTheDispatchedRequestShape(): void
    {
        $http = new MockHttpClient([['data' => ['Page' => ['media' => []]]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $api->searchAnime('Naruto', 2, 10);

        $query = $this->queryOf($http);
        $this->assertSame(1, $http->postCount, 'one search is one round trip');
        $this->assertStringContainsString('query SearchAnime($search: String, $page: Int, $perPage: Int) {', $query);
        $this->assertStringContainsString('Page(page: $page, perPage: $perPage) {', $query);
        $this->assertStringContainsString('media(search: $search, type: ANIME) {', $query);
        $this->assertSame(['search' => 'Naruto', 'page' => 2, 'perPage' => 10], $this->variablesOf($http));
    }

    public function testSearchAnimeContractMapsAFailedQueryToAnException(): void
    {
        $http = new MockHttpClient([['errors' => [['message' => 'Internal server error']]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $this->expectException(AniListApiException::class);
        $api->searchAnime('Naruto');
    }

    // ------------------------------------------------------------------
    // searchManga — request shape, then error mapping
    // ------------------------------------------------------------------

    public function testSearchMangaContractPinsTheDispatchedRequestShape(): void
    {
        $http = new MockHttpClient([['data' => ['Page' => ['media' => []]]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $api->searchManga('Berserk');

        $query = $this->queryOf($http);
        $this->assertSame(1, $http->postCount, 'one search is one round trip');
        $this->assertStringContainsString('query SearchManga($search: String, $page: Int, $perPage: Int) {', $query);
        $this->assertStringContainsString('Page(page: $page, perPage: $perPage) {', $query);
        $this->assertStringContainsString('media(search: $search, type: MANGA) {', $query);
        $this->assertSame(['search' => 'Berserk', 'page' => 1, 'perPage' => 25], $this->variablesOf($http));
    }

    public function testSearchMangaContractMapsAFailedQueryToAnException(): void
    {
        $http = new MockHttpClient([['errors' => [['message' => 'Internal server error']]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $this->expectException(AniListApiException::class);
        $api->searchManga('Berserk');
    }

    // ------------------------------------------------------------------
    // getMediaById — request shape, then both documented error arms
    // ------------------------------------------------------------------

    public function testGetMediaByIdContractPinsTheDispatchedRequestShape(): void
    {
        $http = new MockHttpClient([['data' => ['Media' => ['id' => 42]]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $entry = $api->getMediaById(42);

        $query = $this->queryOf($http);
        $this->assertSame(1, $http->postCount, 'one id is one round trip');
        $this->assertStringContainsString('query GetMedia($id: Int) {', $query);
        $this->assertStringContainsString('Media(id: $id) {', $query);
        $this->assertSame(['id' => 42], $this->variablesOf($http));
        $this->assertNotNull($entry);
        $this->assertSame(42, $entry['id']);
    }

    public function testGetMediaByIdContractMapsNotFoundToNullAndOtherFailuresToExceptions(): void
    {
        // The documented contract: absence answers null (GraphQL "Not found"
        // arm — the transport 404 arm is pinned in AniListW14L8Test), every
        // other API failure still throws. A restore of the old fail-open
        // (laundering faults into null) trips the second half of this test.
        $http = new MockHttpClient([
            ['errors' => [['message' => 'Not found']]],
            ['errors' => [['message' => 'Internal server error']]],
        ]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $this->assertNull($api->getMediaById(999999), 'the documented not-found arm answers absence, not a fault');

        $this->expectException(AniListApiException::class);
        $api->getMediaById(999999);
    }

    // ------------------------------------------------------------------
    // getMediaByIds — request shape, then the failed-page law
    // ------------------------------------------------------------------

    public function testGetMediaByIdsContractPinsTheDispatchedRequestShape(): void
    {
        $http = new MockHttpClient([[
            'data' => ['Page' => ['media' => [['id' => 5], ['id' => 6]]]],
        ]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $entries = $api->getMediaByIds([5, 6]);

        $query = $this->queryOf($http);
        $this->assertSame(1, $http->postCount, 'a page of ids is ONE round trip');
        $this->assertStringContainsString('query GetMediaByIds($ids: [Int], $perPage: Int) {', $query);
        $this->assertStringContainsString('Page(perPage: $perPage) {', $query);
        $this->assertStringContainsString('media(id_in: $ids) {', $query);
        $this->assertSame(['ids' => [5, 6], 'perPage' => 2], $this->variablesOf($http));
        $this->assertSame([5, 6], array_keys($entries), 'the answer is keyed by id, not by list order');
    }

    public function testGetMediaByIdsContractNeverLaundersAFailedPageIntoMisses(): void
    {
        $http = new MockHttpClient([['errors' => [['message' => 'Internal server error']]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $this->expectException(AniListApiException::class);
        $api->getMediaByIds([1, 2]);
    }

    // ------------------------------------------------------------------
    // getUserMangaList — request shape (both status arms), then error mapping
    // ------------------------------------------------------------------

    public function testGetUserMangaListContractPinsTheUnfilteredRequestShape(): void
    {
        $http = new MockHttpClient([['data' => ['Page' => ['mediaList' => []]]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $api->getUserMangaList('testuser');

        $query = $this->queryOf($http);
        $this->assertSame(1, $http->postCount, 'one page is one round trip');
        $this->assertStringContainsString(
            'query GetUserMangaList($userName: String, $status: MediaListStatus, $page: Int, $perPage: Int) {',
            $query
        );
        $this->assertStringContainsString('Page(page: $page, perPage: $perPage) {', $query);
        $this->assertStringContainsString('mediaList(userName: $userName, type: MANGA, sort: [MEDIA_ID]) {', $query);
        $this->assertSame(['userName' => 'testuser', 'page' => 1, 'perPage' => 50], $this->variablesOf($http));
    }

    public function testGetUserMangaListContractPinsTheStatusFilteredArm(): void
    {
        $http = new MockHttpClient([['data' => ['Page' => ['mediaList' => []]]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $api->getUserMangaList('testuser', 'COMPLETED', 2, 20);

        $query = $this->queryOf($http);
        $this->assertStringContainsString(
            'mediaList(userName: $userName, type: MANGA, status: $status, sort: [MEDIA_ID]) {',
            $query
        );
        $this->assertSame(
            ['userName' => 'testuser', 'page' => 2, 'perPage' => 20, 'status' => 'COMPLETED'],
            $this->variablesOf($http)
        );
    }

    public function testGetUserMangaListContractMapsAFailedQueryToAnException(): void
    {
        $http = new MockHttpClient([['errors' => [['message' => 'Internal server error']]]]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        $this->expectException(AniListApiException::class);
        $api->getUserMangaList('testuser');
    }

    public function testGetUserMangaListContractRefusesAMalformedUsernameBeforeDialing(): void
    {
        // Error mapping at the local boundary: a username the settings
        // boundary would not store verbatim is an InvalidArgumentException,
        // and nothing reaches the transport (the full guard matrix lives in
        // AniListUsernameGuardTest; this pin keeps it wired to the wrapper).
        $http = new MockHttpClient([]);
        $api = new AniListApi($http, self::ACCESS_TOKEN, new NullLogger());

        try {
            $api->getUserMangaList("bad\u{00E9}name");
            $this->fail('a settings-invalid username must be refused, not dispatched');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('AniList username must be', $e->getMessage());
        }

        $this->assertSame(0, $http->postCount, 'a refused name never reaches the wire');
    }

    // ---------------------------------------------------------------
    // Boundary reads of the dispatched payload (house idiom, as in
    // AniListApiTest — lastData is an untyped map).
    // ---------------------------------------------------------------

    private function queryOf(MockHttpClient $http): string
    {
        $query = $http->lastData['query'] ?? null;
        if (!is_string($query)) {
            $this->fail('the dispatched payload must carry a string query, got ' . get_debug_type($query));
        }

        return $query;
    }

    /**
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
}
