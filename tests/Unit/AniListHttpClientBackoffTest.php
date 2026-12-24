<?php

/**
 * AniList HTTP client 429-backoff + Bearer-token consequence tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListApi;
use Phlix\Plugins\Metadata\AniList\AniListApiException;
use Phlix\Plugins\Metadata\AniList\HttpClient;
use Phlix\Plugins\Metadata\AniList\HttpClientInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The transport now retries HTTP 429 with a cooperative backoff that honours
 * Retry-After. These tests drive the retry loop through a test double so no
 * real network or real sleep is involved.
 */
final class AniListHttpClientBackoffTest extends TestCase
{
    public function test_429_then_success_retries_and_honours_retry_after(): void
    {
        $client = new BackoffProbeHttpClient([
            ['status' => 429, 'body' => '', 'retry_after' => '2'],
            ['status' => 200, 'body' => '{"data":{"ok":1}}', 'retry_after' => null],
        ]);

        $result = $client->post('https://graphql.anilist.co', ['query' => 'x']);

        $this->assertSame(['data' => ['ok' => 1]], $result);
        $this->assertSame(2, $client->sends, 'must send twice (initial + one retry)');
        $this->assertSame([2.0], $client->sleeps, 'must back off for the Retry-After delay');
    }

    public function test_429_without_retry_after_uses_exponential_backoff(): void
    {
        $client = new BackoffProbeHttpClient([
            ['status' => 429, 'body' => '', 'retry_after' => null],
            ['status' => 429, 'body' => '', 'retry_after' => null],
            ['status' => 200, 'body' => '{"data":{}}', 'retry_after' => null],
        ]);

        $client->post('https://graphql.anilist.co', ['query' => 'x']);

        // DEFAULT_BACKOFF_SEC (2) * 2^attempt => 2, 4
        $this->assertSame([2.0, 4.0], $client->sleeps);
        $this->assertSame(3, $client->sends);
    }

    public function test_exhausted_429_carries_typed_status(): void
    {
        $client = new BackoffProbeHttpClient(array_fill(0, 4, ['status' => 429, 'body' => '', 'retry_after' => '1']));

        try {
            $client->post('https://graphql.anilist.co', ['query' => 'x']);
            $this->fail('expected exhaustion');
        } catch (AniListApiException $e) {
            $this->assertSame(429, $e->httpStatus());
        }
    }

    /**
     * phlix-anilist-008: a literal 0 used to be obeyed as "retry now", and the
     * old pin quietly filtered the zero out of the recorded sleeps to keep that
     * law true. Now 0 is raised to the 1s floor, so the whole sleep list is
     * asserted EXACTLY — no filter, and no zero-delay retry can hide in it.
     */
    public function test_zero_retry_after_takes_the_one_second_floor_and_negative_falls_to_ladder(): void
    {
        $client = new BackoffProbeHttpClient([
            ['status' => 429, 'body' => '', 'retry_after' => '0'],
            ['status' => 429, 'body' => '', 'retry_after' => '-5'],
            ['status' => 429, 'body' => '', 'retry_after' => 'INF'],
            ['status' => 200, 'body' => '{"data":{}}', 'retry_after' => null],
        ]);

        $client->post('https://graphql.anilist.co', ['query' => 'x']);

        // 0 raised to the 1s floor, then ladder 4 (attempt 1), 8 (attempt 2).
        $this->assertSame([1.0, 4.0, 8.0], $client->sleeps);
    }

    /**
     * The floor covers sub-second fractions, not only zero: is_numeric()
     * admits '0.5', so an uncapped obey-path could still hammer at 2 Hz.
     * Fractions inside the window ride the same clamp — as their own value
     * once raised, never as the ladder (the header is well-formed).
     */
    public function test_sub_second_retry_after_is_raised_to_the_floor(): void
    {
        $client = new BackoffProbeHttpClient([
            ['status' => 429, 'body' => '', 'retry_after' => '0.5'],
            ['status' => 429, 'body' => '', 'retry_after' => '0.25'],
            ['status' => 200, 'body' => '{"data":{}}', 'retry_after' => null],
        ]);

        $client->post('https://graphql.anilist.co', ['query' => 'x']);

        $this->assertSame([1.0, 1.0], $client->sleeps);
    }

    public function test_persistent_429_throws_after_retries_are_exhausted(): void
    {
        $client = new BackoffProbeHttpClient([
            ['status' => 429, 'body' => '', 'retry_after' => '1'],
            ['status' => 429, 'body' => '', 'retry_after' => '1'],
            ['status' => 429, 'body' => '', 'retry_after' => '1'],
            ['status' => 429, 'body' => '', 'retry_after' => '1'],
        ]);

        $this->expectException(AniListApiException::class);

        try {
            $client->post('https://graphql.anilist.co', ['query' => 'x']);
        } finally {
            // 3 backoffs for MAX_RETRIES=3, then a throw on the 4th 429.
            $this->assertSame([1.0, 1.0, 1.0], $client->sleeps);
        }
    }

    public function test_manual_token_is_sent_as_bearer(): void
    {
        $http = new HeaderCapturingHttpClient(['data' => ['Page' => ['media' => []]]]);
        $api = new AniListApi($http, 'my-manual-personal-access-token', new NullLogger());

        $api->searchAnime('anything');

        $this->assertSame(
            'Bearer my-manual-personal-access-token',
            $http->lastHeaders['Authorization'] ?? null
        );
    }

    /**
     * phlix-anilist-002: the whole retry ladder above is pinned through a
     * backoffSleep() OVERRIDE, which never reaches the proof routing the
     * transport now performs. This drives the same 429 sequence through the
     * REAL backoffSleep() with only the blocking primitive stubbed, so the
     * shipped offline routing (no coroutine → bounded blocking fallback,
     * value intact) is what the ladder values are measured on.
     */
    public function test_the_real_backoff_routing_lands_on_the_blocking_fallback_offline(): void
    {
        $client = new RealBackoffProbeHttpClient([
            ['status' => 429, 'body' => '', 'retry_after' => '2'],
            ['status' => 429, 'body' => '', 'retry_after' => null],
            ['status' => 200, 'body' => '{"data":{"ok":1}}', 'retry_after' => null],
        ]);

        $result = $client->post('https://graphql.anilist.co', ['query' => 'x']);

        $this->assertSame(['data' => ['ok' => 1]], $result);
        // Retry-After 2 obeyed, then the ladder at attempt 1; both must reach
        // the fallback unharmed — no throw may escape the typed contract.
        $this->assertSame([2.0, 4.0], $client->blockedWith);
        $this->assertSame(3, $client->sends);
    }
}

/**
 * Like BackoffProbeHttpClient, but the real backoffSleep() runs: only the
 * bounded blocking primitive is stubbed to record instead of wait.
 */
final class RealBackoffProbeHttpClient extends HttpClient
{
    /** @var list<float> */
    public array $blockedWith = [];

    public int $sends = 0;

    /** @var list<array{status: int, body: string, retry_after: string|null}> */
    private array $queue;

    /**
     * @param list<array{status: int, body: string, retry_after: string|null}> $queue
     */
    public function __construct(array $queue)
    {
        parent::__construct(new NullLogger());
        $this->queue = $queue;
    }

    protected function sendOnce(string $method, string $url, array $data, array $headers): array
    {
        $this->sends++;
        $next = array_shift($this->queue);

        return $next ?? ['status' => 500, 'body' => '', 'retry_after' => null];
    }

    protected function blockingSleep(float $seconds): void
    {
        $this->blockedWith[] = $seconds;
    }
}

/**
 * HttpClient test double: replaces the real Workerman transport with a queue of
 * canned raw responses and records the backoff intervals instead of sleeping.
 */
final class BackoffProbeHttpClient extends HttpClient
{
    /** @var list<float> */
    public array $sleeps = [];

    public int $sends = 0;

    /** @var list<array{status: int, body: string, retry_after: string|null}> */
    private array $queue;

    /**
     * @param list<array{status: int, body: string, retry_after: string|null}> $queue
     */
    public function __construct(array $queue)
    {
        parent::__construct(new NullLogger());
        $this->queue = $queue;
    }

    protected function sendOnce(string $method, string $url, array $data, array $headers): array
    {
        $this->sends++;
        $next = array_shift($this->queue);

        return $next ?? ['status' => 500, 'body' => '', 'retry_after' => null];
    }

    protected function backoffSleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
    }
}

/**
 * Captures the last request headers so the Bearer token can be asserted.
 */
final class HeaderCapturingHttpClient implements HttpClientInterface
{
    /** @var array<string, string> */
    public array $lastHeaders = [];

    /** @param array<string, mixed> $response */
    public function __construct(private array $response)
    {
    }

    public function post(string $url, array $data, array $headers = []): array
    {
        $this->lastHeaders = $headers;

        return $this->response;
    }

    public function get(string $url, array $params = [], array $headers = []): array
    {
        $this->lastHeaders = $headers;

        return $this->response;
    }
}
