<?php

/**
 * Consequence tests for S-anilist-14 (register anchors
 * phlix-anilist-016 and phlix-anilist-041).
 *
 * Laws pinned here:
 * 1. refused-bearer answers (HTTP 401/403, classified from the TYPED status
 *    only — AniListApi::isAuthFailure()) count as a consecutive streak, and
 *    AUTH_FAILURE_STREAK_LIMIT of them latch the connection circuit;
 * 2. while latched, the periodic tick and BOTH drain chains stop dialing
 *    (the pre-fix posture re-dialed a revoked token forever, one warning
 *    ladder per tick), and getSettingsForSpa() projects connection_failed
 *    so the SPA stops showing "connected" on a refused token;
 * 3. the latch clears ONLY on operator action — a settings save reaching
 *    configure(), or an onDisable()/enable cycle — never on its own;
 * 4. a non-auth answered failure or any answered success resets the streak
 *    (three AUTH answers must be CONSECUTIVE to trip), but cannot un-latch;
 * 5. throwing periodic ticks are counted (consecutive_failures rides every
 *    warning) and the first tick past the stall limit announces a named
 *    stall ONCE per episode, at warning level (phlix-anilist-041).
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
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class AniListAuthCircuitTest extends TestCase
{
    // ------------------------------------------------------------------
    // Harness (AniListPeriodicSyncTest shape: reflection-built plugin,
    // pre-seeded API double — the constructor seam).
    // ------------------------------------------------------------------

    private function makePlugin(
        ?AniListApi $api,
        ?LoggerInterface $logger = null,
    ): AniListPlugin {
        $settings = new AniListSettings(
            accessToken: 'test-token',
            username: 'testuser',
            syncEnabled: true,
        );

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

        $this->setProp($plugin, 'settings', $settings);
        $this->setProp($plugin, 'enabled', true);
        $this->setProp($plugin, 'api', $api);
        $this->setProp($plugin, 'logger', $logger ?? new NullLogger());
        $this->setProp($plugin, 'itemRepository', new ItemRepository());

        return $plugin;
    }

    /**
     * Scripted API double. $onViewer/$onList/$onLookup own the behavior of
     * the dialed methods (a closure returning a value, or throwing); null
     * selects the answered-success default. Every dial counts, so the
     * suppression assertions observe "no network" as "no calls".
     *
     * @param ?\Closure(): (array<array-key, mixed>|null) $onViewer
     * @param ?\Closure(): list<array<array-key, mixed>> $onList
     */
    private function circuitApi(?\Closure $onViewer = null, ?\Closure $onList = null): AuthCircuitApi
    {
        return new AuthCircuitApi($onViewer, $onList);
    }

    /** @return \Closure(): never */
    private function throwAuthFailure(int $status = 401): \Closure
    {
        return static function () use ($status): never {
            throw new AniListApiException('AniList HTTP error: ' . $status, $status);
        };
    }

    /** @return \Closure(): never */
    private function throwOther(): \Closure
    {
        return static function (): never {
            throw new \RuntimeException('boom');
        };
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

    private function invoke(object $obj, string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod($obj, $method);
        $m->setAccessible(true);

        return $m->invoke($obj, ...$args);
    }

    /**
     * @return list<array{level: string, message: string, context: array<mixed>}>
     */
    private function records(CircuitRecordingLogger $logger, string $level, string $needle): array
    {
        return array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r['level'] === $level && str_contains($r['message'], $needle)
        ));
    }

    /**
     * Trip the circuit deterministically: three periodic ticks, each of
     * which lands exactly one answered 401 (the pairing-check dial is the
     * walk's first request; a refusal aborts the walk before any list page).
     */
    /**
     * @return array{0: AniListPlugin, 1: AuthCircuitApi}
     */
    private function trippedPlugin(?CircuitRecordingLogger $logger = null): array
    {
        $api = $this->circuitApi($this->throwAuthFailure());
        $plugin = $this->makePlugin($api, $logger);

        $this->invoke($plugin, 'runScheduledSync');
        $this->invoke($plugin, 'runScheduledSync');
        $this->invoke($plugin, 'runScheduledSync');

        return [$plugin, $api];
    }

    // ------------------------------------------------------------------
    // Finding -016: the circuit trips on three consecutive auth answers.
    // ------------------------------------------------------------------

    public function test_three_consecutive_auth_answers_trip_the_circuit(): void
    {
        $logger = new CircuitRecordingLogger();
        [$plugin, $api] = $this->trippedPlugin($logger);

        $this->assertSame(3, $api->dialCalls, 'each tick dials exactly the pairing check');
        $this->assertTrue(
            $plugin->getSettingsForSpa()['connection_failed'],
            'the refused-bearer verdict must reach the SPA projection (has_token alone lied)'
        );

        $trips = $this->records($logger, 'warning', 'connection failed');
        $this->assertCount(1, $trips, 'the trip is announced ONCE, not per failure');
        $this->assertSame(3, $trips[0]['context']['consecutive_auth_failures']);
    }

    public function test_latched_circuit_stops_dialing_in_every_chain(): void
    {
        [$plugin, $api] = $this->trippedPlugin();
        $before = $api->dialCalls;

        // Periodic chain: the next tick is a no-op.
        $this->invoke($plugin, 'runScheduledSync');
        $this->assertSame($before, $api->dialCalls, 'a latched circuit must not re-dial the dead bearer');

        // Enrichment chain: backlog dropped, no dial, no re-arm.
        $this->setProp($plugin, 'enrichQueue', ['m1' => true, 'm2' => true]);
        $this->invoke($plugin, 'onDrainTick');
        $this->assertSame([], $this->getProp($plugin, 'enrichQueue'));
        $this->assertSame($before, $api->dialCalls, 'the drain tick must not dial while latched');

        // Progress chain: same drop-without-dial posture.
        $this->setProp($plugin, 'progressQueue', [5 => 2]);
        $this->invoke($plugin, 'onProgressDrainTick');
        $this->assertSame([], $this->getProp($plugin, 'progressQueue'));
        $this->assertSame($before, $api->dialCalls, 'the progress drain must not dial while latched');
    }

    // ------------------------------------------------------------------
    // Finding -016: only operator action clears the latch.
    // ------------------------------------------------------------------

    public function test_settings_save_clears_the_circuit_and_dials_again(): void
    {
        $logger = new CircuitRecordingLogger();
        [$plugin] = $this->trippedPlugin($logger);

        $plugin->configure([
            'enabled' => true,
            'access_token' => 'fresh-token',
            'username' => 'testuser',
            'sync_enabled' => true,
        ]);

        $this->assertFalse(
            $plugin->getSettingsForSpa()['connection_failed'],
            'a settings save IS the operator action the latch waits for'
        );

        // configure() nulls the client (token-rotation law); re-seed the
        // answering double and prove the next tick dials again.
        $api = $this->circuitApi();
        $this->setProp($plugin, 'api', $api);
        $this->invoke($plugin, 'runScheduledSync');

        $this->assertGreaterThan(0, $api->dialCalls, 'the cleared circuit must let the next tick re-prove the connection (pairing check + list walk)');
        $this->assertFalse($plugin->getSettingsForSpa()['connection_failed']);
    }

    public function test_disable_clears_the_circuit(): void
    {
        [$plugin, $api] = $this->trippedPlugin();

        $plugin->onDisable();

        $this->assertFalse(
            $plugin->getSettingsForSpa()['connection_failed'],
            'the latch is worker state, not operator state — a fresh cycle re-proves'
        );

        $this->setProp($plugin, 'api', $api);
        $this->setProp($plugin, 'itemRepository', new ItemRepository());
        $before = $api->dialCalls;

        $this->invoke($plugin, 'runScheduledSync');
        $this->assertGreaterThan($before, $api->dialCalls);
    }

    // ------------------------------------------------------------------
    // Finding -016: "consecutive" means adjacent AUTH answers.
    // ------------------------------------------------------------------

    public function test_non_auth_failure_between_refusals_never_trips(): void
    {
        $script = [$this->throwAuthFailure(), $this->throwAuthFailure(), $this->throwAuthFailure(500), $this->throwAuthFailure(), $this->throwAuthFailure()];
        $i = 0;
        $api = $this->circuitApi(
            null,
            function () use (&$i, $script): never {
                $behavior = $script[$i++] ?? $this->throwAuthFailure(500);

                $behavior();
            },
        );
        $plugin = $this->makePlugin($api);
        $this->setProp($plugin, 'viewerVerified', true);

        $this->invoke($plugin, 'runScheduledSync');
        $this->invoke($plugin, 'runScheduledSync');

        $this->assertFalse(
            $plugin->getSettingsForSpa()['connection_failed'],
            'the streak resets on a non-auth answer — 5xx faults prove nothing about the token'
        );
    }

    public function test_answered_success_between_refusals_resets_the_streak(): void
    {
        $auth = $this->throwAuthFailure();
        $ok = /** @return list<array<array-key, mixed>> */ static fn (): array => [];
        $script = [$auth, $auth, $ok, $auth, $auth];
        $i = 0;
        $api = $this->circuitApi(null, /** @return list<array<array-key, mixed>> */ function () use (&$i, $script, $auth): array {
            $behavior = $script[$i++] ?? $auth;

            return $behavior();
        });
        $plugin = $this->makePlugin($api);
        $this->setProp($plugin, 'viewerVerified', true);

        $this->invoke($plugin, 'runScheduledSync');

        $this->assertSame(2, $this->getProp($plugin, 'authFailureStreak'));
        $this->assertFalse($plugin->getSettingsForSpa()['connection_failed']);

        // Three CONSECUTIVE refusals now complete on the next tick and trip.
        $this->invoke($plugin, 'runScheduledSync');
        $this->assertTrue($plugin->getSettingsForSpa()['connection_failed']);
    }

    public function test_trip_mid_walk_announces_once(): void
    {
        $api = $this->circuitApi(null, $this->throwAuthFailure());
        $logger = new CircuitRecordingLogger();
        $plugin = $this->makePlugin($api, $logger);
        $this->setProp($plugin, 'viewerVerified', true);

        // One walk dials up to five statuses; the circuit latches at the
        // third answered refusal mid-walk. The trip warning must fire once,
        // not once per remaining status walk.
        $this->invoke($plugin, 'runScheduledSync');

        $this->assertTrue($plugin->getSettingsForSpa()['connection_failed']);
        $this->assertCount(1, $this->records($logger, 'warning', 'connection failed'));
    }

    // ------------------------------------------------------------------
    // Finding -041: counted tick-failure streak + one-shot stall warning.
    // ------------------------------------------------------------------

    public function test_tick_failures_are_counted_and_stall_announced_once(): void
    {
        $logger = new CircuitRecordingLogger();
        $api = $this->circuitApi(null, $this->throwOther());
        $plugin = $this->makePlugin($api, $logger);
        $this->setProp($plugin, 'viewerVerified', true);

        for ($tick = 1; $tick <= 6; $tick++) {
            $this->invoke($plugin, 'runScheduledSync');
        }

        $warnings = $this->records($logger, 'warning', 'periodic sync failed');
        $this->assertCount(6, $warnings);
        foreach ([1, 2, 3, 4, 5, 6] as $n) {
            $this->assertSame($n, $warnings[$n - 1]['context']['consecutive_failures']);
        }

        $stalls = $this->records($logger, 'warning', 'stalled');
        $this->assertCount(1, $stalls, 'the escalation fires ONCE per episode, past the limit');

        // A completed tick ends the episode; a new five-failure run re-announces.
        $api = $this->circuitApi();
        $this->setProp($plugin, 'api', $api);
        $this->invoke($plugin, 'runScheduledSync');
        $this->assertSame(0, $this->getProp($plugin, 'tickFailureStreak'));

        $api = $this->circuitApi(null, $this->throwOther());
        $this->setProp($plugin, 'api', $api);
        for ($tick = 1; $tick <= 5; $tick++) {
            $this->invoke($plugin, 'runScheduledSync');
        }

        $this->assertCount(2, $this->records($logger, 'warning', 'stalled'));
    }

    // ------------------------------------------------------------------
    // Classification law: typed status only, never prose.
    // ------------------------------------------------------------------

    public function test_is_auth_failure_reads_the_typed_status_only(): void
    {
        $this->assertTrue(AniListApi::isAuthFailure(new AniListApiException('refused', 401)));
        $this->assertTrue(AniListApi::isAuthFailure(new AniListApiException('refused', 403)));
        $this->assertFalse(AniListApi::isAuthFailure(new AniListApiException('gone', 404)));
        $this->assertFalse(AniListApi::isAuthFailure(new AniListApiException('slow down', 429)));
        $this->assertFalse(AniListApi::isAuthFailure(new AniListApiException('server fault', 500)));
        $this->assertFalse(
            AniListApi::isAuthFailure(new AniListApiException('token has been revoked', notFound: true)),
            'an HTTP-200 envelope exception carries no status and can NEVER classify as auth'
        );
        $this->assertFalse(AniListApi::isAuthFailure(new \RuntimeException('revoked')));
    }
}

/**
 * Minimal PSR-3 recording logger (own-file double per the AniListPersistenceTest
 * precedent — single-file suite runs must not depend on a sibling file's class).
 */
final class CircuitRecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    /**
     * @param mixed $level
     * @param string|\Stringable $message
     * @param array<mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [
            'level' => is_string($level) ? $level : throw new \InvalidArgumentException('expected a string LogLevel, got ' . get_debug_type($level)),
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}

/**
 * Named dial-counting circuit double (statically visible to the widened
 * phpstan run; see the S-anilist-03 in-file named-class convention).
 */
final class AuthCircuitApi extends AniListApi
{
    public int $dialCalls = 0;

    /**
     * @param ?\Closure(): (array<array-key, mixed>|null) $onViewer
     * @param ?\Closure(): list<array<array-key, mixed>> $onList
     */
    public function __construct(
        private ?\Closure $onViewer,
        private ?\Closure $onList,
    ) {
        $http = new class implements HttpClientInterface {
            public function post(string $url, array $data, array $headers = []): array
            {
                throw new \LogicException('unused double');
            }

            public function get(string $url, array $params = [], array $headers = []): array
            {
                throw new \LogicException('unused double');
            }
        };
        parent::__construct($http, 'test-token', new NullLogger());
    }

    /**
     * @return array<array-key, mixed>|null
     */
    public function viewer(): ?array
    {
        $this->dialCalls++;

        if ($this->onViewer !== null) {
            return ($this->onViewer)();
        }

        return ['id' => 7, 'name' => 'testuser'];
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    public function getUserAnimeList(string $username, ?string $status = null, int $page = 1, int $perPage = 50, ?int $updatedAtGe = null): array
    {
        $this->dialCalls++;

        if ($this->onList !== null) {
            return ($this->onList)();
        }

        return [];
    }
}
