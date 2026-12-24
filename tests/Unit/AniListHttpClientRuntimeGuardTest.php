<?php

/**
 * ANL-1 / S-anilist-01: the transport routing law.
 *
 * phlix-anilist-001 retired the old "throw unless a Swoole loop is present"
 * guard — that gate opened ONLY onto the regime the host documents as broken
 * for TLS (phlix-server src/Common/Http/EventLoopTls.php: Swoole\Event epolls
 * the raw fd, OpenSSL-buffered TLS bytes are never seen, every https request
 * false-times out). The law now mirrors the host and the trakt sibling:
 * blocking cURL is the DEFAULT transport; the cooperative async path is taken
 * only inside a live, sleep-hooked coroutine AND never for https under the
 * Swoole loop. A degraded hook state (phlix-anilist-023) must route to cURL
 * rather than freeze the resident worker in a hard usleep.
 *
 * Every test here is offline: transports are pinned at the protected seams,
 * no network is touched.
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
 * Stands in for Workerman\Worker when the real class is not installed (the
 * transport is a host-supplied suggestion, never a composer requirement), so
 * the loop-class probe always has a declared public static $eventLoopClass
 * and a false-returning isRunning().
 */
final class FakeWorkerForLoopGuard
{
    public static ?string $eventLoopClass = null;

    public static function isRunning(): bool
    {
        return false;
    }
}

final class AniListHttpClientRuntimeGuardTest extends TestCase
{
    protected function tearDown(): void
    {
        if (class_exists('Workerman\\Worker')) {
            $worker = 'Workerman\\Worker';
            $worker::$eventLoopClass = null;
        }
    }

    /**
     * Point Workerman\Worker::$eventLoopClass at the given loop class (or
     * null) — aliasing the fake when the real package is absent, exactly the
     * vendor-alias idiom the TLS suite already uses.
     */
    private function setLoopClass(?string $class): void
    {
        if (class_exists('Workerman\\Worker') === false) {
            class_alias(FakeWorkerForLoopGuard::class, 'Workerman\\Worker');
        }

        $worker = 'Workerman\\Worker';
        $worker::$eventLoopClass = $class;
    }

    public function testSendOnceRoutesToBlockingCurlWhenNoCoroutineRuntime(): void
    {
        // The deployed-host defect (phlix-anilist-001): outside a coroutine
        // the client must complete over cURL, not throw, and must never spin
        // the cooperative wait.
        $client = new class extends HttpClient {
            public int $ticks = 0;

            /** @var list<array{method: string, url: string, body: string|null}> */
            public array $curlCalls = [];

            protected function coroutineRuntimeAvailable(): bool
            {
                return false;
            }

            protected function tick(): void
            {
                $this->ticks++;
            }

            protected function sendOnceCurl(string $method, string $url, ?string $requestBody, array $headers): array
            {
                $this->curlCalls[] = ['method' => $method, 'url' => $url, 'body' => $requestBody];

                return ['status' => 200, 'body' => '{"data":{}}', 'retry_after' => null];
            }

            /** @return array{status: int, body: string, retry_after: string|null} */
            public function callSendOnce(): array
            {
                return $this->sendOnce('POST', 'https://graphql.anilist.co', ['query' => '{}'], []);
            }
        };

        $result = $client->callSendOnce();

        self::assertSame(200, $result['status']);
        self::assertCount(1, $client->curlCalls, 'no coroutine runtime must select the blocking cURL transport');
        self::assertSame(
            '{"query":"{}"}',
            $client->curlCalls[0]['body'],
            'the POST body must be encoded once in the router and handed to the transport'
        );
        self::assertSame(0, $client->ticks, 'the cooperative wait must never run on the cURL path');
    }

    public function testSendOnceRoutesHttpsToBlockingCurlUnderTheSwooleLoop(): void
    {
        // Host EventLoopTls mirror inside the plugin: the loop class that
        // used to be REQUIRED for any dispatch is now the cURL trigger for
        // https (phlix-anilist-001), while plaintext keeps the async path.
        $this->setLoopClass('Workerman\\Events\\Swoole');

        $client = new class extends HttpClient {
            /** @var list<string> */
            public array $took = [];

            protected function coroutineRuntimeAvailable(): bool
            {
                return true;
            }

            protected function sendOnceAsync(string $method, string $url, ?string $requestBody, array $headers): array
            {
                $this->took[] = 'async';

                return ['status' => 200, 'body' => '', 'retry_after' => null];
            }

            protected function sendOnceCurl(string $method, string $url, ?string $requestBody, array $headers): array
            {
                $this->took[] = 'curl';

                return ['status' => 200, 'body' => '', 'retry_after' => null];
            }

            public function callSendOnce(string $url): void
            {
                $this->sendOnce('POST', $url, [], []);
            }
        };

        $client->callSendOnce('https://graphql.anilist.co');
        self::assertSame(
            ['curl'],
            $client->took,
            'https under the Swoole loop must take the host-registered cURL exception'
        );

        // The async-selection arm for plaintext is pinned in the TLS suite
        // (where the vendor client is faked into existence); here it cannot be
        // asserted because class_exists(Workerman\Http\Client) decides the
        // router BEFORE the async seam is consulted. Pin the mirror branch
        // itself instead: plaintext is never the broken TLS regime.
        $plainProbe = new class extends HttpClient {
            public function probe(string $url): bool
            {
                return $this->requiresBlockingCurl($url);
            }
        };
        self::assertFalse(
            $plainProbe->probe('http://graphql.anilist.co'),
            'plaintext is not the broken TLS regime; the mirror must not block it'
        );
    }

    public function testRequiresBlockingCurlMirrorsTheHostBranches(): void
    {
        $client = new class extends HttpClient {
            public function probe(string $url): bool
            {
                return $this->requiresBlockingCurl($url);
            }
        };

        $this->setLoopClass('Workerman\\Events\\Swoole');
        self::assertTrue($client->probe('https://graphql.anilist.co'));
        self::assertTrue($client->probe('HTTPS://graphql.anilist.co'), 'the host mirror is case-insensitive (stripos)');
        self::assertFalse($client->probe('http://graphql.anilist.co'));
        self::assertFalse($client->probe('graphql.anilist.co'), 'a schemeless URL is not https-prefixed');

        $this->setLoopClass(null);
        self::assertFalse(
            $client->probe('https://graphql.anilist.co'),
            'no declared loop class is not the Swoole regime'
        );

        $this->setLoopClass('Workerman\\Events\\Select');
        self::assertFalse($client->probe('https://graphql.anilist.co'), 'the select loop serves async TLS fine');
    }

    public function testDegradedSleepHooksDisableTheCooperativeGate(): void
    {
        // phlix-anilist-023: hooks observed WITHOUT the sleep bit must not
        // admit the cooperative wait — the 1ms tick would hard-block the
        // resident worker for the whole budget.
        $degraded = new class extends HttpClient {
            protected function swooleHookFlags(): int
            {
                return 0;
            }

            public function probe(): bool
            {
                return $this->sleepHookUsable();
            }
        };
        self::assertFalse($degraded->probe(), 'a runtime without SWOOLE_HOOK_SLEEP must fall back to cURL');

        // No observation possible (Swoole\Runtime absent) no longer stands as
        // "usable" (phlix-anilist-034): the null arm probes instead of
        // defaulting true, and offline the shipped probe answer is false —
        // Workerman\Timer is suggested-only and no test binds that name
        // in-process (AniListProgressPacingTest pins the environment law).
        $unknown = new class extends HttpClient {
            protected function swooleHookFlags(): ?int
            {
                return null;
            }

            public function probe(): bool
            {
                return $this->sleepHookUsable();
            }
        };
        self::assertFalse(
            $unknown->probe(),
            'an unprobed hook state must not bet the cooperative budget on the extension-present default'
        );

        // The probe arm answers with what the proof returns, and asks for one
        // responsive tick — not a caller-sized sleep.
        $probeSpy = new class extends HttpClient {
            /** @var list<float> */
            public array $probedWith = [];

            protected function swooleHookFlags(): ?int
            {
                return null;
            }

            protected function cooperativeSleepAvailable(float $seconds): bool
            {
                $this->probedWith[] = $seconds;

                return true;
            }

            public function probe(): bool
            {
                return $this->sleepHookUsable();
            }
        };
        self::assertTrue($probeSpy->probe(), 'a successful probe opens the gate');
        self::assertSame(
            [(new \ReflectionClass(HttpClient::class))->getConstant('TICK_SEC')],
            $probeSpy->probedWith,
            'the null arm must prove with one TICK_SEC yield before deciding'
        );

        // Hooks carry the sleep flag => the cooperative wait stands.
        $hookValue = defined('SWOOLE_HOOK_SLEEP') === true ? (int) constant('SWOOLE_HOOK_SLEEP') : 0;
        if ($hookValue !== 0) {
            $usable = new class ($hookValue) extends HttpClient {
                public function __construct(private readonly int $flags)
                {
                    parent::__construct();
                }

                protected function swooleHookFlags(): int
                {
                    return $this->flags;
                }

                public function probe(): bool
                {
                    return $this->sleepHookUsable();
                }
            };
            self::assertTrue($usable->probe(), 'SWOOLE_HOOK_ALL-style flag sets must keep the async path');
        }
    }

    public function testProbeIsFalseOutsideALiveCoroutine(): void
    {
        // The real gate on any test runner: not inside a coroutine, no
        // running worker — the honest answer is false, and the CALLER takes
        // cURL (the old typed-throw behaviour is retired; it made every
        // non-Swoole dispatch impossible instead of merely async-free).
        $client = new class extends HttpClient {
            public function probe(): bool
            {
                return $this->coroutineRuntimeAvailable();
            }
        };

        self::assertFalse($client->probe());
    }

    public function testBlockingTransportFailureRaisesTypedExceptionNotWireCode(): void
    {
        // Transport law travels as an internal exception message (no new
        // wire error codes); a dead cURL endpoint must surface the typed
        // failure with the transport cause, never a silent empty answer.
        $this->expectException(AniListApiException::class);
        $this->expectExceptionMessage('AniList HTTP transport error (cURL)');

        $client = new class extends HttpClient {
            protected function coroutineRuntimeAvailable(): bool
            {
                return false;
            }

            /** @return array{status: int, body: string, retry_after: string|null} */
            public function callSendOnce(): array
            {
                return $this->sendOnce('GET', 'https://127.0.0.1:1/graphql', [], []);
            }
        };

        $client->callSendOnce();
    }

    /**
     * phlix-anilist-002, grep proof: the unguarded \Workerman\Timer::sleep()
     * call site (a bare class_exists/method_exists gate, zero try/catch) is
     * eliminated. The ONLY Timer::sleep call site in the transport now sits
     * inside cooperativeSleepAvailable()'s try block, and backoffSleep()
     * reaches it through no other path.
     */
    public function testTheTimerSleepCallSiteIsProofGuarded(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/src/HttpClient.php');

        self::assertSame(
            1,
            substr_count($src, '\\Workerman\\Timer::sleep($seconds)'),
            'exactly one live Timer::sleep call site may exist in HttpClient'
        );

        $proof = strpos($src, 'protected function cooperativeSleepAvailable(float $seconds): bool');
        $call = strpos($src, '\\Workerman\\Timer::sleep($seconds)');
        $catch = strpos($src, 'catch (\\Throwable) {', (int) $call);
        self::assertIsInt($proof);
        self::assertIsInt($call);
        self::assertIsInt($catch);
        self::assertGreaterThan($proof, $call, 'the sole Timer::sleep call must sit inside the try/catch proof');
        self::assertGreaterThan($call, $catch, 'the proof must catch whatever the sleep throws');

        $backoff = strpos($src, 'protected function backoffSleep(float $seconds): void');
        self::assertIsInt($backoff);
        // Slice exactly the method body: from the declaration to the closing
        // brace after its fallback call. A wider window would swallow the
        // next method's docblock, whose {see Timer::sleep()} reference is
        // prose, not a call site.
        $fallback = strpos($src, '$this->blockingSleep($seconds);', $backoff);
        self::assertIsInt($fallback, 'backoffSleep() must end on the bounded fallback');
        $bodyEnd = strpos($src, "\n    }", $fallback);
        self::assertIsInt($bodyEnd);
        $backoffBody = substr($src, $backoff, $bodyEnd - $backoff);
        self::assertStringNotContainsString(
            'Timer::sleep',
            $backoffBody,
            'backoffSleep() must not call Timer::sleep directly — only through the proof'
        );
        self::assertMatchesRegularExpression(
            '/coroutineRuntimeAvailable\(\) === true\s*&&\s*\$this->cooperativeSleepAvailable\(\$seconds\) === true/',
            $backoffBody,
            'backoffSleep() must gate on the coroutine context AND the try/catch proof'
        );
    }

    /**
     * phlix-anilist-002, behavioural: offline there is no coroutine to yield
     * in, so the real routing must land on the bounded blocking primitive —
     * never a throw escaping the typed contract, never a silent full-interval
     * block inside a vendor sleep.
     */
    public function testBackoffSleepFallsToBlockingSleepOutsideACoroutine(): void
    {
        $client = new class extends HttpClient {
            /** @var list<float> */
            public array $blockedWith = [];

            public function publicBackoffSleep(float $seconds): void
            {
                $this->backoffSleep($seconds);
            }

            protected function blockingSleep(float $seconds): void
            {
                $this->blockedWith[] = $seconds;
            }
        };

        $client->publicBackoffSleep(2.0);

        self::assertSame([2.0], $client->blockedWith, 'the shipped offline runtime must take the bounded blocking fallback');
    }

    /**
     * The cooperative arm: inside a live coroutine whose proof succeeds, the
     * backoff yields and the blocking primitive never runs.
     */
    public function testBackoffSleepYieldsInsideAProvenCoroutine(): void
    {
        $client = new class extends HttpClient {
            public bool $blocked = false;

            public bool $proofAsked = false;

            public function publicBackoffSleep(float $seconds): void
            {
                $this->backoffSleep($seconds);
            }

            protected function coroutineRuntimeAvailable(): bool
            {
                return true;
            }

            protected function cooperativeSleepAvailable(float $seconds): bool
            {
                $this->proofAsked = $seconds > 0.0;

                return true;
            }

            protected function blockingSleep(float $seconds): void
            {
                $this->blocked = true;
            }
        };

        $client->publicBackoffSleep(2.0);

        self::assertTrue($client->proofAsked, 'a live coroutine must attempt the cooperative sleep');
        self::assertFalse($client->blocked, 'a successful cooperative sleep must never block');
    }

    /**
     * The regime the finding names: the coroutine gate says yes but the
     * proof throws (a runtime that cannot actually suspend). The failure
     * must be absorbed and the interval re-served by the bounded fallback —
     * that is what keeps the vendor throw from escaping the typed
     * AniListApiException contract every caller programs against.
     */
    public function testBackoffSleepAbsorbsAThrowingProofAndBlocksBounded(): void
    {
        $client = new class extends HttpClient {
            /** @var list<float> */
            public array $blockedWith = [];

            public function publicBackoffSleep(float $seconds): void
            {
                $this->backoffSleep($seconds);
            }

            protected function coroutineRuntimeAvailable(): bool
            {
                return true;
            }

            protected function cooperativeSleepAvailable(float $seconds): bool
            {
                return false;
            }

            protected function blockingSleep(float $seconds): void
            {
                $this->blockedWith[] = $seconds;
            }
        };

        $client->publicBackoffSleep(4.0);

        self::assertSame([4.0], $client->blockedWith, 'a failed proof falls through to the bounded blocking sleep');
    }
}
