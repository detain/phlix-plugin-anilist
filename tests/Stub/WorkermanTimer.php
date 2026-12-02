<?php

/**
 * Analysis-only stub for the host-supplied Workerman Timer.
 *
 * PHPStan loads this via phpstan.neon bootstrapFiles so the plugin's src/
 * can be analysed at level 9: workerman ships with the host worker runtime
 * (phlix-server), never in this plugin's vendor tree. The mirror follows
 * the host Workerman surface used by this plugin (workerman/workerman
 * src/Timer.php: add(), del(), sleep()) signature-for-signature. The
 * vendor's static surface is init(), repeat(), delay(), signalHandle(),
 * add(), sleep(), del(), delAll() — there is NO remove(); an earlier
 * revision of this stub invented one, and because onDisable()'s call sat
 * in a blanket catch, that fabricated name is exactly how disable came to
 * disarm nothing while PHPStan stayed green (phlix-anilist-002).
 *
 * This file is deliberately NOT composer-autoloaded (tests/Stub/ has no
 * psr-4 mapping); it exists only for the PHPStan process.
 *
 * @see https://github.com/walkor/workerman → src/Timer.php
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Workerman;

class Timer
{
    /**
     * @param array<mixed>|null $args
     */
    public static function add(float $timeInterval, callable $func, ?array $args = [], bool $persistent = true): int
    {
        throw new \LogicException('PHPStan analysis-only stub; never called at runtime.');
    }

    public static function del(int $timerId): bool
    {
        throw new \LogicException('PHPStan analysis-only stub; never called at runtime.');
    }

    public static function sleep(float $delay): void
    {
        throw new \LogicException('PHPStan analysis-only stub; never called at runtime.');
    }
}
