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
     * phlix-anilist-037: the blocking transport dials on a RESIDENT handle,
     * so the posture pins above must convict a dropped reset, not merely a
     * missing option.
     *
     * Connection reuse keeps one handle alive for the client's life, which
     * means an option this matrix no longer names could otherwise survive
     * onto the wire from an earlier dial — the last caller's POST body on a
     * GET, its bearer header on someone else's request. The defense is
     * curl_reset between uses, and it is pinned three ways here: the handle
     * is reset before the matrix is applied (order, structural), the reset
     * seam is the only cleanup on the dial path (no curl_close call exists
     * anywhere — a CurlHandle is an object since PHP 8.0 and frees itself
     * when the last reference goes, and curl_close() is a deprecated no-op
     * since 8.5), and — behaviorally, on a real handle — a
     * parked handle carries no trace of the dial that used it.
     */
    public function testTheResidentHandleIsResetBetweenDialsSoNoPostureSurvivesOne(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/HttpClient.php');

        $dial = strpos($source, 'protected function sendOnceCurl(');
        $checkoutDecl = strpos($source, 'private function acquireCurlHandle(): array');

        self::assertIsInt($dial, 'the blocking transport must exist');
        self::assertIsInt($checkoutDecl, 'the checkout seam must exist');
        self::assertGreaterThan($dial, $checkoutDecl, 'the lifecycle seams live below the dial');

        // Slice the dial body exactly: declaration to the checkout seam. A
        // per-dial curl_init/curl_close pair is the churn this step retires,
        // and a close inside the dial would also strand the resident property
        // on a freed handle — so neither call may appear here at all.
        $dialBody = substr($source, $dial, $checkoutDecl - $dial);

        self::assertStringNotContainsString('curl_init(', $dialBody, 'the dial must not create its own handle');
        self::assertStringNotContainsString('curl_close(', $dialBody, 'the dial must not close the handle it borrowed');

        $acquire = strpos($dialBody, '$this->acquireCurlHandle()');
        $matrix = strpos($dialBody, 'curl_setopt_array($handle, [');
        $exec = strpos($dialBody, 'curl_exec($handle)');
        $release = strpos($dialBody, '$this->releaseCurlHandle(');

        self::assertIsInt($acquire, 'the dial must check its handle out');
        self::assertIsInt($matrix, 'the option matrix must be applied as a set');
        self::assertIsInt($exec, 'the dial must execute on the checked-out handle');
        self::assertIsInt($release, 'the dial must release the handle');
        self::assertLessThan($matrix, $acquire, 'checkout BEFORE the matrix (it resets on the way out)');
        self::assertGreaterThan($exec, $release, 'release AFTER the exec');
        self::assertMatchesRegularExpression(
            '/finally\s*\{[^}]*\$this->releaseCurlHandle\(/',
            $dialBody,
            'the release must sit in a finally, so a throwing exec never strands the handle checked out'
        );

        // Single-site discipline: one creation, one reset, one close per path.
        preg_match_all('/curl_init\s*\(/', $source, $initSites);
        self::assertCount(1, $initSites[0], 'exactly one cURL handle creation site is allowed');

        preg_match_all('/curl_reset\s*\(/', $source, $resetSites);
        self::assertCount(1, $resetSites[0], 'exactly one curl_reset site is allowed (the named seam)');

        // Single-site discipline: one creation, one reset, and no explicit
        // close at all. curl_close() has had no effect since PHP 8.0 turned
        // the handle into an object and is deprecated since 8.5; the throwaway
        // release leg and the destructor free their handles by dropping the
        // last reference. A re-added call would be dead weight at best.
        preg_match_all('/curl_close\s*\(/', $source, $closeSites);
        self::assertCount(0, $closeSites[0], 'handles free by reference drop — no curl_close call may return');

        self::assertSame(
            2,
            substr_count($source, '$this->resetCurlHandle('),
            'both the checkout and the release put the handle at libcurl defaults — drop either and a'
            . ' parked handle (or one handed back by a dead dial) keeps the last caller\'s posture'
        );

        // Behavioral: a real blocking dial, then the parked handle must sit at
        // libcurl defaults. Drop the reset and the last dial's URL stays
        // visible here — the same channel that would keep a stale POST body
        // or Authorization header alive into the next caller's request.
        $client = new class extends HttpClient {
            /** @var list<string> */
            public array $refusals = [];

            protected function coroutineRuntimeAvailable(): bool
            {
                return false; // blocking transport — the shipped default
            }

            public function dial(string $url): void
            {
                try {
                    $this->sendOnce('POST', $url, ['query' => '{__typename}'], ['Authorization' => 'Bearer x']);
                    $this->refusals[] = '(no refusal: the dial completed against a closed port)';
                } catch (AniListApiException $exception) {
                    $this->refusals[] = $exception->getMessage();
                }
            }
        };

        $client->dial('https://127.0.0.1:1/graphql');

        self::assertCount(1, $client->refusals);
        self::assertStringContainsString(
            'AniList HTTP transport error (cURL)',
            $client->refusals[0],
            'the dial must reach the wire and refuse as the typed transport error'
        );

        $parked = (new \ReflectionProperty(HttpClient::class, 'curlHandle'))->getValue($client);
        self::assertInstanceOf(\CurlHandle::class, $parked, 'the dial must leave its handle resident');
        self::assertSame(
            '',
            curl_getinfo($parked, CURLINFO_EFFECTIVE_URL),
            'a parked handle must carry no trace of the dial that used it (curl_reset between uses)'
        );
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
