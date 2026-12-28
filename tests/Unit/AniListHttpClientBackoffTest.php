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
use Phlix\Plugins\Metadata\AniList\AniListPlugin;
use Phlix\Plugins\Metadata\AniList\AniListSettings;
use Phlix\Plugins\Metadata\AniList\HttpClient;
use Phlix\Plugins\Metadata\AniList\HttpClientInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The transport retries HTTP 429 with a cooperative backoff that honours
 * Retry-After — but only where the wait yields (phlix-anilist-008 occupancy
 * law): the ladder doubles pin the yielding regime, and a dedicated test pins
 * the non-yielding regime taking zero in-transport retries. These tests drive
 * the retry loop through a test double so no real network or real sleep is
 * involved.
 *
 * phlix-anilist-031 adds the honest ceiling: a Retry-After above
 * MAX_BACKOFF_SEC is neither obeyed nor fast-laddered — the attempt is
 * abandoned with the typed error. phlix-anilist-032 adds the budget law: the
 * transport re-claims a shared-budget slot before every retry dial, and a
 * ledger that answers a pause hands the typed 429 back instead of burning
 * the wait in-request.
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

    /**
     * phlix-anilist-008 (occupancy half): outside a yielding runtime the
     * retry loop would burn blocking usleeps on the thread serving the
     * request, so request() takes NO in-transport 429 retry there — the
     * first 429 raises the typed exception after exactly one send with zero
     * sleeps, and the caller's ladder re-dispatches the item.
     */
    public function test_non_yielding_regime_takes_zero_in_transport_429_retries(): void
    {
        $client = new NonYieldingBackoffHttpClient([
            ['status' => 429, 'body' => '', 'retry_after' => '1'],
            ['status' => 429, 'body' => '', 'retry_after' => '1'],
            ['status' => 429, 'body' => '', 'retry_after' => '1'],
            ['status' => 429, 'body' => '', 'retry_after' => '1'],
        ]);

        try {
            $client->post('https://graphql.anilist.co', ['query' => 'x']);
            $this->fail('expected the typed 429 hand-off');
        } catch (AniListApiException $e) {
            $this->assertSame(429, $e->httpStatus());
        }

        // One dial, no backoff burned in-request: occupancy is zero.
        $this->assertSame(1, $client->sends, 'non-yielding regime must not retry in-transport');
        $this->assertSame([], $client->sleeps, 'non-yielding regime must not sleep in-request');
    }

    /**
     * The docblock wall-clock claim is pure arithmetic and this pins it:
     * worst-case cooperative backoff is MAX_RETRIES retries of at most
     * MAX_BACKOFF_SEC each. The ladder ceiling (2 x 2^2 = 8 s at the last
     * attempt) and the obey-path (30 s header verbatim) both land under
     * 3 x 60 = 180 s.
     */
    public function test_worst_case_yielding_backoff_occupancy_is_bounded_by_the_stated_arithmetic(): void
    {
        $ref = new \ReflectionClass(HttpClient::class);
        $maxRetries = $ref->getConstant('MAX_RETRIES');
        $maxBackoff = $ref->getConstant('MAX_BACKOFF_SEC');
        $ladderDefault = $ref->getConstant('DEFAULT_BACKOFF_SEC');
        if (!is_int($maxRetries) || !is_float($maxBackoff) || !is_float($ladderDefault)) {
            self::fail('HttpClient backoff constants changed type — re-derive this pin');
        }
        $docblockBound = $maxRetries * $maxBackoff;

        // Header demands 30 s at every attempt: obeyed verbatim (inside the
        // window), so total occupancy is retries x header.
        $client = new BackoffProbeHttpClient([
            ['status' => 429, 'body' => '', 'retry_after' => '30'],
            ['status' => 429, 'body' => '', 'retry_after' => '30'],
            ['status' => 429, 'body' => '', 'retry_after' => '30'],
            ['status' => 200, 'body' => '{"data":{}}', 'retry_after' => null],
        ]);

        $client->post('https://graphql.anilist.co', ['query' => 'x']);

        $total = array_sum($client->sleeps);
        $this->assertCount($maxRetries, $client->sleeps);
        $this->assertLessThanOrEqual(
            $docblockBound,
            $total,
            'aggregate in-request backoff must never exceed MAX_RETRIES x MAX_BACKOFF_SEC'
        );
        $this->assertSame(180.0, $docblockBound, 'the docblock states 3 x 60 = 180 s; keep them in step');

        // phlix-anilist-031: a header above the ceiling must NOT be obeyed
        // and must NOT take a silent fast ladder — the attempt is abandoned
        // with the typed error after exactly one send and zero sleeps, so a
        // server that asked for an hour is never re-dialed in eight seconds.
        $overCeiling = new BackoffProbeHttpClient([
            ['status' => 429, 'body' => '', 'retry_after' => (string) ($maxBackoff + 3600)],
            ['status' => 429, 'body' => '', 'retry_after' => (string) ($maxBackoff + 3600)],
            ['status' => 429, 'body' => '', 'retry_after' => (string) ($maxBackoff + 3600)],
            ['status' => 200, 'body' => '{"data":{}}', 'retry_after' => null],
        ]);

        try {
            $overCeiling->post('https://graphql.anilist.co', ['query' => 'x']);
            $this->fail('expected the typed over-ceiling abandonment');
        } catch (AniListApiException $e) {
            $this->assertSame(429, $e->httpStatus());
            $this->assertStringContainsString('above the 60 s ceiling', $e->getMessage());
        }

        $this->assertSame(1, $overCeiling->sends, 'over-ceiling header must abandon, not retry');
        $this->assertSame([], $overCeiling->sleeps, 'over-ceiling abandonment burns no backoff');
    }

    /**
     * phlix-anilist-031, the 3600 s header the acceptance names: an hour-long
     * Retry-After is a broken proxy or a hostile header, and the transport
     * says so through the typed channel instead of parking the worker or
     * quietly re-dialing on the ladder.
     */
    public function test_hour_long_retry_after_abandons_the_attempt_with_typed_error(): void
    {
        $client = new BackoffProbeHttpClient([
            ['status' => 429, 'body' => '', 'retry_after' => '3600'],
            ['status' => 200, 'body' => '{"data":{}}', 'retry_after' => null],
        ]);

        try {
            $client->post('https://graphql.anilist.co', ['query' => 'x']);
            $this->fail('expected the typed over-ceiling abandonment');
        } catch (AniListApiException $e) {
            $this->assertSame(429, $e->httpStatus());
            $this->assertFalse($e->isNotFound(), 'a rate-limit abandonment is never a memoizable absence');
        }

        $this->assertSame(1, $client->sends);
        $this->assertSame([], $client->sleeps);
    }

    /**
     * The ceiling itself is still honored verbatim (the boundary of the
     * stated window must not become an off-by-one abandonment).
     */
    public function test_retry_after_exactly_at_the_ceiling_is_still_obeyed(): void
    {
        $client = new BackoffProbeHttpClient([
            ['status' => 429, 'body' => '', 'retry_after' => '60'],
            ['status' => 200, 'body' => '{"data":{}}', 'retry_after' => null],
        ]);

        $client->post('https://graphql.anilist.co', ['query' => 'x']);

        $this->assertSame([60.0], $client->sleeps);
        $this->assertSame(2, $client->sends);
    }

    /**
     * phlix-anilist-032 (dial-count half): every retry dial passes the shared
     * budget seam. The probe records the calls, so a 429 storm that takes all
     * MAX_RETRIES retries must ask the ledger once per retry — no uncounted
     * dials on top of the slot the caller already claimed.
     */
    public function test_every_retry_dial_reclaims_a_shared_budget_slot(): void
    {
        $maxRetries = (new \ReflectionClass(HttpClient::class))->getConstant('MAX_RETRIES');
        if (!is_int($maxRetries)) {
            self::fail('HttpClient::MAX_RETRIES changed type — re-derive this pin');
        }

        $client = new BackoffProbeHttpClient(array_fill(
            0,
            $maxRetries + 1,
            ['status' => 429, 'body' => '', 'retry_after' => '1']
        ));

        try {
            $client->post('https://graphql.anilist.co', ['query' => 'x']);
            $this->fail('expected exhaustion');
        } catch (AniListApiException $e) {
            $this->assertSame(429, $e->httpStatus());
        }

        $this->assertSame(
            $maxRetries,
            $client->reclaims,
            'one budget re-claim per retry dial — retries are dials too'
        );
        $this->assertSame(
            $maxRetries + 1,
            $client->sends,
            'the re-claims and the dials must agree: each retry dialed after a re-claim'
        );
    }

    /**
     * phlix-anilist-032 (pause half): when the ledger answers a wait for the
     * retry dial, the transport does NOT burn that pause inside the request
     * (occupancy law) and does NOT dial past the account's allowance — it
     * hands the typed 429 back so the caller's throttled ladder re-dispatches
     * the item.
     */
    public function test_a_budget_pause_at_the_retry_dial_hands_back_the_typed_429(): void
    {
        $client = new LedgerPausingBackoffHttpClient(
            [
                ['status' => 429, 'body' => '', 'retry_after' => '1'],
                ['status' => 429, 'body' => '', 'retry_after' => '1'],
                ['status' => 200, 'body' => '{"data":{}}', 'retry_after' => null],
            ],
            static fn (): float => 5.0,
        );

        try {
            $client->post('https://graphql.anilist.co', ['query' => 'x']);
            $this->fail('expected the typed budget-pause hand-off');
        } catch (AniListApiException $e) {
            $this->assertSame(429, $e->httpStatus());
            $this->assertStringContainsString('shared request budget', $e->getMessage());
        }

        // One dial answered 429, one backoff burned, one re-claim asked — and
        // the second dial never went out: the ledger owns that wait.
        $this->assertSame(1, $client->sends);
        $this->assertSame([1.0], $client->sleeps);
        $this->assertSame(1, $client->reclaims);
    }

    /**
     * r1 major (phlix-anilist-032's operative half): every pin above drives
     * the dial count through a `reclaimBudgetSlot()` OVERRIDE, so the shipped
     * closure-invocation branch never ran. This double wires the ledger
     * through the CONSTRUCTOR and overrides nothing but the transport, the
     * sleep and the regime probe — so the production seam body is what the
     * counter measures. Deleting the closure argument in
     * AniListPlugin::ensureApi() (or the seam body) goes red here.
     */
    public function test_the_shipped_seam_invokes_the_wired_ledger_closure_once_per_retry(): void
    {
        $maxRetries = (new \ReflectionClass(HttpClient::class))->getConstant('MAX_RETRIES');
        if (!is_int($maxRetries)) {
            self::fail('HttpClient::MAX_RETRIES changed type — re-derive this pin');
        }

        $calls = 0;
        $client = new ClosureWiredBackoffHttpClient(
            array_fill(0, $maxRetries + 1, ['status' => 429, 'body' => '', 'retry_after' => '1']),
            static function () use (&$calls) {
                $calls++;

                return 0.0;
            },
        );

        $this->assertSame(
            HttpClient::class,
            (new \ReflectionMethod($client, 'reclaimBudgetSlot'))->getDeclaringClass()->getName(),
            'the pin is worthless if this double overrides the seam again'
        );

        try {
            $client->post('https://graphql.anilist.co', ['query' => 'x']);
            $this->fail('expected exhaustion');
        } catch (AniListApiException $e) {
            $this->assertSame(429, $e->httpStatus());
        }

        $this->assertSame($maxRetries, $calls, 'the wired closure must run once per retry dial');
        $this->assertSame($maxRetries + 1, $client->sends, 'each re-claim is followed by exactly one dial');
    }

    /**
     * Same shipped seam, pause posture: a wired ledger that answers a wait
     * hands the typed 429 back through the production branch rather than
     * burning the pause inside the request.
     */
    public function test_the_shipped_seam_hands_back_the_typed_429_when_the_wired_ledger_pauses(): void
    {
        $calls = 0;
        $client = new ClosureWiredBackoffHttpClient(
            [
                ['status' => 429, 'body' => '', 'retry_after' => '1'],
                ['status' => 200, 'body' => '{"data":{}}', 'retry_after' => null],
            ],
            static function () use (&$calls) {
                $calls++;

                return 5.0;
            },
        );

        try {
            $client->post('https://graphql.anilist.co', ['query' => 'x']);
            $this->fail('expected the typed budget-pause hand-off');
        } catch (AniListApiException $e) {
            $this->assertSame(429, $e->httpStatus());
            $this->assertStringContainsString('shared request budget', $e->getMessage());
        }

        $this->assertSame(1, $calls, 'the seam ran once, through the shipped body');
        $this->assertSame(1, $client->sends, 'the second dial never went out');
        $this->assertSame([1.0], $client->sleeps);
    }

    /**
     * The shipped seam's malformed-answer arm: a ledger that answers something
     * non-numeric is treated as "dial now" (0.0), never as a wait and never as
     * a type error escaping the transport contract.
     */
    public function test_the_shipped_seam_treats_a_non_numeric_ledger_answer_as_dial_now(): void
    {
        $client = new ClosureWiredBackoffHttpClient(
            [
                ['status' => 429, 'body' => '', 'retry_after' => '1'],
                ['status' => 200, 'body' => '{"data":{"ok":1}}', 'retry_after' => null],
            ],
            static fn (): string => 'not-a-number',
        );

        $result = $client->post('https://graphql.anilist.co', ['query' => 'x']);

        $this->assertSame(['data' => ['ok' => 1]], $result);
        $this->assertSame(2, $client->sends, 'a garbage ledger answer must not stall the retry');
    }

    /**
     * r1 major, the wiring half: the closure the transport is built with is
     * the plugin's own ledger claim. This reaches through the real
     * ensureApi() and invokes the wired closure — the only pin that fails if
     * the second HttpClient argument is dropped.
     */
    public function test_ensure_api_wires_the_shared_ledger_claim_into_the_transport(): void
    {
        $plugin = new LedgerClaimCountingPlugin(new AniListSettings(
            accessToken: 'test-token',
            username: 'wired-user',
            syncEnabled: true,
        ));

        (new \ReflectionMethod(AniListPlugin::class, 'ensureApi'))->invoke($plugin);

        $api = (new \ReflectionProperty(AniListPlugin::class, 'api'))->getValue($plugin);
        $this->assertInstanceOf(AniListApi::class, $api, 'a configured token must build the client');

        $http = (new \ReflectionProperty(AniListApi::class, 'http'))->getValue($api);
        $this->assertInstanceOf(HttpClient::class, $http);

        $seam = (new \ReflectionProperty(HttpClient::class, 'budgetReclaim'))->getValue($http);
        $this->assertInstanceOf(
            \Closure::class,
            $seam,
            'phlix-anilist-032: an unwired transport spends every retry uncounted against the shared budget'
        );

        $this->assertSame(0, $plugin->claims, 'wiring alone must not bill a slot');
        $this->assertSame(0.0, $seam());
        $this->assertSame(1, $plugin->claims, 'the wired closure must route to claimBudgetSlot()');
    }

    /**
     * r1 minor (phlix-anilist-031's other header form): RFC 7231 allows
     * Retry-After as an HTTP-date, and the ceiling must gate that form too —
     * an hour-out date is abandoned, not slipped past the numeric-only check
     * into the 2 s fast ladder README.md:391-398 promises never to take.
     */
    public function test_an_http_date_retry_after_above_the_ceiling_abandons_too(): void
    {
        // DATE_RFC7231 is deprecated since PHP 8.5 (the format always means
        // GMT regardless of the active timezone); the literal build below is
        // byte-identical to gmdate(DATE_RFC7231, $ts).
        $client = new BackoffProbeHttpClient([
            ['status' => 429, 'body' => '', 'retry_after' => gmdate('D, d M Y H:i:s', time() + 3600) . ' GMT'],
            ['status' => 200, 'body' => '{"data":{}}', 'retry_after' => null],
        ]);

        try {
            $client->post('https://graphql.anilist.co', ['query' => 'x']);
            $this->fail('expected the typed over-ceiling abandonment');
        } catch (AniListApiException $e) {
            $this->assertSame(429, $e->httpStatus());
            $this->assertStringContainsString('above the 60 s ceiling', $e->getMessage());
            $this->assertFalse($e->isNotFound(), 'a rate-limit abandonment is never a memoizable absence');
        }

        $this->assertSame(1, $client->sends, 'an hour-out date header must abandon, not fast-ladder');
        $this->assertSame([], $client->sleeps);
    }

    /**
     * The date form is still a real ask when it lands inside the window: it is
     * resolved against now and obeyed, not laddered. The range absorbs a
     * second boundary between building the header and resolving it.
     */
    public function test_an_http_date_retry_after_inside_the_window_is_resolved_and_obeyed(): void
    {
        $client = new BackoffProbeHttpClient([
            ['status' => 429, 'body' => '', 'retry_after' => gmdate('D, d M Y H:i:s', time() + 30) . ' GMT'],
            ['status' => 200, 'body' => '{"data":{}}', 'retry_after' => null],
        ]);

        $client->post('https://graphql.anilist.co', ['query' => 'x']);

        $this->assertSame(2, $client->sends);
        $this->assertCount(1, $client->sleeps);
        $this->assertGreaterThanOrEqual(28.0, $client->sleeps[0], 'the date form is obeyed, not laddered');
        $this->assertLessThanOrEqual(30.0, $client->sleeps[0]);
    }

    /**
     * A header that is neither delta-seconds nor a parseable date is
     * malformed and keeps the ladder (the no-header path) — the date arm must
     * not turn garbage into an abandonment.
     */
    public function test_an_unparseable_retry_after_header_still_takes_the_ladder(): void
    {
        $client = new BackoffProbeHttpClient([
            ['status' => 429, 'body' => '', 'retry_after' => 'not-a-date'],
            ['status' => 429, 'body' => '', 'retry_after' => gmdate('D, d M Y H:i:s', time() - 100) . ' GMT'],
            ['status' => 200, 'body' => '{"data":{}}', 'retry_after' => null],
        ]);

        $client->post('https://graphql.anilist.co', ['query' => 'x']);

        // Garbage, then a date already past: both malformed, both ladder.
        $this->assertSame([2.0, 4.0], $client->sleeps);
    }
}

/**
 * request() takes zero in-transport 429 retries where the runtime cannot
 * yield: this double pins coroutineRuntimeAvailable() false (the shipped
 * offline answer anyway) and records any sleep the loop still attempted, so
 * the refusal is measured, not assumed.
 */
final class NonYieldingBackoffHttpClient extends HttpClient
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

    protected function coroutineRuntimeAvailable(): bool
    {
        return false;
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
 * Like BackoffProbeHttpClient, but the real backoffSleep() runs: only the
 * bounded blocking primitive is stubbed to record instead of wait. The
 * coroutine gate is pinned open so request() takes the retry path; the
 * Timer::sleep proof still fails (no Workerman on the test host), so the
 * routing under test is the real one — yield-gate open, proof false,
 * bounded blocking primitive.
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

    protected function coroutineRuntimeAvailable(): bool
    {
        return true;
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
 * Pins the yielding regime open so the in-transport 429 retry loop is the
 * shipped one (request() skips retries entirely where the runtime does not
 * yield — see the non-yielding occupancy test). The budget seam is recorded as
 * a dial count (phlix-anilist-032) and always answers "dial now", so the
 * retry ladder itself stays what the other tests measure.
 */
final class BackoffProbeHttpClient extends HttpClient
{
    /** @var list<float> */
    public array $sleeps = [];

    /** @var int re-claims asked of the shared budget (phlix-anilist-032) */
    public int $reclaims = 0;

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

    protected function coroutineRuntimeAvailable(): bool
    {
        return true;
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

    protected function reclaimBudgetSlot(): float
    {
        $this->reclaims++;

        return 0.0;
    }
}

/**
 * Same probe shape, but the shared-budget seam is the REAL one wired to a
 * scripted ledger answer — this is how phlix-anilist-032's pause posture is
 * pinned without a plugin or a slot file.
 */
final class LedgerPausingBackoffHttpClient extends HttpClient
{
    /** @var list<float> */
    public array $sleeps = [];

    /** @var int re-claims asked of the shared budget */
    public int $reclaims = 0;

    public int $sends = 0;

    /** @var list<array{status: int, body: string, retry_after: string|null}> */
    private array $queue;

    /**
     * @param list<array{status: int, body: string, retry_after: string|null}> $queue
     * @param \Closure(): float $ledger
     */
    public function __construct(array $queue, private readonly \Closure $ledger)
    {
        parent::__construct(new NullLogger());
        $this->queue = $queue;
    }

    protected function coroutineRuntimeAvailable(): bool
    {
        return true;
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

    protected function reclaimBudgetSlot(): float
    {
        $this->reclaims++;

        return max(0.0, ($this->ledger)());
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

/**
 * The r1-major double: the ledger is wired through the REAL constructor
 * argument and `reclaimBudgetSlot()` is NOT overridden, so request() runs the
 * shipped seam body (the null-check, the closure invocation, the numeric
 * guard). Only the transport, the sleep and the regime probe are stubbed —
 * the same shapes BackoffProbeHttpClient uses for the ladder pins.
 */
final class ClosureWiredBackoffHttpClient extends HttpClient
{
    /** @var list<float> */
    public array $sleeps = [];

    public int $sends = 0;

    /** @var list<array{status: int, body: string, retry_after: string|null}> */
    private array $queue;

    /**
     * @param list<array{status: int, body: string, retry_after: string|null}> $queue
     * @param \Closure $ledger the scripted shared-budget answer, handed to the
     *                         transport exactly as AniListPlugin::ensureApi()
     *                         hands it the live claim
     */
    public function __construct(array $queue, private readonly \Closure $ledger)
    {
        parent::__construct(new NullLogger(), $this->ledger);
        $this->queue = $queue;
    }

    protected function coroutineRuntimeAvailable(): bool
    {
        return true;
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
 * Plugin double for the wiring tripwire: counts the shared-budget claims the
 * transport's closure actually makes. Overriding the claim (rather than the
 * transport seam) keeps the production closure body under test.
 */
final class LedgerClaimCountingPlugin extends AniListPlugin
{
    public int $claims = 0;

    protected function claimBudgetSlot(): float
    {
        $this->claims++;

        return 0.0;
    }
}
