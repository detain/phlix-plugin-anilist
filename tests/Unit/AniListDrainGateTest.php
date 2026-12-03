<?php

/**
 * Consequence tests for ANL-9: the enrichment drain chain is gated on
 * disable by an explicit generation/flag, not by the accident of a null
 * repository.
 *
 * Laws pinned here (W06L5 "never dials while disabled" posture, extended
 * from the periodic timer to the one-shot drain chain):
 * 1. onDisable() drops the backlog and the lookup memo, clears drainArmed
 *    honestly, and bumps the drain generation;
 * 2. a drain tick armed before onDisable() and firing after it is stale: it
 *    never dials AniList and never rebuilds the API client (the bearer
 *    secret onDisable() dropped) — even with a live repository re-seated;
 * 3. after a re-enable, the stale tick does not run beside the new cycle's
 *    chain (no double rate, no flag theft);
 * 4. a configure() that turns the master enable off while a tick is
 *    outstanding ends the chain at that tick: no dial, no re-arm.
 * 5. a configure() that flips auto_match off while the master enable stays
 *    on ends the enrichment chain at the next tick too: backlog dropped, no
 *    dial, no re-arm — the toggle binds per tick, not only at enqueue
 *    (phlix-anilist-010).
 * 6. the progress backlog refuses episode numbers below 1 at admission and
 *    arms nothing for a refused write (phlix-anilist-055).
 * 7. every dial first passes the shared per-account budget ledger (fake-clock
 *    seam): starvation defers WITHOUT popping or billing, dialed failures
 *    requeue within MAX_DRAIN_ATTEMPTS and only then drop LOUDLY, and a
 *    refused ledger fails open once-announced (phlix-anilist-011).
 * 8. the queue is its own pending set: a repeated event for an item already
 *    awaiting enrichment is deduped instead of stacking a second dial, and
 *    an item whose metadata already carries an anilist_id pops its drain
 *    turn with zero network dials (phlix-anilist-047/048).
 *
 * The drain timer is observed through the protected addOneShotTimer() seam
 * (the addRepeatingTimer() posture): the spy records each arm and keeps the
 * callback so a test can fire it exactly as the Workerman loop would.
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
use Phlix\Shared\Events\Library\MediaItemAdded;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AniListDrainGateTest extends TestCase
{
    /**
     * Plugin subclass whose one-shot drain timer is a recorder: each arm is
     * appended to $drainArms and the callback is kept for manual firing.
     */
    private function makeDrainSpyPlugin(bool $enabled = true): DrainGateSpyPlugin
    {
        $plugin = new DrainGateSpyPlugin();

        $this->setProp($plugin, 'settings', new AniListSettings(
            accessToken: 'test-token',
            username: 'testuser',
            syncEnabled: true,
        ));
        $this->setProp($plugin, 'enabled', $enabled);
        $this->setProp($plugin, 'logger', new NullLogger());
        $this->setProp($plugin, 'itemRepository', $this->repo());

        return $plugin;
    }

    private function repo(): ItemRepository
    {
        $repo = new ItemRepository();
        foreach (['m1' => 1, 'm2' => 2] as $id => $malId) {
            $repo->rows[$id] = [
                'id' => $id,
                'name' => 'Item ' . $id,
                'type' => 'episode',
                'path' => '/' . $id . '.mkv',
                'metadata' => ['mal_id' => $malId],
            ];
        }

        return $repo;
    }

    /**
     * AniList double counting MAL lookups — a lookup is the dial.
     */
    private function countingApi(): DrainGateCountingApi
    {
        return new DrainGateCountingApi();
    }

    private function enqueue(AniListPlugin $plugin, string $id): void
    {
        $plugin->onMediaItemAdded(new MediaItemAdded($id, 'lib', '/' . $id . '.mkv', 'episode'));
    }

    private function fire(callable $tick): void
    {
        $tick();
    }

    private function prop(object $obj, string $name): \ReflectionProperty
    {
        for ($class = new \ReflectionClass($obj); $class !== false; $class = $class->getParentClass()) {
            if ($class->hasProperty($name)) {
                return $class->getProperty($name);
            }
        }

        throw new \RuntimeException("Property {$name} not found on " . $obj::class);
    }

    private function setProp(object $obj, string $name, mixed $value): void
    {
        $this->prop($obj, $name)->setValue($obj, $value);
    }

    private function getProp(object $obj, string $name): mixed
    {
        return $this->prop($obj, $name)->getValue($obj);
    }

    /**
     * Typed read of an int-typed private seam: narrows the mixed reflection
     * value at the boundary so arithmetic on it is honest (phlix-anilist-045).
     */
    private function intProp(object $obj, string $name): int
    {
        $value = $this->getProp($obj, $name);
        if (!is_int($value)) {
            $this->fail(sprintf('Seam %s::%s() must hold an int, got %s', $obj::class, $name, get_debug_type($value)));
        }

        return $value;
    }

    /**
     * @param list<mixed> $args
     */
    private function invokePrivate(object $obj, string $method, array $args = []): mixed
    {
        return (new \ReflectionMethod($obj, $method))->invoke($obj, ...$args);
    }

    public function test_positive_control_an_armed_tick_drains_one_and_rearms(): void
    {
        $plugin = $this->makeDrainSpyPlugin();
        $api = $this->countingApi();
        $this->setProp($plugin, 'api', $api);
        $repo = $this->repo();
        $this->setProp($plugin, 'itemRepository', $repo);

        $this->enqueue($plugin, 'm1');
        $this->enqueue($plugin, 'm2');
        $this->assertCount(1, $plugin->drainArms, 'one arm for a burst — drainArmed refuses stacking');

        $this->fire($plugin->drainArms[0]);

        $this->assertSame(1, $api->lookups, 'a live tick spends ONE batched dial on the whole page (phlix-anilist-017)');
        $this->assertSame([[1, 2]], $api->batchCalls, 'the page carries both queued ids in one request');
        $this->assertSame([], $this->getProp($plugin, 'enrichQueue'), 'the page pops together');
        $this->assertSame(['m1', 'm2'], array_column($repo->updateCalls, 'id'), 'both items persist their enrichment');
        $this->assertCount(1, $plugin->drainArms, 'an emptied backlog must not re-arm');
    }

    public function test_on_disable_ends_the_drain_chain_explicitly(): void
    {
        $plugin = $this->makeDrainSpyPlugin();
        $this->setProp($plugin, 'api', $this->countingApi());
        $this->setProp($plugin, 'lookupMemo', [1 => null]);

        $this->enqueue($plugin, 'm1');
        $this->enqueue($plugin, 'm2');
        $this->assertTrue($this->getProp($plugin, 'drainArmed'));
        $generation = $this->intProp($plugin, 'drainGeneration');

        $plugin->onDisable();

        $this->assertSame([], $this->getProp($plugin, 'enrichQueue'), 'the backlog must not survive disable');
        $this->assertSame([], $this->getProp($plugin, 'lookupMemo'), 'the lookup memo must not survive disable');
        $this->assertFalse($this->getProp($plugin, 'drainArmed'), 'the outstanding tick is stale: the flag says so');
        $this->assertSame($generation + 1, $this->intProp($plugin, 'drainGeneration'));
    }

    public function test_stale_tick_after_disable_never_rebuilds_the_client(): void
    {
        $plugin = $this->makeDrainSpyPlugin();

        $this->enqueue($plugin, 'm1');
        $tick = $plugin->drainArms[0];

        $plugin->onDisable();
        // Re-seat a live repository so the null-repo accident cannot be what
        // stops the chain: the generation gate must do it.
        $this->setProp($plugin, 'itemRepository', $this->repo());
        $this->setProp($plugin, 'enrichQueue', ['m1' => true]);

        $this->fire($tick);

        $this->assertNull(
            $this->getProp($plugin, 'api'),
            'a stale tick must not rebuild the client — onDisable() dropped the bearer secret'
        );
        $this->assertSame(['m1' => true], $this->getProp($plugin, 'enrichQueue'), 'a stale tick must not pop anything');
        $this->assertCount(1, $plugin->drainArms, 'a stale tick must not re-arm');
    }

    public function test_stale_tick_never_dials_with_a_live_client_and_repository(): void
    {
        $plugin = $this->makeDrainSpyPlugin();
        $this->setProp($plugin, 'api', $this->countingApi());

        $this->enqueue($plugin, 'm1');
        $tick = $plugin->drainArms[0];

        $plugin->onDisable();
        $api = $this->countingApi();
        $repo = $this->repo();
        $this->setProp($plugin, 'api', $api);
        $this->setProp($plugin, 'itemRepository', $repo);
        $this->setProp($plugin, 'enrichQueue', ['m1' => true]);

        $this->fire($tick);

        $this->assertSame(0, $api->lookups, 'a tick armed before disable must never dial AniList');
        $this->assertSame([], $repo->updateCalls);
    }

    public function test_stale_tick_does_not_run_beside_the_next_cycle_chain(): void
    {
        $plugin = $this->makeDrainSpyPlugin();

        $this->enqueue($plugin, 'm1');
        $staleTick = $plugin->drainArms[0];

        $plugin->onDisable();
        // Re-enable: collaborators come back, a new item arms a fresh chain.
        $api = $this->countingApi();
        $this->setProp($plugin, 'api', $api);
        $this->setProp($plugin, 'itemRepository', $this->repo());
        $this->enqueue($plugin, 'm2');
        $this->assertCount(2, $plugin->drainArms, 'the new cycle arms its own tick (the flag was cleared honestly)');

        $this->fire($staleTick);

        $this->assertSame(0, $api->lookups, 'the stale tick must not drain the new cycle\'s backlog');
        $this->assertSame(['m2' => true], $this->getProp($plugin, 'enrichQueue'));
        $this->assertTrue($this->getProp($plugin, 'drainArmed'), 'the stale tick must not steal the new chain\'s flag');
        $this->assertCount(2, $plugin->drainArms, 'the stale tick must not arm a second concurrent chain');

        $this->fire($plugin->drainArms[1]);

        $this->assertSame(1, $api->lookups, 'the live chain still drains');
        $this->assertSame([], $this->getProp($plugin, 'enrichQueue'));
    }

    public function test_configure_disable_mid_chain_ends_it_at_the_next_tick(): void
    {
        $plugin = $this->makeDrainSpyPlugin();

        $this->enqueue($plugin, 'm1');
        $this->enqueue($plugin, 'm2');
        $tick = $plugin->drainArms[0];

        $plugin->configure([
            'enabled' => false,
            'access_token' => 'test-token',
            'username' => 'testuser',
            'sync_enabled' => true,
        ]);
        // configure() drops the client; seat a counting one so a dial would show.
        $api = $this->countingApi();
        $this->setProp($plugin, 'api', $api);

        $this->fire($tick);

        $this->assertSame(0, $api->lookups, 'a master-disabled plugin must not enrich from its backlog');
        $this->assertSame([], $this->getProp($plugin, 'enrichQueue'), 'the chain ends: backlog dropped');
        $this->assertFalse($this->getProp($plugin, 'drainArmed'));
        $this->assertCount(1, $plugin->drainArms, 'a disabled tick must not re-arm');
    }

    public function test_configure_disable_tick_does_not_rebuild_the_client(): void
    {
        $plugin = $this->makeDrainSpyPlugin();

        $this->enqueue($plugin, 'm1');
        $tick = $plugin->drainArms[0];

        $plugin->configure([
            'enabled' => false,
            'access_token' => 'test-token',
            'username' => 'testuser',
        ]);

        $this->fire($tick);

        $this->assertNull($this->getProp($plugin, 'api'), 'ensureApi() must not run behind the master enable');
    }

    public function test_configure_auto_match_off_mid_backlog_ends_the_chain_at_the_next_tick(): void
    {
        $plugin = $this->makeDrainSpyPlugin();

        $this->enqueue($plugin, 'm1');
        $this->enqueue($plugin, 'm2');
        $tick = $plugin->drainArms[0];

        // Master enable stays ON: only auto_match moves. The old code checked
        // it at enqueue only, so a backlog armed while it was true kept
        // dialing after the flip (phlix-anilist-010).
        $plugin->configure([
            'enabled' => true,
            'access_token' => 'test-token',
            'username' => 'testuser',
            'sync_enabled' => true,
            'auto_match' => false,
        ]);
        // configure() drops the client; seat a counting one so a dial would show.
        $api = $this->countingApi();
        $this->setProp($plugin, 'api', $api);

        $this->fire($tick);

        $this->assertSame(0, $api->lookups, 'an auto_match-off plugin must not enrich from its backlog');
        $this->assertSame([], $this->getProp($plugin, 'enrichQueue'), 'the chain ends: backlog dropped');
        $this->assertFalse($this->getProp($plugin, 'drainArmed'));
        $this->assertCount(1, $plugin->drainArms, 'an auto_match-off tick must not re-arm');
    }

    public function test_progress_admission_refuses_episode_numbers_below_one(): void
    {
        $plugin = $this->makeDrainSpyPlugin();

        foreach ([0, -3] as $bogus) {
            $this->invokePrivate($plugin, 'enqueueProgressSync', [555, $bogus]);
        }

        $this->assertSame([], $this->getProp($plugin, 'progressQueue'), 'a below-1 write must never reach the backlog');
        $this->assertCount(0, $plugin->drainArms, 'a refused write must not arm the progress chain');

        // Positive control: episode 1 is the admission floor, not a refusal.
        $this->invokePrivate($plugin, 'enqueueProgressSync', [555, 1]);

        $this->assertSame([555 => 1], $this->getProp($plugin, 'progressQueue'));
        $this->assertCount(1, $plugin->drainArms, 'the admitted write arms the progress drain');
    }

    /**
     * Scratch election dir for the ledger-on plugin (the plugin's own claim
     * creates it under the 0700 law; the helper only names it).
     */
    private function scratchLedgerDir(): string
    {
        return sys_get_temp_dir() . '/phlix-anilist-budget-test-' . getmypid() . '-' . bin2hex(random_bytes(4));
    }

    /**
     * Plugin with the SHARED BUDGET LEDGER ON: the slot lives in a scratch
     * dir and the clock is a public fake, so pacing arithmetic is pinned
     * without wall-clock sleeps (phlix-anilist-011).
     */
    private function makeLedgerPlugin(string $ledgerDir, RecordingAniListLogger $logger): DrainGateLedgerPlugin
    {
        $plugin = new DrainGateLedgerPlugin($ledgerDir);

        $this->setProp($plugin, 'settings', new AniListSettings(
            accessToken: 'test-token',
            username: 'ledgeruser',
            syncEnabled: true,
        ));
        $this->setProp($plugin, 'enabled', true);
        $this->setProp($plugin, 'logger', $logger);
        $this->setProp($plugin, 'itemRepository', $this->repo());

        return $plugin;
    }

    private function slotPathFor(string $dir, string $username): string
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

    private function claimBudget(AniListPlugin $plugin): float
    {
        $claimed = $this->invokePrivate($plugin, 'claimBudgetSlot');
        if (!is_float($claimed)) {
            $this->fail('claimBudgetSlot() is declared to return float');
        }

        return $claimed;
    }

    public function test_budget_ledger_grants_at_the_shared_spacing_and_advances_the_slot(): void
    {
        $dir = $this->scratchLedgerDir();
        $logger = new RecordingAniListLogger();
        $plugin = $this->makeLedgerPlugin($dir, $logger);
        $slot = $this->slotPathFor($dir, 'ledgeruser');

        // First claim on a fresh account: the whole budget is untouched.
        $this->assertSame(0.0, $this->claimBudget($plugin));
        $this->assertSame('1000.666667', file_get_contents($slot), 'one grant reserves exactly one spacing');

        // A second claim at the same instant must wait the reserved spacing
        // (the ledger denominator: 60/90 s between ANY two account dials).
        $this->assertEqualsWithDelta(60.0 / 90.0, $this->claimBudget($plugin), 0.001);

        // Time passing restores the grant, from the fake clock alone.
        $plugin->fakeNow = 1005.0;
        $this->assertSame(0.0, $this->claimBudget($plugin));
        $this->assertSame('1005.666667', file_get_contents($slot));

        @unlink($slot);
        @rmdir($dir);
    }

    public function test_budget_starvation_defers_the_dial_without_popping_or_billing(): void
    {
        $dir = $this->scratchLedgerDir();
        $logger = new RecordingAniListLogger();
        $plugin = $this->makeLedgerPlugin($dir, $logger);
        $api = $this->countingApi();
        $this->setProp($plugin, 'api', $api);
        $slot = $this->slotPathFor($dir, 'ledgeruser');

        $this->enqueue($plugin, 'm1');
        $this->enqueue($plugin, 'm2');
        $this->assertCount(1, $plugin->drainArms);

        // Another chain already reserved the next 5 seconds of the account.
        $this->plantSlot($slot, '1005.000000');
        $this->fire($plugin->drainArms[0]);

        $this->assertSame(0, $api->lookups, 'a starved tick must not dial');
        $this->assertSame(
            ['m1' => true, 'm2' => true],
            $this->getProp($plugin, 'enrichQueue'),
            'the head is NOT popped'
        );
        $this->assertSame([], $this->getProp($plugin, 'enrichAttempts'), 'deferral never bills a retry attempt');
        $this->assertCount(2, $plugin->drainArms, 'the chain re-arms for the wait instead of ending');
        $this->assertSame(
            '1005.666667',
            file_get_contents($slot),
            'the deferred claim still reserves its slot — one spacing wasted at most per contention'
        );

        // Once the account budget comes back, the same heads drain together
        // on one batched page.
        $plugin->fakeNow = 1006.0;
        $this->fire($plugin->drainArms[1]);

        $this->assertSame(1, $api->lookups, 'the restored tick dials once for the whole deferred page');
        $this->assertSame([], $this->getProp($plugin, 'enrichQueue'), 'the page pops together');
        $this->assertSame([], $this->getProp($plugin, 'enrichAttempts'));
        $this->assertCount(2, $plugin->drainArms, 'the emptied backlog ends the chain — no re-arm follows');

        @unlink($slot);
        @rmdir($dir);
    }

    public function test_dialed_failures_requeue_within_a_bound_and_then_drop_loudly(): void
    {
        $dir = $this->scratchLedgerDir();
        $logger = new RecordingAniListLogger();
        $plugin = $this->makeLedgerPlugin($dir, $logger);
        $repo = $this->repo();
        $repo->findFailIds = ['m1'];
        $this->setProp($plugin, 'itemRepository', $repo);
        $api = $this->countingApi();
        $this->setProp($plugin, 'api', $api);
        $slot = $this->slotPathFor($dir, 'ledgeruser');

        $this->enqueue($plugin, 'm1');
        $this->enqueue($plugin, 'm2');

        // Three ticks bill three dialed attempts on the throwing head; the
        // first two keep it queued (the old law dropped it on the first). The
        // survivor rides the FIRST page's single batched dial, so the bound
        // exhausts on the third tick and the chain then ends honestly
        // (phlix-anilist-017).
        $this->fire($plugin->drainArms[0]);
        $plugin->fakeNow = 1001.0;
        $this->fire($plugin->drainArms[1]);
        $plugin->fakeNow = 1002.0;
        $this->fire($plugin->drainArms[2]);

        $this->assertSame(
            [],
            $this->getProp($plugin, 'enrichQueue'),
            'the third failure exhausts the bound and the head drops'
        );
        $this->assertSame([], $this->getProp($plugin, 'enrichAttempts'), 'attempt maps are cleaned per item');
        $this->assertSame(1, $api->lookups, 'the throwing head never reached the API; the page carrying the survivor did');
        $this->assertCount(1, $repo->updateCalls, 'exactly one persistence write, for the surviving item');
        $this->assertSame('m2', $repo->updateCalls[0]['id']);
        $this->assertCount(3, $plugin->drainArms, 'no arm follows the tick that emptied the backlog');

        $retryWaits = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r['level'] === 'warning'
                && str_contains($r['message'], 'stays queued for bounded retry')
        ));
        $drops = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r['level'] === 'warning'
                && str_contains($r['message'], 'dropped after exhausted retries')
        ));
        $this->assertCount(2, $retryWaits, 'two kept-and-requeued warnings');
        $this->assertCount(1, $drops, 'the bounded drop is LOUD, once');
        $this->assertSame('m1', $drops[0]['context']['media_item_id']);
        $this->assertSame(3, $drops[0]['context']['attempts']);

        @unlink($slot);
        @rmdir($dir);
    }

    public function test_ledger_refusal_announces_once_and_grants_instantly(): void
    {
        $dir = $this->scratchLedgerDir();
        $logger = new RecordingAniListLogger();
        $plugin = $this->makeLedgerPlugin($dir, $logger);
        $slot = $this->slotPathFor($dir, 'ledgeruser');

        // Tamper plant: the slot exists with a permissive mode. The ledger
        // must refuse it (same discipline as the election lock), fail OPEN
        // to the floor intervals, and say so exactly once per enable cycle.
        $this->plantSlot($slot, '1000.000000');
        $this->assertTrue(chmod($slot, 0644));

        foreach (range(1, 3) as $ignored) {
            $this->assertSame(0.0, $this->claimBudget($plugin), 'a refused ledger grants instantly');
        }

        $announcements = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r['level'] === 'warning'
                && str_contains($r['message'], 'shared request-budget ledger unavailable')
        ));
        $this->assertCount(1, $announcements, 'the fail-open is announced once, not per claim');

        @unlink($slot);
        @rmdir($dir);
    }

    public function test_repeated_event_for_a_pending_item_is_deduped_not_stacked(): void
    {
        $plugin = $this->makeDrainSpyPlugin();
        $api = $this->countingApi();
        $this->setProp($plugin, 'api', $api);
        $logger = new RecordingAniListLogger();
        $this->setProp($plugin, 'logger', $logger);

        // The queue's key set IS the pending set: the same media item
        // announced twice (rescan, re-add) gets one slot, never a stack of
        // duplicate dials onto the same AniList lookup (phlix-anilist-047).
        $this->enqueue($plugin, 'm1');
        $this->enqueue($plugin, 'm1');

        $this->assertSame(
            ['m1' => true],
            $this->getProp($plugin, 'enrichQueue'),
            'a repeated MediaItemAdded cannot stack a second slot on one item'
        );
        $this->assertTrue(
            $logger->hasRecord('debug', 'already pending, deduped'),
            'the dedup is announced at debug, where a flood belongs'
        );

        $this->fire($plugin->drainArms[0]);

        $this->assertSame(1, $api->lookups, 'the deduped backlog costs exactly one dial');
        $this->assertSame([], $this->getProp($plugin, 'enrichQueue'));
    }

    public function test_already_enriched_item_pops_its_drain_turn_without_a_dial(): void
    {
        $plugin = $this->makeDrainSpyPlugin();
        $api = $this->countingApi();
        $this->setProp($plugin, 'api', $api);
        $logger = new RecordingAniListLogger();
        $this->setProp($plugin, 'logger', $logger);

        // metadata.anilist_id is written ONLY by the successful enrichment
        // path, so its presence proves a past match: this drain turn must
        // cost zero dials and zero metadata rewrites, yet still pop so the
        // backlog moves forward (phlix-anilist-047/048).
        $repo = $this->repo();
        $seedMetadata = $repo->rows['m1']['metadata'];
        if (!is_array($seedMetadata)) {
            $this->fail('the repo fixture seed must carry an array metadata column');
        }

        $seedMetadata['anilist_id'] = 777;
        $repo->rows['m1']['metadata'] = $seedMetadata;
        $this->setProp($plugin, 'itemRepository', $repo);
        $this->setProp($plugin, 'enrichQueue', ['m1' => true]);

        $this->invokePrivate($plugin, 'onDrainTick');

        $this->assertSame(0, $api->lookups, 'an already-enriched item must cost zero AniList dials');
        $this->assertSame([], $repo->updateCalls, 'the skip must not rewrite metadata it already has');
        $this->assertSame([], $this->getProp($plugin, 'enrichQueue'), 'the skip still pops: the backlog moves forward');
        $this->assertTrue(
            $logger->hasRecord('debug', 'already enriched, skipping dial'),
            'the skipped dial is visible at debug'
        );
    }
}

/**
 * Plugin double whose one-shot drain timer records each arm (phlix-anilist-045:
 * named so the recording surface is statically visible to the widened
 * phpstan run that analyses tests/).
 */
final class DrainGateSpyPlugin extends AniListPlugin
{
    /** @var list<callable> */
    public array $drainArms = [];

    protected function addOneShotTimer(int $delaySeconds, callable $callback): bool
    {
        $this->drainArms[] = $callback;

        return true;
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
 * Transport double for DrainGateCountingApi: every real dial path is sealed
 * off, so a nonzero lookup count can only come from the tested code.
 */
final class DrainGateUnusedHttp implements HttpClientInterface
{
    public function post(string $url, array $data, array $headers = []): array
    {
        throw new \LogicException('unused double');
    }

    public function get(string $url, array $params = [], array $headers = []): array
    {
        throw new \LogicException('unused double');
    }
}

/**
 * AniList double counting MAL lookups — a lookup is the dial. The stubbed
 * entry always resolves, so the override's phpdoc drops the never-taken null.
 */
final class DrainGateCountingApi extends AniListApi
{
    public int $lookups = 0;

    /** @var list<list<int>> every batched page's id list, in dial order */
    public array $batchCalls = [];

    public function __construct()
    {
        parent::__construct(new DrainGateUnusedHttp(), 'test-token', new NullLogger());
    }

    /**
     * @return array<string, mixed>
     */
    public function getMediaByMalId(int $malId): array
    {
        $this->lookups++;

        return ['id' => 100 + $malId, 'idMal' => $malId, 'title' => ['romaji' => 'T' . $malId]];
    }

    /**
     * The batched page IS the dial under phlix-anilist-017; it counts once and
     * answers every requested id, so a drain page costs exactly one lookup.
     *
     * @param array<array-key, mixed> $malIds
     * @return array<int, array<array-key, mixed>>
     */
    public function getMediaByMalIds(array $malIds): array
    {
        $this->lookups++;

        $ids = [];
        foreach ($malIds as $malId) {
            if (is_int($malId)) {
                $ids[] = $malId;
            }
        }

        $this->batchCalls[] = $ids;

        $entries = [];
        foreach ($ids as $malId) {
            $entries[$malId] = ['id' => 100 + $malId, 'idMal' => $malId, 'title' => ['romaji' => 'T' . $malId]];
        }

        return $entries;
    }
}

/**
 * Plugin double with the SHARED BUDGET LEDGER ON: the slot lives in a scratch
 * dir and the clock is a public fake, so pacing arithmetic is pinned without
 * wall-clock sleeps (phlix-anilist-011).
 */
final class DrainGateLedgerPlugin extends AniListPlugin
{
    /** @var list<callable> */
    public array $drainArms = [];

    public float $fakeNow = 1000.0;

    public function __construct(public string $ledgerDir)
    {
        parent::__construct();
    }

    protected function addOneShotTimer(int $delaySeconds, callable $callback): bool
    {
        $this->drainArms[] = $callback;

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

    protected function budgetNow(): float
    {
        return $this->fakeNow;
    }
}
