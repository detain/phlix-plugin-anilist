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
 * A client pinned to the blocking cURL branch (phlix-anilist-037).
 *
 * Every dial targets the closed loopback port the encode test already uses,
 * so it fails as a typed transport error within microseconds — it never
 * reaches the network, and the handle lifecycle survives intact for the
 * reuse assertions. The refusal is RECORDED, not asserted in place: a
 * transport double is not a TestCase, and a dial that unexpectedly completed
 * has to be able to fail loudly in the test that owns the assertion.
 */
final class BlockingLoopbackTransportDouble extends HttpClient
{
    /** @var list<string> One entry per dial: the typed refusal, or the anomaly. */
    public array $refusals = [];

    protected function coroutineRuntimeAvailable(): bool
    {
        return false; // blocking transport — the shipped default
    }

    public function dial(string $url): void
    {
        try {
            $this->sendOnce('GET', $url, [], []);
            $this->refusals[] = '(no refusal: the dial completed against a closed port)';
        } catch (\Phlix\Plugins\Metadata\AniList\AniListApiException $exception) {
            $this->refusals[] = $exception->getMessage();
        }
    }
}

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

    // ------------------------------------------------ phlix-anilist-037 ----

    /**
     * phlix-anilist-037: a walk dials page after page on ONE resident handle.
     *
     * libcurl keeps its live connection, TLS session IDs and DNS answers on
     * the handle, so a handle created per dial paid a full handshake per page
     * — a 100-page walk churned 100 upstream connections. The resident
     * property is the fix, and object identity across the walk is its
     * measure: a fresh handle per dial is a DIFFERENT object every time, so
     * this assertion reddens the moment reuse regresses to churn.
     */
    public function testAWalkOfDialsReusesOneResidentCurlHandle(): void
    {
        $client = new BlockingLoopbackTransportDouble();
        $resident = new \ReflectionProperty(HttpClient::class, 'curlHandle');

        /** @var list<\CurlHandle|null> $seen */
        $seen = [];

        for ($page = 1; $page <= 5; $page++) {
            $client->dial('https://127.0.0.1:1/graphql?page=' . $page);
            $seen[] = $resident->getValue($client);
        }

        foreach ($client->refusals as $index => $message) {
            self::assertStringContainsString(
                'AniList HTTP transport error (cURL)',
                $message,
                'dial ' . ($index + 1) . ' must refuse as the typed transport error'
            );
        }

        self::assertInstanceOf(
            \CurlHandle::class,
            $seen[0],
            'the first dial must leave a handle resident on the client'
        );

        foreach ($seen as $index => $handle) {
            self::assertSame(
                $seen[0],
                $handle,
                'page ' . ($index + 1) . ' must run on the handle the first dial created, not a new one'
            );
        }
    }

    /**
     * phlix-anilist-037: the resident handle is a single-occupancy resource.
     *
     * swoole-hooked curl_exec yields INSIDE the call, so two coroutines can
     * be mid-dial on one HttpClient — the same reason the response sink is
     * per-call state and never a property. One handle carries one option
     * matrix, so a second concurrent dial must run on its own throwaway:
     * sharing would put one caller's Authorization header and POST body on
     * the other's request. The busy latch is simulated here the way the hook
     * sets it (the handle is checked out), and two laws follow: the concurrent
     * dial neither takes over the resident handle nor releases a latch it
     * never owned.
     */
    public function testADialThatFindsTheResidentHandleBusyRunsOnItsOwn(): void
    {
        $client = new BlockingLoopbackTransportDouble();
        $resident = new \ReflectionProperty(HttpClient::class, 'curlHandle');
        $busy = new \ReflectionProperty(HttpClient::class, 'curlHandleBusy');

        $client->dial('https://127.0.0.1:1/graphql');
        $first = $resident->getValue($client);
        self::assertInstanceOf(\CurlHandle::class, $first);

        // Another coroutine holds the resident handle for its own dial.
        $busy->setValue($client, true);

        $client->dial('https://127.0.0.1:1/graphql');

        self::assertCount(2, $client->refusals);
        self::assertStringContainsString(
            'AniList HTTP transport error (cURL)',
            (string) $client->refusals[1],
            'the throwaway dial must reach the wire on its own handle'
        );
        self::assertSame(
            $first,
            $resident->getValue($client),
            'a concurrent dial must run on its own handle and leave the resident one where it was'
        );
        self::assertTrue(
            $busy->getValue($client),
            'a throwaway dial must not clear a latch it never took — that would let a third dial'
            . " share a handle still carrying the second caller's options"
        );
    }

    /**
     * phlix-anilist-037: reuse gives the handle an owner, and the owner is
     * the client.
     *
     * A per-dial handle could be left to the request's scope; a resident one
     * outlives every single dial, so it must be closed when the client is
     * destroyed — otherwise a long-lived worker leaks a live handle (with its
     * cached connection, session IDs and DNS answers) for the rest of its
     * life. The property going null is the observable; the recovery dial
     * proves the close is a release, not a poison (a client that dials again
     * after a shutdown-path destruction builds a fresh handle rather than
     * handing a closed one to libcurl).
     */
    public function testDestructionClosesTheResidentHandleAndTheClientRecovers(): void
    {
        $client = new BlockingLoopbackTransportDouble();
        $resident = new \ReflectionProperty(HttpClient::class, 'curlHandle');
        $busy = new \ReflectionProperty(HttpClient::class, 'curlHandleBusy');

        $client->dial('https://127.0.0.1:1/graphql');
        $first = $resident->getValue($client);
        self::assertInstanceOf(\CurlHandle::class, $first);

        $client->__destruct();

        self::assertNull(
            $resident->getValue($client),
            'destruction must release the resident handle, not leave it live on a dead client'
        );
        self::assertFalse(
            $busy->getValue($client),
            'a closed handle is by definition free'
        );

        $client->dial('https://127.0.0.1:1/graphql');
        $second = $resident->getValue($client);

        self::assertInstanceOf(\CurlHandle::class, $second);
        self::assertNotSame(
            $first,
            $second,
            'the post-destruction dial must build a fresh handle rather than reuse the closed one'
        );
    }
}
