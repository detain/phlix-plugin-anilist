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
 * Extended by S-anilist-029 (anilist-013): a release-side tripwire pinning
 * the CHANGELOG's one machine-readable statement of the phlix-shared pin
 * against composer.json, so the prose can never drift from the manifest the
 * way the "pin left at ^0.54.0 by design" bullet drifted from the ^0.60.0
 * re-pin (6a29ebf) unnoticed.
 *
 * Extended by S-anilist-034 (anilist-063 + anilist-066): the README
 * settings table is pinned to plugin.json row by row — every row's
 * type/required/secret/tier/default must echo the manifest — and the
 * anilist-063 dialog-relation wording (the manifest carries the one-line
 * purpose sentences the admin dialog renders; the README carries the full
 * operator lore) is stated, honoured by both surfaces, and cannot revert
 * to the old "these descriptions mirror" claim without reddening the
 * suite. The drift the table's own prose promised to prevent was
 * otherwise unpinned.
 *
 * Extended by S-anilist-038 (anilist-021): the phlix_min_server_version floor
 * is raised to 1.2.4 — the first server release that can carry the metadata
 * reverse-lookup hook bfd4af98 (measured 2026-12-28: no tag through v1.2.3
 * carries it; it is an ancestor of server master, so the next tag >= 1.2.4
 * does) — and the floor rationale, its README parity, and the decorative
 * posture of the ^0.60.0 phlix-shared pin are annotated and pinned below, so
 * a future floor move must move plugin.json, the README and this guard in one
 * commit instead of drifting silently the way the old 1.2.0 pin did.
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
                $this->assertSame('v0.60.0', $package['version'] ?? null, 'the tracked lock must carry the estate-current shared era');
            }
        }
    }

    // ---------------------------------------------------------------
    // S-anilist-029 (anilist-013) — CHANGELOG-stated shared pin equals composer.json
    // ---------------------------------------------------------------

    public function testTheChangelogStatedSharedPinMatchesComposer(): void
    {
        $changelog = (string) file_get_contents(dirname(__DIR__, 2) . '/CHANGELOG.md');

        // The one machine-readable current statement of the pin; historical
        // prose (^0.52.0 / ^0.54.0 bullets) stays verbatim and never matches
        // this exact form.
        $count = preg_match_all(
            '/^ *CHANGELOG-stated pin: `detain\/phlix-shared: (\^[^`]+)`$/m',
            $changelog,
            $hits
        );

        $this->assertSame(
            1,
            $count,
            'CHANGELOG.md must carry exactly one `CHANGELOG-stated pin:` line for detain/phlix-shared — the forward-correction entry that owns it'
        );

        $stated = $hits[1][0];
        $require = $this->composerJson()['require'] ?? null;
        if (!is_array($require)) {
            $this->fail('the composer manifest must carry a require section');
        }

        $this->assertSame(
            $require['detain/phlix-shared'] ?? null,
            $stated,
            'the CHANGELOG-stated phlix-shared pin has drifted from composer.json — re-pin waves must rotate the CHANGELOG-stated pin line in the same commit (anilist-013 tripwire)'
        );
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

    // ---------------------------------------------------------------
    // S-anilist-034 (anilist-063 + anilist-066) — README settings
    // table vs plugin.json full drift guard
    // ---------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function pluginJsonSettings(): array
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/plugin.json'), true);
        $this->assertIsArray($manifest);

        $settings = $manifest['settings'] ?? null;
        $this->assertIsArray($settings, 'plugin.json must carry a settings section');

        return $settings;
    }

    /**
     * Parse every README settings-table row: key => [type, required, secret, tier, default]
     * with the backtick wrappers already stripped off tier/default.
     *
     * @return array<string, array<int, string>>
     */
    private function readmeSettingsTableRows(): array
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');

        $rows = [];
        $matchedLines = 0;
        foreach (explode("\n", $readme) as $line) {
            if (preg_match('/^\| `([a-z_]+)` \|/', $line, $m) !== 1) {
                continue;
            }
            $matchedLines++;

            $cells = array_map('trim', explode('|', $line));
            // ['', 0] `key` [1] type [2] required [3] secret [4] `tier` [5] `default` [6] ''
            $rows[$m[1]] = [$cells[2], $cells[3], $cells[4], trim($cells[5], '`'), trim($cells[6], '`')];
        }

        $this->assertNotEmpty($rows, 'the README settings table was not parsed at all — row format changed?');
        $this->assertSame(
            $matchedLines,
            count($rows),
            'the README settings table carries duplicate rows for the same setting key — the parser keys'
            . ' by name, so a second row silently hides the first and "every row is checked" stops being'
            . ' true; delete the stale duplicate (anilist-066)'
        );

        return $rows;
    }

    private function renderManifestDefault(mixed $default): string
    {
        if ($default === null) {
            return 'null';
        }

        if (is_bool($default)) {
            return $default ? 'true' : 'false';
        }

        if (is_int($default) || is_float($default)) {
            return (string) $default;
        }

        if (is_string($default)) {
            return '"' . $default . '"';
        }

        $this->fail('plugin.json carries a default this guard cannot render: ' . get_debug_type($default));
    }

    public function testEveryReadmeSettingsTableRowMatchesTheManifest(): void
    {
        $settings = $this->pluginJsonSettings();
        $rows = $this->readmeSettingsTableRows();

        $this->assertSame(
            array_keys($settings),
            array_keys($rows),
            'the README settings table and plugin.json.settings no longer cover the same keys in the'
            . ' same order — a setting was added, renamed or reordered on one surface only (anilist-066)'
        );

        foreach ($settings as $key => $entry) {
            $this->assertIsArray($entry, "manifest setting {$key} must be an object");

            [$type, $required, $secret, $tier, $default] = $rows[$key];

            $entryType = $entry['type'] ?? '';
            $this->assertIsString($entryType, "plugin.json.settings.{$key}.type must be a string");
            $this->assertSame(
                $entryType,
                $type,
                "README table row `{$key}` type column drifted from plugin.json.settings.{$key}.type"
            );
            $this->assertSame(
                ($entry['required'] ?? false) ? 'Yes' : 'No',
                $required,
                "README table row `{$key}` Required column drifted from plugin.json.settings.{$key}.required"
            );
            $this->assertSame(
                ($entry['secret'] ?? false) ? 'Yes' : 'No',
                $secret,
                "README table row `{$key}` Secret column drifted from plugin.json.settings.{$key}.secret"
            );
            $entryTier = $entry['tier'] ?? '';
            $this->assertIsString($entryTier, "plugin.json.settings.{$key}.tier must be a string");
            $this->assertSame(
                $entryTier,
                $tier,
                "README table row `{$key}` Tier column drifted from plugin.json.settings.{$key}.tier"
            );
            $this->assertSame(
                $this->renderManifestDefault($entry['default'] ?? null),
                $default,
                "README table row `{$key}` Default column drifted from plugin.json.settings.{$key}.default"
            );
        }
    }

    public function testReadmeStatesTheDialogRelationAndTheGuardHonoursIt(): void
    {
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');
        $normalised = (string) preg_replace('/\s+/', ' ', $readme);

        // anilist-063: the table's prose may only claim a relation that holds.
        // The true relation (fixed by S-026) is "dialog renders only the
        // one-line purpose sentences; full operator lore lives here" — pin
        // that statement so it cannot silently revert to the old "these
        // descriptions mirror the plugin.json descriptions" lie.
        $this->assertStringContainsString(
            'the admin dialog renders only the one-line purpose sentences from `plugin.json`;'
            . ' the full operator lore lives here',
            $normalised,
            'the README no longer states the dialog-relation sentence in the pinned form (anilist-063)'
            . ' — if the relation genuinely changed, update this guard and the sentence in the same commit'
        );
        $this->assertStringNotContainsString(
            'these descriptions mirror',
            $normalised,
            'the anilist-063 mirror claim is back — it is untrue: the bullets carry expanded operator'
            . ' lore, not byte-copies of the manifest descriptions'
        );

        // The stated relation demands the manifest side really is one-line
        // purpose sentences — the exact text the admin dialog renders.
        foreach ($this->pluginJsonSettings() as $key => $entry) {
            $this->assertIsArray($entry, "manifest setting {$key} must be an object");

            $description = $entry['description'] ?? '';
            $this->assertIsString($description, "plugin.json.settings.{$key}.description must be a string");
            $this->assertNotSame('', $description, "manifest setting {$key} lost its description");
            $this->assertStringNotContainsString(
                "\n",
                $description,
                "manifest setting {$key} description is no longer a one-line sentence — the README's"
                . ' dialog-relation statement would become untrue (anilist-063)'
            );
        }
    }

    public function testEveryManifestSettingHasItsReadmeLoreBullet(): void
    {
        $settings = $this->pluginJsonSettings();
        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');

        $count = preg_match_all('/^- \*\*`([a-z_]+)`\*\* — /m', $readme, $hits);
        $this->assertIsInt($count);

        $this->assertSame(
            array_keys($settings),
            $hits[1],
            'the README per-setting lore bullets and plugin.json.settings no longer cover the same keys'
            . ' in the same order — the "full operator lore lives here" side of the anilist-063 relation'
            . ' is only true while every manifest setting has its bullet'
        );
    }

    // ---------------------------------------------------------------
    // S-anilist-038 (anilist-021) — the server floor and the decorative
    // shared pin
    // ---------------------------------------------------------------

    /**
     * The machine-readable host floor. This is the FIRST server release that
     * can carry the metadata reverse-lookup hook (phlix-server commit
     * `bfd4af98`) that the flagship watchlist write-back maps AniList entries
     * through — measured on server master 2026-12-28:
     * `git merge-base --is-ancestor bfd4af98 v1.2.3` fails (no release tag
     * through v1.2.3 carries the hook) while it is an ancestor of HEAD, so the
     * hook rides the next tag, 1.2.4. The old `1.2.0` pin passed every tagged
     * host while the write-back leg was inert-by-design on all of them, so the
     * gate misdescribed what the plugin actually needs. 1.2.4 matches the
     * sibling trakt/lastfm/opensubtitles floors, raised for the same
     * unreleased-capability posture.
     *
     * The host enforces the floor at install time (the plugin loader's
     * `satisfiesServerVersion()` compares this pin against
     * `Phlix\Common\Version::STRING`, which released servers report as
     * `1.2.3`), so installs of this manifest are honestly refused on every
     * tagged host until a >= 1.2.4 server ships. That is the true state of the
     * dependency, not a bug in the version check — understating the floor to
     * make install "work" would just move the failure into a silent
     * write-back skip.
     *
     * Tripwire discipline: any floor change moves plugin.json, the README
     * "## Requirements" server-floor bullet and this guard in the same commit;
     * the parity test below reddens otherwise.
     */
    public function testTheServerFloorIsTheFirstTaggedHostCarryingTheLookupHook(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/plugin.json'), true);
        $this->assertIsArray($manifest);

        $this->assertSame(
            '1.2.4',
            $manifest['phlix_min_server_version'] ?? null,
            'phlix_min_server_version moved. Per anilist-021 this is the floor that carries the'
            . ' metadata reverse-lookup hook (server commit bfd4af98 — in no released tag through'
            . ' v1.2.3, so it rides >= 1.2.4) the watchlist write-back needs. Raise it only to the'
            . ' first server tag that actually carries bfd4af98, moving plugin.json, the README'
            . ' Requirements bullet and this guard in the same commit.'
        );
    }

    public function testTheReadmeRequirementsBulletMatchesTheManifestFloor(): void
    {
        $manifest = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/plugin.json'), true);
        $this->assertIsArray($manifest);
        $floor = (string) ($manifest['phlix_min_server_version'] ?? '');
        $this->assertNotSame('', $floor, 'plugin.json lost its phlix_min_server_version');

        $readme = (string) file_get_contents(dirname(__DIR__, 2) . '/README.md');

        $this->assertMatchesRegularExpression(
            '/\*\*Phlix server ' . preg_quote($floor, '/') . ' or newer\*\*/',
            $readme,
            'the README "## Requirements" server-floor bullet no longer states the manifest floor'
            . ' (' . $floor . ') verbatim — the anilist-021 floor has drifted between the two surfaces;'
            . ' move the bullet and this guard with plugin.json in one commit'
        );
    }

    /**
     * The `detain/phlix-shared: ^0.60.0` require is DECORATIVE, not the true
     * compatibility envelope. At runtime the host autoloader shadows the
     * composer-installed phlix-shared with the server's own copy, so the
     * caret never binds what actually loads; reviewers measured byte-
     * compatibility of this plugin's shared-type usage down to roughly the
     * 0.18 line, so the declared ^0.60.0 overstates the floor in one direction
     * while the host-shadow makes it moot in the other. It is kept at
     * estate-current (^0.60.0, locked v0.60.0 — see the caret-trap test above)
     * so a standalone composer resolve still gets a modern copy; the pin is
     * annotated here so the misdescription is recorded rather than silently
     * load-bearing. The real machine-readable gate is the server floor above.
     */
    public function testTheSharedPinIsDecorativeAndAnnotated(): void
    {
        $require = $this->composerJson()['require'] ?? null;
        $this->assertIsArray($require);

        $this->assertSame(
            '^0.60.0',
            $require['detain/phlix-shared'] ?? null,
            'the decorative shared pin moved off ^0.60.0; it is host-shadowed at runtime (anilist-021)'
            . ' — a re-pin must rotate the CHANGELOG-stated pin tripwire (anilist-013) and the lock too'
        );

        // The pin is decorative: the manifest-truth file must SAY so, so a
        // reader never mistakes the composer constraint for the compat envelope.
        $self = (string) file_get_contents(__DIR__ . '/AniListManifestTruthTest.php');
        $this->assertStringContainsString(
            'DECORATIVE',
            $self,
            'the shared-pin posture annotation (anilist-021) was dropped from the manifest-truth test'
        );
    }
}
