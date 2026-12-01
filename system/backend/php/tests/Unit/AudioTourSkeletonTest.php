<?php
use PHPUnit\Framework\TestCase;

/**
 * The Audio tour skeleton starts a phone-first audio app on pocket-theme:
 * tours (pages with stops under them), one recording per stop, and the
 * theme's site playlist. Its recordings and images come in through
 * build.files, so a new site stores them in its own files/audio-tour folder.
 * Same skeleton file and same cases as haxcms-nodejs
 * test/unit/audio-tour-skeleton.test.cjs (which also imports every
 * build.files entry with the network stubbed).
 *
 * pocket-theme reaches coreConfig/themes.json with the release build that
 * syncs themes from webcomponents, so it is not asserted here.
 */
class AudioTourSkeletonTest extends TestCase
{
    private static function skeleton(): array
    {
        $file = dirname(__DIR__, 4) . '/coreConfig/skeletons/audio-tour.json';
        return json_decode(file_get_contents($file), true);
    }

    private static function children(array $items, $parent): array
    {
        return array_values(array_filter($items, function ($item) use ($parent) {
            return $item['parent'] === $parent;
        }));
    }

    public function testIsACoreAppSkeletonOnPocketTheme(): void
    {
        $skeleton = self::skeleton();
        $this->assertSame('audio-tour', $skeleton['meta']['name']);
        $this->assertSame('skeleton', $skeleton['meta']['type']);
        $this->assertSame('Audio tour', $skeleton['meta']['useCaseTitle']);
        $this->assertSame(array('App'), $skeleton['meta']['category']);
        $this->assertSame('pocket-theme', $skeleton['site']['theme']);
        $this->assertSame('from-skeleton', $skeleton['build']['structure']);
    }

    public function testHasAHomePageAToursSectionAndToursMadeOfStops(): void
    {
        $items = self::skeleton()['build']['items'];
        $top = self::children($items, null);
        $this->assertSame(array('welcome', 'tours', 'about'), array_column($top, 'slug'));
        $tours = self::children($items, $top[1]['id']);
        $this->assertGreaterThanOrEqual(2, count($tours));
        foreach ($tours as $tour) {
            $stops = self::children($items, $tour['id']);
            $this->assertGreaterThanOrEqual(2, count($stops), $tour['slug']);
            foreach ($stops as $stop) {
                $count = preg_match_all(
                    '#<audio-player [^>]*source="files/audio-tour/[a-z0-9-]+\.mp3"#',
                    $stop['content']
                );
                $this->assertSame(1, $count, $stop['slug'] . ' has one recording');
                $this->assertStringContainsString('<a11y-collapse', $stop['content'], $stop['slug']);
            }
        }
    }

    public function testBuildFilesHoldsExactlyTheFilesThePagesUse(): void
    {
        $skeleton = self::skeleton();
        $refs = array();
        foreach ($skeleton['build']['items'] as $item) {
            preg_match_all('#files/audio-tour/[a-z0-9.-]+#', $item['content'], $m);
            foreach ($m[0] as $ref) {
                $refs[$ref] = true;
            }
            if (!empty($item['metadata']['image'])) {
                $refs[$item['metadata']['image']] = true;
            }
        }
        $files = $skeleton['build']['files'];
        $refNames = array_keys($refs);
        $fileNames = array_keys($files);
        sort($refNames);
        sort($fileNames);
        $this->assertSame($refNames, $fileNames);
        foreach ($files as $name => $url) {
            $this->assertMatchesRegularExpression(
                '#^https://webcomponents\.hax\.cloud/elements/pocket-theme/demo/#',
                $url
            );
            $this->assertSame(basename($name), basename($url));
            $this->assertMatchesRegularExpression('#\.(mp3|jpg)$#', $name);
        }
    }
}
