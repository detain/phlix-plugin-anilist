<?php

/**
 * POST-body encode-boundary tests for the AniList HttpClient (phlix-anilist-026).
 *
 * sendOnce() used to do `$options['data'] = (string) json_encode($data);`
 * after the transport was already built: when $data carried invalid UTF-8,
 * json_encode returned false, the cast turned it into an empty string, and
 * an empty request was dispatched anyway — upstream answered with an opaque
 * GraphQL parse error while the real fault (our own dirty payload) stayed
 * hidden. The shipped law is fail-loud: encode BEFORE any transport state is
 * touched, refuse the dispatch with the encode error named, and only ever
 * assign a verified string to the request body.
 *
 * These tests drive the REAL sendOnce() through the protected seam (same
 * posture as AniListHttpClientTlsTest). The host-provided Workerman client
 * is absent in this test environment, so a class_alias fake stands in; the
 * TLS suite's fake sorts first and wins a full run, so the functional proofs
 * here are fake-independent (exception text + vendor-pool emptiness) and the
 * recorded-bytes assertion only fires when this file's own fake is the one
 * installed (e.g. a single-file run).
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
 * Fallback test-double for \Workerman\Http\Client, used only when this file
 * is run in isolation (no TLS-suite fake loaded). Records the REQUEST-level
 * options so the dispatched body bytes are observable.
 *
 * @see FakeWorkermanHttpClientForTls — the pool-level double the TLS suite
 *      installs; when both are candidates that one is preferred so its
 *      constructor-options assertions keep working under any run order.
 */
final class AniListEncodeFakeClient
{
    /** @var array<string, mixed> */
    public static array $lastRequestOptions = [];

    public static int $requestCount = 0;

    /**
     * The vendor Client stores its constructor options; the mirror keeps
     * them as a public property so the recorded shape stays inspectable.
     *
     * @param array<string, mixed> $options
     */
    public function __construct(public array $options = [])
    {
    }

    /** @param array<string, mixed> $options */
    public function request(string $url, array $options = []): void
    {
        self::$lastRequestOptions = $options;
        self::$requestCount++;
        $success = $options['success'] ?? null;
        if (is_callable($success)) {
            $success(new AniListEncodeFakeResponse());
        }
    }
}

/**
 * Minimal PSR-7-shaped response consumed by sendOnce()'s success callback.
 */
final class AniListEncodeFakeResponse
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
 * POST-body encode-boundary contract tests.
 */
final class AniListRequestBodyEncodeTest extends TestCase
{
    protected function setUp(): void
    {
        if (class_exists(\Workerman\Http\Client::class, false)) {
            // Already installed: the TLS suite's fake (full runs, their file
            // loads/runs first) or a real host vendor. Never re-alias.
            return;
        }

        if (class_exists(FakeWorkermanHttpClientForTls::class, false)) {
            // The TLS test file is loaded (PHPUnit discovers every test file
            // before filtering) but its setUp has not run yet — e.g. random
            // execution order. Install THEIR double so their assertions stay
            // valid whichever class PHPUnit schedules first.
            class_alias(FakeWorkermanHttpClientForTls::class, 'Workerman\Http\Client');
            class_alias(FakeWorkermanHttpResponseForTls::class, 'Workerman\Http\Response');

            return;
        }

        class_alias(AniListEncodeFakeClient::class, 'Workerman\Http\Client');
        class_alias(AniListEncodeFakeResponse::class, 'Workerman\Http\Response');
        AniListEncodeFakeClient::$lastRequestOptions = [];
        AniListEncodeFakeClient::$requestCount = 0;
    }

    /**
     * Invalid UTF-8 anywhere in a POST payload must abort sendOnce() with the
     * encode error named — never a silent empty dispatch (phlix-anilist-026).
     */
    public function testAnInvalidUtf8PostBodyRefusesDispatchAndNamesTheEncodeError(): void
    {
        $client = $this->coopHttpClient();

        try {
            $this->invokeSendOnce($client, 'POST', 'https://graphql.anilist.co', [
                'query' => "search\xB1\x31term",
            ]);
            self::fail('a dirty POST body must refuse dispatch, got a round-trip instead');
        } catch (AniListApiException $e) {
            self::assertStringContainsString('could not be JSON-encoded', $e->getMessage());
            self::assertStringContainsString(
                'refusing to dispatch an empty request',
                $e->getMessage(),
                'the refusal must name what was refused, not just the encoder'
            );
        }

        self::assertSame(
            [],
            self::vendorClientsOf($client),
            'the encode guard must run before any vendor client (and therefore any '
            . 'connection-pool / TLS handshake) is constructed — a refused body '
            . 'leaves no transport state behind'
        );
    }

    /**
     * The healthy path is untouched: a valid POST body round-trips through the
     * real dispatch seam. When this file's own fake is installed (isolated
     * run), the dispatched bytes must be exactly the JSON encoding — never a
     * cast-away false.
     */
    public function testAValidPostBodyRoundTripsThroughTheRealDispatchPath(): void
    {
        $client = $this->coopHttpClient();
        $payload = ['query' => '{ Media(id: 1) { id } }', 'variables' => []];

        $result = $this->invokeSendOnce($client, 'POST', 'https://graphql.anilist.co', $payload);

        self::assertSame(200, $result['status'], 'the fake transport round-trip must complete');

        // The transport name is assembled at runtime so the reflection
        // boundary stays opaque to static analysis: under class_alias
        // suites the named class may BE another FQN at that moment, and
        // the analyzer must not pre-resolve it. The bytes equal the
        // ::class literal exactly.
        $transportName = strtr('Workerman/Http/Client', ['/' => '\\']);

        if (
            class_exists($transportName)
            && (new \ReflectionClass($transportName))->getName() === AniListEncodeFakeClient::class
        ) {
            self::assertSame(
                1,
                AniListEncodeFakeClient::$requestCount,
                'the valid body must dispatch exactly once'
            );
            self::assertSame(
                json_encode($payload),
                AniListEncodeFakeClient::$lastRequestOptions['data'] ?? null,
                'the dispatched body must be the verified JSON string itself'
            );
            self::assertArrayNotHasKey(
                'data',
                $this->dispatchedOptionsForGet(),
                'a GET must never carry a request body — the trusted-string gate, not a cast, decides'
            );
        }
    }

    /**
     * Structural law, fake-independent: the encoder output is assigned from an
     * is_string-verified variable only, the guard sits before the dispatch,
     * and no `(string) json_encode` laundering remains in the file.
     */
    public function testTheSourceCarriesTheGuardedEncodeAndNeverCastsJsonEncodeToString(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/HttpClient.php');

        self::assertStringNotContainsString(
            '(string) json_encode',
            $source,
            'a (string) cast on json_encode silently turns false into an empty body'
        );

        self::assertSame(
            1,
            preg_match(
                '/\$encoded = json_encode\(\$data\);\s*'
                . 'if \(is_string\(\$encoded\) === false\) \{\s*'
                . 'throw new AniListApiException\(/',
                $source
            ),
            'the POST body must be checked with is_string and refused loud at the boundary'
        );

        self::assertSame(
            1,
            preg_match(
                '/if \(\$requestBody !== null\) \{\s*\$options\[.data.\] = \$requestBody;\s*\}/',
                $source
            ),
            'the request body must be assigned from the trusted string only'
        );

        $encodeGuard = strpos($source, '$requestBody = null;');
        $dispatch = strpos($source, '$client->request($url, $options);');
        self::assertIsInt($encodeGuard, 'the encode guard must exist');
        self::assertIsInt($dispatch, 'the dispatch call site must exist');
        self::assertLessThan(
            $dispatch,
            $encodeGuard,
            'the body must be fully resolved before the transport is asked to dispatch it'
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function dispatchedOptionsForGet(): array
    {
        $client = $this->coopHttpClient();
        $this->invokeSendOnce($client, 'GET', 'https://graphql.anilist.co', []);

        /** @var array<string, mixed> $options */
        $options = AniListEncodeFakeClient::$lastRequestOptions;

        return $options;
    }

    private function coopHttpClient(): HttpClient
    {
        return new class extends HttpClient {
            protected function tick(): void
            {
                // No-op: the fake resolves synchronously; never stall the suite.
            }

            protected function coroutineRuntimeAvailable(): bool
            {
                return true;
            }
        };
    }

    /**
     * Run the real parent sendOnce() through the protected seam.
     *
     * @param array<string, mixed> $data
     *
     * @return array{status: int, body: string, retry_after: string|null}
     */
    private function invokeSendOnce(HttpClient $client, string $method, string $url, array $data): array
    {
        $ref = new \ReflectionMethod(HttpClient::class, 'sendOnce');

        /** @var array{status: int, body: string, retry_after: string|null} $result */
        $result = $ref->invoke($client, $method, $url, $data, []);

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private static function vendorClientsOf(HttpClient $client): array
    {
        $prop = new \ReflectionProperty(HttpClient::class, 'vendorClients');

        $value = $prop->getValue($client);
        self::assertIsArray($value);

        /** @var array<string, mixed> $value */
        return $value;
    }
}
