<?php

/**
 * Sync-progress monotonicity and lookup-memo tests (minors batch W-min9).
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
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Transport recorder for the sync-progress suite: a scripted response queue with a
 * hard post-count. An exhausted queue THROWS, so assertions like "the stale
 * progress write was skipped" have teeth — an extra request is a loud failure,
 * not a silent empty answer. Queue entries are either response arrays (which
 * are returned) or Throwable instances (which are thrown from post()).
 */
final class SyncProgressTransportRecorder implements HttpClientInterface
{
    public int $postCount = 0;

    /** @var array<string, mixed> */
    public array $lastData = [];

    /** @var list<array<string, mixed>|\Throwable> */
    private array $queue;

    /** @param list<array<string, mixed>|\Throwable> $queue */
    public function __construct(array $queue = [])
    {
        $this->queue = $queue;
    }

    public function get(string $url, array $params = [], array $headers = []): array
    {
        return $this->next();
    }

    public function post(string $url, array $data, array $headers = []): array
    {
        // phlix-anilist-022 pairing check: "whose token is this" is answered
        // from the identity the test configures, WITHOUT consuming the queue
        // or counting toward postCount — the assertions pin the number of
        // SYNC requests (probe + save), and an unexpected extra sync request
        // stays the loud failure this recorder exists for.
        if (is_string($data['query'] ?? null) === true && str_contains($data['query'], 'query Viewer')) {
            return ['data' => ['Viewer' => ['id' => 7, 'name' => 'joe']]];
        }

        $this->postCount++;
        $this->lastData = $data;

        return $this->next();
    }

    /** @return array<string, mixed> */
    private function next(): array
    {
        if ($this->queue === []) {
            throw new \RuntimeException('SyncProgressTransportRecorder: unexpected extra request');
        }

        $item = array_shift($this->queue);

        if ($item instanceof \Throwable) {
            throw $item;
        }

        return $item;
    }
}

/**
 * Estate review campaign minors batch W-min9:
 * M-ANILIST-09 (unbounded Retry-After), M-ANILIST-11 (token custody),
 * M-ANILIST-14 (hardcoded anilist_favourite), M-ANILIST-15 (monotonic
 * progress + per-drain lookup memo), M-ANILIST-17 (wall-time wait deadline).
 */
final class AniListSyncProgressTest extends TestCase
{
    // ------------------------------------------------------------- 09 ----

    /**
     * A server-supplied Retry-After beyond the ceiling (misconfigured gateway,
     * stale header, adversarial answer) must NOT park the resident sync worker
     * — and must NOT be shortened into a silent fast ladder either
     * (phlix-anilist-031): retryAfterSeconds() answers null and request()
     * abandons the attempt with the typed error. The ceiling itself is still
     * honored.
     */
    public function testRetryAfterAboveCeilingAbandonsTheAttempt(): void
    {
        $client = new \Phlix\Plugins\Metadata\AniList\HttpClient(new NullLogger());
        $method = (new \ReflectionClass($client))->getMethod('retryAfterSeconds');

        $this->assertNull($method->invoke($client, '3600', 0), 'hour-long Retry-After must abandon, never fast-ladder (phlix-anilist-031)');
        $this->assertNull($method->invoke($client, '61', 1), 'Retry-After just above the 60s ceiling abandons too');
        $this->assertSame(60.0, $method->invoke($client, '60', 0), 'Retry-After AT the ceiling is still honored');
        $this->assertSame(10.0, $method->invoke($client, '10', 0), 'in-range Retry-After is honored verbatim');
        $this->assertSame(2.0, $method->invoke($client, '-5', 0), 'a malformed negative header still takes the ladder');
    }

    // ------------------------------------------------------------- 11 ----

    public function testAccessTokenIsNotPubliclyReadable(): void
    {
        $property = (new \ReflectionClass(AniListSettings::class))->getProperty('accessToken');

        $this->assertTrue($property->isPrivate(), 'bearer token property must be private (M-ANILIST-11)');
        $this->assertTrue(
            (new \ReflectionClass(AniListSettings::class))->hasMethod('accessToken'),
            'the token must be reachable through the explicit accessToken() accessor'
        );
    }

    public function testGeneralSerializerOmitsTokenByDefault(): void
    {
        $settings = new AniListSettings(accessToken: 's3cret', username: 'joe');

        $this->assertArrayNotHasKey('access_token', $settings->toArray());
        $this->assertSame('s3cret', $settings->toArray(true)['access_token'], 'explicit includeSecret still round-trips');
        $this->assertSame('s3cret', $settings->accessToken());
        // phlix-anilist-028: the export shape is complete — the 'enabled'
        // master toggle configure() reads rides in both arms.
        $this->assertArrayHasKey('enabled', $settings->toArray());
        $this->assertArrayHasKey('enabled', $settings->toArray(true));
    }

    public function testTokenNeverLeaksViaObjectSerialization(): void
    {
        $settings = new AniListSettings(accessToken: 's3cret', username: 'joe');

        $serialized = json_encode($settings);
        if (!is_string($serialized)) {
            $this->fail('settings must be json-encodable');
        }

        $this->assertStringNotContainsString('s3cret', $serialized, 'json_encode of settings must not carry the token');

        $spa = json_encode($settings->toSpaArray());
        if (!is_string($spa)) {
            $this->fail('the SPA view of settings must be json-encodable');
        }

        $this->assertStringNotContainsString('s3cret', $spa);
    }

    public function testEverySettingsReaderInSrcUsesTheAccessor(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/AniListPlugin.php');

        $this->assertStringNotContainsString(
            '$this->settings->accessToken ',
            $src,
            'property reads of the now-private token would fatal: the accessor must be used'
        );
    }

    // ------------------------------------------------------------- 14 ----

    public function testWatchlistMetadataNoLongerHardcodesFavouriteFalse(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/AniListPlugin.php');

        $this->assertStringNotContainsString(
            "'anilist_favourite'",
            $src,
            'the watchlist write hardwrote anilist_favourite=false although the flag is never fetched (M-ANILIST-14)'
        );
    }

    // ------------------------------------------------------------- 15 ----

    public function testGetMediaListProgressReadsViewerEntry(): void
    {
        $http = new SyncProgressTransportRecorder([
            ['data' => ['Media' => ['mediaListEntry' => ['progress' => 10]]]],
        ]);
        $api = new AniListApi($http, 'tok', new NullLogger());

        $this->assertSame(10, $api->getMediaListProgress(555));
        $query = $http->lastData['query'] ?? null;
        if (!is_string($query)) {
            $this->fail('the dispatched payload must carry a string query');
        }

        $this->assertStringContainsString('mediaListEntry', $query, 'the viewer-scoped field verified against the live schema must be the one queried');
        $this->assertStringContainsString('progress', $query);
    }

    public function testGetMediaListProgressNullWithoutEntry(): void
    {
        $http = new SyncProgressTransportRecorder([
            ['data' => ['Media' => ['mediaListEntry' => null]]],
        ]);
        $api = new AniListApi($http, 'tok', new NullLogger());

        $this->assertNull($api->getMediaListProgress(555));
    }

    public function testGetMediaListProgressMalformedTreatedAsAbsent(): void
    {
        $http = new SyncProgressTransportRecorder([
            ['data' => ['Media' => ['mediaListEntry' => ['progress' => 'garbage']]]],
        ]);
        $api = new AniListApi($http, 'tok', new NullLogger());

        $this->assertNull($api->getMediaListProgress(555));
    }

    public function testStaleProgressNeverWalksSavedProgressBackwards(): void
    {
        // Probe answers progress=10; episode 5 is OLDER, so the save mutation
        // must not be issued at all — an extra request throws in the recorder.
        $http = new SyncProgressTransportRecorder([
            ['data' => ['Media' => ['mediaListEntry' => ['progress' => 10]]]],
        ]);
        $plugin = $this->makePluginWithApi($http);

        $this->invokePrivate($plugin, 'syncProgressToAniList', [555, 5]);

        $this->assertSame(1, $http->postCount, 'stale progress write must be skipped after the probe');
    }

    public function testEqualProgressIsAlsoSkipped(): void
    {
        $http = new SyncProgressTransportRecorder([
            ['data' => ['Media' => ['mediaListEntry' => ['progress' => 7]]]],
        ]);
        $plugin = $this->makePluginWithApi($http);

        $this->invokePrivate($plugin, 'syncProgressToAniList', [555, 7]);

        $this->assertSame(1, $http->postCount);
    }

    public function testNewerProgressStillWrites(): void
    {
        $http = new SyncProgressTransportRecorder([
            ['data' => ['Media' => ['mediaListEntry' => ['progress' => 10]]]],
            ['data' => ['SaveMediaListEntry' => ['id' => 1, 'progress' => 12]]],
        ]);
        $plugin = $this->makePluginWithApi($http);

        $this->invokePrivate($plugin, 'syncProgressToAniList', [555, 12]);

        $this->assertSame(2, $http->postCount, 'newer progress must probe, then save');
    }

    public function testUnreadableProgressSkipsTheWrite(): void
    {
        // phlix-anilist-055: the old fail-open fell through to a blind save —
        // a host whose AniList reads are broken could clobber newer remote
        // progress with any stop. A failed probe now skips, so the save
        // response stays UNQUEUED: if the guard regresses to fail-open, the
        // extra request throws in the recorder (teeth).
        $http = new SyncProgressTransportRecorder([
            new AniListApiException('AniList API returned HTTP 500: boom'),
        ]);
        $plugin = $this->makePluginWithApi($http);

        $this->invokePrivate($plugin, 'syncProgressToAniList', [555, 3]);

        $this->assertSame(1, $http->postCount, 'a failed probe must not be followed by a blind write');
    }

    public function testEntryLookupsAreMemoizedWithinTheDrainCycle(): void
    {
        $http = new SyncProgressTransportRecorder([
            ['data' => ['Media' => ['id' => 555, 'idMal' => 1]]],
        ]);
        $plugin = $this->makePluginWithApi($http);

        $first = $this->invokePrivate($plugin, 'lookupAniListMetadata', [1]);
        $second = $this->invokePrivate($plugin, 'lookupAniListMetadata', [1]);

        $this->assertIsArray($first);
        $this->assertSame($first, $second, 'second lookup within the cycle must serve the memo');
        $this->assertSame(1, $http->postCount, 'memoized lookup must not re-hit the network');
    }

    public function testDefinitiveMissesAreMemoizedToo(): void
    {
        // getMediaByMalId maps the "Not found" envelope to null — an absence is
        // as stable as a hit within one drain cycle.
        $http = new SyncProgressTransportRecorder([
            ['errors' => [['message' => 'Not found']]],
        ]);
        $plugin = $this->makePluginWithApi($http);

        $this->assertNull($this->invokePrivate($plugin, 'lookupAniListMetadata', [4242]));
        $this->assertNull($this->invokePrivate($plugin, 'lookupAniListMetadata', [4242]));
        $this->assertSame(1, $http->postCount);
    }

    public function testTransientFailuresAreNotMemoized(): void
    {
        $http = new SyncProgressTransportRecorder([
            new AniListApiException('AniList API returned HTTP 503: temporarily down'),
            ['data' => ['Media' => ['id' => 555, 'idMal' => 1]]],
        ]);
        $plugin = $this->makePluginWithApi($http);

        $this->assertNull($this->invokePrivate($plugin, 'lookupAniListMetadata', [1]), 'failed lookup answers null for this call');

        // The retry passes through an equivalent argument list: the first
        // call's result must not be re-used here without a fresh dial.
        $args = [1];
        $entry = $this->invokePrivate($plugin, 'lookupAniListMetadata', $args);
        if (!is_array($entry)) {
            $this->fail('a transport failure must not poison the memo');
        }
        $this->assertSame(2, $http->postCount);
    }

    public function testMemoResetHookAndDrainCycleClearIt(): void
    {
        $plugin = $this->makePluginWithApi(new SyncProgressTransportRecorder());

        $reset = (new \ReflectionClass(AniListPlugin::class))->getMethod('resetLookupMemo');
        $reset->invoke($plugin);

        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/AniListPlugin.php');

        $this->assertMatchesRegularExpression(
            '/if \(\$this->enrichQueue === \[\]\) \{\s*\$this->resetLookupMemo\(\);/',
            $src,
            'the drain timer callback must reset the memo once the queue runs dry (cycle scoping, M-ANILIST-15)'
        );
    }

    // ------------------------------------------------------------- 17 ----

    public function testWaitLoopBudgetIsWallTimeNotNominalTicks(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/HttpClient.php');

        $this->assertStringContainsString('hrtime(true)', $src, 'the cooperative wait must deadline against monotonic time');
        $this->assertStringNotContainsString(
            '$waited += self::TICK_SEC',
            $src,
            'counting nominal ticks understates real elapsed time when ticks overrun on a loaded worker'
        );
    }

    // -------------------------------------------------------- helpers ----

    /** @param SyncProgressTransportRecorder $http */
    private function makePluginWithApi(SyncProgressTransportRecorder $http): AniListPlugin
    {
        $api = new AniListApi($http, 'tok', new NullLogger());

        return new class (
            new AniListSettings(accessToken: 'tok', username: 'joe', syncEnabled: true),
            new NullLogger(),
            $api
        ) extends AniListPlugin {
            protected function budgetSlotPath(): ?string
            {
                return null; // ledger-off venue: the probe/save law, not pacing
            }
        };
    }

    /**
     * @param object $object
     * @param array<int, mixed> $args
     *
     * @return mixed
     */
    private function invokePrivate(object $object, string $method, array $args = []): mixed
    {
        $ref = new \ReflectionMethod($object, $method);
        $ref->setAccessible(true);

        return $ref->invoke($object, ...$args);
    }
}
