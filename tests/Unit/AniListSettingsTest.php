<?php

/**
 * AniList Settings Test.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListSettings;
use PHPUnit\Framework\TestCase;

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
}
