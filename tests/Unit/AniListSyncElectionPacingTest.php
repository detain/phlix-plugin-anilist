<?php

/**
 * ANL-S2: single-syncer flock election per tick + page-walk pacing.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Media\Library\ItemRepository;
use Phlix\Plugins\Metadata\AniList\AniListApi;
use Phlix\Plugins\Metadata\AniList\AniListPlugin;
use Phlix\Plugins\Metadata\AniList\AniListSettings;
use Phlix\Plugins\Metadata\AniList\HttpClientInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AniListSyncElectionPacingTest extends TestCase
{
    private function api(int $fullPages, ?\Closure $onFetch = null): AniListApi
    {
        return new class($fullPages, $onFetch) extends AniListApi {
            public int $listCalls = 0;

            public function __construct(private int $fullPages, private ?\Closure $onFetch)
            {
                parent::__construct(new class implements HttpClientInterface {
                    public function post(string $url, array $data, array $headers = []): array
                    {
                        throw new \LogicException('unused');
                    }

                    public function get(string $url, array $params = [], array $headers = []): array
                    {
                        throw new \LogicException('unused');
                    }
                }, 'test-token', new NullLogger());
            }

            public function getUserAnimeList(string $username, ?string $status = null, int $page = 1, int $perPage = 50): array
            {
                $this->listCalls++;
                if ($this->onFetch !== null) {
                    ($this->onFetch)($page);
                }
                if ($status !== 'CURRENT' || $page > $this->fullPages) {
                    return [];
                }

                return array_fill(0, $perPage, ['media' => ['id' => 1]]);
            }
        };
    }

    /**
     * Recording PSR-3 sink: [level, message, context] rows for the walk law.
     *
     * @return NullLogger&object{records: list<array{0: string, 1: string, 2: array<string, mixed>}>}
     */
    private function recorder(): object
    {
        return new class extends NullLogger {
            /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
            public array $records = [];

            public function warning(string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['warning', (string) $message, $context];
            }

            public function info(string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['info', (string) $message, $context];
            }
        };
    }

    /**
     * A gate killer fired at a fetch boundary, mimicking the reconfigure/
     * disable that can run while a walk is yielded mid-page on a resident
     * worker (the phlix-anilist-015 vector).
     */
    private function closeMasterGate(AniListPlugin $plugin): \Closure
    {
        return static function () use ($plugin): void {
            (new \ReflectionProperty(AniListPlugin::class, 'enabled'))->setValue($plugin, false);
        };
    }

    private function clearToken(AniListPlugin $plugin): \Closure
    {
        return static function () use ($plugin): void {
            (new \ReflectionProperty(AniListPlugin::class, 'settings'))->setValue(
                $plugin,
                new AniListSettings(accessToken: null, username: 'elect-user', syncEnabled: true)
            );
        };
    }

    private function plugin(AniListApi $api, ?object $logger = null): AniListPlugin
    {
        $plugin = new class extends AniListPlugin {
            /** @var list<float> */
            public array $sleeps = [];

            protected function pageSleep(float $seconds): void
            {
                $this->sleeps[] = $seconds;
            }
        };
        $set = function (string $n, mixed $v) use ($plugin): void {
            $r = new \ReflectionProperty(AniListPlugin::class, $n);
            $r->setValue($plugin, $v);
        };
        $set('settings', new AniListSettings(accessToken: 'test-token', username: 'elect-user', syncEnabled: true));
        $set('enabled', true);
        $set('api', $api);
        $set('logger', $logger ?? new NullLogger());
        $set('itemRepository', new ItemRepository());

        return $plugin;
    }

    private function lockPath(): string
    {
        return sys_get_temp_dir() . '/phlix-anilist-sync-' . hash('sha256', 'elect-user') . '.lock';
    }

    public function test_tick_is_skipped_when_another_worker_holds_the_election(): void
    {
        $api = $this->api(0);
        $plugin = $this->plugin($api);

        $other = fopen($this->lockPath(), 'c');
        $this->assertNotFalse($other);
        $this->assertTrue(flock($other, LOCK_EX | LOCK_NB));

        try {
            $m = new \ReflectionMethod($plugin, 'runScheduledSync');
            $m->invoke($plugin);
            $this->assertSame(0, $api->listCalls, 'loser of the election must not walk the list');
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }

        $m->invoke($plugin);
        $this->assertSame(5, $api->listCalls, 'winner walks all five statuses');
    }

    public function test_lock_is_released_after_the_tick(): void
    {
        $plugin = $this->plugin($this->api(0));
        (new \ReflectionMethod($plugin, 'runScheduledSync'))->invoke($plugin);

        $h = fopen($this->lockPath(), 'c');
        $this->assertNotFalse($h);
        $this->assertTrue(flock($h, LOCK_EX | LOCK_NB), 'election lock must be free after the tick');
        fclose($h);
    }

    public function test_pages_are_paced_between_fetches(): void
    {
        $api = $this->api(3);
        $plugin = $this->plugin($api);

        (new \ReflectionMethod($plugin, 'syncStatusList'))->invoke($plugin, 'elect-user', 'CURRENT');

        // pages 1-3 full, page 4 empty: 4 fetches, 3 pauses, none before the first.
        $this->assertSame(4, $api->listCalls);
        $this->assertSame([0.7, 0.7, 0.7], $plugin->sleeps);
    }

    public function test_in_flight_walk_aborts_before_the_next_page_when_the_master_gate_closes(): void
    {
        $logger = $this->recorder();
        $kill = null;
        $api = $this->api(10, function (int $page) use (&$kill): void {
            if ($page === 2 && $kill !== null) {
                ($kill)();
            }
        });
        $plugin = $this->plugin($api, $logger);
        $kill = $this->closeMasterGate($plugin);

        (new \ReflectionMethod($plugin, 'runScheduledSync'))->invoke($plugin);

        // page 1 + page 2 were fetched while the gate was open; the page-3
        // checkpoint sees the closed gate and the stale client never dials.
        $this->assertSame(2, $api->listCalls);
        $this->assertSame([0.7], $plugin->sleeps, 'the checkpoint precedes pacing on the aborted boundary');

        $warnings = array_values(array_filter($logger->records, static fn (array $r): bool => $r[0] === 'warning'));
        $this->assertCount(1, $warnings, 'exactly one abort report, and the later statuses never started');
        $this->assertStringContainsString('aborted at the page checkpoint', $warnings[0][1]);
        $this->assertSame('CURRENT', $warnings[0][2]['status']);
        $this->assertSame(3, $warnings[0][2]['page']);

        foreach ($logger->records as [$level, $message]) {
            if ($level === 'info') {
                $this->assertStringNotContainsString('completed', $message, 'a partial pass must not claim completion');
            }
        }
    }

    public function test_in_flight_walk_aborts_when_the_token_is_cleared_mid_walk(): void
    {
        $logger = $this->recorder();
        $kill = null;
        $api = $this->api(10, function (int $page) use (&$kill): void {
            if ($page === 1 && $kill !== null) {
                ($kill)();
            }
        });
        $plugin = $this->plugin($api, $logger);
        $kill = $this->clearToken($plugin);

        (new \ReflectionMethod($plugin, 'runScheduledSync'))->invoke($plugin);

        $this->assertSame(1, $api->listCalls, 'no page of any status may dial with the cleared token');
        $this->assertSame([], $plugin->sleeps);

        $warnings = array_values(array_filter($logger->records, static fn (array $r): bool => $r[0] === 'warning'));
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('aborted at the page checkpoint', $warnings[0][1]);
        $this->assertSame(2, $warnings[0][2]['page']);
    }

    public function test_the_completed_line_still_logs_while_the_gate_stays_open(): void
    {
        $logger = $this->recorder();
        $api = $this->api(0);
        $plugin = $this->plugin($api, $logger);

        (new \ReflectionMethod($plugin, 'runScheduledSync'))->invoke($plugin);

        $this->assertSame(5, $api->listCalls, 'the untouched walk still covers all five statuses');
        $messages = array_map(static fn (array $r): string => $r[1], $logger->records);
        $this->assertContains('AniList: watchlist sync completed', $messages);
        foreach ($messages as $message) {
            $this->assertStringNotContainsString('aborted at the page checkpoint', $message);
        }
    }
}
