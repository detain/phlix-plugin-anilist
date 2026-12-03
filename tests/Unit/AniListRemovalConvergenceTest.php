<?php

/**
 * S-anilist-37 (phlix-anilist-050): removal convergence for deleted upstream
 * entries.
 *
 * A fully covered FULL walk has seen the complete upstream set, so a local
 * stamp whose AniList/MAL identity the walk never witnessed is retracted —
 * but ONLY then. Delta walks answer changes only, capped walks and API-faulted
 * walks are partial, and absence from any of them proves nothing, so they must
 * never sweep. The sweep runs after the S-17 cursor store, adds no pacing, and
 * degrades through the latched-warning family when the host lacks (or faults)
 * the metadata set-lookup seam. Identity and score fields survive; the merged
 * blob only loses the named `anilist_status` key, because an empty incoming
 * value still never clears anything (the removal law lives in the explicit
 * clearKeys arm of the merge).
 *
 * Single-file law (S-anilist-16): every double this file shapes lives in this
 * file; nothing here depends on another test file's classes.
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

final class AniListRemovalConvergenceTest extends TestCase
{
    /** The synced-status list the sweep enumerates candidates with (plan law). */
    private const SYNC_STATUSES = ['CURRENT', 'COMPLETED', 'PLANNING', 'PAUSED', 'DROPPED'];

    /** @var list<string> scratch dirs created by this test class */
    private array $scratchDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->scratchDirs as $dir) {
            $this->rrmdir($dir);
        }
        $this->scratchDirs = [];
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

    private function newScratchDir(): string
    {
        $dir = sys_get_temp_dir() . '/anilist-s37-' . bin2hex(random_bytes(6));
        $this->scratchDirs[] = $dir;

        return $dir;
    }

    /**
     * @param array<string, list<array<string, mixed>>> $entriesByStatus
     */
    private function api(array $entriesByStatus = []): RemovalListApi
    {
        return new RemovalListApi($entriesByStatus);
    }

    /**
     * @return NullLogger&object{records: list<array{0: string, 1: string, 2: array<string, mixed>}>}
     */
    private function recorder(): object
    {
        return new class extends NullLogger {
            /** @var list<array{0: string, 1: string, 2: array<string, mixed>}> */
            public array $records = [];

            public function debug(string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['debug', (string) $message, $context];
            }

            public function info(string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['info', (string) $message, $context];
            }

            public function warning(string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['warning', (string) $message, $context];
            }

            public function error(string|\Stringable $message, array $context = []): void
            {
                $this->records[] = ['error', (string) $message, $context];
            }
        };
    }

    /**
     * @param class-string<RemovalScratchSpyPlugin> $class
     */
    private function plugin(
        RemovalListApi $api,
        string $dir,
        ?object $logger = null,
        ?ItemRepository $repo = null,
        string $class = RemovalScratchSpyPlugin::class
    ): RemovalScratchSpyPlugin {
        $plugin = new $class($dir);
        $set = function (string $n, mixed $v) use ($plugin): void {
            $r = new \ReflectionProperty(AniListPlugin::class, $n);
            $r->setValue($plugin, $v);
        };
        $set('settings', new AniListSettings(accessToken: 'test-token', username: 'removal-user', syncEnabled: true));
        $set('enabled', true);
        $set('api', $api);
        $set('logger', $logger ?? new NullLogger());
        $set('itemRepository', $repo ?? new ItemRepository());

        return $plugin;
    }

    private function runWalk(AniListPlugin $plugin): void
    {
        (new \ReflectionMethod($plugin, 'syncWatchlistFromAniList'))->invoke($plugin);
    }

    private function convergeDirect(AniListPlugin $plugin): void
    {
        (new \ReflectionMethod($plugin, 'convergeRemovedEntries'))->invoke($plugin);
    }

    private function storeCursor(AniListPlugin $plugin, int $watermark): bool
    {
        return (bool) (new \ReflectionMethod($plugin, 'storeSyncCursor'))->invoke($plugin, $watermark);
    }

    private function readCursorOf(AniListPlugin $plugin): ?int
    {
        $value = (new \ReflectionMethod($plugin, 'readSyncCursor'))->invoke($plugin);

        if ($value !== null && !is_int($value)) {
            $this->fail('readSyncCursor() must return ?int, got ' . get_debug_type($value));
        }

        return $value;
    }

    private function cursorIsFresh(?int $cursor): bool
    {
        $raw = (new \ReflectionClass(AniListPlugin::class))->getConstant('WATERMARK_SKEW_MARGIN_SEC');
        $margin = is_int($raw) ? $raw : 0;
        $edge = time() - $margin;

        return is_int($cursor) && $cursor >= $edge - 2 && $cursor <= $edge + 2;
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    private function stampedRow(string $id, array $metadata): array
    {
        return ['id' => $id, 'name' => 'Item ' . $id, 'type' => 'episode', 'path' => '/media/' . $id, 'metadata' => $metadata];
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(int $anilistId, int $malId): array
    {
        return ['score' => 8, 'progress' => 2, 'media' => ['id' => $anilistId, 'idMal' => $malId]];
    }

    /**
     * @param list<array{0: string, 1: string, 2: array<string, mixed>}> $records
     *
     * @return list<array{0: string, 1: string, 2: array<string, mixed>}>
     */
    private function recordsLike(array $records, string $level, string $needle): array
    {
        return array_values(array_filter(
            $records,
            static fn (array $r): bool => $r[0] === $level && str_contains($r[1], $needle)
        ));
    }

    /**
     * @param ItemRepository $repo
     *
     * @return list<array<mixed, mixed>> metadata blobs written for that id
     *                                     (host shapes are guarded per read)
     */
    private function writtenBlobsFor(ItemRepository $repo, string $id): array
    {
        $blobs = [];
        foreach ($repo->updateCalls as $call) {
            if ($call['id'] === $id && is_array($call['data']['metadata_json'] ?? null)) {
                $blobs[] = $call['data']['metadata_json'];
            }
        }

        return $blobs;
    }

    /**
     * @param ItemRepository $repo
     *
     * @return list<string>
     */
    private function setDialFields(ItemRepository $repo): array
    {
        return array_map(static fn (array $dial): string => $dial['field'], $repo->byMetadataSetCalls);
    }

    public function test_full_walk_clears_the_status_of_a_row_it_never_witnessed(): void
    {
        $dir = $this->newScratchDir();
        $repo = new ItemRepository();
        $repo->rows['ghost'] = $this->stampedRow('ghost', [
            'anilist_status' => 'CURRENT',
            'anilist_id' => 777,
            'anilist_score' => 8,
            'tmdb_id' => 555,
        ]);
        $logger = $this->recorder();
        $plugin = $this->plugin($this->api(), $dir, $logger, $repo);

        $this->runWalk($plugin);

        // The removal write keeps every other key and drops ONLY the status.
        $blobs = $this->writtenBlobsFor($repo, 'ghost');
        $this->assertCount(1, $blobs, 'exactly the sweep writes the ghost row');
        $this->assertArrayNotHasKey('anilist_status', $blobs[0]);
        $this->assertSame(777, $blobs[0]['anilist_id'], 'the identity cache survives removal');
        $this->assertSame(8, $blobs[0]['anilist_score'], 'the score survives removal');
        $this->assertSame(555, $blobs[0]['tmdb_id'], 'foreign namespaces are untouched');

        $converged = $this->recordsLike($logger->records, 'info', 'removed watchlist entries converged');
        $this->assertCount(1, $converged);
        $this->assertSame(1, $converged[0][2]['count']);

        $perRemoval = $this->recordsLike($logger->records, 'debug', 'mirrored watchlist status cleared');
        $this->assertCount(1, $perRemoval);
        $this->assertSame('ghost', $perRemoval[0][2]['media_item_id']);
        $this->assertNull($perRemoval[0][2]['mal_id']);
        $this->assertSame(777, $perRemoval[0][2]['anilist_id']);
    }

    public function test_a_row_the_walk_witnessed_by_mal_id_is_never_retracted(): void
    {
        $dir = $this->newScratchDir();
        $repo = new ItemRepository();
        $repo->rows['bound'] = $this->stampedRow('bound', [
            'anilist_status' => 'PLANNING',
            'anilist_id' => 101,
            'mal_id' => 5,
        ]);
        $logger = $this->recorder();
        $api = $this->api(['CURRENT' => [$this->entry(101, 5)]]);
        $plugin = $this->plugin($api, $dir, $logger, $repo);

        $this->runWalk($plugin);

        // The walk's own authoritative stamp moved the status; the sweep added
        // no removal write after it (the only removal shape is a blob WITHOUT
        // an anilist_status key).
        $blobs = $this->writtenBlobsFor($repo, 'bound');
        $this->assertNotEmpty($blobs, 'the walk stamps the witnessed row');
        foreach ($blobs as $blob) {
            $this->assertArrayHasKey('anilist_status', $blob, 'no removal write may touch a witnessed row');
        }
        $this->assertSame('CURRENT', $blobs[count($blobs) - 1]['anilist_status']);
        $this->assertSame([], $this->recordsLike($logger->records, 'info', 'removed watchlist entries converged'));
    }

    public function test_survival_by_anilist_id_when_the_local_mal_binding_is_stale(): void
    {
        $dir = $this->newScratchDir();
        $repo = new ItemRepository();
        $repo->rows['drifted'] = $this->stampedRow('drifted', [
            'anilist_status' => 'CURRENT',
            'anilist_id' => 101,
            'mal_id' => 5,
        ]);
        $logger = $this->recorder();
        // Upstream the entry now binds MAL 600; the LOCAL row still carries the
        // stale 5. Neither the mal_id survive-check nor any walk write applies
        // — only the anilist_id witness can save it.
        $api = $this->api(['CURRENT' => [$this->entry(101, 600)]]);
        $plugin = $this->plugin($api, $dir, $logger, $repo);

        $this->runWalk($plugin);

        $this->assertSame([], $this->writtenBlobsFor($repo, 'drifted'));
        // The sweep really enumerated candidates (one anilist_status dial, no
        // retraction) — proving this is a survival, not a skipped sweep.
        $statusDials = array_values(array_filter(
            $repo->byMetadataSetCalls,
            static fn (array $dial): bool => $dial['field'] === 'anilist_status'
        ));
        $this->assertCount(1, $statusDials);
        $this->assertSame(self::SYNC_STATUSES, $statusDials[0]['values']);
        $this->assertSame([], $this->recordsLike($logger->records, 'info', 'removed watchlist entries converged'));
    }

    public function test_a_stamp_without_any_identity_is_left_as_found(): void
    {
        $dir = $this->newScratchDir();
        $repo = new ItemRepository();
        $repo->rows['bare'] = $this->stampedRow('bare', ['anilist_status' => 'DROPPED']);
        $logger = $this->recorder();
        $plugin = $this->plugin($this->api(), $dir, $logger, $repo);

        $this->runWalk($plugin);

        // The plan's "absent from the full walk" is a predicate over entries
        // the walk CAN identify; a stamp with no identity at all cannot be
        // proven absent, so it must not be cleared.
        $this->assertSame([], $repo->updateCalls);
        $left = $this->recordsLike($logger->records, 'debug', 'left an unverifiable stamped row');
        $this->assertCount(1, $left);
        $this->assertSame('bare', $left[0][2]['media_item_id']);
        $this->assertSame([], $this->recordsLike($logger->records, 'info', 'removed watchlist entries converged'));
    }

    public function test_delta_walks_never_sweep(): void
    {
        $dir = $this->newScratchDir();
        $repo = new ItemRepository();
        $repo->rows['ghost'] = $this->stampedRow('ghost', ['anilist_status' => 'CURRENT', 'anilist_id' => 777]);
        $logger = $this->recorder();
        $api = $this->api();
        $plugin = $this->plugin($api, $dir, $logger, $repo);

        $this->assertTrue($this->storeCursor($plugin, time() - 300), 'a trusted cursor makes the next walk a delta');

        $this->runWalk($plugin);

        $this->assertNotNull($api->lastUpdatedAtGe, 'the walk dialled the delta wire');
        $this->assertNotContains('anilist_status', $this->setDialFields($repo), 'delta absence proves nothing — no sweep dial');
        $this->assertSame([], $repo->updateCalls);
        $this->assertSame([], $this->recordsLike($logger->records, 'info', 'removed watchlist entries converged'));
    }

    public function test_partial_walks_never_sweep_and_hold_the_cursor(): void
    {
        $dir = $this->newScratchDir();
        $repo = new ItemRepository();
        $repo->rows['ghost'] = $this->stampedRow('ghost', ['anilist_status' => 'CURRENT', 'anilist_id' => 777]);
        $logger = $this->recorder();
        $api = $this->api();
        $api->failAtPage = 1;
        $plugin = $this->plugin($api, $dir, $logger, $repo);

        $this->runWalk($plugin);

        $this->assertSame(
            [],
            $this->recordsLike($logger->records, 'info', 'removed watchlist entries converged'),
            'an API-faulted walk is partial — its pages are not proof of absence'
        );
        $this->assertNotContains('anilist_status', $this->setDialFields($repo));
        $this->assertNull($this->readCursorOf($plugin), 'the S-17 cursor law is unmoved by the sweep');
        $this->assertSame([], $repo->updateCalls);
    }

    public function test_missing_seam_degrades_once_and_the_cursor_law_holds(): void
    {
        $dir = $this->newScratchDir();
        $repo = new ItemRepository();
        $repo->rows['ghost'] = $this->stampedRow('ghost', ['anilist_status' => 'CURRENT', 'anilist_id' => 777]);
        $logger = $this->recorder();
        $plugin = $this->plugin($this->api(), $dir, $logger, $repo, RemovalNoSeamPlugin::class);

        $this->runWalk($plugin);

        $this->assertTrue(
            $this->cursorIsFresh($this->readCursorOf($plugin)),
            'a seam-less host must not stop the cursor from advancing'
        );
        $this->assertSame([], $repo->updateCalls, 'the sweep cannot enumerate — nothing is cleared');
        $this->assertCount(1, $this->recordsLike($logger->records, 'warning', 'set-lookup seam is unavailable'));

        // The warn-once latch spans repeated attempts within the enable cycle.
        $this->convergeDirect($plugin);
        $this->convergeDirect($plugin);
        $this->assertCount(
            1,
            $this->recordsLike($logger->records, 'warning', 'set-lookup seam is unavailable'),
            'the degrade is reported once per enable cycle, never per walk'
        );
    }

    public function test_a_faulted_sweep_degrades_and_the_cursor_is_still_stored(): void
    {
        $dir = $this->newScratchDir();
        $repo = new ItemRepository();
        $logger = $this->recorder();
        $plugin = $this->plugin($this->api(), $dir, $logger, $repo, RemovalFaultPlugin::class);

        $this->runWalk($plugin);

        $this->assertTrue($this->cursorIsFresh($this->readCursorOf($plugin)));
        $this->assertNotEmpty($this->recordsLike($logger->records, 'info', 'watchlist sync completed'));
        $this->assertNotEmpty($this->recordsLike($logger->records, 'warning', 'convergence failed'));

        $this->convergeDirect($plugin);
        $this->assertCount(
            1,
            $this->recordsLike($logger->records, 'warning', 'convergence failed'),
            'a fault is a degrade reported once per cycle — the tick never sees the throw'
        );
    }

    public function test_a_clean_full_walk_without_removals_is_silent(): void
    {
        $dir = $this->newScratchDir();
        $repo = new ItemRepository();
        $logger = $this->recorder();
        $plugin = $this->plugin($this->api(), $dir, $logger, $repo);

        $this->runWalk($plugin);

        $this->assertSame([], $this->recordsLike($logger->records, 'info', 'removed watchlist entries converged'));
        $this->assertSame([], $this->recordsLike($logger->records, 'debug', 'mirrored watchlist status cleared'));
        $this->assertSame([], $this->recordsLike($logger->records, 'debug', 'left an unverifiable stamped row'));
        $this->assertSame([], $this->recordsLike($logger->records, 'warning', 'convergence'));
    }

    public function test_the_sweep_adds_no_pacing_to_the_walk(): void
    {
        $dir = $this->newScratchDir();
        $repo = new ItemRepository();
        $api = $this->api(['CURRENT' => [$this->entry(101, 5)]]);
        $plugin = $this->plugin($api, $dir, new NullLogger(), $repo);

        $this->runWalk($plugin);

        // The S-17 pacing pin's exact shape: four status gaps, nothing else —
        // the sweep must never enter the pacing surface.
        $this->assertSame([0.7, 0.7, 0.7, 0.7], $plugin->sleeps);
        $this->assertSame(5, $api->listCalls);
    }

    public function test_a_row_moved_upstream_to_an_unsynced_status_loses_the_mirrored_stamp(): void
    {
        $dir = $this->newScratchDir();
        $repo = new ItemRepository();
        // REPEATING is deliberately not synced: the mirror only ever asserts
        // the five statuses it walks, so a stamp whose entry moved to an
        // unsynced status is a removal from the walked set — the honest edge
        // of the plan's scope (anilist_status only, identity retained).
        $repo->rows['repeater'] = $this->stampedRow('repeater', [
            'anilist_status' => 'COMPLETED',
            'anilist_id' => 8888,
            'mal_id' => 9999,
        ]);
        $logger = $this->recorder();
        $api = $this->api(['CURRENT' => [$this->entry(101, 5)]]);
        $plugin = $this->plugin($api, $dir, $logger, $repo);

        $this->runWalk($plugin);

        $blobs = $this->writtenBlobsFor($repo, 'repeater');
        $this->assertCount(1, $blobs);
        $this->assertArrayNotHasKey('anilist_status', $blobs[0]);
        $this->assertSame(8888, $blobs[0]['anilist_id']);
        $this->assertSame(9999, $blobs[0]['mal_id']);
        $converged = $this->recordsLike($logger->records, 'info', 'removed watchlist entries converged');
        $this->assertCount(1, $converged);
        $this->assertSame(1, $converged[0][2]['count']);
    }

    public function test_explicit_clear_keys_are_the_only_way_a_merge_deletes(): void
    {
        $plugin = $this->plugin($this->api(), $this->newScratchDir());
        $merge = new \ReflectionMethod($plugin, 'gapFillMerge');

        $existing = ['anilist_status' => 'CURRENT', 'tmdb_id' => 5];

        $this->assertSame(
            ['tmdb_id' => 5],
            $merge->invoke($plugin, $existing, [], false, ['anilist_status']),
            'the named key is removed and every other key survives intact'
        );

        // The never-clear law: an empty incoming value contributes nothing AND
        // removes nothing, in either authority mode.
        $this->assertSame(
            $existing,
            $merge->invoke($plugin, $existing, ['anilist_status' => null]),
            'a null incoming value never clears the stored status'
        );
        $this->assertSame(
            $existing,
            $merge->invoke($plugin, $existing, ['anilist_status' => ''], true),
            'an empty-string incoming value never clears even under incoming authority'
        );

        // A clearKey naming nothing is an identity merge — the writer's
        // no-op guard downstream must see no change.
        $this->assertSame(
            $existing,
            $merge->invoke($plugin, $existing, [], false, ['ghost']),
            'naming a key the row never carried changes nothing'
        );

        // Gap-fill authority is untouched by the new arm.
        $this->assertSame(
            $existing,
            $merge->invoke($plugin, $existing, ['anilist_status' => 'DROPPED']),
            'gap-fill still preserves the stored status against an incoming value'
        );
    }

    public function test_metadata_writer_reports_whether_it_actually_wrote(): void
    {
        $dir = $this->newScratchDir();
        $repo = new ItemRepository();
        $repo->rows['r1'] = $this->stampedRow('r1', []);
        $logger = $this->recorder();
        $plugin = $this->plugin($this->api(), $dir, $logger, $repo);
        $write = new \ReflectionMethod($plugin, 'updateMediaItemMetadata');

        $this->assertTrue(
            (bool) $write->invoke($plugin, 'r1', ['k' => 'v'], false, null, []),
            'a real write answers true'
        );
        $this->assertFalse(
            (bool) $write->invoke($plugin, 'r1', ['k' => 'v'], false, ['k' => 'v'], []),
            'an identity merge answers false — the sweep counts on this, never assumes'
        );
        $this->assertFalse(
            (bool) $write->invoke($plugin, 'r1', [], false, ['k' => 'v'], ['ghost']),
            'a clearKey naming nothing answers false'
        );
        $this->assertFalse(
            (bool) $write->invoke($plugin, 'missing', ['k' => 'v'], false, null, []),
            'a row the host cannot find answers false'
        );

        $repo->failIds[] = 'r1';
        $this->assertFalse(
            (bool) $write->invoke($plugin, 'r1', ['z' => 9], false, ['k' => 'v'], []),
            'a host fault answers false, never a throw'
        );
        $this->assertNotEmpty($this->recordsLike($logger->records, 'error', 'failed to persist media item metadata'));
    }
}

/** HTTP dial would-be stand-in: the double below overrides every real call. */
final class RemovalUnusedHttp implements HttpClientInterface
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
 * List-walk double serving short (complete) pages per status; viewer() is the
 * paired account so the walk reaches the loop, not the pairing gate.
 */
final class RemovalListApi extends AniListApi
{
    public int $listCalls = 0;

    public ?int $lastUpdatedAtGe = null;

    public int $failAtPage = 0;

    /** @var array<string, list<array<string, mixed>>> */
    private array $entriesByStatus;

    /**
     * @param array<string, list<array<string, mixed>>> $entriesByStatus
     */
    public function __construct(array $entriesByStatus)
    {
        parent::__construct(new RemovalUnusedHttp(), 'test-token', new NullLogger());
        $this->entriesByStatus = $entriesByStatus;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function viewer(): array
    {
        return ['id' => 7, 'name' => 'removal-user'];
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    public function getUserAnimeList(string $username, ?string $status = null, int $page = 1, int $perPage = 50, ?int $updatedAtGe = null): array
    {
        $this->listCalls++;
        $this->lastUpdatedAtGe = $updatedAtGe;
        if ($this->failAtPage !== 0 && $page >= $this->failAtPage) {
            throw new AniListApiException('fixture dial failure');
        }

        return $this->entriesByStatus[$status ?? ''] ?? [];
    }
}

/** Timer-seam spy whose election/cursor lives in a scratch temp-fs seam. */
class RemovalScratchSpyPlugin extends AniListPlugin
{
    /** @var list<float> */
    public array $sleeps = [];

    public function __construct(private string $removalDir)
    {
        parent::__construct();
    }

    protected function pageSleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
    }

    protected function syncLockDir(): string
    {
        return $this->removalDir;
    }

    protected function budgetSlotPath(): ?string
    {
        return null;
    }
}

/** Host without the requested set-lookup seam (the release-matrix posture). */
final class RemovalNoSeamPlugin extends RemovalScratchSpyPlugin
{
    /**
     * @param list<string> $statuses
     */
    protected function hostSetLookupByStatuses(array $statuses): ?array
    {
        return null;
    }
}

/** Host whose seam throws mid-enumeration. */
final class RemovalFaultPlugin extends RemovalScratchSpyPlugin
{
    /**
     * @param list<string> $statuses
     */
    protected function hostSetLookupByStatuses(array $statuses): ?array
    {
        throw new \RuntimeException('simulated host enumeration fault');
    }
}
