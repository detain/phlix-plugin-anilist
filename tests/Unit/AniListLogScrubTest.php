<?php

/**
 * Log-projection scrub tests for AniListPlugin (phlix-anilist-035, -039).
 *
 * Two boundaries pinned here:
 *
 * 035 — remoteJsonForLog() claimed "json_encode escapes C0 control
 * characters, so the encoded form is log-safe". That is only half true:
 * json_encode leaves DEL (0x7F) raw in its output, and some log consumers
 * treat DEL as a delete command. The projection now runs the encoded form
 * through the shared printableForLog() scrub (control/bidi families + the
 * line-breaking whitespace + the 200-char cap) instead of only capping it.
 *
 * 039 — the "no external ID found for media item" debug line logged the
 * raw filesystem-derived item name while every remote field got the scrub.
 * It now goes through printableForLog() too.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListPlugin;
use PHPUnit\Framework\TestCase;

final class AniListLogScrubTest extends TestCase
{
    /**
     * phlix-anilist-035: DEL survives json_encode raw — the projection must
     * still strip it while keeping the JSON shape recognizable.
     */
    public function testRemoteJsonProjectionStripsTheDelByteThatJsonEncodeLetsThrough(): void
    {
        $projected = self::invokeString('remoteJsonForLog', ['x' => "a\x7Fb"]);

        self::assertStringNotContainsString("\x7F", $projected, 'raw DEL must never reach the log stream');
        self::assertStringContainsString('"x"', $projected, 'the JSON projection shape must survive the scrub');
        self::assertSame('{"x":"ab"}', $projected);
    }

    /**
     * The scrub works on the ENCODED form: json's two-character \u escapes
     * for other control characters are text, not control bytes, and must be
     * preserved verbatim by the pattern (which matches real C0/C1/bidi
     * characters only).
     */
    public function testRemoteJsonProjectionKeepsTheUnicodeEscapeTextIntact(): void
    {
        $projected = self::invokeString('remoteJsonForLog', ['x' => "a\x1bb"]);

        self::assertStringContainsString('\u001b', $projected, 'escaped control text is the safe log form — keep it');
        self::assertStringNotContainsString("\x1B", $projected, 'the raw ESC byte must not be present');
    }

    /**
     * An unserializable value stays a named placeholder — and the placeholder
     * itself passes through the scrub unchanged.
     */
    public function testRemoteJsonProjectionNamesUnserializableValues(): void
    {
        self::assertSame('(unserializable)', self::invokeString('remoteJsonForLog', ['x' => INF]));
    }

    /**
     * The flood axis: whatever survives the scrub is still capped, with the
     * cut marked.
     */
    public function testRemoteJsonProjectionCapsTheBoundedLength(): void
    {
        $projected = self::invokeString('remoteJsonForLog', ['x' => str_repeat('a', 300)]);

        self::assertSame(211, mb_strlen($projected), '200-char ceiling + the 11-char truncation marker');
        self::assertStringEndsWith('[truncated]', $projected);
    }

    /**
     * printableForLog() is THE shared single-line projector: DEL stripped,
     * the line-breaking tab/LF/CR collapsed out, nothing else touched.
     */
    public function testPrintableForLogStripsControlBytesAndLineBreakingWhitespace(): void
    {
        self::assertSame('evi', self::invokeStatic('printableForLog', "\x7Fe\nv\ti\r"));
        self::assertSame('keep me', self::invokeStatic('printableForLog', 'keep me'));
    }

    /**
     * usernameForLog() delegates to the shared projector — its documented
     * posture (scrub + line-break strip + cap) is exactly printableForLog.
     */
    public function testUsernameForLogBehavesIdenticallyToTheSharedProjector(): void
    {
        $dirty = "admin\x7F\nname\tx";

        self::assertSame(
            self::invokeStatic('printableForLog', $dirty),
            self::invokeStatic('usernameForLog', $dirty)
        );
    }

    /**
     * phlix-anilist-039 structural law: the no-external-ID debug line sends
     * the item name through the projector; the raw pass-through is gone.
     */
    public function testTheNoExternalIdLogSiteProjectsTheItemName(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/AniListPlugin.php');

        self::assertStringContainsString(
            "'name' => self::printableForLog(\$mediaItem->name),",
            $source,
            'the filesystem-derived name must be projected before logging'
        );
        self::assertStringNotContainsString(
            "'name' => \$mediaItem->name,",
            $source,
            'no log context may carry the raw media item name'
        );
    }

    /**
     * Structural belt for 035: remoteJsonForLog's body routes through the
     * shared projector, not the raw cap.
     */
    public function testRemoteJsonProjectionBodyRoutesThroughTheSharedProjector(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/src/AniListPlugin.php');

        $located = preg_match(
            '/private static function remoteJsonForLog\(array \$value\): string\s*\{(.*?)\n    \}/s',
            $source,
            $match
        );
        if ($located !== 1) {
            self::fail('the projection method body must be locatable');
        }
        self::assertStringContainsString('self::printableForLog(', $match[1]);
        self::assertStringNotContainsString('self::boundedForLog(', $match[1]);
    }

    /**
     * Invoke a private static projector on AniListPlugin.
     *
     * @param mixed ...$args
     *
     * @return mixed
     */
    private static function invokeStatic(string $method, mixed ...$args): mixed
    {
        $ref = new \ReflectionMethod(AniListPlugin::class, $method);
        $ref->setAccessible(true);

        return $ref->invoke(null, ...$args);
    }

    /**
     * Reflection seam for projections that are declared to return a string:
     * fail loudly when the seam is pointed at the wrong shape.
     */
    private static function invokeString(string $method, mixed ...$args): string
    {
        $value = self::invokeStatic($method, ...$args);
        if (!is_string($value)) {
            self::fail(sprintf('%s() must return a string, got %s', $method, get_debug_type($value)));
        }

        return $value;
    }
}
