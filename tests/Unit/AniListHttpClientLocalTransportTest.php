<?php

/**
 * Executed coverage for the REAL {@see HttpClient::sendOnceCurl()} body
 * (phlix-plugin-anilist::S-anilist-031, finding anilist-019).
 *
 * Every other HttpClient test in this repo installs a subclass that OVERRIDES
 * sendOnceCurl — AniListHttpClientTest, AniListHttpClientRuntimeGuardTest,
 * AniListHttpClientTlsTest and the rest all drive seam doubles — so the ~200
 * lines of real cURL wiring (the curl_setopt_array matrix, the
 * CURLOPT_SSL_VERIFYPEER/VERIFYHOST setup, the WRITEFUNCTION chunk sink and its
 * overflow ordering, the HEADERFUNCTION case/last-wins normalization, the
 * transport throw) never executed in CI. The posture was defended instead by
 * file_get_contents(src/HttpClient.php) regex assertions
 * ({@see AniListHttpClientTlsTest::testTheBlockingCurlSitePinsTheTlsAndCeilingPosture()}):
 * text checks that survive logic edits and catch no wiring mistake. A regression
 * that dropped VERIFYPEER on one arm, or mis-ordered the overflow check against
 * the sink append, shipped green.
 *
 * This file closes that by dialing the real transport at a local stream-socket
 * stand-in (tests/Unit/Support/AniListLocalTransportServer.php) on 127.0.0.1 —
 * real libcurl, real handshake, real bytes, no HTTP framework and no cURL mock.
 * Two things make the wire observable:
 *
 *  - the option VALUES, recorded by the namespaced shadow in
 *    tests/Unit/Support/AniListCurlOptionCapture.php (ext-cURL offers no
 *    readback for setopt, so the capture sits at the handoff and stores
 *    production's pristine array BEFORE any per-arm override is applied);
 *  - the bytes themselves, captured by the stand-in.
 *
 * The shipped posture runs with NOTHING overridden in the legs that pin it, and
 * that is what makes those legs two-sided: the strict TLS options are proven
 * operative because the self-signed local peer is REFUSED, and the HTTPS-only
 * protocol pin is operative because a plaintext URL dies before a byte leaves.
 * Each refusal carries its positive control in the same breath — the same
 * stand-in, the same bytes, answering once the one option is relaxed — so no leg
 * can pass on a broken fixture.
 *
 * Mutation check the seat asks for, executed on this tree: flipping
 * `CURLOPT_SSL_VERIFYPEER => true` to false in src reddens three legs here (the
 * recorded value, the source cross-check, and the self-signed refusal); making
 * the write sink accept an oversize chunk instead of returning 0 reddens the
 * overflow leg; setting FOLLOWLOCATION true reddens the redirect leg; dropping
 * the `i` flag off the Retry-After pattern reddens the header leg.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListApiException;
use Phlix\Plugins\Metadata\AniList\HttpClient;
use PHPUnit\Framework\TestCase;

use function Phlix\Plugins\Metadata\AniList\anilistCaptureArm;
use function Phlix\Plugins\Metadata\AniList\anilistCaptureMatrix;
use function Phlix\Plugins\Metadata\AniList\anilistCaptureProbeSink;
use function Phlix\Plugins\Metadata\AniList\anilistCaptureRelaxProtocols;
use function Phlix\Plugins\Metadata\AniList\anilistCaptureRelaxTls;
use function Phlix\Plugins\Metadata\AniList\anilistCaptureReset;
use function Phlix\Plugins\Metadata\AniList\anilistCaptureSetVerifyHost;
use function Phlix\Plugins\Metadata\AniList\anilistCaptureSetVerifyPeer;
use function Phlix\Plugins\Metadata\AniList\anilistCaptureSinkCalls;
use function Phlix\Plugins\Metadata\AniList\anilistCaptureSingletons;

/*
 * Load the option capture at DISCOVERY time, not from setUp.
 *
 * The capture is a namespace-shadow over curl_setopt_array(), and PHP binds an
 * unqualified call to its target the first time that call site RUNS, then keeps
 * that binding for the rest of the process. Another file in this suite — the
 * resident-handle leg in AniListHttpClientTlsTest — drives the REAL
 * sendOnceCurl() against a closed port (https://127.0.0.1:1), and PHPUnit
 * executes test files in filesystem order, so that leg can run before this
 * file's first dial. If the shadow were only required from setUp, that earlier
 * real dial would already have bound the call site to global ext-cURL and the
 * capture would silently record nothing. Requiring it when PHPUnit loads this
 * file — before any test executes — makes the shadow the bound target for the
 * whole run. Unarmed it is a transparent pass-through, so it cannot change any
 * other test's transport behavior.
 */
require_once __DIR__ . '/Support/AniListCurlOptionCapture.php';

/**
 * Executed real-cURL transport legs against a 127.0.0.1 stream-socket stand-in.
 */
final class AniListHttpClientLocalTransportTest extends TestCase
{
    /** Bearer canary: the literal that must be seen on the captured wire. */
    private const AUTH_CANARY = 'Bearer anilist-local-transport-canary';

    /** The exact JSON the stand-in's 'ok' / 'headers' / 'redirect-302' arms send. */
    private const SMALL_BODY = '{"data":{"Media":{"id":1}}}';

    /** The exact JSON the stand-in's 'multi' arm sends across many chunks. */
    private const PADDED_BODY = '{"data":{"pad":"__PAD__"}}';

    /** @var list<string> temp files this test created, removed in tearDown */
    private array $tempFiles = [];

    /** @var array{proc: resource, pipes: array<int, resource>, port: int, capture: string}|null */
    private ?array $standIn = null;

    protected function tearDown(): void
    {
        // Disarm first: a capture left armed would rewrite the option matrix of
        // any later test that dials through this namespace.
        anilistCaptureReset();

        $this->stopStandIn();

        foreach ($this->tempFiles as $path) {
            @unlink($path);
        }

        $this->tempFiles = [];
    }

    // -----------------------------------------------------------------
    // Option application — the values that reach libcurl, executed
    // -----------------------------------------------------------------

    /**
     * The full security matrix is asserted BY VALUE on the array production
     * handed to curl_setopt_array(), not by counting letters in the source.
     *
     * The dial itself runs with NOTHING overridden and is expected to be refused
     * (the stand-in's cert is self-signed and verification is on — that refusal
     * is its own leg below). The refusal is precisely why the recorded matrix is
     * trustworthy evidence that the SHIPPED posture, not a relaxed one, is what
     * reached the wire.
     */
    public function test_the_shipped_option_matrix_reaches_libcurl_by_value(): void
    {
        anilistCaptureArm();

        $h = $this->startStandIn('tls', $this->selfSignedPem('127.0.0.1', 'IP:127.0.0.1'), 'ok', 1);

        try {
            $port = $h['port'];

            $this->expectTransportThrow(fn (): array => $this->driver()->dial(
                'POST',
                'https://127.0.0.1:' . $port . '/graphql',
                ['query' => '{__typename}'],
                ['Authorization' => self::AUTH_CANARY]
            ));

            $matrices = anilistCaptureMatrix();
            $this->assertCount(1, $matrices, 'one dial applies exactly one option matrix');

            $options = $matrices[0];

            $this->assertSame('https://127.0.0.1:' . $port . '/graphql', $options[CURLOPT_URL]);
            $this->assertSame('POST', $options[CURLOPT_CUSTOMREQUEST]);
            $this->assertSame(
                ['Authorization: ' . self::AUTH_CANARY],
                $options[CURLOPT_HTTPHEADER],
                'headers must reach cURL as the list form cURL serializes verbatim'
            );

            // The stated budget, applied: MAX_WAIT_SEC is 30 s and the dial must
            // carry it on BOTH the total and the connect leg.
            $wait = $this->ceilSeconds('MAX_WAIT_SEC');
            $this->assertSame($wait, $options[CURLOPT_TIMEOUT]);
            $this->assertSame($wait, $options[CURLOPT_CONNECTTIMEOUT]);

            // TLS posture — the half anilist-019 could not see executed.
            $this->assertTrue(
                $options[CURLOPT_SSL_VERIFYPEER],
                'peer verification must reach libcurl enabled; flip it in src and this value is false'
            );
            $this->assertSame(2, $options[CURLOPT_SSL_VERIFYHOST]);

            // HTTPS-only, both directions, and no redirect following.
            $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_PROTOCOLS]);
            $this->assertSame(CURLPROTO_HTTPS, $options[CURLOPT_REDIR_PROTOCOLS]);
            $this->assertFalse($options[CURLOPT_FOLLOWLOCATION]);

            // Proxy posture (phlix-anilist-030): the empty string is the
            // explicit direct-dial instruction, not an unset option.
            $this->assertArrayHasKey(CURLOPT_PROXY, $options);
            $this->assertSame('', $options[CURLOPT_PROXY]);

            // The streaming sinks are installed as callables — this is what
            // makes the ceiling and header legs below observable at all.
            $this->assertIsCallable($options[CURLOPT_WRITEFUNCTION]);
            $this->assertIsCallable($options[CURLOPT_HEADERFUNCTION]);

            // The POST body rides the single-option leg, encoded once.
            $singletons = anilistCaptureSingletons();
            $this->assertCount(1, $singletons, 'the POST body is the one per-option handoff');
            $this->assertSame(CURLOPT_POSTFIELDS, $singletons[0]['option']);
            $this->assertSame('{"query":"{__typename}"}', $singletons[0]['value']);
        } finally {
            $this->stopStandIn();
        }
    }

    /**
     * Cross-check with the source-text pins: the values this suite read off the
     * wire are the same values {@see AniListHttpClientTlsTest} matches into
     * src/HttpClient.php. If either drifts — the matrix changes, or the regex is
     * edited to flatter it — the two stop agreeing.
     */
    public function test_the_executed_values_agree_with_the_source_text_posture_pins(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/HttpClient.php');

        if (preg_match('/CURLOPT_SSL_VERIFYPEER\s*=>\s*(true|false)/', $source, $peerMatch) !== 1) {
            $this->fail('the source-text pin this cross-check mirrors must exist');
        }

        if (preg_match('/CURLOPT_SSL_VERIFYHOST\s*=>\s*(\d)/', $source, $hostMatch) !== 1) {
            $this->fail('the peer-name pin must exist in the transport source');
        }

        anilistCaptureArm();

        $h = $this->startStandIn('tls', $this->selfSignedPem('127.0.0.1', 'IP:127.0.0.1'), 'ok', 1);

        try {
            $port = $h['port'];

            $this->driver()->dial('GET', 'https://127.0.0.1:' . $port . '/graphql', [], []);
            $this->fail('the shipped posture must refuse a self-signed peer');
        } catch (AniListApiException) {
            $options = anilistCaptureMatrix()[0] ?? [];

            $this->assertSame($peerMatch[1] === 'true', $options[CURLOPT_SSL_VERIFYPEER] ?? null);
            $this->assertSame((int) $hostMatch[1], $options[CURLOPT_SSL_VERIFYHOST] ?? null);
        } finally {
            $this->stopStandIn();
        }
    }

    // -----------------------------------------------------------------
    // The posture is operative, not decorative
    // -----------------------------------------------------------------

    /**
     * VERIFYPEER reaches the wire ENABLED, so the self-signed local peer is
     * refused and no HTTP request bytes arrive at all. The control half then
     * relaxes that one option and the same stand-in answers 200 — without it,
     * the refusal would only prove the fixture is broken.
     */
    public function test_verification_on_refuses_the_self_signed_peer_and_the_control_completes(): void
    {
        $pem = $this->selfSignedPem('127.0.0.1', 'IP:127.0.0.1');

        // Arm 1: the shipped posture.
        anilistCaptureArm();
        $h = $this->startStandIn('tls', $pem, 'ok', 1);

        try {
            $port = $h['port'];

            $exception = $this->expectTransportThrow(fn (): array => $this->driver()->dial(
                'POST',
                'https://127.0.0.1:' . $port . '/graphql',
                ['query' => '{__typename}'],
                ['Authorization' => self::AUTH_CANARY]
            ));

            $this->assertStringContainsString(
                'SSL certificate problem',
                $exception->getMessage(),
                'the refusal must be the trust failure, not a socket accident: ' . $exception->getMessage()
            );
            $this->assertTrue(
                $this->firstMatrix()[CURLOPT_SSL_VERIFYPEER] === true,
                'and it must have been refused WITH peer verification enabled'
            );
        } finally {
            $this->stopStandIn();
        }

        $this->assertFileDoesNotExist(
            $h['capture'],
            'a refused handshake never becomes an HTTP request: the stand-in captured no bytes'
        );

        // Arm 2: the control — same fixture, verification relaxed.
        anilistCaptureReset();
        anilistCaptureArm();
        anilistCaptureRelaxTls();

        $h = $this->startStandIn('tls', $pem, 'ok', 1);

        try {
            $port = $h['port'];

            $result = $this->driver()->dial(
                'POST',
                'https://127.0.0.1:' . $port . '/graphql',
                ['query' => '{__typename}'],
                ['Authorization' => self::AUTH_CANARY]
            );

            $this->assertSame(200, $result['status']);
            $this->assertSame(self::SMALL_BODY, $result['body']);
            $this->assertTrue(
                $this->firstMatrix()[CURLOPT_SSL_VERIFYPEER] === true,
                "the control relaxed the APPLIED option only — the record stays production's own"
            );
        } finally {
            $this->stopStandIn();
        }
    }

    /**
     * CURLOPT_SSL_VERIFYHOST=2 is operative on its own: with trust relaxed (so
     * the chain cannot be the fault) a cert whose subjectAltName names a
     * DIFFERENT host is refused, while the SAN that matches the dial target
     * completes. This is the peer-name half of the posture, previously pinned
     * only as the literal `=> 2` inside a regex.
     */
    public function test_the_peer_name_check_refuses_a_mismatched_san_and_accepts_the_matching_one(): void
    {
        anilistCaptureArm();
        anilistCaptureSetVerifyPeer(false);
        anilistCaptureSetVerifyHost(2);

        $mismatched = $this->selfSignedPem('graphql.anilist.co', 'DNS:graphql.anilist.co');
        $h = $this->startStandIn('tls', $mismatched, 'ok', 1);

        try {
            $port = $h['port'];

            $exception = $this->expectTransportThrow(fn (): array => $this->driver()->dial(
                'GET',
                'https://127.0.0.1:' . $port . '/graphql',
                [],
                []
            ));

            $this->assertStringContainsString('no alternative certificate subject name', $exception->getMessage());
            $this->assertStringContainsString("target host name '127.0.0.1'", $exception->getMessage());
        } finally {
            $this->stopStandIn();
        }

        anilistCaptureReset();
        anilistCaptureArm();
        anilistCaptureSetVerifyPeer(false);
        anilistCaptureSetVerifyHost(2);

        $matching = $this->selfSignedPem('127.0.0.1', 'IP:127.0.0.1');
        $h = $this->startStandIn('tls', $matching, 'ok', 1);

        try {
            $port = $h['port'];

            $this->assertSame(
                200,
                $this->driver()->dial('GET', 'https://127.0.0.1:' . $port . '/graphql', [], [])['status'],
                'the same settings complete once the name matches, so the refusal was the name'
            );
        } finally {
            $this->stopStandIn();
        }
    }

    /**
     * The HTTPS-only pin is operative: a plaintext URL dies in libcurl before
     * the stand-in sees a connection, and the recorded protocol mask is
     * CURLPROTO_HTTPS alone. Nothing is relaxed for this leg — the pin blocking
     * the loopback test server is exactly what is being proven.
     */
    public function test_a_plaintext_url_is_refused_before_any_byte_leaves(): void
    {
        anilistCaptureArm();

        $h = $this->startStandIn('plain', '-', 'ok', 1);

        try {
            $port = $h['port'];

            $exception = $this->expectTransportThrow(fn (): array => $this->driver()->dial(
                'POST',
                'http://127.0.0.1:' . $port . '/graphql',
                ['query' => '{__typename}'],
                ['Authorization' => self::AUTH_CANARY]
            ));

            $this->assertStringContainsString('Protocol "http" not supported', $exception->getMessage());
            $this->assertSame(CURLPROTO_HTTPS, $this->firstMatrix()[CURLOPT_PROTOCOLS]);
            $this->assertCount(
                0,
                anilistCaptureSinkCalls(),
                'the dial died in the protocol gate: no body delivery was ever attempted'
            );
        } finally {
            $this->stopStandIn();
        }

        $this->assertFileDoesNotExist($h['capture'], 'the bearer token never reached a plaintext socket');
    }

    /**
     * The options are not merely recorded — they are the bytes that arrive. The
     * control posture completes the round trip and the stand-in's own capture
     * carries the bearer header, the encoded body and the Host line.
     */
    public function test_the_recorded_options_are_the_bytes_that_reach_the_wire(): void
    {
        anilistCaptureArm();
        anilistCaptureRelaxTls();

        $pem = $this->selfSignedPem('127.0.0.1', 'IP:127.0.0.1');
        $h = $this->startStandIn('tls', $pem, 'ok', 1);

        try {
            $port = $h['port'];

            $this->driver()->dial(
                'POST',
                'https://127.0.0.1:' . $port . '/graphql',
                ['query' => '{__typename}'],
                ['Authorization' => self::AUTH_CANARY]
            );

            $wire = $this->finishStandIn(1);

            $this->assertStringContainsString('POST /graphql HTTP/1.1', $wire);
            $this->assertStringContainsString('Authorization: ' . self::AUTH_CANARY, $wire);
            $this->assertStringContainsString('Host: 127.0.0.1:' . $port, $wire);
            $this->assertStringContainsString('{"query":"{__typename}"}', $wire);
        } finally {
            $this->stopStandIn();
        }
    }

    // -----------------------------------------------------------------
    // WRITEFUNCTION: sink growth and overflow-abort ordering
    // -----------------------------------------------------------------

    /**
     * A body far above libcurl's per-callback ceiling is delivered to the
     * production sink repeatedly and reassembled byte-for-byte: every chunk is
     * accepted in full (the sink returns its own length), the accepted counts sum
     * to the body, and the transport hands back exactly what was sent.
     */
    public function test_the_write_sink_grows_the_body_across_every_delivery_chunk(): void
    {
        anilistCaptureArm();
        anilistCaptureRelaxProtocols();
        anilistCaptureProbeSink();

        $h = $this->startStandIn('plain', '-', 'multi', 1);

        try {
            $port = $h['port'];

            $result = $this->driver()->dial(
                'POST',
                'http://127.0.0.1:' . $port . '/graphql',
                ['query' => '{__typename}'],
                ['Authorization' => self::AUTH_CANARY]
            );

            $this->assertSame(200, $result['status']);
            $this->assertSame($this->paddedBody(), $result['body'], 'streamed reassembly must be byte-exact');

            $calls = anilistCaptureSinkCalls();
            $this->assertGreaterThan(1, count($calls), 'a 60 KB body must not arrive in one callback');

            $sum = 0;

            foreach ($calls as $call) {
                $this->assertGreaterThan(0, $call['bytes']);
                $this->assertSame(
                    $call['bytes'],
                    $call['accepted'],
                    'the sink accepts every chunk below the ceiling in full'
                );
                $sum += $call['accepted'];
            }

            $this->assertSame(strlen($result['body']), $sum, 'sink growth must account for the whole body');
        } finally {
            $this->stopStandIn();
        }
    }

    /**
     * The ceiling is enforced STREAMING, and the ordering is the pinned one: the
     * overflow test runs BEFORE the append, so the breaching chunk is refused
     * (the sink returns 0, libcurl's abort signal) and the buffered bytes never
     * exceed the cap by even one chunk. Invert the order in src — append, then
     * check — and the accepted total here goes over the ceiling; stop returning
     * 0 and the last chunk is accepted like any other.
     */
    public function test_the_write_sink_aborts_at_the_chunk_that_breaches_the_ceiling(): void
    {
        $ceiling = $this->byteConstant('MAX_RESPONSE_BYTES');

        anilistCaptureArm();
        anilistCaptureRelaxProtocols();
        anilistCaptureProbeSink();

        $h = $this->startStandIn('plain', '-', 'oversize', 1);

        try {
            $port = $h['port'];

            try {
                $this->driver()->dial(
                    'POST',
                    'http://127.0.0.1:' . $port . '/graphql',
                    ['query' => '{__typename}'],
                    ['Authorization' => self::AUTH_CANARY]
                );
                $this->fail('an oversized streamed body must be refused by the sink, not buffered');
            } catch (AniListApiException $exception) {
                // The size law speaks, not the generic write-error the cURL layer
                // records when a sink aborts the transfer.
                $this->assertSame(
                    'AniList response body exceeded the '
                    . intdiv($ceiling, 1024 * 1024) . ' MiB response ceiling',
                    $exception->getMessage()
                );
                $this->assertNull($exception->httpStatus());
            }

            $calls = anilistCaptureSinkCalls();
            $this->assertGreaterThan(1, count($calls), 'the abort must land mid-stream, not on the first chunk');

            $last = $calls[count($calls) - 1];
            $this->assertSame(0, $last['accepted'], 'the breaching chunk is the one the sink refuses');

            $acceptedBefore = 0;

            foreach (array_slice($calls, 0, -1) as $call) {
                $acceptedBefore += $call['accepted'];
            }

            $this->assertLessThanOrEqual(
                $ceiling,
                $acceptedBefore,
                'check-before-append: the buffered bytes never breach the ceiling'
            );
            $this->assertGreaterThan(
                $ceiling - $last['bytes'],
                $acceptedBefore,
                'and the abort landed AT the breach, not after a shortfall'
            );
        } finally {
            $this->stopStandIn();
        }
    }

    // -----------------------------------------------------------------
    // HEADERFUNCTION: status and Retry-After normalization
    // -----------------------------------------------------------------

    /**
     * The header sink normalizes what libcurl hands it line by line: an
     * informational 1xx ahead of the real status must not win, and the
     * Retry-After capture must be case-insensitive AND last-wins. The stand-in
     * spells the header twice on purpose — `retry-after: 30` first,
     * `Retry-AFTER: 7` last — so the reported value can only be 7 if the capture
     * matches the mixed-case line (a case-sensitive pattern finds nothing) and
     * re-runs per line (first-wins would report 30).
     */
    public function test_the_header_sink_keeps_the_final_status_and_the_last_retry_after(): void
    {
        anilistCaptureArm();
        anilistCaptureRelaxProtocols();

        $h = $this->startStandIn('plain', '-', 'headers', 1);

        try {
            $port = $h['port'];

            $result = $this->driver()->dial(
                'POST',
                'http://127.0.0.1:' . $port . '/graphql',
                ['query' => '{__typename}'],
                ['Authorization' => self::AUTH_CANARY]
            );

            $this->assertSame(429, $result['status'], 'the 100 Continue line must not be the reported status');
            $this->assertSame(
                '7',
                $result['retry_after'],
                'the answer must come from the mixed-case line, and must be the last one seen'
            );
            $this->assertSame(self::SMALL_BODY, $result['body']);
        } finally {
            $this->stopStandIn();
        }
    }

    /**
     * FOLLOWLOCATION=false is operative: a 302 whose Location points at a dead
     * port is reported as answered, with its body intact, and the stand-in served
     * exactly ONE request — the redirect target was never dialed, so the bearer
     * token cannot ride it (the trakt TRK-2 law).
     */
    public function test_a_redirect_is_reported_and_never_followed(): void
    {
        anilistCaptureArm();
        anilistCaptureRelaxProtocols();

        $h = $this->startStandIn('plain', '-', 'redirect-302', 1);

        try {
            $port = $h['port'];

            $result = $this->driver()->dial(
                'POST',
                'http://127.0.0.1:' . $port . '/graphql',
                ['query' => '{__typename}'],
                ['Authorization' => self::AUTH_CANARY]
            );

            $this->assertSame(302, $result['status']);
            $this->assertSame(self::SMALL_BODY, $result['body']);
            $this->assertFalse($this->firstMatrix()[CURLOPT_FOLLOWLOCATION]);

            $wire = $this->finishStandIn(1);

            $this->assertStringContainsString('=== REQUEST 1 ===', $wire);
            $this->assertStringNotContainsString(
                '=== REQUEST 2 ===',
                $wire,
                'exactly one request reached the stand-in; the Location target was never dialed'
            );
        } finally {
            $this->stopStandIn();
        }
    }

    // -----------------------------------------------------------------
    // Transport-error throw shape
    // -----------------------------------------------------------------

    /**
     * A connection that answers nothing raises the typed transport error: the
     * cURL-prefixed message, NO HTTP status attached (a transport failure
     * answered with no status at all), and never a not-found classification.
     */
    public function test_a_silent_peer_raises_the_typed_transport_error_shape(): void
    {
        anilistCaptureArm();
        anilistCaptureRelaxProtocols();

        $h = $this->startStandIn('plain', '-', 'garbage', 1);

        try {
            $port = $h['port'];

            $exception = $this->expectTransportThrow(fn (): array => $this->driver()->dial(
                'POST',
                'http://127.0.0.1:' . $port . '/graphql',
                ['query' => '{__typename}'],
                ['Authorization' => self::AUTH_CANARY]
            ));

            $this->assertStringStartsWith('AniList HTTP transport error (cURL): ', $exception->getMessage());
            $this->assertNull($exception->httpStatus(), 'no status was ever answered');
            $this->assertFalse($exception->isNotFound(), 'a transport failure must never classify as not-found');

            // The request went out before the peer fell silent — the capture
            // proves the failure is on the response leg, not the dispatch leg.
            $this->assertStringContainsString('POST /graphql HTTP/1.1', $this->finishStandIn(1));
        } finally {
            $this->stopStandIn();
        }
    }

    // -----------------------------------------------------------------
    // Harness
    // -----------------------------------------------------------------

    /**
     * A driver that keeps the REAL sendOnceCurl and pins the regime to the
     * blocking transport — the shipped default, and the only way to reach the
     * cURL body without a live coroutine. The named double exposes the public
     * dial() seam; sendOnce() itself stays protected, exactly as shipped.
     */
    private function driver(): AniListLocalTransportDriver
    {
        return new AniListLocalTransportDriver();
    }

    /**
     * The one matrix recorded by the dial this leg just ran.
     *
     * Every caller has already driven sendOnceCurl() to a verdict (returned or
     * thrown), so the capture holds exactly one matrix; the assertion is the
     * honest shape, not a fallback that could mask a dial that never reached
     * the option handoff.
     *
     * @return array<int, mixed>
     */
    private function firstMatrix(): array
    {
        $matrices = anilistCaptureMatrix();
        $this->assertNotEmpty($matrices, 'the dial must have handed its matrix to the capture');
        $this->assertCount(1, $matrices, 'one dial applies exactly one option matrix');

        return $matrices[0];
    }

    /**
     * Run a dial that must fail as the typed transport error, and hand it back.
     *
     * @param \Closure(): array{status: int, body: string, retry_after: string|null} $dial
     */
    private function expectTransportThrow(\Closure $dial): AniListApiException
    {
        try {
            $dial();
        } catch (AniListApiException $exception) {
            return $exception;
        }

        $this->fail('the dial must raise the typed AniListApiException');
    }

    /**
     * A duration constant of the transport, read as the int the matrix carries.
     */
    private function ceilSeconds(string $name): int
    {
        $value = (new \ReflectionClass(HttpClient::class))->getConstant($name);
        $this->assertIsFloat($value, $name . ' must stay a float budget on the transport');

        return (int) ceil($value);
    }

    /**
     * A byte-count constant of the transport.
     */
    private function byteConstant(string $name): int
    {
        $value = (new \ReflectionClass(HttpClient::class))->getConstant($name);
        $this->assertIsInt($value, $name . ' must stay an int ceiling on the transport');

        return $value;
    }

    /**
     * The 'multi' arm's body, spelled here so the reassembly pin is exact.
     */
    private function paddedBody(): string
    {
        return str_replace('__PAD__', str_repeat('x', 60000), self::PADDED_BODY);
    }

    /**
     * Mint a throwaway self-signed server cert (PEM carrying its private key).
     */
    private function selfSignedPem(string $commonName, string $subjectAltName): string
    {
        if (function_exists('openssl_pkey_new') === false) {
            $this->markTestSkipped('ext-openssl is required to mint the local transport cert');
        }

        $configPath = $this->tempPath('cnf');
        file_put_contents(
            $configPath,
            "[req]\ndistinguished_name = dn\nreq_extensions = v3\nprompt = no\n"
            . "[dn]\nCN = $commonName\n"
            . "[v3]\nsubjectAltName = $subjectAltName\nbasicConstraints = CA:FALSE\n"
            . "keyUsage = digitalSignature,keyEncipherment\nextendedKeyUsage = serverAuth\n"
        );

        $key = openssl_pkey_new(['private_key_bits' => 2048]);

        if (!$key instanceof \OpenSSLAsymmetricKey) {
            throw new \RuntimeException('could not mint a throwaway key: ' . (string) openssl_error_string());
        }

        $csr = openssl_csr_new(
            ['commonName' => $commonName],
            $key,
            ['config' => $configPath, 'req_extensions' => 'v3', 'digest_alg' => 'sha256']
        );

        if (!$csr instanceof \OpenSSLCertificateSigningRequest) {
            throw new \RuntimeException('could not mint a throwaway CSR for ' . $commonName);
        }

        $cert = openssl_csr_sign($csr, null, $key, 2, [
            'config' => $configPath,
            'x509_extensions' => 'v3',
            'digest_alg' => 'sha256',
        ]);

        if (!$cert instanceof \OpenSSLCertificate) {
            throw new \RuntimeException('could not self-sign the throwaway cert for ' . $commonName);
        }

        openssl_x509_export($cert, $certPem);
        openssl_pkey_export($key, $keyPem, null, ['config' => $configPath]);

        $pemPath = $this->tempPath('pem');
        file_put_contents($pemPath, (string) $certPem . (string) $keyPem);

        return $pemPath;
    }

    private function tempPath(string $suffix): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'anilist-' . $suffix);
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * Boot the one-shot stand-in and read the port it bound.
     *
     * @return array{proc: resource, pipes: array<int, resource>, port: int, capture: string}
     */
    private function startStandIn(string $scheme, string $pem, string $mode, int $requests): array
    {
        $capture = $this->tempPath('cap');
        @unlink($capture);

        /** @var array<int, resource> $pipes */
        $pipes = [];
        $proc = proc_open(
            [
                PHP_BINARY,
                __DIR__ . '/Support/AniListLocalTransportServer.php',
                $scheme,
                $pem,
                $mode,
                (string) $requests,
                $capture,
            ],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );

        if (!is_resource($proc)) {
            throw new \RuntimeException('the local transport stand-in could not be started');
        }

        $this->standIn = ['proc' => $proc, 'pipes' => $pipes, 'port' => 0, 'capture' => $capture];

        $first = $this->readStandInLine(15.0);

        if (preg_match('/^PORT (\d+)$/', $first, $matches) !== 1) {
            $diagnostic = (string) stream_get_contents($pipes[2]);
            $this->stopStandIn();

            throw new \RuntimeException(
                'stand-in announced no port; got ' . var_export($first, true) . ' ' . $diagnostic
            );
        }

        $this->standIn['port'] = (int) $matches[1];

        return $this->standIn;
    }

    /**
     * Wait for the stand-in's DONE markers and return everything it captured.
     *
     * The dial returns once libcurl is done with the socket, but the server
     * writes its capture on its own schedule: reading the file without waiting
     * for DONE would race the capture to nothing.
     */
    private function finishStandIn(int $requests): string
    {
        if ($this->standIn === null) {
            throw new \RuntimeException('finishStandIn() called with no stand-in running');
        }

        for ($index = 1; $index <= $requests; $index++) {
            $line = $this->readStandInLine(20.0);

            $this->assertSame(
                'DONE ' . $index,
                $line,
                'the stand-in must confirm request ' . $index . ' before its capture is read'
            );
        }

        $captured = @file_get_contents($this->standIn['capture']);
        $this->assertIsString($captured, 'the stand-in wrote no capture file');

        return $captured;
    }

    /**
     * One stdout line from the stand-in, bounded: a hung fixture must fail the
     * leg, never the run.
     */
    private function readStandInLine(float $timeoutSec): string
    {
        if ($this->standIn === null) {
            throw new \RuntimeException('readStandInLine() called with no stand-in running');
        }

        $pipe = $this->standIn['pipes'][1];
        $deadline = microtime(true) + $timeoutSec;

        while (microtime(true) < $deadline) {
            $read = [$pipe];
            $write = null;
            $except = null;

            $ready = @stream_select($read, $write, $except, 1);

            if (is_int($ready) === false || $ready < 1) {
                continue;
            }

            $line = fgets($pipe);

            if (is_string($line) === true) {
                return rtrim($line, "\r\n");
            }

            break;
        }

        return '';
    }

    private function stopStandIn(): void
    {
        if ($this->standIn === null) {
            return;
        }

        foreach ($this->standIn['pipes'] as $pipe) {
            if (is_resource($pipe) === true) {
                @fclose($pipe);
            }
        }

        @proc_terminate($this->standIn['proc']);
        @proc_close($this->standIn['proc']);

        $this->standIn = null;
    }
}

/**
 * Public seam over the REAL transport for this suite only.
 *
 * The regime probe is pinned to the blocking answer — the shipped default, and
 * the only route to sendOnceCurl() without a live coroutine — while sendOnce(),
 * sendOnceCurl(), the sinks and the option matrix stay exactly as production
 * wrote them. Nothing in the class body below is a stand-in for the behavior
 * under test; dial() only opens the protected entry point.
 */
final class AniListLocalTransportDriver extends HttpClient
{
    protected function coroutineRuntimeAvailable(): bool
    {
        return false;
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     *
     * @return array{status: int, body: string, retry_after: string|null}
     */
    public function dial(string $method, string $url, array $data, array $headers): array
    {
        return $this->sendOnce($method, $url, $data, $headers);
    }
}
