<?php

/**
 * ANL-S2: single-syncer flock election per tick + page-walk pacing.
 * ANL-S20 (phlix-anilist-027, phlix-anilist-053): the election's hardened
 * life — private 0700 per-UID directory (offline temp-fs seam here), salted
 * path option, mode/owner verification before flocking, branch-distinguishing
 * fail-open/fail-closed policy logs, and unlink-on-release/disable so no
 * lock residue outlives the tick.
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
    private const SALT_ENV = 'PHLIX_ANILIST_LOCK_SALT';
    private const FAIL_CLOSED_ENV = 'PHLIX_ANILIST_ELECTION_FAIL_CLOSED';

    /** @var list<string> scratch election dirs created by this test class */
    private array $scratchDirs = [];

    protected function tearDown(): void
    {
        // Leave the environment exactly as the suite found it: the salt and
        // policy seams are read via getenv(), and putenv() is process-wide.
        putenv(self::SALT_ENV);
        putenv(self::FAIL_CLOSED_ENV);

        foreach ($this->scratchDirs as $dir) {
            $this->rrmdir($dir);
        }
        $this->scratchDirs = [];
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            @unlink($dir);

            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $path = $dir . '/' . $entry;
                is_dir($path) ? $this->rrmdir($path) : @unlink($path);
            }
        }

        @rmdir($dir);
    }

    /**
     * Fresh private temp-fs seam for one test: the plugin's election
     * directory is pinned to a scratch subdir of the system temp dir, so
     * pins never touch (or depend on) the real shared election namespace.
     */
    private function newScratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/anilist-s20-' . bin2hex(random_bytes(6));
        $this->scratchDirs[] = $dir;

        return $dir;
    }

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

    /**
     * Plugin whose election lives in a scratch temp-fs seam (null = default
     * real election dir, used only by the pure path-derivation pins which
     * create nothing).
     */
    private function plugin(AniListApi $api, ?object $logger = null, ?string $lockDir = null): AniListPlugin
    {
        $plugin = $lockDir === null
            ? new class extends AniListPlugin {
                /** @var list<float> */
                public array $sleeps = [];

                protected function pageSleep(float $seconds): void
                {
                    $this->sleeps[] = $seconds;
                }
            }
            : new class($lockDir) extends AniListPlugin {
                /** @var list<float> */
                public array $sleeps = [];

                public function __construct(private string $electedDir)
                {
                    parent::__construct();
                }

                protected function pageSleep(float $seconds): void
                {
                    $this->sleeps[] = $seconds;
                }

                protected function syncLockDir(): string
                {
                    return $this->electedDir;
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

    private function lockPath(AniListPlugin $plugin): string
    {
        return (new \ReflectionMethod($plugin, 'syncLockPath'))->invoke($plugin);
    }

    /**
     * @param list<array{0: string, 1: string, 2: array<string, mixed>}> $records
     *
     * @return list<string>
     */
    private function warningsMatching(array $records, string $needle): array
    {
        return array_values(array_map(
            static fn (array $r): string => $r[1],
            array_filter($records, static fn (array $r): bool => $r[0] === 'warning' && str_contains($r[1], $needle))
        ));
    }

    public function test_tick_is_skipped_when_another_worker_holds_the_election(): void
    {
        $dir = $this->newScratchDir();
        $api = $this->api(0);
        $plugin = $this->plugin($api, null, $dir);

        // A sibling-shaped rival holds the election: create the file the
        // same way the production law does (0600 via 0077 umask) and flock
        // it — the loss must route to the NULL branch (quiet skip), never
        // to the false/policy branch.
        @mkdir($dir, 0700, true);
        $path = $this->lockPath($plugin);
        $previousUmask = umask(0077);
        $other = fopen($path, 'c');
        umask($previousUmask);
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

        // Release law changed under S20: the winner's own tick unlinks the
        // name at release, so the retry election re-creates it. The rival's
        // handle is closed above; the fresh open cannot meet a lock.
        $m->invoke($plugin);
        $this->assertSame(5, $api->listCalls, 'winner walks all five statuses');
    }

    public function test_lock_is_released_and_unlinked_after_the_tick(): void
    {
        $dir = $this->newScratchDir();
        $plugin = $this->plugin($this->api(0), null, $dir);
        (new \ReflectionMethod($plugin, 'runScheduledSync'))->invoke($plugin);

        $path = $this->lockPath($plugin);
        $this->assertFileDoesNotExist($path, 'release unlinks the name — zero between-tick residue (phlix-anilist-053)');

        $h = fopen($path, 'c');
        $this->assertNotFalse($h);
        $this->assertTrue(flock($h, LOCK_EX | LOCK_NB), 'election lock must be free after the tick');
        fclose($h);
        @unlink($path);
    }

    public function test_fail_open_election_proceeds_once_per_cycle_with_a_visible_warning(): void
    {
        $dir = $this->newScratchDir();
        @mkdir($dir, 0700, true);
        // Plant a DIRECTORY where the lockfile belongs: fopen() cannot
        // succeed (EISDIR) and the branch-distinguishing false path runs —
        // the exact "fopen fails → every worker proceeds" vector of
        // phlix-anilist-027, now with a policy and a log.
        $this->assertTrue(mkdir($this->lockPath($this->plugin($this->api(0), null, $dir))));

        $api = $this->api(0);
        $logger = $this->recorder();
        $plugin = $this->plugin($api, $logger, $dir);
        $tick = new \ReflectionMethod($plugin, 'runScheduledSync');

        $tick->invoke($plugin);
        $this->assertSame(5, $api->listCalls, 'fail-OPEN default: the tick still syncs');

        $tick->invoke($plugin);
        $this->assertSame(10, $api->listCalls, 'fail-open keeps syncing every tick (the multiplication is the point of the warning)');

        $opens = $this->warningsMatching($logger->records, 'fails OPEN');
        $this->assertCount(1, $opens, 'the multiplication is announced exactly once per enable cycle');
        $this->assertStringContainsString(self::FAIL_CLOSED_ENV, $opens[0], 'the cure is named in the warning');
        $this->assertCount(0, $this->warningsMatching($logger->records, 'fail-CLOSED'), 'branch logs are mutually exclusive');
    }

    public function test_fail_closed_policy_flag_skips_the_tick(): void
    {
        $dir = $this->newScratchDir();
        @mkdir($dir, 0700, true);
        $this->assertTrue(mkdir($this->lockPath($this->plugin($this->api(0), null, $dir))));

        putenv(self::FAIL_CLOSED_ENV . '=1');

        $api = $this->api(0);
        $logger = $this->recorder();
        $plugin = $this->plugin($api, $logger, $dir);

        (new \ReflectionMethod($plugin, 'runScheduledSync'))->invoke($plugin);

        $this->assertSame(0, $api->listCalls, 'fail-CLOSED: no sync on a broken election path');
        $this->assertCount(1, $this->warningsMatching($logger->records, 'fail-CLOSED'));
        $this->assertCount(0, $this->warningsMatching($logger->records, 'fails OPEN'), 'branch logs are mutually exclusive');
    }

    public function test_planted_foreign_mode_lockfile_is_refused_before_flocking(): void
    {
        $dir = $this->newScratchDir();
        @mkdir($dir, 0700, true);

        $api = $this->api(0);
        $logger = $this->recorder();
        $plugin = $this->plugin($api, $logger, $dir);

        // Attacker-style plant as far as an offline same-UID test can go: a
        // pre-existing file with permissive mode. (The foreign-OWNER channel
        // of the same check needs a second UID and cannot be simulated
        // here — it is belt-and-braces on the mode channel.) The law must
        // refuse the file rather than flock through someone else's plant,
        // so the plant never grants suppression: the false branch fires.
        $path = $this->lockPath($plugin);
        $plant = fopen($path, 'c');
        $this->assertNotFalse($plant);
        fclose($plant);
        $this->assertTrue(chmod($path, 0644));

        (new \ReflectionMethod($plugin, 'runScheduledSync'))->invoke($plugin);

        $this->assertCount(1, $this->warningsMatching($logger->records, 'refused — unexpected mode'), 'the tamper is reported');
        $this->assertSame(5, $api->listCalls, 'default fail-open still syncs — visibly, after the refusal');

        // Same plant under the operator's fail-closed flag: the tick burns,
        // the plant does not win quietly in ANY mode.
        putenv(self::FAIL_CLOSED_ENV . '=1');
        $plugin2 = $this->plugin($api, $logger, $dir);
        $ticksBefore = $api->listCalls;
        (new \ReflectionMethod($plugin2, 'runScheduledSync'))->invoke($plugin2);
        $this->assertSame($ticksBefore, $api->listCalls, 'fail-closed refuses to sync through the plant too');
        $this->assertCount(1, $this->warningsMatching($logger->records, 'fail-CLOSED'));
    }

    public function test_disable_sweeps_lock_residue(): void
    {
        $dir = $this->newScratchDir();
        @mkdir($dir, 0700, true);
        $plugin = $this->plugin($this->api(0), null, $dir);
        $path = $this->lockPath($plugin);

        // Residue as a disable-between-acquire-and-release (or crashed
        // finally) would leave it: a name present on disk.
        $handle = fopen($path, 'c');
        $this->assertNotFalse($handle);
        $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));

        $plugin->onDisable();

        $this->assertFileDoesNotExist($path, 'onDisable() sweeps election-lock residue (phlix-anilist-053)');
        // The swept name was the sibling's live lock; flock survives unlink,
        // and the handle is ours to close:
        flock($handle, LOCK_UN);
        fclose($handle);
    }

    public function test_election_dir_is_private_per_uid_and_salt_segmented(): void
    {
        // Pure path-derivation pins on the DEFAULT (non-overridden) seam —
        // they create nothing, so the shared temp namespace is untouched.
        $plain = $this->plugin($this->api(0));

        $dir = (new \ReflectionMethod($plain, 'syncLockDir'))->invoke($plain);
        $uid = getmyuid();
        $this->assertStringContainsString(
            $uid === false ? 'phlix-anilist-shared' : 'phlix-anilist-' . $uid,
            $dir,
            'the directory segment is per-UID (cross-UID pre-creation is what the 0700 dir defends)'
        );

        $legacyShape = sys_get_temp_dir() . '/phlix-anilist-sync-' . hash('sha256', 'elect-user') . '.lock';
        $this->assertNotSame($legacyShape, $this->lockPath($plain), 'the lock no longer sits in world-visible /tmp under a username-derived name');

        putenv(self::SALT_ENV . '=scout-7' . bin2hex(random_bytes(4)));
        $salted = (new \ReflectionMethod($plain, 'syncLockDir'))->invoke($plain);
        $expected = substr(hash('sha256', (string) getenv(self::SALT_ENV)), 0, 16);
        $this->assertStringContainsString('-' . $expected, $salted, 'the salt rides into the path as a digest segment');
        $this->assertStringStartsWith($dir, $salted, 'salt only extends the per-UID dir');
        $this->assertStringNotContainsString('scout-7', $salted, 'the raw salt value never appears in the path');

        putenv(self::SALT_ENV);
        $unsalted = (new \ReflectionMethod($plain, 'syncLockDir'))->invoke($plain);
        $this->assertSame($dir, $unsalted, 'unset salt restores the unsegmented per-UID dir');
    }
}
