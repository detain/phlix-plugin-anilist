<?php

/**
 * AniList HTTP Client Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\HttpClient;
use Phlix\Plugins\Metadata\AniList\HttpClientInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Tests for HttpClient, specifically the get() method and the request() method's
 * handling of HTTP errors.
 */
final class AniListHttpClientTest extends TestCase
{
    public function testGetAppendsQueryStringToUrl(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
            /** @var list<array{method: string, url: string}> */
            public array $capturedCalls = [];

            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                $this->capturedCalls[] = ['method' => $method, 'url' => $url];

                return [
                    'status' => 200,
                    'body' => '{"data":{"ok":true}}',
                    'retry_after' => null,
                ];
            }
        };

        $client->get('https://example.com/api', ['foo' => 'bar', 'baz' => 'qux']);

        $this->assertCount(1, $client->capturedCalls);
        $this->assertSame('GET', $client->capturedCalls[0]['method']);
        $this->assertStringContainsString('foo=bar', $client->capturedCalls[0]['url']);
        $this->assertStringContainsString('baz=qux', $client->capturedCalls[0]['url']);
    }

    public function testGetWithoutParamsDoesNotAppendQuestionMark(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
            /** @var list<array{method: string, url: string}> */
            public array $capturedCalls = [];

            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                $this->capturedCalls[] = ['method' => $method, 'url' => $url];

                return [
                    'status' => 200,
                    'body' => '{"data":{"ok":true}}',
                    'retry_after' => null,
                ];
            }
        };

        $client->get('https://example.com/api');

        $this->assertCount(1, $client->capturedCalls);
        $this->assertSame('GET', $client->capturedCalls[0]['method']);
        $this->assertStringNotContainsString('?', $client->capturedCalls[0]['url']);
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

        $this->expectException(\Phlix\Plugins\Metadata\AniList\AniListApiException::class);
        $this->expectExceptionMessage('AniList API returned HTTP 400: Bad Request');

        $client->post('https://graphql.anilist.co', ['query' => 'test']);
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

        $this->expectException(\Phlix\Plugins\Metadata\AniList\AniListApiException::class);
        $this->expectExceptionMessage('AniList API returned HTTP 500: Internal Server Error');

        $client->post('https://graphql.anilist.co', ['query' => 'test']);
    }

    public function testRequestThrowsOnInvalidJson(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                return [
                    'status' => 200,
                    'body' => 'not valid json {{{',
                    'retry_after' => null,
                ];
            }
        };

        $this->expectException(\Phlix\Plugins\Metadata\AniList\AniListApiException::class);
        $this->expectExceptionMessage('Invalid JSON response from AniList API');

        $client->post('https://graphql.anilist.co', ['query' => 'test']);
    }

    public function testRequestThrowsWhenQueueExhausted(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                return [
                    'status' => 500,
                    'body' => '',
                    'retry_after' => null,
                ];
            }
        };

        $this->expectException(\Phlix\Plugins\Metadata\AniList\AniListApiException::class);

        $client->post('https://graphql.anilist.co', ['query' => 'test']);
    }

    /**
     * The family convention (phlix-plugin-trakt src/HttpClient.php): every
     * request identifies itself with 'phlix/<service> (+https://github.com/
     * detain/<repo>)' so AniList's API guidance is honored (phlix-anilist-025).
     */
    public function testPostCarriesTheFamilyUserAgent(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
            /** @var list<array<string, string>> */
            public array $capturedHeaders = [];

            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                $this->capturedHeaders[] = $headers;

                return [
                    'status' => 200,
                    'body' => '{"data":{"ok":true}}',
                    'retry_after' => null,
                ];
            }
        };

        $client->post('https://graphql.anilist.co', ['query' => 'test'], [
            'Content-Type' => 'application/json',
            'Authorization' => 'Bearer token',
        ]);

        $this->assertSame(
            'phlix/anilist (+https://github.com/detain/phlix-plugin-anilist)',
            $client->capturedHeaders[0]['User-Agent'],
        );
        // The caller's own headers survive the injection untouched.
        $this->assertSame('application/json', $client->capturedHeaders[0]['Content-Type']);
        $this->assertSame('Bearer token', $client->capturedHeaders[0]['Authorization']);
    }

    public function testGetCarriesTheFamilyUserAgentWithoutAnyCallerHeaders(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
            /** @var list<array<string, string>> */
            public array $capturedHeaders = [];

            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                $this->capturedHeaders[] = $headers;

                return [
                    'status' => 200,
                    'body' => '{"data":{"ok":true}}',
                    'retry_after' => null,
                ];
            }
        };

        $client->get('https://example.com/api');

        $this->assertSame(
            'phlix/anilist (+https://github.com/detain/phlix-plugin-anilist)',
            $client->capturedHeaders[0]['User-Agent'],
        );
    }

    public function testCallerSuppliedUserAgentIsNotOverwritten(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
            /** @var list<array<string, string>> */
            public array $capturedHeaders = [];

            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                $this->capturedHeaders[] = $headers;

                return [
                    'status' => 200,
                    'body' => '{"data":{"ok":true}}',
                    'retry_after' => null,
                ];
            }
        };

        $client->post('https://graphql.anilist.co', ['query' => 'test'], [
            'User-Agent' => 'custom-agent/1.0',
        ]);

        $this->assertSame('custom-agent/1.0', $client->capturedHeaders[0]['User-Agent']);
    }

    public function testUserAgentIsCarriedOnEveryRetryOfARateLimitedRequest(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
            /** @var list<array<string, string>> */
            public array $capturedHeaders = [];

            protected function coroutineRuntimeAvailable(): bool
            {
                // phlix-anilist-008: retries only happen in-transport where
                // the wait yields; pin that regime so the UA rides all four
                // dispatches.
                return true;
            }

            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                $this->capturedHeaders[] = $headers;

                return [
                    'status' => 429,
                    'body' => '',
                    'retry_after' => '0',
                ];
            }

            protected function backoffSleep(float $seconds): void
            {
                // No real waiting in the suite.
            }
        };

        try {
            $client->post('https://graphql.anilist.co', ['query' => 'test']);
        } catch (\Phlix\Plugins\Metadata\AniList\AniListApiException) {
            // Expected: retries exhausted, every attempt identified.
        }

        // 1 initial attempt + MAX_RETRIES retries, all carrying the UA.
        $this->assertCount(4, $client->capturedHeaders);
        foreach ($client->capturedHeaders as $headers) {
            $this->assertSame(
                'phlix/anilist (+https://github.com/detain/phlix-plugin-anilist)',
                $headers['User-Agent'],
            );
        }
    }

    public function testUnencodablePostBodyFailsOnTheCurlBranchBeforeAnyTransport(): void
    {
        // phlix-anilist-026 now lives in the transport ROUTER, so it must
        // convict on the cURL path too: a dirty-UTF-8 payload fails loud
        // locally before curl is ever invoked. The URL is loopback-closed so
        // a regression surfaces as a transport error (message assertion
        // still convicts) instead of reaching the network.
        $client = new class extends HttpClient {
            protected function coroutineRuntimeAvailable(): bool
            {
                return false;
            }

            public function callSendOnce(): void
            {
                $this->sendOnce('POST', 'https://127.0.0.1:1/graphql', ['query' => "\xB1\x31"], []);
            }
        };

        try {
            $client->callSendOnce();
            self::fail('expected AniListApiException for an unencodable POST body');
        } catch (\Phlix\Plugins\Metadata\AniList\AniListApiException $e) {
            self::assertStringContainsString('refusing to dispatch an empty request', $e->getMessage());
            self::assertStringNotContainsString('transport error', $e->getMessage());
        }
    }
}
