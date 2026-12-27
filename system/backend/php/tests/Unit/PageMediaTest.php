<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SiteRoutesTestHelpers.php';
require_once dirname(__DIR__, 2) . '/lib/PageMedia.php';

/**
 * The image and video lists in site.json (haxtheweb/issues#3574):
 * lib/PageMedia.php and POST x/api/v1/site/media-index. Mirrors haxcms-nodejs
 * test/unit/page-media.test.cjs.
 */
class PageMediaTest extends TestCase
{
    const HTML = '<p>Text <img src="files/a.png?x=1&amp;y=2" alt=""></p>
<grid-plate><div slot="col-1"><media-image source="files/b.jpg"></media-image></div>
<div slot="col-2"><video-player source="https://v.example/1"></video-player></div></grid-plate>
<pre><img src="files/é.png"></pre>
<a11y-gif-player src=" files/c.gif "></a11y-gif-player>
<img src="files/a.png?x=1&amp;y=2"><img><img src=""><img src="data:image/png;base64,AAAA">
<video src="files/v.mp4"></video><media-image src="files/wrong.png"></media-image>
<video-player></video-player><code>&lt;img src="files/shown.png"&gt;</code>
<!-- <img src="files/comment.png"> -->';
    const IMAGES = array('files/a.png?x=1&y=2', 'files/b.jpg', 'files/é.png', 'files/c.gif', 'files/a.png?x=1&y=2');
    const VIDEOS = array('https://v.example/1');

    public function testMediaInPageOrderInsideOtherBlocksToo(): void
    {
        $this->assertSame(array('images' => self::IMAGES, 'videos' => self::VIDEOS), PageMedia::extract(self::HTML));
        $this->assertSame(array('images' => array(), 'videos' => array()), PageMedia::extract(null));
    }

    public function testListsChangeOnlyWhenTheMediaDid(): void
    {
        $page = (object) array('metadata' => (object) array('images' => array('old.png'), 'tags' => 'a'));
        $this->assertTrue(PageMedia::rebuild($page, self::HTML));
        $this->assertSame(self::IMAGES, $page->metadata->images);
        $this->assertSame(self::VIDEOS, $page->metadata->videos);
        $this->assertSame('a', $page->metadata->tags);
        $this->assertFalse(PageMedia::rebuild($page, self::HTML));
        $this->assertTrue(PageMedia::rebuild($page, '<p>none</p>'));
        $this->assertSame(array(), $page->metadata->images);
        $plain = (object) array('metadata' => new stdClass());
        $this->assertFalse(PageMedia::rebuild($plain, '<p>none</p>'));
        $this->assertSame(array(), (array) $plain->metadata);
    }

    private function rebuildRoute($site)
    {
        $context = new SiteApiRequestContext($site);
        $context->apiBasePath = '/x/api';
        $context->routeSuffix = 'v1/site/media-index';
        $context->method = 'POST';
        return invokeSiteRouteHandler('siteMediaIndex.php', $context)['data'];
    }

    public function testOneSaveAndOneCommitAndDatesOrderAndUnreadPagesStay(): void
    {
        $site = new PageMediaSite();
        $site->manifest = new PageMediaManifest();
        $site->manifest->calls = &$site->calls;
        $site->manifest->items = array(
            makeSiteRouteItem('one', 'one', 'One', '', 1, 0, '', '', array('updated' => 5)),
            makeSiteRouteItem('two', 'two', 'Two', '', 0, 0, '', '', array('updated' => 6, 'images' => array('kept'))),
            makeSiteRouteItem('three', 'three', 'Three', '', 2, 0, '', '', array('updated' => 7)),
        );
        $site->pageContentMap = array('one' => self::HTML, 'two' => '', 'three' => '<p>x</p>');
        $answer = $this->rebuildRoute($site);
        $this->assertSame(200, $answer['status']);
        $this->assertSame(array('pages' => 3, 'changed' => 1, 'images' => 5, 'videos' => 1), $answer['data']);
        $this->assertSame(array('save false', 'formats', 'Media index rebuilt: 1 of 3 pages changed'), $site->calls);
        list($one, $two, $three) = $site->manifest->items;
        $this->assertSame(array('updated' => 5, 'images' => self::IMAGES, 'videos' => self::VIDEOS), (array) $one->metadata);
        $this->assertSame(array('updated' => 6, 'images' => array('kept')), (array) $two->metadata);
        $this->assertSame(array('updated' => 7), (array) $three->metadata);
        $this->assertSame(array(1, 0, 2), array_column($site->manifest->items, 'order'));
        // a second run has nothing to write
        $site->calls = array();
        $this->assertSame(0, $this->rebuildRoute($site)['data']['changed']);
        $this->assertSame(array(), $site->calls);
    }

    public function testMissingSiteReturns404(): void
    {
        $this->assertSame(404, $this->rebuildRoute(null)['status']);
    }
}

class PageMediaManifest
{
    public $items = array();
    public $calls;

    public function save($reorder = true)
    {
        $this->calls[] = 'save ' . var_export($reorder, true);
        return true;
    }
}

class PageMediaSite extends SiteRoutesFakeSite
{
    public $calls = array();

    public function updateAlternateFormats($format = null)
    {
        $this->calls[] = 'formats';
    }

    public function gitCommit($message = '')
    {
        $this->calls[] = $message;
    }
}
