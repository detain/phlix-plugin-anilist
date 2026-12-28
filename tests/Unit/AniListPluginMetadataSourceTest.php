<?php

/**
 * MetadataSourceInterface contract tests for the plugin entry class
 * (S-anilist-023, finding anilist-010 identity half).
 *
 * The owner ruling on this seat chose ADOPTION over a retype of the declared
 * identity, so `AniListPlugin` now implements
 * `Phlix\Shared\Metadata\MetadataSourceInterface` and the host
 * `PluginLoader`'s `$instance instanceof MetadataSourceInterface` gate
 * (phlix-server src/Plugins/PluginLoader.php:559, deregistered at :635)
 * registers `anilist` into its metadata SourceRegistry. These pins hold the
 * contract that decision put on the wire:
 *
 *  - the identity legs (`sourceName()` is the persisted ordering key and obeys
 *    the contract's slug grammar; `supportedMediaTypes()` answers the host's
 *    real item types, never the `anime` library label);
 *  - the no-HTTP decline gate — all three lookup legs refuse when the plugin
 *    is unconfigured or the auth circuit is latched, proven against an
 *    INJECTED counting client so "zero dials" has teeth (an un-injected
 *    plugin would pass the same assertion by having no client at all);
 *  - `search()` row shaping: a usable non-empty `id` is mandatory (id-less and
 *    non-int rows drop rather than ride a cast of junk) and the optional
 *    enrichments are carried ABSENT-not-null;
 *  - `getDetails()` builds BY OMISSION out of the host's canonical merge
 *    vocabulary only (`FieldMappers::fromGeneric()`'s read set) — the rich
 *    `anilist_*` drain projection is absent, remote years obey the stored-date
 *    bounds, and no `ratings` row is surfaced because the host's
 *    `metadata_ratings.source` ENUM has no `anilist` member;
 *  - `getImages()` groups by role (poster / backdrop), omits an empty group
 *    rather than emitting `[]`, and largest cover rendition first;
 *  - a dial that FAILS degrades to the contract's empty shape with one warning
 *    line — the API's exception family never crosses into the host's
 *    resolution path.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListApi;
use Phlix\Plugins\Metadata\AniList\AniListApiException;
use Phlix\Plugins\Metadata\AniList\AniListPlugin;
use Phlix\Plugins\Metadata\AniList\AniListSettings;
use Phlix\Plugins\Metadata\AniList\HttpClientInterface;
use Phlix\Shared\Metadata\MetadataSourceInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class AniListPluginMetadataSourceTest extends TestCase
{
    private function prop(object $obj, string $name): \ReflectionProperty
    {
        $prop = new \ReflectionProperty(AniListPlugin::class, $name);

        return $prop;
    }

    /**
     * The shipped manifest, typed once so the identity pins below read named
     * keys without re-decoding or fighting an inferred literal shape.
     *
     * @return array<string, mixed>
     */
    private function manifest(): array
    {
        $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/plugin.json'), true);
        $this->assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function setProp(object $obj, string $name, mixed $value): void
    {
        $this->prop($obj, $name)->setValue($obj, $value);
    }

    /**
     * A configured, enabled plugin wired with a counting API double: the
     * dial-count assertions below are only meaningful because the client
     * EXISTS — a decline that never reached it proves the gate, not the
     * absence of a transport.
     */
    private function configuredPlugin(TriadeCountingApi $api): AniListPlugin
    {
        $plugin = new AniListPlugin();
        $this->setProp($plugin, 'settings', new AniListSettings(
            accessToken: 'test-token',
            username: 'testuser',
        ));
        $this->setProp($plugin, 'enabled', true);
        $this->setProp($plugin, 'api', $api);

        return $plugin;
    }

    private function unconfiguredPlugin(TriadeCountingApi $api): AniListPlugin
    {
        $plugin = new AniListPlugin();
        $this->setProp($plugin, 'api', $api);

        return $plugin;
    }

    // ------------------------------------------------------------------
    // The identity legs — what the host registry keys and indexes on
    // ------------------------------------------------------------------

    public function test_the_entry_class_implements_the_shared_metadata_source_contract(): void
    {
        // The exact predicate the host PluginLoader gates registration on
        // (`$instance instanceof MetadataSourceInterface`). assertInstanceOf
        // rather than assertTrue(instanceof) so the pin also names the shape
        // the registry receives.
        $this->assertInstanceOf(
            MetadataSourceInterface::class,
            new AniListPlugin(),
            'the manifest declares type metadata-provider; the entry class must implement the shared contract the host registers on, or the declared identity is a claim with no code behind it (anilist-010)'
        );
    }

    public function test_the_interface_legs_exist_on_the_entry_class(): void
    {
        $reflected = new \ReflectionClass(AniListPlugin::class);
        $declared = array_map(
            static fn (\ReflectionMethod $m): string => $m->getName(),
            $reflected->getMethods(\ReflectionMethod::IS_PUBLIC)
        );

        foreach (['sourceName', 'supportedMediaTypes', 'search', 'getDetails', 'getImages'] as $leg) {
            $this->assertContains($leg, $declared, "MetadataSourceInterface::{$leg}() must be public on the entry class");
        }
    }

    public function test_source_name_is_the_canonical_slug_and_the_class_constant(): void
    {
        $plugin = new AniListPlugin();

        $this->assertSame(AniListPlugin::SOURCE_NAME, $plugin->sourceName());
        $this->assertSame('anilist', $plugin->sourceName());
        // The contract's own grammar: a persisted ordering key, lowercase
        // slug-style ASCII. Pin it so a rename cannot quietly orphan every
        // admin priority list that already names this source.
        $this->assertMatchesRegularExpression(
            '/^[a-z][a-z0-9]*$/',
            $plugin->sourceName(),
            'sourceName() must stay a lowercase slug — it is a persisted ordering key'
        );
    }

    public function test_supported_media_types_are_host_item_types_and_never_the_anime_label(): void
    {
        $plugin = new AniListPlugin();

        $this->assertSame(['series', 'movie'], $plugin->supportedMediaTypes());
        // `anime` is a scanner/library label, not a media_items type: a source
        // indexed under it is never consulted (the anidb/myanimelist law).
        $this->assertNotContains(
            'anime',
            $plugin->supportedMediaTypes(),
            'indexing this source under the `anime` label would make it permanently unconsultable'
        );
    }

    // ------------------------------------------------------------------
    // The no-HTTP decline gate (all three legs, both refusals)
    // ------------------------------------------------------------------

    public function test_search_declines_without_http_when_unconfigured(): void
    {
        $api = new TriadeCountingApi();
        $plugin = $this->unconfiguredPlugin($api);

        $this->assertSame([], $plugin->search('Naruto'));
        $this->assertSame(0, $api->searchDials, 'an unconfigured plugin must not spend an AniList request');
    }

    public function test_get_details_declines_without_http_when_unconfigured(): void
    {
        $api = new TriadeCountingApi();
        $plugin = $this->unconfiguredPlugin($api);

        $this->assertSame([], $plugin->getDetails('1'));
        $this->assertSame(0, $api->detailsDials);
    }

    public function test_get_images_declines_without_http_when_unconfigured(): void
    {
        $api = new TriadeCountingApi();
        $plugin = $this->unconfiguredPlugin($api);

        $this->assertSame([], $plugin->getImages('1'));
        $this->assertSame(0, $api->detailsDials);
    }

    public function test_every_leg_declines_without_http_while_the_auth_circuit_is_latched(): void
    {
        $api = new TriadeCountingApi();
        $plugin = $this->configuredPlugin($api);
        // phlix-anilist-016: three answered 401/403s latch the circuit; the
        // drain refuses to re-dial a refused bearer, and the host-facing
        // surface must refuse for the same reason.
        $this->setProp($plugin, 'connectionFailed', true);

        $this->assertSame([], $plugin->search('Naruto'));
        $this->assertSame([], $plugin->getDetails('1'));
        $this->assertSame([], $plugin->getImages('1'));
        $this->assertSame(
            0,
            $api->searchDials + $api->detailsDials,
            'a latched circuit must stop the registered source spending the shared account budget too'
        );
    }

    public function test_search_refuses_a_blank_query_before_any_dial(): void
    {
        $api = new TriadeCountingApi();
        $plugin = $this->configuredPlugin($api);

        $this->assertSame([], $plugin->search('   '));
        $this->assertSame(0, $api->searchDials);
    }

    public function test_details_and_images_refuse_a_non_numeric_id_before_any_dial(): void
    {
        $api = new TriadeCountingApi();
        $plugin = $this->configuredPlugin($api);

        foreach (['', '0', '-7', '1.5', 'NaN', ' 1', '1 ', '12x', '9999999999999999999999'] as $junk) {
            $this->assertSame([], $plugin->getDetails($junk), "id '{$junk}' is not a dialable AniList media id");
            $this->assertSame([], $plugin->getImages($junk), "id '{$junk}' is not a dialable AniList media id");
        }

        $this->assertSame(0, $api->detailsDials, 'an id the plugin could not dial must never reach the transport');
    }

    // ------------------------------------------------------------------
    // search() — row shaping
    // ------------------------------------------------------------------

    public function test_search_narrows_rows_to_the_host_triad_shape(): void
    {
        $api = new TriadeCountingApi();
        $api->searchRows = [
            [
                'id' => 100,
                'title' => ['romaji' => 'Naruto'],
                'description' => 'A <i>boy</i> and his village.',
                'coverImage' => ['large' => 'https://cdn.anilist.co/img/n-large.jpg'],
            ],
        ];
        $plugin = $this->configuredPlugin($api);

        $rows = $plugin->search('Naruto');

        $this->assertSame(1, $api->searchDials, 'one search is one round trip');
        $this->assertSame(
            [
                'id' => '100',
                'title' => 'Naruto',
                'overview' => 'A boy and his village.',
                'poster_path' => 'https://cdn.anilist.co/img/n-large.jpg',
            ],
            $rows[0],
            'the row carries the contract keys only: id as a decimal string, romaji title, markup-stripped overview, poster path'
        );
    }

    public function test_search_drops_rows_without_a_usable_id(): void
    {
        $api = new TriadeCountingApi();
        $api->searchRows = [
            ['id' => null, 'title' => ['romaji' => 'Ghost']],
            ['id' => 0, 'title' => ['romaji' => 'Zero']],
            ['id' => -3, 'title' => ['romaji' => 'Negative']],
            ['id' => '12', 'title' => ['romaji' => 'String Id']],
            ['title' => ['romaji' => 'No Id At All']],
        ];
        $plugin = $this->configuredPlugin($api);

        $this->assertSame([], $plugin->search('anything'), 'a row with no usable external id cannot feed getDetails(), so it drops rather than riding a cast of junk');
    }

    public function test_search_carries_absent_enrichments_as_absent_never_empty_string(): void
    {
        $api = new TriadeCountingApi();
        $api->searchRows = [
            ['id' => 7, 'title' => ['romaji' => ''], 'description' => null, 'coverImage' => ['large' => 'http://insecure.example/x.jpg']],
            ['id' => 8, 'title' => null],
        ];
        $plugin = $this->configuredPlugin($api);

        $rows = $plugin->search('x');

        $this->assertCount(2, $rows);
        $this->assertSame(['id' => '7'], $rows[0], 'an empty title, a null description and a non-https cover are ABSENT, not present-empty — the host reads a present-empty back as a value (the phlix-myanimelist-047 law)');
        $this->assertSame(['id' => '8'], $rows[1]);
    }

    public function test_search_prefers_the_larger_cover_rendition_and_falls_back(): void
    {
        $api = new TriadeCountingApi();
        $api->searchRows = [
            ['id' => 1, 'coverImage' => ['large' => 'https://cdn/l.jpg', 'extraLarge' => 'https://cdn/xl.jpg']],
            ['id' => 2, 'coverImage' => ['large' => 'https://cdn/l2.jpg']],
        ];
        $plugin = $this->configuredPlugin($api);

        $rows = $plugin->search('x');

        $this->assertSame('https://cdn/xl.jpg', $rows[0]['poster_path'] ?? null, 'extraLarge is the richer poster and wins when present');
        $this->assertSame('https://cdn/l2.jpg', $rows[1]['poster_path'] ?? null, 'large is the documented fallback');
    }

    public function test_search_ignores_unknown_option_keys_without_changing_the_request(): void
    {
        $api = new TriadeCountingApi();
        $plugin = $this->configuredPlugin($api);

        $plugin->search('Witch Hat Atelier', ['year' => 2025, 'language' => 'ja', 'nonsense' => true]);

        $this->assertSame(
            ['Witch Hat Atelier', 1, 25],
            $api->lastSearchArgs,
            'the contract permits an implementation to ignore an optional hint; the pinned searchAnime() request shape (S-anilist-022) carries no year argument, so the hint must not mutate the dial'
        );
    }

    // ------------------------------------------------------------------
    // getDetails() — canonical vocabulary, built by omission
    // ------------------------------------------------------------------

    public function test_get_details_emits_only_the_canonical_merge_vocabulary(): void
    {
        $api = new TriadeCountingApi();
        $api->entries[100] = [
            'id' => 100,
            'idMal' => 20,
            'title' => ['romaji' => 'Naruto', 'english' => 'Naruto', 'native' => 'ナルト'],
            'description' => 'A boy and his village.',
            'averageScore' => 80,
            'popularity' => 900,
            'genres' => ['Action', 'Adventure'],
            'format' => 'TV',
            'status' => 'FINISHED',
            'episodes' => 220,
            'duration' => 23,
            'chapters' => null,
            'volumes' => null,
            'season' => 'SPRING',
            'seasonYear' => 2002,
            'startDate' => ['year' => 2002, 'month' => 9, 'day' => 27],
            'coverImage' => ['large' => 'https://cdn/n-large.jpg', 'extraLarge' => 'https://cdn/n-xl.jpg'],
            'bannerImage' => 'https://cdn/n-banner.jpg',
            'nextAiringEpisode' => null,
        ];
        $plugin = $this->configuredPlugin($api);

        $details = $plugin->getDetails('100');

        $this->assertSame(
            [
                'external_ids' => ['anilist' => '100', 'mal' => '20'],
                'title' => 'Naruto',
                'overview' => 'A boy and his village.',
                'poster_url' => 'https://cdn/n-xl.jpg',
                'backdrop_url' => 'https://cdn/n-banner.jpg',
                'genres' => ['Action', 'Adventure'],
                'year' => 2002,
                'runtime' => 23,
            ],
            $details,
            'the triad answers exactly what FieldMappers::fromGeneric() reads — nothing else'
        );
    }

    public function test_get_details_never_carries_the_rich_drain_projection_or_a_host_rating(): void
    {
        $api = new TriadeCountingApi();
        $api->entries[1] = [
            'id' => 1,
            'idMal' => 1,
            'averageScore' => 75,
            'popularity' => 10,
            'favourites' => 5,
            'format' => 'TV',
            'status' => 'RELEASING',
            'season' => 'WINTER',
            'seasonYear' => 2024,
            'episodes' => 12,
            'chapters' => 200,
            'volumes' => 9,
            'nextAiringEpisode' => ['episode' => 5, 'airingAt' => 1_700_000_000],
        ];
        $plugin = $this->configuredPlugin($api);

        $details = $plugin->getDetails('1');

        foreach (['anilist_id', 'mal_id', 'title_romaji', 'format', 'status', 'season', 'episodes', 'chapters', 'volumes', 'next_airing_episode', 'average_score', 'popularity', 'favourites', 'ratings', 'imdb_rating', 'imdb_votes'] as $forbidden) {
            $this->assertArrayNotHasKey(
                $forbidden,
                $details,
                "the triad must not advertise `{$forbidden}`: the drain owns the rich anilist_* namespace, and the host's metadata_ratings.source ENUM has no anilist member — a surfaced ratings row is dropped by the matcher's non-enum guard, never stored"
            );
        }
    }

    public function test_get_details_always_carries_external_ids_and_omits_an_unusable_mal_cross_reference(): void
    {
        $api = new TriadeCountingApi();
        $api->entries[5] = ['id' => 5];
        $api->entries[6] = ['id' => 6, 'idMal' => 0];
        $api->entries[7] = ['id' => 7, 'idMal' => '123'];
        $plugin = $this->configuredPlugin($api);

        $this->assertSame(['anilist' => '5'], $plugin->getDetails('5')['external_ids'] ?? null, 'external_ids is the one key a caller can count on; a missing idMal is absent, not null');
        $this->assertSame(['anilist' => '6'], $plugin->getDetails('6')['external_ids'] ?? null);
        $this->assertSame(['anilist' => '7'], $plugin->getDetails('7')['external_ids'] ?? null, 'a non-int idMal is refused, not cast');
    }

    public function test_get_details_bounds_the_remote_year_like_the_stored_dates(): void
    {
        $api = new TriadeCountingApi();
        $api->entries[1] = ['id' => 1, 'seasonYear' => 1899];
        $api->entries[2] = ['id' => 2, 'seasonYear' => 2101];
        $api->entries[3] = ['id' => 3, 'seasonYear' => '2002'];
        $api->entries[4] = ['id' => 4, 'seasonYear' => null, 'startDate' => ['year' => 1999]];
        $api->entries[5] = ['id' => 5, 'seasonYear' => null, 'startDate' => ['year' => 3000]];
        $plugin = $this->configuredPlugin($api);

        $this->assertArrayNotHasKey('year', $plugin->getDetails('1'), 'a pre-1900 year is refused (S-anilist-011 bounds), never clamped into a plausible date');
        $this->assertArrayNotHasKey('year', $plugin->getDetails('2'));
        $this->assertArrayNotHasKey('year', $plugin->getDetails('3'), 'a string year is refused, not cast');
        $this->assertSame(1999, $plugin->getDetails('4')['year'] ?? null, 'startDate.year is the documented fallback leg');
        $this->assertArrayNotHasKey('year', $plugin->getDetails('5'));
    }

    public function test_get_details_degrades_a_failed_dial_to_the_empty_shape_without_throwing(): void
    {
        $api = new TriadeCountingApi();
        $api->throwOnDetails = new AniListApiException('rate limited', 429);
        $logger = new TriadeRecordingLogger();
        $plugin = $this->configuredPlugin($api);
        $this->setProp($plugin, 'logger', $logger);

        $this->assertSame([], $plugin->getDetails('42'), 'a hiccup must not break the host\'s resolution of an item — the contract\'s empty answer, plus one warning line');
        $this->assertSame(
            1,
            $logger->countAtLeast('warning'),
            'a degraded lookup is announced, never silent'
        );
    }

    public function test_get_details_answers_the_empty_shape_for_a_documented_not_found(): void
    {
        $api = new TriadeCountingApi();
        $api->entries[9] = null; // getMediaById's documented null arm
        $plugin = $this->configuredPlugin($api);

        $this->assertSame([], $plugin->getDetails('9'));
    }

    // ------------------------------------------------------------------
    // getImages() — canonical groups
    // ------------------------------------------------------------------

    public function test_get_images_groups_by_role_with_the_richer_rendition_first(): void
    {
        $api = new TriadeCountingApi();
        $api->entries[1] = [
            'id' => 1,
            'coverImage' => ['large' => 'https://cdn/l.jpg', 'extraLarge' => 'https://cdn/xl.jpg'],
            'bannerImage' => 'https://cdn/banner.jpg',
        ];
        $plugin = $this->configuredPlugin($api);

        $this->assertSame(
            [
                'poster' => [['url' => 'https://cdn/xl.jpg'], ['url' => 'https://cdn/l.jpg']],
                'backdrop' => [['url' => 'https://cdn/banner.jpg']],
            ],
            $plugin->getImages('1')
        );
    }

    public function test_get_images_omits_an_empty_group_instead_of_emitting_it(): void
    {
        $api = new TriadeCountingApi();
        $api->entries[1] = ['id' => 1, 'coverImage' => ['large' => 'https://cdn/l.jpg']];
        $api->entries[2] = ['id' => 2, 'bannerImage' => 'https://cdn/banner.jpg'];
        $api->entries[3] = ['id' => 3, 'coverImage' => ['large' => 'ftp://nope/x.jpg']];
        $plugin = $this->configuredPlugin($api);

        $this->assertSame(['poster' => [['url' => 'https://cdn/l.jpg']]], $plugin->getImages('1'), 'no banner means NO backdrop key, not an empty group');
        $this->assertSame(['backdrop' => [['url' => 'https://cdn/banner.jpg']]], $plugin->getImages('2'));
        $this->assertSame([], $plugin->getImages('3'), 'a non-https cover never crosses the surface');
    }

    public function test_get_images_degrades_a_failed_dial_to_the_empty_shape(): void
    {
        $api = new TriadeCountingApi();
        $api->throwOnDetails = new AniListApiException('boom');
        $plugin = $this->configuredPlugin($api);

        $this->assertSame([], $plugin->getImages('42'));
    }

    // ------------------------------------------------------------------
    // The dial path shares the drain's client (and therefore its budget seam)
    // ------------------------------------------------------------------

    public function test_the_triad_reuses_the_lazily_built_client_rather_than_constructing_its_own(): void
    {
        $plugin = new AniListPlugin();
        $this->setProp($plugin, 'settings', new AniListSettings(
            accessToken: 'test-token',
            username: 'testuser',
        ));
        $this->setProp($plugin, 'enabled', true);

        // No api injected: ensureApi() builds the real HttpClient-backed
        // client, which is the one carrying the shared-budget re-claim seam
        // (phlix-anilist-032). A triad that built its own transport would
        // spend the account's ~90 req/min outside that ledger.
        $this->assertSame(null, $this->prop($plugin, 'api')->getValue($plugin));
        $reflection = new \ReflectionMethod(AniListPlugin::class, 'ensureApi');
        $reflection->invoke($plugin);
        $built = $this->prop($plugin, 'api')->getValue($plugin);
        $this->assertInstanceOf(AniListApi::class, $built);
    }

    // ------------------------------------------------------------------
    // Manifest, entry class and README agree on the identity (acceptance)
    // ------------------------------------------------------------------

    public function test_the_manifest_type_the_class_constant_and_the_contract_all_agree(): void
    {
        $manifest = $this->manifest();

        // The declared identity is the one the class carries...
        $this->assertArrayHasKey('type', $manifest);
        $this->assertSame(
            AniListPlugin::PLUGIN_TYPE,
            $manifest['type'],
            'plugin.json type and AniListPlugin::PLUGIN_TYPE drifted — the manifest is what the host reads'
        );
        $this->assertSame('metadata-provider', $manifest['type']);

        // ...and the declared entry is the class implementing the contract, so
        // the instanceof gate the host keys registration on really fires. The
        // instance is built from the MANIFEST's own FQCN string, not the class
        // constant, so the pin proves the shipped wiring is the contract-
        // bearing class.
        $entry = $manifest['entry'] ?? null;
        $this->assertIsString($entry);
        $this->assertSame(AniListPlugin::class, $entry);
        $this->assertInstanceOf(
            MetadataSourceInterface::class,
            (new \ReflectionClass($entry))->newInstanceWithoutConstructor(),
            'the manifest entry class must implement the shared contract — a declared metadata-provider whose entry does not is the anilist-010 defect this step cured'
        );
    }

    public function test_the_readme_carries_the_provider_identity_section_naming_the_source(): void
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');
        $normalised = (string) preg_replace('/\s+/', ' ', $readme);

        $this->assertStringContainsString(
            '## Provider identity',
            $readme,
            'the README must document the adopted identity — the acceptance requires manifest and docs to agree'
        );
        $this->assertStringContainsString(
            'MetadataSourceInterface',
            $readme,
            'the README names the contract the entry class now implements'
        );
        // The source name an admin types into metadata.provider_priority must
        // be documented, and it must be the constant the code answers.
        $this->assertStringContainsString(
            'SOURCE_NAME',
            $readme,
            'the README must name the canonical source identity it documents'
        );
        $this->assertMatchesRegularExpression(
            '/`anilist`/',
            $readme,
            'the canonical source name appears in the README identity section'
        );
        // The honest-scope half: the docs must not overclaim that the priority
        // list gates consultation, nor that the score reaches host ratings.
        $this->assertStringContainsString(
            'registration, not the priority list, is the gate',
            $normalised,
            'the README states the priority-list scope the host code actually implements'
        );
        $this->assertStringContainsString(
            'no `anilist` member',
            $normalised,
            'the README states why the AniList score is not surfaced as a host rating'
        );
    }

    public function test_the_enabled_setting_describes_the_pipeline_the_master_switch_gates(): void
    {
        $settings = $this->manifest()['settings'] ?? null;
        $this->assertIsArray($settings);

        $enabled = $settings['enabled'] ?? null;
        $this->assertIsArray($enabled);

        $description = $enabled['description'] ?? null;
        $this->assertIsString($description);
        // The master switch gates the registered source too (sourceGateOpen()
        // refuses a disabled plugin), so the manifest's one-line purpose
        // sentence must name the pipeline — not only the plugin's own chains.
        $this->assertStringContainsString(
            'metadata-provider pipeline',
            $description,
            'the `enabled` description must name the host pipeline the switch also gates, or the manifest understates what turning it off stops'
        );
        $this->assertStringContainsString(
            AniListPlugin::SOURCE_NAME,
            $description,
            'the manifest names the source identity by the same string sourceName() answers'
        );
        // The anilist-063 dialog law: the manifest side stays a one-line
        // sentence (the README carries the expanded lore).
        $this->assertStringNotContainsString(
            "\n",
            $description,
            'the manifest description must stay a one-line purpose sentence'
        );
    }
}

/**
 * Counting AniListApi double: records which triad wrappers dialed and answers
 * canned shapes. The transport it wraps throws on use, so any dial that
 * reached the real client would be a loud failure rather than a silent
 * network call.
 */
class TriadeCountingApi extends AniListApi
{
    public int $searchDials = 0;

    public int $detailsDials = 0;

    /** @var list<array{0: string, 1: int, 2: int}> */
    public array $searchCalls = [];

    /** @var array<int, array<string, mixed>|null> media id => canned entry */
    public array $entries = [];

    /** @var list<array<array-key, mixed>> canned search rows */
    public array $searchRows = [];

    public ?AniListApiException $throwOnDetails = null;

    /** @var array{0: string, 1: int, 2: int}|null */
    public ?array $lastSearchArgs = null;

    public function __construct()
    {
        parent::__construct(new TriadeUnusedHttp(), 'test-token', new \Psr\Log\NullLogger());
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    public function searchAnime(string $search, int $page = 1, int $perPage = 25): array
    {
        $this->searchDials++;
        $this->searchCalls[] = [$search, $page, $perPage];
        $this->lastSearchArgs = [$search, $page, $perPage];

        return $this->searchRows;
    }

    /**
     * @return array<array-key, mixed>|null
     */
    public function getMediaById(int $id): ?array
    {
        $this->detailsDials++;

        if ($this->throwOnDetails !== null) {
            throw $this->throwOnDetails;
        }

        if (array_key_exists($id, $this->entries)) {
            return $this->entries[$id];
        }

        return ['id' => $id];
    }
}

/**
 * Transport double that refuses to be used: the point is that the triad's
 * decline path performs no HTTP at all.
 */
final class TriadeUnusedHttp implements HttpClientInterface
{
    public function post(string $url, array $data, array $headers = []): array
    {
        throw new \LogicException('the triad decline path must never reach the transport');
    }

    public function get(string $url, array $params = [], array $headers = []): array
    {
        throw new \LogicException('the triad decline path must never reach the transport');
    }
}

/**
 * PSR-3 recorder counting records at or above a given level.
 */
final class TriadeRecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string}> */
    public array $records = [];

    public function log($level, string|\Stringable $message, array $context = []): void
    {
        // PSR-3 types $level string|\Stringable in practice; the parent
        // signature is untyped, so narrow instead of casting mixed.
        $this->records[] = [
            'level' => is_scalar($level) ? (string) $level : 'unknown',
            'message' => (string) $message,
        ];
    }

    public function countAtLeast(string $level): int
    {
        $rank = ['debug' => 0, 'info' => 1, 'notice' => 2, 'warning' => 3, 'error' => 4, 'critical' => 5, 'alert' => 6, 'emergency' => 7];
        $floor = $rank[$level] ?? 0;

        $count = 0;
        foreach ($this->records as $record) {
            if (($rank[$record['level']] ?? 0) >= $floor) {
                $count++;
            }
        }

        return $count;
    }
}
