<?php

/**
 * Manifest honesty and surface-truth consequence tests (minors batch W-min8).
 *
 * Covers M-ANILIST-05 (.gitignore no longer contradicts the tracked-lock
 * audit gate), 07 (ext-mbstring declared for the live mb_substr call),
 * 16a (host-supplied workerman transport declared via suggest, NOT require),
 * 18a (shared constraint out of the ^0.21 caret trap), 18b (the setFavorite
 * bool-lie is gone), 18c (src-unused public wrappers annotated as retained
 * client API), and 19 (every test file's namespace complies with the
 * composer.json autoload-dev PSR-4 map).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListApi;
use Phlix\Plugins\Metadata\AniList\HttpClientInterface;
use PHPUnit\Framework\TestCase;

final class AniListManifestTruthTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function composerJson(): array
    {
        $decoded = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }

    // ---------------------------------------------------------------
    // M-ANILIST-05 — the ignore/gate contradiction
    // ---------------------------------------------------------------

    public function testGitignoreNoLongerIgnoresTheCommittedLock(): void
    {
        $gitignore = (string) file_get_contents(dirname(__DIR__, 2) . '/.gitignore');

        $this->assertStringNotContainsString(
            '/composer.lock',
            $gitignore,
            'the S440 --locked audit (and testTheCommittedLockExists) depend on the tracked lock; an ignore entry is a git rm --cached trap'
        );
        $this->assertFileExists(dirname(__DIR__, 2) . '/composer.lock');
    }

    // ---------------------------------------------------------------
    // M-ANILIST-07 + M-ANILIST-16a + M-ANILIST-18a — composer.json truth
    // ---------------------------------------------------------------

    public function testMbstringIsDeclaredForTheLiveMbSubstrCall(): void
    {
        $require = $this->composerJson()['require'] ?? null;
        if (!is_array($require)) {
            $this->fail('the composer manifest must carry a require section');
        }

        $this->assertArrayHasKey('ext-mbstring', $require);
        $this->assertStringContainsString('mb_substr(', (string) file_get_contents(dirname(__DIR__, 2) . '/src/AniListPlugin.php'));
    }

    public function testTheWorkermanTransportIsSuggestedNotRequired(): void
    {
        $manifest = $this->composerJson();

        $suggest = $manifest['suggest'] ?? null;
        if (!is_array($suggest)) {
            $this->fail('the host-supplied transport must be declared via suggest');
        }

        $this->assertArrayHasKey('workerman/http-client', $suggest);

        foreach (['require', 'require-dev'] as $section) {
            $sectionMap = $manifest[$section] ?? null;
            if (!is_array($sectionMap)) {
                $this->fail("the composer manifest must carry a {$section} section");
            }

            $keys = [];
            foreach ($sectionMap as $key => $constraint) {
                $keys[] = (string) $key;
            }

            $this->assertStringNotContainsString('workerman', implode('', $keys), "$section must not require the host-supplied transport — standalone installs/CI resolve it from the phlix host only");
        }
    }

    public function testTheSharedConstraintLeftTheCaret021Trap(): void
    {
        $require = $this->composerJson()['require'] ?? null;
        if (!is_array($require)) {
            $this->fail('the composer manifest must carry a require section');
        }

        $this->assertArrayHasKey('detain/phlix-shared', $require);
        $this->assertNotSame('^0.21.0', $require['detain/phlix-shared'] ?? null);

        $lock = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.lock'), true);
        if (!is_array($lock)) {
            $this->fail('composer.lock must decode to an array');
        }

        $packages = $lock['packages'] ?? null;
        if (!is_array($packages)) {
            $this->fail('composer.lock must carry a packages section');
        }

        foreach ($packages as $package) {
            if (!is_array($package)) {
                $this->fail('each locked package entry must be an array');
            }

            if (($package['name'] ?? null) === 'detain/phlix-shared') {
                $this->assertSame('v0.54.0', $package['version'] ?? null, 'the tracked lock must carry the estate-current shared era');
            }
        }
    }

    // ---------------------------------------------------------------
    // M-ANILIST-18b — the directional bool-lie surface is gone
    // ---------------------------------------------------------------

    public function testTheApiExposesToggleNotTheLie(): void
    {
        $this->assertFalse(method_exists(AniListApi::class, 'setFavorite'));

        $toggle = new \ReflectionMethod(AniListApi::class, 'toggleFavorite');
        $directionArms = array_values(array_filter(
            $toggle->getParameters(),
            static fn (\ReflectionParameter $parameter): bool => (string) $parameter->getType() === 'bool'
        ));
        $this->assertSame([], $directionArms, 'the inert direction bool must not come back');
        $this->assertSame(
            ['mediaId', 'mediaType'],
            array_map(
                static fn (\ReflectionParameter $parameter): string => $parameter->getName(),
                $toggle->getParameters()
            ),
            'upstream routes an id plus the explicit ANIME/MANGA discriminator '
            . '(no mediaId argument exists) and nothing else'
        );
    }

    // ---------------------------------------------------------------
    // M-ANILIST-18c — src-unused public wrappers are annotated
    // ---------------------------------------------------------------

    public function testRetainedPublicApiWrappersAreAnnotated(): void
    {
        $apiSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/AniListApi.php');
        $ifaceSrc = (string) file_get_contents(dirname(__DIR__, 2) . '/src/HttpClientInterface.php');

        $this->assertGreaterThanOrEqual(6, substr_count($apiSrc, 'Retained as public client API'));
        $this->assertStringContainsString('Retained as public client API', $ifaceSrc);
    }

    // ---------------------------------------------------------------
    // M-ANILIST-19 — every test file complies with the PSR-4 map
    // ---------------------------------------------------------------

    public function testEveryTestFileNamespaceMatchesTheAutoloadDevMap(): void
    {
        $expected = 'Phlix\\Tests\\Unit\\Plugins\\Metadata\\AniList';

        $files = glob(dirname(__DIR__) . '/Unit/*.php');
        $this->assertIsArray($files);

        foreach ($files as $file) {
            if (basename($file) === 'bootstrap.php' || preg_match('/Test\.php$/', $file) !== 1) {
                continue;
            }

            $src = (string) file_get_contents($file);
            $this->assertMatchesRegularExpression(
                '/^namespace ' . preg_quote($expected, '/') . ';$/m',
                $src,
                basename($file) . ' deviates from the composer autoload-dev PSR-4 map; under optimize-autoloader it would be unreachable'
            );
        }
    }
}
