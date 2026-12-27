<?php
/**
 * The restaurant Kit (haxtheweb/issues#2599): a small business site whose
 * hours, phone and address are one block in the footer region, never site
 * metadata. Same Kit file and same cases as haxcms-nodejs
 * test/unit/restaurant-kit.test.cjs.
 *
 * Its theme and blocks reach the backend with the release build that syncs
 * webcomponents, so that is not asserted here.
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/KitConfig.php';

class RestaurantKitTest extends TestCase
{
    private $base;

    protected function tearDown(): void
    {
        if ($this->base && is_dir($this->base)) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->base, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $file) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->base);
        }
        $this->base = null;
    }

    private static function kit(): array
    {
        return json_decode(file_get_contents(dirname(__DIR__, 4) . '/coreConfig/skeletons/restaurant.json'), true);
    }

    public function testIsAKitOnMainStreetWithItsOwnPicture(): void
    {
        $kit = self::kit();
        $this->assertSame('restaurant', $kit['meta']['name']);
        $this->assertSame('skeleton', $kit['meta']['type']);
        $this->assertSame('main-street-theme', $kit['site']['theme']);
        $this->assertStringEndsWith('kit-screenshots/kit-restaurant-thumb.jpg', $kit['meta']['useCaseImage']);
    }

    public function testPagesAreUniquePublishedAndLinkToEachOther(): void
    {
        $kit = self::kit();
        $items = $kit['build']['items'];
        $slugs = array_column($items, 'slug');
        $places = array_merge($slugs, array_keys($kit['build']['files']));
        $this->assertCount(count($items), array_unique(array_column($items, 'id')));
        $this->assertCount(count($items), array_unique($slugs));
        foreach ($items as $item) {
            $this->assertNotSame('', trim($item['content']), $item['slug']);
            $this->assertTrue($item['metadata']['published'], $item['slug']);
            preg_match_all('/(?:href|link)="([^"]*)"/', $item['content'], $links);
            foreach ($links[1] as $link) {
                if (!preg_match('/^(https?:|mailto:|#)/', $link)) {
                    $this->assertContains($link, $places, $item['slug']);
                }
            }
        }
    }

    public function testBuildFilesHoldsExactlyTheFilesItsPagesUse(): void
    {
        $kit = self::kit();
        $used = array();
        foreach ($kit['build']['items'] as $item) {
            preg_match_all('/(?:source="|link="(?=files\/))([^"]*)"/', $item['content'], $m);
            $used = array_merge($used, $m[1]);
        }
        $used = array_values(array_unique($used));
        $files = array_keys($kit['build']['files']);
        sort($used);
        sort($files);
        $this->assertSame($files, $used);
    }

    public function testKeepsTheBusinessDetailsInOneFooterBlockOnEveryPage(): void
    {
        $kit = self::kit();
        $regions = $kit['build']['config']['regions'];
        $this->assertCount(1, $regions);
        $this->assertSame(
            array('region' => 'footerPrimary', 'visibility' => 'everywhere', 'page' => null),
            $regions[0]['metadata']
        );
        $this->assertStringStartsWith('<business-details ', $regions[0]['content']);
        // and nowhere else
        $elsewhere = json_encode(array($kit['site'], $kit['build']['items']));
        $this->assertStringNotContainsString('<business-details', $elsewhere);
        $this->assertStringNotContainsString('555-0142', $elsewhere);
    }

    public function testLinksToReviewsAndQuotesNobody(): void
    {
        $items = self::kit()['build']['items'];
        $home = $items[array_search('home', array_column($items, 'slug'))];
        $this->assertMatchesRegularExpression('/<business-reviews heading="[^"]+">\s*<\/bus/', $home['content']);
        $this->assertStringNotContainsString('person-testimonial', json_encode($items));
    }

    public function testASiteMadeFromItGetsThatBlockNothingRefused(): void
    {
        $kit = self::kit();
        $this->base = sys_get_temp_dir() . '/restaurant-kit-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/site', 0777, true);
        mkdir($this->base . '/system', 0777, true);
        $site = new stdClass();
        $site->siteDirectory = $this->base . '/site';
        $site->manifest = new stdClass();
        $site->manifest->id = '0f35730f-2599-4a10-9c1e-0f35730f2599';
        $site->manifest->items = json_decode(json_encode($kit['build']['items']));
        $site->manifest->metadata = json_decode('{"theme":{"element":"main-street-theme"}}');
        $warnings = KitConfig::apply($site, $kit['build']['config'], array('systemDirectory' => $this->base . '/system'));
        $this->assertSame(array(), $warnings);
        $saved = file_get_contents(
            $this->base . '/site/_config/regions/' . $kit['build']['config']['regions'][0]['id'] . '.html'
        );
        $this->assertStringContainsString('hours="Mon-Thu 11am-9pm; Fri-Sat 11am-11pm; Sun', $saved);
        $this->assertStringContainsString('phone="(814) 555-0142"', $saved);
        $this->assertStringContainsString('review-link="https://example.com/reviews"', $saved);
        $this->assertStringContainsString('order-link="https://example.com/order"', $saved);
    }
}
