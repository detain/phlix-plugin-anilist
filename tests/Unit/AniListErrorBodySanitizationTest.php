<?php

/**
 * Remote error-body sanitization plus majors-space W94 paging/drain pins.
 *
 * ERA NOTE: the `M-ANILIST-NN` literals in this file are MAJORS-space queue
 * IDs (`.reviews/MAJORS_QUEUE.md`, repo anilist, batch W94). They collide on
 * purpose with the CLOSED minors-space items of the same numbers (and with
 * the minors batch tests AniListRemoteFieldBoundaryTest.php, AniListManifestTruthTest.php and AniListSyncProgressTest.php, whose "M-ANILIST-NN"
 * references mean the MINORS queue). The spaces are distinct item families;
 * this file documents only the majors cures.
 *
 * Covered here so far:
 * - M-ANILIST-04 (majors): a remote 4xx/5xx body may ride into an exception
 *   message — and from there verbatim into logs — only as a control-char
 *   stripped, newline-free, length-bounded excerpt.
 * - M-ANILIST-05 (majors): watchlist status fetching walks every page under
 *   a stable sort and a loud capped backstop, not just page 1 x 50.
 * - M-ANILIST-06 (majors): one drain-timer tick can never strand the queue —
 *   a throwing item is logged, dropped, and the walk re-arms.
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
use Phlix\Plugins\Metadata\AniList\AniListSettings;
use Phlix\Plugins\Metadata\AniList\HttpClient;
use Phlix\Plugins\Metadata\AniList\HttpClientInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AniListErrorBodySanitizationTest extends TestCase
{
    /**
     * Build an HttpClient whose transport is pinned to one canned response.
     *
     * @param array{status: int, body: string, retry_after?: string|null} $response
     */
    private function clientReturning(array $response): HttpClient
    {
        return new class ($response) extends HttpClient {
            /**
             * @param array{status: int, body: string, retry_after?: string|null} $canned
             */
            public function __construct(private array $canned)
            {
                parent::__construct(null);
            }

            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                return [
                    'status' => $this->canned['status'],
                    'body' => $this->canned['body'],
                    'retry_after' => $this->canned['retry_after'] ?? null,
                ];
            }

            protected function tick(): void
            {
            }
        };
    }

    public function testRemoteErrorBodyControlCharsAndNewlinesNeverReachTheMessage(): void
    {
        $body = "ERR\n\x1b[31mred alert\x00 next\x{202E}spoof\r\nforged entry";

        $client = $this->clientReturning(['status' => 400, 'body' => $body]);

        try {
            $client->post('https://graphql.anilist.co', []);
            $this->fail('expected AniListApiException for HTTP 400');
        } catch (AniListApiException $e) {
            $message = $e->getMessage();
        }

        $this->assertStringStartsWith('AniList API returned HTTP 400: ', $message);
        $this->assertStringNotContainsString("\n", $message, 'newline in a logged message forges log entries');
        $this->assertStringNotContainsString("\r", $message);
        $this->assertStringNotContainsString("\x1b", $message, 'ANSI escapes poison terminal log viewers');
        $this->assertStringNotContainsString("\x00", $message);
        $this->hasNoControlCharacters($message);
        // The printable content survives, collapsed onto one line.
        $this->assertStringContainsString('red alert', $message);
        $this->assertStringContainsString('forged entry', $message);
    }

    public function testRemoteErrorBodyIsLengthBoundedInTheMessage(): void
    {
        $body = str_repeat('A', 5_000);

        $client = $this->clientReturning(['status' => 500, 'body' => $body]);

        try {
            $client->post('https://graphql.anilist.co', []);
            $this->fail('expected AniListApiException for HTTP 500');
        } catch (AniListApiException $e) {
            $message = $e->getMessage();
        }

        $prefix = 'AniList API returned HTTP 500: ';
        $this->assertStringStartsWith($prefix, $message);
        $this->assertLessThanOrEqual(
            strlen($prefix) + 500 + strlen('[truncated]'),
            strlen($message),
            'the excerpt must respect the 500-character ceiling'
        );
        $this->assertStringEndsWith('[truncated]', $message, 'truncation must be visible');
    }

    public function testUnprintableOnlyBodyYieldsPlaceholderNotRawBytes(): void
    {
        $client = $this->clientReturning(['status' => 422, 'body' => "\x01\x02\n\r  "]);

        try {
            $client->post('https://graphql.anilist.co', []);
            $this->fail('expected AniListApiException for HTTP 422');
        } catch (AniListApiException $e) {
            $message = $e->getMessage();
        }

        $this->assertSame('AniList API returned HTTP 422: (no printable body)', $message);
    }

    public function testInvalidUtf8BodyFallsBackToPrintableAscii(): void
    {
        $body = "\xff\xfe garbage \x80\x81 payload";

        $client = $this->clientReturning(['status' => 400, 'body' => $body]);

        try {
            $client->post('https://graphql.anilist.co', []);
            $this->fail('expected AniListApiException for HTTP 400');
        } catch (AniListApiException $e) {
            $message = $e->getMessage();
        }

        $excerpt = substr($message, strlen('AniList API returned HTTP 400: '));
        $this->assertMatchesRegularExpression('/^[\x20-\x7E]*$/', $excerpt);
        $this->assertStringContainsString('garbage', $message);
    }

    public function testHttpStatusPrefixSurvivesForTheNotFoundContract(): void
    {
        // PG-165 (w14L8): the not-found classification moved to TYPED data
        // on the exception (the status rides httpStatus() now), but the
        // 'HTTP <status>' prefix stays in the message — it is what humans
        // read in the log line, and the sanitizer must never eat it.
        $client = $this->clientReturning(['status' => 404, 'body' => '{"errors":[{"message":"Not found"}]}']);

        try {
            $client->post('https://graphql.anilist.co', []);
            $this->fail('expected AniListApiException for HTTP 404');
        } catch (AniListApiException $e) {
            $this->assertStringContainsString('HTTP 404', $e->getMessage());
        }
    }

    // ------------------------------------------------ M-ANILIST-05 (majors) --

    /**
     * Build a plugin whose status fetch is served by canned pages.
     *
     * @param array<int, list<array<string, mixed>>> $pages page number => entries
     * @return array{0: AniListPlugin&object{microSleeps: list<float>}, 1: object{pagesRequested: list<int>, queries: list<string>}}
     */
    private function pluginWithPages(array $pages, ?RecordingAniListLogger $logger = null): array
    {
        $http = new class ($pages) implements HttpClientInterface {
            /** @var list<int> */
            public array $pagesRequested = [];

            /** @var list<string> */
            public array $queries = [];

            /**
             * @param array<int, list<array<array-key, mixed>>> $pages
             */
            public function __construct(private array $pages)
            {
            }

            /**
             * @param array<string, mixed> $data
             * @param array<string, string> $headers
             */
            public function post(string $url, array $data, array $headers = []): array
            {
                $variables = $data['variables'] ?? null;
                $rawPage = is_array($variables) ? ($variables['page'] ?? null) : null;
                $page = is_numeric($rawPage) ? (int) $rawPage : 0;
                $this->pagesRequested[] = $page;
                $query = $data['query'] ?? null;
                $this->queries[] = is_string($query) ? $query : '';

                return ['data' => ['Page' => ['mediaList' => $this->pages[$page] ?? []]]];
            }

            public function get(string $url, array $params = [], array $headers = []): array
            {
                return [];
            }
        };

        $settings = new AniListSettings(
            accessToken: 'token',
            username: 'testuser',
            syncEnabled: true,
        );
        $api = new AniListApi($http, 'token', new NullLogger());
        // Direct instantiation (the double's own no-op constructor skips the
        // real one): reflection would erase the anonymous type and the
        // microSleeps recorder below would be invisible to static analysis.
        $plugin = new class extends AniListPlugin {
            /** @var list<float> */
            public array $microSleeps = [];

            public function __construct()
            {
                // skip the real constructor: collaborators are seated per test
            }

            protected function budgetSlotPath(): ?string
            {
                return null; // ledger-off venue: pacing is pinned by the fake-clock
            }

            /**
             * phlix-anilist-043: fake-clock venue. The degraded pacing floor
             * is a real usleep(PAGE_SLEEP_BLOCK_CAP_SEC) per walked page, so a
             * cap-length walk slept ~5s in every test that merely exercises the
             * pagination SHAPE (microSleep() is the plugin's own seam for this,
             * phlix-anilist-040); recording it keeps the pacing signal
             * observable without the suite ever waiting.
             */
            protected function microSleep(float $seconds): void
            {
                $this->microSleeps[] = $seconds;
            }
        };
        $p = new \ReflectionProperty(AniListPlugin::class, 'settings');
        $p->setAccessible(true);
        $p->setValue($plugin, $settings);
        $p = new \ReflectionProperty(AniListPlugin::class, 'enabled');
        $p->setAccessible(true);
        $p->setValue($plugin, true);
        $p = new \ReflectionProperty(AniListPlugin::class, 'api');
        $p->setAccessible(true);
        $p->setValue($plugin, $api);
        $p = new \ReflectionProperty(AniListPlugin::class, 'logger');
        $p->setAccessible(true);
        $p->setValue($plugin, $logger ?? new NullLogger());

        return [$plugin, $http];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fullPage(int $perPage): array
    {
        $entries = [];
        for ($i = 0; $i < $perPage; $i++) {
            $entries[] = ['media' => ['id' => $i, 'idMal' => 1000 + $i]];
        }

        return $entries;
    }

    public function testSyncStatusListWalksEveryPageUntilAShortPage(): void
    {
        // 50 entries on page 1 (= perPage, more may follow) and 2 on page 2
        // (short page = end of list). The fetch must ask for exactly [1, 2].
        [$plugin, $http] = $this->pluginWithPages([1 => $this->fullPage(50), 2 => $this->fullPage(2)]);

        $m = new \ReflectionMethod($plugin, 'syncStatusList');
        $m->setAccessible(true);
        $m->invoke($plugin, 'testuser', 'CURRENT');

        $this->assertSame([1, 2], $http->pagesRequested, 'a full page must be followed by the next page');
    }

    public function testSyncStatusListStopsAfterTheFirstEmptyPage(): void
    {
        [$plugin, $http] = $this->pluginWithPages([1 => $this->fullPage(50), 2 => $this->fullPage(50), 3 => []]);

        $m = new \ReflectionMethod($plugin, 'syncStatusList');
        $m->setAccessible(true);
        $m->invoke($plugin, 'testuser', 'CURRENT');

        $this->assertSame([1, 2, 3], $http->pagesRequested);
    }

    public function testSyncStatusListCapsPaginationAndWarnsLoudly(): void
    {
        $ref = new \ReflectionClass(AniListPlugin::class);
        $constant = $ref->getConstant('MAX_SYNC_PAGES');
        if (!is_numeric($constant)) {
            $this->fail('MAX_SYNC_PAGES must be a numeric literal');
        }

        $cap = (int) $constant;
        $this->assertGreaterThan(0, $cap);

        $pages = [];
        for ($p = 1; $p <= $cap + 1; $p++) {
            $pages[$p] = $this->fullPage(50);
        }

        $logger = new RecordingAniListLogger();
        [$plugin, $http] = $this->pluginWithPages($pages, $logger);

        $m = new \ReflectionMethod($plugin, 'syncStatusList');
        $m->setAccessible(true);
        $m->invoke($plugin, 'testuser', 'CURRENT');

        $this->assertCount($cap, $http->pagesRequested, 'pagination must stop at the documented cap');
        $this->assertTrue(
            $logger->hasRecord('warning', 'pagination cap'),
            'hitting the cap must be a loud, visible truncation — never a silent one'
        );

        // phlix-anilist-043: the walk's pacing is observable on the fake
        // clock — every page boundary after the first waits, each degraded
        // block clamped to the documented floor (never the full interval).
        $floorConst = $ref->getConstant('PAGE_SLEEP_BLOCK_CAP_SEC');
        $this->assertIsFloat($floorConst, 'PAGE_SLEEP_BLOCK_CAP_SEC must be a float literal');
        $floor = $floorConst;
        $this->assertGreaterThan(0.0, $floor, 'PAGE_SLEEP_BLOCK_CAP_SEC must be a positive literal');
        $this->assertCount($cap - 1, $plugin->microSleeps, 'every page boundary after the first must pace');
        foreach ($plugin->microSleeps as $slept) {
            $this->assertSame($floor, $slept, 'the degraded pacing block is the cap, never more');
        }
    }

    public function testAnimeListQueryCarriesAStableSortForPaging(): void
    {
        // Unstable ordering across pages silently duplicates or drops entries
        // while walking; the walk is only sound with a fixed order.
        [$plugin, $http] = $this->pluginWithPages([1 => []]);

        $m = new \ReflectionMethod($plugin, 'syncStatusList');
        $m->setAccessible(true);
        $m->invoke($plugin, 'testuser', 'CURRENT');

        $this->assertCount(1, $http->queries);
        $this->assertStringContainsString('mediaList(userName: $userName', $http->queries[0]);
        $this->assertStringContainsString('sort: [MEDIA_ID]', $http->queries[0]);
    }

    // ------------------------------------------------ M-ANILIST-06 (majors) --

    public function testDrainTickRequeuesThrowingItemAndKeepsChainArmed(): void
    {
        // The drain timer is one-shot: it re-arms itself at the END of the
        // tick callback. A throwing item (findById faulting inside
        // enrichMediaItem) escaping the callback would burn the spent timer
        // without re-arming and strand every queued item behind it until some
        // unrelated event happened to re-arm (M-ANILIST-06). Under the
        // requeue-before-pop law (phlix-anilist-011) the faulting head is
        // LOGGED, billed one attempt, and stays at the head for a bounded
        // retry — it is no longer silently dropped after one dial. The
        // ledger seam is pinned off so the dial itself stays deterministic.
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'X',
            'type' => 'episode',
            'path' => '/x.mkv',
            'metadata' => ['mal_id' => 1],
        ];
        $repo->findFailIds = ['m1'];

        $logger = new RecordingAniListLogger();
        $plugin = new class (
            new AniListSettings(accessToken: 'token', username: 'user', syncEnabled: true),
            $logger,
        ) extends AniListPlugin {
            protected function budgetSlotPath(): ?string
            {
                return null;
            }
        };
        $p = new \ReflectionProperty(AniListPlugin::class, 'enabled');
        $p->setAccessible(true);
        $p->setValue($plugin, true);
        $p = new \ReflectionProperty(AniListPlugin::class, 'itemRepository');
        $p->setAccessible(true);
        $p->setValue($plugin, $repo);
        $p = new \ReflectionProperty(AniListPlugin::class, 'enrichQueue');
        $p->setAccessible(true);
        $p->setValue($plugin, ['m1' => true, 'm2' => true]);

        $m = new \ReflectionMethod($plugin, 'onDrainTick');
        $m->setAccessible(true);
        $m->invoke($plugin); // must not throw

        $this->assertTrue(
            $logger->hasRecord('warning', 'AniList: enrichment dial failed; item stays queued for bounded retry'),
            'the faulting item must be logged, not swallowed'
        );

        $this->assertSame(
            ['m1' => true],
            $p->getValue($plugin),
            'the poison head survives its first failure (requeue-before-pop); the batch page '
            . 'also visited m2, whose absent row drains that item as completed'
        );

        $attempts = new \ReflectionProperty(AniListPlugin::class, 'enrichAttempts');
        $attempts->setAccessible(true);
        $this->assertSame(
            ['m1' => 1],
            $attempts->getValue($plugin),
            'the failed dial bills exactly one attempt'
        );

        $this->assertTrue(
            $logger->hasRecord('debug', 'timer unavailable'),
            'the tick must ATTEMPT re-arm while backlog remains'
        );
    }

    /**
     * Assert the message carries no C0/C1 control characters at all
     * (tab/LF/CR included — this is a one-line log payload).
     */
    private function hasNoControlCharacters(string $message): void
    {
        $this->assertSame(
            0,
            preg_match('/[\x00-\x1F\x7F\x{0080}-\x{009F}]/u', $message) ?: 0,
            'exception message must be control-character free'
        );
    }
}
