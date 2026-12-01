<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/OutlineUpkeep.php';

/**
 * The home page (/) is the page the front end's router shows there: the
 * site's homePageId when it exists and is published, else the first page in
 * outline order. site.json's first entry can be a child page (an import
 * writes children before parents). Same cases as haxcms-nodejs
 * test/unit/page-folder-hints-and-home.test.cjs.
 */
class OutlineUpkeepHomePageTest extends TestCase
{
    private function page($id, $order, $parent = null, $metadata = array())
    {
        return (object) array(
            'id' => $id,
            'title' => $id,
            'slug' => $id,
            'order' => $order,
            'parent' => $parent,
            'metadata' => (object) $metadata,
        );
    }

    private function manifest($items, $site = array())
    {
        return (object) array(
            'metadata' => (object) array('site' => (object) $site),
            'items' => $items,
        );
    }

    public function testHomeIsTheFirstTopLevelPageInOutlineOrder(): void
    {
        $manifest = $this->manifest(array(
            $this->page('specials', 0, 'menu'),
            $this->page('menu', 1),
            $this->page('home', 0),
            $this->page('visit', 2),
        ));
        $this->assertSame('home', OutlineUpkeep::homePageItem($manifest)->id);
    }

    public function testAPublishedHomePageIdWinsAndOthersFallBack(): void
    {
        $items = array(
            $this->page('home', 0),
            $this->page('menu', 1),
            $this->page('draft', 2, null, array('published' => false)),
        );
        $this->assertSame('menu', OutlineUpkeep::homePageItem($this->manifest($items, array('homePageId' => 'menu')))->id);
        $this->assertSame('home', OutlineUpkeep::homePageItem($this->manifest($items, array('homePageId' => 'draft')))->id);
        $this->assertSame('home', OutlineUpkeep::homePageItem($this->manifest($items, array('homePageId' => 'gone')))->id);
    }

    public function testTiesNoTopLevelPageAndEmptySites(): void
    {
        $this->assertSame('b', OutlineUpkeep::homePageItem($this->manifest(array($this->page('b', 0), $this->page('a', 0))))->id);
        $this->assertSame('orphan', OutlineUpkeep::homePageItem($this->manifest(array($this->page('orphan', 0, 'missing'))))->id);
        $this->assertNull(OutlineUpkeep::homePageItem($this->manifest(array())));
        $this->assertNull(OutlineUpkeep::homePageItem(null));
    }
}
