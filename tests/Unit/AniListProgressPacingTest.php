<?php

/**
 * Consequence tests for phlix-anilist-006 and phlix-anilist-040.
 *
 * 006 (HIGH): the playback-stop EVENT path dialed AniList inline — the full
 * probe+mutation ladder (with its retry sleeps) ran inside the request-
 * serving worker. It now enqueues onto a bounded, coalesced backlog drained
 * by a throttled one-shot timer (the enrichQueue shape), and every dial is
 * proven absent from the event path through a fake client that would THROW
 * if HTTP were ever reached.
 *
 * 040 (LOW): pageSleep()'s Timer::sleep fallback usleep()ed the FULL pacing
 * interval per page (a 100-page walk blocked ~70s per status). The fallback
 * is now bounded to the block cap and announced once per enable cycle.
 *
 * Laws pinned here:
 * 1. onPlaybackStopped() performs ZERO outbound calls; the resolved write
 *    appears on the backlog and one drain arm per pending burst;
 * 2. the armed tick runs the ladder (viewer pairing, monotonic probe, save)
 *    exactly once per tick, re-arms only while the backlog remains, and the
 *    viewer pairing latch holds across ticks (one Viewer probe per cycle);
 * 3. the backlog COALESCES per series with newest-episode-wins;
 * 4. onDisable() drops the progress backlog and makes an outstanding tick
 *    stale (generation law shared with the enrichment chain — it never dials
 *    after disable);
 * 5. a closed SYNC gate at tick time drops the backlog instead of holding
 *    writes hostage;
 * 6. a full queue drops the NEW series loudly but never blocks coalescing an
 *    already-queued one;
 * 7. a failed arm keeps the backlog queued (next enqueue re-arms) and the
 *    deferral is logged;
 * 8. a throwing drain loses only its own entry, warns, and keeps the chain
 *    (the enrichment drain's M-ANILIST-06 posture);
 * 9. pageSleep prefers the cooperative yield, caps the degraded fallback at
 *    the block cap, never queries the runtime for a non-positive interval,
 *    and announces degradation exactly once per enable cycle;
 * 10. offline (no Workerman in vendor — suggested-only dependency) the
 *     production cooperativeSleepAvailable() probe is FALSE, so the bounded
 *     fallback is the shipped default path this test environment exercises;
 * 11. the token-account pairing check is three-state (phlix-anilist-011
 *     review round 1): a genuine decline bills the bounded-retry law, but a
 *     shared-budget pause before the check ever dials is an un-billed
 *     PROGRESS_DEFERRED — starvation must never spend retries on a dial
 *     that never happened.
 *
 * The drain timer is observed through the protected addOneShotTimer() seam
 * (the AniListDrainGateTest posture); the pacing branches through the
 * protected cooperativeSleepAvailable()/microSleep() seam pair.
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
use Phlix\Shared\Events\Playback\PlaybackStopped;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class AniListProgressPacingTest extends TestCase
{
    /** The block cap shipped for degraded page pacing (PAGE_SLEEP_BLOCK_CAP_SEC). */
    private const BLOCK_CAP_SEC = 0.05;

    // ------------------------------------------------------------- helpers

    private function setProp(object $obj, string $name, mixed $value): void
    {
        $prop = new \ReflectionProperty(AniListPlugin::class, $name);
        $prop->setAccessible(true);
        $prop->setValue($obj, $value);
    }

    private function getProp(object $obj, string $name): mixed
    {
        $prop = new \ReflectionProperty(AniListPlugin::class, $name);
        $prop->setAccessible(true);

        return $prop->getValue($obj);
    }

    /**
     * Typed boundary for reflection reads that the test indexes or counts —
     * narrowing happens with a real is_array check, never a phpdoc override.
     *
     * @return array<mixed, mixed>
     */
    private function getArrayProp(object $obj, string $name): array
    {
        $value = $this->getProp($obj, $name);

        if (!is_array($value)) {
            $this->fail(sprintf('reflected property %s must be an array, got %s', $name, get_debug_type($value)));
        }

        return $value;
    }

    private function invokePrivate(object $obj, string $name, mixed ...$args): mixed
    {
        $method = new \ReflectionMethod(AniListPlugin::class, $name);
        $method->setAccessible(true);

        return $method->invoke($obj, ...$args);
    }

    /**
     * Plugin spy recording every one-shot arm through the protected seam;
     * addRepeatingTimer returns null so no periodic chain ever starts.
     */
    private function makeArmedSpy(): ProgressArmedSpyPlugin
    {
        return new ProgressArmedSpyPlugin();
    }

    /**
     * API double whose three sync entry points count calls and NEVER touch
     * HTTP — the transport double throws, so any accidental dial explodes
     * instead of silently passing.
     */
    private function makeFakeApi(string $viewerName = 'user'): ProgressFakeApi
    {
        return new ProgressFakeApi(new ProgressPacingUnusedHttp(), $viewerName);
    }

    /**
     * Wire a spy plugin: configured settings (username pairs with the fake
     * viewer), enabled master flag, one-episode media row for the event path.
     *
     * @param array<string, mixed> $rowOverrides
     *
     * @return array{0: ProgressArmedSpyPlugin, 1: ProgressFakeApi, 2: RecordingAniListLogger, 3: ItemRepository}
     */
    private function makeWiredPlugin(array $rowOverrides = []): array
    {
        $plugin = $this->makeArmedSpy();
        $api = $this->makeFakeApi();
        $logger = new RecordingAniListLogger();

        $settings = new AniListSettings(
            accessToken: 'test-token',
            username: 'user',
            syncEnabled: true,
        );

        $repo = new ItemRepository();
        $repo->rows['m1'] = array_merge([
            'id' => 'm1',
            'name' => 'Test Anime',
            'type' => 'episode',
            'path' => '/test.mkv',
            'metadata' => [
                'mal_id' => 1,
                'anilist_id' => 123,
                'episode_number' => 5,
            ],
        ], $rowOverrides);

        $this->setProp($plugin, 'settings', $settings);
        $this->setProp($plugin, 'enabled', true);
        $this->setProp($plugin, 'api', $api);
        $this->setProp($plugin, 'logger', $logger);
        $this->setProp($plugin, 'itemRepository', $repo);

        return [$plugin, $api, $logger, $repo];
    }

    private function stopEvent(): PlaybackStopped
    {
        return new PlaybackStopped('session-1', 'user-1', 'm1', 'device-1', 0, true);
    }

    // ------------------------------------------------- 006: event path laws

    public function testStopEventEnqueuesWithoutAnyDial(): void
    {
        [$plugin, $api, $logger] = $this->makeWiredPlugin();

        $plugin->onPlaybackStopped($this->stopEvent());

        // The event path performs ZERO outbound calls — not even the Viewer
        // pairing probe (it lives inside syncProgressToAniList).
        $this->assertSame(0, $api->viewerCalls, 'event path must not probe the viewer');
        $this->assertSame(0, $api->probeCalls, 'event path must not probe progress');
        $this->assertSame([], $api->saveOrder, 'event path must not save progress');
        $this->assertCount(0, $logger->records, 'quiet enqueue needs no log noise');

        $this->assertSame([123 => 5], $this->getProp($plugin, 'progressQueue'));
        $this->assertCount(1, $plugin->oneShotArms, 'one arm for the pending write');
        $this->assertTrue($this->getProp($plugin, 'progressDrainArmed'));
    }

    public function testArmedTickRunsTheLadderOnceAndStaysSilentWhenEmpty(): void
    {
        [$plugin, $api] = $this->makeWiredPlugin();

        $plugin->onPlaybackStopped($this->stopEvent());
        ($plugin->oneShotArms[0])();

        $this->assertSame(1, $api->viewerCalls, 'pairing gate dialled once on the tick');
        $this->assertSame(1, $api->probeCalls, 'monotonic probe ran on the tick');
        $this->assertSame([123], $api->saveOrder, 'the queued series was written');
        $this->assertSame([5], $api->saveEpisodes, 'the queued episode was written');

        $this->assertSame([], $this->getProp($plugin, 'progressQueue'));
        $this->assertCount(1, $plugin->oneShotArms, 'drained queue must NOT re-arm');
        $this->assertFalse($this->getProp($plugin, 'progressDrainArmed'));
    }

    public function testBurstCoalescesPerSeriesNewestEpisodeWins(): void
    {
        [$plugin, $api] = $this->makeWiredPlugin();

        $this->invokePrivate($plugin, 'enqueueProgressSync', 123, 9);
        $this->invokePrivate($plugin, 'enqueueProgressSync', 123, 5);

        $this->assertSame([123 => 9], $this->getProp($plugin, 'progressQueue'), 'newest-wins coalesce');
        $this->assertCount(1, $plugin->oneShotArms, 'the armed flag prevents double-arming');

        ($plugin->oneShotArms[0])();

        $this->assertSame([9], $api->saveEpisodes, 'the coalesced newest episode is what reaches the remote');
        $this->assertSame([], $this->getProp($plugin, 'progressQueue'));
    }

    public function testTwoSeriesDrainOnePerTickWithReArmChain(): void
    {
        [$plugin, $api] = $this->makeWiredPlugin();

        $this->invokePrivate($plugin, 'enqueueProgressSync', 123, 5);
        $this->invokePrivate($plugin, 'enqueueProgressSync', 456, 8);

        $this->assertSame([123 => 5, 456 => 8], $this->getProp($plugin, 'progressQueue'));
        $this->assertCount(1, $plugin->oneShotArms, 'a burst arms exactly one chain');

        ($plugin->oneShotArms[0])();

        $this->assertSame([123], $api->saveOrder, 'one entry per tick, FIFO');
        $this->assertSame([456 => 8], $this->getProp($plugin, 'progressQueue'));
        $this->assertCount(2, $plugin->oneShotArms, 'non-empty backlog re-arms');

        ($plugin->oneShotArms[1])();

        $this->assertSame([123, 456], $api->saveOrder, 'second tick drains the remainder');
        $this->assertCount(2, $plugin->oneShotArms, 'chain ends when the queue empties');
        $this->assertSame(1, $api->viewerCalls, 'the pairing latch holds across ticks (one probe per cycle)');
    }

    public function testStaleTickAfterDisableNeverDials(): void
    {
        [$plugin, $api] = $this->makeWiredPlugin();

        $plugin->onPlaybackStopped($this->stopEvent());
        $tick = $plugin->oneShotArms[0];

        $plugin->onDisable();

        $this->assertSame([], $this->getProp($plugin, 'progressQueue'), 'disable drops the backlog');
        $this->assertFalse($this->getProp($plugin, 'progressDrainArmed'));

        $tick();

        $this->assertSame(0, $api->viewerCalls, 'stale tick must not dial');
        $this->assertSame(0, $api->probeCalls, 'stale tick must not dial');
        $this->assertSame([], $api->saveOrder, 'stale tick must not dial');
        $this->assertCount(1, $plugin->oneShotArms, 'a stale tick does not resurrect the chain');
    }

    public function testClosedSyncGateTickDropsBacklog(): void
    {
        [$plugin, $api] = $this->makeWiredPlugin();

        $this->invokePrivate($plugin, 'enqueueProgressSync', 123, 5);

        $settings = new AniListSettings(
            accessToken: 'test-token',
            username: 'user',
            syncEnabled: false,
        );
        $this->setProp($plugin, 'settings', $settings);

        ($plugin->oneShotArms[0])();

        $this->assertSame([], $api->saveOrder, 'a closed sync gate must not write');
        $this->assertSame([], $this->getProp($plugin, 'progressQueue'), 'backlog dropped, not held');
        $this->assertCount(1, $plugin->oneShotArms, 'the chain ends at the closed gate');
    }

    public function testQueueCapDropsNewSeriesLoudlyButNeverCoalesce(): void
    {
        [$plugin, $api, $logger] = $this->makeWiredPlugin();

        $backlog = [];
        for ($id = 1; $id <= 100; $id++) {
            $backlog[$id] = 1;
        }
        $this->setProp($plugin, 'progressQueue', $backlog);

        $this->invokePrivate($plugin, 'enqueueProgressSync', 101, 3);

        $this->assertCount(100, $this->getArrayProp($plugin, 'progressQueue'), 'cap holds');
        $this->assertArrayNotHasKey(101, $this->getArrayProp($plugin, 'progressQueue'));
        $this->assertTrue(
            $logger->hasRecord('warning', 'AniList: progress queue full, dropping write'),
            'the drop is loud'
        );

        // An already-queued series must still coalesce at the cap: refusing
        // it would lose the newest episode of a series already being tracked.
        $this->invokePrivate($plugin, 'enqueueProgressSync', 50, 9);

        $queue = $this->getArrayProp($plugin, 'progressQueue');
        $this->assertSame(9, $queue[50]);
        $this->assertSame([], $api->saveOrder);
    }

    public function testArmFailureKeepsBacklogQueuedAndNotesDeferral(): void
    {
        [$plugin, $api, $logger] = $this->makeWiredPlugin();
        $plugin->armSucceeds = false;

        $plugin->onPlaybackStopped($this->stopEvent());

        $this->assertSame([123 => 5], $this->getProp($plugin, 'progressQueue'), 'write kept for the next chance');
        $this->assertFalse($this->getProp($plugin, 'progressDrainArmed'), 'flag honest when the arm failed');
        $this->assertTrue(
            $logger->hasRecord('debug', 'AniList: progress timer unavailable, deferring drain'),
            'the deferral is recorded'
        );
        $this->assertSame([], $api->saveOrder);

        // Next enqueue re-arms (the flag is clear) — law shared with armDrainTimer.
        $plugin->armSucceeds = true;
        $this->invokePrivate($plugin, 'enqueueProgressSync', 123, 6);

        $this->assertCount(2, $plugin->oneShotArms, 'the second enqueue attempts its own arm');
        $this->assertTrue($this->getProp($plugin, 'progressDrainArmed'));
    }

    public function testThrowingDrainRequeuesEntryWithinBoundedRetriesAndContinuesChain(): void
    {
        // Requeue-before-pop law (phlix-anilist-011): a ladder that throws is
        // logged, bills one attempt, and its entry stays queued for a bounded
        // retry — the old shape unset the entry before dialing and lost the
        // write with the event already fired once.
        [$plugin, $api, $logger] = $this->makeWiredPlugin();
        $api->throwOnProbe = true;

        $this->invokePrivate($plugin, 'enqueueProgressSync', 123, 5);
        $this->invokePrivate($plugin, 'enqueueProgressSync', 456, 8);

        ($plugin->oneShotArms[0])();

        $this->assertSame(
            [123 => 5, 456 => 8],
            $this->getProp($plugin, 'progressQueue'),
            'the throwing entry stays queued, the rest is untouched'
        );
        $this->assertSame(
            [123 => 1],
            $this->getProp($plugin, 'progressAttempts'),
            'the failed ladder bills exactly one attempt'
        );
        $this->assertTrue(
            $logger->hasRecord('warning', 'AniList: progress queue drain failed'),
            'the escaping throw is logged loudly'
        );
        $this->assertTrue(
            $logger->hasRecord('warning', 'AniList: progress write failed; entry stays queued for bounded retry'),
            'the bounded-retry law is announced'
        );
        $this->assertCount(2, $plugin->oneShotArms, 'the chain continues despite the throw');

        $api->throwOnProbe = false;
        ($plugin->oneShotArms[1])();

        $this->assertSame([123], $api->saveOrder, 'the retried head writes on its second chance');
        $this->assertSame([456 => 8], $this->getProp($plugin, 'progressQueue'), 'the rest survives');

        ($plugin->oneShotArms[2])();

        $this->assertSame([123, 456], $api->saveOrder, 'the backlog drains in FIFO order');
        $this->assertSame([], $this->getProp($plugin, 'progressQueue'), 'the completed ladder pops');
        $this->assertSame([], $this->getProp($plugin, 'progressAttempts'), 'attempt map clears with the entry');
    }

    // ------------------------- pairing pause vs refusal (r1 three-state law)

    /** @var list<string> scratch ledger dirs this test class planted. */
    private array $ledgerDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->ledgerDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($dir);
        }

        $this->ledgerDirs = [];
    }

    /**
     * Ledger-on spy: the same timer-seam posture as makeArmedSpy, but the
     * shared budget slot lives in a scratch directory (real ledger code,
     * real clock), so a test can plant a future next-allowed and starve the
     * pairing check's claim — or let the first claim grant freely.
     *
     * @return array{0: ProgressLedgerSpyPlugin, 1: ProgressFakeApi, 2: RecordingAniListLogger}
     */
    private function makeLedgerSpyPlugin(string $viewerName = 'user'): array
    {
        $dir = sys_get_temp_dir() . '/phlix-anilist-r1-' . getmypid() . '-' . bin2hex(random_bytes(4));
        $this->ledgerDirs[] = $dir;
        mkdir($dir, 0700, true);

        $plugin = new ProgressLedgerSpyPlugin($dir);

        $api = $this->makeFakeApi($viewerName);
        $logger = new RecordingAniListLogger();

        $this->setProp($plugin, 'settings', new AniListSettings(
            accessToken: 'test-token',
            username: 'user',
            syncEnabled: true,
        ));
        $this->setProp($plugin, 'enabled', true);
        $this->setProp($plugin, 'api', $api);
        $this->setProp($plugin, 'logger', $logger);
        $this->setProp($plugin, 'itemRepository', new ItemRepository());

        return [$plugin, $api, $logger];
    }

    private function ledgerSlotPath(string $dir): string
    {
        return $dir . '/phlix-anilist-budget-' . hash('sha256', 'user') . '.slot';
    }

    /** Plant a far-future next-allowed (0600, the mode the ledger demands). */
    private function plantFutureSlot(string $path): void
    {
        $previous = umask(0077);
        $handle = fopen($path, 'c');
        umask($previous);

        $this->assertNotFalse($handle);
        $this->assertNotFalse(fwrite($handle, '9999999999.000000'));
        fclose($handle);
    }

    public function testBudgetPausedPairingCheckDefersUnbilled(): void
    {
        // Three-state pairing (phlix-anilist-011, review round 1): a budget
        // pause BEFORE the check dials is an un-billed PROGRESS_DEFERRED —
        // nothing is dialed, nothing is popped, no attempt is spent, and the
        // chain re-arms to try the pairing check again next tick.
        [$plugin, $api, $logger] = $this->makeLedgerSpyPlugin();
        $this->plantFutureSlot($this->ledgerSlotPath($plugin->ledgerDir));

        $this->invokePrivate($plugin, 'enqueueProgressSync', 123, 5);
        ($plugin->oneShotArms[0])();

        $this->assertSame(0, $api->viewerCalls, 'a starved check never reaches its dial');
        $this->assertSame(0, $api->probeCalls, 'the ladder stops before the probe');
        $this->assertSame([], $api->saveOrder, 'no blind writes under starvation');
        $this->assertSame(
            [123 => 5],
            $this->getProp($plugin, 'progressQueue'),
            'the paused entry is neither popped nor re-ordered'
        );
        $this->assertSame(
            [],
            $this->getProp($plugin, 'progressAttempts'),
            'a pause must not bill the bounded-retry budget'
        );
        $this->assertFalse($this->getProp($plugin, 'viewerVerified'), 'a pause never latches');
        $this->assertTrue(
            $logger->hasRecord('debug', 'AniList: token-account check paused under the shared request budget'),
            'the pause is recorded at the check itself'
        );
        $this->assertFalse(
            $logger->hasRecord('warning', 'AniList: progress write failed'),
            'starvation is not announced as a write failure'
        );
        $this->assertCount(2, $plugin->oneShotArms, 'the deferred tick re-arms the chain');
    }

    public function testRefusedPairingCheckStillBillsBoundedRetry(): void
    {
        // The other half of the three-state law: a REAL pairing refusal
        // (dial ran, name mismatched) still bills the bounded-retry law —
        // the pause exemption must not launder genuine refusals into
        // infinite requeues.
        [$plugin, $api, $logger] = $this->makeLedgerSpyPlugin('someone-else');

        $this->invokePrivate($plugin, 'enqueueProgressSync', 123, 5);
        ($plugin->oneShotArms[0])();

        $this->assertSame(1, $api->viewerCalls, 'a granted slot lets the check dial once');
        $this->assertSame(0, $api->probeCalls, 'the refusal stops the ladder before the probe');
        $this->assertSame([123 => 5], $this->getProp($plugin, 'progressQueue'), 'the refused entry stays queued');
        $this->assertSame(
            [123 => 1],
            $this->getProp($plugin, 'progressAttempts'),
            'a refusal — unlike a pause — bills exactly one attempt'
        );
        $this->assertFalse($this->getProp($plugin, 'viewerVerified'), 'a refusal never latches');
        $this->assertTrue(
            $logger->hasRecord('error', 'AniList: configured username does not address the token account'),
            'the mismatch itself stays loud (phlix-anilist-022)'
        );
        $this->assertTrue(
            $logger->hasRecord('warning', 'AniList: progress write failed; entry stays queued for bounded retry'),
            'the bounded-retry law is announced for the refusal'
        );
        $this->assertCount(2, $plugin->oneShotArms, 'the chain continues within the bound');
    }

    // --------------------------------------------- 040: pageSleep pacing

    public function testPageSleepCooperativeYieldConsumesTheWholeInterval(): void
    {
        $logger = new RecordingAniListLogger();
        $plugin = $this->makePacingSpy(true, $logger);

        $plugin->pace(0.7);

        $this->assertSame([0.7], $plugin->coopArgs, 'the full interval is handed to the yield');
        $this->assertSame([], $plugin->microSleeps, 'a cooperative host must never block');
        $this->assertCount(0, $logger->records, 'cooperative pacing is quiet');
    }

    public function testPageSleepNeverQueriesTheRuntimeForNonPositiveIntervals(): void
    {
        $logger = new RecordingAniListLogger();
        $plugin = $this->makePacingSpy(false, $logger);

        $plugin->pace(0.0);
        $plugin->pace(-1.0);

        $this->assertSame([], $plugin->coopArgs, 'a zero wait is a no-op before any runtime question');
        $this->assertSame([], $plugin->microSleeps);
        $this->assertCount(0, $logger->records);
    }

    public function testPageSleepDegradedFallbackIsCappedAndAnnouncedOnce(): void
    {
        $logger = new RecordingAniListLogger();
        $plugin = $this->makePacingSpy(false, $logger);

        $plugin->pace(0.7);
        $plugin->pace(0.7);

        $this->assertSame(
            [self::BLOCK_CAP_SEC, self::BLOCK_CAP_SEC],
            $plugin->microSleeps,
            'the requested 0.7s wait blocks at most the cap per page (~5s per walk, not ~69s)'
        );

        $warnings = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r['level'] === 'warning'
                && str_contains($r['message'], 'cooperative pacing unavailable')
        ));
        $this->assertCount(1, $warnings, 'the degradation is announced once per enable cycle');

        // The latch belongs to the enable cycle: after a disable/enable the
        // next degraded walk re-announces (law shared with the other latches).
        $this->setProp($plugin, 'enabled', true);
        $plugin->onDisable();
        $plugin->pace(0.7);

        $this->assertSame(
            [self::BLOCK_CAP_SEC, self::BLOCK_CAP_SEC, self::BLOCK_CAP_SEC],
            $plugin->microSleeps
        );

        $warningsAfterCycle = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r['level'] === 'warning'
                && str_contains($r['message'], 'cooperative pacing unavailable')
        ));
        $this->assertCount(2, $warningsAfterCycle, 'a fresh cycle re-reports a still-broken runtime');
    }

    public function testProductionCooperativeSleepProbeIsUnavailableOffline(): void
    {
        // workerman is a SUGGESTED dependency and absent from vendor/, and no
        // test aliases Workerman\Timer — so the shipped probe answer here is
        // the degraded branch: the capped fallback is the code path the
        // tests above exercise by spy. This pins the environment law itself.
        $plugin = new AniListPlugin();

        $this->assertFalse(
            $this->invokePrivate($plugin, 'cooperativeSleepAvailable', 0.7),
            'offline the runtime cannot yield; the bounded fallback must own the pacing'
        );
    }

    /**
     * Pacing spy: the two runtime questions (can we yield? / block n) sit
     * behind the protected seams added for phlix-anilist-040.
     */
    private function makePacingSpy(bool $cooperative, LoggerInterface $logger): ProgressPacingSpyPlugin
    {
        return new ProgressPacingSpyPlugin($cooperative, $logger);
    }
}

/**
 * Timer-seam spy recording every one-shot arm (phlix-anilist-006 posture);
 * named so the widened phpstan run sees the recorded members statically.
 */
final class ProgressArmedSpyPlugin extends AniListPlugin
{
    /** @var list<callable> */
    public array $oneShotArms = [];

    public bool $armSucceeds = true;

    protected function addOneShotTimer(int $delaySeconds, callable $callback): bool
    {
        $this->oneShotArms[] = $callback;

        return $this->armSucceeds;
    }

    protected function addRepeatingTimer(int $intervalSeconds, callable $callback): ?int
    {
        return null;
    }

    protected function budgetSlotPath(): ?string
    {
        return null;
    }
}

/**
 * Transport double that explodes on any dial — the "event path performs zero
 * outbound calls" law is only honest if HTTP is unreachable by construction.
 */
final class ProgressPacingUnusedHttp implements HttpClientInterface
{
    public function post(string $url, array $data, array $headers = []): array
    {
        throw new \LogicException('progress/pacing tests must never dial HTTP');
    }

    public function get(string $url, array $params = [], array $headers = []): array
    {
        throw new \LogicException('progress/pacing tests must never dial HTTP');
    }
}

/**
 * API double whose three sync entry points count calls and never reach the
 * transport. viewer() narrows its native return to non-null covariance: the
 * double always answers with a viewer payload.
 */
final class ProgressFakeApi extends AniListApi
{
    /** @var list<int> */
    public array $saveOrder = [];

    /** @var list<int> */
    public array $saveEpisodes = [];

    public int $viewerCalls = 0;

    public int $probeCalls = 0;

    public bool $throwOnProbe = false;

    public ?int $probeResult = null;

    public function __construct(HttpClientInterface $http, public string $viewerName = 'user')
    {
        parent::__construct($http);
    }

    /**
     * @return array<string, mixed>
     */
    public function viewer(): array
    {
        $this->viewerCalls++;

        return ['id' => 7, 'name' => $this->viewerName];
    }

    public function getMediaListProgress(int $mediaId): ?int
    {
        $this->probeCalls++;

        if ($this->throwOnProbe === true) {
            throw new \RuntimeException('probe exploded');
        }

        return $this->probeResult;
    }

    public function saveEpisodeProgress(
        int $mediaId,
        int $episode,
        ?int $score = null,
        ?string $status = null
    ): array {
        $this->saveOrder[] = $mediaId;
        $this->saveEpisodes[] = $episode;

        return ['id' => 1, 'mediaId' => $mediaId, 'progress' => $episode];
    }
}

/**
 * Ledger-on spy: same timer-seam posture as ProgressArmedSpyPlugin, but the
 * shared budget slot lives in a scratch directory so tests can plant a
 * future next-allowed and starve claims.
 */
final class ProgressLedgerSpyPlugin extends AniListPlugin
{
    /** @var list<callable> */
    public array $oneShotArms = [];

    public function __construct(public string $ledgerDir)
    {
        parent::__construct();
    }

    protected function addOneShotTimer(int $delaySeconds, callable $callback): bool
    {
        $this->oneShotArms[] = $callback;

        return true;
    }

    protected function addRepeatingTimer(int $intervalSeconds, callable $callback): ?int
    {
        return null;
    }

    protected function syncLockDir(): string
    {
        return $this->ledgerDir;
    }
}

/**
 * Pacing spy: the two runtime questions (can we yield? / block n) sit behind
 * the protected seams added for phlix-anilist-040.
 */
final class ProgressPacingSpyPlugin extends AniListPlugin
{
    /** @var list<float> */
    public array $coopArgs = [];

    /** @var list<float> */
    public array $microSleeps = [];

    public function __construct(
        private readonly bool $cooperative,
        LoggerInterface $logger
    ) {
        parent::__construct(logger: $logger);
    }

    /** Public shim so the test may drive the protected pageSleep(). */
    public function pace(float $seconds): void
    {
        $this->pageSleep($seconds);
    }

    protected function cooperativeSleepAvailable(float $seconds): bool
    {
        $this->coopArgs[] = $seconds;

        return $this->cooperative;
    }

    protected function microSleep(float $seconds): void
    {
        $this->microSleeps[] = $seconds;
    }
}
