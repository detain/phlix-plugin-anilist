<?php

/**
 * Enable-time wiring-degraded posture tests (phlix-anilist-054).
 *
 * The finding: onEnable() swallowed container misses — a thrown get() left
 * only a warning (absorbed by a NullLogger when the host had none to give),
 * and a foreign ItemRepository instance nulled the slot WITHOUT A WORD,
 * after which every watchlist write and id resolve null-skipped in silence
 * forever. The flag-leg honours the must-not-throw-at-boot law (the
 * LifecycleInterface throw-to-abort half of the recorded collision stays
 * under owner ratification — see the landing commit) while making the
 * failure visible: warned once per boot and projected as `wiring_degraded`
 * next to the phlix-anilist-016 `connection_failed` circuit verdict.
 *
 * Offline by construction: reflection-built plugin, scripted containers, no
 * network, no Workerman.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Media\Library\ItemRepository;
use Phlix\Plugins\Metadata\AniList\AniListPlugin;
use Phlix\Plugins\Metadata\AniList\AniListSettings;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * @covers \Phlix\Plugins\Metadata\AniList\AniListPlugin
 */
final class AniListWiringDegradedTest extends TestCase
{
    private function makePlugin(?LoggerInterface $logger = null): AniListPlugin
    {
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

        // sync gate closed: onEnable must not reach the timer arm offline;
        // the wiring half of onEnable runs unconditionally regardless.
        $this->setProp($plugin, 'settings', new AniListSettings(
            accessToken: 'token',
            username: 'testuser',
            syncEnabled: false,
        ));
        $this->setProp($plugin, 'enabled', true);
        $this->setProp($plugin, 'api', null);
        $this->setProp($plugin, 'logger', $logger ?? new NullLogger());

        return $plugin;
    }

    private function setProp(object $obj, string $name, mixed $value): void
    {
        $prop = null;
        for ($class = new \ReflectionClass($obj); $class !== false; $class = $class->getParentClass()) {
            if ($class->hasProperty($name)) {
                $prop = $class->getProperty($name);

                break;
            }
        }
        if ($prop === null) {
            throw new \RuntimeException("Property {$name} not found on " . $obj::class);
        }
        $prop->setAccessible(true);
        $prop->setValue($obj, $value);
    }

    private function getProp(object $obj, string $name): mixed
    {
        $prop = null;
        for ($class = new \ReflectionClass($obj); $class !== false; $class = $class->getParentClass()) {
            if ($class->hasProperty($name)) {
                $prop = $class->getProperty($name);

                break;
            }
        }
        if ($prop === null) {
            throw new \RuntimeException("Property {$name} not found on " . $obj::class);
        }
        $prop->setAccessible(true);

        return $prop->getValue($obj);
    }

    /** Container whose every get() throws (the host never offered the entry). */
    private function throwingContainer(): ContainerInterface
    {
        return new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                throw new \RuntimeException('simulated container miss for ' . $id);
            }

            public function has(string $id): bool
            {
                return false;
            }
        };
    }

    /** Container that answers ItemRepository with a FOREIGN instance. */
    private function foreignRepoContainer(): ContainerInterface
    {
        return new class implements ContainerInterface {
            public function get(string $id): mixed
            {
                if ($id === ItemRepository::class) {
                    return new \stdClass();
                }
                throw new \RuntimeException('Not found: ' . $id);
            }

            public function has(string $id): bool
            {
                return $id === ItemRepository::class;
            }
        };
    }

    /** Container that answers with the real (stub-backed) ItemRepository. */
    private function goodContainer(ItemRepository $repo): ContainerInterface
    {
        return new class ($repo) implements ContainerInterface {
            public function __construct(private ItemRepository $repo)
            {
            }

            public function get(string $id): mixed
            {
                if ($id === ItemRepository::class) {
                    return $this->repo;
                }
                throw new \RuntimeException('Not found: ' . $id);
            }

            public function has(string $id): bool
            {
                return $id === ItemRepository::class;
            }
        };
    }

    public function testContainerThrowMarksDegradedWarnsOnceAndNeverThrows(): void
    {
        $logger = new RecordingWiringLogger();
        $plugin = $this->makePlugin($logger);

        // The must-not-throw-at-boot law: boot survives the miss...
        $plugin->onEnable($this->throwingContainer());

        // ...but the miss is now state, not silence (phlix-anilist-054).
        $this->assertTrue(
            $this->getProp($plugin, 'wiringDegraded'),
            'a throwing container must mark the enable degraded'
        );
        $this->assertNull($this->getProp($plugin, 'itemRepository'));
        $this->assertSame(
            1,
            $logger->countLevel('warning'),
            'exactly one boot warning — once-per-boot, never a re-warn storm'
        );
        $this->assertTrue(
            $logger->hasRecord('warning', 'enable-time wiring failed'),
            'the existing warning wording stays greppable'
        );
        $spa = $plugin->getSettingsForSpa();
        $this->assertTrue($spa['wiring_degraded'], 'degraded state must project to the SPA');
        $this->assertFalse($spa['connection_failed'], 'the -016 circuit key is untouched');
    }

    public function testForeignInstanceMarksDegradedLoudly(): void
    {
        $logger = new RecordingWiringLogger();
        $plugin = $this->makePlugin($logger);

        $plugin->onEnable($this->foreignRepoContainer());

        // This is the SILENT-NULL bug: pre-fix the slot just went null with
        // no word at all. It must now degrade, warn, and project.
        $this->assertTrue(
            $this->getProp($plugin, 'wiringDegraded'),
            'a foreign ItemRepository instance must mark the enable degraded'
        );
        $this->assertNull($this->getProp($plugin, 'itemRepository'));
        $this->assertSame(1, $logger->countLevel('warning'));
        $this->assertTrue(
            $logger->hasRecord('warning', 'enable-time wiring degraded'),
            'the instanceof-miss arm must warn, not null-skip in silence'
        );
        $this->assertTrue($plugin->getSettingsForSpa()['wiring_degraded']);
    }

    public function testCleanEnableClearsTheFlag(): void
    {
        // Non-null logger: the host logger fetch is skipped and the repo
        // fetch is the only wiring left — the clean path.
        $logger = new RecordingWiringLogger();
        $plugin = $this->makePlugin($logger);
        // Leftover degraded state from an earlier bad boot.
        $this->setProp($plugin, 'wiringDegraded', true);

        $repo = new ItemRepository();
        $plugin->onEnable($this->goodContainer($repo));

        $this->assertSame($repo, $this->getProp($plugin, 'itemRepository'));
        $this->assertFalse(
            $this->getProp($plugin, 'wiringDegraded'),
            'a successfully wired enable must clear the flag — the SPA reads the LAST verdict'
        );
        $this->assertSame(0, $logger->countLevel('warning'), 'a clean enable must stay quiet');
        $this->assertFalse($plugin->getSettingsForSpa()['wiring_degraded']);
    }

    public function testOnDisableResetsTheFlagForAFreshCycle(): void
    {
        $plugin = $this->makePlugin();

        $plugin->onEnable($this->throwingContainer());
        $this->assertTrue($this->getProp($plugin, 'wiringDegraded'));

        $plugin->onDisable();

        $this->assertFalse(
            $this->getProp($plugin, 'wiringDegraded'),
            'fresh-cycle reset: a later enable re-probes and reports its own outcome'
        );
        $this->assertFalse($plugin->getSettingsForSpa()['wiring_degraded']);
    }

    public function testConfigureDoesNotClearWiringDegraded(): void
    {
        $plugin = $this->makePlugin();
        $plugin->onEnable($this->throwingContainer());
        $this->assertTrue($this->getProp($plugin, 'wiringDegraded'));

        // A settings save cannot re-wire the container — clearing the flag
        // here (like configure() does for the circuit counters) would LIE
        // about the wiring while the repository slot is still empty.
        $plugin->configure([
            'enabled' => false,
            'access_token' => 'fresh-token',
            'username' => 'testuser',
            'sync_enabled' => false,
        ]);

        $this->assertTrue(
            $this->getProp($plugin, 'wiringDegraded'),
            'configure() must leave the wiring verdict to onEnable()/onDisable()'
        );
        $this->assertTrue($plugin->getSettingsForSpa()['wiring_degraded']);
    }

    public function testDegradedWarningContextCarriesConsequenceAndSpaKey(): void
    {
        $logger = new RecordingWiringLogger();
        $plugin = $this->makePlugin($logger);

        $plugin->onEnable($this->throwingContainer());

        $warning = null;
        foreach ($logger->records as $record) {
            if ($record['level'] === 'warning') {
                $warning = $record;
            }
        }

        $this->assertIsArray($warning, 'the boot warning must exist to carry the context');
        $consequence = $warning['context']['consequence'] ?? null;
        if (!is_string($consequence)) {
            $this->fail('the warning context must carry a string consequence');
        }

        $this->assertArrayHasKey('consequence', $warning['context']);
        $this->assertStringContainsString('inert', $consequence);
        $this->assertSame(
            'wiring_degraded',
            $warning['context']['spa'] ?? null,
            'the warning must name the SPA key an operator can act on'
        );
    }
}

/**
 * Minimal PSR-3 recording logger (same file-local pattern as
 * RecordingAniListLogger in AniListPersistenceTest).
 */
final class RecordingWiringLogger extends AbstractLogger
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

    public function countLevel(string $level): int
    {
        $count = 0;
        foreach ($this->records as $record) {
            if ($record['level'] === $level) {
                $count++;
            }
        }

        return $count;
    }

    public function hasRecord(string $level, string $needle): bool
    {
        foreach ($this->records as $record) {
            if ($record['level'] === $level && str_contains($record['message'], $needle)) {
                return true;
            }
        }

        return false;
    }
}
