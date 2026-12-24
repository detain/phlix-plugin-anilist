<?php

/**
 * AniList Settings Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListPlugin;
use Phlix\Plugins\Metadata\AniList\AniListSettings;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class AniListSettingsTest extends TestCase
{
    public function testDefaultValues(): void
    {
        $settings = new AniListSettings();

        $this->assertNull($settings->accessToken());
        $this->assertSame('', $settings->username);
        $this->assertTrue($settings->syncEnabled);
        $this->assertSame(60, $settings->syncIntervalMinutes);
        $this->assertTrue($settings->autoMatch);
        // phlix-anilist-028: master toggle keeps the configure() fail-closed
        // law — an absent 'enabled' means disabled.
        $this->assertFalse($settings->enabled);
    }

    public function testFromArray(): void
    {
        $data = [
            'enabled' => true,
            'access_token' => 'test-token-123',
            'username' => 'testuser',
            'sync_enabled' => false,
            'sync_interval_minutes' => 120,
            'auto_match' => false,
        ];

        $settings = AniListSettings::fromArray($data);

        $this->assertSame('test-token-123', $settings->accessToken());
        $this->assertSame('testuser', $settings->username);
        $this->assertFalse($settings->syncEnabled);
        $this->assertSame(120, $settings->syncIntervalMinutes);
        $this->assertFalse($settings->autoMatch);
        $this->assertTrue($settings->enabled);
    }

    public function testFromArrayWithMissingKeys(): void
    {
        $data = [
            'username' => 'testuser',
        ];

        $settings = AniListSettings::fromArray($data);

        $this->assertNull($settings->accessToken());
        $this->assertSame('testuser', $settings->username);
        $this->assertTrue($settings->syncEnabled);
        $this->assertSame(60, $settings->syncIntervalMinutes);
        $this->assertTrue($settings->autoMatch);
    }

    public function testFromArrayClampsSyncIntervalMinutes(): void
    {
        // phlix-anilist-003: the parse boundary must never hand the timer
        // arithmetic an unclamped int. Below the floor clamps UP to 1 minute;
        // above the ceiling clamps DOWN to 525600 (one year). Both arms fail
        // CEILED inside the boot-safe path — fromArray must not throw on a
        // persisted blob, or every forked worker crash-loops at enable.
        $this->assertSame(1, AniListSettings::fromArray(['sync_interval_minutes' => 0])->syncIntervalMinutes);
        $this->assertSame(1, AniListSettings::fromArray(['sync_interval_minutes' => -1])->syncIntervalMinutes);
        $this->assertSame(
            1,
            AniListSettings::fromArray(['sync_interval_minutes' => \PHP_INT_MIN])->syncIntervalMinutes
        );
        $this->assertSame(
            AniListSettings::MAX_SYNC_INTERVAL_MINUTES,
            AniListSettings::fromArray(['sync_interval_minutes' => \PHP_INT_MAX])->syncIntervalMinutes
        );
        $this->assertSame(525600, AniListSettings::MAX_SYNC_INTERVAL_MINUTES);

        // In-range values and the type-fallback default are untouched.
        $this->assertSame(120, AniListSettings::fromArray(['sync_interval_minutes' => 120])->syncIntervalMinutes);
        $this->assertSame(60, AniListSettings::fromArray([])->syncIntervalMinutes);
        $this->assertSame(60, AniListSettings::fromArray(['sync_interval_minutes' => null])->syncIntervalMinutes);
        $this->assertSame(60, AniListSettings::fromArray(['sync_interval_minutes' => '60'])->syncIntervalMinutes);
        $this->assertSame(60, AniListSettings::DEFAULT_SYNC_INTERVAL_MINUTES);
    }

    public function testSyncIntervalClampIsTotal(): void
    {
        $this->assertSame(1, AniListSettings::clampSyncIntervalMinutes(\PHP_INT_MIN));
        $this->assertSame(1, AniListSettings::clampSyncIntervalMinutes(0));
        $this->assertSame(60, AniListSettings::clampSyncIntervalMinutes(60));
        $this->assertSame(525600, AniListSettings::clampSyncIntervalMinutes(525600));
        $this->assertSame(525600, AniListSettings::clampSyncIntervalMinutes(\PHP_INT_MAX));

        // The seconds product the timer arms with must fit in an int on every
        // supported arch — this is the arithmetic that used to overflow.
        $this->assertSame(31536000, AniListSettings::clampSyncIntervalMinutes(\PHP_INT_MAX) * 60);
    }

    public function testSyncIntervalRoundTripThroughArrayStaysStable(): void
    {
        // A clamped value re-parsed from the export shape must stay put:
        // toArray emits the clamped minute count, so fromArray is idempotent
        // on its own output.
        $clamped = AniListSettings::fromArray(['sync_interval_minutes' => \PHP_INT_MAX]);

        $this->assertSame(
            $clamped->syncIntervalMinutes,
            AniListSettings::fromArray($clamped->toArray())->syncIntervalMinutes
        );
    }

    public function testToArray(): void
    {
        $settings = new AniListSettings(
            accessToken: 'token-abc',
            username: 'animefan',
            syncEnabled: false,
            syncIntervalMinutes: 30,
            autoMatch: false,
            enabled: true,
        );

        // M-ANILIST-11 custody law: the general shape omits the bearer token
        // unless the caller explicitly asks for the persisted shape.
        $array = $settings->toArray(true);

        $this->assertSame('token-abc', $array['access_token']);
        $this->assertArrayNotHasKey('access_token', $settings->toArray());
        $this->assertSame('animefan', $array['username']);
        $this->assertFalse($array['sync_enabled']);
        $this->assertSame(30, $array['sync_interval_minutes']);
        $this->assertFalse($array['auto_match']);
        // phlix-anilist-028: the master toggle is part of the complete shape
        // in BOTH arms — it is not a secret, so even the default export carries it.
        $this->assertTrue($array['enabled']);
        $this->assertTrue($settings->toArray()['enabled']);
    }

    public function testEnabledMasterToggleRoundTrips(): void
    {
        // phlix-anilist-028: configure() reads $settings['enabled']; a
        // round-trip through the export shape used to drop the key and
        // silently reset the master toggle. It must now survive intact.
        $enabled = AniListSettings::fromArray(['enabled' => true, 'username' => 'animefan']);

        $this->assertTrue(AniListSettings::fromArray($enabled->toArray(true))->enabled);
        $this->assertTrue(AniListSettings::fromArray($enabled->toArray())->enabled);
        $this->assertSame($enabled->toArray(true), AniListSettings::fromArray($enabled->toArray(true))->toArray(true));

        // Fail-closed both directions: literal false stays false through the
        // round-trip, and a missing/garbage 'enabled' never becomes enabled.
        $disabled = AniListSettings::fromArray(['enabled' => false, 'username' => 'animefan']);
        $this->assertFalse(AniListSettings::fromArray($disabled->toArray(true))->enabled);
        $this->assertFalse(AniListSettings::fromArray(['enabled' => 'yes'])->enabled);
    }

    public function testToSpaArrayRedactsToken(): void
    {
        $settings = new AniListSettings(
            accessToken: 'secret-token',
            username: 'testuser',
        );

        $spa = $settings->toSpaArray();

        $this->assertArrayNotHasKey('access_token', $spa);
        $this->assertSame('testuser', $spa['username']);
        $this->assertTrue($spa['has_token']);
        // phlix-anilist-011: the master toggle is part of the projection so
        // the SPA can tell "disabled" from "enabled-but-unconfigured". A
        // default-built object is disabled by the fail-closed law.
        $this->assertArrayHasKey('enabled', $spa);
        $this->assertFalse($spa['enabled']);

        $on = new AniListSettings(accessToken: 'secret-token', username: 'testuser', enabled: true);
        $this->assertTrue($on->toSpaArray()['enabled']);
    }

    public function testIsEnabledAccessor(): void
    {
        // phlix-anilist-042: isEnabled() is the single read-path for the
        // master toggle law — literal true only, everything else disabled.
        $this->assertTrue(AniListSettings::fromArray(['enabled' => true])->isEnabled());
        $this->assertFalse(AniListSettings::fromArray(['enabled' => false])->isEnabled());
        $this->assertFalse(AniListSettings::fromArray(['enabled' => 'yes'])->isEnabled());
        $this->assertFalse(AniListSettings::fromArray([])->isEnabled());
        $this->assertFalse((new AniListSettings())->isEnabled());
    }

    public function testConfigureReadsEnabledFromTheParsedSettingsObject(): void
    {
        // phlix-anilist-042: configure() must take the toggle back from the
        // parsed AniListSettings (isEnabled()), not re-parse the raw array —
        // the projection is the observable seam for that law.
        $plugin = new AniListPlugin();

        $plugin->configure(['enabled' => true, 'username' => 'animefan']);
        $this->assertTrue($plugin->getSettings()->isEnabled());
        $this->assertTrue($plugin->getSettingsForSpa()['enabled']);

        // A non-bool stays fail-closed through the same single law.
        $plugin->configure(['enabled' => 'yes', 'username' => 'animefan']);
        $this->assertFalse($plugin->getSettings()->isEnabled());
        $this->assertFalse($plugin->getSettingsForSpa()['enabled']);
    }

    public function testHasToken(): void
    {
        $settingsWithToken = new AniListSettings(accessToken: 'token-123');
        $settingsWithoutToken = new AniListSettings();
        $settingsWithEmptyToken = new AniListSettings(accessToken: '');

        $this->assertTrue($settingsWithToken->hasToken());
        $this->assertFalse($settingsWithoutToken->hasToken());
        $this->assertFalse($settingsWithEmptyToken->hasToken());
    }

    public function testIsConfigured(): void
    {
        $fullyConfigured = new AniListSettings(
            accessToken: 'token-123',
            username: 'testuser',
        );

        $noToken = new AniListSettings(
            accessToken: null,
            username: 'testuser',
        );

        $noUsername = new AniListSettings(
            accessToken: 'token-123',
            username: '',
        );

        $this->assertTrue($fullyConfigured->isConfigured());
        $this->assertFalse($noToken->isConfigured());
        $this->assertFalse($noUsername->isConfigured());
    }

    public function testConstructorRefusesTokenWithOnlyATrailingNewline(): void
    {
        // ANL-3: PCRE `$` matches before a final "\n"; the token pattern is
        // `\z`-anchored so a lone trailing LF cannot ride into the header.
        $this->assertFalse(AniListSettings::isWellFormedToken("token-123\n"));

        $this->expectException(\InvalidArgumentException::class);

        new AniListSettings(accessToken: "token-123\n");
    }

    public function testFromArrayStillTrimsATrailingNewlinePaste(): void
    {
        // The parse boundary trims before the (now stricter) check, so the
        // common paste shape keeps round-tripping as a clean token.
        $settings = AniListSettings::fromArray(['access_token' => "token-123\n"]);

        $this->assertSame('token-123', $settings->accessToken());
    }

    /**
     * A content-free PSR-3 recorder for the boundary warnings. Declared
     * inline (anonymous class) so this test file stays load-order
     * independent of the sibling suites' own loggers.
     *
     * @return AbstractLogger&object{records: list<array{level: string, message: string, context: array<mixed>}>}
     */
    private function newRecordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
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
                    'level' => is_string($level) ? $level : throw new \InvalidArgumentException('expected a string LogLevel, got ' . get_debug_type($level)),
                    'message' => (string) $message,
                    'context' => $context,
                ];
            }
        };
    }

    public function testDirtyTokenRefusalWarnsOnceAtTheBoundary(): void
    {
        // phlix-anilist-024: a dirty paste that survives the trim fails
        // closed to "no token" — the admin UI still shows the pasted value,
        // so the refusal must be loud in the log exactly once per change.
        $logger = $this->newRecordingLogger();

        $settings = AniListSettings::fromArray(['access_token' => "ab\ncd"], $logger);

        $this->assertNull($settings->accessToken());
        $this->assertCount(1, $logger->records);
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertStringContainsString('access_token', $logger->records[0]['message']);
    }

    public function testDirtyTokenWarningNeverEchoesTheRawValue(): void
    {
        // The refused value is a bearer secret and a log-injection
        // primitive: only its byte length may surface in the log.
        $logger = $this->newRecordingLogger();
        $secret = "sEcReTtOkEn\x1b[31m\n";

        AniListSettings::fromArray(['access_token' => $secret], $logger);

        $this->assertCount(1, $logger->records);
        $rendered = json_encode($logger->records[0], JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('sEcReTtOkEn', $rendered);
        $this->assertStringNotContainsString("\x1b", $rendered);
        $this->assertSame(['bytes' => strlen(trim($secret))], $logger->records[0]['context']);
    }

    public function testCleanTokenAndBlankTokenLogNothing(): void
    {
        $logger = $this->newRecordingLogger();

        AniListSettings::fromArray(['access_token' => "tok-clean\n"], $logger);
        AniListSettings::fromArray(['access_token' => ''], $logger);
        AniListSettings::fromArray(['access_token' => '   '], $logger);
        AniListSettings::fromArray(['access_token' => null], $logger);
        AniListSettings::fromArray([], $logger);

        // Accepted values and the documented "no token" shapes (absent,
        // null, blank) are silent: only a refused seemingly-present value
        // warns.
        $this->assertSame([], $logger->records);
    }

    public function testNonStringTokenWarnsAndReportsItsType(): void
    {
        $logger = $this->newRecordingLogger();

        $settings = AniListSettings::fromArray(['access_token' => 12345], $logger);

        $this->assertNull($settings->accessToken());
        $this->assertCount(1, $logger->records);
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertStringContainsString('expected a string', $logger->records[0]['message']);
        $this->assertSame(['type' => 'int'], $logger->records[0]['context']);
    }

    public function testDirtyUsernameRefusalWarnsOnceAtTheBoundary(): void
    {
        $logger = $this->newRecordingLogger();

        $settings = AniListSettings::fromArray(['username' => "me\nyou"], $logger);

        $this->assertSame('', $settings->username);
        $this->assertCount(1, $logger->records);
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertStringContainsString('username', $logger->records[0]['message']);
        $this->assertStringNotContainsString('you', json_encode($logger->records[0], JSON_THROW_ON_ERROR));
    }

    public function testNonStringUsernameWarnsAndReportsItsType(): void
    {
        $logger = $this->newRecordingLogger();

        $settings = AniListSettings::fromArray(['username' => ['array-handle']], $logger);

        $this->assertSame('', $settings->username);
        $this->assertCount(1, $logger->records);
        $this->assertStringContainsString('expected a string', $logger->records[0]['message']);
        $this->assertSame(['type' => 'array'], $logger->records[0]['context']);
    }

    public function testCleanAndBlankUsernamesLogNothing(): void
    {
        $logger = $this->newRecordingLogger();

        AniListSettings::fromArray(['username' => "handle-9\n"], $logger);
        AniListSettings::fromArray(['username' => ''], $logger);
        AniListSettings::fromArray(['username' => null], $logger);
        AniListSettings::fromArray([], $logger);

        $this->assertSame([], $logger->records);
    }

    public function testWarningsArePerParseCallNotProcessWide(): void
    {
        // Once PER CHANGE, not once per process: two settings changes
        // through the same (resident) logger warn twice, so a later save
        // can never be silenced by an earlier refusal.
        $logger = $this->newRecordingLogger();

        AniListSettings::fromArray(['access_token' => "ab\ncd"], $logger);
        AniListSettings::fromArray(['access_token' => "ab\ncd"], $logger);

        $this->assertCount(2, $logger->records);
    }

    public function testDirtyValuesWithoutALoggerStillFailClosedSilently(): void
    {
        // Back-compat: the logger is optional; callers that pass none
        // (per-request re-parses) keep the exact pre-024 parse behavior.
        $settings = AniListSettings::fromArray(['access_token' => "ab\ncd", 'username' => "me\nyou"]);

        $this->assertNull($settings->accessToken());
        $this->assertSame('', $settings->username);
    }

    public function testPluginConfigureRoutesParseWarningsThroughItsLogger(): void
    {
        // The wiring itself: configure() hands its logger to fromArray, so
        // an admin save with a dirty token produces the boundary warning.
        $logger = $this->newRecordingLogger();
        $plugin = new AniListPlugin(null, $logger);

        $plugin->configure(['access_token' => "ab\ncd"]);

        $this->assertCount(1, $logger->records);
        $this->assertSame('warning', $logger->records[0]['level']);
        $this->assertStringContainsString('access_token', $logger->records[0]['message']);
    }
}
