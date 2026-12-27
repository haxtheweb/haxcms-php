<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The ten Kits of haxtheweb/issues#3573, each for a kind of site HAX had no
 * starting point for. Same Kit files and same cases as haxcms-nodejs
 * test/unit/homage-kits.test.cjs.
 *
 * Their themes reach coreConfig/themes.json with the release build that
 * syncs themes from webcomponents, so that is not asserted here.
 */
class HomageKitsTest extends TestCase
{
    private static function kit(string $name): array
    {
        $file = dirname(__DIR__, 4) . '/coreConfig/skeletons/' . $name . '.json';
        return json_decode(file_get_contents($file), true);
    }

    private static function bySlug(array $items, string $slug): array
    {
        foreach ($items as $item) {
            if ($item['slug'] === $slug) {
                return $item;
            }
        }
        return array();
    }

    public static function kits(): array
    {
        return array(
            'shop' => array('shop', 'loud-theme'),
            'band' => array('band', 'loud-theme'),
            'game-press-kit' => array('game-press-kit', 'pixel-theme'),
            'webcomic' => array('webcomic', 'sketchbook-theme'),
            'podcast' => array('podcast', 'front-page-theme'),
            'cause' => array('cause', 'front-page-theme'),
            'cookbook' => array('cookbook', 'photo-wall-theme'),
            'wedding' => array('wedding', 'photo-wall-theme'),
            'travel-map' => array('travel-map', 'scroll-story-theme'),
            'collection' => array('collection', 'garden-theme'),
        );
    }

    #[DataProvider('kits')]
    public function testIsAKitOnItsThemeWithItsOwnPicture(string $name, string $theme): void
    {
        $kit = self::kit($name);
        $this->assertSame($name, $kit['meta']['name']);
        $this->assertSame('skeleton', $kit['meta']['type']);
        $this->assertSame($theme, $kit['site']['theme']);
        $this->assertSame('from-skeleton', $kit['build']['structure']);
        $this->assertStringEndsWith('kit-screenshots/kit-' . $name . '-thumb.jpg', $kit['meta']['useCaseImage']);
    }

    #[DataProvider('kits')]
    public function testIdsAndSlugsAreUniqueParentsExistAndEveryPageHasContent(string $name): void
    {
        $items = self::kit($name)['build']['items'];
        $ids = array_column($items, 'id');
        $this->assertCount(count($items), array_unique($ids));
        $this->assertCount(count($items), array_unique(array_column($items, 'slug')));
        foreach ($items as $item) {
            $this->assertTrue($item['parent'] === null || in_array($item['parent'], $ids, true), $item['slug']);
            $this->assertNotSame('', trim($item['content']), $item['slug']);
            $this->assertTrue($item['metadata']['published'], $item['slug']);
        }
    }

    #[DataProvider('kits')]
    public function testEveryLinkInsideTheSiteGoesToOneOfItsPages(string $name): void
    {
        $items = self::kit($name)['build']['items'];
        $slugs = array_column($items, 'slug');
        foreach ($items as $item) {
            preg_match_all('/(?:href|link)="([^"]*)"/', $item['content'], $links);
            foreach ($links[1] as $link) {
                if (!preg_match('/^(https?:|mailto:|#)/', $link)) {
                    $this->assertContains($link, $slugs, $item['slug']);
                }
            }
        }
        $this->assertNotEmpty($slugs);
    }

    #[DataProvider('kits')]
    public function testBuildFilesHoldsExactlyTheFilesItsPagesUse(string $name): void
    {
        $build = self::kit($name)['build'];
        $used = array();
        foreach ($build['items'] as $item) {
            preg_match_all('/(?:source|src)="([^"]*)"/', $item['content'], $found);
            $used = array_merge($used, $found[1]);
            if (isset($item['metadata']['image'])) {
                $used[] = $item['metadata']['image'];
            }
        }
        $used = array_values(array_unique($used));
        sort($used);
        $names = array_keys($build['files']);
        sort($names);
        $this->assertSame($used, $names);
        foreach ($build['files'] as $file => $url) {
            $this->assertStringStartsWith('files/' . $name . '/', $file);
            $this->assertMatchesRegularExpression('#^https://webcomponents\.hax\.cloud/elements/[a-z-]+/demo/#', $url);
            $this->assertSame(basename($file), basename($url));
        }
    }

    #[DataProvider('kits')]
    public function testPrivacyIsOutOfTheMenuAndContactLinksToIt(string $name): void
    {
        $items = self::kit($name)['build']['items'];
        $this->assertTrue(self::bySlug($items, 'privacy')['metadata']['hideInMenu']);
        $this->assertStringContainsString('href="privacy"', self::bySlug($items, 'contact')['content']);
    }

    #[DataProvider('kits')]
    public function testNeedsNoPlugin(string $name): void
    {
        $kit = self::kit($name);
        $this->assertArrayNotHasKey('plugins', $kit['build']);
        $this->assertArrayNotHasKey('plugins', $kit['meta']);
    }
}
