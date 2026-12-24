<?php

/**
 * HttpClient seam tests - tick() and backoffSleep() coverage.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\HttpClient;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Tests for HttpClient tick() and backoffSleep() methods.
 * These methods are protected and designed to be seams for testing.
 */
final class HttpClientSeamTest extends TestCase
{
    public function testTickMethodExistsAndIsCallable(): void
    {
        $client = new class extends HttpClient {
            public int $tickCallCount = 0;

            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                // Call tick to verify it's accessible
                $this->tickCallCount++;
                $this->tick();
                return ['status' => 200, 'body' => '{}', 'retry_after' => null];
            }
        };

        // Should not throw - tick should be callable
        $client->get('https://example.com/api');
        $this->assertSame(1, $client->tickCallCount);
    }

    public function testBackoffSleepNegativeSecondsReturnsEarly(): void
    {
        // phlix-anilist-043: these seam tests used to override backoffSleep()
        // themselves and then call parent::backoffSleep() for real — pinning a
        // copy of the guard while burning genuine wall time in the usleep
        // fallback. The real routing now runs end to end through the fakeable
        // blockingSleep() primitive, so the actual guard has teeth and the
        // suite never waits (workerman is suggested-only: the fallback branch
        // is the only one a test host ever reaches).
        $client = new class (new NullLogger()) extends HttpClient {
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

        // Test negative
        $client->publicBackoffSleep(-1.0);
        // Test zero
        $client->publicBackoffSleep(0.0);

        $this->assertSame(
            [],
            $client->blockedWith,
            'the real guard must swallow non-positive intervals before any sleep primitive runs'
        );
    }

    public function testBackoffSleepPositiveSecondsCallsParent(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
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

        $client->publicBackoffSleep(1.5);

        $this->assertSame(
            [1.5],
            $client->blockedWith,
            'a positive interval must reach the sleep primitive with its value intact'
        );
    }

    /**
     * phlix-anilist-044: this test previously wrapped a tick() call in
     * microtime() and asserted elapsed > 0.0001s. That measures the OS
     * scheduler, not the plugin, and it load-flakes on shared runners.
     * Assert the deterministic contract instead, in the call-site-plus-value
     * pin idiom AniListSyncIntervalTest uses for timer arming: the seam is
     * callable and returns void, its body sleeps through a usleep derived
     * from the adaptive tickIntervalSec and ramps it toward TICK_MAX_SEC
     * (the pin rotated with phlix-anilist-036 — the fixed 1 ms spin is the
     * defect, not the law), and that derived sleep is a positive number of
     * microseconds - so the cooperative wait in sendOnce() can never
     * silently regress to a busy spin (what the elapsed check tried to
     * catch, flakily).
     */
    public function testTickSleepsViaUsleepContractNotWallClock(): void
    {
        $client = new class extends HttpClient {
        };

        $tickMethod = new \ReflectionMethod(HttpClient::class, 'tick');
        $tickMethod->setAccessible(true);
        $this->assertNull(
            $tickMethod->invoke($client),
            'the default tick() must run to completion and return void'
        );

        $src = file_get_contents(__DIR__ . '/../../src/HttpClient.php');
        $this->assertIsString($src);
        $this->assertMatchesRegularExpression(
            '/protected function tick\(\): void\s*\{\s*usleep\(\(int\) \(\$this->tickIntervalSec \* 1_000_000\)\);\s*\$this->tickIntervalSec = min\(\$this->tickIntervalSec \* 2, self::TICK_MAX_SEC\);\s*\}/',
            $src,
            'tick() must sleep through the adaptive interval and ramp it toward TICK_MAX_SEC (phlix-anilist-036), not a fixed 1 ms spin'
        );

        $tickSec = (new \ReflectionClass(HttpClient::class))->getConstant('TICK_SEC');
        $this->assertIsFloat($tickSec);
        $this->assertGreaterThan(0.0, $tickSec, 'TICK_SEC must be a positive duration');
        $this->assertGreaterThanOrEqual(
            1,
            (int) ($tickSec * 1_000_000),
            'the derived sleep must request at least one microsecond, never usleep(0)'
        );

        $tickCap = (new \ReflectionClass(HttpClient::class))->getConstant('TICK_MAX_SEC');
        $this->assertIsFloat($tickCap);
        $this->assertGreaterThan($tickSec, $tickCap, 'the ramp must stop at a ceiling above its floor, never grow unbounded');
    }

    /**
     * phlix-anilist-036, behavioural side of the ramp: the interval starts
     * at TICK_SEC, doubles per tick and sticks at TICK_MAX_SEC. The full
     * ramp costs well under a second of real usleep, so the suite can pin
     * the actual growth instead of only the source shape.
     */
    public function testTickIntervalRampsGeometricallyAndStopsAtTheCeiling(): void
    {
        $client = new class extends HttpClient {
            public function callTick(): void
            {
                $this->tick();
            }
        };

        $interval = new \ReflectionProperty(HttpClient::class, 'tickIntervalSec');
        $ref = new \ReflectionClass(HttpClient::class);
        $tickSec = $ref->getConstant('TICK_SEC');
        $cap = $ref->getConstant('TICK_MAX_SEC');
        $this->assertIsFloat($tickSec);
        $this->assertIsFloat($cap);

        $this->assertSame($tickSec, $interval->getValue($client), 'a fresh client starts the wait at the responsive floor');

        $seen = [];
        for ($i = 0; $i < 8; $i++) {
            $seen[] = $interval->getValue($client);
            $client->callTick();
        }

        $this->assertSame(
            [$tickSec, $tickSec * 2, $tickSec * 4, $tickSec * 8, $tickSec * 16, $tickSec * 32, $cap, $cap],
            $seen,
            'the poll backs off geometrically and stops growing at TICK_MAX_SEC'
        );
        $this->assertSame($cap, $interval->getValue($client), 'the ramp never exceeds the ceiling');
    }

    public function testBackoffSleepProcessesPositiveSeconds(): void
    {
        // phlix-anilist-043: real routing through the fakeable primitive — on
        // a workerman-less host the fallback branch is the only one a test can
        // reach, and that fallback's wait now lands on the blockingSleep() seam.
        $client = new class (new NullLogger()) extends HttpClient {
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

        // Call with positive seconds
        $client->publicBackoffSleep(0.001);

        // The key thing is the code path is exercised
        $this->assertSame([0.001], $client->blockedWith, 'backoffSleep should execute the positive seconds path');
    }

    public function testTickIsProtectedAndCanBeOverridden(): void
    {
        $tickWasOverridden = false;

        $client = new class ($tickWasOverridden) extends HttpClient {
            /** @var bool */
            private $tickOverridden;

            public function __construct(bool $flag)
            {
                parent::__construct(new NullLogger());
                $this->tickOverridden = $flag;
            }

            protected function tick(): void
            {
                // Set the flag through the property
                $this->tickOverridden = true;
                // Don't call parent - we're just testing override works
            }

            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                $this->tick();
                return ['status' => 200, 'body' => '{}', 'retry_after' => null];
            }

            public function wasTickOverridden(): bool
            {
                return $this->tickOverridden;
            }
        };

        $client->get('https://example.com/api');

        $this->assertTrue($client->wasTickOverridden(), 'tick() should be overridable');
    }

    public function testBackoffSleepIsProtectedAndCanBeOverridden(): void
    {
        $backoffWasOverridden = false;

        $client = new class ($backoffWasOverridden) extends HttpClient {
            /** @var bool */
            private $backoffOverridden;

            public function __construct(bool $flag)
            {
                parent::__construct(new NullLogger());
                $this->backoffOverridden = $flag;
            }

            public function publicBackoffSleep(float $seconds): void
            {
                $this->backoffSleep($seconds);
            }

            protected function backoffSleep(float $seconds): void
            {
                $this->backoffOverridden = true;
                // Don't call parent - we're just testing override works
            }

            public function wasBackoffOverridden(): bool
            {
                return $this->backoffOverridden;
            }
        };

        $client->publicBackoffSleep(1.0);

        $this->assertTrue($client->wasBackoffOverridden(), 'backoffSleep() should be overridable');
    }

    public function testBackoffSleepHandlesZeroGracefully(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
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

        // Should not throw and should return early
        $client->publicBackoffSleep(0.0);
        $this->assertSame([], $client->blockedWith);
    }

    public function testTickRecordsCooperativeWaitBehavior(): void
    {
        $client = new class extends HttpClient {
            public int $tickCallCount = 0;

            protected function tick(): void
            {
                $this->tickCallCount++;
                // Call parent for actual sleep
                parent::tick();
            }

            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                // Simulate the cooperative wait by calling tick twice
                $this->tickCallCount = 0;
                $this->tick();
                $this->tick();
                return ['status' => 200, 'body' => '{"data":{"ok":true}}', 'retry_after' => null];
            }
        };

        $client->get('https://example.com/api');

        $this->assertSame(2, $client->tickCallCount, 'tick() should be called twice in cooperative wait simulation');
    }

    public function testSendOnceMethodIsProtectedAndCanBeOverridden(): void
    {
        $sendOnceWasCalled = false;
        $setFlag = static function (bool $value) use (&$sendOnceWasCalled): void {
            $sendOnceWasCalled = $value;
        };

        $client = new class ($setFlag) extends HttpClient {
            /** @var callable */
            private $setFlag;

            public function __construct(callable $setFlag)
            {
                parent::__construct(new NullLogger());
                $this->setFlag = $setFlag;
            }

            protected function sendOnce(string $method, string $url, array $data, array $headers): array
            {
                ($this->setFlag)(true);
                return ['status' => 200, 'body' => '{"data":{"ok":true}}', 'retry_after' => null];
            }
        };

        $client->get('https://example.com/api');

        $this->assertTrue($sendOnceWasCalled, 'sendOnce() should be overridable and callable');
    }

    public function testBackoffSleepWithVariousPositiveValues(): void
    {
        $client = new class (new NullLogger()) extends HttpClient {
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

        $client->publicBackoffSleep(0.5);
        $client->publicBackoffSleep(1.0);
        $client->publicBackoffSleep(2.5);

        $this->assertSame([0.5, 1.0, 2.5], $client->blockedWith);
    }
}
