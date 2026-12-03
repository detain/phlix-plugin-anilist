<?php

/**
 * Consequence tests for phlix-anilist-051.
 *
 * The progress-sync stop path used to require prior enrichment to have
 * stamped `anilist_id` on the media row: without it the stop died on a
 * silent debug line and the completed episode was lost invisibly, even
 * though the drain cycle's `mal_id` lookup memo may already hold the built
 * metadata projection. The path now (a) falls back to that memo — a pure local
 * read, so the phlix-anilist-006 event-path no-dial law still holds —
 * warning when a write is rescued this way, and (b) logs the eventual
 * skip at warning level so lost progress is visible.
 *
 * Laws pinned here:
 * 1. a stop whose item carries only `mal_id` resolves the media id from
 *    the lookup memo, warns once (resolved), and enqueues;
 * 2. a memo miss skips and warns — and NEVER dials getMediaByMalId (the
 *    event path stays dial-free; the override would throw if reached);
 * 3. an item without `mal_id` at all skips loudly with mal_id context
 *    null;
 * 4. a definitive not-found memo entry (null) and a projection without an
 *    integer anilist_id both skip loudly, never dialing;
 * 5. a row that already carries an integer `anilist_id` keeps the old
 *    quiet direct path (zero log records);
 * 6. the episode_number guard still precedes the fallback: an unnumbered
 *    stop is silent and enqueues nothing.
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
use Phlix\Shared\Events\Playback\PlaybackStopped;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class AniListProgressMalFallbackTest extends TestCase
{
    private const RESOLVED_MESSAGE = 'AniList: progress write resolved from mal_id lookup memo';
    private const SKIP_MESSAGE = 'AniList: no anilist_id on media item, skipping progress sync';

    // ------------------------------------------------------------- helpers

    private function setProp(object $obj, string $name, mixed $value): void
    {
        $prop = new \ReflectionProperty(AniListPlugin::class, $name);
        $prop->setAccessible(true);
        $prop->setValue($obj, $value);
    }

    private function getProp(object $obj, string $name): mixed
    {
        $prop = new \ReflectionProperty(AniListPlugin::class, $name);
        $prop->setAccessible(true);

        return $prop->getValue($obj);
    }

    /**
     * Plugin spy recording every one-shot arm through the protected seam;
     * addRepeatingTimer returns null so no periodic chain ever starts.
     */
    private function makeArmedSpy(): ProgressMalArmedSpyPlugin
    {
        return new ProgressMalArmedSpyPlugin();
    }

    /**
     * API double that COUNTS getMediaByMalId() calls and then explodes: any
     * dial from the event path fails the test loudly instead of silently
     * passing (the phlix-anilist-006 posture of the pacing tests). HTTP
     * itself is a thrower too, so no other entry point can leak a request.
     */
    private function makeNoDialApi(): ProgressMalNoDialApi
    {
        return new ProgressMalNoDialApi(new ProgressMalNoDialHttp());
    }

    private function makeRecordingLogger(): ProgressMalRecordingLogger
    {
        return new ProgressMalRecordingLogger();
    }

    /**
     * Wire a spy plugin whose row has NO anilist_id by default: every case
     * below starts from the finding's exact shape (an item enrichment has
     * not stamped yet).
     *
     * @param array<string, mixed> $rowOverrides
     * @param array<int, array<string, mixed>|null> $memo pre-seeded lookup memo
     *
     * @return array{0: ProgressMalArmedSpyPlugin, 1: ProgressMalNoDialApi, 2: ProgressMalRecordingLogger, 3: ItemRepository}
     */
    private function makeWiredPlugin(array $rowOverrides = [], array $memo = []): array
    {
        $plugin = $this->makeArmedSpy();
        $api = $this->makeNoDialApi();
        $logger = $this->makeRecordingLogger();

        $settings = new AniListSettings(
            accessToken: 'test-token',
            username: 'user',
            syncEnabled: true,
        );

        $repo = new ItemRepository();
        $repo->rows['m1'] = array_merge([
            'id' => 'm1',
            'name' => 'Test Anime',
            'type' => 'episode',
            'path' => '/test.mkv',
            'metadata' => [
                'mal_id' => 1,
                'episode_number' => 5,
            ],
        ], $rowOverrides);

        $this->setProp($plugin, 'settings', $settings);
        $this->setProp($plugin, 'enabled', true);
        $this->setProp($plugin, 'api', $api);
        $this->setProp($plugin, 'logger', $logger);
        $this->setProp($plugin, 'itemRepository', $repo);
        $this->setProp($plugin, 'lookupMemo', $memo);

        return [$plugin, $api, $logger, $repo];
    }

    private function stopEvent(): PlaybackStopped
    {
        return new PlaybackStopped('session-1', 'user-1', 'm1', 'device-1', 0, true);
    }

    /**
     * Assert the single warning record carries the expected message and
     * context subset; returns the record for any extra assertions.
     *
     * @param array<string, mixed> $expectedContext
     *
     * @return array{level: string, message: string, context: array<string, mixed>}
     */
    private function assertOneWarning(ProgressMalRecordingLogger $logger, string $message, array $expectedContext): array
    {
        $records = $logger->records;
        $this->assertCount(1, $records, 'exactly one log line per stop event outcome');
        $this->assertSame('warning', $records[0]['level'], 'proceed-or-skip outcome must be loud');
        $this->assertSame($message, $records[0]['message']);
        foreach ($expectedContext as $key => $value) {
            $this->assertArrayHasKey($key, $records[0]['context']);
            $this->assertSame($value, $records[0]['context'][$key]);
        }

        return $records[0];
    }

    // ------------------------------------------------------- 051: fallback

    public function testMemoHitResolvesLoudlyAndEnqueuesWithoutDialing(): void
    {
        [$plugin, $api, $logger] = $this->makeWiredPlugin([], [1 => ['anilist_id' => 999, 'mal_id' => 1]]);

        $plugin->onPlaybackStopped($this->stopEvent());

        $this->assertOneWarning($logger, self::RESOLVED_MESSAGE, [
            'media_item_id' => 'm1',
            'mal_id' => 1,
            'anilist_id' => 999,
        ]);
        $this->assertSame(0, $api->malIdCalls, 'the memo read must not dial the API');
        $this->assertSame([999 => 5], $this->getProp($plugin, 'progressQueue'));
        $this->assertCount(1, $plugin->oneShotArms, 'one arm for the rescued write');
        $this->assertTrue($this->getProp($plugin, 'progressDrainArmed'));
    }

    public function testMemoMissSkipsLoudlyAndNeverDials(): void
    {
        [$plugin, $api, $logger] = $this->makeWiredPlugin();

        $plugin->onPlaybackStopped($this->stopEvent());

        $this->assertOneWarning($logger, self::SKIP_MESSAGE, [
            'media_item_id' => 'm1',
            'mal_id' => 1,
        ]);
        $this->assertSame(0, $api->malIdCalls, 'the fallback is memo-only, not a dial');
        $this->assertSame([], $this->getProp($plugin, 'progressQueue'));
        $this->assertCount(0, $plugin->oneShotArms);
    }

    public function testItemWithoutMalIdSkipsLoudlyWithNullContext(): void
    {
        [$plugin, $api, $logger] = $this->makeWiredPlugin([
            'metadata' => ['episode_number' => 5],
        ]);

        $plugin->onPlaybackStopped($this->stopEvent());

        $this->assertOneWarning($logger, self::SKIP_MESSAGE, [
            'media_item_id' => 'm1',
            'mal_id' => null,
        ]);
        $this->assertSame(0, $api->malIdCalls);
        $this->assertSame([], $this->getProp($plugin, 'progressQueue'));
    }

    public function testDefinitiveNotFoundMemoEntrySkipsLoudly(): void
    {
        [$plugin, $api, $logger] = $this->makeWiredPlugin([], [1 => null]);

        $plugin->onPlaybackStopped($this->stopEvent());

        $this->assertOneWarning($logger, self::SKIP_MESSAGE, ['mal_id' => 1]);
        $this->assertSame(0, $api->malIdCalls);
        $this->assertSame([], $this->getProp($plugin, 'progressQueue'));
    }

    public function testMemoEntryWithoutIntegerIdSkipsLoudly(): void
    {
        [$plugin, $api, $logger] = $this->makeWiredPlugin([], [1 => ['anilist_id' => '999']]);

        $plugin->onPlaybackStopped($this->stopEvent());

        $this->assertOneWarning($logger, self::SKIP_MESSAGE, ['mal_id' => 1]);
        $this->assertSame(0, $api->malIdCalls);
        $this->assertSame([], $this->getProp($plugin, 'progressQueue'));
    }

    // -------------------------------------------------- preserved behaviors

    public function testStampedAnilistIdKeepsTheQuietDirectPath(): void
    {
        [$plugin, $api, $logger] = $this->makeWiredPlugin([
            'metadata' => ['mal_id' => 1, 'anilist_id' => 123, 'episode_number' => 5],
        ]);

        $plugin->onPlaybackStopped($this->stopEvent());

        $this->assertCount(0, $logger->records, 'the enriched path must stay silent');
        $this->assertSame(0, $api->malIdCalls);
        $this->assertSame([123 => 5], $this->getProp($plugin, 'progressQueue'));
        $this->assertCount(1, $plugin->oneShotArms);
    }

    public function testMissingEpisodeNumberGuardPrecedesTheFallback(): void
    {
        [$plugin, $api, $logger] = $this->makeWiredPlugin([
            'metadata' => ['mal_id' => 1],
        ]);

        $plugin->onPlaybackStopped($this->stopEvent());

        $this->assertCount(0, $logger->records, 'unnumbered stops were never the finding');
        $this->assertSame(0, $api->malIdCalls);
        $this->assertSame([], $this->getProp($plugin, 'progressQueue'));
        $this->assertCount(0, $plugin->oneShotArms);
    }
}

/**
 * Named in-file doubles (the widened phpstan run polices the members the
 * tests read through the factories).
 */
final class ProgressMalArmedSpyPlugin extends AniListPlugin
{
    /** @var list<callable> */
    public array $oneShotArms = [];

    protected function addOneShotTimer(int $delaySeconds, callable $callback): bool
    {
        $this->oneShotArms[] = $callback;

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
 * HTTP double for the memo-only walk: every entry point explodes loudly.
 */
final class ProgressMalNoDialHttp implements HttpClientInterface
{
    public function post(string $url, array $data, array $headers = []): array
    {
        throw new \LogicException('fallback tests must never dial HTTP');
    }

    public function get(string $url, array $params = [], array $headers = []): array
    {
        throw new \LogicException('fallback tests must never dial HTTP');
    }
}

/**
 * API double that COUNTS getMediaByMalId() calls and then explodes: any
 * dial from the event path fails the test loudly instead of silently
 * passing (the phlix-anilist-006 posture of the pacing tests).
 */
final class ProgressMalNoDialApi extends AniListApi
{
    public int $malIdCalls = 0;

    public function getMediaByMalId(int $malId): ?array
    {
        $this->malIdCalls++;

        throw new \LogicException('the stop path must resolve from the memo only, never dial');
    }
}

/**
 * Minimal PSR-3 recording logger.
 */
final class ProgressMalRecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $records = [];

    /**
     * @param mixed $level
     * @param string|\Stringable $message
     * @param array<string, mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [
            'level' => is_string($level) ? $level : throw new \InvalidArgumentException('expected a string LogLevel, got ' . get_debug_type($level)),
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}
