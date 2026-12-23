<?php

/**
 * Remote-field boundary parsing and docs-truth consequence tests (minors batch W-min7).
 *
 * Covers M-ANILIST-01 (phantom `@since 0.14.0` era sweep), 02 (CHANGELOG.md
 * exists), 03 (floating docblock removed), 04 (dead `$type` parameter),
 * 08 (status list truth), 10/13 (remote values parsed at the boundary before
 * metadata_json), and 12 (not-found maps to null, honoring the documented
 * contract instead of throwing).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Media\Library\ItemRepository;
use Phlix\Plugins\Metadata\AniList\AniListApi;
use Phlix\Plugins\Metadata\AniList\AniListApiException;
use Phlix\Plugins\Metadata\AniList\AniListPlugin;
use Phlix\Plugins\Metadata\AniList\HttpClientInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AniListRemoteFieldBoundaryTest extends TestCase
{
    /**
     * @param mixed ...$args
     */
    private function invokePrivate(object $target, string $method, mixed ...$args): mixed
    {
        $ref = new \ReflectionMethod($target, $method);
        $ref->setAccessible(true);

        return $ref->invoke($target, ...$args);
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    private function buildMetadata(array $entry): array
    {
        $pluginClass = new \ReflectionClass(AniListPlugin::class);
        $ref = new \ReflectionClass(new class extends AniListPlugin {
            public function __construct()
            {
                // skip the real constructor: collaborators are seated per test
            }

            protected function budgetSlotPath(): ?string
            {
                return null; // ledger-off venue: pacing is pinned by the fake-clock
            }
        });
        /** @var AniListPlugin $plugin */
        $plugin = $ref->newInstanceWithoutConstructor();
        $prop = $pluginClass->getProperty('logger');
        $prop->setAccessible(true);
        $prop->setValue($plugin, new NullLogger());

        /** @var array<string, mixed> */
        return $this->invokePrivate($plugin, 'buildMetadataFromEntry', $entry);
    }

    // ---------------------------------------------------------------
    // M-ANILIST-01 — phantom era tags
    // ---------------------------------------------------------------

    public function testNoPhantomSince0140TagsRemainInSrc(): void
    {
        $files = glob(dirname(__DIR__, 2) . '/src/*.php');
        $this->assertIsArray($files);
        $this->assertNotCount(0, $files);

        foreach ($files as $file) {
            $src = (string) file_get_contents($file);
            $this->assertStringNotContainsString(
                '@since 0.14.0',
                $src,
                basename($file) . ' still carries a phantom @since 0.14.0 tag; this plugin has only ever been 0.1.0/0.2.0 tags and 0.3.x/0.4.x manifest versions'
            );
        }
    }

    // ---------------------------------------------------------------
    // M-ANILIST-02 — CHANGELOG.md exists
    // ---------------------------------------------------------------

    public function testTheChangelogExistsAndNamesThePublishedTags(): void
    {
        $path = dirname(__DIR__, 2) . '/CHANGELOG.md';
        $this->assertFileExists($path);

        $src = (string) file_get_contents($path);
        $this->assertStringContainsString('v0.1.0', $src);
        $this->assertStringContainsString('v0.2.0', $src);
    }

    // ---------------------------------------------------------------
    // M-ANILIST-03 — floating docblock
    // ---------------------------------------------------------------

    public function testTheFloatingContainerDocblockIsGone(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/AniListPlugin.php');

        $this->assertStringNotContainsString(
            'Schedule periodic watchlist sync.',
            $src,
            'the floating "Schedule periodic watchlist sync" block documented a container parameter schedulePeriodicSync() never had'
        );
    }

    // ---------------------------------------------------------------
    // M-ANILIST-04 — dead $type parameter
    // ---------------------------------------------------------------

    public function testLookupAniListMetadataTakesOnlyTheExternalId(): void
    {
        $ref = new \ReflectionMethod(AniListPlugin::class, 'lookupAniListMetadata');

        $this->assertSame(1, $ref->getNumberOfParameters(), 'the $type parameter was never read by the body');
    }

    // ---------------------------------------------------------------
    // M-ANILIST-08 — five synced statuses, not three
    // ---------------------------------------------------------------

    public function testTheReadmeAndClassDocsListTheFiveSyncedStatuses(): void
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');
        $this->assertStringNotContainsString('watching/watched/plantowatch', $readme);
        $this->assertStringContainsString('CURRENT/COMPLETED/PLANNING/PAUSED/DROPPED', $readme);

        $apiSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/AniListApi.php');
        $this->assertStringNotContainsString('Watching/watched/plantowatch', $apiSrc);

        $pluginSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/AniListPlugin.php');
        $this->assertStringNotContainsString('(watching/watched/plantowatch)', $pluginSrc);
    }

    // ---------------------------------------------------------------
    // M-ANILIST-10 / M-ANILIST-13 — remote values parsed at the boundary
    // ---------------------------------------------------------------

    public function testGenresAreFilteredElementWiseToStringsOnly(): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'genres' => ['Action', 42, null, new \stdClass(), 'Sci-Fi'],
        ]);

        $this->assertSame(['Action', 'Sci-Fi'], $meta['genres']);
    }

    public function testNonArrayGenresBecomeEmptyList(): void
    {
        $meta = $this->buildMetadata(['id' => 1, 'genres' => 'not-a-list']);

        $this->assertSame([], $meta['genres']);
    }

    public function testWellFormedDatesPassThroughNormalized(): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'startDate' => ['year' => 2024, 'month' => 1, 'day' => 1],
            'endDate' => ['year' => 2024, 'month' => 3, 'day' => 31],
        ]);

        $this->assertSame(['year' => 2024, 'month' => 1, 'day' => 1], $meta['start_date']);
        $this->assertSame(['year' => 2024, 'month' => 3, 'day' => 31], $meta['end_date']);
    }

    public function testPartialDatesKeepNullComponentsAndFullyNullDatesAreDropped(): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'startDate' => ['year' => 2024],
            'endDate' => ['year' => null, 'month' => null, 'day' => null],
        ]);

        $this->assertSame(['year' => 2024, 'month' => null, 'day' => null], $meta['start_date']);
        $this->assertNull($meta['end_date']);
    }

    public function testMalformedDateShapesAreRejectedToNull(): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'startDate' => '2024-01-01',
            'endDate' => ['year' => 'twenty-twenty-four', 'month' => 1, 'day' => 1],
        ]);

        $this->assertNull($meta['start_date']);
        $this->assertNull($meta['end_date']);
    }

    public function testNextAiringEpisodeShapeIsVerified(): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'nextAiringEpisode' => ['episode' => 5, 'airingAt' => 1700000000],
        ]);
        $this->assertSame(['episode' => 5, 'airingAt' => 1700000000], $meta['next_airing_episode']);

        $meta = $this->buildMetadata([
            'id' => 1,
            'nextAiringEpisode' => ['episode' => 'five', 'airingAt' => 1700000000],
        ]);
        $this->assertNull($meta['next_airing_episode']);

        $meta = $this->buildMetadata(['id' => 1, 'nextAiringEpisode' => 'soon']);
        $this->assertNull($meta['next_airing_episode']);
    }

    // ---------------------------------------------------------------
    // S-anilist-011 / phlix-anilist-025 — remote numerics clamped:
    // year 1900..2100, airingAt 0..2^31-1
    // ---------------------------------------------------------------

    /**
     * @return array<string, array{int}>
     */
    public static function outOfBoundsYearProvider(): array
    {
        return [
            'nine-digit junk year' => [999999999],
            'one below the window' => [1899],
            'one above the window' => [2101],
            'negative year' => [-500],
            'PHP_INT_MAX year' => [\PHP_INT_MAX],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('outOfBoundsYearProvider')]
    public function testOutOfBoundsYearsAreRejectedToNull(int $year): void
    {
        // is_int() alone accepted these: a 9-digit or negative "year" is
        // not a date and must not reach the projection (anilist-025).
        $meta = $this->buildMetadata([
            'id' => 1,
            'startDate' => ['year' => $year, 'month' => 1, 'day' => 1],
        ]);

        $this->assertNull($meta['start_date']);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function inBoundsYearProvider(): array
    {
        return [
            'bottom of the window' => [1900],
            'top of the window' => [2100],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('inBoundsYearProvider')]
    public function testYearsAtTheWindowBoundsSurvive(int $year): void
    {
        $meta = $this->buildMetadata(['id' => 1, 'startDate' => ['year' => $year]]);

        $this->assertSame(
            ['year' => $year, 'month' => null, 'day' => null],
            $meta['start_date'],
            $year . ' is inside the window',
        );
    }

    /**
     * @return array<string, array{int}>
     */
    public static function outOfBoundsAiringAtProvider(): array
    {
        return [
            'negative timestamp' => [-1],
            'far-negative timestamp' => [-1700000000],
            'one above the int32 ceiling' => [2147483648],
            'PHP_INT_MAX timestamp' => [\PHP_INT_MAX],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('outOfBoundsAiringAtProvider')]
    public function testOutOfBoundsAiringAtIsRejectedToNull(int $airingAt): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'nextAiringEpisode' => ['episode' => 5, 'airingAt' => $airingAt],
        ]);

        $this->assertNull($meta['next_airing_episode']);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function inBoundsAiringAtProvider(): array
    {
        return [
            'epoch floor' => [0],
            'int32 ceiling' => [2147483647],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('inBoundsAiringAtProvider')]
    public function testAiringAtWithinTheInt32WindowSurvives(int $airingAt): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'nextAiringEpisode' => ['episode' => 5, 'airingAt' => $airingAt],
        ]);

        $this->assertSame(
            ['episode' => 5, 'airingAt' => $airingAt],
            $meta['next_airing_episode'],
            (string) $airingAt . ' is inside the window',
        );
    }

    public function testControlAndBidiCharactersAreScrubbedFromStoredTitles(): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'title' => [
                'romaji' => "Cowboy\x00 Bebop",
                'english' => "Cowboy‮ Bebop",
                'native' => "Cowboy\u{2066}Bebop\u{2069}",
            ],
        ]);

        $this->assertSame('Cowboy Bebop', $meta['title_romaji']);
        $this->assertSame('Cowboy Bebop', $meta['title_english']);
        $this->assertSame('CowboyBebop', $meta['title_native']);
    }

    public function testCoverAndBannerUrlsAreConstrainedToHttps(): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'coverImage' => [
                'large' => 'http://example.com/insecure.jpg',
                'extraLarge' => 'https://example.com/secure.jpg',
            ],
            'bannerImage' => 'javascript:alert(1)',
        ]);

        $this->assertNull($meta['cover_image_large']);
        $this->assertSame('https://example.com/secure.jpg', $meta['cover_image_extralarge']);
        $this->assertNull($meta['banner_image']);
    }

    // ---------------------------------------------------------------
    // S-anilist-008 / phlix-anilist-004 — anilist_score guarded
    // against INF / out-of-range remote numerics
    // ---------------------------------------------------------------

    /**
     * Drive the watchlist write with one remote entry and return the merged
     * metadata blob the plugin handed the host (the runtime spy records it).
     *
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    private function watchlistBlobForEntry(array $entry): array
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'Test',
            'type' => 'episode',
            'path' => '/x.mkv',
            'metadata' => ['mal_id' => 12345],
        ];

        $pluginClass = new \ReflectionClass(AniListPlugin::class);
        $ref = new \ReflectionClass(new class extends AniListPlugin {
            public function __construct()
            {
                // skip the real constructor: collaborators are seated per test
            }

            protected function budgetSlotPath(): ?string
            {
                return null; // ledger-off venue: pacing is pinned by the fake-clock
            }
        });
        /** @var AniListPlugin $plugin */
        $plugin = $ref->newInstanceWithoutConstructor();
        $logger = $pluginClass->getProperty('logger');
        $logger->setAccessible(true);
        $logger->setValue($plugin, new NullLogger());
        $itemRepository = $pluginClass->getProperty('itemRepository');
        $itemRepository->setAccessible(true);
        $itemRepository->setValue($plugin, $repo);

        $this->invokePrivate($plugin, 'updateWatchlistStatus', 12345, 99, 'COMPLETED', $entry);

        $this->assertCount(1, $repo->updateCalls, 'the watchlist write must reach the host');
        $written = $repo->updateCalls[0]['data']['metadata_json'];
        $this->assertIsArray($written, 'the persisted metadata_json column must be an array');

        return $written;
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function poisonedScoreProvider(): array
    {
        return [
            // The exact shape a degenerate feed produces: json_decode()
            // answers float INF for an overflowing numeric literal.
            '1e999 (json-decoded INF)' => [json_decode('1e999')],
            'INF literal' => [\INF],
            'negative INF literal' => [-\INF],
            'NAN literal' => [\NAN],
            'above POINT_100 bound' => [100.1],
            'far above bound' => [1e6],
            'negative score' => [-0.5],
            'string score rejected' => ['8.5'],
            'missing score' => [null],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('poisonedScoreProvider')]
    public function testPoisonedRemoteScoresAreDroppedFromTheBlob(mixed $rawScore): void
    {
        $blob = $this->watchlistBlobForEntry(['score' => $rawScore]);

        // Null contributes nothing: the gap-fill merge never stores empty,
        // so the key is simply absent from the write.
        $this->assertArrayNotHasKey('anilist_score', $blob);

        // The acceptance law: the merged blob must survive json_encode().
        // A stored INF/NAN poisons the WHOLE item metadata, not just the
        // score slot — the host's UPDATE json_encodes the merged blob, so
        // one non-finite value fails every later read of the row.
        $this->assertNotFalse(
            json_encode($blob),
            'metadata_json must encode: ' . json_last_error_msg()
        );
    }

    public function testScoresWithinThePoint100BoundsSurviveUnharmed(): void
    {
        // Half-points, whole floats, ints and both bounds are real scores
        // (the ANL-19 law: raw value + its format are stored, not normalized).
        foreach ([8.5, 9.0, 9, 0, 0.0, 100, 100.0] as $score) {
            $blob = $this->watchlistBlobForEntry(['score' => $score]);

            $this->assertArrayHasKey('anilist_score', $blob, var_export($score, true) . ' is a valid score');
            $this->assertSame($score, $blob['anilist_score']);
            $this->assertNotFalse(json_encode($blob));
        }
    }

    // ---------------------------------------------------------------
    // S-anilist-009 / phlix-anilist-005 — anilist_score_format gated
    // through the enum whitelist at the write boundary
    // ---------------------------------------------------------------

    /**
     * @param mixed $scoreFormat Raw remote scoreFormat value
     *
     * @return array<string, mixed>
     */
    private function watchlistBlobForScoreFormat(mixed $scoreFormat): array
    {
        return $this->watchlistBlobForEntry([
            'score' => 8.5,
            'user' => ['mediaListOptions' => ['scoreFormat' => $scoreFormat]],
        ]);
    }

    public function testWellFormedScoreFormatsPassThroughTheGate(): void
    {
        foreach (['POINT_100', 'POINT_10_DECIMAL', 'POINT_5', 'POINT_3'] as $format) {
            $blob = $this->watchlistBlobForScoreFormat($format);

            $this->assertArrayHasKey('anilist_score_format', $blob, $format . ' is a legal enum value');
            $this->assertSame($format, $blob['anilist_score_format']);
            $this->assertNotFalse(json_encode($blob));
        }
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function poisonedScoreFormatProvider(): array
    {
        return [
            '1 MB control-char soup' => [str_repeat("\x00\x1B\x7F\u{202E}", 262144)],
            'embedded NUL' => ["POINT\x00_100"],
            'bidi override' => ["POINT_100\u{202E}"],
            'lowercase' => ['point_100'],
            'markup' => ['<script>'],
            'over the 64-char cap' => [str_repeat('A', 65)],
            'trailing newline' => ["POINT_100\n"],
            'empty string' => [''],
            'non-string array' => [['POINT_100']],
            'non-string int' => [100],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('poisonedScoreFormatProvider')]
    public function testPoisonedRemoteScoreFormatsAreDroppedFromTheBlob(mixed $scoreFormat): void
    {
        $blob = $this->watchlistBlobForScoreFormat($scoreFormat);

        // Null contributes nothing: the gap-fill merge never stores empty,
        // so the key is simply absent — nothing raw persists.
        $this->assertArrayNotHasKey('anilist_score_format', $blob);

        $this->assertNotFalse(
            json_encode($blob),
            'metadata_json must encode: ' . json_last_error_msg()
        );
    }

    public function testTheScoreSlotIsUnharmedByARejectedFormat(): void
    {
        // The gate is per-field: a poisoned format must not take the
        // well-formed score down with it.
        $blob = $this->watchlistBlobForScoreFormat("POINT\x00_100");

        $this->assertArrayHasKey('anilist_score', $blob);
        $this->assertSame(8.5, $blob['anilist_score']);
    }

    // ---------------------------------------------------------------
    // M-ANILIST-12 — not-found honors the null contract
    // ---------------------------------------------------------------

    public function testGetMediaByMalIdMapsGraphqlNotFoundToNull(): void
    {
        $http = new MockHttpClient([[
            'errors' => [['message' => 'Not found', 'status' => 404]],
        ]]);
        $api = new AniListApi($http, 'test-access-token', new NullLogger());

        $this->assertNull($api->getMediaByMalId(999999));
    }

    public function testGetMediaByIdMapsTransportHttp404ToNull(): void
    {
        // PG-165 rotation (w14L8): the transport now attaches the answering
        // status as TYPED data on the exception; the double simulates what
        // the real HttpClient throws — classification reads the status,
        // never the message prose.
        $http = new class implements HttpClientInterface {
            public function post(string $url, array $data, array $headers = []): array
            {
                throw new AniListApiException(
                    'AniList API returned HTTP 404: {"errors":[{"message":"Not found"}]}',
                    404,
                );
            }

            public function get(string $url, array $params = [], array $headers = []): array
            {
                throw new AniListApiException('unused');
            }
        };
        $api = new AniListApi($http, 'test-access-token', new NullLogger());

        $this->assertNull($api->getMediaById(1));
    }

    public function testRealApiErrorsStillThrowAfterTheNotFoundMapping(): void
    {
        $http = new MockHttpClient([[
            'errors' => [['message' => 'Internal server error']],
        ]]);
        $api = new AniListApi($http, 'test-access-token', new NullLogger());

        $this->expectException(AniListApiException::class);
        $api->getMediaById(1);
    }
}
