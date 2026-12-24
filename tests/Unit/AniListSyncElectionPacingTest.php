<?php

/**
 * ANL-S2: single-syncer flock election per tick + page-walk pacing.
 * The pacing pin (ANL-S2/d4dcc45) and the mid-walk checkpoint-abort pins
 * (phlix-anilist-015/S-anilist-13) live in this file — an election rewrite
 * must carry them, not drop them.
 * ANL-S20 (phlix-anilist-027, phlix-anilist-053): the election's hardened
 * life — private 0700 per-UID directory (offline temp-fs seam here), salted
 * path option, directory+file mode/owner verification before flocking,
 * branch-distinguishing fail-open/fail-closed policy logs, and
 * unlink-on-release/disable so no lock residue outlives the tick.
 * ANL-S12 (phlix-anilist-011): the shared per-account BUDGET SLOT lives in
 * the same private directory — every walk page passes a claim, a contended
 * account stretches the page pacing, and a walk starved past the cap aborts
 * at the page seam exactly like the configuration checkpoint does.
 * ANL-S13 (phlix-anilist-007): the budget claim's lock spin is gated on the
 * transport regime — a yielding runtime retries cooperatively to the
 * ceiling, a non-yielding host gets ONE non-blocking try and an immediate
 * degrade (never the old ~100 ms blocking usleep spin) — and a sustained
 * fail-open streak re-announces on a cadence instead of latching silent
 * for the rest of the enable cycle.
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
use Phlix\Plugins\Metadata\AniList\HttpClientInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AniListSyncElectionPacingTest extends TestCase
{
    private const SALT_ENV = 'PHLIX_ANILIST_LOCK_SALT';
    private const FAIL_CLOSED_ENV = 'PHLIX_ANILIST_ELECTION_FAIL_CLOSED';

    /** @var list<string> scratch election dirs created by this test class */
    private array $scratchDirs = [];

    /** Whether this test registered the counting phlixcount:// wrapper. */
    private bool $wrapperRegistered = false;

    protected function tearDown(): void
    {
        // Leave the environment exactly as the suite found it: the salt and
        // policy seams are read via getenv(), and putenv() is process-wide.
        putenv(self::SALT_ENV);
        putenv(self::FAIL_CLOSED_ENV);

        // A leaked phlixcount:// would keep resolving paths for every later
        // test — the protocol table is process-wide like the env vars.
        $this->stopCounting();

        foreach ($this->scratchDirs as $dir) {
            $this->rrmdir($dir);
        }
        $this->scratchDirs = [];
    }

    /**
     * Point the counting pass-through at this test's scratch election dir
     * (see {@see CountingElectionWrapper}): the plugin seam addresses the
     * base through phlixcount://, so production's own fopen() of a cursor or
     * slot path is the op being counted. Idempotent within a test.
     */
    private function countElectionDir(): void
    {
        if ($this->wrapperRegistered) {
            return;
        }

        $this->assertTrue(
            stream_wrapper_register(CountingElectionWrapper::PROTO, CountingElectionWrapper::class, \STREAM_IS_URL),
            'the counting wrapper must register'
        );
        $this->wrapperRegistered = true;
        CountingElectionWrapper::$reads = 0;
        CountingElectionWrapper::$writes = 0;
    }

    private function stopCounting(): void
    {
        if (!$this->wrapperRegistered) {
            return;
        }

        $this->assertTrue(stream_wrapper_unregister(CountingElectionWrapper::PROTO));
        $this->wrapperRegistered = false;
    }

    /**
     * Strip the phlixcount:// scheme so a pin can plant or inspect the REAL
     * file behind the counted seam — the counting is about what PRODUCTION
     * reads, never about how the fixture writes.
     */
    private function unwrapElectionPath(string $path): string
    {
        $prefix = CountingElectionWrapper::PROTO . '://';
        if (!str_starts_with($path, $prefix)) {
            $this->fail('the counted seam must address the election base through ' . $prefix);
        }

        return substr($path, strlen($prefix));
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

    private function api(int $fullPages, ?\Closure $onFetch = null): ElectionListApi
    {
        return new ElectionListApi($fullPages, $onFetch);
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
     *
     * $watermarkNow pins the walk's watermark clock (anilist-067) so a scenario
     * that also asserts freshness can reuse ONE clock read on both sides of the
     * ±2 s window instead of reading the wall clock twice.
     */
    /**
     * @return ElectionPlainSpyPlugin|ElectionScratchSpyPlugin
     */
    private function plugin(AniListApi $api, ?object $logger = null, ?string $lockDir = null, ?int $watermarkNow = null): AniListPlugin
    {
        $plugin = $lockDir === null
            ? new ElectionPlainSpyPlugin()
            : new ElectionScratchSpyPlugin($lockDir);
        $plugin->fakeWatermarkNow = $watermarkNow;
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
        $path = (new \ReflectionMethod($plugin, 'syncLockPath'))->invoke($plugin);

        if (!is_string($path)) {
            $this->fail(sprintf('syncLockPath() must return a string, got %s', get_debug_type($path)));
        }

        return $path;
    }

    /**
     * Typed boundary for reflection string reads consumed by the assertString*
     * family — narrowing happens with a real is_string check.
     *
     * @return non-empty-string
     */
    private function invokeString(AniListPlugin $plugin, string $method): string
    {
        $value = (new \ReflectionMethod($plugin, $method))->invoke($plugin);

        if (!is_string($value) || $value === '') {
            $this->fail(sprintf('%s() must return a non-empty string, got %s', $method, get_debug_type($value)));
        }

        return $value;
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
        /** @var \Closure|null $kill */
        $kill = null;
        $api = $this->api(10, function (int $page) use (&$kill): void {
            if ($page === 2 && $kill !== null) {
                ($kill)();
            }
        });
        // Scratch election seam: the walk runs under a real lock the same way
        // production does, without touching the shared temp namespace.
        $plugin = $this->plugin($api, $logger, $this->newScratchDir());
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
        /** @var \Closure|null $kill */
        $kill = null;
        $api = $this->api(10, function (int $page) use (&$kill): void {
            if ($page === 1 && $kill !== null) {
                ($kill)();
            }
        });
        $plugin = $this->plugin($api, $logger, $this->newScratchDir());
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
        $plugin = $this->plugin($api, $logger, $this->newScratchDir());

        (new \ReflectionMethod($plugin, 'runScheduledSync'))->invoke($plugin);

        $this->assertSame(5, $api->listCalls, 'the untouched walk still covers all five statuses');
        $messages = array_map(static fn (array $r): string => $r[1], $logger->records);
        $this->assertContains('AniList: watchlist sync completed', $messages);
        foreach ($messages as $message) {
            $this->assertStringNotContainsString('aborted at the page checkpoint', $message);
        }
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

    public function test_fail_closed_env_parses_any_value_except_unset_empty_or_zero(): void
    {
        // S-anilist-026 (anilist-049): the README's Election lock section
        // states the parse rule in words — any value other than unset,
        // empty, or '0' fails closed — so this pin holds code and doc to
        // the same sentence. A strict '1'-only parse would make the doc
        // lie in the other direction; whichever way the rule moves, the
        // doc and this test move together.
        foreach (['1', 'true', 'yes', '2'] as $value) {
            $dir = $this->newScratchDir();
            @mkdir($dir, 0700, true);
            $this->assertTrue(mkdir($this->lockPath($this->plugin($this->api(0), null, $dir))));

            putenv(self::FAIL_CLOSED_ENV . '=' . $value);

            $api = $this->api(0);
            $logger = $this->recorder();
            $plugin = $this->plugin($api, $logger, $dir);
            (new \ReflectionMethod($plugin, 'runScheduledSync'))->invoke($plugin);

            $this->assertSame(
                0,
                $api->listCalls,
                "'{$value}' parses as fail-CLOSED — the README says any value other than unset, empty, or '0'"
            );
            $this->assertCount(1, $this->warningsMatching($logger->records, 'fail-CLOSED'));
        }

        foreach (['0', ''] as $value) {
            $dir = $this->newScratchDir();
            @mkdir($dir, 0700, true);
            $this->assertTrue(mkdir($this->lockPath($this->plugin($this->api(0), null, $dir))));

            putenv(self::FAIL_CLOSED_ENV . '=' . $value);

            $api = $this->api(0);
            $logger = $this->recorder();
            $plugin = $this->plugin($api, $logger, $dir);
            (new \ReflectionMethod($plugin, 'runScheduledSync'))->invoke($plugin);

            $this->assertSame(
                5,
                $api->listCalls,
                "'{$value}' stays fail-OPEN — the README names unset, empty and '0' as the open values"
            );
            $this->assertCount(0, $this->warningsMatching($logger->records, 'fail-CLOSED'));
        }

        putenv(self::FAIL_CLOSED_ENV);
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

    public function test_planted_group_world_election_dir_is_refused_before_the_lockfile(): void
    {
        $dir = $this->newScratchDir();
        $this->assertTrue(mkdir($dir, 0700, true));
        // Plant a group/world-writable election DIRECTORY: the 0700 private
        // dir law must refuse the base itself, before any lockfile is
        // opened. chmod post-mkdir defeats the process umask so the plant
        // is real in every venue (mkdir(0777) under a 077 umask would
        // silently land 0700 and not convict anything).
        $this->assertTrue(chmod($dir, 0777));

        $api = $this->api(0);
        $logger = $this->recorder();
        $plugin = $this->plugin($api, $logger, $dir);

        (new \ReflectionMethod($plugin, 'runScheduledSync'))->invoke($plugin);

        // DIR-specific needle: the file branch says 'lockfile refused' and
        // the fail-open notice says 'Check the lock directory ...' without
        // 'refused', so only the directory refusal can match here — the
        // two hardening branches keep distinguishable identities.
        $refused = $this->warningsMatching($logger->records, 'lock directory refused');
        $this->assertCount(1, $refused, 'the directory tamper is reported, once');
        $this->assertStringContainsString($dir, $refused[0], 'the warning names the refused directory');
        $this->assertCount(0, $this->warningsMatching($logger->records, 'lockfile refused'), 'the dir branch must not speak as the file branch');
        $this->assertSame(5, $api->listCalls, 'default fail-open still syncs — visibly, after the refusal');

        // Same plant under the operator's fail-closed flag: the tick burns,
        // the planted directory never wins by silencing the sync quietly.
        putenv(self::FAIL_CLOSED_ENV . '=1');
        $plugin2 = $this->plugin($api, $logger, $dir);
        $ticksBefore = $api->listCalls;
        (new \ReflectionMethod($plugin2, 'runScheduledSync'))->invoke($plugin2);
        $this->assertSame($ticksBefore, $api->listCalls, 'fail-closed refuses to sync through the planted directory too');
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

        $dir = $this->invokeString($plain, 'syncLockDir');
        $uid = getmyuid();
        $this->assertStringContainsString(
            $uid === false ? 'phlix-anilist-shared' : 'phlix-anilist-' . $uid,
            $dir,
            'the directory segment is per-UID (cross-UID pre-creation is what the 0700 dir defends)'
        );

        $legacyShape = sys_get_temp_dir() . '/phlix-anilist-sync-' . hash('sha256', 'elect-user') . '.lock';
        $this->assertNotSame($legacyShape, $this->lockPath($plain), 'the lock no longer sits in world-visible /tmp under a username-derived name');

        putenv(self::SALT_ENV . '=scout-7' . bin2hex(random_bytes(4)));
        $salted = $this->invokeString($plain, 'syncLockDir');
        $expected = substr(hash('sha256', (string) getenv(self::SALT_ENV)), 0, 16);
        $this->assertStringContainsString('-' . $expected, $salted, 'the salt rides into the path as a digest segment');
        $this->assertStringStartsWith($dir, $salted, 'salt only extends the per-UID dir');
        $this->assertStringNotContainsString('scout-7', $salted, 'the raw salt value never appears in the path');

        putenv(self::SALT_ENV);
        $unsalted = $this->invokeString($plain, 'syncLockDir');
        $this->assertSame($dir, $unsalted, 'unset salt restores the unsegmented per-UID dir');
    }

    /**
     * Ledger-ON twin of plugin(): the budget slot lives in the scratch
     * election dir under a fake clock, so walk pacing is pinned by the
     * shared-account arithmetic, not by wall-clock sleeps.
     */
    private function ledgerPlugin(AniListApi $api, object $logger, string $lockDir): ElectionLedgerSpyPlugin
    {
        $plugin = new ElectionLedgerSpyPlugin($lockDir);
        $set = function (string $n, mixed $v) use ($plugin): void {
            $r = new \ReflectionProperty(AniListPlugin::class, $n);
            $r->setValue($plugin, $v);
        };
        $set('settings', new AniListSettings(accessToken: 'test-token', username: 'elect-user', syncEnabled: true));
        $set('enabled', true);
        $set('api', $api);
        $set('logger', $logger);
        $set('itemRepository', new ItemRepository());

        return $plugin;
    }

    private function budgetSlotPathFor(string $dir, string $username): string
    {
        return $dir . '/phlix-anilist-budget-' . hash('sha256', $username) . '.slot';
    }

    /**
     * Plant a slot file the way the production law creates it (0600 via
     * 0077 umask) so the mode-verification branch never fires on it.
     */
    private function plantSlot(string $path, string $value): void
    {
        @mkdir(dirname($path), 0700, true);
        $previousUmask = umask(0077);
        $handle = fopen($path, 'c');
        umask($previousUmask);
        $this->assertNotFalse($handle);
        $this->assertNotFalse(fwrite($handle, $value));
        fclose($handle);
    }

    public function test_starved_walk_aborts_at_the_page_seam_under_the_budget(): void
    {
        $dir = $this->newScratchDir();
        $api = $this->api(10);
        $logger = $this->recorder();
        $plugin = $this->ledgerPlugin($api, $logger, $dir);

        // The account is booked out for the next 40 seconds (a saturating
        // pool of chains). Waiting inside the tick would hold the election
        // lock with nobody dialing, so the walk aborts at the seam — the
        // same contract as the configuration checkpoint.
        $this->plantSlot($this->budgetSlotPathFor($dir, 'elect-user'), '1040.000000');

        $walked = (new \ReflectionMethod($plugin, 'syncStatusList'))->invoke($plugin, 'elect-user', 'CURRENT');

        $this->assertFalse($walked, 'a starved walk reports the abort, like the checkpoint branch');
        $this->assertSame(0, $api->listCalls, 'the starved walk never dials AniList');
        $this->assertSame([], $plugin->sleeps, 'the abort is a return, not an in-tick sleep');

        $aborts = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r[0] === 'warning' && str_contains($r[1], 'paused under the shared request budget')
        ));
        $this->assertCount(1, $aborts, 'the starvation abort is announced, once');
        $this->assertStringContainsString('aborting the walk at the page seam', $aborts[0][1]);
        $this->assertSame('CURRENT', $aborts[0][2]['status']);
        $this->assertSame(1, $aborts[0][2]['page']);
        $this->assertSame(40.0, $aborts[0][2]['wait_sec'], 'the warning names the starvation in seconds');
    }

    public function test_budget_wait_stretches_page_pacing_without_aborting(): void
    {
        $dir = $this->newScratchDir();
        $api = $this->api(0);
        $logger = $this->recorder();
        $plugin = $this->ledgerPlugin($api, $logger, $dir);

        // A 1.5s reserve is inside the walk's starvation cap: the floor
        // pacing is stretched by the wait, the walk keeps going, and page 1
        // (empty result) ends the status honestly.
        $this->plantSlot($this->budgetSlotPathFor($dir, 'elect-user'), '1001.500000');

        $walked = (new \ReflectionMethod($plugin, 'syncStatusList'))->invoke($plugin, 'elect-user', 'CURRENT');

        $this->assertTrue($walked);
        $this->assertSame(1, $api->listCalls);
        $this->assertSame([1.5], $plugin->sleeps, 'the wait rides on top of the pacing floor');
        $this->assertCount(0, $this->warningsMatching($logger->records, 'paused under the shared request budget'));

        // The claim consumed the slot: the reservation advanced by one
        // spacing from the far end of the wait.
        $this->assertSame(
            '1002.166667',
            file_get_contents($this->budgetSlotPathFor($dir, 'elect-user'))
        );
    }

    public function test_claims_from_any_chain_compose_at_the_shared_spacing(): void
    {
        $dir = $this->newScratchDir();
        $plugin = $this->ledgerPlugin($this->api(0), $this->recorder(), $dir);
        $claim = new \ReflectionMethod($plugin, 'claimBudgetSlot');

        // Every chain demands one dial per 0.5 s (240/min — far past the
        // published ~90). The ledger is the single denominator: successive
        // grants advance by exactly one shared spacing, no matter which
        // chain asked, so the reserved dial times compose under ~90/min.
        $granted = [];
        for ($tick = 0; $tick < 6; $tick++) {
            $plugin->fakeNow = 1000.0 + 0.5 * $tick;
            $claimed = $claim->invoke($plugin);
            if (!is_float($claimed)) {
                $this->fail('claimBudgetSlot() is declared to return float');
            }

            $this->assertGreaterThanOrEqual(
                0.0,
                $claimed,
                'a claim never grants in the past'
            );
            $granted[] = (float) file_get_contents(
                $this->budgetSlotPathFor($dir, 'elect-user')
            );
        }

        // The demand clock advanced 2.5s across six claims; the account's
        // reserved dial times advanced five full spacings — the ledger, not
        // the demand, sets the rate (the -011 composition law).
        foreach (array_slice($granted, 1) as $index => $value) {
            $this->assertEqualsWithDelta(
                60.0 / 90.0,
                $value - $granted[$index],
                0.001,
                'successive reservations are one spacing apart across all chains'
            );
        }
    }

    // ===== S-anilist-013: budget-slot spin regime + fail-open cadence ======
    //
    // [phlix-anilist-007] The claim's lock spin is bounded by the transport
    // regime — a yielding runtime retries cooperatively to the ceiling, a
    // non-yielding host gets ONE non-blocking try and an immediate degrade
    // (never the old fixed ~100 ms blocking usleep) — and a sustained
    // fail-open streak re-announces on the auth-circuit cadence instead of
    // latching silent for the rest of the enable cycle.

    /**
     * Ledger-on regime spy: the transport question is pinned, not probed,
     * so each spin arm is exercised offline without a real Workerman.
     */
    private function regimePlugin(string $lockDir, bool $yielding, object $logger): BudgetRegimeSpyPlugin
    {
        $plugin = new BudgetRegimeSpyPlugin($lockDir);
        $plugin->yielding = $yielding;
        $set = function (string $n, mixed $v) use ($plugin): void {
            $r = new \ReflectionProperty(AniListPlugin::class, $n);
            $r->setValue($plugin, $v);
        };
        $set('settings', new AniListSettings(accessToken: 'test-token', username: 'elect-user', syncEnabled: true));
        $set('enabled', true);
        $set('api', $this->api(0));
        $set('logger', $logger);
        $set('itemRepository', new ItemRepository());

        return $plugin;
    }

    public function test_non_yielding_host_degrades_after_one_try_without_blocking_spin(): void
    {
        $dir = $this->newScratchDir();
        $logger = $this->recorder();
        $plugin = $this->regimePlugin($dir, false, $logger);
        $slot = $this->budgetSlotPathFor($dir, 'elect-user');

        // A rival holds the slot for the whole claim — the wedged flock
        // holder of phlix-anilist-007. The old law spent 50 × 2 ms of plain
        // usleep (~100 ms of wall time) per contended claim on such a host;
        // the cure takes one non-blocking try and degrades at once.
        $this->plantSlot($slot, '999.000000');
        $rival = fopen($slot, 'c');
        $this->assertNotFalse($rival);
        $this->assertNotFalse(flock($rival, LOCK_EX | LOCK_NB));

        try {
            $start = microtime(true);
            $wait = (new \ReflectionMethod($plugin, 'claimBudgetSlot'))->invoke($plugin);
            $elapsed = microtime(true) - $start;
        } finally {
            flock($rival, LOCK_UN);
            fclose($rival);
        }

        $this->assertSame(0.0, $wait, 'a held slot fails open to an instant grant');
        $this->assertSame([], $plugin->yields, 'a non-yielding regime must not pretend to spin cooperatively');
        $this->assertSame(0, $plugin->blockingSleeps, 'microSleep() inside the spin throws in this double; the counter is belt-and-braces');
        $this->assertLessThan(
            0.05,
            $elapsed,
            'wall-block bound (phlix-anilist-007): one try plus an immediate degrade — the old spin cost ~0.1 s of pure sleep here'
        );

        $this->assertCount(1, $this->warningsMatching($logger->records, 'shared request-budget ledger unavailable'), 'the immediate degrade is announced');
        $held = array_values(array_filter(
            $logger->records,
            static function (array $r): bool {
                $reason = $r[2]['reason'] ?? null;

                return is_string($reason) && str_contains($reason, 'stayed held');
            }
        ));
        $this->assertCount(1, $held, 'the reason names the lock that stayed held');
        $this->assertSame(1, $held[0][2]['consecutive_fail_opens'], 'the first fail-open of the episode is announced');
    }

    public function test_yielding_host_spins_cooperatively_until_the_rival_falls(): void
    {
        $dir = $this->newScratchDir();
        $logger = $this->recorder();
        $plugin = $this->regimePlugin($dir, true, $logger);
        $slot = $this->budgetSlotPathFor($dir, 'elect-user');

        $this->plantSlot($slot, '999.000000');
        $rival = fopen($slot, 'c');
        $this->assertNotFalse($rival);
        $this->assertNotFalse(flock($rival, LOCK_EX | LOCK_NB));

        // The rival's microsecond critical section ends during the third
        // cooperative yield: the claim must be waiting right there, with
        // the worker yielded (never blocked) between tries.
        $plugin->onYield = static function (int $yield) use ($rival): void {
            if ($yield === 3) {
                flock($rival, LOCK_UN);
            }
        };

        $wait = (new \ReflectionMethod($plugin, 'claimBudgetSlot'))->invoke($plugin);

        $this->assertSame(0.0, $wait, 'the slot was free at the fake now');
        $this->assertSame(3, count($plugin->yields), 'the spin waited by cooperative yield, bounded by the regime');
        $this->assertSame(0, $plugin->blockingSleeps, 'a yielding runtime never pays a blocking sleep for the wait');
        $this->assertSame(
            '1000.666667',
            file_get_contents($slot),
            'the claim that won the spin reserved the next slot at one shared spacing'
        );
        $this->assertCount(
            0,
            $this->warningsMatching($logger->records, 'shared request-budget ledger unavailable'),
            'a cooperative spin that lands is not a degrade'
        );
        fclose($rival);
    }

    /**
     * The streak counts carried by the given warning rows, each narrowed
     * through a real assertIsInt (the recorder types context as mixed).
     *
     * @param list<array{0: string, 1: string, 2: array<string, mixed>}> $records
     *
     * @return list<int>
     */
    private function streakCounts(array $records): array
    {
        $out = [];
        foreach ($records as $r) {
            $streak = $r[2]['consecutive_fail_opens'] ?? null;
            $this->assertIsInt($streak, 'the fail-open warning carries its streak count');
            $out[] = $streak;
        }

        return $out;
    }

    public function test_sustained_fail_open_streak_re_announces_on_the_cadence(): void
    {
        $dir = $this->newScratchDir();
        $logger = $this->recorder();
        $plugin = $this->ledgerPlugin($this->api(0), $logger, $dir);
        $slot = $this->budgetSlotPathFor($dir, 'elect-user');

        $every = (new \ReflectionClass(AniListPlugin::class))->getConstant('BUDGET_LEDGER_REANNOUNCE_EVERY');
        $this->assertIsInt($every, 'the re-announcement cadence is an int constant');
        $this->assertGreaterThanOrEqual(2, $every, 'a cadence below 2 would spam one warning per claim');

        // Sustained exhaustion (the moded slot of phlix-anilist-007): the
        // old once-per-cycle latch announced the very first fail-open and
        // then went silent for every remaining claim of the enable cycle.
        // The cadence law re-announces every $every-th consecutive
        // fail-open — the warning count must exceed 1 under exhaustion.
        $this->plantSlot($slot, '1000.000000');
        $this->assertTrue(chmod($slot, 0644));

        $claim = new \ReflectionMethod($plugin, 'claimBudgetSlot');
        for ($n = 1; $n <= 2 * $every + 5; $n++) {
            $this->assertSame(0.0, $claim->invoke($plugin), 'every fail-open still grants instantly');
        }

        $announcements = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r[0] === 'warning'
                && str_contains($r[1], 'shared request-budget ledger unavailable')
        ));
        $this->assertGreaterThan(1, count($announcements), 'sustained exhaustion is not silent (phlix-anilist-007)');
        $this->assertSame(
            [1, $every, 2 * $every],
            $this->streakCounts($announcements),
            'first fail-open, then every consecutive multiple of the cadence'
        );
    }

    public function test_a_granted_claim_ends_the_fail_open_episode(): void
    {
        $dir = $this->newScratchDir();
        $logger = $this->recorder();
        $plugin = $this->ledgerPlugin($this->api(0), $logger, $dir);
        $slot = $this->budgetSlotPathFor($dir, 'elect-user');
        $claim = new \ReflectionMethod($plugin, 'claimBudgetSlot');

        // Episode 1: broken ledger — the first fail-open announces.
        $this->plantSlot($slot, '1000.000000');
        $this->assertTrue(chmod($slot, 0644));
        $this->assertSame(0.0, $claim->invoke($plugin));

        // Recovery: the mode is repaired and the claim GRANTS — the streak
        // driving the cadence must reset with it, or a later episode
        // inherits the old count and stays quiet past its own first
        // fail-open (phlix-anilist-007).
        $this->assertTrue(chmod($slot, 0600));
        $this->assertSame(0.0, $claim->invoke($plugin), 'the repaired ledger grants at the fake now');
        $this->assertSame('1000.666667', file_get_contents($slot), 'the grant reserved the next slot');

        // Episode 2: broken again — a NEW first fail-open, announced again.
        $this->assertTrue(chmod($slot, 0644));
        $this->assertSame(0.0, $claim->invoke($plugin));

        $announcements = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r[0] === 'warning'
                && str_contains($r[1], 'shared request-budget ledger unavailable')
        ));
        $this->assertCount(2, $announcements, 'each episode announces on its own first fail-open');
        $this->assertSame(
            [1, 1],
            $this->streakCounts($announcements),
            'the grant reset the streak — the second episode counts from 1, not 2'
        );
    }

    // ===== S-anilist-17: updatedAt delta sync ================================
    //
    // [phlix-anilist-019] The elected walk must stop re-fetching the universe
    // every tick. These pins hold the delta laws: the watermark filter reaches
    // the wire ONLY from a trusted cursor, the cursor advances ONLY after a
    // fully-covered walk, and any doubt at either end falls back to the full
    // walk. The watermark vocabulary itself is fixture-pinned offline — live
    // endpoint confirmation of updated_at_ge is the plan's deferred follow-up.

    private function cursorPathOf(AniListPlugin $plugin): ?string
    {
        $value = (new \ReflectionMethod($plugin, 'syncCursorPath'))->invoke($plugin);

        if ($value !== null && !is_string($value)) {
            $this->fail('syncCursorPath() must return ?string, got ' . get_debug_type($value));
        }

        return $value;
    }

    private function readCursorOf(AniListPlugin $plugin): ?int
    {
        $value = (new \ReflectionMethod($plugin, 'readSyncCursor'))->invoke($plugin);

        if ($value !== null && !is_int($value)) {
            $this->fail('readSyncCursor() must return ?int, got ' . get_debug_type($value));
        }

        return $value;
    }

    private function storeCursor(AniListPlugin $plugin, int $watermark): bool
    {
        return (bool) (new \ReflectionMethod($plugin, 'storeSyncCursor'))->invoke($plugin, $watermark);
    }

    /**
     * Typed boundary for the ledger claim (the r1 slot pin); the dir-law pin
     * above uses the same reflection inline.
     */
    private function claimBudgetSlot(AniListPlugin $plugin): float
    {
        $value = (new \ReflectionMethod($plugin, 'claimBudgetSlot'))->invoke($plugin);

        if (!is_float($value)) {
            $this->fail('claimBudgetSlot() must return a float, got ' . get_debug_type($value));
        }

        return $value;
    }

    private function runTick(AniListPlugin $plugin): void
    {
        (new \ReflectionMethod($plugin, 'runScheduledSync'))->invoke($plugin);
    }

    private function setToken(AniListPlugin $plugin, ?string $token): void
    {
        (new \ReflectionProperty(AniListPlugin::class, 'settings'))->setValue(
            $plugin,
            new AniListSettings(accessToken: $token, username: 'elect-user', syncEnabled: true)
        );
    }

    private function cursorIsFresh(?int $cursor, int $now): bool
    {
        // Skew law (r1 cure): a clean walk stores walk-start minus the
        // production margin, so freshness is a window centred on
        // time() - WATERMARK_SKEW_MARGIN_SEC, not on wall-clock now.
        //
        // anilist-067: $now is the scenario's ONE clock read — the same number
        // pinned into the walk's watermarkNow() seam — so the window can never
        // be measured against a second, drifting real-clock read.
        $raw = (new \ReflectionClass(AniListPlugin::class))->getConstant('WATERMARK_SKEW_MARGIN_SEC');
        $margin = is_int($raw) ? $raw : 0;
        // Anti-shrink tooth (r2 minor): the window arithmetic below adapts
        // to the production constant, so it can never convict a shrink —
        // a margin of 0 would silently re-open the host-clock loss window
        // this defense exists to close. 60s is the low end of the skew
        // band the r1 verdict recommends; the magnitude must fail loudly
        // here, not vanish quietly there.
        $this->assertGreaterThanOrEqual(
            60,
            $margin,
            'the watermark skew margin must stay inside the recommended band'
        );
        $edge = $now - $margin;

        return is_int($cursor) && $cursor >= $edge - 2 && $cursor <= $edge + 2;
    }

    public function test_full_walk_wire_shape_carries_no_watermark_filter(): void
    {
        $http = new S17WireHttp();
        (new S17WireApi($http))->getUserAnimeList('elect-user', 'CURRENT', 1, 50);

        $this->assertStringContainsString('type: ANIME, status: $status', $http->query);
        $this->assertStringNotContainsString('updated_at_ge', $http->query);
        $this->assertStringNotContainsString('$updatedAt', $http->query);
        $this->assertSame(
            ['userName' => 'elect-user', 'page' => 1, 'perPage' => 50, 'status' => 'CURRENT'],
            $http->variables,
            'without a watermark the wire must be byte-identical to the pre-delta query'
        );
    }

    public function test_delta_walk_wire_adds_the_updated_at_ge_filter(): void
    {
        $http = new S17WireHttp();
        (new S17WireApi($http))->getUserAnimeList('elect-user', 'CURRENT', 1, 50, 1700000000);

        $this->assertStringContainsString('$updatedAt: Int', $http->query);
        $this->assertStringContainsString('type: ANIME, status: $status, updated_at_ge: $updatedAt', $http->query);
        $this->assertSame(1700000000, $http->variables['updatedAt']);
    }

    public function test_non_positive_watermarks_never_reach_the_wire(): void
    {
        foreach ([0, -5] as $watermark) {
            $http = new S17WireHttp();
            (new S17WireApi($http))->getUserAnimeList('elect-user', 'CURRENT', 1, 50, $watermark);

            $this->assertStringNotContainsString(
                'updated_at_ge',
                $http->query,
                'a watermark of ' . $watermark . ' says nothing about the data — that walk is a full walk'
            );
            $this->assertArrayNotHasKey('updatedAt', $http->variables);
        }
    }

    public function test_cursor_round_trips_and_binds_to_the_account(): void
    {
        $dir = $this->newScratchDir();
        $plugin = $this->plugin($this->api(0), null, $dir);

        $this->assertNull($this->readCursorOf($plugin), 'a fresh install carries no watermark');
        $this->assertSame($dir . '/phlix-anilist-cursor-' . hash('sha256', 'elect-user') . '.json', $this->cursorPathOf($plugin));

        $this->assertTrue($this->storeCursor($plugin, 123));
        $this->assertSame(123, $this->readCursorOf($plugin));

        // An auth change is an identity change: neither direction may read or
        // overwrite the other account's watermark.
        $this->setToken($plugin, 'other-token');
        $this->assertNull($this->readCursorOf($plugin), 'a cursor written under another identity is not ours');

        $this->assertTrue($this->storeCursor($plugin, 456), 'the new identity stores under its own binding');
        $this->assertSame(456, $this->readCursorOf($plugin));

        $this->setToken($plugin, 'test-token');
        $this->assertNull(
            $this->readCursorOf($plugin),
            '456 was paid for under other-token — returning to the old identity must NOT resurrect a '
            . 'watermark this account has not covered'
        );
    }

    public function test_clean_walks_advance_the_cursor_and_dial_in_delta(): void
    {
        $dir = $this->newScratchDir();

        // anilist-067: ONE clock read for the whole scenario. The walk's stored
        // watermark and the freshness window below are the same number, so a
        // >2 s scheduler stall can no longer flip an expected-current cursor to
        // stale between the two reads.
        $before = time();

        $firstApi = $this->api(0);
        $first = $this->plugin($firstApi, null, $dir, $before);
        $this->runTick($first);
        $this->assertNull($firstApi->lastUpdatedAtGe, 'with no cursor the first walk is a full walk');

        $stored = $this->readCursorOf($first);
        $this->assertIsInt($stored, 'a fully covered walk pays for its interval');
        $this->assertLessThanOrEqual(
            $before,
            $stored,
            'the watermark never sits ahead of the first dial — the skew margin keeps it behind'
        );
        $this->assertTrue($this->cursorIsFresh($stored, $before), 'behind, but only by the margin — not by a stale age');

        $secondApi = $this->api(0);
        $second = $this->plugin($secondApi, null, $dir, $before);
        $this->runTick($second);
        $this->assertSame(
            $stored,
            $secondApi->lastUpdatedAtGe,
            'the elected walk after a clean pass must dial with the stored watermark'
        );
        $this->assertGreaterThanOrEqual($stored, $this->readCursorOf($second), 'the watermark never moves backwards');
    }

    public function test_api_failure_completes_the_walk_but_holds_the_cursor(): void
    {
        $dir = $this->newScratchDir();
        $seed = $this->plugin($this->api(0), null, $dir);
        $this->storeCursor($seed, 4242);

        $api = $this->api(3);
        $api->failAtPage = 2;
        $logger = $this->recorder();
        $plugin = $this->plugin($api, $logger, $dir);
        $this->runTick($plugin);

        $messages = array_map(static fn (array $r): string => $r[1], $logger->records);
        $this->assertContains('AniList: watchlist sync completed', $messages, 'an ended-under-its-own-rules status still completes the walk');
        $this->assertSame(4242, $api->lastUpdatedAtGe, 'the failed walk still honoured the stored watermark');
        $this->assertSame(
            4242,
            $this->readCursorOf($plugin),
            'a walk that may have missed pages after its failure point must not pay for the interval'
        );
    }

    public function test_pagination_cap_holds_the_cursor(): void
    {
        $dir = $this->newScratchDir();
        $seed = $this->plugin($this->api(0), null, $dir);
        $this->storeCursor($seed, 4242);

        $logger = $this->recorder();
        $plugin = $this->plugin($this->api(101), $logger, $dir);
        $this->runTick($plugin);

        $this->assertNotEmpty($this->warningsMatching($logger->records, 'pagination cap'));
        $this->assertSame(
            4242,
            $this->readCursorOf($plugin),
            'a status capped out is by definition not fully walked — the cursor must hold'
        );
    }

    public function test_gate_abort_holds_the_cursor(): void
    {
        $dir = $this->newScratchDir();
        $seed = $this->plugin($this->api(0), null, $dir);
        $this->storeCursor($seed, 4242);

        /** @var \Closure|null $kill */
        $kill = null;
        $api = $this->api(10, function (int $page) use (&$kill): void {
            if ($page === 2 && $kill !== null) {
                ($kill)();
            }
        });
        $plugin = $this->plugin($api, null, $dir);
        $kill = $this->closeMasterGate($plugin);

        $this->runTick($plugin);

        $this->assertSame(
            4242,
            $this->readCursorOf($plugin),
            'an aborted walk is the one partial shape the cursor must never reward'
        );
    }

    public function test_statuses_are_spaced_apart_like_pages_were(): void
    {
        $api = $this->api(0);
        $plugin = $this->plugin($api, null, $this->newScratchDir());

        $this->runTick($plugin);

        $this->assertSame(5, $api->listCalls, 'five statuses, each ending on its first page');
        $this->assertSame(
            [0.7, 0.7, 0.7, 0.7],
            $plugin->sleeps,
            'four gaps between five dials — no sleep before the first dial and none after the last'
        );
    }

    public function test_cursor_file_mode_is_private(): void
    {
        $dir = $this->newScratchDir();
        $plugin = $this->plugin($this->api(0), null, $dir);

        $this->assertTrue($this->storeCursor($plugin, 123));
        $this->assertSame(0600, fileperms((string) $this->cursorPathOf($plugin)) & 0777, 'the cursor carries an account fingerprint');
    }

    public function test_mode_drift_heals_on_the_next_clean_pass(): void
    {
        $dir = $this->newScratchDir();
        $plugin = $this->plugin($this->api(0), null, $dir);
        $path = (string) $this->cursorPathOf($plugin);

        $this->storeCursor($plugin, 123);
        chmod($path, 0644);

        $api = $this->api(0);
        $healer = $this->plugin($api, null, $dir);
        $this->runTick($healer);

        $this->assertNull($api->lastUpdatedAtGe, 'the drifted cursor is not trusted for the healing walk');
        $this->assertSame(
            0600,
            fileperms($path) & 0777,
            'the store re-asserts the mode, so drift is not a life sentence for the delta'
        );
        $this->assertIsInt($this->readCursorOf($healer), 'and the healed file is trusted again');
    }

    public function test_untrusted_cursor_files_fall_back_to_the_full_walk(): void
    {
        $dir = $this->newScratchDir();
        $plugin = $this->plugin($this->api(0), null, $dir);
        $path = (string) $this->cursorPathOf($plugin);

        $this->storeCursor($plugin, 123);

        // The same valid bytes left world-readable are not ours to trust.
        chmod($path, 0644);
        $this->assertNull($this->readCursorOf($plugin), 'a mode-untrusted cursor reads as no cursor at all');
        chmod($path, 0600);
        $this->assertSame(123, $this->readCursorOf($plugin), 'proves the mode gate convicted, not the bytes');

        // Corrupt bytes are the same story.
        file_put_contents($path, '{');
        $this->assertNull($this->readCursorOf($plugin), 'a cursor that fails to parse is no cursor at all');

        // The walk then heals itself: full walk, fresh trusted cursor.
        // anilist-067: the scenario's single clock read is shared by the walk
        // and by the freshness window, so no stall can drift them apart.
        $now = time();
        $api = $this->api(0);
        $healed = $this->plugin($api, null, $dir, $now);
        $this->runTick($healed);
        $this->assertNull($api->lastUpdatedAtGe, 'no trusted cursor means the safe full walk');
        $this->assertTrue($this->cursorIsFresh($this->readCursorOf($healed), $now), 'and the clean pass re-buys the watermark');
    }

    public function test_account_without_a_token_has_no_cursor_and_walks_full(): void
    {
        $plugin = $this->plugin($this->api(0), null, $this->newScratchDir());
        $this->setToken($plugin, null);

        $this->assertNull($this->cursorPathOf($plugin), 'no token means no watermark can be bound — and no file to write');
        $this->assertFalse($this->storeCursor($plugin, 123));
        $this->assertNull($this->readCursorOf($plugin));
    }

    // ===== S-anilist-014: election dir/file hardening ========================
    //
    // [phlix-anilist-027, phlix-anilist-028, phlix-anilist-033] The election
    // directory holds three writers — the lock, the budget slot and the walk
    // cursor — and until now only the lock verified the base it wrote into.
    // These pins hold the shared dir law, the size-capped cursor read, the
    // locked-path capture on release, and the per-page identity recheck.

    private function cursorIdentityOf(AniListPlugin $plugin): string
    {
        $value = (new \ReflectionMethod($plugin, 'cursorIdentity'))->invoke($plugin);

        if (!is_string($value) || $value === '') {
            $this->fail('cursorIdentity() must answer with a fingerprint for a configured account');
        }

        return $value;
    }

    /**
     * A planted group/world-writable election DIRECTORY is a suppression
     * base for EVERYTHING inside it, so the cursor writer must refuse it
     * exactly as the election does — and say so in its own voice, since the
     * lock's needles belong to the lock's branch.
     */
    public function test_pre_seeded_bad_mode_election_dir_is_refused_by_the_cursor_writer(): void
    {
        $dir = $this->newScratchDir();
        $this->assertTrue(mkdir($dir, 0700, true));
        $this->assertTrue(chmod($dir, 0777), 'chmod post-mkdir defeats the umask so the plant is real');

        $logger = $this->recorder();
        $plugin = $this->plugin($this->api(0), $logger, $dir);

        $this->assertFalse(
            $this->storeCursor($plugin, 123),
            'nothing is written into a directory a local rival can watch or replace'
        );
        $this->assertFileDoesNotExist(
            (string) $this->cursorPathOf($plugin),
            'the refusal happens before the file is created, not after'
        );

        $refusals = $this->warningsMatching($logger->records, 'cursor store unwritable');
        $this->assertCount(1, $refusals, 'the cursor writer reports its own refusal, once');
        $this->assertCount(
            0,
            $this->warningsMatching($logger->records, 'lock directory refused'),
            'the cursor branch must not speak as the election branch'
        );

        $reasons = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r[1], 'cursor store unwritable')
        ));
        $reason = $reasons[0][2]['reason'] ?? null;
        if (!is_string($reason)) {
            $this->fail('the refusal must carry a string reason');
        }
        $this->assertStringContainsString('group/world bits', $reason, 'the reason names the bits that convicted');
        $this->assertStringContainsString($dir, $reason, 'and the refused directory itself');
    }

    /**
     * Same planted base, same law, third writer: the shared budget ledger
     * fail-opens (sync is the feature) rather than keeping a per-account
     * budget in a directory somebody else owns.
     */
    public function test_pre_seeded_bad_mode_election_dir_is_refused_by_the_budget_writer(): void
    {
        $dir = $this->newScratchDir();
        $this->assertTrue(mkdir($dir, 0700, true));
        $this->assertTrue(chmod($dir, 0777));

        $logger = $this->recorder();
        $plugin = $this->ledgerPlugin($this->api(0), $logger, $dir);

        $wait = (new \ReflectionMethod($plugin, 'claimBudgetSlot'))->invoke($plugin);

        $this->assertSame(0.0, $wait, 'a refused ledger fails open to an instant grant');
        $this->assertFileDoesNotExist(
            $this->budgetSlotPathFor($dir, 'elect-user'),
            'the slot is never created inside the planted base'
        );
        $this->assertCount(1, $this->warningsMatching($logger->records, 'shared request-budget ledger unavailable'));
        $this->assertCount(0, $this->warningsMatching($logger->records, 'lock directory refused'), 'each writer keeps its own voice');
    }

    /**
     * The r1 cure of this step's own minor finding: the name promises NO
     * READ, so the pin now counts. Production's cursor path is addressed
     * through a pass-through stream wrapper (CountingElectionWrapper) whose
     * stream_read() is the only way body bytes can move: the oversized plant
     * must be refused from the fstat with a ZERO read count, and the in-cap
     * twin must actually read — otherwise the zero would just mean the
     * wrapper forwards nothing. A cap check relocated after the slurp can no
     * longer keep this pin green.
     */
    public function test_oversized_cursor_file_is_rejected_without_a_read_of_its_body(): void
    {
        $this->countElectionDir();
        $dir = $this->newScratchDir();
        $plugin = $this->plugin($this->api(0), null, $dir);
        if (!$plugin instanceof ElectionScratchSpyPlugin) {
            $this->fail('the counted seam needs the scratch election spy');
        }
        $plugin->countedDir = true;
        $path = $this->unwrapElectionPath((string) $this->cursorPathOf($plugin));
        $identity = $this->cursorIdentityOf($plugin);

        $cap = (new \ReflectionClass(AniListPlugin::class))->getConstant('MAX_CURSOR_BYTES');
        $this->assertIsInt($cap, 'the cursor size ceiling is an int constant');

        // A REAL payload must sit far inside the cap: an oversized file is
        // refused unread, so a cap the honest shape could trip would disarm
        // the delta forever — and a cap of, say, 100 MB would convict no
        // plant worth the name. Store THROUGH the counted seam so the
        // wrapper's forwarding is proven live before any zero is asserted.
        CountingElectionWrapper::$reads = 0;
        CountingElectionWrapper::$writes = 0;
        $this->assertTrue($this->storeCursor($plugin, 4242));
        $this->assertGreaterThan(0, CountingElectionWrapper::$writes, 'the seam forwards writes — counting is real');
        $realBytes = (int) filesize($path);
        $this->assertLessThanOrEqual(
            intdiv($cap, 4),
            $realBytes,
            'a genuine cursor leaves the cap room to mean something (' . $realBytes . ' bytes stored)'
        );

        // Same trusted SHAPE, padded past the cap: the identity and the stamp
        // are the bytes the trust gates accept, so only the SIZE can convict
        // here — and it must convict from the fstat, before any slurp.
        $oversized = json_encode([
            'identity' => $identity,
            'updated_at_ge' => 4242,
            'filler' => str_repeat('a', $cap),
        ]);
        $this->assertIsString($oversized);
        file_put_contents($path, $oversized);
        chmod($path, 0600);

        CountingElectionWrapper::$reads = 0;
        $this->assertNull(
            $this->readCursorOf($plugin),
            'a cursor past the cap is a plant or rot, not a watermark'
        );
        $this->assertSame(
            0,
            CountingElectionWrapper::$reads,
            'the refusal is from the fstat: production read ZERO body bytes'
        );

        // The identical payload under the cap IS read — proving the size gate
        // convicted, not the parse, not the identity, not the mode, and that
        // the wrapper can forward reads at all.
        $small = json_encode([
            'identity' => $identity,
            'updated_at_ge' => 4242,
            'filler' => str_repeat('a', 16),
        ]);
        $this->assertIsString($small);
        file_put_contents($path, $small);
        chmod($path, 0600);

        CountingElectionWrapper::$reads = 0;
        $this->assertSame(4242, $this->readCursorOf($plugin), 'the cap alone did it');
        $this->assertGreaterThan(
            0,
            CountingElectionWrapper::$reads,
            'an in-cap cursor does read its body — the zero above is the size gate, not a deaf seam'
        );
    }

    /**
     * Major-1 cure (r1): anilist-027 names BOTH slurps, and the budget slot
     * is the second. A slot file past the cap was not written by
     * reserveBudgetSlot() — it is a plant or rot — so the claim refuses it
     * from the fstat already in hand, fail-open to the per-chain floors, and
     * the body is never read. The in-cap twin proves the ledger still
     * honors a normal booking, so the refusal is the SIZE convicting.
     */
    public function test_oversized_slot_file_is_refused_without_a_read_of_its_body(): void
    {
        $this->countElectionDir();
        $dir = $this->newScratchDir();
        $logger = $this->recorder();
        $plugin = $this->ledgerPlugin($this->api(0), $logger, $dir);
        $plugin->countedDir = true;
        $slot = $this->budgetSlotPathFor($dir, 'elect-user');

        $cap = (new \ReflectionClass(AniListPlugin::class))->getConstant('MAX_CURSOR_BYTES');
        $this->assertIsInt($cap);

        // Numeric filler: a slot body this shape would parse and be honored,
        // so nothing but its size can convict it.
        $this->plantSlot($slot, str_repeat('9', $cap + 1));
        $this->assertGreaterThan($cap, (int) filesize($slot), 'the plant is past the cap');

        CountingElectionWrapper::$reads = 0;
        CountingElectionWrapper::$writes = 0;
        $wait = $this->claimBudgetSlot($plugin);

        $this->assertSame(0.0, $wait, 'a refused slot fail-opens to an instant grant');
        $this->assertSame(0, CountingElectionWrapper::$reads, 'the refusal is from the fstat: ZERO body bytes read');
        $this->assertSame(0, CountingElectionWrapper::$writes, 'the claim never rewrites a slot it refused');
        $this->assertSame(
            str_repeat('9', $cap + 1),
            file_get_contents($slot),
            'the plant survives untouched — the ledger bowed out before the rewrite'
        );

        $refusals = $this->warningsMatching($logger->records, 'shared request-budget ledger unavailable');
        $this->assertCount(1, $refusals, 'the fail-open is announced once');
        $reason = $logger->records[0][2]['reason'] ?? null;
        if (!is_string($reason)) {
            $this->fail('the fail-open must carry a string reason');
        }
        $this->assertStringContainsString('cap', $reason, 'the reason names the size cap as the culprit');

        // In-cap twin: the same seam, a normal booking — the claim READS it
        // and honors the wait, so the zero above is the gate, not a deaf
        // counting seam. (unlink first: plantSlot's 'c' open does not
        // truncate, and the oversized plant must not survive into the twin.)
        $this->assertTrue(unlink($slot));
        $this->plantSlot($slot, sprintf('%.6F', $plugin->fakeNow + 40.0));
        CountingElectionWrapper::$reads = 0;
        $this->assertSame(40.0, $this->claimBudgetSlot($plugin), 'a booked slot still paces');
        $this->assertGreaterThan(0, CountingElectionWrapper::$reads, 'an in-cap slot does read its body');
    }

    /**
     * Release sweeps the name the handle ACTUALLY locked. Re-deriving it
     * from the current settings means a mid-tick account move unlinks a path
     * that was never held and leaves the live lock's name behind forever —
     * residue no later election can even see.
     */
    public function test_release_unlinks_the_path_captured_at_acquire(): void
    {
        $dir = $this->newScratchDir();
        @mkdir($dir, 0700, true);
        $plugin = $this->plugin($this->api(0), null, $dir);
        $acquiredPath = $this->lockPath($plugin);

        $handle = (new \ReflectionMethod($plugin, 'acquireSyncLock'))->invoke($plugin);
        $this->assertIsResource($handle, 'the election must actually be won for release to have a name');

        (new \ReflectionProperty(AniListPlugin::class, 'settings'))->setValue(
            $plugin,
            new AniListSettings(accessToken: 'test-token', username: 'moved-user', syncEnabled: true)
        );
        $movedPath = $this->lockPath($plugin);
        $this->assertNotSame($acquiredPath, $movedPath, 'the account moved to a different lock name');

        (new \ReflectionMethod($plugin, 'releaseSyncLock'))->invoke($plugin, $handle);

        $this->assertFileDoesNotExist($acquiredPath, 'the held name is swept at release');
        $this->assertFileDoesNotExist($movedPath, 'release never unlinks a path it did not lock');
    }

    /**
     * The gate can only say "still configured", never "still the SAME
     * account". A swap to another fully-configured account passes the gate
     * and would keep dialing the OLD username while the budget slot and the
     * cursor bind to the new one — so the fingerprint is re-read at every
     * page, on the same abort contract as the gate checkpoint.
     */
    public function test_mid_walk_account_swap_aborts_at_the_page_checkpoint(): void
    {
        $dir = $this->newScratchDir();
        $logger = $this->recorder();

        /** @var \Closure|null $swap */
        $swap = null;
        $api = $this->api(10, function (int $page) use (&$swap): void {
            if ($page === 1 && $swap !== null) {
                ($swap)();
            }
        });
        $plugin = $this->plugin($api, $logger, $dir);
        $this->storeCursor($plugin, 4242);

        $swap = function () use ($plugin): void {
            $this->setToken($plugin, 'rotated-token');
        };

        $this->runTick($plugin);

        $this->assertSame(1, $api->listCalls, 'no page of any status may dial under a swapped identity');
        $this->assertSame([], $plugin->sleeps, 'the abort is a return at the seam, not a sleep');

        $aborts = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r[0] === 'warning' && str_contains($r[1], 'identity changed mid-walk')
        ));
        $this->assertCount(1, $aborts, 'exactly one abort report, and the later statuses never started');
        $this->assertStringContainsString('aborted at the page checkpoint', $aborts[0][1], 'the swap aborts on the checkpoint contract');
        $this->assertSame('CURRENT', $aborts[0][2]['status']);
        $this->assertSame(2, $aborts[0][2]['page'], 'page 1 dialed while the identity still matched');

        foreach ($logger->records as [$level, $message]) {
            if ($level === 'info') {
                $this->assertStringNotContainsString('completed', $message, 'a partial pass must not claim completion');
            }
        }

        $this->assertStringContainsString(
            '"updated_at_ge":4242',
            (string) file_get_contents((string) $this->cursorPathOf($plugin)),
            'the walk that never finished may not rewrite the stored watermark'
        );
    }
}

/**
 * Transport double that explodes on any dial — the walk-law tests observe the
 * API's own counters, never HTTP.
 */
final class ElectionUnusedHttp implements HttpClientInterface
{
    public function post(string $url, array $data, array $headers = []): array
    {
        throw new \LogicException('unused');
    }

    public function get(string $url, array $params = [], array $headers = []): array
    {
        throw new \LogicException('unused');
    }
}

/**
 * Paged list-walk double: counts getUserAnimeList() dials, serves $fullPages
 * CURRENT pages of a fixed fan-out, and can fire a gate-killer hook at a
 * fetch boundary. viewer() narrows its native return to non-null covariance:
 * the double always answers with the paired account.
 */
final class ElectionListApi extends AniListApi
{
    public int $listCalls = 0;

    private int $fullPages;

    private ?\Closure $onFetch;

    /** Watermark handed to the most recent dial (phlix-anilist-019 pins). */
    public ?int $lastUpdatedAtGe = null;

    /** When >= 1, the dial for that page throws instead of answering. */
    public int $failAtPage = 0;

    public function __construct(int $fullPages, ?\Closure $onFetch)
    {
        parent::__construct(new ElectionUnusedHttp(), 'test-token', new NullLogger());
        $this->fullPages = $fullPages;
        $this->onFetch = $onFetch;
    }

    /**
     * phlix-anilist-022 pairing: the token owns the account these
     * walk-law tests configure ('elect-user'), so the pacing law is
     * exercised past the guard, not by refusing at it.
     *
     * @return array<array-key, mixed>
     */
    public function viewer(): array
    {
        return ['id' => 7, 'name' => 'elect-user'];
    }

    public function getUserAnimeList(string $username, ?string $status = null, int $page = 1, int $perPage = 50, ?int $updatedAtGe = null): array
    {
        $this->listCalls++;
        $this->lastUpdatedAtGe = $updatedAtGe;
        if ($this->failAtPage !== 0 && $page >= $this->failAtPage) {
            throw new AniListApiException('fixture dial failure');
        }

        if ($this->onFetch !== null) {
            ($this->onFetch)($page);
        }
        if ($status !== 'CURRENT' || $page > $this->fullPages) {
            return [];
        }

        return array_fill(0, $perPage, ['media' => ['id' => 1]]);
    }
}

/** Timer-seam spy on the default election seam; records every pageSleep(). */
final class ElectionPlainSpyPlugin extends AniListPlugin
{
    /** @var list<float> */
    public array $sleeps = [];

    /** Pinned watermark clock (anilist-067); null = the real wall clock. */
    public ?int $fakeWatermarkNow = null;

    protected function pageSleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
    }

    protected function watermarkNow(): int
    {
        return $this->fakeWatermarkNow ?? parent::watermarkNow();
    }

    protected function budgetSlotPath(): ?string
    {
        return null;
    }
}

/** Timer-seam spy whose election lives in a scratch temp-fs seam. */
final class ElectionScratchSpyPlugin extends AniListPlugin
{
    /** @var list<float> */
    public array $sleeps = [];

    /** Pinned watermark clock (anilist-067); null = the real wall clock. */
    public ?int $fakeWatermarkNow = null;

    /** Address the scratch base through the counting wrapper (r1 pin). */
    public bool $countedDir = false;

    public function __construct(private string $electedDir)
    {
        parent::__construct();
    }

    protected function pageSleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
    }

    protected function watermarkNow(): int
    {
        return $this->fakeWatermarkNow ?? parent::watermarkNow();
    }

    protected function syncLockDir(): string
    {
        return ($this->countedDir ? CountingElectionWrapper::PROTO . '://' : '') . $this->electedDir;
    }

    protected function budgetSlotPath(): ?string
    {
        return null;
    }
}

/** Ledger-on twin: budget slot in the scratch dir under a fake clock. */
final class ElectionLedgerSpyPlugin extends AniListPlugin
{
    /** @var list<float> */
    public array $sleeps = [];

    public float $fakeNow = 1000.0;

    /** Address the scratch base through the counting wrapper (r1 pin). */
    public bool $countedDir = false;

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
        return ($this->countedDir ? CountingElectionWrapper::PROTO . '://' : '') . $this->electedDir;
    }

    protected function budgetNow(): float
    {
        return $this->fakeNow;
    }
}

/**
 * Budget-claim regime spy (phlix-anilist-007): the transport question is
 * pinned instead of probed, and any blocking microSleep() inside the spin
 * is a hard test error — the wall-block bound is proved by the throw plus
 * the elapsed-time assertion.
 */
final class BudgetRegimeSpyPlugin extends AniListPlugin
{
    public bool $yielding = false;

    /** @var list<float> cooperative waits the claim actually spent */
    public array $yields = [];

    public int $blockingSleeps = 0;

    /** Fired inside each cooperative yield with its 1-based ordinal. */
    public ?\Closure $onYield = null;

    public float $fakeNow = 1000.0;

    public function __construct(private string $electedDir)
    {
        parent::__construct();
    }

    protected function syncLockDir(): string
    {
        return $this->electedDir;
    }

    protected function budgetNow(): float
    {
        return $this->fakeNow;
    }

    protected function cooperativeSleepAvailable(float $seconds): bool
    {
        if ($this->yielding === false) {
            return false;
        }

        $this->yields[] = $seconds;
        if ($this->onYield !== null) {
            ($this->onYield)(count($this->yields));
        }

        return true;
    }

    protected function microSleep(float $seconds): void
    {
        $this->blockingSleeps++;

        throw new \LogicException('the budget spin must never block-sleep (phlix-anilist-007)');
    }
}

/**
 * Captures the exact GraphQL envelope a getUserAnimeList call dispatches, so the
 * pins can read the wire shape the delta filter rides on. Every dial answers with
 * the empty list — enough to end a status on its first page.
 */
final class S17WireHttp implements HttpClientInterface
{
    /** @var string */
    public string $query = '';

    /** @var array<string, mixed> */
    public array $variables = [];

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    public function post(string $url, array $data, array $headers = []): array
    {
        $query = $data['query'] ?? '';
        $variables = $data['variables'] ?? [];

        $this->query = is_string($query) ? $query : '';
        $this->variables = is_array($variables) ? $variables : [];

        return ['data' => ['Page' => ['mediaList' => []]]];
    }

    /**
     * @param array<string, mixed>  $params
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    public function get(string $url, array $params = [], array $headers = []): array
    {
        throw new \LogicException('unused');
    }
}

/**
 * A real AniListApi behind a recording transport: the delta wire pins exercise
 * production's own query construction, not a double's re-telling of it.
 */
final class S17WireApi extends AniListApi
{
    public function __construct(S17WireHttp $http)
    {
        parent::__construct($http, 'test-token', new NullLogger());
    }
}

/**
 * Pass-through URL stream wrapper that COUNTS body reads (r1 cure: the
 * oversized-cursor pin's name promises "without a read", and only a counter
 * can keep that promise).
 *
 * Registered as `phlixcount://` with \STREAM_IS_URL, it resolves
 * `phlixcount:///abs/path` to `/abs/path` on the real filesystem: every call
 * forwards to a plain PHP stream opened on the same target, so the plugin's
 * own fopen/fstat/flock/read/write sequence runs unmodified while
 * {@see stream_read()} ticks the counter the pins assert on. A refusal that
 * decides from the fstat size never reaches stream_read; a refusal that
 * slurped first would, and the pin's zero assertion catches the difference.
 *
 * The class is registered and unregistered per test (see
 * {@see AniListSyncElectionPacingTest::countElectionDir()}), never globally.
 */
final class CountingElectionWrapper extends \php_user_filter
{
    public const PROTO = 'phlixcount';

    public static int $reads = 0;

    public static int $writes = 0;

    /** @var resource|null the forwarded real-file handle */
    public $context = null;

    /** @var resource|null */
    private $fp = null;

    private function real(string $path): string
    {
        return substr($path, strlen(self::PROTO . '://'));
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$opened_path = null): bool
    {
        $m = str_replace(['b', 't'], '', $mode);
        $fp = ($m === 'r') ? @fopen($this->real($path), 'rb') : @fopen($this->real($path), $m);
        if ($fp === false) {
            return false;
        }

        $this->fp = $fp;
        $opened_path = $this->real($path);

        return true;
    }

    public function stream_read(int $count): string
    {
        if ($this->fp === null) {
            return '';
        }

        self::$reads++;
        $data = fread($this->fp, max(1, $count));

        return $data === false ? '' : $data;
    }

    public function stream_write(string $data): int
    {
        if ($this->fp === null) {
            return 0;
        }

        self::$writes++;
        $written = fwrite($this->fp, $data);

        return $written === false ? 0 : $written;
    }

    public function stream_close(): void
    {
        if ($this->fp !== null) {
            fclose($this->fp);
            $this->fp = null;
        }
    }

    public function stream_eof(): bool
    {
        return $this->fp === null || feof($this->fp);
    }

    /**
     * @return array<array-key, mixed>|false
     */
    public function stream_stat()
    {
        if ($this->fp === null) {
            return false;
        }

        $stat = fstat($this->fp);

        return is_array($stat) ? $stat : false;
    }

    /**
     * @return array<array-key, mixed>|false
     */
    public function url_stat(string $path, int $flags)
    {
        $real = $this->real($path);
        if (!file_exists($real)) {
            return false;
        }

        $stat = @stat($real);

        return is_array($stat) ? $stat : false;
    }

    public function stream_seek(int $offset, int $whence = \SEEK_SET): bool
    {
        return $this->fp !== null && fseek($this->fp, $offset, $whence) === 0;
    }

    public function stream_tell(): int
    {
        return $this->fp === null ? 0 : (int) ftell($this->fp);
    }

    public function stream_flush(): bool
    {
        return $this->fp !== null && fflush($this->fp);
    }

    public function stream_truncate(int $new_size): bool
    {
        return $this->fp !== null && ftruncate($this->fp, max(0, $new_size));
    }

    public function stream_lock(int $operation): bool
    {
        if ($this->fp === null) {
            return false;
        }

        // Literal arms only: PHP hands the wrapper the raw flag word, and
        // every production claim uses one of these five.
        return match ($operation) {
            \LOCK_SH => flock($this->fp, \LOCK_SH),
            \LOCK_EX => flock($this->fp, \LOCK_EX),
            \LOCK_UN => flock($this->fp, \LOCK_UN),
            \LOCK_SH | \LOCK_NB => flock($this->fp, \LOCK_SH | \LOCK_NB),
            \LOCK_EX | \LOCK_NB => flock($this->fp, \LOCK_EX | \LOCK_NB),
            default => false,
        };
    }

    public function stream_set_option(int $option, int $arg1, int $arg2): bool
    {
        return false;
    }

    /**
     * There is no userland stream_cast() function, and nothing in the
     * plugin's cursor/slot path casts the handle — forwarding the raw
     * resource is the honest pass-through answer.
     *
     * @return resource|false
     */
    public function stream_cast(int $cast_as)
    {
        return $this->fp ?? false;
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        $real = $this->real($path);

        if ($option === \STREAM_META_TOUCH) {
            return @touch($real);
        }

        if ($option === \STREAM_META_ACCESS) {
            return is_int($value) && @chmod($real, $value);
        }

        if ($option === \STREAM_META_OWNER_NAME || $option === \STREAM_META_GROUP_NAME) {
            if (!is_string($value)) {
                return false;
            }

            return $option === \STREAM_META_OWNER_NAME ? @chown($real, $value) : @chgrp($real, $value);
        }

        if ($option === \STREAM_META_OWNER || $option === \STREAM_META_GROUP) {
            if (!is_int($value)) {
                return false;
            }

            return $option === \STREAM_META_OWNER ? @chown($real, $value) : @chgrp($real, $value);
        }

        return false;
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        return @mkdir($this->real($path), $mode, true);
    }

    public function unlink(string $path): bool
    {
        return @unlink($this->real($path));
    }

    public function rename(string $path_from, string $path_to): bool
    {
        return @rename($this->real($path_from), $this->real($path_to));
    }

    /**
     * Never used: the wrapper is registered as a plain URL stream, not as a
     * filter in a bucket brigade. Required by the parent class signature.
     *
     * @param resource $in
     * @param resource $out
     */
    public function filter($in, $out, &$consumed, bool $closing): int
    {
        return \PSFS_PASS_ON;
    }
}
