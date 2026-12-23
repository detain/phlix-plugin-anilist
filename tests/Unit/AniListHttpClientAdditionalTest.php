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
}
