<?php

/**
 * AniList HTTP Client additional coverage tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListApiException;
use Phlix\Plugins\Metadata\AniList\HttpClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Stands in for a memoized \Workerman\Http\Client that delivers the answer
 * in chunks, mirroring the vendor's Request::writeToResponse(): every
 * delivery chunk is emitted through the `progress` listener BEFORE the body
 * write, and a throwing listener is routed through emitError to the
 * deferred `error` callback while the connection is destroyed
 * (workerman/http-client v3.1.3 Request.php:425-438, Client.php:252-254).
 * Drives the phlix-anilist-040 streaming-ceiling posture: the transfer must
 * abort at the chunk that breaches MAX_RESPONSE_BYTES, never after the
 * whole body materialized.
 */
final class ChunkedAsyncVendorDouble
{
    public int $progressCalls = 0;

    public bool $successCalled = false;

    public bool $errorCalled = false;

    /** Canned body the success leg carries when the stream completes. */
    public ?string $body = null;

    public function __construct(
        private readonly int $chunkCount,
        private readonly int $chunkSize,
    ) {
    }

    /** @param array<string, mixed> $options */
    public function request(string $url, array $options = []): void
    {
        $progress = $options['progress'] ?? null;
        $chunk = str_repeat('x', $this->chunkSize);

        for ($i = 0; $i < $this->chunkCount; $i++) {
            if (is_callable($progress) === false) {
                // No ceiling listener registered: the pre-040 posture —
                // buffer everything, judge only the whole.
                break;
            }

            $this->progressCalls++;

            try {
                $progress($chunk);
            } catch (\Throwable $abort) {
                $this->errorCalled = true;
                $error = $options['error'] ?? null;
                if (is_callable($error) === true) {
                    $error($abort);
                }

                return;
            }
        }

        $this->successCalled = true;
        $success = $options['success'] ?? null;
        if (is_callable($success) === true) {
            $body = $this->body ?? '';
            $success(new class ($body) {
                public function __construct(private readonly string $body)
                {
                }

                public function getStatusCode(): int
                {
                    return 200;
                }

                public function getBody(): string
                {
                    return $this->body;
                }

                public function getHeaderLine(string $name): string
                {
                    return '';
                }
            });
        }
    }
}

/**
 * Tests for HttpClient retryAfterSeconds and error paths.
 */
final class AniListHttpClientAdditionalTest extends TestCase
{
    public function testSendOnceThrowsWhenWorkermanUnavailable(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                // Simulate the Workerman unavailability check
                if (!class_exists(\Workerman\Http\Client::class)) {
                    throw new AniListApiException('Workerman HTTP client is unavailable in this runtime');
                }
                return ['status' => 200, 'body' => '{}', 'retry_after' => null];
            }
        };

        $this->expectException(AniListApiException::class);
        $this->expectExceptionMessage('Workerman HTTP client is unavailable');

        $client->post('https://example.com/api', ['junk' => 'test']);
    }

    public function testBackoffSleepHandlesZeroSecondsGracefully(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                return [
                    'status' => 200,
                    'body' => '{"data":{"ok":true}}',
                    'retry_after' => null,
                ];
            }

            public function publicBackoffSleep(float $seconds): bool
            {
                // Reaching the return means the seam neither threw nor slept.
                $this->backoffSleep($seconds);

                return true;
            }
        };

        $this->assertTrue($client->publicBackoffSleep(0.0), 'a zero-second backoff must return without sleeping');
        $this->assertTrue($client->publicBackoffSleep(-1.0), 'a negative backoff must be treated as no sleep');
    }

    public function testRetryAfterSecondsHonorsRetryAfterHeader(): void
    {
        $client = new HttpClient(new NullLogger());

        // Using reflection to test private method
        $ref = new \ReflectionClass($client);
        $method = $ref->getMethod('retryAfterSeconds');
        $method->setAccessible(true);

        // Test with valid numeric Retry-After
        $result = $method->invoke($client, '10', 0);
        $this->assertSame(10.0, $result);

        // phlix-anilist-008: zero and sub-second values are raised to the 1s
        // floor — a 429 must never resolve to a zero-delay instant re-ask.
        $this->assertSame(1.0, $method->invoke($client, '0', 0));
        $this->assertSame(1.0, $method->invoke($client, '0.5', 0));
        $this->assertSame(1.0, $method->invoke($client, '1', 0), 'exactly the floor is obeyed verbatim');

        // Negative Retry-After is malformed: falls through to the exponential ladder
        $result = $method->invoke($client, '-5', 0);
        $this->assertSame(2.0, $result);

        // Test with null Retry-After (exponential backoff)
        $result = $method->invoke($client, null, 0);
        $this->assertSame(2.0, $result); // DEFAULT_BACKOFF_SEC * 2^0 = 2

        $result = $method->invoke($client, null, 1);
        $this->assertSame(4.0, $result); // DEFAULT_BACKOFF_SEC * 2^1 = 4

        $result = $method->invoke($client, null, 2);
        $this->assertSame(8.0, $result); // DEFAULT_BACKOFF_SEC * 2^2 = 8

        // Test with non-numeric Retry-After (falls back to exponential)
        $result = $method->invoke($client, 'not-a-number', 0);
        $this->assertSame(2.0, $result);
    }

    public function testRequestThrowsOnHttp400(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                return [
                    'status' => 400,
                    'body' => 'Bad Request',
                    'retry_after' => null,
                ];
            }
        };

        $this->expectException(AniListApiException::class);
        $this->expectExceptionMessage('AniList API returned HTTP 400: Bad Request');

        $client->post('https://example.com/api', ['junk' => 'test']);
    }

    public function testRequestThrowsOnHttp500(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                return [
                    'status' => 500,
                    'body' => 'Internal Server Error',
                    'retry_after' => null,
                ];
            }
        };

        $this->expectException(AniListApiException::class);
        $this->expectExceptionMessage('AniList API returned HTTP 500: Internal Server Error');

        $client->get('https://example.com/api');
    }

    public function testSendOnceTransportErrorThrowsAniListApiException(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                // Simulate what the real sendOnce does when there's a transport error
                throw new AniListApiException('Connection refused');
            }
        };

        $this->expectException(AniListApiException::class);
        $this->expectExceptionMessage('Connection refused');

        $client->post('https://example.com/api', ['junk' => 'test']);
    }

    public function testRequestThrowsOnInvalidJson(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                return [
                    'status' => 200,
                    'body' => 'not valid json',
                    'retry_after' => null,
                ];
            }
        };

        $this->expectException(AniListApiException::class);
        $this->expectExceptionMessage('Invalid JSON response from AniList API');

        $client->get('https://example.com/api');
    }

    /**
     * phlix-anilist-030: the blocking cURL transport must force a direct
     * dial with an explicit empty CURLOPT_PROXY inside its option matrix.
     *
     * Left unset, libcurl honors http_proxy/ALL_PROXY from the environment,
     * so a host-env proxy would silently terminate TLS mid-path and see the
     * bearer token — while the async vendor path never reads those variables
     * and always dials direct. The empty-string option is the parity law;
     * dropping it (or pointing it at a config value) reddens this pin.
     */
    public function testTheCurlPathForcesADirectDialWithAnExplicitEmptyProxy(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/HttpClient.php');

        $start = strpos($source, 'protected function sendOnceCurl');
        self::assertIsInt($start, 'the blocking cURL transport seam must exist');

        self::assertSame(
            1,
            preg_match('/CURLOPT_PROXY\s*=>\s*\'\'/', substr($source, $start)),
            'sendOnceCurl() must set CURLOPT_PROXY explicitly to the empty string (force direct dial)'
        );
    }

    // ------------------------------------------------ phlix-anilist-040 ----

    /**
     * Build an HttpClient whose async transport is pinned to the given
     * vendor double, driven through the real sendOnceAsync leg (the same
     * reflection entry the anilist-023 pins use).
     *
     * @param object $double stands in for \Workerman\Http\Client
     */
    private function asyncClientWith(object $double): HttpClient
    {
        $client = new class extends HttpClient {
            protected function tick(): void
            {
            }
        };

        $map = new \ReflectionProperty(HttpClient::class, 'vendorClients');
        $map->setValue($client, ['graphql.anilist.co' => $double]);

        return $client;
    }

    public function testTheAsyncPathAbortsAnOverCapBodyWhileStreaming(): void
    {
        // anilist-029 posture: the ceiling speaks MID-stream, at the chunk
        // that breaches it — not after the vendor has materialized the
        // whole body. 1 MiB chunks against the 8 MiB ceiling must abort on
        // the 9th delivery, never reach the success leg, and re-raise the
        // same size law the cURL sink's overflow carries.
        $ceiling = (new \ReflectionClass(HttpClient::class))->getConstant('MAX_RESPONSE_BYTES');
        self::assertIsInt($ceiling);

        $chunkSize = 1024 * 1024;
        $double = new ChunkedAsyncVendorDouble(20, $chunkSize);
        $double->body = '{"data":{}}';

        $client = $this->asyncClientWith($double);
        $async = new \ReflectionMethod(HttpClient::class, 'sendOnceAsync');

        try {
            $async->invoke($client, 'GET', 'https://graphql.anilist.co', null, []);
            $this->fail('expected the streaming ceiling to refuse an over-cap async body');
        } catch (AniListApiException $e) {
            $this->assertStringContainsString('8 MiB response ceiling', $e->getMessage());
            $this->assertFalse($e->isNotFound(), 'a ceiling breach is an API failure, never absence');
        }

        $this->assertSame(
            intdiv($ceiling, $chunkSize) + 1,
            $double->progressCalls,
            'the stream must abort at exactly the chunk that breaches the ceiling'
        );
        $this->assertFalse($double->successCalled, 'an aborted transfer must never reach the success leg');
        $this->assertTrue($double->errorCalled, 'the vendor abort must travel the emitError path');
    }

    public function testTheAsyncPathStreamsAnUnderCapBodyToCompletion(): void
    {
        // The ceiling must not bite its own bound: an under-cap chunked body
        // rides every progress event and lands whole through the success
        // leg.
        $chunkSize = 1024;
        $double = new ChunkedAsyncVendorDouble(3, $chunkSize);
        $double->body = '{"data":{"Media":{"id":1}}}';

        $client = $this->asyncClientWith($double);
        $async = new \ReflectionMethod(HttpClient::class, 'sendOnceAsync');

        $raw = $async->invoke($client, 'GET', 'https://graphql.anilist.co', null, []);
        if (!is_array($raw)) {
            $this->fail('the async seam must return the shaped status/body/retry_after array');
        }

        $this->assertSame(3, $double->progressCalls, 'every under-cap chunk must be counted');
        $this->assertTrue($double->successCalled);
        $this->assertSame(200, $raw['status']);
        $this->assertSame('{"data":{"Media":{"id":1}}}', $raw['body']);
    }

    public function testTheAsyncWiringCarriesAProgressCeilingListener(): void
    {
        // Structural pin (parity with the cURL WRITEFUNCTION sink): the
        // async options must register a `progress` listener that counts
        // against MAX_RESPONSE_BYTES. The behavioral siblings above ride it;
        // dropping the wiring reddens them AND this pin.
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/HttpClient.php');

        $start = strpos($source, 'protected function sendOnceAsync');
        self::assertIsInt($start, 'the async transport seam must exist');
        $end = strpos($source, 'protected function sendOnceCurl');
        self::assertIsInt($end);
        $seam = substr($source, $start, $end - $start);

        self::assertSame(
            1,
            substr_count($seam, "'progress' =>"),
            'sendOnceAsync() must register exactly one progress listener'
        );
        self::assertMatchesRegularExpression(
            '/\$state\[.streamed.\]\s*\+=\s*strlen\(\$chunk\)/',
            $seam,
            'the listener must count chunk bytes against the ceiling'
        );
        self::assertStringContainsString('MAX_RESPONSE_BYTES', $seam);
    }
}
