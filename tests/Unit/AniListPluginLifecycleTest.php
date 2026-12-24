<?php

/**
 * AniList Plugin Event Handlers and Lifecycle Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\MediaItem;
use Phlix\Plugins\Metadata\AniList\AniListApi;
use Phlix\Plugins\Metadata\AniList\AniListPlugin;
use Phlix\Plugins\Metadata\AniList\AniListSettings;
use Phlix\Plugins\Metadata\AniList\HttpClientInterface;
use Phlix\Shared\Events\Playback\PlaybackStopped;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Tests for plugin event handlers and lifecycle methods.
 * These cover onPlaybackStopped, getSettings, getSettingsForSpa, onDisable, and subscribedEvents.
 */
final class AniListPluginLifecycleTest extends TestCase
{
    private function makePlugin(
        ItemRepository $repo,
        ?AniListApi $api = null,
        ?AniListSettings $settings = null,
        bool $enabled = true,
    ): AniListPlugin {
        $settings ??= new AniListSettings(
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
        $this->setProp($plugin, 'enabled', $enabled);
        $this->setProp($plugin, 'itemRepository', $repo);
        $this->setProp($plugin, 'api', $api);
        $this->setProp($plugin, 'logger', new NullLogger());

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

    /**
     * getProp() narrowed for array-valued private state.
     *
     * @return array<mixed, mixed>
     */
    private function getArrayProp(object $obj, string $name): array
    {
        $value = $this->getProp($obj, $name);
        if (!is_array($value)) {
            $this->fail(sprintf('property %s must be an array, %s found', $name, get_debug_type($value)));
        }

        return $value;
    }

    private function invoke(object $obj, string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod($obj, $method);
        $m->setAccessible(true);

        return $m->invoke($obj, ...$args);
    }

    /**
     * Reflection invoke for private seams that return an array
     * (buildMetadataFromEntry, gapFillMerge, ...). The array<mixed,mixed>
     * return keeps call-site offsets analysable — invoke() alone hands back
     * mixed, which PHPStan cannot let anyone index at level 9.
     *
     * @return array<mixed, mixed>
     */
    private function invokeArray(object $obj, string $method, mixed ...$args): array
    {
        $result = $this->invoke($obj, $method, ...$args);
        if (!is_array($result)) {
            $this->fail(sprintf('%s::%s() must return an array, %s returned', $obj::class, $method, get_debug_type($result)));
        }

        return $result;
    }

    /**
     * Reflection invoke for private seams that return an object on the
     * success path; the class contract is asserted at the boundary so the
     * caller sees T instead of mixed.
     *
     * @template T of object
     * @param class-string<T> $class
     *
     * @return T
     */
    private function invokeObject(object $obj, string $method, string $class, mixed ...$args): object
    {
        $result = $this->invoke($obj, $method, ...$args);
        if (!$result instanceof $class) {
            $this->fail(sprintf('%s::%s() must return %s, %s returned', $obj::class, $method, $class, get_debug_type($result)));
        }

        return $result;
    }

    public function testGetSettingsReturnsSettingsObject(): void
    {
        $repo = new ItemRepository();
        $settings = new AniListSettings(
            accessToken: 'my-token',
            username: 'myuser',
            syncEnabled: false,
            syncIntervalMinutes: 30,
            autoMatch: false,
        );
        $plugin = $this->makePlugin($repo, null, $settings);

        $result = $plugin->getSettings();

        $this->assertSame($settings, $result);
        $this->assertSame('my-token', $result->accessToken());
        $this->assertSame('myuser', $result->username);
        $this->assertFalse($result->syncEnabled);
        $this->assertSame(30, $result->syncIntervalMinutes);
        $this->assertFalse($result->autoMatch);
    }

    public function testGetSettingsForSpaReturnsRedactedSettings(): void
    {
        $repo = new ItemRepository();
        $settings = new AniListSettings(
            accessToken: 'secret-token',
            username: 'testuser',
            syncEnabled: true,
            syncIntervalMinutes: 45,
            autoMatch: false,
        );
        $plugin = $this->makePlugin($repo, null, $settings);

        $result = $plugin->getSettingsForSpa();

        $this->assertArrayNotHasKey('access_token', $result);
        $this->assertArrayNotHasKey('accessToken', $result);
        $this->assertSame('testuser', $result['username']);
        $this->assertTrue($result['sync_enabled']);
        $this->assertSame(45, $result['sync_interval_minutes']);
        $this->assertFalse($result['auto_match']);
        $this->assertTrue($result['has_token']);
    }

    public function testGetSettingsForSpaShowsNoTokenWhenEmpty(): void
    {
        $repo = new ItemRepository();
        $settings = new AniListSettings(
            accessToken: null,
            username: 'testuser',
        );
        $plugin = $this->makePlugin($repo, null, $settings);

        $result = $plugin->getSettingsForSpa();

        $this->assertFalse($result['has_token']);
    }

    public function testOnDisableClearsItemRepository(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo);

        $this->assertSame($repo, $this->getProp($plugin, 'itemRepository'));

        $plugin->onDisable();

        $this->assertNull($this->getProp($plugin, 'itemRepository'));
    }

    public function testSubscribedEventsReturnsCorrectMap(): void
    {
        $plugin = new AniListPlugin();

        $events = $plugin->subscribedEvents();

        $this->assertCount(2, $events);
        $this->assertArrayHasKey(\Phlix\Shared\Events\Library\MediaItemAdded::class, $events);
        $this->assertArrayHasKey(\Phlix\Shared\Events\Playback\PlaybackStopped::class, $events);
        $this->assertSame('onMediaItemAdded', $events[\Phlix\Shared\Events\Library\MediaItemAdded::class]);
        $this->assertSame('onPlaybackStopped', $events[\Phlix\Shared\Events\Playback\PlaybackStopped::class]);
    }

    public function testOnPlaybackStoppedSkipsWhenNotConfigured(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo, null, null, false);

        // This should not throw and should not call the API
        $event = new PlaybackStopped('session-1', 'user-1', 'm1', 'device-1', 0, true);
        $plugin->onPlaybackStopped($event);

        // Observable no-op: an early return must persist nothing.
        $this->assertSame([], $repo->updateCalls);
    }

    public function testOnPlaybackStoppedSkipsWhenSyncDisabled(): void
    {
        $repo = new ItemRepository();
        $settings = new AniListSettings(
            accessToken: 'token',
            username: 'user',
            syncEnabled: false,
        );
        $plugin = $this->makePlugin($repo, null, $settings);

        $event = new PlaybackStopped('session-1', 'user-1', 'm1', 'device-1', 0, true);
        $plugin->onPlaybackStopped($event);

        // Observable no-op: an early return must persist nothing.
        $this->assertSame([], $repo->updateCalls);
    }

    public function testOnPlaybackStoppedSkipsWhenNotReachedEnd(): void
    {
        $repo = new ItemRepository();
        $settings = new AniListSettings(
            accessToken: 'token',
            username: 'user',
            syncEnabled: true,
        );
        $plugin = $this->makePlugin($repo, null, $settings);

        $event = new PlaybackStopped('session-1', 'user-1', 'm1', 'device-1', 0, false);
        $plugin->onPlaybackStopped($event);

        // Observable no-op: an early return must persist nothing.
        $this->assertSame([], $repo->updateCalls);
    }

    public function testOnPlaybackStoppedSkipsWhenMediaItemNotFound(): void
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'Test Anime',
            'type' => 'episode',
            'path' => '/test.mkv',
            'metadata' => [
                'mal_id' => 1,
                'anilist_id' => 123,
                'episode_number' => 5,
            ],
        ];

        $settings = new AniListSettings(
            accessToken: 'token',
            username: 'user',
            syncEnabled: true,
        );

        // Create a plugin with no API set - if it tries to call API, it will fail
        $plugin = $this->makePlugin($repo, null, $settings);

        // Item doesn't exist
        $event = new PlaybackStopped('session-1', 'user-1', 'nonexistent', 'device-1', 0, true);
        $plugin->onPlaybackStopped($event);

        // Observable no-op: an early return must persist nothing.
        $this->assertSame([], $repo->updateCalls);
    }

    public function testOnPlaybackStoppedSkipsWhenNotEpisode(): void
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'Test Movie',
            'type' => 'movie',
            'path' => '/test.mkv',
            'metadata' => [
                'mal_id' => 1,
                'anilist_id' => 123,
            ],
        ];

        $settings = new AniListSettings(
            accessToken: 'token',
            username: 'user',
            syncEnabled: true,
        );
        $plugin = $this->makePlugin($repo, null, $settings);

        $event = new PlaybackStopped('session-1', 'user-1', 'm1', 'device-1', 0, true);
        $plugin->onPlaybackStopped($event);

        // Observable no-op: an early return must persist nothing.
        $this->assertSame([], $repo->updateCalls);
    }

    public function testOnPlaybackStoppedSkipsWhenNoEpisodeNumber(): void
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'Test Anime',
            'type' => 'episode',
            'path' => '/test.mkv',
            'metadata' => [
                'mal_id' => 1,
                'anilist_id' => 123,
                // no episode_number
            ],
        ];

        $settings = new AniListSettings(
            accessToken: 'token',
            username: 'user',
            syncEnabled: true,
        );
        $plugin = $this->makePlugin($repo, null, $settings);

        $event = new PlaybackStopped('session-1', 'user-1', 'm1', 'device-1', 0, true);
        $plugin->onPlaybackStopped($event);

        // Observable no-op: an early return must persist nothing.
        $this->assertSame([], $repo->updateCalls);
    }

    public function testOnPlaybackStoppedSkipsWhenNoAniListId(): void
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'Test Anime',
            'type' => 'episode',
            'path' => '/test.mkv',
            'metadata' => [
                'mal_id' => 1,
                // no anilist_id
                'episode_number' => 5,
            ],
        ];

        $settings = new AniListSettings(
            accessToken: 'token',
            username: 'user',
            syncEnabled: true,
        );
        $plugin = $this->makePlugin($repo, null, $settings);

        $event = new PlaybackStopped('session-1', 'user-1', 'm1', 'device-1', 0, true);
        $plugin->onPlaybackStopped($event);

        // Observable no-op: an early return must persist nothing.
        $this->assertSame([], $repo->updateCalls);
    }

    public function testOnPlaybackStoppedSyncsProgressWhenAllConditionsMet(): void
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'Test Anime',
            'type' => 'episode',
            'path' => '/test.mkv',
            'metadata' => [
                'mal_id' => 1,
                'anilist_id' => 123,
                'episode_number' => 5,
            ],
        ];

        $settings = new AniListSettings(
            accessToken: 'token',
            username: 'user',
            syncEnabled: true,
        );

        // Create a mock API that records calls
        $apiCalled = false;
        $api = new class ($apiCalled) extends AniListApi {
            public bool $wasCalled = false;

            public function __construct(bool &$flag)
            {
                $http = new class implements HttpClientInterface {
                    public function post(string $url, array $data, array $headers = []): array
                    {
                        // phlix-anilist-022 pairing: the token owns 'user', so
                        // onPlaybackStopped's progress path is exercised past
                        // the guard rather than refused at it.
                        $query = is_string($data['query'] ?? null) ? $data['query'] : '';
                        if (str_contains($query, 'query Viewer')) {
                            return ['data' => ['Viewer' => ['id' => 7, 'name' => 'user']]];
                        }

                        return ['data' => ['SaveMediaListEntry' => []]];
                    }

                    public function get(string $url, array $params = [], array $headers = []): array
                    {
                        return [];
                    }
                };
                parent::__construct($http, 'test-token', new NullLogger());
                $this->wasCalled =& $flag;
            }

            public function saveEpisodeProgress(int $mediaId, int $episode, ?int $score = null, ?string $status = null): array
            {
                $this->wasCalled = true;

                return [
                    'id' => 1,
                    'mediaId' => $mediaId,
                    'status' => 'CURRENT',
                    'score' => 0,
                    'progress' => $episode,
                ];
            }
        };

        $plugin = $this->makePlugin($repo, $api, $settings);

        $event = new PlaybackStopped('session-1', 'user-1', 'm1', 'device-1', 0, true);
        $plugin->onPlaybackStopped($event);

        // phlix-anilist-006: the stop EVENT never dials — it resolved the
        // write locally and enqueued it. Nothing may reach the API until the
        // throttled drain tick runs.
        $this->assertFalse($api->wasCalled, 'event path must not dial AniList (offloaded law)');
        $queueProp = new \ReflectionProperty(AniListPlugin::class, 'progressQueue');
        $queueProp->setAccessible(true);
        $this->assertSame([123 => 5], $queueProp->getValue($plugin), 'resolved write sits on the backlog');

        // Fire the drain tick directly (real addOneShotTimer seam cannot arm
        // without a Workerman runtime; the arm/stale/re-arm chain is pinned
        // with spies in AniListProgressPacingTest).
        $tick = new \ReflectionMethod($plugin, 'onProgressDrainTick');
        $tick->setAccessible(true);
        $tick->invoke($plugin);

        $this->assertTrue($api->wasCalled, 'drain tick should have performed the progress sync');
        $this->assertSame([], $queueProp->getValue($plugin), 'dained backlog is empty');
    }

    public function testEnrichMediaItemSkipsWhenItemNotFound(): void
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'Test',
            'type' => 'episode',
            'path' => '/x.mkv',
            'metadata' => ['mal_id' => 1],
        ];

        $entry = ['id' => 99, 'idMal' => 1, 'title' => ['romaji' => 'Test']];

        $http = new class ($entry) implements HttpClientInterface {
            /** @param array<string, mixed>|null $entry */
            public function __construct(private ?array $entry)
            {
            }

            public function post(string $url, array $data, array $headers = []): array
            {
                return ['data' => ['Media' => $this->entry]];
            }

            public function get(string $url, array $params = [], array $headers = []): array
            {
                return [];
            }
        };

        $api = new AniListApi($http, 'test-token', new NullLogger());
        $plugin = $this->makePlugin($repo, $api);

        // This should not throw
        $this->invoke($plugin, 'enrichMediaItem', 'nonexistent');

        $this->assertCount(0, $repo->updateCalls);
    }

    public function testEnrichMediaItemSkipsWhenNoExternalId(): void
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'Test',
            'type' => 'episode',
            'path' => '/x.mkv',
            'metadata' => [], // no mal_id
        ];

        $entry = ['id' => 99, 'idMal' => 1, 'title' => ['romaji' => 'Test']];
        $http = new class ($entry) implements HttpClientInterface {
            /** @param array<string, mixed>|null $entry */
            public function __construct(private ?array $entry)
            {
            }

            public function post(string $url, array $data, array $headers = []): array
            {
                return ['data' => ['Media' => $this->entry]];
            }

            public function get(string $url, array $params = [], array $headers = []): array
            {
                return [];
            }
        };

        $api = new AniListApi($http, 'test-token', new NullLogger());
        $plugin = $this->makePlugin($repo, $api);

        $this->invoke($plugin, 'enrichMediaItem', 'm1');

        $this->assertCount(0, $repo->updateCalls);
    }

    public function testEnrichMediaItemSkipsWhenApiReturnsNull(): void
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'Test',
            'type' => 'episode',
            'path' => '/x.mkv',
            'metadata' => ['mal_id' => 1],
        ];

        $http = new class (null) implements HttpClientInterface {
            /** @param array<string, mixed>|null $entry */
            public function __construct(private ?array $entry)
            {
            }

            public function post(string $url, array $data, array $headers = []): array
            {
                return ['data' => ['Media' => $this->entry]];
            }

            public function get(string $url, array $params = [], array $headers = []): array
            {
                return [];
            }
        };

        $api = new AniListApi($http, 'test-token', new NullLogger());
        $plugin = $this->makePlugin($repo, $api);

        $this->invoke($plugin, 'enrichMediaItem', 'm1');

        $this->assertCount(0, $repo->updateCalls);
    }

    public function testUpdateMediaItemMetadataSkipsWhenRepositoryNull(): void
    {
        $repo = new ItemRepository();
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
        $this->setProp($plugin, 'itemRepository', null);
        $this->setProp($plugin, 'logger', new NullLogger());

        // The void seam must complete without building a client behind a null repo.
        $this->invoke($plugin, 'updateMediaItemMetadata', 'm1', ['foo' => 'bar']);

        $this->assertNull($this->getProp($plugin, 'api'));
    }

    public function testBuildMetadataFromEntryScrubsEnumBackedStringFields(): void
    {
        // ANL-15: format/status/season/genres are enum-backed upstream, but
        // the plugin does not vouch for that contract at the trust boundary —
        // they pass the same control/bidi scrub as titles.
        $plugin = $this->makePlugin(new ItemRepository());

        $result = $this->invokeArray($plugin, 'buildMetadataFromEntry', [
            'format' => "TV\u{202E}",
            'status' => "FINISHED\x00",
            'season' => "\u{200F}WINTER",
            'genres' => ["Action\u{2066}", 7, "Dra\x1Bma"],
        ]);

        $this->assertSame('TV', $result['format']);
        $this->assertSame('FINISHED', $result['status']);
        $this->assertSame('WINTER', $result['season']);
        $this->assertSame(['Action', 'Drama'], $result['genres']);
    }

    public function testBuildMetadataFromEntryHandlesAllFields(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo);

        $entry = [
            'id' => 1,
            'idMal' => 2,
            'title' => [
                'romaji' => 'Romaji Title',
                'english' => 'English Title',
                'native' => 'Native Title',
            ],
            'description' => '<p>Test description</p>with html tags',
            'averageScore' => 85,
            'popularity' => 1000,
            'favourites' => 500,
            'genres' => ['Action', 'Drama'],
            'format' => 'TV',
            'status' => 'FINISHED',
            'episodes' => 12,
            'duration' => 24,
            'chapters' => 0,
            'volumes' => 0,
            'season' => 'WINTER',
            'seasonYear' => 2024,
            'coverImage' => [
                'large' => 'https://example.com/large.jpg',
                'extraLarge' => 'https://example.com/extralarge.jpg',
            ],
            'bannerImage' => 'https://example.com/banner.jpg',
            'startDate' => ['year' => 2024, 'month' => 1, 'day' => 1],
            'endDate' => ['year' => 2024, 'month' => 3, 'day' => 31],
            'nextAiringEpisode' => ['episode' => 5, 'airingAt' => 1700000000],
        ];

        $result = $this->invokeArray($plugin, 'buildMetadataFromEntry', $entry);

        $this->assertSame(1, $result['anilist_id']);
        $this->assertSame(2, $result['mal_id']);
        $this->assertSame('Romaji Title', $result['title_romaji']);
        $this->assertSame('English Title', $result['title_english']);
        $this->assertSame('Native Title', $result['title_native']);
        $this->assertSame('Test descriptionwith html tags', $result['description']);
        $this->assertSame(85, $result['average_score']);
        $this->assertSame(1000, $result['popularity']);
        $this->assertSame(500, $result['favourites']);
        $this->assertSame(['Action', 'Drama'], $result['genres']);
        $this->assertSame('TV', $result['format']);
        $this->assertSame('FINISHED', $result['status']);
        $this->assertSame(12, $result['episodes']);
        $this->assertSame(24, $result['duration']);
        $this->assertSame(0, $result['chapters']);
        $this->assertSame(0, $result['volumes']);
        $this->assertSame('WINTER', $result['season']);
        $this->assertSame(2024, $result['season_year']);
        $this->assertSame('https://example.com/large.jpg', $result['cover_image_large']);
        $this->assertSame('https://example.com/extralarge.jpg', $result['cover_image_extralarge']);
        $this->assertSame('https://example.com/banner.jpg', $result['banner_image']);
        $this->assertSame(['year' => 2024, 'month' => 1, 'day' => 1], $result['start_date']);
        $this->assertSame(['year' => 2024, 'month' => 3, 'day' => 31], $result['end_date']);
        $this->assertSame(['episode' => 5, 'airingAt' => 1700000000], $result['next_airing_episode']);
    }

    public function testBuildMetadataFromEntryHandlesMissingFields(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo);

        $entry = [
            'id' => 1,
            // most fields missing
        ];

        $result = $this->invokeArray($plugin, 'buildMetadataFromEntry', $entry);

        // id is set so anilist_id should be 1, but mal_id should be null (no idMal)
        $this->assertSame(1, $result['anilist_id']);
        $this->assertNull($result['mal_id']);
        $this->assertNull($result['title_romaji']);
        $this->assertNull($result['description']);
        $this->assertSame([], $result['genres']);
    }

    public function testBuildMetadataFromEntryHandlesNonStringDescription(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo);

        $entry = [
            'id' => 1,
            'description' => null,
        ];

        $result = $this->invokeArray($plugin, 'buildMetadataFromEntry', $entry);

        $this->assertNull($result['description']);
    }

    public function testGapFillMergeDoesNotClobberExistingValues(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo);

        $existing = [
            'title_romaji' => 'Existing Title',
            'mal_id' => 1,
            'some_field' => 'preserve this',
        ];

        $incoming = [
            'title_romaji' => 'New Title',
            'mal_id' => 2,
            'anilist_id' => 99,
        ];

        $result = $this->invokeArray($plugin, 'gapFillMerge', $existing, $incoming);

        $this->assertSame('Existing Title', $result['title_romaji']);
        $this->assertSame(1, $result['mal_id']);
        $this->assertSame('preserve this', $result['some_field']);
        $this->assertSame(99, $result['anilist_id']);
    }

    public function testGapFillMergeFillsEmptyValues(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo);

        $existing = [
            'title_romaji' => '',
            'mal_id' => 1,
        ];

        $incoming = [
            'title_romaji' => 'New Title',
            'anilist_id' => 99,
        ];

        $result = $this->invokeArray($plugin, 'gapFillMerge', $existing, $incoming);

        $this->assertSame('New Title', $result['title_romaji']);
        $this->assertSame(1, $result['mal_id']);
        $this->assertSame(99, $result['anilist_id']);
    }

    public function testGapFillMergeSkipsNullAndEmptyArrayValues(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo);

        $existing = [
            'anilist_id' => 5,
        ];

        $incoming = [
            'anilist_id' => null,
            'genres' => [],
            'new_field' => 'value',
        ];

        $result = $this->invokeArray($plugin, 'gapFillMerge', $existing, $incoming);

        // Existing non-empty value is preserved
        $this->assertSame(5, $result['anilist_id']);
        // Empty array values don't contribute (isEmptyValue([]) is true)
        $this->assertArrayNotHasKey('genres', $result);
        // New non-empty values are added
        $this->assertSame('value', $result['new_field']);
    }

    public function testIsEmptyValueCorrectlyIdentifiesEmptyValues(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo);

        $this->assertTrue($this->invoke($plugin, 'isEmptyValue', null));
        $this->assertTrue($this->invoke($plugin, 'isEmptyValue', ''));
        $this->assertTrue($this->invoke($plugin, 'isEmptyValue', []));

        $this->assertFalse($this->invoke($plugin, 'isEmptyValue', 0));
        $this->assertFalse($this->invoke($plugin, 'isEmptyValue', '0'));
        $this->assertFalse($this->invoke($plugin, 'isEmptyValue', 'hello'));
        $this->assertFalse($this->invoke($plugin, 'isEmptyValue', [1, 2, 3]));
        $this->assertFalse($this->invoke($plugin, 'isEmptyValue', false));
    }

    public function testFindExternalIdReturnsMalId(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo);

        $mediaItem = new \Phlix\Media\Library\MediaItem(
            id: 'm1',
            name: 'Test',
            type: 'anime',
            path: '/x.mkv',
            metadata: ['mal_id' => 12345],
        );

        $result = $this->invoke($plugin, 'findExternalId', $mediaItem);

        $this->assertSame(12345, $result);
    }

    public function testFindExternalIdReturnsNullWhenNoMalId(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo);

        $mediaItem = new \Phlix\Media\Library\MediaItem(
            id: 'm1',
            name: 'Test',
            type: 'anime',
            path: '/x.mkv',
            metadata: [],
        );

        $result = $this->invoke($plugin, 'findExternalId', $mediaItem);

        $this->assertNull($result);
    }

    public function testLookupAniListMetadataReturnsNullWhenApiNotSet(): void
    {
        $repo = new ItemRepository();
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
        $this->setProp($plugin, 'settings', new AniListSettings(accessToken: 'token', username: 'user'));
        $this->setProp($plugin, 'enabled', true);
        $this->setProp($plugin, 'api', null);
        $this->setProp($plugin, 'logger', new NullLogger());

        $result = $this->invoke($plugin, 'lookupAniListMetadata', 123);

        $this->assertNull($result);
    }

    public function testLookupAniListMetadataReturnsProjectionOnSuccess(): void
    {
        $repo = new ItemRepository();
        $settings = new AniListSettings(accessToken: 'token', username: 'user');

        $entry = ['id' => 123, 'title' => ['romaji' => 'Test']];
        $http = new class ($entry) implements HttpClientInterface {
            /** @param array<string, mixed>|null $entry */
            public function __construct(private ?array $entry)
            {
            }

            public function post(string $url, array $data, array $headers = []): array
            {
                return ['data' => ['Media' => $this->entry]];
            }

            public function get(string $url, array $params = [], array $headers = []): array
            {
                return [];
            }
        };

        $api = new AniListApi($http, 'token', new NullLogger());
        $plugin = $this->makePlugin($repo, $api, $settings);

        $result = $this->invokeArray($plugin, 'lookupAniListMetadata', 1);

        // The build projection carries the scrubbed/capped shape (phlix-anilist-046):
        // anilist_id, not the raw entry's id key.
        $this->assertSame(123, $result['anilist_id']);
    }

    public function testLookupAniListMetadataReturnsNullOnApiException(): void
    {
        $repo = new ItemRepository();
        $settings = new AniListSettings(accessToken: 'token', username: 'user');

        $http = new class implements HttpClientInterface {
            public function post(string $url, array $data, array $headers = []): array
            {
                return ['errors' => [['message' => 'Error']]];
            }

            public function get(string $url, array $params = [], array $headers = []): array
            {
                return [];
            }
        };

        $api = new AniListApi($http, 'token', new NullLogger());
        $plugin = $this->makePlugin($repo, $api, $settings);

        $result = $this->invoke($plugin, 'lookupAniListMetadata', 1);

        $this->assertNull($result);
    }

    private function recordingLogger(): LifecycleRecordingLogger
    {
        return new LifecycleRecordingLogger();
    }

    public function testLookupAniListMetadataLogsRenamedWarningOnApiException(): void
    {
        $http = new class implements HttpClientInterface {
            public function post(string $url, array $data, array $headers = []): array
            {
                return ['errors' => [['message' => 'Error']]];
            }

            public function get(string $url, array $params = [], array $headers = []): array
            {
                return [];
            }
        };
        $plugin = $this->makePlugin(new ItemRepository(), new AniListApi($http, 'token', new NullLogger()));
        $logger = $this->recordingLogger();
        $this->setProp($plugin, 'logger', $logger);

        $this->assertNull($this->invoke($plugin, 'lookupAniListMetadata', 1));
        $this->assertContains(['warning', 'AniList: failed to look up entry by MAL id'], $logger->records);
    }

    public function testRunScheduledSyncLogsRenamedWarningWhenSyncThrows(): void
    {
        $http = new class implements HttpClientInterface {
            public function post(string $url, array $data, array $headers = []): array
            {
                throw new \RuntimeException('boom');
            }

            public function get(string $url, array $params = [], array $headers = []): array
            {
                throw new \RuntimeException('boom');
            }
        };
        $plugin = $this->makePlugin(new ItemRepository(), new AniListApi($http, 'token', new NullLogger()));
        $logger = $this->recordingLogger();
        $this->setProp($plugin, 'logger', $logger);

        $this->invoke($plugin, 'runScheduledSync');

        $this->assertContains(['warning', 'AniList: periodic sync failed'], $logger->records);
    }

    public function testEnsureApiDoesNothingWhenApiAlreadySet(): void
    {
        $repo = new ItemRepository();
        $settings = new AniListSettings(accessToken: 'token', username: 'user');

        $http = new class implements HttpClientInterface {
            public function post(string $url, array $data, array $headers = []): array
            {
                return [];
            }

            public function get(string $url, array $params = [], array $headers = []): array
            {
                return [];
            }
        };

        $existingApi = new AniListApi($http, 'token', new NullLogger());
        $plugin = $this->makePlugin($repo, $existingApi, $settings);

        // This should not throw
        $this->invoke($plugin, 'ensureApi');

        // API should still be the same instance
        $this->assertSame($existingApi, $this->getProp($plugin, 'api'));
    }

    public function testEnsureApiDoesNothingWhenNoAccessToken(): void
    {
        $repo = new ItemRepository();
        $settings = new AniListSettings(accessToken: '', username: 'user');

        $plugin = $this->makePlugin($repo, null, $settings);

        // This should not throw
        $this->invoke($plugin, 'ensureApi');

        // API should still be null
        $this->assertNull($this->getProp($plugin, 'api'));
    }

    public function testFindMediaItemReturnsNullWhenRepositoryNull(): void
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
        $this->setProp($plugin, 'itemRepository', null);
        $this->setProp($plugin, 'logger', new NullLogger());

        $result = $this->invoke($plugin, 'findMediaItem', 'm1');

        $this->assertNull($result);
    }

    public function testFindMediaItemReturnsNullWhenItemNotFound(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo);

        $result = $this->invoke($plugin, 'findMediaItem', 'nonexistent');

        $this->assertNull($result);
    }

    public function testFindMediaItemReturnsMediaItem(): void
    {
        $repo = new ItemRepository();
        $repo->rows['m1'] = [
            'id' => 'm1',
            'name' => 'Test Anime',
            'type' => 'anime',
            'path' => '/test.mkv',
            'metadata' => ['mal_id' => 1],
        ];

        $plugin = $this->makePlugin($repo);

        $item = $this->invokeObject($plugin, 'findMediaItem', MediaItem::class, 'm1');

        $this->assertSame('m1', $item->id);
        $this->assertSame('Test Anime', $item->name);
    }

    public function testEnqueueForEnrichmentDropsItemWhenQueueFull(): void
    {
        $repo = new ItemRepository();
        $plugin = $this->makePlugin($repo);

        // Fill the queue
        $maxQueue = 5000;
        $filledQueue = [];
        for ($i = 0; $i < $maxQueue; $i++) {
            $filledQueue['item_' . $i] = true;
        }
        $this->setProp($plugin, 'enrichQueue', $filledQueue);

        // Try to enqueue one more
        $plugin->onMediaItemAdded(new \Phlix\Shared\Events\Library\MediaItemAdded('overflow_item', 'lib', '/x.mkv', 'episode'));

        // Queue should still be full (not grow beyond MAX_ENRICH_QUEUE)
        $queue = $this->getArrayProp($plugin, 'enrichQueue');
        $this->assertCount($maxQueue, $queue);
        $this->assertArrayNotHasKey('overflow_item', $queue);
    }

    // ------------------------------------------------------------------
    // phlix-anilist-002: onDisable must ACTUALLY disarm.
    // Confirmed-disarm law: the timer id is nulled only when the
    // removeRepeatingTimer() seam returns without throwing; when the seam
    // throws (no Workerman runtime that can execute the call) the id is
    // KEPT — the stacking guard in schedulePeriodicSync() reads it, so a
    // later enable can never arm a twin on top of a possibly-alive timer —
    // and the master enable flag is cleared so a surviving tick fails the
    // isConfigured() gate. Spied through the protected seams (same posture
    // as AniListPeriodicSyncTest::makeTimerSpyPlugin): the real Workerman
    // class does not exist in a test process.
    // ------------------------------------------------------------------

    private function makeDisarmSpyPlugin(bool $disarmFails): LifecycleDisarmSpyPlugin
    {
        $plugin = new LifecycleDisarmSpyPlugin();

        $plugin->disarmFails = $disarmFails;

        $this->setSpyProp($plugin, 'settings', new AniListSettings(
            accessToken: 'test-token',
            username: 'testuser',
            syncEnabled: true,
            syncIntervalMinutes: 15,
        ));
        $this->setSpyProp($plugin, 'enabled', true);
        $this->setSpyProp($plugin, 'logger', new RecordingAniListLogger());
        $this->setSpyProp($plugin, 'itemRepository', new ItemRepository());

        return $plugin;
    }

    /**
     * Reflection walker for the spy subclasses above: the timer/enable
     * state properties are private to AniListPlugin, and the plain
     * ReflectionProperty-on-object constructor does not resolve parent
     * privates on a subclass instance — anchor on the declaring class and
     * walk up (same idiom as AniListPeriodicSyncTest's spy helpers).
     */
    private function spyReflectionProperty(object $obj, string $name): \ReflectionProperty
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

    private function setSpyProp(object $obj, string $name, mixed $value): void
    {
        $this->spyReflectionProperty($obj, $name)->setValue($obj, $value);
    }

    private function getSpyProp(object $obj, string $name): mixed
    {
        return $this->spyReflectionProperty($obj, $name)->getValue($obj);
    }

    public function testOnDisableNullsTimerIdOnlyAfterConfirmedDisarm(): void
    {
        $plugin = $this->makeDisarmSpyPlugin(disarmFails: false);

        $this->invoke($plugin, 'schedulePeriodicSync');
        $this->assertSame(777, $this->getSpyProp($plugin, 'periodicTimerId'));

        $plugin->onDisable();

        $this->assertSame([777], $plugin->removals, 'the disarm seam must run on disable');
        $this->assertNull($this->getSpyProp($plugin, 'periodicTimerId'), 'a confirmed disarm clears the id');
        $this->assertTrue(
            $this->getSpyProp($plugin, 'enabled'),
            'a cleanly disarmed plugin has no live timer to gate; the enable flag moves with the host configure() cycle'
        );
    }

    public function testOnDisableKeepsTimerIdWhenDisarmThrowsSoRearmIsRefused(): void
    {
        $plugin = $this->makeDisarmSpyPlugin(disarmFails: true);

        $this->invoke($plugin, 'schedulePeriodicSync');
        $plugin->onDisable();

        $this->assertSame([], $plugin->removals);
        $this->assertSame(
            777,
            $this->getSpyProp($plugin, 'periodicTimerId'),
            'an unconfirmed disarm must not null the id — the stacking guard reads it'
        );
        $this->assertFalse(
            $this->getSpyProp($plugin, 'enabled'),
            'a possibly-surviving tick must fail the enable gate (phlix-anilist-002 zombie cure)'
        );
        $this->assertFalse($this->invoke($plugin, 'isConfigured'));

        $logger = $this->getSpyProp($plugin, 'logger');
        if (!$logger instanceof RecordingAniListLogger) {
            $this->fail('the disarm spy must carry the recording logger double');
        }

        $warnings = array_values(array_filter(
            $logger->records,
            static fn (array $r): bool => $r['level'] === 'warning'
                && str_contains($r['message'], 'could not be disarmed'),
        ));
        $this->assertCount(1, $warnings, 'the failed disarm must be loud, never swallowed');

        // The twin guard: simulate the host's next configure()+onEnable()
        // (enable flag back on) — the KEPT id must still refuse a second arm.
        $this->setSpyProp($plugin, 'enabled', true);
        $armsBefore = count($plugin->arms);
        $this->invoke($plugin, 'schedulePeriodicSync');
        $this->assertCount(
            $armsBefore,
            $plugin->arms,
            'a failed disarm must not permit a twin arm after a later enable'
        );

        // And the surviving tick is a gated no-op: with the enable flag
        // cleared, runScheduledSync refuses before it could ever rebuild
        // the token-holding client.
        $this->setSpyProp($plugin, 'enabled', false);
        $this->invoke($plugin, 'runScheduledSync');
        $this->assertNull(
            $this->getSpyProp($plugin, 'api'),
            'the gated tick must not rebuild the bearer-token client behind a disabled plugin'
        );
    }

    // ------------------------------------------------------------------
    // S-anilist-015 (finding anilist-017): the onDisable() sweep widened
    // from the election lock alone to the whole residue set — the lock plus
    // the two 0600 state files that live beside it (the shared budget-slot
    // ledger and the walk-watermark cursor). A disabled plugin holds nothing
    // in the temp dir. The lock self-unlink pin itself is unchanged and
    // lives in AniListSyncElectionPacingTest::test_disable_sweeps_lock_residue.
    // ------------------------------------------------------------------

    /**
     * Derive one protected path seam as a non-empty string.
     *
     * @return non-empty-string
     */
    private function pathSeam(AniListPlugin $plugin, string $method): string
    {
        $value = $this->invoke($plugin, $method);
        if (!is_string($value) || $value === '') {
            $this->fail(sprintf('%s() must return a non-empty string, got %s', $method, get_debug_type($value)));
        }

        return $value;
    }

    /**
     * Plant one state file the way its writer leaves it: 0600 payload.
     */
    private function plant(string $path, string $payload): void
    {
        $this->assertNotFalse(file_put_contents($path, $payload));
        $this->assertTrue(chmod($path, 0600), 'the plant must be real, not umask-diluted');
    }

    private function configuredSweepPlugin(string $dir): AniListPlugin
    {
        return new LifecycleSweepScratchPlugin(
            new AniListSettings(accessToken: 'test-token', username: 'sweep-user', syncEnabled: true),
            new NullLogger(),
            $dir,
        );
    }

    public function testOnDisableSweepsSlotAndCursorResidueFromElectionDir(): void
    {
        $dir = sys_get_temp_dir() . '/anilist-s015-' . bin2hex(random_bytes(6));
        $this->assertTrue(@mkdir($dir, 0700, true));

        try {
            $plugin = $this->configuredSweepPlugin($dir);
            $lock = $this->pathSeam($plugin, 'syncLockPath');
            $slot = $this->pathSeam($plugin, 'budgetSlotPath');
            $cursor = $this->pathSeam($plugin, 'syncCursorPath');

            // Residue exactly as a disable-between-acquire-and-release, a
            // crashed walk, or a stale ledger leaves it: the lock name plus
            // both 0600 state files present on disk.
            $this->plant($lock, '');
            $this->plant($slot, sprintf('%.6F', microtime(true)));
            $this->plant($cursor, '{"id":"' . str_repeat('0', 64) . '","at":1700000000}');
            foreach ([$lock, $slot, $cursor] as $planted) {
                $this->assertFileExists($planted, 'the plant is in place before the sweep');
            }

            $plugin->onDisable();

            $this->assertFileDoesNotExist($lock, 'the lock name is swept (phlix-anilist-053 law intact)');
            $this->assertFileDoesNotExist($slot, 'onDisable() sweeps the budget-slot ledger (S-anilist-015)');
            $this->assertFileDoesNotExist($cursor, 'onDisable() sweeps the walk-watermark cursor (S-anilist-015)');
            $this->assertSame(
                [],
                glob($dir . '/*') ?: [],
                'a disabled plugin holds NOTHING in the election directory'
            );
            $this->assertDirectoryExists($dir, 'the private base itself is shared state — the sweep removes residue, not the directory');
        } finally {
            foreach (glob($dir . '/*') ?: [] as $leftover) {
                @unlink($leftover);
            }

            @rmdir($dir);
        }
    }

    public function testOnDisableSweepSkipsNullStatePathsOnUnconfiguredInstall(): void
    {
        $dir = sys_get_temp_dir() . '/anilist-s015-' . bin2hex(random_bytes(6));
        $this->assertTrue(@mkdir($dir, 0700, true));

        try {
            // No token, no username: slot and cursor paths are null (nothing
            // was ever written under those names) — the sweep must skip them
            // without creating or erroring on anything.
            $plugin = new LifecycleSweepScratchPlugin(
                new AniListSettings(accessToken: null, username: '', syncEnabled: true),
                new NullLogger(),
                $dir,
            );
            $this->assertNull($this->invoke($plugin, 'budgetSlotPath'), 'unconfigured: no ledger name to sweep');
            $this->assertNull($this->invoke($plugin, 'syncCursorPath'), 'unconfigured: no cursor name to sweep');

            $plugin->onDisable();

            $this->assertSame(
                [],
                glob($dir . '/*') ?: [],
                'the null-path branch sweeps nothing and creates nothing'
            );
        } finally {
            foreach (glob($dir . '/*') ?: [] as $leftover) {
                @unlink($leftover);
            }

            @rmdir($dir);
        }
    }
}

/**
 * PSR-3 double recording [level, message] tuples (lifecycle tests).
 *
 * Named (not anonymous) so the recording factory can advertise the exact
 * type — anonymous subclasses lose their members through the base-class
 * return type and every `$logger->records` read fails static analysis.
 */
final class LifecycleRecordingLogger extends \Psr\Log\AbstractLogger
{
    /** @var list<array{string, string}> */
    public array $records = [];

    /**
     * psr/log 3.0.2 LoggerTrait dispatches the string LogLevel constants,
     * so a non-string level here means the double was driven off-contract —
     * fail loudly rather than launder mixed through a (string) cast.
     *
     * @param mixed $level
     */
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [
            is_string($level) ? $level : throw new \InvalidArgumentException('expected a string LogLevel, got ' . get_debug_type($level)),
            (string) $message,
        ];
    }
}

/**
 * Timer-seam spy for the phlix-anilist-002 disarm law (lifecycle tests).
 *
 * addRepeatingTimer() narrows its return to int: this spy always arms
 * successfully, so `?int` would claim a null lane it can never take.
 */
final class LifecycleDisarmSpyPlugin extends AniListPlugin
{
    /** @var list<int> */
    public array $arms = [];

    /** @var list<int> */
    public array $removals = [];

    public bool $disarmFails = false;

    protected function addRepeatingTimer(int $intervalSeconds, callable $callback): int
    {
        $this->arms[] = $intervalSeconds;

        return 777;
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
 * Election-directory pin for the S-anilist-015 disable sweep: the real
 * path helpers run (lock, budget slot, cursor all derive from settings),
 * but the election base is a per-test scratch dir so the pins never touch
 * the shared temp namespace. Same posture as the ElectionScratchSpyPlugin
 * in AniListSyncElectionPacingTest.
 */
final class LifecycleSweepScratchPlugin extends AniListPlugin
{
    public function __construct(
        AniListSettings $settings,
        \Psr\Log\LoggerInterface $logger,
        private string $electedDir,
    ) {
        parent::__construct($settings, $logger);
    }

    protected function syncLockDir(): string
    {
        return $this->electedDir;
    }
}
