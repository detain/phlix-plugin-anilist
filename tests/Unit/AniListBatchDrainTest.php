<?php

/**
 * Consequence tests for S-anilist-15 (phlix-anilist-017/-018).
 *
 * Laws pinned here:
 * 1. a page of queued ids costs exactly ONE batched dial (getMediaByMalIds),
 *    never a per-id lookup chain;
 * 2. a lookup memo hit answers without any dial at all;
 * 3. an id ABSENT from the answered page is a definitive miss: the item pops
 *    with the same debug law the single path always logged;
 * 4. a FAILED batch page answers nothing — no item pops, no memo is poisoned,
 *    attempts are billed, and the bounded-retry/loud-drop laws run per item
 *    (ANL-009: a transport fault is never laundered into a per-item miss);
 * 5. carry-through (phlix-anilist-018): the enrichment chain reads each row
 *    exactly once, and a watchlist write reuses the row resolve already
 *    performed instead of re-fetching by id;
 * 6. within a cycle the memo retains the BUILT metadata projection, never a
 *    raw MEDIA_FIELDS row (S-anilist-18 / phlix-anilist-046);
 * 7. the memo is bounded: past its cap the LEAST-RECENTLY-USED id is evicted,
 *    reads refresh an entry's rank, and shared-id coalescing onto one memo
 *    entry holds unchanged under the cap (S-anilist-16 / phlix-anilist-035);
 * 8. the drain tick takes the queue HEAD page in FIFO order (phlix-anilist-038
 *    made that slice O(page) — the laws it pins are the same head semantics).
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

final class AniListBatchDrainTest extends TestCase
{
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
     * @param list<mixed> $args
     */
    private function invokePrivate(object $obj, string $method, array $args = []): mixed
    {
        return (new \ReflectionMethod($obj, $method))->invoke($obj, ...$args);
    }

    /**
     * The memo's private cap, read from the class so the tests track the
     * constant instead of hard-coding 2000.
     */
    private function memoCap(): int
    {
        $cap = (new \ReflectionClass(AniListPlugin::class))->getConstant('LOOKUP_MEMO_CAP');
        $this->assertTrue(is_int($cap) && $cap > 0, 'LOOKUP_MEMO_CAP is a positive int');

        return $cap;
    }

    /**
     * @param array<string, int> $idToMal
     */
    private function countingRepo(array $idToMal): BatchDrainCountingRepo
    {
        $repo = new BatchDrainCountingRepo();
        foreach ($idToMal as $id => $malId) {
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

    private function makePlugin(
        ItemRepository $repo,
        ?AniListApi $api,
        RecordingAniListLogger $logger
    ): BatchDrainSpyPlugin {
        $plugin = new BatchDrainSpyPlugin();
        $this->setProp($plugin, 'settings', new AniListSettings(
            accessToken: 'test-token',
            username: 'testuser',
            syncEnabled: true,
        ));
        $this->setProp($plugin, 'enabled', true);
        $this->setProp($plugin, 'logger', $logger);
        $this->setProp($plugin, 'itemRepository', $repo);
        if ($api !== null) {
            $this->setProp($plugin, 'api', $api);
        }

        return $plugin;
    }

    /**
     * @param list<string> $ids
     */
    private function queue(BatchDrainSpyPlugin $plugin, array $ids): void
    {
        $dict = [];
        foreach ($ids as $id) {
            $dict[$id] = true;
        }
        $this->setProp($plugin, 'enrichQueue', $dict);
    }

    public function test_a_page_of_queued_items_costs_exactly_one_batched_dial(): void
    {
        $repo = $this->countingRepo(['m1' => 1, 'm2' => 2, 'm3' => 3]);
        $api = new BatchDrainAnsweringApi();
        $plugin = $this->makePlugin($repo, $api, new RecordingAniListLogger());
        $this->queue($plugin, ['m1', 'm2', 'm3']);

        $this->invokePrivate($plugin, 'onDrainTick');

        $this->assertSame(
            [[1, 2, 3]],
            $api->batchCalls,
            'the whole queue page rides ONE id_list request (phlix-anilist-017)'
        );
        $this->assertSame(
            0,
            $api->singleLookups,
            'a batched page must never fall back to per-id dials'
        );
        $this->assertSame([], $this->getProp($plugin, 'enrichQueue'));
        $this->assertSame(
            ['m1', 'm2', 'm3'],
            array_column($repo->updateCalls, 'id'),
            'every page item applied its answered entry'
        );
        $this->assertSame(
            3,
            $repo->findByIdCalls,
            'carry-through: exactly ONE row read per item, the write never re-fetches '
            . '(phlix-anilist-018 — the old chain cost two reads each)'
        );
        $first = $repo->updateCalls[0]['data']['metadata_json'] ?? null;
        $this->assertTrue(is_array($first), 'the persisted column must be a metadata array');
        $this->assertSame(101, $first['anilist_id'] ?? null);
    }

    public function test_a_memo_hit_answers_the_queue_without_any_dial(): void
    {
        $repo = $this->countingRepo(['m1' => 1]);
        $api = new BatchDrainAnsweringApi();
        $plugin = $this->makePlugin($repo, $api, new RecordingAniListLogger());
        $this->setProp($plugin, 'lookupMemo', [
            1 => ['anilist_id' => 101, 'mal_id' => 1, 'title_romaji' => 'Memo'],
        ]);
        $this->queue($plugin, ['m1']);

        $this->invokePrivate($plugin, 'onDrainTick');

        $this->assertSame(0, $api->lookups, 'a memo answer must never re-dial AniList');
        $this->assertSame([], $api->batchCalls);
        $this->assertSame(0, $api->singleLookups);
        $this->assertSame([], $this->getProp($plugin, 'enrichQueue'));
        $this->assertSame(['m1'], array_column($repo->updateCalls, 'id'));
    }

    public function test_the_batched_page_memoizes_built_projections_not_raw_rows(): void
    {
        $repo = $this->countingRepo(['m1' => 1]);
        $api = new BatchDrainAnsweringApi();
        $plugin = $this->makePlugin($repo, $api, new RecordingAniListLogger());

        // Called directly (not via onDrainTick): the empty-queue law clears
        // the memo once a cycle ends, and what is under test here is the
        // SHAPE retained while the cycle still runs.
        $this->invokePrivate($plugin, 'drainEnrichmentBatch', [['m1']]);

        $memo = $this->getProp($plugin, 'lookupMemo');
        $this->assertTrue(is_array($memo), 'the lookup memo is an array');
        $held = $memo[1] ?? null;
        $this->assertTrue(is_array($held), 'the answered id must be memoized');
        // S-anilist-18 (phlix-anilist-046): what a cycle retains is the BUILT
        // metadata projection — the same shape the writer persists — never the
        // raw MEDIA_FIELDS row. A page of thousands of answers must cost the
        // capped projection's bytes, not the whole graph payload.
        $this->assertSame(101, $held['anilist_id'] ?? null, 'projection carries anilist_id');
        $this->assertSame(1, $held['mal_id'] ?? null, 'projection carries mal_id');
        $this->assertSame('T1', $held['title_romaji'] ?? null, 'projection carries flattened title');
        $this->assertArrayNotHasKey('id', $held, 'raw AniList id key must never enter the memo');
        $this->assertArrayNotHasKey('idMal', $held, 'raw MAL id key must never enter the memo');
        $this->assertArrayNotHasKey('title', $held, 'raw nested title object must never enter the memo');
        $this->assertArrayNotHasKey('coverImage', $held, 'raw image object must never enter the memo');
    }

    public function test_an_absent_id_on_the_page_is_a_definitive_miss_and_pops(): void
    {
        $repo = $this->countingRepo(['m1' => 1, 'm2' => 2]);
        $api = new BatchDrainAnsweringApi();
        $api->answers = [
            1 => ['id' => 101, 'idMal' => 1, 'title' => ['romaji' => 'T1']],
        ];
        $logger = new RecordingAniListLogger();
        $plugin = $this->makePlugin($repo, $api, $logger);
        $this->queue($plugin, ['m1', 'm2']);

        $this->invokePrivate($plugin, 'onDrainTick');

        $this->assertSame([[1, 2]], $api->batchCalls, 'the page asked once for both ids');
        $this->assertSame([], $this->getProp($plugin, 'enrichQueue'), 'absence pops both items');
        $this->assertSame(['m1'], array_column($repo->updateCalls, 'id'));
        $misses = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r['level'] === 'debug'
                && str_contains($r['message'], 'no entry found for external ID')
        ));
        $this->assertCount(1, $misses);
        $this->assertSame('m2', $misses[0]['context']['media_item_id'] ?? null);
        $this->assertSame(2, $misses[0]['context']['external_id'] ?? null);
    }

    public function test_a_failed_batch_page_keeps_every_item_queued_and_poisons_nothing(): void
    {
        $repo = $this->countingRepo(['m1' => 1, 'm2' => 2]);
        $api = new BatchDrainThrowingApi();
        $logger = new RecordingAniListLogger();
        $plugin = $this->makePlugin($repo, $api, $logger);
        $this->queue($plugin, ['m1', 'm2']);

        $this->invokePrivate($plugin, 'onDrainTick');

        $this->assertSame(
            ['m1' => true, 'm2' => true],
            $this->getProp($plugin, 'enrichQueue'),
            'a thrown page proved nothing per-id: no item may be popped (ANL-009)'
        );
        $this->assertSame(
            ['m1' => 1, 'm2' => 1],
            $this->getProp($plugin, 'enrichAttempts'),
            "the billed attempt is kept for each item on the page"
        );
        $this->assertSame([], $this->getProp($plugin, 'lookupMemo'), 'a fault is never memoized');

        $pageFaults = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r['level'] === 'warning'
                && str_contains($r['message'], 'batched lookup failed')
        ));
        $this->assertCount(1, $pageFaults, 'the page announces its own failure once');
        $this->assertSame([1, 2], $pageFaults[0]['context']['mal_ids'] ?? null);
        $stays = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'stays queued for bounded retry')
        ));
        $this->assertCount(2, $stays, 'each carried item keeps its own bounded-retry log');

        // The per-item bound still ends LOUDLY (M-ANILIST-15 preserves the law).
        $this->invokePrivate($plugin, 'onDrainTick');
        $this->invokePrivate($plugin, 'onDrainTick');
        $drops = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => str_contains($r['message'], 'dropped after exhausted retries')
        ));
        $this->assertCount(2, $drops, 'both items exhaust at the same bound the single chain used');
        $this->assertSame([], $this->getProp($plugin, 'enrichQueue'), 'loud drops empty the queue');
    }

    public function test_watchlist_write_carries_the_resolved_row_with_zero_refetches(): void
    {
        $repo = new BatchDrainCountingRepo();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'Item m1',
            'type' => 'episode',
            'path' => '/m1.mkv',
            'metadata' => ['mal_id' => 12345, 'anilist_status' => 'PAUSED', 'tmdb_id' => 555],
        ];
        $logger = new RecordingAniListLogger();
        $plugin = $this->makePlugin($repo, null, $logger);

        $this->invokePrivate(
            $plugin,
            'updateWatchlistStatus',
            [12345, 99, 'COMPLETED', ['score' => 9, 'progress' => 24]]
        );

        $this->assertSame(
            0,
            $repo->findByIdCalls,
            'the row the resolve already fetched IS the write input (phlix-anilist-018)'
        );
        $this->assertCount(1, $repo->byMetadataCalls);
        $this->assertCount(1, $repo->updateCalls);
        $written = $repo->updateCalls[0]['data']['metadata_json'] ?? null;
        $this->assertTrue(is_array($written), 'the write must land a metadata array');
        $this->assertSame('COMPLETED', $written['anilist_status'] ?? null);
        $this->assertSame(12345, $written['mal_id'] ?? null, 'foreign and identity keys survive');
        $this->assertSame(555, $written['tmdb_id'] ?? null);
    }

    public function test_the_drain_slice_takes_the_queue_head_page_in_fifo_order(): void
    {
        $ids = [];
        $map = [];
        for ($i = 1; $i <= AniListApi::MAX_BATCH_IDS + 10; $i++) {
            $ids[] = 'm' . $i;
            $map['m' . $i] = $i;
        }
        $repo = $this->countingRepo($map);
        $api = new BatchDrainAnsweringApi();
        $plugin = $this->makePlugin($repo, $api, new RecordingAniListLogger());
        $this->queue($plugin, $ids);

        $this->invokePrivate($plugin, 'onDrainTick');

        $this->assertSame(
            [range(1, AniListApi::MAX_BATCH_IDS)],
            $api->batchCalls,
            'one tick dials exactly the head page, in queue order'
        );
        $this->assertSame(
            array_slice($ids, AniListApi::MAX_BATCH_IDS),
            array_keys($this->getProp($plugin, 'enrichQueue')),
            'the tail of the backlog keeps its FIFO order for the next tick '
            . '(phlix-anilist-038: the head slice is taken without array_keys '
            . 'walking the whole backlog)'
        );
    }

    public function test_the_lookup_memo_evicts_beyond_its_cap_in_lru_order(): void
    {
        $cap = $this->memoCap();
        $page = AniListApi::MAX_BATCH_IDS;
        $total = $cap + 2 * $page;
        $ids = [];
        $map = [];
        for ($i = 1; $i <= $total; $i++) {
            $ids[] = 'm' . $i;
            $map['m' . $i] = $i;
        }
        $repo = $this->countingRepo($map);
        $api = new BatchDrainAnsweringApi();
        $plugin = $this->makePlugin($repo, $api, new RecordingAniListLogger());
        $this->queue($plugin, $ids);

        // Enough ticks to memoize cap + page answers while the cycle is still
        // running (the queue still has a page left, so the dry-queue reset has
        // not fired and what is under test is retention WITHIN the cycle).
        $ticks = intdiv($cap, $page) + 1;
        for ($t = 0; $t < $ticks; $t++) {
            $this->invokePrivate($plugin, 'onDrainTick');
        }

        $this->assertNotSame([], $this->getProp($plugin, 'enrichQueue'), 'the cycle is still running');
        $memo = $this->getProp($plugin, 'lookupMemo');
        $this->assertCount($cap, $memo, 'the memo is held to its cap across a long cycle');
        $this->assertSame(
            range($page + 1, $cap + $page),
            array_keys($memo),
            'eviction drops the least-recently-used head ids in insertion order (phlix-anilist-035)'
        );
    }

    public function test_a_memo_read_refreshes_the_entry_lru_rank(): void
    {
        $cap = $this->memoCap();
        $seed = [];
        for ($i = 1; $i <= $cap; $i++) {
            $seed[$i] = ['anilist_id' => 100 + $i, 'mal_id' => $i, 'title_romaji' => 'T' . $i];
        }
        $repo = $this->countingRepo(['mX' => $cap + 1]);
        $api = new BatchDrainAnsweringApi();
        $plugin = $this->makePlugin($repo, $api, new RecordingAniListLogger());
        $this->setProp($plugin, 'lookupMemo', $seed);

        // Reading the LRU head through the normal lookup path must not dial and
        // must move the entry to the tail.
        $hit = $this->invokePrivate($plugin, 'lookupAniListMetadata', [1]);
        $this->assertSame($seed[1], $hit, 'a memo hit answers unchanged');
        $this->assertSame(0, $api->singleLookups, 'a memo hit never re-dials');

        // Called directly (not via onDrainTick): the dry-queue law clears the
        // memo once the cycle ends, and what is under test is retention while
        // the cycle still runs. One new answer pushes the memo past the cap.
        $this->invokePrivate($plugin, 'drainEnrichmentBatch', [['mX']]);

        $memo = $this->getProp($plugin, 'lookupMemo');
        $this->assertCount($cap, $memo, 'the new entry was paid for by one eviction');
        $this->assertArrayHasKey(1, $memo, 'the just-read entry survives: reads keep LRU rank');
        $this->assertArrayNotHasKey(2, $memo, 'the least-recently-used head pays for the new entry');
        $this->assertSame($cap + 1, array_key_last($memo), 'the new answer sits at the LRU tail');
    }

    public function test_items_sharing_a_mal_id_coalesce_onto_one_memo_entry(): void
    {
        $repo = $this->countingRepo(['m1' => 7, 'm2' => 7]);
        $api = new BatchDrainAnsweringApi();
        $plugin = $this->makePlugin($repo, $api, new RecordingAniListLogger());

        // Direct call: the cap must not disturb the established coalescing —
        // one shared id rides the page once and lands one memo entry.
        $this->invokePrivate($plugin, 'drainEnrichmentBatch', [['m1', 'm2']]);

        $this->assertSame([[7]], $api->batchCalls, 'the shared id rides the page exactly once');
        $this->assertSame(
            ['m1', 'm2'],
            array_column($repo->updateCalls, 'id'),
            'both items enriched from the one answer'
        );
        $memo = $this->getProp($plugin, 'lookupMemo');
        $this->assertCount(1, $memo, 'shared ids coalesce onto one memo entry');
        $this->assertSame(107, $memo[7]['anilist_id'] ?? null);
    }
}

/**
 * Drain timer sealed to a recorder; the budget ledger is pinned off so the
 * dial path stays deterministic (same posture as AniListDrainGateTest).
 */
final class BatchDrainSpyPlugin extends AniListPlugin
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
 * Transport double: any real POST means the tested code escaped the double.
 */
final class BatchDrainUnusedHttp implements HttpClientInterface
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
 * Batch-capable AniList double. The batch method is the ONLY dial the drain
 * may use now; single lookups are counted separately so a fall-back to the
 * per-id chain is visible as a law break.
 */
class BatchDrainAnsweringApi extends AniListApi
{
    public int $lookups = 0;
    public int $singleLookups = 0;

    /** @var list<list<int>> */
    public array $batchCalls = [];

    /** @var array<int, array<string, mixed>> when non-empty, ONLY these ids are answered */
    public array $answers = [];

    public function __construct()
    {
        parent::__construct(new BatchDrainUnusedHttp(), 'test-token', new NullLogger());
    }

    /**
     * @return array<string, mixed>
     */
    public function getMediaByMalId(int $malId): array
    {
        $this->singleLookups++;

        return self::fakeEntry($malId);
    }

    /**
     * @param array<array-key, mixed> $malIds
     *
     * @return array<int, array<array-key, mixed>>
     */
    public function getMediaByMalIds(array $malIds): array
    {
        $this->lookups++;
        $ids = [];
        foreach ($malIds as $malId) {
            if (is_int($malId) === true) {
                $ids[] = $malId;
            }
        }
        $this->batchCalls[] = $ids;

        $entries = [];
        foreach ($ids as $malId) {
            if ($this->answers !== [] && array_key_exists($malId, $this->answers) === false) {
                continue;
            }
            $entries[$malId] = $this->answers[$malId] ?? self::fakeEntry($malId);
        }

        return $entries;
    }

    /**
     * @return array<string, mixed>
     */
    public static function fakeEntry(int $malId): array
    {
        return [
            'id' => 100 + $malId,
            'idMal' => $malId,
            'title' => ['romaji' => 'T' . $malId],
        ];
    }
}

final class BatchDrainThrowingApi extends BatchDrainAnsweringApi
{
    /**
     * @param array<array-key, mixed> $malIds
     *
     * @return array<int, array<array-key, mixed>>
     */
    public function getMediaByMalIds(array $malIds): array
    {
        throw new AniListApiException('boom');
    }
}

/**
 * Row-read counter: findById is the only way the enrichment chain can look at
 * a row, so its count pins the carry-through law directly.
 */
final class BatchDrainCountingRepo extends ItemRepository
{
    public int $findByIdCalls = 0;

    /**
     * @return array<string, mixed>|null
     */
    public function findById(string $id): ?array
    {
        $this->findByIdCalls++;

        return parent::findById($id);
    }
}
