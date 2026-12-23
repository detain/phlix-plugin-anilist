<?php

/**
 * TLS verification posture tests for the AniList HttpClient.
 *
 * The host-provided workerman/http-client pool defaults TLS verification to
 * OFF (verify_peer=false, verify_peer_name=false, allow_self_signed=true;
 * verified against v3.1.3 ConnectionPool::create(), the pin in phlix-server's
 * composer.lock which is the runtime this plugin loads its client from). The
 * vendor shallow-merges a caller-supplied `context` option over those lax
 * defaults, so a caller must pass a FULL strict `ssl` section to opt in to
 * verification — exactly the idiom phlix-hub shipped for the same vendor
 * family (519c0c0) and phlix-server src/Hub/HttpClient.php mirrors.
 *
 * The AniList personal access token rides every request to
 * https://graphql.anilist.co, so this suite pins that the strict context is
 * actually in effect on the dispatch path — not just defined somewhere.
 *
 * The file also carries the request-deadline law (phlix-anilist-042): the
 * elapsed-budget refusal and the resolve-inside-budget return are driven
 * through the REAL sendOnce() cooperative wait with an injected clock.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListApiException;
use Phlix\Plugins\Metadata\AniList\HttpClient;
use PHPUnit\Framework\TestCase;

/**
 * Test-double for \Workerman\Http\Client: records constructor options and
 * resolves requests synchronously so parent::sendOnce() runs its full
 * construction → request → cooperative-wait path in-process.
 *
 * When {@see self::$holdRequestsPending} is set, request() only records the
 * options and leaves the promise unresolved: the deadline arm then plays out
 * against the caller's injected clock (phlix-anilist-042).
 */
final class FakeWorkermanHttpClientForTls
{
    /** @var array<string, mixed> */
    public static array $lastOptions = [];

    public static bool $constructed = false;

    public static int $constructCount = 0;

    /**
     * When true, request() records its options WITHOUT resolving: the real
     * sendOnceAsync wait loop then runs against an unfulfilled promise,
     * which is the situation the elapsed-deadline arm must refuse (phlix-anilist-042).
     */
    public static bool $holdRequestsPending = false;

    /** @var array<string, mixed>|null */
    public static ?array $heldOptions = null;

    /** @param array<string, mixed> $options */
    public function __construct(array $options = [])
    {
        self::$constructed = true;
        self::$constructCount++;
        self::$lastOptions = $options;
    }

    /** @param array<string, mixed> $options */
    public function request(string $url, array $options = []): void
    {
        if (self::$holdRequestsPending === true) {
            self::$heldOptions = $options;

            return;
        }

        $success = $options['success'] ?? null;
        if (is_callable($success)) {
            $success(new FakeWorkermanHttpResponseForTls());
        }
    }
}

/**
 * Minimal PSR-7-shaped response consumed by sendOnce()'s success callback.
 */
final class FakeWorkermanHttpResponseForTls
{
    public function getStatusCode(): int
    {
        return 200;
    }

    public function getBody(): string
    {
        return '{"data":{}}';
    }

    public function getHeaderLine(string $name): string
    {
        return '';
    }
}

/**
 * Stands in for Workerman\Worker (host-supplied, never a composer
 * requirement) so the Swoole-loop branch of the transport router can be
 * exercised offline. Shares the $eventLoopClass/isRunning surface the
 * runtime-guard suite's fake provides, so whichever file aliases first,
 * both probes keep working.
 */
final class FakeWorkerForTlsLoop
{
    public static ?string $eventLoopClass = null;

    public static function isRunning(): bool
    {
        return false;
    }
}

/**
 * TLS posture contract tests.
 */
final class AniListHttpClientTlsTest extends TestCase
{
    /**
     * Point Workerman\Worker::$eventLoopClass at the given loop class (or
     * null), aliasing the fake when the real package is absent.
     */
    private function setLoopClass(?string $class): void
    {
        if (class_exists('Workerman\\Worker') === false) {
            class_alias(FakeWorkerForTlsLoop::class, 'Workerman\\Worker');
        }

        $worker = 'Workerman\\Worker';
        $worker::$eventLoopClass = $class;
    }

    protected function tearDown(): void
    {
        // The alias to the real Workerman\\Http\\Client name is process-wide:
        // a fake left in hold mode would strand the cooperative wait of any
        // later test that rides this file's double. Clear the hold arms here,
        // not only in setUp, so the mode never escapes a single test.
        FakeWorkermanHttpClientForTls::$holdRequestsPending = false;
        FakeWorkermanHttpClientForTls::$heldOptions = null;

        if (class_exists('Workerman\\Worker')) {
            $worker = 'Workerman\\Worker';
            $worker::$eventLoopClass = null;
        }
    }

    protected function setUp(): void
    {
        if (!class_exists(\Workerman\Http\Client::class, false)) {
            class_alias(FakeWorkermanHttpClientForTls::class, 'Workerman\Http\Client');
            class_alias(FakeWorkermanHttpResponseForTls::class, 'Workerman\Http\Response');
        }
        FakeWorkermanHttpClientForTls::$constructed = false;
        FakeWorkermanHttpClientForTls::$constructCount = 0;
        FakeWorkermanHttpClientForTls::$lastOptions = [];
        FakeWorkermanHttpClientForTls::$holdRequestsPending = false;
        FakeWorkermanHttpClientForTls::$heldOptions = null;
    }

    /**
     * One vendor client (and therefore one connection pool / TLS handshake)
     * per remote host: repeated dispatches to the same host must reuse the
     * memoized instance, while a different host still gets its own strict
     * context (no cross-host context bleed).
     */
    public function testRepeatedDispatchesToTheSameHostReuseOneVendorClient(): void
    {
        $client = new class extends HttpClient {
            protected function tick(): void
            {
            }

            protected function coroutineRuntimeAvailable(): bool
            {
                return true;
            }
        };

        $this->invokeSendOnce($client, 'https://graphql.anilist.co');
        $this->invokeSendOnce($client, 'https://graphql.anilist.co');

        self::assertSame(
            1,
            FakeWorkermanHttpClientForTls::$constructCount,
            'the second same-host request must reuse the memoized vendor client, not rebuild the pool'
        );

        $this->invokeSendOnce($client, 'https://other.example.org/x');

        self::assertSame(
            2,
            FakeWorkermanHttpClientForTls::$constructCount,
            'a different host must still get its own client with its own strict context'
        );
        self::assertSame(
            'other.example.org',
            $this->strictSslSection(FakeWorkermanHttpClientForTls::$lastOptions)['peer_name']
        );
    }

    /**
     * The client constructed on the live sendOnce() dispatch path must carry a
     * strict ssl context that overrides the vendor's lax defaults.
     */
    public function testTheDispatchPathConstructsTheClientWithStrictTlsVerification(): void
    {
        $client = new class extends HttpClient {
            protected function tick(): void
            {
                // No-op: the fake resolves synchronously; never stall the suite.
            }

            protected function coroutineRuntimeAvailable(): bool
            {
                return true;
            }
        };

        $result = $this->invokeSendOnce($client, 'https://graphql.anilist.co');

        self::assertTrue(
            FakeWorkermanHttpClientForTls::$constructed,
            'sendOnce() must dispatch through the host-provided Workerman Http\\Client'
        );
        self::assertArrayHasKey(
            'context',
            FakeWorkermanHttpClientForTls::$lastOptions,
            'The Workerman client options must carry a TLS context; the vendor default is verify_peer=false'
        );

        $options = $this->strictSslSection(FakeWorkermanHttpClientForTls::$lastOptions);

        self::assertTrue($options['verify_peer'], 'verify_peer must be true');
        self::assertTrue($options['verify_peer_name'], 'verify_peer_name must be true');
        self::assertFalse($options['allow_self_signed'], 'allow_self_signed must be false');
        self::assertSame('graphql.anilist.co', $options['peer_name'], 'SNI peer identity must be pinned');
        self::assertTrue($options['SNI_enabled'], 'SNI must be explicitly enabled');

        // The verification fix must not silently drop the timeout posture.
        self::assertArrayHasKey('timeout', FakeWorkermanHttpClientForTls::$lastOptions);

        self::assertSame(200, $result['status'], 'the fake transport round-trip must complete');
    }

    /**
     * The peer identity follows the request host; the AniList endpoint itself
     * must be pinned verbatim.
     */
    public function testTheStrictContextPinsThePeerNameToTheRequestHost(): void
    {
        $client = new class extends HttpClient {
            protected function tick(): void
            {
            }

            protected function coroutineRuntimeAvailable(): bool
            {
                return true;
            }
        };

        $this->invokeSendOnce($client, 'https://graphql.anilist.co');
        $options = $this->strictSslSection(FakeWorkermanHttpClientForTls::$lastOptions);
        self::assertSame('graphql.anilist.co', $options['peer_name']);

        FakeWorkermanHttpClientForTls::$lastOptions = [];
        $this->invokeSendOnce($client, 'https://other.example.org/x');
        $options = $this->strictSslSection(FakeWorkermanHttpClientForTls::$lastOptions);
        self::assertSame('other.example.org', $options['peer_name']);
    }

    /**
     * Fail-fast law (phlix-anilist-024): a BASE_URL override whose host cannot
     * be parsed carries no peer identity, so the strict TLS context refuses it
     * as a typed AniListApiException BEFORE the dial. The old fallback pinned
     * the constant AniList host as peer_name, which would run the verification
     * against the wrong certificate on whatever channel the override actually
     * dialed — a bypass wearing a verification's clothes. The refusal must be
     * local (no HTTP status) and must never construct the vendor client.
     */
    public function testAnUnparseableHostIsRefusedBeforeTheDial(): void
    {
        $client = new class extends HttpClient {
            protected function tick(): void
            {
            }

            protected function coroutineRuntimeAvailable(): bool
            {
                return true;
            }
        };

        foreach (['https://:8080/graphql', 'not-a-url'] as $url) {
            try {
                $this->invokeSendOnce($client, $url);
                self::fail('a URL with no parseable host must be refused before the dial: ' . $url);
            } catch (AniListApiException $exception) {
                self::assertStringContainsString('no parseable host', $exception->getMessage());
                self::assertNull(
                    $exception->httpStatus(),
                    'the refusal is transport-level and pre-dial: no answer exists (' . $url . ')'
                );
            }
        }

        self::assertSame(
            0,
            FakeWorkermanHttpClientForTls::$constructCount,
            'the refusal must land before any vendor client (and so any dial) is constructed'
        );
    }

    /**
     * Structural law: exactly one vendor-client construction site exists in
     * HttpClient.php and it carries the strict context. A future lax sibling
     * (second site without context) reddens this pin.
     */
    public function testTheOnlyVendorClientConstructionSiteCarriesTheTlsContext(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/HttpClient.php');

        preg_match_all('/new\s+\\\\Workerman\\\\Http\\\\Client\s*\(/', $source, $matches);

        self::assertCount(1, $matches[0], 'exactly one Workerman Http\\Client construction site is allowed');
        $constructionSite =
            "/\\\$client\s*=\s*new\s+\\\\Workerman\\\\Http\\\\Client\(\s*[\[{][^}\]]*'context'\s*=>\s*self::strictTlsContext\(/";

        self::assertSame(
            1,
            preg_match($constructionSite, $source),
            'the sole construction site must pass the strict TLS context inline'
        );
    }

    /**
     * Transport law (phlix-anilist-001): https under Workerman's Swoole loop
     * is the host-registered cURL exception — the cooperative client must
     * NOT be constructed there, because Swoole\Event never sees the
     * OpenSSL-buffered TLS bytes and every async request false-times out on
     * deployed hosts. Branch selection pinned offline at the seams.
     */
    public function testHttpsUnderTheSwooleLoopTakesTheCurlPathAndNeverBuildsTheVendorClient(): void
    {
        $this->setLoopClass('Workerman\\Events\\Swoole');

        $client = new class extends HttpClient {
            public bool $curlTook = false;

            protected function coroutineRuntimeAvailable(): bool
            {
                return true;
            }

            protected function sendOnceCurl(string $method, string $url, ?string $requestBody, array $headers): array
            {
                $this->curlTook = true;

                return ['status' => 200, 'body' => '{"data":{}}', 'retry_after' => null];
            }
        };

        $result = $this->invokeSendOnce($client, 'https://graphql.anilist.co');

        self::assertTrue($client->curlTook, 'https under the Swoole loop must route to the cURL transport');
        self::assertSame(
            0,
            FakeWorkermanHttpClientForTls::$constructCount,
            'the broken-regime path must never construct the async vendor client'
        );
        self::assertSame(200, $result['status']);
    }

    /**
     * The cURL exception is scoped to https-under-Swoole only: a live
     * coroutine on the same loop class still yields cooperatively for
     * plaintext, so the async path (and its strict context, harmless for
     * http) keeps working — pinning that the fix does not over-fork.
     */
    public function testPlaintextUnderTheSwooleLoopStillUsesTheAsyncVendorClient(): void
    {
        $this->setLoopClass('Workerman\\Events\\Swoole');

        $client = new class extends HttpClient {
            protected function tick(): void
            {
            }

            protected function coroutineRuntimeAvailable(): bool
            {
                return true;
            }
        };

        $this->invokeSendOnce($client, 'http://graphql.anilist.co');

        self::assertSame(
            1,
            FakeWorkermanHttpClientForTls::$constructCount,
            'plaintext is not the broken TLS regime; the cooperative dispatch stands'
        );
    }

    /**
     * Structural law: the blocking transport is a single site and pins the
     * same security posture the async path carries — verification on, HTTPS
     * protocol restriction both ways, no redirect following (the bearer
     * token must not ride one), and a size-gated streaming sink. A laxer
     * cURL option or a second unbraced curl_init site reddens this pin.
     */
    public function testTheBlockingCurlSitePinsTheTlsAndCeilingPosture(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/HttpClient.php');

        preg_match_all('/curl_init\s*\(/', $source, $initSites);
        self::assertCount(1, $initSites[0], 'exactly one cURL transport site is allowed');

        $pins = [
            '/CURLOPT_SSL_VERIFYPEER\s*=>\s*true/',
            '/CURLOPT_SSL_VERIFYHOST\s*=>\s*2/',
            '/CURLOPT_PROTOCOLS\s*=>\s*CURLPROTO_HTTPS/',
            '/CURLOPT_REDIR_PROTOCOLS\s*=>\s*CURLPROTO_HTTPS/',
            '/CURLOPT_FOLLOWLOCATION\s*=>\s*false/',
            '/CURLOPT_WRITEFUNCTION/',
            '/CURLOPT_HEADERFUNCTION/',
        ];
        foreach ($pins as $pattern) {
            self::assertSame(1, preg_match($pattern, $source), 'the cURL transport must pin ' . $pattern);
        }
    }

    /**
     * phlix-anilist-042: the request-timeout refusal is a deadline on
     * ELAPSED monotonic time, not a count of nominal ticks. A vendor request
     * that never resolves is driven through the real sendOnce() cooperative
     * wait with a virtual clock that advances a full second per tick: the
     * refusal arrives after exactly the MAX_WAIT_SEC budget of ticks. A wait
     * that counted ticks, or read the real hrtime on either side of the
     * comparison, cannot satisfy both the message and the tick budget under
     * an injected clock (the runaway guard below converts such a mis-wiring
     * into a fast, legible failure instead of a hung suite).
     */
    public function testAnUnresolvedRequestIsRefusedOnceTheElapsedBudgetIsSpent(): void
    {
        FakeWorkermanHttpClientForTls::$holdRequestsPending = true;

        $client = new class extends HttpClient {
            public int $ticks = 0;

            private int $elapsedNs = 0;

            protected function tick(): void
            {
                if (++$this->ticks > 1_000) {
                    // Runaway guard (see docblock): resolve so the wait ends.
                    $held = FakeWorkermanHttpClientForTls::$heldOptions;
                    $success = is_array($held) ? ($held['success'] ?? null) : null;
                    if (is_callable($success)) {
                        $success(new FakeWorkermanHttpResponseForTls());
                    }

                    return;
                }

                $this->elapsedNs += 1_000_000_000;
            }

            protected function monotonicNs(): int
            {
                return $this->elapsedNs;
            }

            protected function coroutineRuntimeAvailable(): bool
            {
                return true;
            }
        };

        try {
            $this->invokeSendOnce($client, 'https://graphql.anilist.co');
            self::fail('an unresolved request must be refused when the elapsed budget is spent');
        } catch (AniListApiException $exception) {
            self::assertSame('AniList HTTP request timed out', $exception->getMessage());
            self::assertNull(
                $exception->httpStatus(),
                'the refusal is transport-level: it carries no HTTP status'
            );
            self::assertFalse(
                $exception->isNotFound(),
                'a timeout must never classify as not-found'
            );
        }

        self::assertTrue(
            FakeWorkermanHttpClientForTls::$constructed,
            'the request must have been dispatched for real before the wait began'
        );

        $budget = (new \ReflectionClass(HttpClient::class))->getConstant('MAX_WAIT_SEC');
        self::assertIsFloat($budget);
        self::assertSame(
            (int) ceil($budget),
            $client->ticks,
            'a 1s-per-tick virtual clock must spend exactly the second-scale budget before refusing'
        );
    }

    /**
     * The other side of the same arm: a request that resolves inside the
     * budget is returned, not refused. The clock is frozen at zero, so the
     * ONLY exit from the wait is the resolve landing through the success
     * closure — pinning that the deadline is a ceiling, never the routine
     * return path.
     */
    public function testARequestResolvingInsideTheBudgetIsReturnedNotRefused(): void
    {
        FakeWorkermanHttpClientForTls::$holdRequestsPending = true;

        $client = new class extends HttpClient {
            protected function tick(): void
            {
                $held = FakeWorkermanHttpClientForTls::$heldOptions;
                $success = is_array($held) ? ($held['success'] ?? null) : null;
                if (is_callable($success)) {
                    $success(new FakeWorkermanHttpResponseForTls());
                }
            }

            protected function monotonicNs(): int
            {
                return 0;
            }

            protected function coroutineRuntimeAvailable(): bool
            {
                return true;
            }
        };

        $result = $this->invokeSendOnce($client, 'https://graphql.anilist.co');

        self::assertSame(200, $result['status']);
        self::assertSame('{"data":{}}', $result['body']);
    }

    /**
     * Run the real parent sendOnce() through the protected seam.
     *
     * @return array{status: int, body: string, retry_after: string|null}
     */
    private function invokeSendOnce(HttpClient $client, string $url): array
    {
        $method = new \ReflectionMethod(HttpClient::class, 'sendOnce');

        /** @var array{status: int, body: string, retry_after: string|null} $result */
        $result = $method->invoke($client, 'POST', $url, [], []);

        return $result;
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function strictSslSection(array $options): array
    {
        $context = $options['context'];
        self::assertIsArray($context);
        self::assertArrayHasKey('ssl', $context, 'the context must provide a full ssl section');
        $ssl = $context['ssl'];
        self::assertIsArray($ssl);

        /** @var array<string, mixed> $ssl */
        return $ssl;
    }
}
