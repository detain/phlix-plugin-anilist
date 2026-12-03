<?php

/**
 * ANL-8 — entry sub-object fragments are NARROWED, not baselined.
 *
 * buildMetadataFromEntry() used to read `title { romaji english native }`
 * and `coverImage { large extraLarge }` straight off the mixed json_decode
 * values (`$entry['title'] ?? []`), which phpstan could only tolerate via
 * five "Cannot access offset ... on mixed" baseline suppressions. The reads
 * now go through the private fragment() boundary reader. These tests pin:
 * - a well-formed fragment projects exactly as before;
 * - a missing / null / scalar / list fragment answers as absence (null
 *   fields), never a TypeError or a stray character-offset read;
 * - the five baseline rows stay retired.
 *
 * S-anilist-09 reuses this boundary harness to pin the stored-string caps
 * (phlix-anilist-014: every value entering metadata_json carries a field
 * ceiling) and the strict image-URL boundary (phlix-anilist-036: scrub +
 * FILTER_VALIDATE_URL + cap, never a scheme-only raw match).
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Metadata\AniList;

use Phlix\Plugins\Metadata\AniList\AniListPlugin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AniListFragmentNarrowingTest extends TestCase
{
    /**
     * @param array<string, mixed> $entry
     *
     * @return array<string, mixed>
     */
    private function buildMetadata(array $entry): array
    {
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
        $prop = $pluginClass->getProperty('logger');
        $prop->setAccessible(true);
        $prop->setValue($plugin, new NullLogger());

        $method = new \ReflectionMethod($plugin, 'buildMetadataFromEntry');
        $method->setAccessible(true);

        /** @var array<string, mixed> */
        return $method->invoke($plugin, $entry);
    }

    public function testWellFormedFragmentsProjectUnchanged(): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'title' => ['romaji' => 'Shingeki no Kyojin', 'english' => 'Attack on Titan', 'native' => '進撃の巨人'],
            'coverImage' => [
                'large' => 'https://s4.anilist.co/large.jpg',
                'extraLarge' => 'https://s4.anilist.co/xl.jpg',
            ],
        ]);

        $this->assertSame('Shingeki no Kyojin', $meta['title_romaji']);
        $this->assertSame('Attack on Titan', $meta['title_english']);
        $this->assertSame('進撃の巨人', $meta['title_native']);
        $this->assertSame('https://s4.anilist.co/large.jpg', $meta['cover_image_large']);
        $this->assertSame('https://s4.anilist.co/xl.jpg', $meta['cover_image_extralarge']);
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function junkFragments(): array
    {
        return [
            'null' => [null],
            'string' => ['https://evil.example/x.jpg'],
            'int' => [42],
            'bool' => [true],
            'list' => [['https://s4.anilist.co/a.jpg', 'b']],
        ];
    }

    #[DataProvider('junkFragments')]
    public function testJunkFragmentsAnswerAsAbsence(mixed $junk): void
    {
        $meta = $this->buildMetadata(['id' => 1, 'title' => $junk, 'coverImage' => $junk]);

        $this->assertNull($meta['title_romaji']);
        $this->assertNull($meta['title_english']);
        $this->assertNull($meta['title_native']);
        $this->assertNull($meta['cover_image_large']);
        $this->assertNull($meta['cover_image_extralarge']);
        $this->assertSame(1, $meta['anilist_id']);
    }

    public function testMissingFragmentsAnswerAsAbsence(): void
    {
        $meta = $this->buildMetadata(['id' => 7]);

        $this->assertNull($meta['title_romaji']);
        $this->assertNull($meta['cover_image_large']);
    }

    public function testFragmentReaderNarrowsDirectly(): void
    {
        $method = new \ReflectionMethod(AniListPlugin::class, 'fragment');
        $method->setAccessible(true);

        $this->assertSame([], $method->invoke(null, 'scalar'));
        $this->assertSame([], $method->invoke(null, null));
        $this->assertSame(['romaji' => 'x'], $method->invoke(null, ['romaji' => 'x']));
    }

    public function testBaselineCarriesNoOffsetOnMixedSuppressions(): void
    {
        $baseline = (string) file_get_contents(dirname(__DIR__, 2) . '/phpstan.baseline.neon');

        $this->assertStringNotContainsString('Cannot access offset', $baseline);
    }

    // ---------------------------------------------------------------
    // S-anilist-09 / phlix-anilist-014 — stored strings carry field caps
    // ---------------------------------------------------------------

    public function testOversizedTitlesAreCappedAtTheirFieldCeiling(): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'title' => [
                'romaji' => str_repeat('R', 5000),
                'native' => str_repeat("\u{202E}E", 2500),
            ],
        ]);

        // The scrub runs BEFORE the cap: the RLO-prefixed native title first
        // loses every invisible character (2500 surviving 'E'), then meets
        // the 300-char ceiling. The stored value is both clean and bounded.
        $this->assertSame(str_repeat('R', 300), $meta['title_romaji']);
        $this->assertSame(str_repeat('E', 300), $meta['title_native']);
    }

    public function testOversizedEnumFieldsAreCapped(): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'format' => str_repeat('F', 500),
            'status' => str_repeat('S', 500),
            'season' => str_repeat('W', 500),
        ]);

        $this->assertSame(str_repeat('F', 100), $meta['format']);
        $this->assertSame(str_repeat('S', 100), $meta['status']);
        $this->assertSame(str_repeat('W', 100), $meta['season']);
    }

    public function testGenreListIsCappedPerElementAndWide(): void
    {
        $genres = ['Action', str_repeat('G', 500)];
        for ($i = 1; $i <= 40; $i++) {
            $genres[] = 'g' . $i;
        }

        $meta = $this->buildMetadata(['id' => 1, 'genres' => $genres]);

        $stored = $meta['genres'];
        if (!is_array($stored)) {
            $this->fail('the stored genres column must be an array');
        }

        $this->assertCount(30, $stored);
        $this->assertSame('Action', $stored[0]);
        $this->assertSame(str_repeat('G', 100), $stored[1]);
        $this->assertSame('g28', $stored[29]);
        foreach ($stored as $genre) {
            if (!is_string($genre)) {
                $this->fail('stored genres must be strings');
            }

            $this->assertLessThanOrEqual(100, mb_strlen($genre));
        }
    }

    // ---------------------------------------------------------------
    // S-anilist-09 / phlix-anilist-036 — strict stored-URL boundary
    // ---------------------------------------------------------------

    public function testInvisibleCharactersAreScrubbedOutOfStoredUrls(): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'coverImage' => ['large' => "https://s4.anilist.co/lar\u{202E}ge.jpg"],
            'bannerImage' => "https://s4.anilist.co/large\u{202E}.jpg",
        ]);

        // Both raw forms would have passed the old scheme-only match and
        // stored the invisible payload verbatim; now the scrub runs first
        // and whatever remains must still parse as a clean https URL.
        $this->assertSame('https://s4.anilist.co/large.jpg', $meta['cover_image_large']);
        $this->assertSame('https://s4.anilist.co/large.jpg', $meta['banner_image']);
    }

    public function testInvisiblePayloadOutsideTheScrubClassIsRejectedWhole(): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'coverImage' => ['large' => "https://s4\u{200B}.anilist.co/large.jpg"],
            'bannerImage' => "https://s4.anilist.co\u{2060}/large.jpg",
        ]);

        // Characters the display-string scrub deliberately keeps out of
        // reach (ZWSP, word joiner) poison the URL instead of being cut:
        // FILTER_VALIDATE_URL convicts the whole value. The old check vouched
        // for both of these on a bare scheme read of the raw string.
        $this->assertNull($meta['cover_image_large']);
        $this->assertNull($meta['banner_image']);
    }

    public function testOpaqueSchemeOnlyUrlsAreRejected(): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'coverImage' => ['large' => 'https:evil.example', 'extraLarge' => 'https:nonsense'],
            'bannerImage' => 'https:',
        ]);

        // parse_url() reads the scheme off these ("https" both), which is
        // exactly how the old check vouched for them; FILTER_VALIDATE_URL
        // demands the full //authority form instead.
        $this->assertNull($meta['cover_image_large']);
        $this->assertNull($meta['cover_image_extralarge']);
        $this->assertNull($meta['banner_image']);
    }

    public function testOversizedImageUrlsAreRejectedWhole(): void
    {
        $meta = $this->buildMetadata([
            'id' => 1,
            'coverImage' => ['large' => 'https://example.com/' . str_repeat('p', 3000)],
            'bannerImage' => 'https://example.com/' . str_repeat('q', 3000),
        ]);

        // A URL is never stored truncated — half a URL resolves nowhere;
        // the byte ceiling rejects flood-shaped values outright.
        $this->assertNull($meta['cover_image_large']);
        $this->assertNull($meta['banner_image']);
    }

    public function testWellFormedUrlUnderTheCeilingIsStoredUnchanged(): void
    {
        $url = 'https://s4.anilist.co/file/anilistcdn/media/anime/cover/'
            . str_repeat('a', 1800) . '.jpg';

        $meta = $this->buildMetadata(['id' => 1, 'bannerImage' => $url]);

        $this->assertSame($url, $meta['banner_image']);
    }
}
