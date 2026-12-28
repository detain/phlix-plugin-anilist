<?php

/**
 * At-rest token custody tests (S-anilist-039, finding anilist-018).
 *
 * The AniList access token used to be stored verbatim, which put a working
 * bearer credential into every raw database backup. This suite pins the
 * custody leg that closes the gap: `AniListSettings::fromArray()` resolves a
 * cipher from the `token_encryption_key` setting riding in the SAME settings
 * document and opens a stored `v1:` envelope before the shape guards see it.
 *
 * Everything here drives the REAL estate cipher SSOT
 * ({@see \Phlix\Shared\Security\SodiumTokenCipher}) rather than a fake — the
 * boundary builds its own cipher from the configured key, and the point of the
 * design is envelope byte-compatibility with the sibling trakt/lastfm custody
 * paths and the phlix-server original, which only the shipped class can prove.
 *
 * The four arms these tests cover, in the order the boundary reaches them:
 *  1. key + matching envelope  -> the plaintext token is admitted;
 *  2. no key + envelope        -> refused, loudly, never replayed;
 *  3. wrong/corrupt envelope   -> refused, never replayed;
 *  4. no marker at all         -> legacy plaintext passes through unchanged
 *     (the fail-soft migration that keeps an existing install working).
 *
 * Plus the two containment laws: the key itself never reaches a projection,
 * and an opened envelope is judged on its PLAINTEXT, not its ciphertext shape.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListPlugin;
use Phlix\Plugins\Metadata\AniList\AniListSettings;
use Phlix\Shared\Security\SodiumTokenCipher;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class AniListTokenCustodyTest extends TestCase
{
    private const PLAIN_TOKEN = 'anilist-plain-token-9f3a';

    private string $keyA;

    private string $keyB;

    protected function setUp(): void
    {
        $this->keyA = base64_encode(str_repeat('A', SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
        $this->keyB = base64_encode(str_repeat('B', SODIUM_CRYPTO_SECRETBOX_KEYBYTES));
    }

    /**
     * Encrypt exactly the way the operator-facing README recipe does, through
     * the shipped SSOT — so a fixture here is a fixture a host can reproduce.
     */
    private function envelopeFor(string $plain, string $rawKey): string
    {
        $cipher = SodiumTokenCipher::fromConfig($rawKey);
        $this->assertNotNull($cipher, 'the test keys must be usable by the shared cipher');

        return $cipher->encrypt($plain);
    }

    // ------------------------------------------------------------------
    // Arm 1 — key configured, envelope opens
    // ------------------------------------------------------------------

    public function test_a_stored_envelope_is_decrypted_at_the_settings_boundary(): void
    {
        $settings = AniListSettings::fromArray([
            'access_token' => $this->envelopeFor(self::PLAIN_TOKEN, $this->keyA),
            'token_encryption_key' => $this->keyA,
        ]);

        $this->assertSame(self::PLAIN_TOKEN, $settings->accessToken());
        $this->assertTrue($settings->hasToken());
    }

    public function test_the_envelope_format_carries_the_estate_v1_marker(): void
    {
        // The read side mirrors the shared cipher's private PREFIX by hand
        // (AniListSettings::TOKEN_ENVELOPE_PREFIX). If the SSOT ever rotates
        // its marker, this pin reddens before the boundary silently starts
        // treating every stored token as legacy plaintext.
        $envelope = $this->envelopeFor(self::PLAIN_TOKEN, $this->keyA);

        $this->assertStringStartsWith('v1:', $envelope);
        $this->assertNotSame(self::PLAIN_TOKEN, $envelope, 'the stored form must not be the token');
        $this->assertStringNotContainsString(self::PLAIN_TOKEN, $envelope);
    }

    public function test_configure_routes_the_whole_document_so_the_plugin_opens_the_envelope(): void
    {
        $logger = new CustodyRecordingLogger();
        $plugin = new AniListPlugin(null, $logger);

        $plugin->configure([
            'enabled' => true,
            'username' => 'animefan',
            'access_token' => $this->envelopeFor(self::PLAIN_TOKEN, $this->keyA),
            'token_encryption_key' => $this->keyA,
        ]);

        $this->assertSame([], $logger->records, 'a key + matching envelope is the healthy path: no warning');

        $settings = $this->readSettings($plugin);
        $this->assertSame(self::PLAIN_TOKEN, $settings->accessToken());
        $this->assertTrue($settings->isConfigured());
    }

    // ------------------------------------------------------------------
    // Arm 2 — envelope with no usable key
    // ------------------------------------------------------------------

    public function test_an_envelope_with_no_key_is_refused_and_never_replayed(): void
    {
        $envelope = $this->envelopeFor(self::PLAIN_TOKEN, $this->keyA);
        $logger = new CustodyRecordingLogger();

        $settings = AniListSettings::fromArray(['access_token' => $envelope], $logger);

        $this->assertNull($settings->accessToken(), 'ciphertext must never surface as a bearer token');
        $this->assertFalse($settings->hasToken());
        $this->assertCount(1, $logger->records);
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertStringContainsString('ciphertext envelope', $logger->records[0]['message']);
        $this->assertStringNotContainsString(
            $envelope,
            json_encode($logger->records, JSON_THROW_ON_ERROR),
            'the refusal is content-free: the envelope itself never reaches the log'
        );
    }

    public function test_the_plugin_reports_unconfigured_on_a_key_blind_envelope(): void
    {
        $logger = new CustodyRecordingLogger();
        $plugin = new AniListPlugin(null, $logger);

        $plugin->configure([
            'enabled' => true,
            'username' => 'animefan',
            'access_token' => $this->envelopeFor(self::PLAIN_TOKEN, $this->keyA),
        ]);

        $this->assertFalse($this->readSettings($plugin)->isConfigured());
        $this->assertCount(1, $logger->records, 'the key-blind boot shape must be loud, never silent');
        $this->assertStringContainsString('NOT replayed', $logger->records[0]['message']);
    }

    // ------------------------------------------------------------------
    // Arm 3 — wrong key / corrupt payload
    // ------------------------------------------------------------------

    public function test_an_envelope_written_under_another_key_is_refused(): void
    {
        $envelope = $this->envelopeFor(self::PLAIN_TOKEN, $this->keyA);

        $settings = AniListSettings::fromArray([
            'access_token' => $envelope,
            'token_encryption_key' => $this->keyB,
        ]);

        $this->assertNull($settings->accessToken(), 'a rotated key must not launder the old row into a credential');
    }

    public function test_a_corrupt_envelope_is_refused_with_the_unopenable_warning(): void
    {
        $logger = new CustodyRecordingLogger();

        $settings = AniListSettings::fromArray([
            'access_token' => 'v1:###not-valid-base64###',
            'token_encryption_key' => $this->keyA,
        ], $logger);

        $this->assertNull($settings->accessToken());
        $this->assertCount(1, $logger->records);
        $this->assertStringContainsString('failed to decrypt', $logger->records[0]['message']);
        $this->assertStringNotContainsString(
            'not-valid-base64',
            json_encode($logger->records, JSON_THROW_ON_ERROR)
        );
    }

    public function test_an_unusable_key_warns_once_per_change_and_leaves_encryption_off(): void
    {
        $logger = new CustodyRecordingLogger();

        // A key that decodes to nothing usable: fromConfig() maps it to null.
        $settings = AniListSettings::fromArray([
            'access_token' => self::PLAIN_TOKEN,
            'token_encryption_key' => 'too-short-to-be-a-key',
        ], $logger);

        $this->assertSame(self::PLAIN_TOKEN, $settings->accessToken(), 'a bad key must not lock out a plaintext token');
        $this->assertCount(1, $logger->records);
        $this->assertStringContainsString('token_encryption_key', $logger->records[0]['message']);
        $this->assertStringNotContainsString(
            'too-short-to-be-a-key',
            json_encode($logger->records, JSON_THROW_ON_ERROR),
            'the rejected key material is named by byte count, never echoed'
        );

        // Per-change, not per-process: a second save warns again.
        AniListSettings::fromArray(['token_encryption_key' => 'still-short'], $logger);
        $this->assertCount(2, $logger->records);
    }

    public function test_nothing_is_warned_when_no_key_is_configured_at_all(): void
    {
        $logger = new CustodyRecordingLogger();

        $settings = AniListSettings::fromArray(['access_token' => self::PLAIN_TOKEN], $logger);

        $this->assertSame(self::PLAIN_TOKEN, $settings->accessToken());
        $this->assertSame([], $logger->records, 'plaintext at rest is the documented default, not a fault');
    }

    // ------------------------------------------------------------------
    // Arm 4 — fail-soft migration
    // ------------------------------------------------------------------

    public function test_a_legacy_plaintext_token_keeps_working_once_a_key_exists(): void
    {
        $logger = new CustodyRecordingLogger();

        $settings = AniListSettings::fromArray([
            'access_token' => self::PLAIN_TOKEN,
            'token_encryption_key' => $this->keyA,
        ], $logger);

        $this->assertSame(
            self::PLAIN_TOKEN,
            $settings->accessToken(),
            'enabling the cipher must not lock out the row that predates it'
        );
        $this->assertSame([], $logger->records);
    }

    public function test_an_opened_envelope_is_judged_on_its_plaintext_not_its_shape(): void
    {
        // The decrypt happens BEFORE the pattern guard, so a ciphertext that
        // opens to a header-splitting value is refused for what it is — and
        // the warning describes the plaintext length, not the envelope's.
        $logger = new CustodyRecordingLogger();

        $settings = AniListSettings::fromArray([
            'access_token' => $this->envelopeFor("ab\ncd", $this->keyA),
            'token_encryption_key' => $this->keyA,
        ], $logger);

        $this->assertNull($settings->accessToken());
        $this->assertCount(1, $logger->records);
        $this->assertStringContainsString('printable ASCII', $logger->records[0]['message']);
        $this->assertSame(['bytes' => 5], $logger->records[0]['context']);
    }

    public function test_a_value_that_merely_starts_like_the_marker_is_custody_bound(): void
    {
        // Documented cost of a marker-based read side (the same trade trakt
        // makes): a plaintext token that happens to begin `v1:` is treated as
        // one of ours and refused without a key, rather than dialed as if it
        // were unmarked. Pinned so the behavior is a decision, not a surprise.
        $settings = AniListSettings::fromArray(['access_token' => 'v1:looks-like-a-token']);

        $this->assertNull($settings->accessToken());
    }

    // ------------------------------------------------------------------
    // Containment — the key never leaves the boundary
    // ------------------------------------------------------------------

    public function test_the_encryption_key_never_reaches_any_projection(): void
    {
        $settings = AniListSettings::fromArray([
            'enabled' => true,
            'username' => 'animefan',
            'access_token' => $this->envelopeFor(self::PLAIN_TOKEN, $this->keyA),
            'token_encryption_key' => $this->keyA,
        ]);

        $this->assertArrayNotHasKey('token_encryption_key', $settings->toSpaArray());
        $this->assertArrayNotHasKey('token_encryption_key', $settings->toArray(true));
        $this->assertStringNotContainsString(
            $this->keyA,
            json_encode($settings->toArray(true), JSON_THROW_ON_ERROR),
            'the key is read to build a cipher and then dropped — it is not settings state'
        );
        $this->assertStringNotContainsString(
            self::PLAIN_TOKEN,
            json_encode($settings->toSpaArray(), JSON_THROW_ON_ERROR),
            'the SPA projection still carries no token value'
        );
    }

    public function test_the_manifest_admits_the_key_as_a_secret_advanced_setting(): void
    {
        $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/plugin.json'), true);
        $this->assertIsArray($decoded);

        // Level-9 narrowing: assertIsArray() above already types $decoded as an
        // array (a second is_array() on it is itself an always-true error), but
        // its VALUES stay mixed — so each hop below is proven by its own
        // is_array() gate before it is indexed.
        $settings = is_array($decoded['settings'] ?? null) ? $decoded['settings'] : [];
        $key = is_array($settings['token_encryption_key'] ?? null) ? $settings['token_encryption_key'] : [];

        $this->assertNotSame(
            [],
            $key,
            'the cipher needs its settings-provided key admitted in the manifest'
        );
        $this->assertTrue(
            ($key['secret'] ?? false) === true,
            'the key is credential-grade: it must be masked like the token'
        );
        $this->assertSame('string', $key['type'] ?? null);
        $this->assertNull($key['default'] ?? null);

        $description = is_string($key['description'] ?? null) ? $key['description'] : '';
        $this->assertNotSame('', $description, 'the new setting needs its one-line dialog sentence');
        $this->assertStringNotContainsString(
            "\n",
            $description,
            'the dialog side stays one line (anilist-063)'
        );
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private function readSettings(AniListPlugin $plugin): AniListSettings
    {
        $settings = (new \ReflectionProperty(AniListPlugin::class, 'settings'))->getValue($plugin);
        $this->assertIsObject($settings);
        $this->assertInstanceOf(AniListSettings::class, $settings);
        /** @var AniListSettings $settings */

        return $settings;
    }
}

/**
 * PSR-3 recording logger (named class, not an anonymous one: the $records
 * surface has to be statically visible to the widened phpstan run — the
 * phlix-anilist-045 discipline this repo's configure suite already follows).
 */
final class CustodyRecordingLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    /**
     * @param mixed $level
     * @param string|\Stringable $message
     * @param array<mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = [
            'level' => is_string($level)
                ? $level
                : throw new \InvalidArgumentException('expected a string LogLevel, got ' . get_debug_type($level)),
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}
