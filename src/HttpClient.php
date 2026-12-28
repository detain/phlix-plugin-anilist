<?php

/**
 * AniList HTTP Client.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Plugins\Metadata\AniList;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * HTTP client for the AniList GraphQL API with a host-law transport choice.
 *
 * Transport law (phlix-anilist-001, mirroring the trakt sibling and the host
 * contract phlix-server/src/Common/Http/EventLoopTls.php): BLOCKING cURL is
 * the default transport. The cooperative {@see \Workerman\Http\Client} path
 * is valid only inside a live Swoole coroutine whose runtime hooks make the
 * 1ms tick yield (phlix-anilist-023), and never for https under Workerman's
 * Swoole event loop — there Swoole\Event epolls the raw socket fd while
 * OpenSSL buffers the TLS records, async reads never see bytes, and every
 * request false-times out. The host registers a bounded blocking cURL stall
 * as the required exception in that regime. Everywhere else — unit tests,
 * CLI, timer callbacks owning the worker thread — a synchronous round-trip
 * is both safe and required: there is nothing to yield to, so a spinning
 * async wait could only ever false-timeout (trakt PG-125 law).
 *
 * TLS posture on BOTH transports: the host-provided workerman/http-client
 * pool defaults to certificate verification OFF, so async requests carry the
 * strict context built by {@see self::strictTlsContext()} — verification,
 * peer-name check, no self-signed acceptance, explicit SNI anchored to the
 * request host. The cURL transport pins the same law (CURLOPT_SSL_VERIFYPEER,
 * VERIFYHOST=2, HTTPS-only protocols) and never follows redirects. The bearer
 * token in the Authorization header makes an unverified channel a token-theft
 * + metadata-injection vector; there is deliberately no opt-out.
 *
 * AniList rate-limits at roughly 90 requests/minute and answers a breach with
 * HTTP 429. {@see request()} retries 429 transparently ONLY where the retry's
 * waits actually yield — inside a live coroutine runtime — and the yielding
 * bound is pure arithmetic: at most {@see self::MAX_RETRIES} retries, every
 * obeyed delay clamped into [{@see self::MIN_RETRY_AFTER_SEC},
 * {@see self::MAX_BACKOFF_SEC}] seconds, so worst-case in-request backoff is
 * 3 x 60 = 180 s of cooperative (yielded, never blocking) wait. A
 * server-supplied delay above {@see self::MAX_BACKOFF_SEC} — in either
 * RFC 7231 form, delta-seconds or an HTTP-date resolved against now before
 * the comparison — is neither obeyed
 * nor silently fast-laddered — the attempt is abandoned with the typed 429
 * error (phlix-anilist-031): AniList's own limit windows are short, so a
 * longer ask is a misconfiguration or a hostile header, and re-dialing two
 * seconds after a server that asked for an hour is a lie to the rate
 * limiter (M-ANILIST-09's ceiling stands; its old ladder fallback did not).
 * A delay below {@see self::MIN_RETRY_AFTER_SEC} is raised to that floor
 * instead of obeyed: a 429 that asks for a zero-delay retry must never
 * produce one. Each retry dial re-claims a slot from the plugin's shared
 * request budget through the {@see self::$budgetReclaim} seam before it
 * reaches the wire (phlix-anilist-032), so a 429 storm cannot spend past
 * the account's composed ~90 req/min; a ledger that asks for a wait at that
 * instant hands the item back through the same typed 429 rather than
 * burning the pause inside the request.
 * Outside a coroutine runtime the same waits are blocking usleeps on the
 * thread that owns the worker, so there request() takes no in-transport 429
 * retry at all: the first 429 raises the typed exception with ZERO backoff
 * occupancy and the caller's own ladder re-dispatches the item on its next
 * tick (the plugin's bounded drain requeue, phlix-anilist-011) — the
 * occupancy half of the phlix-anilist-008 law.
 *
 * @package Phlix\Plugins\Metadata\AniList
 */
class HttpClient implements HttpClientInterface
{
    /**
     * Identifying User-Agent carried by EVERY outbound AniList request.
     *
     * AniList's API guidance asks clients to identify themselves, and the
     * plugin family convention is the trakt sibling's shape (phlix-plugin-trakt
     * src/HttpClient.php: 'phlix/<service> (+https://github.com/detain/<repo>)').
     * It is injected by {@see self::request()} — the single choke point every
     * get()/post() passes through — so no call path can dispatch without it;
     * an explicit caller-supplied header still wins, mirroring the sibling's
     * merge order (phlix-anilist-025).
     */
    private const USER_AGENT = 'phlix/anilist (+https://github.com/detain/phlix-plugin-anilist)';

    /** Maximum cooperative wait for a single request, in seconds. */
    private const MAX_WAIT_SEC = 30.0;

    /** Cooperative tick interval, in seconds (0.001 = 1 ms). */
    private const TICK_SEC = 0.001;

    /**
     * Ceiling (seconds) for the adaptive wait-tick interval.
     *
     * The cooperative wait no longer polls at a fixed 1 ms: each tick sleeps
     * twice as long as the previous one, up to this cap (phlix-anilist-036).
     * A fixed 1 ms poll burns CPU on hosts where the pump cannot advance
     * between wakeups; the ramp pays logarithmically fewer wakeups on a slow
     * resolve and costs at most one cap of extra latency on a completion
     * that lands mid-tick — noise against the MAX_WAIT_SEC budget the loop
     * already enforces against monotonic time.
     */
    private const TICK_MAX_SEC = 0.05;

    /**
     * Maximum automatic retries on an HTTP 429 response.
     *
     * Applies only in a yielding runtime: outside one, request() takes no
     * in-transport 429 retry at all (phlix-anilist-008 occupancy law). The
     * worst-case in-request backoff is MAX_RETRIES x MAX_BACKOFF_SEC = 180 s
     * of cooperative wait — the bound the class docblock states and
     * AniListHttpClientBackoffTest pins arithmetically.
     */
    private const MAX_RETRIES = 3;

    /** Base backoff (seconds) when the server sends no usable Retry-After. */
    private const DEFAULT_BACKOFF_SEC = 2.0;

    /**
     * Floor (seconds) for an obeyed Retry-After delay.
     *
     * A 429 carrying `Retry-After: 0` (or a sub-second fraction) contradicts
     * itself: the endpoint declares itself rate-limited and asks for an
     * immediate re-ask in one header. Obeying it turns the retry loop into a
     * zero-delay hammer — MAX_RETRIES burns through within microseconds while
     * the limit window drains not at all, and a broken proxy or a hostile
     * server can steer the resident worker into exactly that pattern. Every
     * obeyed delay is therefore clamped up to this floor; malformed values
     * (negative, non-finite) take the ladder as before, and a value above
     * {@see self::MAX_BACKOFF_SEC} abandons the attempt outright.
     */
    private const MIN_RETRY_AFTER_SEC = 1.0;

    /**
     * Ceiling (seconds) for a server-supplied Retry-After delay.
     *
     * AniList's rate-limit windows are seconds-to-minutes short, so a longer
     * value is a misconfigured proxy or an adversarial header. Obeying it
     * would park the resident cooperative worker for its full duration — and
     * quietly re-dialing a few seconds later, which is what the old ladder
     * fallback did, lies to the rate limiter just as hard (phlix-anilist-031,
     * the no-silent-fast-ladder half of M-ANILIST-09). Past the ceiling the
     * header is neither obeyed nor laddered: {@see retryAfterSeconds()}
     * answers null and {@see request()} abandons the attempt with the typed
     * 429 error, so the caller's own throttled ladder re-dispatches the item
     * long after the window the server named has closed.
     */
    private const MAX_BACKOFF_SEC = 60.0;

    /**
     * Ceiling (bytes) for a buffered success-path response body.
     *
     * The error path deliberately worries about flood-capable payloads and
     * bounds its excerpt (safeErrorBodySnippet); the success path buffered
     * and json_decode()d whatever arrived with no ceiling at all. A hostile
     * or compromised upstream answering 200 with a gigabyte JSON inflates
     * the resident worker through both the decoder (decode multiplies
     * memory several-fold) and the retained copy. Strict TLS to a fixed
     * endpoint keeps this defense-in-depth. Both transports now enforce the
     * ceiling while streaming: the cURL WRITEFUNCTION sink refuses the
     * delivery chunk that breaches it, and the async path counts the
     * vendor's per-chunk `progress` event and aborts the transfer at the
     * same point (phlix-anilist-040, closing finding anilist-029); the
     * buffered check in request() stays the final backstop. What the
     * ceiling guarantees is that no response above it is ever decoded,
     * duplicated into handler state, or kept alive in a resident worker.
     * The honest slack is one delivery chunk: the abort lands at the chunk
     * that breaches the cap, and on a chunked-encoding upstream the
     * vendor's own parse accumulator can hold one declared HTTP chunk
     * before the first progress event fires.
     */
    private const MAX_RESPONSE_BYTES = 8 * 1024 * 1024;

    /**
     * Ceiling (characters) for the remote error-body excerpt carried in an
     * exception message (see {@see self::safeErrorBodySnippet()}).
     */
    private const MAX_ERROR_BODY_SNIPPET = 500;

    /**
     * Ceiling (bytes) of a remote error body that the scrub in
     * {@see self::safeErrorBodySnippet()} is allowed to scan (ANL-6).
     *
     * The excerpt was capped only AFTER the control-char regex, the
     * whitespace collapse and mb_strlen() had each walked the WHOLE body —
     * and the >= 400 throw in {@see request()} precedes the
     * {@see self::MAX_RESPONSE_BYTES} check, so a hostile 4xx/5xx body of
     * any size was scanned several times over (plus a full-size copy) just
     * to keep its first 500 characters. The body is now cut to this many
     * bytes first. Four bytes per character is the UTF-8 worst case, so a
     * clean body still yields the full 500-character excerpt; the slack
     * absorbs a little collapsed whitespace/control noise.
     */
    private const MAX_ERROR_BODY_SCAN_BYTES = self::MAX_ERROR_BODY_SNIPPET * 4 + 16;

    private readonly LoggerInterface $logger;

    /**
     * Shared-budget re-claim seam consulted before each retry dial.
     *
     * A 429 retry is a fresh dial of a rate-limited endpoint, and the
     * plugin's per-account budget ledger (AniListPlugin::claimBudgetSlot(),
     * phlix-anilist-011) is what keeps the whole pool of chains and workers
     * inside AniList's published allowance. The old transport retried inside
     * the request without ever asking that ledger, so a 429 storm spent up to
     * MAX_RETRIES uncounted dials per call on top of the claimed one
     * (phlix-anilist-032). The seam is a `callable(): float` supplied by the
     * plugin that answers how long THIS dial must wait for its slot; null
     * means no ledger is wired (a bare client, or a unit test) and the retry
     * proceeds as the transport alone decides.
     *
     * @var \Closure|null
     */
    private readonly ?\Closure $budgetReclaim;

    /**
     * Vendor clients memoized per remote host.
     *
     * Fresh-constructing \Workerman\Http\Client inside sendOnce() built a new
     * connection pool — and paid a fresh TLS handshake — per request,
     * including per 429 retry. One instance per host amortizes the vendor's
     * own connection pooling across the client's lifetime. The construction
     * stays at the single site with the inline strict-context shape pinned by
     * {@see \Phlix\Tests\Unit\Plugins\Metadata\AniList\AniListHttpClientTlsTest}.
     *
     * @var array<string, \Workerman\Http\Client>
     */
    private array $vendorClients = [];

    /**
     * cURL handle retained for the client's whole life (phlix-anilist-037).
     *
     * libcurl keeps its live connection, TLS session IDs and DNS answers ON
     * THE HANDLE, so a handle created per dial pays a full handshake per
     * dial — a 100-page walk costs 100 handshakes and churns the same number
     * of upstream connections. One resident handle amortizes that to one.
     *
     * The handle is checked out per dial through
     * {@see self::$curlHandleBusy} and put back to libcurl defaults by
     * {@see self::resetCurlHandle()} before every dial re-applies its option
     * matrix, so reuse never inherits the previous request's posture while
     * the connection cache — the whole point of keeping the handle — does
     * survive the reset (curl_easy_reset(3) leaves live connections, the
     * session ID cache, the DNS cache and the cookies alone).
     *
     * @var \CurlHandle|null
     */
    private ?\CurlHandle $curlHandle = null;

    /**
     * Latch: the resident handle is checked out by an in-flight dial.
     *
     * swoole-hooked curl_exec yields inside the call, so two coroutines can
     * be mid-dial on ONE HttpClient at the same instant — the same reason the
     * response sink in {@see self::sendOnceCurl()} is per-call state and
     * never a property. A dial that finds the handle busy runs on its own
     * throwaway handle instead of sharing: one handle carries one option
     * matrix, so two interleaved dials on it would send one caller's bearer
     * token and POST body on another caller's request.
     *
     * @var bool
     */
    private bool $curlHandleBusy = false;

    /**
     * Current wait-tick interval, in seconds (see {@see self::tick()}).
     *
     * Ramps geometrically from TICK_SEC to TICK_MAX_SEC across one
     * cooperative wait and is reset when the next wait opens
     * (phlix-anilist-036), so a slow resolve never leaves the next request
     * starting from the previous one's backoff state.
     */
    private float $tickIntervalSec = self::TICK_SEC;

    /**
     * @param LoggerInterface|null $logger Optional PSR-3 logger
     * @param \Closure|null $budgetReclaim `callable(): float` shared-budget
     *        re-claim consulted before each retry dial (phlix-anilist-032);
     *        it answers the seconds this caller must wait for its slot, or
     *        0.0 to dial now. Null runs without a ledger.
     */
    public function __construct(?LoggerInterface $logger = null, ?\Closure $budgetReclaim = null)
    {
        $this->logger = $logger ?? new NullLogger();
        $this->budgetReclaim = $budgetReclaim;
    }

    /**
     * Release the resident cURL handle on the way out (phlix-anilist-037).
     *
     * Reuse means the handle outlives any single request, so its lifetime now
     * needs an owner: the client releases it once, at destruction, instead of
     * leaking a live handle (and with it its cached connection, session IDs
     * and DNS answers) for the rest of the resident worker's life. A
     * CurlHandle is an object since PHP 8.0 and frees itself when the last
     * reference goes, so dropping the property IS the close — the curl_close
     * function is
     * a deprecated no-op (8.5). Nulling the property keeps a destructor that
     * runs during shutdown — or one driven twice by a test — from ever
     * handing the same handle back to the transport; the next dial simply
     * builds a fresh one.
     */
    public function __destruct()
    {
        $this->curlHandle = null;

        $this->curlHandleBusy = false;
    }

    /**
     * {@inheritdoc}
     */
    public function post(string $url, array $data, array $headers = []): array
    {
        return $this->request('POST', $url, $data, $headers);
    }

    /**
     * {@inheritdoc}
     */
    public function get(string $url, array $params = [], array $headers = []): array
    {
        if ($params !== []) {
            $url .= '?' . http_build_query($params);
        }

        return $this->request('GET', $url, [], $headers);
    }

    /**
     * Execute an HTTP request with 429 backoff/retry bounded by the regime.
     *
     * Inside a yielding (live-coroutine) runtime the retries are transparent:
     * at most {@see self::MAX_RETRIES} of them, each wait resolved by
     * {@see self::retryAfterSeconds()} into
     * {@see self::MIN_RETRY_AFTER_SEC}..{@see self::MAX_BACKOFF_SEC} — a
     * header above the ceiling abandons the attempt with the typed 429
     * instead of being shortened (phlix-anilist-031) — so the worst-case
     * in-request occupancy is MAX_RETRIES x MAX_BACKOFF_SEC = 180 s
     * of cooperative (never worker-blocking) wait (phlix-anilist-008).
     * Every retry dial re-claims a slot from the shared request budget
     * through {@see self::reclaimBudgetSlot()} first, and a ledger that asks
     * for a pause hands the typed 429 back rather than burning that wait
     * inside the request (phlix-anilist-032).
     * Outside that runtime every backoff would be a blocking usleep on the
     * thread that owns the worker, so NO in-transport retry is taken: the
     * first 429 raises the typed exception with zero backoff occupancy and the
     * caller's own ladder re-dispatches the item.
     *
     * @param string $method HTTP method
     * @param string $url Request URL
     * @param array<string, mixed> $data Request body (for POST/PUT)
     * @param array<string, string> $headers HTTP headers
     *
     * @return array<string, mixed> Decoded JSON response
     *
     * @throws AniListApiException On request failure or after retries are exhausted
     */
    private function request(string $method, string $url, array $data, array $headers): array
    {
        // The family User-Agent rides EVERY request (phlix-anilist-025);
        // ??= keeps an explicit caller header authoritative, and 429 retries
        // reuse this same array, so the backoff loop dispatches identified too.
        $headers['User-Agent'] ??= self::USER_AGENT;

        // The regime is fixed for the whole call — nothing inside this loop
        // can enter a coroutine — so it is probed once (phlix-anilist-008
        // occupancy law): only where backoffSleep() provably yields may the
        // loop spend wall time on in-transport retries.
        $yields = $this->coroutineRuntimeAvailable();

        $attempt = 0;

        while (true) {
            $raw = $this->sendOnce($method, $url, $data, $headers);
            $status = $raw['status'];

            if ($status === 429) {
                if ($yields === false) {
                    // Non-yielding regime: a blocking 1+ s usleep per retry on
                    // the thread serving the request is exactly the occupancy
                    // this law retires. Hand the typed 429 to the caller —
                    // its drain ladder (phlix-anilist-011) re-dispatches on
                    // its own throttled tick, where the wait is scheduled
                    // rather than burned.
                    throw new AniListApiException(
                        'AniList API rate limited (HTTP 429); no yielding runtime,'
                        . ' caller ladder re-dispatches',
                        429,
                    );
                }

                if ($attempt >= self::MAX_RETRIES) {
                    throw new AniListApiException(
                        'AniList API rate limit exceeded after ' . self::MAX_RETRIES . ' retries',
                        429,
                    );
                }

                $wait = $this->retryAfterSeconds($raw['retry_after'], $attempt);

                if ($wait === null) {
                    // The server asked for more than the stated ceiling, so
                    // the wait is neither burned here (that parks the worker)
                    // nor shortened into a fast re-dial (that lies to the
                    // limiter). Hand the typed 429 to the caller: its ladder
                    // re-dispatches on a throttled tick, past the window.
                    throw new AniListApiException(
                        'AniList API asked for a Retry-After above the '
                        . (int) self::MAX_BACKOFF_SEC . ' s ceiling'
                        . ' (HTTP 429); attempt abandoned, caller ladder re-dispatches',
                        429,
                    );
                }

                $this->logger->warning('AniList API rate-limited (HTTP 429); backing off', [
                    'attempt' => $attempt + 1,
                    'wait_seconds' => $wait,
                    'url' => $url,
                ]);
                $this->backoffSleep($wait);
                $attempt++;

                // Each retry dial re-claims a slot (phlix-anilist-032): the
                // wait above was the endpoint's own pacing, but the dial
                // still belongs to the account, and the account's allowance
                // is shared by every chain of every worker. A ledger that
                // answers a pause is not burned inside the request — the
                // occupancy law (phlix-anilist-008) and the starvation law
                // (phlix-anilist-011) both say the caller's throttled tick
                // owns that wait — so the typed 429 goes back up the same
                // channel the non-yielding regime uses.
                $slotWait = $this->reclaimBudgetSlot();
                if ($slotWait > 0.0) {
                    throw new AniListApiException(
                        'AniList API rate limited (HTTP 429); retry dial paused under the'
                        . ' shared request budget for ' . sprintf('%.3F', $slotWait) . ' s,'
                        . ' caller ladder re-dispatches',
                        429,
                    );
                }

                continue;
            }

            if ($status >= 400) {
                throw new AniListApiException(
                    'AniList API returned HTTP ' . $status . ': ' . self::safeErrorBodySnippet($raw['body']),
                    $status,
                );
            }

            if (strlen($raw['body']) > self::MAX_RESPONSE_BYTES) {
                // Fail the request above the ceiling — an oversized success
                // body is an API failure, never an absence (isNotFound stays
                // false, so no lookup can memoize it as "no entry").
                throw new AniListApiException(
                    'AniList response body exceeded the '
                    . intdiv(self::MAX_RESPONSE_BYTES, 1024 * 1024) . ' MiB response ceiling'
                );
            }

            $decoded = json_decode($raw['body'], true);
            if (!is_array($decoded)) {
                throw new AniListApiException('Invalid JSON response from AniList API');
            }

            $this->logger->debug('AniList API response', [
                'method' => $method,
                'url' => $url,
                'http_code' => $status,
            ]);

            return $decoded;
        }
    }

    /**
     * Bound a remote error body for carriage inside an exception message.
     *
     * Any 4xx/5xx body is fully remote-controlled — as is the vendor
     * transport error text the Workerman client hands the error callback,
     * which reaches us through the same exception channel. Unbounded size
     * floods the log stream, embedded newlines forge log entries, and
     * ANSI/bidi control characters poison terminal log viewers. Call sites
     * log this message verbatim (`'error' => $e->getMessage()`), so only a
     * control-char stripped, whitespace-collapsed, length-capped printable
     * excerpt is allowed to travel; the full body never leaves this method
     * (and is not even logged at debug here — a flood-capable payload
     * should not get a second ride into the log stream). The caller keeps
     * its `HTTP <status>` prefix on the exception message for human readers
     * of the log line; the not-found classification AniListApi performs is
     * TYPED (the answering status rides on the exception itself, see
     * {@see AniListApiException::httpStatus()}).
     *
     * Shared with {@see AniListApi::formatGraphQLErrors()}: the HTTP-200
     * GraphQL errors envelope carries the same remote-controlled prose and
     * gets exactly this scrub-and-cap per message.
     *
     * Only the first {@see self::MAX_ERROR_BODY_SCAN_BYTES} bytes are ever
     * scanned: the cut happens BEFORE the scrub (on a UTF-8 character
     * boundary, so a clean multibyte body is not knocked into the ASCII
     * fallback), and a cut body is `[truncated]` marked even when its
     * scrubbed excerpt lands under the character cap.
     *
     * @param string $body Raw remote response body or transport error text
     *
     * @return string Printable excerpt (≤ {@see self::MAX_ERROR_BODY_SNIPPET}
     *                characters, `[truncated]` marked when capped;
     *                '(no printable body)' when nothing was displayable)
     */
    public static function safeErrorBodySnippet(string $body): string
    {
        $truncated = false;
        if (strlen($body) > self::MAX_ERROR_BODY_SCAN_BYTES) {
            // mb_strcut() backs off to the start of a split multibyte
            // sequence, so the cut never manufactures invalid UTF-8.
            $body = mb_strcut($body, 0, self::MAX_ERROR_BODY_SCAN_BYTES, 'UTF-8');
            $truncated = true;
        }

        // Newlines are the log-forgery vector, so they collapse to spaces
        // first; the remaining C0/C1, DEL, bidi and zero-width families are
        // display poison and are removed outright.
        $flat = preg_replace(
            '/[\x00-\x1F\x7F\x{0080}-\x{009F}\x{200B}-\x{200F}'
            . '\x{202A}-\x{202E}\x{2066}-\x{2069}\x{FEFF}]+/u',
            ' ',
            $body
        );

        if (is_string($flat) === false) {
            // Invalid UTF-8: fall back to printable ASCII only.
            $flat = preg_replace('/[^\x20-\x7E]+/', ' ', $body) ?? '';
        }

        $flat = trim(preg_replace('/ {2,}/', ' ', $flat) ?? '');
        if (mb_strlen($flat) > self::MAX_ERROR_BODY_SNIPPET) {
            $flat = mb_substr($flat, 0, self::MAX_ERROR_BODY_SNIPPET);
            $truncated = true;
        }

        if ($flat === '') {
            return '(no printable body)';
        }

        return $truncated === true ? $flat . '[truncated]' : $flat;
    }

    /**
     * Dispatch a single request over the transport the host law selects.
     *
     * Blocking cURL is the DEFAULT transport (phlix-anilist-001); the
     * cooperative Workerman path is taken only when the probe reports a live
     * sleep-hooked coroutine, the host-provided vendor client is installed,
     * and the request is not the https-under-the-Swoole-loop regime the host
     * registers as broken for TLS (mirror of phlix-server
     * src/Common/Http/EventLoopTls.php, see
     * {@see self::requiresBlockingCurl()}). Everywhere else a synchronous
     * round-trip is both safe and required: with nothing to yield to, a
     * spinning async wait could only ever false-timeout (trakt PG-125 law).
     *
     * The POST body is encoded once here so BOTH transports share the
     * phlix-anilist-026 law: an unencodable payload fails locally before any
     * transport state is touched, never as an empty dispatch.
     *
     * Extracted as a protected seam so the retry/backoff loop in
     * {@see request()} can be unit-tested without a live Workerman runtime;
     * the two transports are separate protected seams for the same reason.
     *
     * @param string $method HTTP method
     * @param string $url Request URL
     * @param array<string, mixed> $data Request body
     * @param array<string, string> $headers HTTP headers
     *
     * @return array{status: int, body: string, retry_after: string|null}
     *
     * @throws AniListApiException On request-encode failure, transport failure or timeout
     */
    protected function sendOnce(string $method, string $url, array $data, array $headers): array
    {
        // Encode at this boundary, before any transport state is touched:
        // json_encode() returns false when $data carries invalid UTF-8
        // anywhere, and the old `(string)` cast turned that false into an
        // empty body dispatched anyway — upstream answered with an opaque
        // GraphQL parse error while the real fault (our own dirty payload)
        // stayed hidden. Fail loud here instead, naming the encode error as
        // the cause (phlix-anilist-026). An array always encodes to non-empty
        // JSON ([] becomes '[]'), so a null body means "not a POST".
        $requestBody = null;
        if ($method === 'POST') {
            $encoded = json_encode($data);
            if (is_string($encoded) === false) {
                throw new AniListApiException(
                    'AniList POST body could not be JSON-encoded ('
                    . json_last_error_msg()
                    . '); refusing to dispatch an empty request'
                );
            }
            $requestBody = $encoded;
        }

        if (
            $this->coroutineRuntimeAvailable() === true
            && class_exists(\Workerman\Http\Client::class) === true
            && $this->requiresBlockingCurl($url) === false
        ) {
            return $this->sendOnceAsync($method, $url, $requestBody, $headers);
        }

        return $this->sendOnceCurl($method, $url, $requestBody, $headers);
    }

    /**
     * Cooperative-wait dispatch via the Workerman async client.
     *
     * Reachable ONLY through the gate in {@see self::sendOnce()}: a live
     * coroutine whose hooks turn the 1ms tick into a yield, and never https
     * under the Swoole loop. Outside that gate the caller takes
     * {@see self::sendOnceCurl()} instead — usleep() on a non-yielding loop
     * would block the whole worker for up to MAX_WAIT_SEC.
     *
     * The size ceiling rides the stream: the vendor emits every delivery
     * chunk through the `progress` option BEFORE writing it to the response
     * body, and a throwing listener is routed through emitError, which
     * destroys the connection — so an oversized answer is aborted at the
     * breaching chunk instead of being fully buffered first
     * (phlix-anilist-040, finding anilist-029; parity with the cURL
     * WRITEFUNCTION sink). The honest slack is one delivery chunk: on a
     * chunked-encoding upstream the vendor's own parse accumulator can
     * hold one declared HTTP chunk before the first progress event fires.
     *
     * @param string $method HTTP method
     * @param string $url Request URL
     * @param string|null $requestBody Pre-encoded POST body (null for GET)
     * @param array<string, string> $headers HTTP headers
     *
     * @return array{status: int, body: string, retry_after: string|null}
     *
     * @throws AniListApiException On transport failure or timeout
     */
    protected function sendOnceAsync(string $method, string $url, ?string $requestBody, array $headers): array
    {

        /**
         * Cooperative-wait state. The shape is DECLARED (register PG-167):
         * before this, the literal's type was only ever "proven" by the
         * happy path, and the closures below wrote whatever the vendor
         * handed them into it.
         *
         * `streamed` counts the bytes the progress listener has accepted and
         * `overflow` latches the refusal, so the ceiling survives the whole
         * wait — see the `progress` arm below (phlix-anilist-040).
         *
         * @var array{
         *     done: bool,
         *     status: int,
         *     body: string,
         *     retry_after: string|null,
         *     error: string|null,
         *     overflow: bool,
         *     streamed: int
         * } $state
         */
        $state = [
            'done' => false,
            'status' => 0,
            'body' => '',
            'retry_after' => null,
            'error' => null,
            'overflow' => false,
            'streamed' => 0,
        ];

        $parsedHost = parse_url($url, PHP_URL_HOST);
        $hostKey = is_string($parsedHost) && $parsedHost !== '' ? $parsedHost : $url;

        // The whole start leg — vendor client construction and the dispatch
        // handoff — runs under the typed contract (anilist-023): a
        // workerman/http-client throw for a bad URL or a closed loop used to
        // escape as a vendor exception, breaking the documented
        // @throws AniListApiException surface every caller programs against.
        // The await leg already scrubs vendor prose through
        // safeErrorBodySnippet(); the start leg now does the same, chained.
        try {
            if (!isset($this->vendorClients[$hostKey])) {
                $client = new \Workerman\Http\Client([
                    'timeout' => (int) self::MAX_WAIT_SEC,
                    'context' => self::strictTlsContext($url),
                ]);
                $this->vendorClients[$hostKey] = $client;
            }

            $client = $this->vendorClients[$hostKey];

            $options = [
                'method' => $method,
                'headers' => $headers,
                'success' => function ($response) use (&$state): void {
                    if ($state['overflow'] === true) {
                        // The ceiling already spoke mid-stream: a late
                        // success must not launder a truncated body into
                        // the decoder. Close the wait anyway — the
                        // overflow arm below names the fault.
                        $state['done'] = true;

                        return;
                    }
                    $state['status'] = (int) $response->getStatusCode();
                    $state['body'] = (string) $response->getBody();
                    $retryAfter = $response->getHeaderLine('Retry-After');
                    // The vendor surface is untyped here (mixed); narrow the
                    // header value to a string or null before storing.
                    $state['retry_after'] = is_string($retryAfter) === true && $retryAfter !== ''
                        ? $retryAfter
                        : null;
                    $state['done'] = true;
                },
                'error' => function ($error) use (&$state): void {
                    $state['error'] = is_object($error) === true && method_exists($error, 'getMessage') === true
                        ? $error->getMessage()
                        : (is_scalar($error) === true ? (string) $error : 'unknown transport error');
                    $state['done'] = true;
                },
                // The vendor emits EVERY delivery chunk through this
                // listener before writing it to the response body
                // (workerman/http-client Request::writeToResponse), and
                // routes a throwing listener through emitError — which
                // destroys the connection. Counting here aborts the
                // transfer at the chunk that breaches the ceiling instead
                // of waiting for the whole body to materialize (finding
                // anilist-029; parity with the cURL WRITEFUNCTION sink).
                'progress' => function ($chunk) use (&$state): void {
                    if (is_string($chunk) === false) {
                        // Unmeasurable buffer: fail closed — a chunk whose
                        // size cannot be counted must not slip past the
                        // ceiling unmeasured.
                        $state['overflow'] = true;

                        throw new \RuntimeException('unmeasurable response chunk');
                    }

                    if ($state['streamed'] + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                        $state['overflow'] = true;

                        throw new \RuntimeException('AniList response body exceeded the ceiling');
                    }

                    $state['streamed'] += strlen($chunk);
                },
            ];

            if ($requestBody !== null) {
                $options['data'] = $requestBody;
            }

            $client->request($url, $options);
        } catch (AniListApiException $typed) {
            // Our own refusals (e.g. strictTlsContext's no-parseable-host
            // gate) are already typed: they surface as thrown, never
            // re-wrapped.
            throw $typed;
        } catch (\Throwable $startFault) {
            throw new AniListApiException(
                'AniList HTTP async start failed: ' . self::safeErrorBodySnippet($startFault->getMessage()),
                null,
                false,
                $startFault,
            );
        }

        // Cooperative wait — yields to the event loop so other tasks proceed.
        // The budget is measured against monotonic wall time, not a count of
        // nominal ticks: on a loaded worker each tick can take far longer than
        // TICK_SEC, and counting ticks would silently stretch the real wait by
        // the overrun factor (M-ANILIST-17). The clock reads through
        // monotonicNs() so the elapsed-deadline arm is behaviour-testable
        // offline with an injected clock (phlix-anilist-042). The poll itself
        // backs off geometrically across one wait — TICK_SEC doubling to
        // TICK_MAX_SEC per tick() call — instead of spinning a fixed 1 ms
        // wakeup (phlix-anilist-036); the ramp is re-armed here so every new
        // wait starts responsive.
        $this->tickIntervalSec = self::TICK_SEC;
        $deadlineNs = $this->monotonicNs() + (int) (self::MAX_WAIT_SEC * 1_000_000_000);
        while ($state['done'] === false && $this->monotonicNs() < $deadlineNs) {
            $this->tick();
        }

        if ($state['overflow'] === true) {
            // The streaming ceiling fired mid-transfer. Speak the same size
            // law the cURL sink's overflow re-raise and the request()
            // backstop carry — never the generic transport wrap the
            // vendor-abort text would land in (anilist-029).
            throw new AniListApiException(
                'AniList response body exceeded the '
                . intdiv(self::MAX_RESPONSE_BYTES, 1024 * 1024) . ' MiB response ceiling'
            );
        }

        if ($state['error'] !== null) {
            // Vendor transport text is remote-influenced (a proxy's error
            // page, a TLS-layer string): it gets the same scrub-and-cap the
            // 4xx/5xx bodies get, because every caller logs this message
            // verbatim ('error' => $e->getMessage()). No status is attached:
            // a transport failure answered with no HTTP status at all, and
            // "no status" must never classify as not-found.
            throw new AniListApiException(
                'AniList HTTP error: ' . self::safeErrorBodySnippet($state['error'])
            );
        }

        if ($state['done'] === false) {
            throw new AniListApiException('AniList HTTP request timed out');
        }

        return [
            'status' => $state['status'],
            'body' => $state['body'],
            'retry_after' => $state['retry_after'],
        ];
    }

    /**
     * Blocking cURL request — the default transport under the host law.
     *
     * Used when the async path is unavailable or forbidden: no coroutine in a
     * running worker to yield to, no vendor client installed, or https under
     * Workerman's Swoole loop where async TLS reads false-timeout
     * (phlix-anilist-001, mirror of phlix-server
     * EventLoopTls::requiresBlockingCurl). There a synchronous round-trip is
     * the host-ratified exception: a bounded stall of at most
     * {@see self::MAX_WAIT_SEC} seconds in exchange for a transport that
     * actually completes on the deployed hosts.
     *
     * The size ceiling is enforced streaming — the WRITEFUNCTION sink aborts
     * at the chunk that breaches it and the overflow flag re-raises the
     * 8 MiB law message — matching the ceiling request() applies to buffered
     * bodies, so an oversized answer never reaches the decoder.
     *
     * The dial runs on the client's RESIDENT handle (phlix-anilist-037):
     * checked out through {@see self::acquireCurlHandle()}, reset to libcurl
     * defaults, then given the full option matrix again, and released by
     * {@see self::releaseCurlHandle()} on every exit path. A walk of N pages
     * therefore pays one TLS handshake and reuses the cached connection
     * instead of churning N — while each dial's security posture is still
     * applied from scratch rather than inherited.
     *
     * @param string $method HTTP method
     * @param string $url Request URL
     * @param string|null $requestBody Pre-encoded POST body (null for GET)
     * @param array<string, string> $headers HTTP headers
     *
     * @return array{status: int, body: string, retry_after: string|null}
     *
     * @throws AniListApiException On transport failure or ceiling breach
     */
    protected function sendOnceCurl(string $method, string $url, ?string $requestBody, array $headers): array
    {
        // Fail fast on empty transport inputs: cURL's option contract
        // demands non-empty strings for URL and method, and an empty one
        // could only ever produce a malformed dispatch.
        if ($url === '' || $method === '') {
            throw new AniListApiException(
                'AniList HTTP transport error (cURL): refusing to dispatch an empty request'
            );
        }

        // Connection reuse (phlix-anilist-037): the handle is checked out
        // rather than created, and returned to libcurl defaults before this
        // dial re-applies its option matrix below — so a 100-page walk pays
        // ONE TLS handshake and reuses the cached connection instead of
        // churning 100, while no dial can inherit another's URL, method,
        // headers or body. Release happens in the finally, so a throwing
        // exec never strands the handle checked out either.
        $checkout = $this->acquireCurlHandle();
        $handle = $checkout['handle'];
        $resident = $checkout['resident'];

        $requestHeaders = [];
        foreach ($headers as $key => $value) {
            $requestHeaders[] = $key . ': ' . $value;
        }

        $status = 0;
        $retryAfter = null;

        // Declared before the dial so the release-in-finally shape cannot make
        // the verdict below read a variable no arm assigned: an exec that dies
        // mid-call propagates out of the finally, and a dial that reaches the
        // verdict always set both.
        $transferred = false;
        $error = '';

        // The body arrives through a size-gated sink instead of
        // RETURNTRANSFER buffering. The state is per-call and by-reference,
        // never an instance property: swoole-hooked curl_exec can interleave
        // coroutines inside one HttpClient.
        /** @var array{buffered: int, overflow: bool, body: string} $bodyState */
        $bodyState = ['buffered' => 0, 'overflow' => false, 'body' => ''];

        try {
            // The FULL posture is re-applied on every dial — verification on,
            // peer-name anchored by the URL, HTTPS-only protocols, no
            // redirects, direct dial, size-gated sinks — never "left over from
            // the last request". The reset above is what makes this honest:
            // an option this matrix no longer names cannot survive onto the
            // wire, so a dropped reset convicts here as a stale posture, not
            // as a silent carry-over.
            curl_setopt_array($handle, [
                CURLOPT_URL => $url,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $requestHeaders,
                CURLOPT_TIMEOUT => (int) ceil(self::MAX_WAIT_SEC),
                CURLOPT_CONNECTTIMEOUT => (int) ceil(self::MAX_WAIT_SEC),
                // TLS verification — explicitly enabled, the same law the async
                // strictTlsContext carries for the vendor path.
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                // HTTPS only, both directions: no plaintext downgrade, and the
                // bearer token never rides a redirect (trakt TRK-2 law).
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_FOLLOWLOCATION => false,
                // Proxy posture (phlix-anilist-030): explicit empty string forces
                // a direct dial. Left unset, libcurl honors http_proxy/ALL_PROXY
                // from the environment, so a host-env proxy would silently
                // terminate TLS mid-path and see the bearer token — while the
                // async vendor path never reads those variables and always dials
                // direct. Empty-on-cURL is the parity law; an operator who wants
                // a proxy must say so on the option, not through the ambient env.
                CURLOPT_PROXY => '',
                CURLOPT_WRITEFUNCTION => static function (mixed $handle, string $chunk) use (&$bodyState): int {
                    if ($bodyState['buffered'] + strlen($chunk) > self::MAX_RESPONSE_BYTES) {
                        $bodyState['overflow'] = true;

                        return 0;
                    }

                    $bodyState['buffered'] += strlen($chunk);
                    $bodyState['body'] .= $chunk;

                    return strlen($chunk);
                },
                // The signature is broken one parameter per line so no line of
                // this matrix crosses the 120-character law the CI
                // `phpcs src --standard=PSR12` leg enforces (a warnings-only
                // run exits non-zero there): re-indenting the matrix into the
                // resident-handle `try` pushed the one-line form over, and
                // PSR12 requires every part of a wrapped closure declaration to
                // list one parameter per line.
                CURLOPT_HEADERFUNCTION => static function (
                    mixed $handle,
                    string $line
                ) use (
                    &$status,
                    &$retryAfter
                ): int {
                    if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $matches) === 1) {
                        $status = (int) $matches[1];

                        return strlen($line);
                    }

                    if (preg_match('#^retry-after\s*:\s*(\S+)#i', $line, $matches) === 1) {
                        $retryAfter = $matches[1];
                    }

                    return strlen($line);
                },
            ]);

            if ($requestBody !== null) {
                curl_setopt($handle, CURLOPT_POSTFIELDS, $requestBody);
            }

            $transferred = curl_exec($handle);
            $error = curl_error($handle);
        } finally {
            // Runs on every exit — the overflow throw, the transport throw and
            // the return alike — so the resident handle is never left checked
            // out mid-dial, and the answer this dial produced (already
            // captured in $bodyState/$status/$retryAfter/$error) is untouched:
            // the sink state is per-call by-reference, exactly as before.
            $this->releaseCurlHandle($handle, $resident);
        }

        if ($bodyState['overflow'] === true) {
            // Fail loud as a size law — not as the generic write-error the
            // cURL layer records when the sink aborts the transfer.
            throw new AniListApiException(
                'AniList response body exceeded the '
                . intdiv(self::MAX_RESPONSE_BYTES, 1024 * 1024) . ' MiB response ceiling'
            );
        }

        if ($transferred === false || $error !== '') {
            // libcurl echoes request bytes and proxy prose into its error
            // string: remote-influenced text, so it passes the same
            // scrub-and-cap the async twin applies at its throw site
            // (anilist-022). An empty error lands on the
            // '(no printable body)' placeholder instead of the degenerate
            // '(): ' tail.
            throw new AniListApiException(
                'AniList HTTP transport error (cURL): ' . self::safeErrorBodySnippet($error)
            );
        }

        return [
            'status' => $status,
            'body' => $bodyState['body'],
            'retry_after' => $retryAfter,
        ];
    }

    /**
     * Check out a cURL handle for exactly one dial (phlix-anilist-037).
     *
     * The resident handle is created on first use and kept for the client's
     * lifetime; every later dial takes it back after
     * {@see self::resetCurlHandle()} has put it at libcurl defaults. Reset,
     * not recreation, is what makes the reuse safe: curl_easy_reset(3) clears
     * the options, callbacks, error state and progress data while deliberately
     * KEEPING the connection cache, TLS session IDs and DNS answers — the
     * cached keep-alive connection a walk reuses, and the only reason to keep
     * the handle at all.
     *
     * A dial that finds the resident handle already checked out runs on its
     * own throwaway handle (see {@see self::$curlHandleBusy}): one handle
     * carries one option matrix at a time, and swoole-hooked curl_exec lets
     * two coroutines be mid-dial inside one HttpClient. Sharing there would
     * put one caller's Authorization header and POST body on another's
     * request; the honest cost under concurrency is the old per-dial handle.
     *
     * @return array{handle: \CurlHandle, resident: bool} The handle to dial
     *         with, and whether it is the resident one (so the release knows
     *         whether to keep or close it).
     *
     * @throws AniListApiException When libcurl answers with no handle
     */
    private function acquireCurlHandle(): array
    {
        if ($this->curlHandleBusy === true) {
            return ['handle' => $this->newCurlHandle(), 'resident' => false];
        }

        if ($this->curlHandle instanceof \CurlHandle) {
            // Belt and braces: the release leg resets too, but a dial that
            // died before reaching it must not hand this one its posture.
            $this->resetCurlHandle($this->curlHandle);
            $handle = $this->curlHandle;
        } else {
            // Built BEFORE the latch flips: a failed init leaves the client
            // free to try again on the next dial, never deadlocked on a
            // handle that was never taken.
            $handle = $this->newCurlHandle();
            $this->curlHandle = $handle;
        }

        $this->curlHandleBusy = true;

        return ['handle' => $handle, 'resident' => true];
    }

    /**
     * Return a handle after its dial (phlix-anilist-037).
     *
     * The resident handle goes back to libcurl defaults and stays alive for
     * the next dial — a parked handle must never hold the last caller's
     * bearer token, POST body or dial target — while a throwaway concurrent
     * handle is released, because nothing else owns it: a CurlHandle is an
     * object since PHP 8.0 and frees itself when this method's caller drops
     * the last reference (the curl_close function is a deprecated no-op since 8.5).
     *
     * @param \CurlHandle $handle  The handle this dial checked out
     * @param bool        $resident Whether it is the client's resident one
     */
    private function releaseCurlHandle(\CurlHandle $handle, bool $resident): void
    {
        $this->resetCurlHandle($handle);

        if ($resident === true) {
            $this->curlHandleBusy = false;

            return;
        }
    }

    /**
     * Clear a handle back to libcurl defaults between dials.
     *
     * Named as its own seam so the reuse law is legible at the call sites and
     * so the reset cannot be half-applied: options, callbacks, error state and
     * progress data all go; the connection cache, TLS session IDs and DNS
     * answers stay (curl_easy_reset(3)).
     */
    private function resetCurlHandle(\CurlHandle $handle): void
    {
        curl_reset($handle);
    }

    /**
     * Ask libcurl for one fresh handle.
     *
     * The single handle-creation site in the transport — the TLS posture pin
     * in {@see \Phlix\Tests\Unit\Plugins\Metadata\AniList\AniListHttpClientTlsTest}
     * counts it, and a second site would be a second place to forget the
     * reset discipline.
     *
     * @throws AniListApiException When libcurl answers with no handle
     */
    private function newCurlHandle(): \CurlHandle
    {
        $handle = curl_init();

        if (!$handle instanceof \CurlHandle) {
            throw new AniListApiException(
                'AniList HTTP transport error (cURL): failed to initialize a handle'
            );
        }

        return $handle;
    }

    /**
     * Build a strict TLS stream context for the given request URL.
     *
     * The host-provided workerman/http-client pool defaults to
     * `verify_peer => false, verify_peer_name => false, allow_self_signed =>
     * true` (v3.1.3 ConnectionPool::create()) and SHALLOW-merges a caller-
     * supplied `context` over those defaults, so the caller must pass a FULL
     * `ssl` section to turn verification on — a partial one would leave the
     * remaining lax defaults in place. This mirrors the estate idiom shipped
     * for the same vendor family by phlix-hub (519c0c0) and
     * phlix-server/src/Hub/HttpClient.php.
     *
     * `peer_name` is pinned to the URL host so a connection pooled/reused for
     * a different host cannot silently inherit this context, and SNI is sent
     * explicitly (the vendor only auto-sets peer_name on proxy paths).
     *
     * That pin has no default: a URL whose host cannot be parsed carries no
     * peer identity, and falling back to the constant AniList host would run
     * the name check against the wrong certificate on whatever channel an
     * endpoint override actually dialed — a verification bypass wearing a
     * verification's clothes. Such a URL is refused before the dial.
     *
     * @param string $url The request URL whose host anchors the peer identity.
     * @return array{ssl: array<string, mixed>} A complete `ssl` stream context.
     *
     * @throws AniListApiException When the URL carries no parseable host
     */
    private static function strictTlsContext(string $url): array
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (is_string($host) === false || $host === '') {
            throw new AniListApiException(
                'AniList HTTP transport error: refusing to dial a URL with no parseable host'
            );
        }

        return ['ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
            'allow_self_signed' => false,
            'SNI_enabled' => true,
            'peer_name' => $host,
        ]];
    }

    /**
     * Dependency-free probe: is the cooperative async wait safe to run here?
     *
     * True only inside a live Swoole coroutine (cid > 0) on a RUNNING
     * Workerman worker whose runtime hooks make the 1ms tick cooperative.
     * If hooks are disabled or lack SWOOLE_HOOK_SLEEP the tick would
     * hard-block the resident worker for the whole wait budget, so the gate
     * reports false and the caller takes the blocking cURL path instead
     * (phlix-anilist-023). The old gate REQUIRED the Swoole loop class —
     * precisely the https regime the host documents as broken
     * (phlix-anilist-001); that case is now handled by
     * {@see self::requiresBlockingCurl()}. The probes are built as runtime
     * callable pairs behind string-literal class guards so the probe stays
     * dependency-free without ext-swoole or workerman installed.
     * Protected so tests can pin both outcomes.
     *
     * @return bool
     */
    protected function coroutineRuntimeAvailable(): bool
    {
        if (!extension_loaded('swoole') || !class_exists('Swoole\\Coroutine')) {
            return false;
        }

        /** @var callable(): mixed $getCid */
        $getCid = ['Swoole\\Coroutine', 'getCid'];
        $cid = $getCid();
        if (!is_int($cid) || $cid <= 0) {
            return false;
        }

        if (!class_exists('Workerman\\Worker')) {
            return false;
        }

        // is_callable() rather than method_exists()/ReflectionClass: a
        // static analyser constant-folds the literal class name against the
        // analysis-time class table, which need not match the deployment
        // (CI may run without workerman installed; tests alias this name at
        // runtime). The callable pair stays an honest runtime question.
        $isRunning = ['Workerman\\Worker', 'isRunning'];
        if (!is_callable($isRunning)) {
            return false;
        }

        if ($isRunning() !== true) {
            return false;
        }

        return $this->sleepHookUsable();
    }

    /**
     * Mirror of the host contract phlix-server EventLoopTls::requiresBlockingCurl.
     *
     * https under Workerman's Swoole event loop is the registered cURL
     * exception: Swoole\Event epolls the raw socket fd while OpenSSL buffers
     * the TLS records, so async TLS reads never see bytes and every request
     * false-times out; the host accepts a bounded blocking cURL stall in
     * exchange for a transport that actually completes. Keep this branch in
     * sync with the host class (phlix-anilist-001).
     *
     * @param string $url Request URL
     *
     * @return bool True when this request must use the blocking cURL transport
     */
    protected function requiresBlockingCurl(string $url): bool
    {
        if (stripos($url, 'https://') !== 0) {
            return false;
        }

        return self::currentStaticProperty('Workerman\\Worker', 'eventLoopClass')
            === 'Workerman\\Events\\Swoole';
    }

    /**
     * Current value of a named static string property, or null when absent.
     *
     * get_class_vars() reports the property table as DECLARED, never the
     * runtime value — a loop class assigned after boot (which is how
     * Workerman sets eventLoopClass) would never be seen through it. The
     * class name is passed through a string-typed parameter on purpose: a
     * static analyser constant-folds inline literals against the
     * analysis-time class table, which need not match the deployment.
     *
     * @param string $class Class name to inspect
     * @param string $name Static property name
     *
     * @return string|null Property value, or null when the class is absent
     *                     or the property does not hold a string
     */
    private static function currentStaticProperty(string $class, string $name): ?string
    {
        if (!class_exists($class)) {
            return null;
        }

        $props = (new \ReflectionClass($class))->getStaticProperties();
        $value = $props[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * Which Swoole runtime hooks are enabled, or null when unobservable.
     *
     * Protected seam so tests can pin the degraded-hook regime without a
     * live hook-state runtime (phlix-anilist-023).
     *
     * @return int|null Flag bitmask from Swoole\Runtime::getHookFlags(), or
     *                  null when the class or the method is absent
     */
    protected function swooleHookFlags(): ?int
    {
        return self::hookFlagsFor('Swoole\\Runtime');
    }

    /**
     * Read Swoole\Runtime::getHookFlags() without a compile-time class bond.
     *
     * The class name is passed through a string-typed parameter on purpose:
     * a static analyser constant-folds inline literals against the
     * analysis-time class table — the analysis box may have ext-swoole
     * loaded while a CI leg does not (or vice versa), and method-existence
     * judgements made there would not match the deployment.
     *
     * @param string $class Runtime class holding getHookFlags()
     *
     * @return int|null Flag bitmask, or null when unobservable
     */
    private static function hookFlagsFor(string $class): ?int
    {
        if (!class_exists($class)) {
            return null;
        }

        $getHookFlags = [$class, 'getHookFlags'];
        if (!is_callable($getHookFlags)) {
            return null;
        }

        $flags = $getHookFlags();

        return is_int($flags) ? $flags : null;
    }

    /**
     * Whether tick()'s sleep yields cooperatively under current hooks.
     *
     * An observed flag set must carry SWOOLE_HOOK_SLEEP for the cooperative
     * wait to actually yield. No observation (null flags) no longer stands
     * as "usable" (phlix-anilist-034): betting the resident worker's whole
     * MAX_WAIT_SEC budget on an unprobed default is exactly the hard-block
     * this gate exists to prevent. The null arm probes instead — one real
     * cooperative tick that returns control is the proof; anything else
     * routes the caller to the blocking transport.
     *
     * @return bool
     */
    protected function sleepHookUsable(): bool
    {
        $flags = $this->swooleHookFlags();
        if ($flags === null) {
            return $this->cooperativeSleepAvailable(self::TICK_SEC);
        }

        $hook = defined('SWOOLE_HOOK_SLEEP') === true ? (int) constant('SWOOLE_HOOK_SLEEP') : 0;

        return $hook !== 0 && ($flags & $hook) === $hook;
    }

    /**
     * Cooperative poll tick that yields to the Workerman event loop.
     *
     * Protected so tests can stub it out (avoiding real time in the suite).
     * The interval is the adaptive ramp behind phlix-anilist-036: it starts
     * at TICK_SEC for each wait, doubles per call and stops growing at
     * TICK_MAX_SEC, so long waits pay logarithmically fewer wakeups while
     * the first ticks keep a fast resolve responsive.
     *
     * @return void
     */
    protected function tick(): void
    {
        usleep((int) ($this->tickIntervalSec * 1_000_000));

        $this->tickIntervalSec = min($this->tickIntervalSec * 2, self::TICK_MAX_SEC);
    }

    /**
     * Monotonic nanosecond clock — the meter behind the request deadline.
     *
     * hrtime() is the right source (M-ANILIST-17: monotonic, immune to wall
     * -clock steps), but reading it inline would make the elapsed-deadline
     * refusal in sendOnceAsync() untestable without a real 30s wait. Routing
     * the reads through this seam lets tests inject a virtual clock and pin
     * the arm behaviourally (phlix-anilist-042).
     */
    protected function monotonicNs(): int
    {
        return hrtime(true);
    }

    /**
     * Cooperatively sleep for the backoff interval, proof-gated (phlix-anilist-002).
     *
     * The old gate was class_exists()+method_exists() followed by an UNGUARDED
     * {@see \Workerman\Timer::sleep()}. A present-but-throwing runtime (no
     * suspension to hand control to) then escaped the typed AniListApiException
     * contract every caller programs against, and a present-but-non-yielding
     * runtime (Workerman's default loop usleeps the whole interval inside
     * Timer::sleep) blocked the worker silently. The coroutine-context gate
     * narrows which runtimes the probe is even asked, and the
     * {@see self::cooperativeSleepAvailable()} try/catch proof absorbs the
     * throw — it cannot detect a call that neither throws nor yields, so on a
     * loop class that usleeps inline the wall-clock block equals what the
     * bounded fallback would have paid anyway (no regression, no yield claim);
     * either failure falls to the bounded blocking primitive, whose interval
     * is itself capped at MAX_BACKOFF_SEC by
     * {@see retryAfterSeconds()} upstream. Protected so tests can assert the
     * backoff was invoked without actually waiting.
     *
     * The zero/negative early return is defense in depth, not the 429 law:
     * since phlix-anilist-008 {@see retryAfterSeconds()} never yields a
     * non-positive interval (obeyed delays start at the floor, the ladder
     * above it), so this arm only guards hypothetical other callers.
     *
     * @param float $seconds Seconds to back off
     *
     * @return void
     */
    protected function backoffSleep(float $seconds): void
    {
        if ($seconds <= 0.0) {
            return;
        }

        if (
            $this->coroutineRuntimeAvailable() === true
            && $this->cooperativeSleepAvailable($seconds) === true
        ) {
            return;
        }

        $this->blockingSleep($seconds);
    }

    /**
     * Whether {@see \Workerman\Timer::sleep()} actually yields this runtime.
     *
     * The proof is the call itself under try/catch, mirroring the plugin's
     * cooperativeSleepAvailable() (phlix-anilist-002): the vendored sleep
     * throws when there is no suspension to hand control to, and a workerman
     * build without sleep() lands in the same catch (the thrown Error is a
     * Throwable), so no method_exists() probe is needed. What the proof
     * absorbs is the THROW only: a loop class whose sleep usleeps inline
     * returns normally and answers true here — callers gate on
     * coroutineRuntimeAvailable() first, and even when that gate opens onto
     * such a loop the block equals what the blockingSleep() fallback would
     * have paid, so the wall-clock cost is unchanged.
     *
     * Protected so tests pin the outcome without a real Workerman runtime;
     * no test binds the Workerman\Timer name in-process (the pacing suite's
     * environment law), which keeps the shipped proof honest offline.
     *
     * @param float $seconds Seconds to attempt a cooperative sleep for
     *
     * @return bool True only when the sleep call returned without throwing
     */
    protected function cooperativeSleepAvailable(float $seconds): bool
    {
        if (class_exists(\Workerman\Timer::class) === false) {
            return false;
        }

        try {
            \Workerman\Timer::sleep($seconds);

            return true;
        } catch (\Throwable) {
            // No coroutine context to yield in, or no sleep() on this build.
            return false;
        }
    }

    /**
     * Raw blocking primitive behind the backoff fallback.
     *
     * Workerman is suggested-only, so on a test host (and in CI) the
     * fallback is the ONLY branch a suite can reach — with the usleep
     * inlined, pinning the backoff routing meant sleeping for real
     * (phlix-anilist-043: the seam tests burned 5.5s of wall time this
     * way). Extracting the wait into this protected seam mirrors the
     * plugin's microSleep() posture (phlix-anilist-040): tests override
     * it to record the requested interval, exercising the real guard and
     * routing in backoffSleep() without any real time.
     *
     * @param float $seconds Seconds to block
     *
     * @return void
     */
    protected function blockingSleep(float $seconds): void
    {
        usleep((int) ($seconds * 1_000_000));
    }

    /**
     * Resolve the backoff interval for a 429, honouring Retry-After when present.
     *
     * RFC 7231 allows two header forms and both are resolved here: a
     * delta-seconds value is taken verbatim, and an HTTP-date is turned into
     * its distance from now BEFORE the ceiling comparison — a date-shaped ask
     * an hour out must not slip past the ceiling check into the 2 s fast
     * ladder the way a numeric one used to (phlix-anilist-031).
     *
     * A resolved value inside the
     * {@see self::MIN_RETRY_AFTER_SEC}..{@see self::MAX_BACKOFF_SEC} window is
     * obeyed as the server asked, raised to the floor when smaller than it.
     * A negative value — a malformed delta or a date already past — is
     * unusable and takes the exponential ladder (the no-header path), as does
     * a header that is neither numeric nor parseable as a date. Zero is
     * obeyed as the floor, never as an instant re-ask: a 429 demanding zero
     * backoff would turn every retry into a hammer of the already
     * rate-limited endpoint (phlix-anilist-008).
     *
     * Above the ceiling nothing is resolved at all: this answers null and
     * {@see request()} abandons the attempt with the typed 429 (phlix-anilist-031,
     * the ceiling half of M-ANILIST-09). AniList's own limit windows are
     * seconds-to-minutes short, so a longer ask means a broken proxy or a
     * hostile header; a cooperative worker must not park on it, and shortening
     * a server-stated hour into an eight-second ladder rung is a silent
     * fast-retry wearing a backoff's clothes — the caller's throttled ladder
     * owns the re-dispatch instead.
     *
     * @param string|null $retryAfter Raw Retry-After header value (delta-seconds
     *        or HTTP-date, per RFC 7231)
     * @param int $attempt Zero-indexed retry attempt
     *
     * @return float|null Seconds to wait, or null when the header demands
     *                    more than the ceiling and the attempt must be
     *                    abandoned instead
     */
    private function retryAfterSeconds(?string $retryAfter, int $attempt): ?float
    {
        $seconds = null;

        if ($retryAfter !== null) {
            if (is_numeric($retryAfter) === true) {
                $seconds = (float) $retryAfter;
            } else {
                // HTTP-date form: resolve it to its distance from now BEFORE
                // the ceiling comparison, so a date-shaped hour-out header
                // cannot slip past the numeric-only gate into the fast ladder
                // (phlix-anilist-031, r1 minor). A value that is neither
                // numeric nor parseable stays null and takes the ladder below.
                $when = strtotime($retryAfter);
                if ($when !== false) {
                    $seconds = (float) ($when - time());
                }
            }
        }

        if ($seconds !== null) {
            if ($seconds > self::MAX_BACKOFF_SEC) {
                // Stated ceiling breached — abandon, never ladder (see
                // MAX_BACKOFF_SEC). A non-finite value cannot breach it and
                // stays malformed below.
                return null;
            }

            // A negative value is a malformed header (or a date already past)
            // and falls through to the ladder; anything else inside the window
            // is obeyed, clamped up to the floor so "wait zero" still means a
            // real wait. The ladder is also where a value that cannot be
            // compared — NAN, which no is_numeric() string casts to — would
            // land, and `$seconds >= 0.0` refuses it on the same arm.
            if ($seconds >= 0.0) {
                return max($seconds, self::MIN_RETRY_AFTER_SEC);
            }
        }

        // Exponential backoff: 2s, 4s, 8s ...
        return self::DEFAULT_BACKOFF_SEC * (2 ** $attempt);
    }

    /**
     * Ask the shared budget ledger for a slot for the next retry dial.
     *
     * Protected so tests pin the dial-count without a real ledger: the seam
     * records one call per retry, which is the whole acceptance of
     * phlix-anilist-032. An un-wired client answers 0.0 (dial now) so the
     * transport keeps working standalone.
     *
     * @return float Seconds the ledger wants before this dial may go out
     */
    protected function reclaimBudgetSlot(): float
    {
        if ($this->budgetReclaim === null) {
            return 0.0;
        }

        $wait = ($this->budgetReclaim)();

        return is_numeric($wait) ? max(0.0, (float) $wait) : 0.0;
    }
}
