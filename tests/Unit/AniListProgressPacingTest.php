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
 * 12. on a non-yielding transport a shared-budget wait this host cannot sleep
 *     (anilist-069 / S-anilist-018) does NOT under-pay the page and compound
 *     the ledger debt until the walk aborts to page 1 — it saves the page
 *     cursor and hands the owed page to a one-shot scheduler hop that resumes
 *     the SAME walk under the SAME delta watermark. A cooperative host pays
 *     the wait in-process and never defers; a long fixture walk finishes
 *     across ticks, advancing page by page, never restarting.
 * 13. the coverage verdict of the statuses a prior hop walked travels in the
 *     saved position (S-anilist-018 round 1): the resume hop SKIPS everything
 *     ahead of the saved page, so a capped or API-faulted status ahead of it
 *     must still hold the delta watermark and must still bar the removal sweep
 *     — a skipped status is not a covered one. The armed hop itself is refused
 *     by the generation guard (a stale cycle) and by the cleared-position
 *     guard, and dials its saved page when neither refuses.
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
use Psr\Log\NullLogger;

final class AniListProgressPacingTest extends TestCase
{
    /** The block cap shipped for degraded page pacing (PAGE_SLEEP_BLOCK_CAP_SEC). */
    private const BLOCK_CAP_SEC = 0.05;

    /**
     * The pagination cap shipped for a status walk (MAX_SYNC_PAGES). Mirrored
     * here as the fixture's dial count; drift is policed by the pins that
     * assert the cap warning really fired.
     */
    private const MAX_SYNC_PAGES = 100;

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

    /**
     * Typed boundary for reflection reads the test increments — narrowing
     * happens with a real is_int check, never a cast of mixed (phpstan L9).
     */
    private function getIntProp(object $obj, string $name): int
    {
        $value = $this->getProp($obj, $name);

        if (!is_int($value)) {
            $this->fail(sprintf('reflected property %s must be an int, got %s', $name, get_debug_type($value)));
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

    // ------------------------------- 069 / S-018: walk deferral on blocking

    private function newDeferDir(): string
    {
        $dir = sys_get_temp_dir() . '/anilist-s18-' . bin2hex(random_bytes(6));
        $this->ledgerDirs[] = $dir;

        return $dir;
    }

    private function deferSlotPath(string $dir, string $username): string
    {
        return $dir . '/phlix-anilist-budget-' . hash('sha256', $username) . '.slot';
    }

    /** Plant a 0600 slot file the way the production law creates it. */
    private function plantDeferSlot(string $path, string $value): void
    {
        @mkdir(dirname($path), 0700, true);
        $previous = umask(0077);
        $handle = fopen($path, 'c');
        umask($previous);
        $this->assertNotFalse($handle);
        $this->assertNotFalse(fwrite($handle, $value));
        fclose($handle);
    }

    /**
     * Wire a ledger-on walk spy: pairing pre-confirmed (so the only budget
     * claims are the walk's pages), fake clock, scratch election dir.
     *
     * @return array{0: WalkDeferPlugin, 1: WalkDeferApi, 2: NullLogger&object{records: list<array{0: string, 1: string, 2: array<string, mixed>}>}}
     */
    private function makeWalkPlugin(bool $cooperative, int $fullPagesPerStatus): array
    {
        $dir = $this->newDeferDir();
        $api = new WalkDeferApi($fullPagesPerStatus);
        $logger = new class extends NullLogger {
            /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
            public array $records = [];

            public function debug(string|\Stringable $m, array $c = []): void
            {
                $this->records[] = ['debug', (string) $m, $c];
            }

            public function info(string|\Stringable $m, array $c = []): void
            {
                $this->records[] = ['info', (string) $m, $c];
            }

            public function warning(string|\Stringable $m, array $c = []): void
            {
                $this->records[] = ['warning', (string) $m, $c];
            }
        };

        $plugin = new WalkDeferPlugin($dir, $cooperative);
        $set = static function (string $n, mixed $v) use ($plugin): void {
            (new \ReflectionProperty(AniListPlugin::class, $n))->setValue($plugin, $v);
        };
        $set('settings', new AniListSettings(accessToken: 'test-token', username: 'defer-user', syncEnabled: true));
        $set('enabled', true);
        $set('api', $api);
        $set('logger', $logger);
        $set('itemRepository', new ItemRepository());
        $set('viewerVerified', true);

        return [$plugin, $api, $logger];
    }

    private function runWalk(AniListPlugin $plugin): void
    {
        (new \ReflectionMethod($plugin, 'syncWatchlistFromAniList'))->invoke($plugin);
    }

    private function runScheduledSync(AniListPlugin $plugin): void
    {
        (new \ReflectionMethod($plugin, 'runScheduledSync'))->invoke($plugin);
    }

    public function test_blockingHostOwedBudgetWaitDefersThePageInsteadOfUnderPaying(): void
    {
        [$plugin, $api, $logger] = $this->makeWalkPlugin(false, 5);
        // Account booked 5s out (under the 30s starvation cap): the wait is
        // real but unpayable in-process on this host.
        $this->plantDeferSlot($this->deferSlotPath($plugin->dir, 'defer-user'), '1005.000000');

        $this->runWalk($plugin);

        $this->assertSame(0, $api->listCalls, 'the owed page is NOT dialed under-paid');
        $resume = $this->getProp($plugin, 'walkResume');
        $this->assertIsArray($resume, 'the page cursor is saved for the next hop');
        $this->assertSame('CURRENT', $resume['status']);
        $this->assertSame(1, $resume['page']);
        $this->assertCount(1, $plugin->oneShotArms, 'a one-shot resume hop is armed');
        $this->assertSame(6, $plugin->oneShotArms[0]['delay'], 'ceil(wait) + the 1s scheduler floor');
        $this->assertFalse(
            $this->hasRecord($logger->records, 'watchlist sync completed'),
            'a deferred walk is unfinished — no completed line, no cursor advance'
        );
        $this->assertTrue(
            $this->hasRecord($logger->records, 'deferred to the scheduler under the shared request budget'),
            'the deferral is announced'
        );
    }

    public function test_cooperativeHostPaysTheWaitInProcessAndNeverDefers(): void
    {
        [$plugin, $api, $logger] = $this->makeWalkPlugin(true, 0);
        // Same booked slot, but a yielding runtime sleeps the whole wait, so
        // the walk keeps going and ends on its short first page.
        $this->plantDeferSlot($this->deferSlotPath($plugin->dir, 'defer-user'), '1005.000000');

        $this->runWalk($plugin);

        $this->assertGreaterThan(0, $api->listCalls, 'the cooperative host dials on');
        $this->assertNull($this->getProp($plugin, 'walkResume'), 'a paid wait never defers');
        $this->assertCount(0, $plugin->oneShotArms);
        $this->assertTrue($this->hasRecord($logger->records, 'watchlist sync completed'));
    }

    public function test_resumeContinuesAtTheSavedPageUnderTheSameWatermark(): void
    {
        [$plugin, $api] = $this->makeWalkPlugin(false, 2);
        $this->plantDeferSlot($this->deferSlotPath($plugin->dir, 'defer-user'), '1005.000000');

        // Hop 1: page 1 owed -> deferred, nothing dialed.
        $this->runWalk($plugin);
        $this->assertSame(0, $api->listCalls);

        // Hop 2: the slot comes due (advance the fake clock by the armed
        // delay), the saved page is dialed and page 2 is then owed -> deferred
        // at page 2. The key law: it resumes at the SAVED page, never page 1.
        $plugin->fakeNow += $plugin->oneShotArms[0]['delay'];
        $this->runWalk($plugin);
        $this->assertSame([['CURRENT', 1]], $api->calls, 'the resumed hop dials the saved page 1');
        $resume = $this->getProp($plugin, 'walkResume');
        $this->assertIsArray($resume);
        $this->assertSame(2, $resume['page'], 'the next owed page is 2, not a restart at 1');

        $plugin->fakeNow += $plugin->oneShotArms[1]['delay'];
        $this->runWalk($plugin);
        $this->assertSame([['CURRENT', 1], ['CURRENT', 2]], $api->calls, 'page 2 dialed; never back to 1');

        // Hop 4: page 3 is the short page that ends CURRENT; COMPLETED page 1
        // is then owed and deferred.
        $plugin->fakeNow += $plugin->oneShotArms[2]['delay'];
        $this->runWalk($plugin);
        $this->assertSame([['CURRENT', 1], ['CURRENT', 2], ['CURRENT', 3]], $api->calls);
        $resume = $this->getProp($plugin, 'walkResume');
        $this->assertIsArray($resume);
        $this->assertSame('COMPLETED', $resume['status'], 'CURRENT finished; COMPLETED now owes');
        $this->assertSame(1, $resume['page']);
        $this->assertSame(
            $this->getProp($plugin, 'walkWatermark'),
            $resume['watermark'],
            'the resumed walk rides the ORIGINAL pre-walk watermark'
        );
    }

    public function test_longFixtureWalkCompletesAcrossTicksWithoutRestarting(): void
    {
        // >150 pages: 4 statuses of 40 full pages each + the short end page,
        // plus DROPPED ending immediately. Every page is owed on this host, so
        // one hop walks exactly one page; the walk must still FINISH, advancing
        // strictly page-by-page with no status ever restarting at page 1.
        [$plugin, $api, $logger] = $this->makeWalkPlugin(false, 40);
        $this->plantDeferSlot($this->deferSlotPath($plugin->dir, 'defer-user'), '1005.000000');

        $ticks = 0;
        $maxArms = 600;
        while (!$this->hasRecord($logger->records, 'watchlist sync completed') && $ticks < $maxArms) {
            $this->runScheduledSync($plugin);
            if ($ticks === 0) {
                $this->assertSame(0, $api->listCalls, 'first hop defers page 1 unpaid');
            }

            $arms = $plugin->oneShotArms;
            if (count($arms) <= $ticks) {
                break; // no fresh hop armed (walk finished or aborted)
            }

            $plugin->fakeNow += $arms[$ticks]['delay'];
            $ticks++;
        }

        $this->assertTrue(
            $this->hasRecord($logger->records, 'watchlist sync completed'),
            'the >150-page walk completes across ticks (got ' . $api->listCalls . ' dials in ' . $ticks . ' hops)'
        );
        $this->assertGreaterThan(150, $api->listCalls, 'the fixture really walked past 150 pages');

        // No restart: within each status the dialed page numbers are strictly
        // increasing (a restart would re-show page 1 after a higher page).
        $seen = [];
        foreach ($api->calls as [$status, $page]) {
            $last = $seen[$status] ?? 0;
            $this->assertGreaterThan($last, $page, "status {$status} restarted at page {$page} after {$last}");
            $seen[$status] = $page;
        }

        // The cursor advanced exactly once the walk finished.
        $this->assertNull($this->getProp($plugin, 'walkResume'), 'a completed walk holds no resume position');
    }

    public function test_aCappedStatusAheadOfADeferralStillHoldsTheCursorAcrossTheResume(): void
    {
        // S-anilist-018 round 1, critical. CURRENT exhausts MAX_SYNC_PAGES — its
        // coverage verdict is false — and the SAME hop then defers the first
        // COMPLETED page. The resume hop skips CURRENT, so the skip must carry
        // the prior verdict: the delta watermark holds over the 5,000 entries
        // nobody fetched and the removal sweep stays barred.
        [$plugin, $api, $logger] = $this->makeWalkPlugin(false, 2);
        $api->fullPagesByStatus['CURRENT'] = self::MAX_SYNC_PAGES;

        $repo = new ItemRepository();
        // A stamped row whose identity no page of this walk can witness: only a
        // fully covered FULL walk may retract it.
        $repo->rows['ghost'] = [
            'id' => 'ghost',
            'name' => 'Ghost',
            'type' => 'episode',
            'path' => '/media/ghost',
            'metadata' => ['anilist_status' => 'CURRENT', 'anilist_id' => 999],
        ];
        $this->setProp($plugin, 'itemRepository', $repo);
        $this->plantDeferSlot($this->deferSlotPath($plugin->dir, 'defer-user'), '1005.000000');

        $hops = 0;
        $maxHops = 400;
        while (!$this->hasRecord($logger->records, 'watchlist sync completed') && $hops < $maxHops) {
            $this->runScheduledSync($plugin);
            $arms = $plugin->oneShotArms;
            if (count($arms) <= $hops) {
                break; // no fresh hop armed (walk finished or aborted)
            }

            $plugin->fakeNow += $arms[$hops]['delay'];
            $hops++;
        }

        $this->assertTrue(
            $this->hasRecord($logger->records, 'watchlist sync completed'),
            'the walk finishes across hops (got ' . $api->listCalls . ' dials in ' . $hops . ' hops)'
        );
        $cappedDials = 0;
        foreach ($api->calls as [$status, $page]) {
            if ($status === 'CURRENT') {
                $cappedDials++;
            }
        }

        $this->assertGreaterThanOrEqual(
            self::MAX_SYNC_PAGES,
            $cappedDials,
            'CURRENT really walked to the pagination cap (the un-covered state this pin is about)'
        );
        $this->assertTrue(
            $this->hasRecord($logger->records, 'hit the pagination cap'),
            'the cap is announced loudly, as the pagination law requires'
        );
        $this->assertGreaterThan(
            1,
            count($api->calls),
            'the resume hop ran the statuses after the capped one'
        );
        $this->assertNull(
            $this->readCursorOf($plugin),
            'a capped status ahead of a deferral holds the watermark across the resume hop'
        );
        $this->assertSame(
            [],
            $repo->byMetadataSetCalls,
            'the removal sweep never ran: a capped walk is not proof of absence'
        );
        $this->assertSame([], $repo->updateCalls, 'no live stamp was retracted');
    }

    public function test_aResumePositionNamingAnUnwalkedStatusIsDroppedNotWalkedPast(): void
    {
        // Same root cause, the unguarded `continue` variant: a position whose
        // status is not in SYNC_STATUSES cannot be picked up, and must not be
        // trusted either. Skipped whole, the walk would report full coverage
        // with empty survivor sets — advancing the cursor and sweeping.
        [$plugin, $api, $logger] = $this->makeWalkPlugin(true, 1);
        $this->setProp($plugin, 'walkResume', [
            'status' => 'REPEATING',
            'page' => 3,
            'watermark' => 999,
            'cursor' => null,
            'full_set_trusted' => true,
            'covered_so_far' => true,
            'identity' => $this->identityOf($plugin),
        ]);

        $this->runWalk($plugin);

        // The identity matches, so only the status law can refuse this resume.
        $this->assertNull($this->getProp($plugin, 'walkResume'), 'the unresumable position was dropped');
        $this->assertGreaterThan(0, $api->listCalls, 'the walk ran instead of skipping every status');
        $this->assertSame('CURRENT', $api->calls[0][0], 'CURRENT was walked, not skipped');
        $this->assertSame(1, $api->calls[0][1], 'an unresumable position restarts the walk at page 1');
        $this->assertTrue($this->hasRecord($logger->records, 'watchlist sync completed'));
    }

    public function test_theArmedResumeTickRefusesAStaleGenerationAndAClearedPosition(): void
    {
        // The guard body of armWalkResumeTimer() has to be EXECUTED, not just
        // armed: every other pacing pin drives the resume by calling
        // runScheduledSync() itself and never invokes the captured callback.

        // (a) generation clause — a disable bumps it while the position stays.
        [$plugin, $api] = $this->makeWalkPlugin(false, 2);
        $this->plantDeferSlot($this->deferSlotPath($plugin->dir, 'defer-user'), '1005.000000');
        $this->runWalk($plugin);
        $this->assertSame(0, $api->listCalls, 'hop 1 defers the unpaid page');
        $this->assertCount(1, $plugin->oneShotArms);
        $this->setProp($plugin, 'drainGeneration', $this->getIntProp($plugin, 'drainGeneration') + 1);
        ($plugin->oneShotArms[0]['cb'])();
        $this->assertSame(0, $api->listCalls, 'a tick from a disabled cycle never dials');
        $this->assertIsArray($this->getProp($plugin, 'walkResume'), 'the refusal leaves the position alone');

        // (b) position clause — the generation is current but the position is
        // gone (a completed pass consumed it, or configure() dropped it).
        [$live, $liveApi] = $this->makeWalkPlugin(false, 2);
        $this->plantDeferSlot($this->deferSlotPath($live->dir, 'defer-user'), '1005.000000');
        $this->runWalk($live);
        $this->assertSame(0, $liveApi->listCalls);
        $this->setProp($live, 'walkResume', null);
        ($live->oneShotArms[0]['cb'])();
        $this->assertSame(0, $liveApi->listCalls, 'no position, no dial');

        // (c) the positive path — the same callback, generation current and
        // position live, resumes the saved page through runScheduledSync().
        [$armed, $armedApi] = $this->makeWalkPlugin(false, 2);
        $this->plantDeferSlot($this->deferSlotPath($armed->dir, 'defer-user'), '1005.000000');
        $this->runWalk($armed);
        $this->assertSame(0, $armedApi->listCalls);
        $armed->fakeNow += $armed->oneShotArms[0]['delay'];
        ($armed->oneShotArms[0]['cb'])();
        $this->assertSame([['CURRENT', 1]], $armedApi->calls, 'the armed tick dials the saved page, once');
        $resume = $this->getProp($armed, 'walkResume');
        $this->assertIsArray($resume, 'the hop owed the next page and deferred again');
        $this->assertSame(2, $resume['page'], 'the next owed page is 2');
        $this->assertCount(2, $armed->oneShotArms, 'that hop armed its own replacement');
    }

    public function test_resumePositionCarryingAForeignIdentityIsDroppedNotResumed(): void
    {
        [$plugin, $api] = $this->makeWalkPlugin(true, 3);
        $this->setProp($plugin, 'walkResume', [
            'status' => 'CURRENT',
            'page' => 5,
            'watermark' => 12345,
            'cursor' => null,
            'full_set_trusted' => true,
            'covered_so_far' => true,
            'identity' => 'a-foreign-fingerprint',
        ]);

        $this->runWalk($plugin);

        // Foreign position dropped (identity mismatch): the walk re-derives a
        // fresh watermark and restarts CURRENT at page 1 — never resuming a
        // swapped account's saved page 5. Cooperative host pays every wait, so
        // the walk completes in-process and holds no new resume.
        $this->assertNull($this->getProp($plugin, 'walkResume'), 'the stale foreign position was cleared');
        $this->assertSame(1, $api->calls[0][1], 'a dropped resume restarts the status at page 1');
        $this->assertNotSame(12345, $this->getProp($plugin, 'walkWatermark'), 'the foreign watermark was not resumed');
    }

    public function test_configureAndDisableClearTheSavedResumePosition(): void
    {
        [$plugin] = $this->makeWalkPlugin(false, 1);
        $this->setProp($plugin, 'walkResume', [
            'status' => 'CURRENT', 'page' => 2, 'watermark' => 1, 'cursor' => null,
            'full_set_trusted' => true, 'covered_so_far' => true, 'identity' => 'x',
        ]);

        $plugin->configure(['access_token' => 'test-token', 'username' => 'defer-user', 'sync_enabled' => true]);
        $this->assertNull($this->getProp($plugin, 'walkResume'), 'configure() drops a deferred page');

        $this->setProp($plugin, 'walkResume', [
            'status' => 'CURRENT', 'page' => 2, 'watermark' => 1, 'cursor' => null,
            'full_set_trusted' => true, 'covered_so_far' => true, 'identity' => 'x',
        ]);
        $plugin->onDisable();
        $this->assertNull($this->getProp($plugin, 'walkResume'), 'onDisable() drops a deferred page');
    }

    /**
     * @param list<array{0: string, 1: string, 2: array<string, mixed>}> $records
     */
    private function hasRecord(array $records, string $needle): bool
    {
        foreach ($records as $r) {
            if (str_contains($r[1], $needle)) {
                return true;
            }
        }

        return false;
    }

    /** The live account fingerprint a saved position must carry to be resumed. */
    private function identityOf(AniListPlugin $plugin): ?string
    {
        $identity = $this->invokePrivate($plugin, 'cursorIdentity');

        if ($identity !== null && !is_string($identity)) {
            $this->fail('cursorIdentity() must return ?string, got ' . get_debug_type($identity));
        }

        return $identity;
    }

    /** The stored delta watermark, or null when the walk law holds it back. */
    private function readCursorOf(AniListPlugin $plugin): ?int
    {
        $value = $this->invokePrivate($plugin, 'readSyncCursor');

        if ($value !== null && !is_int($value)) {
            $this->fail('readSyncCursor() must return ?int, got ' . get_debug_type($value));
        }

        return $value;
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

/**
 * Ledger-on walk spy for the anilist-069 deferral law. The transport question
 * is pinned (never actually sleeps), the budget clock is fake, the one-shot
 * resume arms are captured, and microSleep is a no-op so the suite never
 * waits. The real pageSleep()/claimBudgetSlot()/syncStatusList code runs.
 */
final class WalkDeferPlugin extends AniListPlugin
{
    public float $fakeNow = 1000.0;

    /** @var list<array{delay: int, cb: callable}> */
    public array $oneShotArms = [];

    public function __construct(public string $dir, public bool $cooperative)
    {
        parent::__construct();
    }

    protected function syncLockDir(): string
    {
        return $this->dir;
    }

    protected function budgetNow(): float
    {
        return $this->fakeNow;
    }

    protected function cooperativeSleepAvailable(float $seconds): bool
    {
        return $this->cooperative;
    }

    protected function microSleep(float $seconds): void
    {
        // No real wall time; the cap-block is a recorded no-op here.
    }

    protected function addOneShotTimer(int $delaySeconds, callable $callback): bool
    {
        $this->oneShotArms[] = ['delay' => $delaySeconds, 'cb' => $callback];

        return true;
    }

    protected function addRepeatingTimer(int $intervalSeconds, callable $callback): ?int
    {
        return null;
    }
}

/**
 * Walk page source for the deferral pins: the four long statuses each answer
 * $fullPagesPerStatus full 50-entry pages then a short (empty) page that ends
 * them; DROPPED ends immediately. Every dial is recorded as [status, page] so
 * the test can prove the walk advances strictly and never restarts.
 */
final class WalkDeferApi extends AniListApi
{
    /** @var list<array{0: string, 1: int}> */
    public array $calls = [];

    public int $listCalls = 0;

    /**
     * Per-status override of the full-page count — a status whose value is at
     * or past the pagination cap never answers a short page, so the walk ends
     * that status UN-covered (the state the S-018 r1 coverage-carry pin needs).
     *
     * @var array<string, int>
     */
    public array $fullPagesByStatus = [];

    public function __construct(private readonly int $fullPagesPerStatus)
    {
        parent::__construct(new ProgressPacingUnusedHttp(), 'test-token', new NullLogger());
    }

    /**
     * @return array<array-key, mixed>
     */
    public function viewer(): array
    {
        return ['id' => 7, 'name' => 'defer-user'];
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    public function getUserAnimeList(
        string $username,
        ?string $status = null,
        int $page = 1,
        int $perPage = 50,
        ?int $updatedAtGe = null
    ): array {
        $this->listCalls++;
        $this->calls[] = [$status ?? '', $page];

        $fullPages = $this->fullPagesByStatus[$status ?? ''] ?? $this->fullPagesPerStatus;

        if ($status === 'DROPPED' || $page > $fullPages) {
            return [];
        }

        return array_fill(0, 50, ['media' => ['id' => 1]]);
    }
}
