<?php

/**
 * S-anilist-16 — batched per-page local-id resolution (phlix-anilist-007).
 *
 * The watchlist walk used to dial the host's single-value metadata reverse
 * lookup (ItemRepository::findByMetadataField) once PER ENTRY. On the host
 * that query is an unindexed JSON_EXTRACT full scan, so a worst-case walk
 * (5 statuses x 100 pages x 50 entries) burned ~25k table scans per tick.
 *
 * The walk now resolves the whole page up front: one set-lookup against the
 * requested host seam when the host exposes findManyByMetadataField(), or a
 * per-DISTINCT-id pass through the existing single-value API when it does
 * not. Either way every entry of the page is answered from one map, and the
 * per-entry inline path stays reserved for direct 4-arg callers.
 *
 * The host schema leg (generated column + index on metadata_json.mal_id)
 * and the set-lookup seam itself belong to phlix-server — reported, not
 * executed here.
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
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;

final class AniListBatchLocalIdTest extends TestCase
{
    /**
     * Fresh walk sim seated with the given collaborators.
     *
     * @param list<array<string, mixed>> $page1 rows handed to the fake transport for page 1
     * @param list<array<string, mixed>> $page2 rows handed to the fake transport for page 2
     */
    private function makePlugin(
        BatchWalkAniListPluginSim $plugin,
        ?ItemRepository $repo,
        BatchWalkRecordingLogger $logger,
        array $page1,
        array $page2 = [],
    ): void {
        $settings = new AniListSettings(
            accessToken: 'token',
            username: 'testuser',
            syncEnabled: true,
        );

        $http = new class ($page1, $page2) implements HttpClientInterface {
            /**
             * @param list<array<string, mixed>> $page1
             * @param list<array<string, mixed>> $page2
             */
            public function __construct(
                private array $page1,
                private array $page2,
            ) {
            }

            /**
             * @param array<string, mixed> $data
             * @param array<string, string> $headers
             *
             * @return array<string, mixed>
             */
            public function post(string $url, array $data, array $headers = []): array
            {
                $variables = is_array($data['variables'] ?? null) ? $data['variables'] : [];
                $page = is_int($variables['page'] ?? null) ? $variables['page'] : 1;

                $rows = $page === 2 ? $this->page2 : $this->page1;

                return ['data' => ['Page' => ['mediaList' => $rows]]];
            }

            /**
             * @param array<string, mixed> $params
             * @param array<string, string> $headers
             *
             * @return array<string, mixed>
             */
            public function get(string $url, array $params = [], array $headers = []): array
            {
                return [];
            }
        };

        $this->setProp($plugin, 'settings', $settings);
        $this->setProp($plugin, 'enabled', true);
        $this->setProp($plugin, 'api', new AniListApi($http, 'token', new NullLogger()));
        $this->setProp($plugin, 'logger', $logger);
        $this->setProp($plugin, 'itemRepository', $repo);
    }

    private function setProp(object $obj, string $name, mixed $value): void
    {
        $prop = new \ReflectionProperty(AniListPlugin::class, $name);
        $prop->setAccessible(true);
        $prop->setValue($obj, $value);
    }

    private function invoke(object $obj, string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod(AniListPlugin::class, $method);
        $m->setAccessible(true);

        return $m->invoke($obj, ...$args);
    }

    /**
     * A walk entry: AniList list row with its media idMal. Pass $withMedia
     * false to build the malformed-entry arm (media not an array).
     *
     * @return array<string, mixed>
     */
    private static function entry(int $anilistId, int|null $malId, bool $withMedia = true): array
    {
        if ($withMedia === false) {
            return ['score' => 8, 'progress' => 2, 'media' => 'garbage'];
        }

        $media = ['id' => $anilistId];
        if ($malId !== null) {
            $media['idMal'] = $malId;
        }

        return ['score' => 8, 'progress' => 2, 'media' => $media];
    }

    /**
     * A seeded local row carrying the given mal_id (and a foreign namespace
     * to prove the batch-resolved row is CARRIED into the write, not just
     * used for its id).
     *
     * @return array<string, mixed>
     */
    private static function row(string $id, int $malId): array
    {
        return [
            'id' => $id,
            'name' => 'Show ' . $malId,
            'type' => 'episode',
            'path' => '/' . $id . '.mkv',
            'metadata' => ['mal_id' => $malId, 'tmdb_id' => 7000 + $malId],
        ];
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

    public function testWalkResolvesTheWholePageInOneSetDial(): void
    {
        $logger = new BatchWalkRecordingLogger();
        $repo = new ItemRepository();
        $repo->rows['m5'] = self::row('m5', 5);
        $repo->rows['m7'] = self::row('m7', 7);

        $plugin = new SetHostBatchWalkSim();
        $this->makePlugin($plugin, $repo, $logger, [
            self::entry(101, 5),
            self::entry(102, 7),
            self::entry(103, 9),
            self::entry(101, 5), // duplicate idMal on a distinct list entry: one distinct id
            self::entry(104, null, false), // media not an array: skipped entirely
        ]);

        $this->invoke($plugin, 'syncStatusList', 'testuser', 'CURRENT');

        $this->assertSame(
            [['field' => 'mal_id', 'values' => [5, 7, 9]]],
            $repo->byMetadataSetCalls,
            'one set dial per page covering exactly the distinct int mal_ids, in first-seen order',
        );
        $this->assertCount(
            0,
            $repo->byMetadataCalls,
            'the batched walk never falls back to per-entry single dials on a seam host',
        );
        $this->assertSame(
            ['m5', 'm7', 'm5'],
            array_map(static fn (array $c): string => $c['id'], $repo->updateCalls),
            'both hits write through (the duplicate entry writes its own status again); the distinct miss does not',
        );

        $written = $repo->updateCalls[0]['data']['metadata_json'];
        $this->assertTrue(is_array($written), 'metadata_json must be an array');
        $this->assertSame(7005, $written['tmdb_id'] ?? null, 'the batch-resolved row is carried into the write');
        $this->assertSame('CURRENT', $written['anilist_status'] ?? null);

        $this->assertSame(
            1,
            $this->countRecords($logger->records, 'debug', 'no local item carries this MAL id'),
            'the definitive page miss stays a per-id debug line',
        );
        $this->assertSame(
            0,
            $this->countRecords($logger->records, 'warning', 'predates the metadata lookup hook'),
            'a seam host never sees the whole-feature degrade warning',
        );
    }

    public function testTwoPagesResolveSeparatelyWithNoCrossPageMemo(): void
    {
        $logger = new BatchWalkRecordingLogger();
        $repo = new ItemRepository();
        $repo->rows['m51'] = self::row('m51', 51);

        // Page 1 must be exactly SYNC_PAGE_SIZE (50) for the walk to continue.
        $page1 = [];
        for ($i = 1; $i <= 50; $i++) {
            $page1[] = self::entry(1000 + $i, $i);
        }

        $plugin = new SetHostBatchWalkSim();
        $this->makePlugin($plugin, $repo, $logger, $page1, [self::entry(2001, 51)]);

        $this->invoke($plugin, 'syncStatusList', 'testuser', 'CURRENT');

        $this->assertCount(2, $repo->byMetadataSetCalls, 'each fetched page gets exactly one set dial');
        $this->assertSame(
            range(1, 50),
            $repo->byMetadataSetCalls[0]['values'],
            'page 1 answers its own distinct ids',
        );
        $this->assertSame(
            [51],
            $repo->byMetadataSetCalls[1]['values'],
            'page 2 resolves fresh — the page map is never memoised across pages',
        );
        $this->assertCount(1, $repo->updateCalls, 'only the page-2 id has a local row');
        $this->assertSame('m51', $repo->updateCalls[0]['id']);
        $this->assertSame(
            50,
            $this->countRecords($logger->records, 'debug', 'no local item carries this MAL id'),
            'page-1 misses are one debug per distinct absent id',
        );
        $this->assertCount(
            0,
            $repo->byMetadataCalls,
            'not a single per-entry dial slips through on a seam host',
        );
    }

    public function testFallbackArmDialsTheExistingApiOncePerDistinctId(): void
    {
        $logger = new BatchWalkRecordingLogger();
        $repo = new ItemRepository();
        $repo->rows['m5'] = self::row('m5', 5);
        $repo->rows['m7'] = self::row('m7', 7);

        $plugin = new NoSeamHostBatchWalkSim();
        $this->makePlugin($plugin, $repo, $logger, [
            self::entry(101, 5),
            self::entry(102, 5), // repeat: costs zero extra dials
            self::entry(103, 7),
        ]);

        $this->invoke($plugin, 'syncStatusList', 'testuser', 'CURRENT');

        $this->assertSame(
            [
                ['field' => 'mal_id', 'value' => 5],
                ['field' => 'mal_id', 'value' => 7],
            ],
            $repo->byMetadataCalls,
            'safe local batch: exactly one existing-API dial per DISTINCT id per page',
        );
        $this->assertCount(0, $repo->byMetadataSetCalls, 'a host without the seam is never dialed at it');
        $this->assertSame(
            ['m5', 'm5', 'm7'],
            array_map(static fn (array $c): string => $c['id'], $repo->updateCalls),
            'both entries sharing an id write through the same page row',
        );
    }

    public function testFallbackBatchIsCappedAtTwentyScansPerPage(): void
    {
        // S-anilist-037 / phlix-anilist-006: every per-id fallback dial is
        // an unindexed host scan, so a 50-id page must NOT cost 50 of them.
        $logger = new BatchWalkRecordingLogger();
        $repo = new ItemRepository();
        $repo->rows['m1'] = self::row('m1', 1);

        $plugin = new NoSeamHostBatchWalkSim();
        $this->makePlugin($plugin, $repo, $logger, []);

        /** @var array<int, array<string, mixed>|null> $map */
        $map = $this->invoke($plugin, 'resolveMediaItemRowsByMalIds', range(1, 50));

        $this->assertCount(50, $map, 'every requested id still carries an entry');
        $this->assertCount(
            20, // AniListPlugin::FALLBACK_LOOKUP_MAX_IDS
            $repo->byMetadataCalls,
            'a 50-id page burns at most the per-page fallback cap of unindexed scans',
        );
        $this->assertSame(
            range(1, 20),
            array_column($repo->byMetadataCalls, 'value'),
            'the cap dials first-seen ids and stops there',
        );
        $this->assertSame('m1', $map[1]['id'] ?? null, 'dialed ids resolve exactly as before');
        foreach (range(21, 50) as $overflowId) {
            $this->assertNull(
                $map[$overflowId],
                'ids past the cap answer null — the same skip a genuine miss produces'
            );
        }
        $this->assertSame(
            1,
            $this->countRecords($logger->records, 'warning', 'per-id metadata fallback hit its per-page cap'),
            'the overflow is announced once, never silent',
        );
        $this->assertSame(
            19,
            $this->countRecords($logger->records, 'debug', 'no local item carries this MAL id'),
            'the per-id miss debug rides only the dialed ids (id 1 hit a row)'
        );
    }

    public function testFallbackCapWarningLatchesOncePerWorkerAcrossPages(): void
    {
        $logger = new BatchWalkRecordingLogger();
        $repo = new ItemRepository();

        $plugin = new NoSeamHostBatchWalkSim();
        $this->makePlugin($plugin, $repo, $logger, []);

        $this->invoke($plugin, 'resolveMediaItemRowsByMalIds', range(1, 50));
        $this->invoke($plugin, 'resolveMediaItemRowsByMalIds', range(51, 100));

        $this->assertCount(
            40, // two pages x AniListPlugin::FALLBACK_LOOKUP_MAX_IDS
            $repo->byMetadataCalls,
            'the cap is per page: each page may still dial its own bounded batch',
        );
        $this->assertSame(
            1,
            $this->countRecords($logger->records, 'warning', 'per-id metadata fallback hit its per-page cap'),
            'the skip is announced once per enable cycle, not once per page',
        );
    }

    public function testWalkPageOfFiftyIdsDialsAtMostTheFallbackCap(): void
    {
        $logger = new BatchWalkRecordingLogger();
        $repo = new ItemRepository();
        for ($i = 1; $i <= 20; $i++) {
            $repo->rows['m' . $i] = self::row('m' . $i, $i);
        }

        // A FULL page (SYNC_PAGE_SIZE = 50) of distinct ids: the walk must
        // stay inside the scan cap for the page.
        $page1 = [];
        for ($i = 1; $i <= 50; $i++) {
            $page1[] = self::entry(1000 + $i, $i);
        }

        $plugin = new NoSeamHostBatchWalkSim();
        $this->makePlugin($plugin, $repo, $logger, $page1);

        $this->invoke($plugin, 'syncStatusList', 'testuser', 'CURRENT');

        $this->assertCount(
            20, // AniListPlugin::FALLBACK_LOOKUP_MAX_IDS
            $repo->byMetadataCalls,
            'a full 50-entry walk page never exceeds the per-page scan cap',
        );
        $this->assertCount(20, $repo->updateCalls, 'the dialed hits still write through');
        $this->assertSame(
            1,
            $this->countRecords($logger->records, 'warning', 'per-id metadata fallback hit its per-page cap'),
            'the walk-level overflow is reported, not silent',
        );
    }

    public function testSetLookupFaultFallsBackToPerIdDials(): void
    {
        $logger = new BatchWalkRecordingLogger();
        $repo = new ItemRepository();
        $repo->rows['m5'] = self::row('m5', 5);

        $plugin = new FaultySeamBatchWalkSim();
        $this->makePlugin($plugin, $repo, $logger, [self::entry(101, 5)]);

        $this->invoke($plugin, 'syncStatusList', 'testuser', 'CURRENT');

        $this->assertSame(
            1,
            $this->countRecords($logger->records, 'warning', 'set metadata lookup faulted'),
            'the fault is reported once per page, never swallowed',
        );
        $this->assertSame(
            1,
            $this->countRecords($logger->records, 'warning', 'falls back to per-id lookup'),
            'the warning names the recovery the walk actually took',
        );
        $this->assertCount(1, $repo->byMetadataCalls, 'the walk still resolves through the existing API');
        $this->assertCount(1, $repo->updateCalls, 'a faulting seam cannot silently drop write-backs');
    }

    public function testOldHostDegradeWarnsOnceForTheWholePage(): void
    {
        $logger = new BatchWalkRecordingLogger();
        $repo = new ItemRepository();

        $plugin = new OldHostBatchWalkSim();
        $this->makePlugin($plugin, $repo, $logger, [
            self::entry(101, 5),
            self::entry(102, 7),
            self::entry(103, 9),
        ]);

        $this->invoke($plugin, 'syncStatusList', 'testuser', 'CURRENT');

        $this->assertSame(
            1,
            $this->countRecords($logger->records, 'warning', 'predates the metadata lookup hook'),
            'the whole-feature degrade stays one warning per worker across the batched walk',
        );
        $this->assertSame(
            0,
            $this->countRecords($logger->records, 'debug', 'no local item carries this MAL id'),
            'the degrade leg must not emit per-entry miss lines',
        );
        $this->assertCount(0, $repo->byMetadataCalls);
        $this->assertCount(0, $repo->byMetadataSetCalls);
        $this->assertCount(0, $repo->updateCalls);
    }

    public function testFourArgInlinePathStillDialsPerEntry(): void
    {
        $logger = new BatchWalkRecordingLogger();
        $repo = new ItemRepository();
        $repo->rows['m5'] = self::row('m5', 5);

        $plugin = new SetHostBatchWalkSim();
        $this->makePlugin($plugin, $repo, $logger, []);

        // The documented direct-call contract (tests and any future single-entry
        // caller) never touches the batch machinery: 4 args => inline resolve.
        $this->invoke($plugin, 'updateWatchlistStatus', 5, 101, 'CURRENT', ['score' => 8, 'progress' => 2]);
        $this->invoke($plugin, 'updateWatchlistStatus', 5, 101, 'COMPLETED', ['score' => 9, 'progress' => 3]);

        $this->assertCount(2, $repo->byMetadataCalls, 'each 4-arg call resolves inline');
        $this->assertCount(0, $repo->byMetadataSetCalls, 'the inline path must not use the seam');
        $this->assertCount(2, $repo->updateCalls);
    }

    public function testUnwiredRepositoryAnswersEveryIdNullSilently(): void
    {
        $logger = new BatchWalkRecordingLogger();

        $plugin = new SetHostBatchWalkSim();
        $this->makePlugin($plugin, null, $logger, [self::entry(101, 5), self::entry(102, 7)]);

        $this->assertSame(
            true,
            $this->invoke($plugin, 'syncStatusList', 'testuser', 'CURRENT'),
            'an unwired walk still ends under its own rules',
        );
        foreach ($logger->records as $record) {
            $this->assertStringNotContainsString('predates the metadata lookup hook', $record['message']);
            $this->assertStringNotContainsString('no local item carries', $record['message']);
        }
    }

    public function testBatchResolverAnswersEveryRequestedId(): void
    {
        $logger = new BatchWalkRecordingLogger();
        $repo = new ItemRepository();
        $repo->rows['m5'] = self::row('m5', 5);

        $plugin = new NoSeamHostBatchWalkSim();
        $this->makePlugin($plugin, $repo, $logger, []);

        /** @var array<int, array<string, mixed>|null> $map */
        $map = $this->invoke($plugin, 'resolveMediaItemRowsByMalIds', [5, 404]);

        $this->assertSame(
            [5, 404],
            array_keys($map),
            'every requested id carries an entry — hits as rows, misses as null',
        );
        $this->assertSame('m5', $map[5]['id'] ?? null);
        $this->assertNull($map[404]);

        $this->assertSame(
            [],
            $this->invoke($plugin, 'resolveMediaItemRowsByMalIds', []),
            'empty page needs no resolution',
        );
    }

    public function testSetArmCarriesRowsAndPutsSeamProbeBehindGuard(): void
    {
        // The seam must not erode the deploy-matrix posture: the set dial
        // stays behind a method_exists() probe in src/, and the walk threads
        // the page map through the explicit optional parameter.
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/AniListPlugin.php');

        $this->assertMatchesRegularExpression(
            '/method_exists\(\$this->itemRepository, \'findManyByMetadataField\'\)/',
            $src,
            'the set seam must be probed, never called blind (phlix-anilist-002 fabrication law)',
        );
        $this->assertMatchesRegularExpression(
            '/function updateWatchlistStatus\(\s*int \$malId,\s*\?int \$anilistId,\s*string \$status,'
            . '\s*array \$entry,\s*\?array \$pageRows = null/s',
            $src,
            'the page map rides an OPTIONAL parameter — the 4-arg contract stays intact',
        );
        $this->assertMatchesRegularExpression(
            '/array_key_exists\(\$malId, \$pageRows\)/',
            $src,
            'the thread must honour definitive nulls, not truthiness',
        );
        $this->assertMatchesRegularExpression(
            '/\$this->updateWatchlistStatus\(\$malId, \$anilistId, \$status, \$entry, \$pageRows\)/',
            $src,
            'syncStatusList must hand the resolved page map to every entry',
        );
        $this->assertSame(
            1,
            substr_count($src, '$this->resolveMediaItemRowsByMalIds('),
            'the walk resolves each page exactly once',
        );
    }
}

/**
 * Walk harness base: no real sleeps, no budget ledger, collaborators seated
 * per test (same shape as the OnEnable/HookDegrade sims).
 */
abstract class BatchWalkAniListPluginSim extends AniListPlugin
{
    /** @var list<float> */
    public array $pageSleeps = [];

    public function __construct()
    {
        // skip the real constructor: collaborators are seated per test
    }

    protected function budgetSlotPath(): ?string
    {
        return null; // ledger-off venue
    }

    protected function pageSleep(float $seconds): void
    {
        $this->pageSleeps[] = $seconds; // record pacing, never block the suite
    }
}

/**
 * A modern host that DOES expose the requested set-lookup seam: the runtime
 * spy carries findManyByMetadataField(), so the real probe answers true and
 * the batch arm runs.
 */
final class SetHostBatchWalkSim extends BatchWalkAniListPluginSim
{
}

/**
 * A modern host WITHOUT the seam (today's phlix-server master): the probe
 * finds no set method, so the walk must take the safe local batch through
 * the existing single-value API.
 */
final class NoSeamHostBatchWalkSim extends BatchWalkAniListPluginSim
{
    /**
     * @param list<int> $malIds
     */
    protected function hostSetLookupByMalIds(array $malIds): ?array
    {
        return null;
    }
}

/**
 * A host whose seam faults mid-dial: the walk must report the fault once per
 * page and still resolve through the existing API.
 */
final class FaultySeamBatchWalkSim extends BatchWalkAniListPluginSim
{
    /**
     * @param list<int> $malIds
     */
    protected function hostSetLookupByMalIds(array $malIds): ?array
    {
        throw new \RuntimeException('simulated set-lookup fault');
    }
}

/**
 * A release host predating bfd4af98: no metadata lookup at all.
 */
final class OldHostBatchWalkSim extends BatchWalkAniListPluginSim
{
    protected function hostHasMetadataLookup(): bool
    {
        return false;
    }
}

/**
 * Records every log line for the batch-arm assertions (in-file double: the
 * suite's other recorder lives in another file and is not autoloaded for a
 * single-file run).
 */
final class BatchWalkRecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    /**
     * @param string $level
     * @param string|\Stringable $message
     * @param array<mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [
            'level' => (string) $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}
