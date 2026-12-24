<?php

/**
 * ANL-020 — the SDL anchor covers EVERY projection, not just ToggleFavourite.
 *
 * Finding anilist-020: the repo's external anchor — verifying emitted
 * GraphQL shapes against a RECORDED upstream introspection fragment under
 * tests/Fixtures/ instead of against the plugin's own strings — was applied
 * to the ToggleFavourite mutation only. Every query projection (MEDIA_FIELDS
 * and its search/lookup wrappers, the walk list selection, Viewer,
 * GetMediaListProgress) was maintained as string literals pinned by tests
 * asserting the strings the CODE SENDS. A pin like that survives any
 * upstream rename: it can only ever go green.
 *
 * This suite generalizes the harness
 * {@see AniListSchemaAnchor} (query grammar, inline arguments at every
 * selection level, enum/list/scalar literal checks, variable-type checks
 * against recorded argument types) and runs EVERY operation AniListApi
 * dispatches through it, against the fresh full capture in
 * tests/Fixtures/anilist-query-schema.json (provenance + re-record command:
 * its sibling .meta.json).
 *
 * The finding's own live example is the payoff: the walk's `updated_at_ge`
 * delta filter is CONVICTED here. The deferred endpoint confirmation named
 * in AniListApi::getUserAnimeList()'s docblock (phlix-anilist-019) is this
 * lane's one-shot capture: upstream Page.mediaList does not define an
 * `updated_at_ge` argument (recorded arg list below, and a live probe of
 * graphql.anilist.co answered the delta shape with
 * `Unknown argument "updated_at_ge" on field "mediaList" of type "Page"`),
 * so the armed delta wire can only ever 400. The anchor says so in CI from
 * now on; curing the wire is a behavior change beyond this harness step and
 * is reported for the owner queue.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListApi;
use Phlix\Plugins\Metadata\AniList\HttpClientInterface;
use Phlix\Tests\Unit\Plugins\Metadata\AniList\Support\AniListSchemaAnchor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AniListQueryProjectionAnchorTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../Fixtures/anilist-query-schema.json';

    /**
     * Build an AniListApi whose transport records the dispatched payload and
     * answers with a well-formed empty envelope (the wrappers must not throw
     * before the wire has been captured).
     */
    private static function recordingApi(): array
    {
        $http = new class implements HttpClientInterface {
            /** @var array<string, mixed> */
            public array $lastData = [];

            public function post(string $url, array $data, array $headers = []): array
            {
                $this->lastData = $data;

                return ['data' => [
                    'Page' => ['media' => [], 'mediaList' => []],
                    'Media' => null,
                    'Viewer' => null,
                    'SaveMediaListEntry' => [],
                    'ToggleFavourite' => [],
                ]];
            }

            public function get(string $url, array $params = [], array $headers = []): array
            {
                return $this->post($url, $params, $headers);
            }
        };

        return [$http, new AniListApi($http, 'test-access-token', new NullLogger())];
    }

    /**
     * Anchor the document + variables a dispatch rode.
     *
     * @param object{lastData: array<string, mixed>} $http
     */
    private function anchorLastDispatch(object $http, string $context): void
    {
        /** @var mixed $query */
        $query = $http->lastData['query'] ?? null;
        $this->assertIsString($query, $context . ': the dispatched payload must carry a string query');
        /** @var mixed $variables */
        $variables = $http->lastData['variables'] ?? null;
        $this->assertIsArray($variables, $context . ': the dispatched payload must carry a variables map');

        AniListSchemaAnchor::fromFixture(self::FIXTURE)->anchor($query, $variables, $context);
    }

    /**
     * Every operation AniListApi dispatches, except the armed delta arm
     * (convicted separately below) and ToggleFavourite — whose return type
     * `Favourites` is recorded in the sibling fixture and which the existing
     * AniListApiTest::testToggleFavoriteMutationIsPinnedToTheRecordedUpstreamSchema
     * already anchors. The SaveMediaListEntry mutations ride here because
     * this capture records the Mutation type they resolve against.
     *
     * @return array<string, array{0: string, 1: callable(AniListApi): mixed}>
     */
    public static function projections(): array
    {
        return [
            'searchAnime' => ['SearchAnime', static fn (AniListApi $api): mixed => $api->searchAnime('One Piece', 2, 25)],
            'searchManga' => ['SearchManga', static fn (AniListApi $api): mixed => $api->searchManga('Berserk', 1, 50)],
            'getMediaById' => ['GetMedia', static fn (AniListApi $api): mixed => $api->getMediaById(42)],
            'getMediaByMalId' => ['GetMediaByMalId', static fn (AniListApi $api): mixed => $api->getMediaByMalId(21)],
            'getMediaByMalIds' => ['GetMediaByMalIds', static fn (AniListApi $api): mixed => $api->getMediaByMalIds([21, 22])],
            'getMediaByIds' => ['GetMediaByIds', static fn (AniListApi $api): mixed => $api->getMediaByIds([42, 43])],
            'viewer' => ['Viewer', static fn (AniListApi $api): mixed => $api->viewer()],
            'getMediaListProgress' => ['GetMediaListProgress', static fn (AniListApi $api): mixed => $api->getMediaListProgress(42)],
            'anime list (status arm)' => ['GetUserAnimeList', static fn (AniListApi $api): mixed => $api->getUserAnimeList('testuser', 'CURRENT', 1, 50)],
            'anime list (no-status arm)' => ['GetUserAnimeList', static fn (AniListApi $api): mixed => $api->getUserAnimeList('testuser')],
            'manga list (status arm)' => ['GetUserMangaList', static fn (AniListApi $api): mixed => $api->getUserMangaList('testuser', 'PLANNING')],
            'manga list (no-status arm)' => ['GetUserMangaList', static fn (AniListApi $api): mixed => $api->getUserMangaList('testuser')],
            'saveEpisodeProgress' => ['SaveEpisodeProgress', static fn (AniListApi $api): mixed => $api->saveEpisodeProgress(42, 5, 80, 'CURRENT')],
            'updateStatus' => ['UpdateStatus', static fn (AniListApi $api): mixed => $api->updateStatus(42, 'COMPLETED', 90, 24)],
        ];
    }

    /**
     * @param callable(AniListApi): mixed $call
     */
    #[DataProvider('projections')]
    public function testEveryEmittedOperationAnchorsAgainstTheRecordedSchema(string $name, callable $call): void
    {
        [$http, $api] = self::recordingApi();
        $call($api);

        $this->anchorLastDispatch($http, $name);
    }

    /**
     * The MEDIA_FIELDS roster — the six media lookups' shared selection —
     * member by member against the recorded Media type, so a field that
     * joins the const without upstream reality reddens here even before any
     * wire is dispatched.
     */
    public function testMediaFieldsRosterIsRecordedUpstream(): void
    {
        $reflection = new \ReflectionClass(AniListApi::class);
        $mediaFields = $reflection->getConstant('MEDIA_FIELDS');
        $this->assertIsString($mediaFields, 'the anchor reads the MEDIA_FIELDS const by reflection');

        $anchor = AniListSchemaAnchor::fromFixture(self::FIXTURE);
        $checked = 0;

        foreach (preg_split('/\R/', trim($mediaFields)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            // The top-level field name is the line's leading identifier:
            // `title { romaji english native }` -> title,
            // `description(asHtml: false)` -> description.
            $matched = preg_match('/\A([A-Za-z_][A-Za-z0-9_]*)/', $line, $m);
            $this->assertSame(1, $matched, 'MEDIA_FIELDS line outside the anchor grammar: ' . $line);
            $this->assertTrue(
                $anchor->hasField('Media', $m[1]),
                'MEDIA_FIELDS selects Media.' . $m[1] . ', which the recorded upstream schema does not define'
            );
            $checked++;
        }

        $this->assertGreaterThanOrEqual(20, $checked, 'the roster walk must cover the whole const');
    }

    /**
     * The finding's live example, confirmed: the walk's delta filter is not
     * an upstream argument. The record shows it (assertion below) and the
     * anchor convicts the armed wire (expectException), so the fabricated
     * filter can never be certified — and curing it as BEHAVIOR has an
     * offline verdict to point at.
     */
    public function testTheWalkDeltaFilterIsNotAnUpstreamArgument(): void
    {
        $anchor = AniListSchemaAnchor::fromFixture(self::FIXTURE);

        $this->assertFalse(
            $anchor->hasFieldArgument('Page', 'mediaList', 'updated_at_ge'),
            'if upstream ever ADDS updated_at_ge this reddens first, and the conviction below flips to a clean anchor'
        );

        // The recorded mediaList filters that DO exist — the nearest
        // upstream neighbors the cure conversation must weigh.
        $this->assertTrue($anchor->hasFieldArgument('Page', 'mediaList', 'userName'));
        $this->assertTrue($anchor->hasFieldArgument('Page', 'mediaList', 'status'));
        $this->assertTrue($anchor->hasFieldArgument('Page', 'mediaList', 'sort'));

        [$http, $api] = self::recordingApi();
        $api->getUserAnimeList('testuser', 'CURRENT', 1, 50, 1700000000);

        $this->expectException(\PHPUnit\Framework\ExpectationFailedException::class);
        $this->expectExceptionMessageMatches('/updated_at_ge/');

        $this->anchorLastDispatch($http, 'GetUserAnimeList (delta arm)');
    }

    /**
     * The full walk wire WITHOUT a watermark is the arm production dials
     * today when no cursor is trusted — it must anchor clean (it does not
     * reach for the fabricated filter), which is what keeps the conviction
     * above precise instead of blanket.
     */
    public function testTheFullWalkArmStillAnchorsClean(): void
    {
        [$http, $api] = self::recordingApi();
        $api->getUserAnimeList('testuser', 'CURRENT', 1, 50, 0);

        $this->assertStringNotContainsString('updated_at_ge', (string) $http->lastData['query']);
        $this->anchorLastDispatch($http, 'GetUserAnimeList (watermark below 1)');
    }

    /**
     * Mutation check from the acceptance: planting a bogus field name into a
     * projection reddens the anchor. This probes the checker itself (the way
     * the ToggleFavourite anchor probes its superseded selection) so a
     * harness that ever stops descending convicts itself first.
     */
    public function testABogusFieldNameReddensTheAnchor(): void
    {
        $anchor = AniListSchemaAnchor::fromFixture(self::FIXTURE);

        $this->expectException(\PHPUnit\Framework\ExpectationFailedException::class);
        $this->expectExceptionMessageMatches('/does not define/');

        $anchor->anchor(
            'query Probe { Page(perPage: 1) { media { id bogusFieldFromTheFuture } } }',
            [],
            'regression probe'
        );
    }

    /**
     * Second mutation check: a bogus ARGUMENT name at a selection level
     * (not just the root) is convicted too — the generalization the
     * ToggleFavourite-only grammar could not express.
     */
    public function testABogusArgumentNameReddensTheAnchor(): void
    {
        $anchor = AniListSchemaAnchor::fromFixture(self::FIXTURE);

        $this->expectException(\PHPUnit\Framework\ExpectationFailedException::class);
        $this->expectExceptionMessageMatches('/notFoundFilter/');

        $anchor->anchor(
            'query Probe { Page(perPage: 1) { media(notFoundFilter: true) { id } } }',
            [],
            'regression probe'
        );
    }

    /**
     * Third mutation check: a bogus enum literal. `type: ANIME` is real
     * grammar the code emits; a renamed member must not pass on the strength
     * of being a bare word.
     */
    public function testABogusEnumLiteralReddensTheAnchor(): void
    {
        $anchor = AniListSchemaAnchor::fromFixture(self::FIXTURE);

        $this->expectException(\PHPUnit\Framework\ExpectationFailedException::class);
        $this->expectExceptionMessageMatches('/ANIMELIST/');

        $anchor->anchor(
            'query Probe { Page(perPage: 1) { media(type: ANIMELIST) { id } } }',
            [],
            'regression probe'
        );
    }

    /**
     * A variable whose declared type does not match the upstream argument it
     * rides is convicted — the argument-type half of "variable names exist
     * in the captured schema."
     */
    public function testAMistypedVariableReddensTheAnchor(): void
    {
        $anchor = AniListSchemaAnchor::fromFixture(self::FIXTURE);

        $this->expectException(\PHPUnit\Framework\ExpectationFailedException::class);
        $this->expectExceptionMessageMatches('/is declared String but upstream/');

        $anchor->anchor(
            'query Probe($perPage: String) { Page(perPage: $perPage) { media { id } } }',
            ['perPage' => 'ten'],
            'regression probe'
        );
    }

    /**
     * A dispatched variable the document never declares is a validation
     * error upstream, and the anchor says so.
     */
    public function testAnUndeclaredDispatchedVariableReddensTheAnchor(): void
    {
        $anchor = AniListSchemaAnchor::fromFixture(self::FIXTURE);

        $this->expectException(\PHPUnit\Framework\ExpectationFailedException::class);
        $this->expectExceptionMessageMatches('/never declares/');

        $anchor->anchor(
            'query Probe { Page(perPage: 1) { media { id } } }',
            ['ghost' => 1],
            'regression probe'
        );
    }
}
