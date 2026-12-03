<?php

/**
 * AniListPluginConfigureTest.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListPlugin;
use Phlix\Shared\Plugin\ConfigurableInterface;
use Phlix\Shared\Plugin\LifecycleInterface;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;

/**
 * Confirms the entry class exposes the host settings-injection contract:
 * autowirable (no-arg) construction + {@see ConfigurableInterface}, and
 * pins the configure() timer-reconciliation laws (phlix-anilist-004,
 * phlix-anilist-012): a reconfigure arms when the sync gate opens, disarms
 * when it closes, re-arms through the confirmed del+add seam when the
 * interval changes, and never churns a live timer on unchanged saves.
 * Timer observation rides the protected seams through a recording spy —
 * the real Workerman class does not exist in a test process (same posture
 * as AniListPeriodicSyncTest/AniListPluginLifecycleTest).
 */
final class AniListPluginConfigureTest extends TestCase
{
    public function test_implements_lifecycle_and_configurable(): void
    {
        $plugin = new AniListPlugin();
        $this->assertInstanceOf(LifecycleInterface::class, $plugin);
        $this->assertInstanceOf(ConfigurableInterface::class, $plugin);
    }

    public function test_configure_accepts_settings_without_error(): void
    {
        $plugin = new AniListPlugin();
        $plugin->configure(['enabled' => true, 'username' => 'joe', 'sync_interval_minutes' => 30]);
        $this->assertInstanceOf(AniListPlugin::class, $plugin);
    }

    // ------------------------------------------------------------------
    // Recording timer spy. addRepeatingTimer() returns a fresh id per arm
    // so removals can be matched to the timer they took down; when
    // disarmFails is set the seam throws, exercising the confirmed-disarm
    // law's failure arm (phlix-anilist-002) inside configure()'s
    // reconcile.
    // ------------------------------------------------------------------

    private function makeReconcileSpy(): ConfigureReconcileSpyPlugin
    {
        return new ConfigureReconcileSpyPlugin();
    }

    /**
     * PSR-3 recording logger as a named in-file class: the suite's
     * RecordingAniListLogger lives inside another test FILE, so it is not
     * loaded when this file runs targeted — an in-file named class has no
     * cross-file dependency (and, unlike the previous anonymous form, its
     * $records surface is statically visible to the widened phpstan run).
     */
    private function makeRecordingLogger(): ConfigureRecordingLogger
    {
        return new ConfigureRecordingLogger();
    }

    /**
     * Reflection walker for the spy subclass: the timer state properties are
     * private to AniListPlugin and the plain ReflectionProperty-on-object
     * constructor does not resolve parent privates on a subclass instance —
     * anchor on the declaring class and walk up (same idiom as
     * AniListPluginLifecycleTest::spyReflectionProperty()).
     */
    private function spyProperty(object $obj, string $name): \ReflectionProperty
    {
        for ($class = new \ReflectionClass($obj); $class !== false; $class = $class->getParentClass()) {
            if (!$class->hasProperty($name)) {
                continue;
            }

            $prop = $class->getProperty($name);
            $prop->setAccessible(true);

            return $prop;
        }

        throw new \RuntimeException("Property {$name} not found on " . $obj::class);
    }

    private function getSpyProp(object $obj, string $name): mixed
    {
        return $this->spyProperty($obj, $name)->getValue($obj);
    }

    /**
     * @return array<string, mixed>
     */
    private function gatewaySettings(int $minutes = 60): array
    {
        return [
            'enabled' => true,
            'access_token' => 'test-token',
            'username' => 'testuser',
            'sync_enabled' => true,
            'sync_interval_minutes' => $minutes,
        ];
    }

    /**
     * phlix-anilist-004: the install → toggle-on → paste-token → Save flow.
     * The plugin was already enabled in the process (host enable()
     * early-returns there, so onEnable() never re-ran); the settings that
     * open the sync gate arrive through configure() and must arm the
     * periodic timer right there — no restart, no disable+enable dance.
     */
    public function test_configure_arms_the_timer_when_the_settings_open_the_gate(): void
    {
        $plugin = $this->makeReconcileSpy();
        $plugin->configure($this->gatewaySettings(30));

        $this->assertSame([1800], $plugin->arms, 'a configure() that opens the gate must arm the sync timer');
        $this->assertSame(778, $this->getSpyProp($plugin, 'periodicTimerId'));
        $this->assertSame(
            1800,
            $this->getSpyProp($plugin, 'periodicIntervalSeconds'),
            'the armed cadence is tracked so a later no-op save cannot churn it'
        );
    }

    /**
     * phlix-anilist-012: an interval edit that lands in configure() rewires
     * the live cadence — del (confirmed) then add on the new interval,
     * through the S-02 seam pair.
     */
    public function test_configure_rearms_the_timer_when_the_interval_changes(): void
    {
        $plugin = $this->makeReconcileSpy();
        $plugin->configure($this->gatewaySettings(60));
        $firstId = $this->getSpyProp($plugin, 'periodicTimerId');

        $plugin->configure($this->gatewaySettings(30));

        $this->assertSame([$firstId], $plugin->removals, 'the old cadence must be taken down first');
        $this->assertSame([3600, 1800], $plugin->arms, 'the timer must come back on the new cadence');
        $this->assertNotSame($firstId, $this->getSpyProp($plugin, 'periodicTimerId'));
        $this->assertSame(1800, $this->getSpyProp($plugin, 'periodicIntervalSeconds'));
    }

    /**
     * A host re-invoking configure() with unchanged settings — every plain
     * Save, every enable-cycle round trip — must leave the live timer
     * exactly as it is. Without the tracked-cadence check this is where a
     * naive re-arm would churn the timer on every save.
     */
    public function test_configure_with_an_unchanged_interval_does_not_churn_the_timer(): void
    {
        $plugin = $this->makeReconcileSpy();
        $plugin->configure($this->gatewaySettings(60));
        $id = $this->getSpyProp($plugin, 'periodicTimerId');

        $plugin->configure($this->gatewaySettings(60));
        $plugin->configure($this->gatewaySettings(60));

        $this->assertSame([3600], $plugin->arms, 'repeated identical saves must not re-arm');
        $this->assertSame([], $plugin->removals, 'repeated identical saves must not disarm');
        $this->assertSame($id, $this->getSpyProp($plugin, 'periodicTimerId'), 'the live timer is untouched');
    }

    /**
     * The master toggle off through configure() must take the sync timer
     * down, not merely gate its ticks — an outstanding armed timer behind a
     * disabled plugin is the zombie this estate already legislated against.
     */
    public function test_configure_disarms_the_timer_when_the_master_gate_closes(): void
    {
        $plugin = $this->makeReconcileSpy();
        $plugin->configure($this->gatewaySettings(60));
        $id = $this->getSpyProp($plugin, 'periodicTimerId');

        $plugin->configure(['enabled' => false] + $this->gatewaySettings(60));

        $this->assertSame([$id], $plugin->removals, 'a reconfigure that disables must disarm');
        $this->assertNull($this->getSpyProp($plugin, 'periodicTimerId'));
        $this->assertNull($this->getSpyProp($plugin, 'periodicIntervalSeconds'));
    }

    /**
     * The sync sub-toggle closing (master still enabled) is equally a gate
     * close: the walk has no reason to keep a repeating arm alive. A later
     * save flipping it back re-arms — pinned together with the close.
     */
    public function test_configure_disarms_on_sync_toggle_off_and_rearms_on_on(): void
    {
        $plugin = $this->makeReconcileSpy();
        $plugin->configure($this->gatewaySettings(60));
        $firstId = $this->getSpyProp($plugin, 'periodicTimerId');

        $plugin->configure(['sync_enabled' => false] + $this->gatewaySettings(60));

        $this->assertSame([$firstId], $plugin->removals);
        $this->assertNull($this->getSpyProp($plugin, 'periodicTimerId'));

        $plugin->configure($this->gatewaySettings(60));

        $this->assertCount(2, $plugin->arms, 'flipping the sub-toggle back on arms again through configure()');
        $this->assertNotSame($firstId, $this->getSpyProp($plugin, 'periodicTimerId'));
    }

    /**
     * A token or username cleared through configure() closes the full
     * isConfigured() gate — the timer must come down even though the master
     * flag stays true (the per-tick gate would cover surviving ticks, but a
     * reconfigure that can clean up must clean up).
     */
    public function test_configure_disarms_the_timer_when_the_token_is_cleared(): void
    {
        $plugin = $this->makeReconcileSpy();
        $plugin->configure($this->gatewaySettings(60));
        $id = $this->getSpyProp($plugin, 'periodicTimerId');

        $plugin->configure([
            'enabled' => true,
            'username' => 'testuser',
            'sync_enabled' => true,
        ]);

        $this->assertSame([$id], $plugin->removals);
        $this->assertNull($this->getSpyProp($plugin, 'periodicTimerId'));
    }

    /**
     * Confirmed-disarm law inside the re-arm path: when the del seam throws
     * the old timer may still be alive, so the id and its tracked cadence
     * are KEPT and NO twin is armed on top — the failure is loud, and the
     * live cadence honestly stays the old one until a later configure()
     * lands a confirmed del.
     */
    public function test_failed_disarm_during_rearm_keeps_the_id_and_refuses_a_twin(): void
    {
        $plugin = $this->makeReconcileSpy();
        $logger = $this->makeRecordingLogger();
        $this->spyProperty($plugin, 'logger')->setValue($plugin, $logger);

        $plugin->configure($this->gatewaySettings(60));
        $id = $this->getSpyProp($plugin, 'periodicTimerId');

        $plugin->disarmFails = true;
        $plugin->configure($this->gatewaySettings(30));

        $this->assertSame([], $plugin->removals);
        $this->assertSame([3600], $plugin->arms, 'a failed del must not be followed by a twin arm');
        $this->assertSame($id, $this->getSpyProp($plugin, 'periodicTimerId'), 'the id is kept for the stacking guard');
        $this->assertSame(
            3600,
            $this->getSpyProp($plugin, 'periodicIntervalSeconds'),
            'the tracked cadence still names the timer that is actually alive'
        );

        $warnings = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r['level'] === 'warning'
                && str_contains($r['message'], 'could not be disarmed'),
        ));
        $this->assertCount(1, $warnings, 'the failed disarm must be loud, never swallowed');

        // Self-heal: once a del confirms, the pending cadence lands.
        $plugin->disarmFails = false;
        $plugin->configure($this->gatewaySettings(30));

        $this->assertSame([$id], $plugin->removals);
        $this->assertSame([3600, 1800], $plugin->arms);
        $this->assertSame(1800, $this->getSpyProp($plugin, 'periodicIntervalSeconds'));
    }

    /**
     * Ordering with the host wire cycle: configure() may arm before
     * onEnable() runs (the host hands settings first); onEnable()'s own arm
     * must then hit the stacking guard and no-op. One timer, not two.
     */
    public function test_configure_then_on_enable_does_not_stack_a_second_timer(): void
    {
        $plugin = $this->makeReconcileSpy();
        $this->spyProperty($plugin, 'logger')->setValue($plugin, $this->makeRecordingLogger());
        $plugin->configure($this->gatewaySettings(60));

        $container = new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new \RuntimeException('Not found: ' . $id);
            }

            public function has(string $id): bool
            {
                return false;
            }
        };
        $plugin->onEnable($container);

        $this->assertSame([3600], $plugin->arms, 'onEnable after an armed configure() must refuse the twin arm');
        $this->assertSame([], $plugin->removals);
    }
}

/**
 * Timer-reconcile spy (phlix-anilist-045: named so configure()/onEnable() and
 * the recording surface are statically visible to the widened phpstan run).
 * addRepeatingTimer() always returns a fresh id, so the override narrows the
 * base seam's nullable return.
 */
final class ConfigureReconcileSpyPlugin extends AniListPlugin
{
    /** @var list<int> */
    public array $arms = [];

    /** @var list<int> */
    public array $removals = [];

    public bool $disarmFails = false;

    protected function addRepeatingTimer(int $intervalSeconds, callable $callback): int
    {
        $this->arms[] = $intervalSeconds;

        return 777 + count($this->arms);
    }

    protected function removeRepeatingTimer(int $timerId): void
    {
        if ($this->disarmFails) {
            throw new \Error('simulated: no Workerman runtime');
        }

        $this->removals[] = $timerId;
    }
}

/**
 * PSR-3 recording logger with the level string-guard (phlix-anilist-045):
 * psr/log 3.0.2 LoggerTrait dispatches the string LogLevel constants, so a
 * non-string level means the double was driven off-contract — fail loudly
 * rather than launder mixed through a (string) cast.
 */
final class ConfigureRecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    /**
     * @param mixed $level
     * @param array<mixed> $context
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => is_string($level) ? $level : throw new \InvalidArgumentException('expected a string LogLevel, got ' . get_debug_type($level)),
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}
