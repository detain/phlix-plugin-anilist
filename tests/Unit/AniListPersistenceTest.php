<?php

/**
 * AniList persistence + enrichment consequence tests.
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
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * These assert CONSEQUENCES of the fix, not mere resolvability:
 *  - enrichment persists through the REAL {@see ItemRepository::update()} with a
 *    `metadata_json` gap-fill payload that never clobbers existing fields;
 *  - a write failure is LOGGED at error level (not silently swallowed);
 *  - `MediaItemAdded` enqueues for throttled draining and does NOT call AniList
 *    inline (no per-item scan flood);
 *  - the drain path is what actually performs the enrichment write.
 */
final class AniListPersistenceTest extends TestCase
{
    /**
     * @param array<string, mixed>|null $entry AniList Media entry returned by the API
     */
    private function makePlugin(
        ItemRepository $repo,
        ?array $entry,
        LoggerInterface $logger,
        bool $autoMatch = true,
    ): AniListPlugin {
        $http = new class ($entry) implements HttpClientInterface {
            /** @param array<string, mixed>|null $entry */
            public function __construct(private ?array $entry)
            {
            }

            public function post(string $url, array $data, array $headers = []): array
            {
                // The batched drain (phlix-anilist-017) dials the id page;
                // single lookups keep answering through the Media shape.
                if (
                    is_string($data['query'] ?? null) === true
                    && str_contains($data['query'], 'idMal_in') === true
                ) {
                    return ['data' => ['Page' => ['media' => $this->entry === null ? [] : [$this->entry]]]];
                }

                return ['data' => ['Media' => $this->entry]];
            }

            public function get(string $url, array $params = [], array $headers = []): array
            {
                return [];
            }
        };

        $api = new AniListApi($http, 'manual-pat', new NullLogger());

        $settings = new AniListSettings(
            accessToken: 'manual-pat',
            username: 'someuser',
            autoMatch: $autoMatch,
        );

        $ref = new \ReflectionClass(new class extends AniListPlugin {
            public function __construct()
            {
                // no-op: wiring happens through reflection in the harness
            }

            protected function budgetSlotPath(): ?string
            {
                return null;
            }
        });
        /** @var AniListPlugin $plugin */
        $plugin = $ref->newInstanceWithoutConstructor();

        $this->setProp($plugin, 'settings', $settings);
        $this->setProp($plugin, 'enabled', true);
        $this->setProp($plugin, 'itemRepository', $repo);
        $this->setProp($plugin, 'api', $api);
        $this->setProp($plugin, 'logger', $logger);

        return $plugin;
    }

    /**
     * Reflection walker: the harness builds ledgerless subclasses of
     * AniListPlugin, and the plain ReflectionProperty-on-object
     * constructor does not resolve parent privates on a subclass instance
     * — anchor on the declaring class and walk up (same idiom as
     * AniListPeriodicSyncTest's spy helpers).
     */
    private function setProp(object $obj, string $name, mixed $value): void
    {
        $this->reflectionProperty($obj, $name)->setValue($obj, $value);
    }

    private function getProp(object $obj, string $name): mixed
    {
        return $this->reflectionProperty($obj, $name)->getValue($obj);
    }

    private function reflectionProperty(object $obj, string $name): \ReflectionProperty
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

    private function invoke(object $obj, string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod($obj, $method);
        $m->setAccessible(true);

        return $m->invoke($obj, ...$args);
    }

    public function test_enrichment_persists_through_real_update_with_metadata_json_payload(): void
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'Cowboy Bebop',
            'type' => 'episode',
            'path' => '/x.mkv',
            'metadata' => [
                'mal_id' => 1,
                'title_romaji' => 'Existing Title',
            ],
        ];

        $entry = [
            'id' => 99,
            'idMal' => 1,
            'title' => ['romaji' => 'Overwritten Romaji', 'english' => 'Cowboy Bebop'],
            'averageScore' => 85,
            'genres' => ['Action', 'Sci-Fi'],
        ];

        $plugin = $this->makePlugin($repo, $entry, new NullLogger());
        $this->invoke($plugin, 'enrichMediaItem', 'm1');

        $this->assertCount(1, $repo->updateCalls, 'update() must be called exactly once');
        $call = $repo->updateCalls[0];
        $this->assertSame('m1', $call['id']);
        $this->assertArrayHasKey('metadata_json', $call['data'], 'payload must target the metadata_json column');

        $written = $call['data']['metadata_json'];
        $this->assertIsArray($written);

        // Gap-fill: new fields added.
        $this->assertSame(99, $written['anilist_id']);
        $this->assertSame(85, $written['average_score']);
        $this->assertSame(['Action', 'Sci-Fi'], $written['genres']);

        // Merge: existing non-empty fields are NOT clobbered.
        $this->assertSame('Existing Title', $written['title_romaji']);
        $this->assertSame(1, $written['mal_id']);
    }

    public function test_write_failure_is_logged_at_error_level_not_swallowed(): void
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'X',
            'type' => 'episode',
            'path' => '/x.mkv',
            'metadata' => ['mal_id' => 1],
        ];
        $repo->failIds = ['m1']; // update() will throw

        $entry = ['id' => 99, 'idMal' => 1, 'title' => ['romaji' => 'X'], 'averageScore' => 70];

        $logger = new RecordingAniListLogger();
        $plugin = $this->makePlugin($repo, $entry, $logger);

        $this->invoke($plugin, 'enrichMediaItem', 'm1');

        $this->assertTrue(
            $logger->hasRecord('error', 'failed to persist media item metadata'),
            'a write failure must be logged at error level'
        );
    }

    public function test_media_item_added_enqueues_and_does_not_enrich_inline(): void
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'X',
            'type' => 'episode',
            'path' => '/x.mkv',
            'metadata' => ['mal_id' => 1],
        ];

        $entry = ['id' => 99, 'idMal' => 1, 'title' => ['romaji' => 'X'], 'averageScore' => 70];
        $plugin = $this->makePlugin($repo, $entry, new NullLogger());

        $plugin->onMediaItemAdded(new MediaItemAdded('m1', 'lib', '/x.mkv', 'episode'));

        $queue = $this->getProp($plugin, 'enrichQueue');
        $this->assertSame(['m1' => true], $queue, 'the item must be queued');
        $this->assertCount(0, $repo->updateCalls, 'the handler must NOT enrich inline (no scan flood)');
    }

    public function test_auto_match_disabled_does_not_enqueue(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo, null, new NullLogger(), autoMatch: false);

        $plugin->onMediaItemAdded(new MediaItemAdded('m1', 'lib', '/x.mkv', 'episode'));

        $this->assertSame([], $this->getProp($plugin, 'enrichQueue'));
    }

    /**
     * S-anilist-010 / phlix-anilist-009: the metadata write replaces the WHOLE
     * `metadata_json` column with its merged array, so a host row that answers
     * without a decoded `metadata` key (shaped `{metadata_json: string}` — the
     * blob is there but was never hydrated) must REFUSE the merge. Treating the
     * unknown state as empty would rewrite the column from the incoming values
     * alone and clobber the canonical keys the string blob still holds.
     */
    public function test_row_shaped_metadata_json_string_refuses_merge_and_never_clobbers_canonical_keys(): void
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'Cowboy Bebop',
            'type' => 'episode',
            'path' => '/x.mkv',
            // Undecoded blob shape: no `metadata` key at all.
            'metadata_json' => '{"canonical_key":"anime:cowboy-bebop","tmdb_id":7}',
        ];

        $plugin = $this->makePlugin($repo, null, new NullLogger());

        $wrote = $this->invoke($plugin, 'updateMediaItemMetadata', 'm1', ['anilist_id' => 99], false, null, []);

        $this->assertFalse($wrote, 'a row without a decoded metadata array must refuse the merge');
        $this->assertCount(0, $repo->updateCalls, 'the refusal must never reach the host update()');
        $this->assertSame(
            '{"canonical_key":"anime:cowboy-bebop","tmdb_id":7}',
            $repo->rows['m1']['metadata_json'],
            'the untouched row must still carry its canonical keys'
        );
    }

    /**
     * Same refusal on the watchlist carry leg (phlix-anilist-009): a page map
     * row shaped `{id, metadata_json: string}` must not ride into the
     * authoritative overwrite as an assumed-empty baseline.
     */
    public function test_watchlist_write_back_refuses_page_row_without_decoded_metadata(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo, null, new NullLogger());

        /** @var array<int, array<string, mixed>|null> $pageRows */
        $pageRows = [
            12345 => [
                'id' => 'm1',
                'name' => 'X',
                'type' => 'episode',
                'path' => '/x.mkv',
                'metadata_json' => '{"canonical_key":"anime:x","title_romaji":"Keep Me"}',
            ],
        ];

        $this->invoke(
            $plugin,
            'updateWatchlistStatus',
            12345,
            99,
            'CURRENT',
            ['score' => 8, 'progress' => 2],
            $pageRows
        );

        $this->assertCount(
            0,
            $repo->updateCalls,
            'the watchlist overwrite must refuse an undecoded carry, not clobber its canonical keys'
        );
    }

    /**
     * A decoded-EMPTY metadata array is NOT the refusal case: it is a
     * genuinely empty blob (the host hydrated `{}`), and the merge against it
     * proceeds normally — the guard distinguishes "unknown" from "empty".
     */
    public function test_decoded_empty_metadata_array_still_merges_normally(): void
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'X',
            'type' => 'episode',
            'path' => '/x.mkv',
            'metadata' => [],
        ];

        $plugin = $this->makePlugin($repo, null, new NullLogger());

        $wrote = $this->invoke($plugin, 'updateMediaItemMetadata', 'm1', ['anilist_id' => 99], false, null, []);

        $this->assertTrue($wrote, 'a genuinely empty decoded blob merges normally');
        $this->assertCount(1, $repo->updateCalls);
        $this->assertSame(99, $repo->updateCalls[0]['data']['metadata_json']['anilist_id']);
    }

    public function test_drain_performs_the_enrichment_write(): void
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'X',
            'type' => 'episode',
            'path' => '/x.mkv',
            'metadata' => ['mal_id' => 1],
        ];

        $entry = ['id' => 99, 'idMal' => 1, 'title' => ['romaji' => 'X'], 'averageScore' => 70];
        $plugin = $this->makePlugin($repo, $entry, new NullLogger());

        $this->setProp($plugin, 'enrichQueue', ['m1' => true]);
        $this->invoke($plugin, 'onDrainTick');

        $this->assertSame([], $this->getProp($plugin, 'enrichQueue'), 'the item must be popped');
        $this->assertCount(1, $repo->updateCalls, 'draining must persist the enrichment');
        $metadata = $repo->updateCalls[0]['data']['metadata_json'];
        if (!is_array($metadata)) {
            $this->fail('the persisted metadata_json column must be an array');
        }

        $this->assertSame(99, $metadata['anilist_id']);
    }

    /**
     * S-anilist-027 / phlix-anilist-003: the enrichment projection is merged
     * into the TOP LEVEL of metadata_json under the HOST's own canonical key
     * names (`genres`, `description`, `season`, ...) — not under an
     * `anilist_*` namespace — so those keys survive an uninstall as live
     * library data. The README's Uninstall section enumerates exactly this
     * footprint; this test pins the set it must enumerate. If
     * buildMetadataFromEntry gains, drops or renames a key, the merge may
     * write a different footprint than the README promises and this
     * assertion fails first.
     */
    public function test_gap_fill_merge_writes_exactly_the_pinned_canonical_key_set(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo, null, new NullLogger());

        // Maximally populated raw entry: every projection field non-empty, so
        // the merge is offered every key it could ever be asked to write
        // (an EMPTY incoming value never contributes — that half is pinned
        // by the removal-law tests, not here).
        $entry = [
            'id' => 99,
            'idMal' => 1,
            'title' => ['romaji' => 'R', 'english' => 'E', 'native' => 'N'],
            'description' => 'A synopsis.',
            'averageScore' => 85,
            'popularity' => 1000,
            'favourites' => 5,
            'genres' => ['Action'],
            'format' => 'TV',
            'status' => 'FINISHED',
            'episodes' => 12,
            'duration' => 24,
            'chapters' => 3,
            'volumes' => 2,
            'season' => 'WINTER',
            'seasonYear' => 1998,
            'coverImage' => ['large' => 'https://cdn.example/cover.png', 'extraLarge' => 'https://cdn.example/cover-xl.png'],
            'bannerImage' => 'https://cdn.example/banner.png',
            'startDate' => ['year' => 1998, 'month' => 4, 'day' => 2],
            'endDate' => ['year' => 1999, 'month' => 4, 'day' => 24],
            'nextAiringEpisode' => ['episode' => 13, 'airingAt' => 1000000],
        ];

        $projection = $this->invoke($plugin, 'buildMetadataFromEntry', $entry);

        // Gap-fill against an empty row: every non-empty incoming key lands.
        $merged = $this->invoke($plugin, 'gapFillMerge', [], $projection, false, []);

        /** The exact written-key set the README Uninstall section enumerates. */
        $expected = [
            'anilist_id',
            'mal_id',
            'title_romaji',
            'title_english',
            'title_native',
            'description',
            'average_score',
            'popularity',
            'favourites',
            'genres',
            'format',
            'status',
            'episodes',
            'duration',
            'chapters',
            'volumes',
            'season',
            'season_year',
            'cover_image_large',
            'cover_image_extralarge',
            'banner_image',
            'start_date',
            'end_date',
            'next_airing_episode',
        ];
        sort($expected);

        $written = array_keys($merged);
        sort($written);

        $this->assertSame(
            $expected,
            $written,
            'the gap-fill merge must write exactly the canonical key set the README documents'
        );
    }
}

/**
 * Minimal PSR-3 recording logger.
 */
final class RecordingAniListLogger extends AbstractLogger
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
