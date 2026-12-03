<?php

/**
 * S-anilist-21 — pre-hook host degrade reporting (phlix-anilist-020).
 *
 * On a release host without ItemRepository::findByMetadataField() the
 * watchlist write-back degrades for EVERY entry (no mapping is possible).
 * That whole-feature skip must be reported once per worker at warning level,
 * not once per list entry at debug — a full walk of hundreds of entries on
 * an old host was producing hundreds of debug lines under a message that
 * conflated the feature-wide degrade with a genuine per-entry miss.
 *
 * The old-host leg is driven through the protected hostHasMetadataLookup()
 * seam: the runtime stub mirrors the modern host surface, so method_exists()
 * cannot be driven false through the object alone (offline seam, no network).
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

final class AniListPluginHookDegradeTest extends TestCase
{
    private function makePlugin(bool $oldHost, ItemRepository $repo, RecordingAniListLogger $logger): AniListPlugin
    {
        $ref = new \ReflectionClass($oldHost ? OldHostAniListPluginSim::class : AniListPlugin::class);
        /** @var AniListPlugin $plugin */
        $plugin = $ref->newInstanceWithoutConstructor();

        $this->setProp($plugin, 'settings', new AniListSettings(
            accessToken: 'token',
            username: 'testuser',
            syncEnabled: true,
        ));
        $this->setProp($plugin, 'enabled', true);
        $this->setProp($plugin, 'api', null);
        $this->setProp($plugin, 'logger', $logger);
        $this->setProp($plugin, 'itemRepository', $repo);

        return $plugin;
    }

    private function setProp(object $obj, string $name, mixed $value): void
    {
        // Declared on AniListPlugin (private): address it via the declaring
        // class so the helper also reaches the old-host subclass instance.
        $prop = new \ReflectionProperty(AniListPlugin::class, $name);
        $prop->setAccessible(true);
        $prop->setValue($obj, $value);
    }

    private function invoke(object $obj, string $method, mixed ...$args): mixed
    {
        // Declared private on AniListPlugin; address the declaring class so
        // the call also works on the old-host subclass instance.
        $m = new \ReflectionMethod(AniListPlugin::class, $method);
        $m->setAccessible(true);

        return $m->invoke($obj, ...$args);
    }

    /**
     * @param list<array{level: string, message: string, context: array<mixed>}> $records
     */
    private function countRecords(array $records, string $level, string $needle): int
    {
        $count = 0;
        foreach ($records as $record) {
            if ($record['level'] === $level && str_contains($record['message'], $needle)) {
                $count++;
            }
        }

        return $count;
    }

    public function testOldHostReportsDegradeOnceForTenEntries(): void
    {
        $logger = new RecordingAniListLogger();
        $repo = new ItemRepository();
        $plugin = $this->makePlugin(true, $repo, $logger);

        for ($malId = 1; $malId <= 10; $malId++) {
            $this->invoke($plugin, 'updateWatchlistStatus', $malId, 100 + $malId, 'CURRENT', [
                'score' => 8,
                'progress' => 2,
            ]);
        }

        $this->assertSame(
            1,
            $this->countRecords($logger->records, 'warning', 'predates the metadata lookup hook'),
            'the whole-feature degrade must be one warning per worker, not one line per entry'
        );
        $this->assertSame(
            0,
            $this->countRecords($logger->records, 'debug', 'watchlist status skipped'),
            'the degrade leg must no longer emit per-entry debug lines'
        );
        $this->assertCount(0, $repo->updateCalls, 'no write-back is possible without the hook');
        $this->assertCount(0, $repo->byMetadataCalls, 'the missing hook must never be called blind');
    }

    public function testDegradeWarningCarriesCauseScopeAndEscape(): void
    {
        $logger = new RecordingAniListLogger();
        $repo = new ItemRepository();
        $plugin = $this->makePlugin(true, $repo, $logger);

        $this->invoke($plugin, 'updateWatchlistStatus', 1, 101, 'CURRENT', ['score' => 8, 'progress' => 2]);
        $this->invoke($plugin, 'updateWatchlistStatus', 2, 102, 'COMPLETED', ['score' => 9, 'progress' => 5]);

        $warnings = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r['level'] === 'warning'
                && str_contains($r['message'], 'predates the metadata lookup hook'),
        ));
        $this->assertCount(1, $warnings);
        $this->assertStringContainsString('bfd4af98', $warnings[0]['message'], 'the fix must name the host commit');
        $this->assertStringContainsString(
            'enrichment and progress sync unaffected',
            $warnings[0]['message'],
            'the warning must scope what the degrade actually disables'
        );
        $this->assertSame(1, $warnings[0]['context']['mal_id'] ?? null, 'the first offender identifies the warning');
    }

    public function testDegradeLatchResetsOnDisableSoALaterCycleReportsAfresh(): void
    {
        $logger = new RecordingAniListLogger();
        $repo = new ItemRepository();
        $plugin = $this->makePlugin(true, $repo, $logger);

        $this->invoke($plugin, 'updateWatchlistStatus', 1, 101, 'CURRENT', ['score' => 8, 'progress' => 2]);
        $this->assertSame(1, $this->countRecords($logger->records, 'warning', 'predates the metadata lookup hook'));

        $plugin->onDisable();

        // Re-wire as a fresh enable cycle would; the latch must be clear so a
        // host that STILL predates the hook reports once again — once per
        // enable cycle per worker, never per entry.
        $this->setProp($plugin, 'itemRepository', $repo);

        $this->invoke($plugin, 'updateWatchlistStatus', 2, 102, 'COMPLETED', ['score' => 9, 'progress' => 5]);
        $this->assertSame(2, $this->countRecords($logger->records, 'warning', 'predates the metadata lookup hook'));
        $this->assertSame(
            0,
            $this->countRecords($logger->records, 'debug', 'watchlist status skipped'),
            'still no per-entry lines across two cycles'
        );
    }

    public function testModernHostGenuineMissStaysPerEntryDebugAndSilentWarning(): void
    {
        $logger = new RecordingAniListLogger();
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'Test',
            'type' => 'episode',
            'path' => '/x.mkv',
            'metadata' => ['mal_id' => 99999],
        ];
        $plugin = $this->makePlugin(false, $repo, $logger);

        $this->invoke($plugin, 'updateWatchlistStatus', 1, 101, 'CURRENT', ['score' => 8, 'progress' => 2]);
        $this->invoke($plugin, 'updateWatchlistStatus', 2, 102, 'COMPLETED', ['score' => 9, 'progress' => 5]);

        $this->assertSame(
            0,
            $this->countRecords($logger->records, 'warning', 'predates the metadata lookup hook'),
            'a modern host never sees the whole-feature degrade warning'
        );
        $this->assertSame(
            2,
            $this->countRecords($logger->records, 'debug', 'no local item carries this MAL id'),
            'genuine per-entry misses stay per-entry debug lines'
        );
        $this->assertCount(2, $repo->byMetadataCalls, 'the present hook is exercised');
        $this->assertCount(0, $repo->updateCalls);
    }

    public function testUnwiredRepositoryStaysSilent(): void
    {
        $logger = new RecordingAniListLogger();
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
        $this->setProp($plugin, 'settings', new AniListSettings(accessToken: 'token', username: 'u', syncEnabled: true));
        $this->setProp($plugin, 'enabled', true);
        $this->setProp($plugin, 'api', null);
        $this->setProp($plugin, 'logger', $logger);

        $this->assertNull($this->invoke($plugin, 'resolveMediaItemRowByMalId', 1));

        foreach ($logger->records as $record) {
            $this->assertStringNotContainsString('predates the metadata lookup hook', $record['message']);
        }
    }

    public function testHostProbeGuardRemainsTheRealImplementation(): void
    {
        // The seam must not erode the deploy-matrix guard: method_exists() on
        // the wired repository stays in src/ (complements the source pin in
        // AniListPluginOnEnableTest::testResolveProbesTheHostHookBeforeCallingIt).
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/AniListPlugin.php');

        $this->assertMatchesRegularExpression(
            '/method_exists\(\$this->itemRepository, \'findByMetadataField\'\)/',
            $src,
            'the offline seam may wrap the probe, never replace it'
        );
    }
}

/**
 * Simulates a release host whose ItemRepository predates bfd4af98: the probe
 * answers false even though the runtime stub carries the method.
 */
final class OldHostAniListPluginSim extends AniListPlugin
{
    protected function hostHasMetadataLookup(): bool
    {
        return false;
    }
}
