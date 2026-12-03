<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListPlugin;
use Phlix\Plugins\Metadata\AniList\AniListSettings;
use PHPUnit\Framework\TestCase;

/**
 * Consequence tests for `sync_interval_minutes`.
 *
 * ## The defect
 *
 * The value was parsed into {@see AniListSettings::$syncIntervalMinutes} and then
 * IGNORED: `schedulePeriodicSync()` armed its timer with the hardcoded
 * `SYNC_INTERVAL_SEC = 3600` constant, so changing the interval in the admin UI
 * did nothing while the help text advertised it as working.
 */
final class AniListSyncIntervalTest extends TestCase
{
    private function resolve(int $minutes): int
    {
        $settings = new AniListSettings(
            accessToken: 'a',
            username: 'u',
            syncIntervalMinutes: $minutes,
        );

        $pluginClass = new \ReflectionClass(AniListPlugin::class);
        $ref = new \ReflectionClass(new class extends AniListPlugin {
            public function __construct()
            {
                // skip the real constructor: collaborators are seated per test
            }

            protected function budgetSlotPath(): ?string
            {
                return null; // ledger-off venue: pacing is pinned by the fake-clock
            }
        });
        /** @var AniListPlugin $plugin */
        $plugin = $ref->newInstanceWithoutConstructor();

        $prop = $pluginClass->getProperty('settings');
        $prop->setAccessible(true);
        $prop->setValue($plugin, $settings);

        $m = $ref->getMethod('syncIntervalSeconds');
        $m->setAccessible(true);

        /** @var int $seconds */
        $seconds = $m->invoke($plugin);

        return $seconds;
    }

    public function test_configured_interval_is_honoured(): void
    {
        $this->assertSame(15 * 60, $this->resolve(15));
        $this->assertSame(240 * 60, $this->resolve(240));
    }

    public function test_non_positive_interval_clamps_to_the_one_minute_floor(): void
    {
        // phlix-anilist-003/-029: a sub-one-minute value used to silently fall
        // back to a default hour while the prose promised a "one-minute floor".
        // The clamp IS the prose now: 1 minute or below syncs at the fastest
        // legal interval, and no representable value ever arms a zero-second
        // runaway timer.
        $this->assertSame(60, $this->resolve(0));
        $this->assertSame(60, $this->resolve(-1));
        $this->assertSame(60, $this->resolve(\PHP_INT_MIN));
    }

    public function test_huge_interval_clamps_to_the_year_ceiling(): void
    {
        // phlix-anilist-003 regression pin: PHP_INT_MAX * 60 overflowed to
        // float and the int return type threw a TypeError from onEnable inside
        // every forked worker — a persisted number could crash-loop host boot.
        // The boundary clamp admits at most 525600 minutes (one year); the
        // timer site re-clamps, so even this direct-constructed outlier
        // resolves to a finite int seconds value instead of throwing.
        $this->assertSame(525600 * 60, $this->resolve(\PHP_INT_MAX));
        $this->assertSame(31536000, $this->resolve(\PHP_INT_MAX));
    }

    /**
     * CONSEQUENCE: the timer call site must use the resolved value. A correct
     * resolver that nothing calls is the original defect's exact shape.
     * (w06L5 rotated this pin from the raw Timer::add call site to the
     * protected addRepeatingTimer seam the arming now flows through; the
     * behavioral proof of the same law — an armed spy timer carries 900s for
     * a 15-minute setting — lives in AniListPeriodicSyncTest.)
     */
    public function test_timer_uses_the_resolved_interval_not_the_constant(): void
    {
        $src = file_get_contents(__DIR__ . '/../../src/AniListPlugin.php');
        $this->assertIsString($src);

        $this->assertMatchesRegularExpression(
            '/addRepeatingTimer\(\s*\$this->syncIntervalSeconds\(\)/',
            $src,
            'arming must flow the resolved interval through the timer seam'
        );
        $this->assertStringContainsString('Timer::add($intervalSeconds', $src);
        $this->assertStringNotContainsString('Timer::add(self::SYNC_INTERVAL_SEC', $src);
    }
}
