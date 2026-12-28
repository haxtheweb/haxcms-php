<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestDox;
require_once __DIR__ . '/OperationsTestHaxcms.php';

/**
 * saveOutline: behaviors the mutation run found unpinned.
 *
 * Parity mirror of haxcms-nodejs test/unit/save-outline-behaviors.test.cjs:
 * every scenario carries the Node test's name (TestDox), so the two suites
 * can be compared line for line. The weekly Stryker run on the Node
 * saveOutline write path showed mutants no test noticed: the delete flag
 * check, duplicating into a page that already existed, nested pathauto slugs
 * and slug clash numbering (HAXCMSSite::getUniqueSlugName), and
 * updateNode / deleteNode, which every outline save goes through.
 *
 * Pages are created through saveOutline itself on an empty site, and
 * results are read back from the persisted site.json and the page files.
 */
class OperationsSaveOutlineBehaviorsTest extends TestCase
{
    private $haxcms;
    private $ops;
    private $savedHaxcms;
    private $savedServerSoftware;
    private $tmpRoot;
    private $fixtureDirName;
    private $siteName = 'beh-site';

    protected function setUp(): void
    {
        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        if (isset($_SERVER['SERVER_SOFTWARE'])) {
            $this->savedServerSoftware = $_SERVER['SERVER_SOFTWARE'];
        }
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        $this->fixtureDirName = 'fixtures_outline_beh_' . uniqid();
        $this->tmpRoot = HAXCMS_ROOT . '/' . $this->fixtureDirName;
        $this->haxcms = new SaveOutlineBehaviorsTestHaxcms();
        $this->haxcms->configDirectory = $this->tmpRoot . '/_config';
        mkdir($this->haxcms->configDirectory, 0777, true);
        $this->haxcms->validRequestToken = true;
        $this->haxcms->sitesDirectory = $this->fixtureDirName;
        $GLOBALS['HAXCMS'] = $this->haxcms;
        $this->ops = new Operations();
        $this->ops->params = array();
        $this->ops->rawParams = array();
    }

    protected function tearDown(): void
    {
        if (isset($this->savedHaxcms)) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
            $this->savedHaxcms = null;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        if (isset($this->savedServerSoftware)) {
            $_SERVER['SERVER_SOFTWARE'] = $this->savedServerSoftware;
            $this->savedServerSoftware = null;
        } else {
            unset($_SERVER['SERVER_SOFTWARE']);
        }
        $this->rrmdir($this->tmpRoot);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /** An empty site with the given pathauto setting, loaded as the active site. */
    private function buildSite(bool $pathauto = false): void
    {
        $siteDir = $this->siteDir();
        mkdir($siteDir . '/pages', 0777, true);
        $manifest = (object) array(
            'id' => 'site-uuid',
            'title' => 'Test Site',
            'author' => '',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => (object) array(
                'site' => (object) array(
                    'name' => $this->siteName,
                    'settings' => (object) array('pathauto' => $pathauto),
                ),
                'platform' => (object) array('features' => (object) array()),
            ),
            'items' => array(),
        );
        file_put_contents($siteDir . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
        $this->reloadSite();
    }

    private function reloadSite(): SaveOutlineBehaviorsTestSite
    {
        $site = new SaveOutlineBehaviorsTestSite();
        $site->load($this->tmpRoot, '/', $this->siteName);
        $this->haxcms->loadedSite = $site;
        return $site;
    }

    /** Pages A and B at the top level, each with its own content. */
    private function buildTwoPageSite(bool $pathauto = false): void
    {
        $this->buildSite($pathauto);
        $result = $this->save(array(
            $this->newPage('a', 'A', array('contents' => '<p>Content of A</p>')),
            $this->newPage('b', 'B', array('order' => 1, 'contents' => '<p>Content of B</p>')),
        ));
        $this->assertArrayHasKey('items', $result);
    }

    private function siteDir(): string
    {
        return $this->tmpRoot . '/' . $this->siteName;
    }

    private function readItems(): array
    {
        $decoded = json_decode(file_get_contents($this->siteDir() . '/site.json'));
        return isset($decoded->items) ? array_values((array) $decoded->items) : array();
    }

    private function byTitle(string $title)
    {
        foreach ($this->readItems() as $item) {
            if ($item->title === $title) {
                return $item;
            }
        }
        return null;
    }

    private function byId(string $id)
    {
        foreach ($this->readItems() as $item) {
            if ($item->id === $id) {
                return $item;
            }
        }
        return null;
    }

    private function titles(): array
    {
        return array_map(function ($item) {
            return $item->title;
        }, $this->readItems());
    }

    private function save(array $items): array
    {
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
        );
        $this->ops->rawParams = array('items' => $items);
        // each request loads the site fresh, like a real request
        $this->reloadSite();
        return $this->ops->saveOutline();
    }

    private function newPage(string $id, string $title, array $extra = array()): array
    {
        return array_merge(array(
            'id' => $id,
            'title' => $title,
            'parent' => null,
            'indent' => 0,
            'order' => 0,
            'metadata' => array(),
            'new' => true,
        ), $extra);
    }

    /** The request an outline designer sends for an unchanged page. */
    private function sent($item, array $extra = array()): array
    {
        return array_merge(array(
            'id' => $item->id,
            'title' => $item->title,
            'parent' => $item->parent,
            'indent' => $item->indent,
            'order' => $item->order,
            'slug' => $item->slug,
            'metadata' => array(),
        ), $extra);
    }

    // =========================================================================
    // addresses when pages are renamed, moved or deleted: what page redirects
    // are recorded from (haxtheweb/issues#3580)
    // =========================================================================

    public static function slugMoves(): array
    {
        $out = array();
        foreach (json_decode(file_get_contents(__DIR__ . '/../fixtures/outline-slug-moves.json'), true)['cases'] as $case) {
            $out['addresses: ' . $case['title']] = array($case);
        }
        return $out;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('slugMoves')]
    public function testAddresses(array $case): void
    {
        $this->haxcms->realSlugRule = true;
        $this->buildSite($case['pathauto']);
        $pages = array();
        foreach ($case['start'] as $order => $p) {
            $pages[] = $this->newPage($p['id'], $p['title'], array('parent' => $p['parent'], 'order' => $order, 'contents' => '<p>Words of ' . $p['id'] . '</p>'));
        }
        $result = $this->save($pages);
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $made = array();
        foreach ($case['start'] as $p) {
            $made[$p['id']] = $this->byTitle($p['title']);
        }
        $pages = array();
        foreach ($case['start'] as $p) {
            $change = $case['change'][$p['id']] ?? array();
            if (!empty($change['parent'])) {
                $change['parent'] = $made[$change['parent']]->id;
            }
            $pages[] = $this->sent($made[$p['id']], $change);
        }
        $result = $this->save($pages);
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $slugs = array();
        foreach ($made as $id => $was) {
            $item = $this->byId($was->id);
            if ($item) {
                $slugs[$id] = $item->slug;
                // whatever the address does, the page keeps its file and its words
                $this->assertSame($was->location, $item->location, $id);
                $this->assertStringContainsString('Words of ' . $id . '<', file_get_contents($this->siteDir() . '/' . $item->location));
            }
        }
        $this->assertEquals($case['slugs'], $slugs);
        $this->assertCount(count($case['slugs']), $this->readItems());
        // and every address a page left is kept for it (one another page has
        // now stays quiet, RED-21)
        $left = array();
        foreach ($made as $was) {
            $item = $this->byId($was->id);
            if ($item && $item->slug !== $was->slug) {
                $left[$was->slug] = $was->id;
            }
        }
        $kept = array_column(SiteRedirects::redirectsOf((object) array('siteDirectory' => $this->siteDir())), 'item', 'from');
        $this->assertEquals($left, $kept);
    }

    #[TestDox('addresses: renaming a parent with 300 pages below it moves them all and nothing else')]
    public function testAddressesRenamingAParentWithManyPagesBelow(): void
    {
        $this->haxcms->realSlugRule = true;
        $this->buildSite(true);
        $pages = array($this->newPage('top', 'Top'), $this->newPage('apart', 'Apart'));
        for ($s = 0; $s < 10; $s++) {
            $pages[] = $this->newPage("s$s", "Section $s", array('parent' => 'top'));
            for ($p = 0; $p < 29; $p++) {
                $pages[] = $this->newPage("s{$s}p$p", "Page $s $p", array('parent' => "s$s"));
            }
        }
        foreach ($pages as $order => $page) {
            $pages[$order]['order'] = $order;
        }
        $this->assertArrayHasKey('items', $this->save($pages));
        $before = $this->readItems();
        $this->assertCount(302, $before);
        $result = $this->save(array_map(function ($i) {
            return $this->sent($i, $i->title === 'Top' ? array('title' => 'Course', 'slug' => '') : array());
        }, $before));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $after = $this->readItems();
        $row = function ($i) {
            return array($i->id, $i->slug, $i->parent, $i->order, $i->location);
        };
        $expected = array_map(function ($i) use ($row) {
            $r = $row($i);
            $r[1] = preg_replace('~^top(?=/|$)~', 'course', $r[1]);
            return $r;
        }, $before);
        $this->assertSame($expected, array_map($row, $after));
        $this->assertCount(301, array_filter($after, function ($i) {
            return strpos($i->slug, 'course') === 0;
        }));
    }

    // =========================================================================
    // pathauto off: a nested address is kept on a save that does not change
    // it (haxtheweb/issues#3542, checked while testing D12). Needs HAXCMS's
    // real slug rule: the stand-in the other tests use turns "/" into "-"
    // =========================================================================

    public function testPathautoOffKeepsANestedAddressOnAnUnchangedSave(): void
    {
        // the real slug rule keeps "/"; the stand-in other tests use does not
        $this->haxcms->realSlugRule = true;
        $this->buildSite(false);
        $result = $this->save(array(
            $this->newPage('parent', 'Parent', array('slug' => 'parent', 'contents' => '<p>Parent</p>')),
            $this->newPage('first', 'First child', array(
                'parent' => 'parent',
                'indent' => 1,
                'slug' => 'parent/first-child',
                'contents' => '<p>First</p>',
            )),
        ));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame('parent/first-child', $this->byTitle('First child')->slug);
        // the outline designer sends every page back as it is
        $result = $this->save(array(
            $this->sent($this->byTitle('Parent')),
            $this->sent($this->byTitle('First child')),
        ));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame('parent', $this->byTitle('Parent')->slug);
        $this->assertSame('parent/first-child', $this->byTitle('First child')->slug);
        // and again, after a sibling is added under the same parent
        $result = $this->save(array(
            $this->sent($this->byTitle('Parent')),
            $this->sent($this->byTitle('First child')),
            $this->newPage('second', 'Second child', array(
                'parent' => $this->byTitle('Parent')->id,
                'indent' => 1,
                'order' => 1,
                'slug' => 'parent/second-child',
                'contents' => '<p>Second</p>',
            )),
        ));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame('parent/first-child', $this->byTitle('First child')->slug);
        $this->assertSame('parent/second-child', $this->byTitle('Second child')->slug);
    }

    // =========================================================================
    // order: contiguous after every save (haxtheweb/issues#3542 D12)
    // Same scenarios, same names, in haxcms-nodejs
    // test/unit/save-outline-order-compaction.test.cjs
    // =========================================================================

    /** Home, About, Contact, Parent (with First child, Second child). */
    private function buildOutlineSite(): array
    {
        // pathauto on, as a new site has it (the haxcms-nodejs twin uses createSite)
        $this->buildSite(true);
        $result = $this->save(array(
            $this->newPage('home', 'Home', array('contents' => '<p>Home body</p>')),
            $this->newPage('about', 'About', array('order' => 1, 'contents' => '<p>About body</p>')),
            $this->newPage('contact', 'Contact', array('order' => 2, 'contents' => '<p>Contact</p>')),
            $this->newPage('parent', 'Parent', array('order' => 3, 'contents' => '<p>Parent</p>')),
            $this->newPage('first', 'First child', array('parent' => 'parent', 'indent' => 1, 'order' => 0, 'contents' => '<p>First</p>')),
            $this->newPage('second', 'Second child', array('parent' => 'parent', 'indent' => 1, 'order' => 1, 'contents' => '<p>Second</p>')),
        ));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        return $this->readItems();
    }

    private function itemIn(array $items, string $title)
    {
        foreach ($items as $item) {
            if ($item->title === $title) {
                return $item;
            }
        }
        return null;
    }

    /** [title, order] for the pages under one parent, in order. */
    private function groupOrders($parentTitle): array
    {
        $items = $this->readItems();
        $parent = $parentTitle === null ? null : $this->itemIn($items, $parentTitle);
        $group = array_values(array_filter($items, function ($i) use ($parent) {
            $p = isset($i->parent) && $i->parent !== '' ? $i->parent : null;
            return $p === ($parent ? $parent->id : null);
        }));
        usort($group, function ($a, $b) {
            return $a->order <=> $b->order;
        });
        return array_map(function ($i) {
            return array($i->title, $i->order);
        }, $group);
    }

    private function assertContiguous(): void
    {
        $groups = array();
        foreach ($this->readItems() as $i) {
            $key = isset($i->parent) && $i->parent !== null ? (string) $i->parent : '';
            $groups[$key][] = $i->order;
        }
        foreach ($groups as $key => $orders) {
            sort($orders);
            $this->assertSame(range(0, count($orders) - 1), $orders, 'orders under ' . ($key === '' ? 'the top level' : $key) . ' are 0..n-1');
        }
    }

    /** a page as stored, less order and metadata.updated */
    private function stable($item): array
    {
        $copy = json_decode(json_encode($item), true);
        unset($copy['order']);
        if (isset($copy['metadata'])) {
            unset($copy['metadata']['updated']);
        }
        return $copy;
    }

    private function assertOnlyOrderChanged(array $before, array $moved): void
    {
        $after = $this->readItems();
        foreach ($before as $item) {
            if (in_array($item->title, $moved, true)) {
                continue;
            }
            foreach ($after as $now) {
                if ($now->id === $item->id) {
                    $this->assertSame($this->stable($item), $this->stable($now), $item->title . ' unchanged');
                }
            }
        }
        foreach ($after as $i) {
            $this->assertIsInt($i->order);
        }
    }

    #[TestDox('order: an indent leaves no gap in the group it left')]
    public function testOrderAnIndentLeavesNoGap(): void
    {
        $before = $this->buildOutlineSite();
        $by = function ($t) use ($before) { return $this->itemIn($before, $t); };
        $result = $this->save(array(
            $this->sent($by('Home')),
            $this->sent($by('About'), array('parent' => $by('Home')->id, 'indent' => 1, 'order' => 0)),
            $this->sent($by('Contact')),
            $this->sent($by('Parent')),
            $this->sent($by('First child')),
            $this->sent($by('Second child')),
        ));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame(array(array('Home', 0), array('Contact', 1), array('Parent', 2)), $this->groupOrders(null));
        $this->assertSame(array(array('About', 0)), $this->groupOrders('Home'));
        $this->assertContiguous();
        $this->assertOnlyOrderChanged($before, array('About'));
    }

    #[TestDox('order: an outdent leaves no gap among the children it left')]
    public function testOrderAnOutdentLeavesNoGap(): void
    {
        $before = $this->buildOutlineSite();
        $by = function ($t) use ($before) { return $this->itemIn($before, $t); };
        $result = $this->save(array(
            $this->sent($by('Home')),
            $this->sent($by('About')),
            $this->sent($by('Contact')),
            $this->sent($by('Parent')),
            $this->sent($by('First child'), array('parent' => null, 'indent' => 0, 'order' => 4)),
            $this->sent($by('Second child')),
        ));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame(array(array('Home', 0), array('About', 1), array('Contact', 2), array('Parent', 3), array('First child', 4)), $this->groupOrders(null));
        $this->assertSame(array(array('Second child', 0)), $this->groupOrders('Parent'));
        $this->assertContiguous();
        $this->assertOnlyOrderChanged($before, array('First child'));
    }

    #[TestDox('order: deleting a parent moves its children up, numbered in its place')]
    public function testOrderDeletingAParentMovesItsChildrenUp(): void
    {
        $before = $this->buildOutlineSite();
        $by = function ($t) use ($before) { return $this->itemIn($before, $t); };
        $result = $this->save(array(
            $this->sent($by('Home')),
            $this->sent($by('About')),
            $this->sent($by('Contact')),
            $this->sent($by('Parent'), array('delete' => true)),
            $this->sent($by('First child')),
            $this->sent($by('Second child')),
        ));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame(array(array('Home', 0), array('About', 1), array('Contact', 2), array('First child', 3), array('Second child', 4)), $this->groupOrders(null));
        $this->assertContiguous();
        $this->assertOnlyOrderChanged($before, array('Parent', 'First child', 'Second child'));
        $first = $this->byTitle('First child');
        $this->assertNull($first->parent);
        $this->assertSame(0, $first->indent);
    }

    #[TestDox('order: deleting a page leaves no gap after it')]
    public function testOrderDeletingAPageLeavesNoGap(): void
    {
        $before = $this->buildOutlineSite();
        $by = function ($t) use ($before) { return $this->itemIn($before, $t); };
        $result = $this->save(array(
            $this->sent($by('Home')),
            $this->sent($by('About'), array('delete' => true)),
            $this->sent($by('Contact')),
            $this->sent($by('Parent')),
            $this->sent($by('First child')),
            $this->sent($by('Second child')),
        ));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame(array(array('Home', 0), array('Contact', 1), array('Parent', 2)), $this->groupOrders(null));
        $this->assertSame(array(array('First child', 0), array('Second child', 1)), $this->groupOrders('Parent'));
        $this->assertContiguous();
        $this->assertOnlyOrderChanged($before, array('About'));
    }

    #[TestDox('order: a new page at the top takes 0 and the others follow')]
    public function testOrderANewPageAtTheTop(): void
    {
        $before = $this->buildOutlineSite();
        $sent = array($this->newPage('brand-new', 'Brand new', array('order' => 0)));
        foreach (array('Home', 'About', 'Contact', 'Parent', 'First child', 'Second child') as $t) {
            $sent[] = $this->sent($this->itemIn($before, $t));
        }
        $result = $this->save($sent);
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame(array(array('Brand new', 0), array('Home', 1), array('About', 2), array('Contact', 3), array('Parent', 4)), $this->groupOrders(null));
        $this->assertContiguous();
        $this->assertOnlyOrderChanged($before, array());
        // the new page carries the flags the editor shows (D11)
        $made = $this->byTitle('Brand new');
        $this->assertTrue($made->metadata->published);
        $this->assertFalse($made->metadata->locked);
        $this->assertFalse($made->metadata->hideInMenu);
    }

    #[TestDox('order: a save that changes nothing leaves a contiguous outline as it was')]
    public function testOrderASaveThatChangesNothing(): void
    {
        $before = $this->buildOutlineSite();
        $result = $this->save(array_map(function ($i) { return $this->sent($i); }, $before));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        foreach ($before as $item) {
            $this->assertSame($item->order, $this->byId($item->id)->order, $item->title . ' keeps its order');
        }
        $this->assertOnlyOrderChanged($before, array());
    }

    #[TestDox('order: a gap left by an older save is closed by the next one')]
    public function testOrderAnOldGapIsClosed(): void
    {
        $this->buildOutlineSite();
        $file = $this->siteDir() . '/site.json';
        $manifest = json_decode(file_get_contents($file));
        $set = array('Home' => 0, 'About' => 1, 'Contact' => 10, 'Parent' => 8);
        foreach ($manifest->items as $i) {
            if (isset($set[$i->title])) {
                $i->order = $set[$i->title];
            }
        }
        file_put_contents($file, json_encode($manifest, JSON_PRETTY_PRINT));
        $before = $this->readItems();
        $result = $this->save(array_map(function ($i) { return $this->sent($i); }, $before));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame(array(array('Home', 0), array('About', 1), array('Parent', 2), array('Contact', 3)), $this->groupOrders(null));
        $this->assertContiguous();
    }

    // =========================================================================
    // delete flag
    // =========================================================================

    #[TestDox('delete: only delete === true removes a page; delete false keeps it')]
    public function testDeleteOnlyTrueRemovesAPage(): void
    {
        $this->buildTwoPageSite();
        $a = $this->byTitle('A');
        $b = $this->byTitle('B');
        $result = $this->save(array(
            $this->sent($a, array('delete' => false)),
            $this->sent($b, array('delete' => 'true')),
        ));
        $this->assertArrayHasKey('items', $result);
        $titles = $this->titles();
        sort($titles);
        $this->assertSame(array('A', 'B'), $titles, 'neither false nor a non-boolean flag deletes');
        $del = $this->save(array($this->sent($a), $this->sent($b, array('delete' => true))));
        $this->assertArrayHasKey('items', $del);
        $this->assertSame(array('A'), $this->titles());
        foreach ($del['items'] as $item) {
            $this->assertNotSame($b->id, $item->id, 'the response lists what site.json lists');
        }
    }

    #[TestDox('delete: deleting a page and its new child in one request rescues nothing')]
    public function testDeletingAPageAndItsNewChildRescuesNothing(): void
    {
        $this->buildTwoPageSite();
        $a = $this->byTitle('A');
        $b = $this->byTitle('B');
        $result = $this->save(array(
            $this->sent($a),
            $this->sent($b, array('delete' => true)),
            $this->newPage('client-child', 'Child', array(
                'parent' => $b->id,
                'indent' => 1,
                'delete' => true,
            )),
        ));
        $this->assertArrayHasKey('items', $result);
        $this->assertSame(
            array('A'),
            $this->titles(),
            'the new child is deleted through its idMap id, not rescued as an orphan'
        );
    }

    // =========================================================================
    // duplicate
    // =========================================================================

    #[TestDox('duplicate: duplicating into an existing page rewrites its content and alternate formats')]
    public function testDuplicatingIntoAnExistingPage(): void
    {
        $this->buildTwoPageSite();
        $a = $this->byTitle('A');
        $b = $this->byTitle('B');
        $result = $this->save(array($this->sent($a), $this->sent($b, array('duplicate' => $a->id))));
        $this->assertArrayHasKey('items', $result);
        $this->assertStringContainsString(
            'Content of A',
            file_get_contents($this->siteDir() . '/' . $b->location)
        );
        // (this suite's site double records the alternate format writes
        // instead of rendering them)
        $this->assertContains(
            $b->id,
            $this->haxcms->loadedSite->alternateFormatsWritten,
            'the alternate formats follow'
        );
        $this->assertStringContainsString(
            'Content of A',
            file_get_contents($this->siteDir() . '/' . $a->location),
            'the source page is untouched'
        );
    }

    #[TestDox('duplicate: a new page can duplicate another new page by its client id')]
    public function testANewPageCanDuplicateAnotherNewPage(): void
    {
        $this->buildSite();
        $result = $this->save(array(
            $this->newPage('src', 'Source', array('contents' => '<p>Source body</p>')),
            $this->newPage('copy', 'Copy', array('order' => 1, 'duplicate' => 'src')),
        ));
        $this->assertArrayHasKey('items', $result);
        $copy = $this->byTitle('Copy');
        $this->assertSame($result['idMap']->copy, $copy->id);
        $this->assertStringContainsString(
            'Source body',
            file_get_contents($this->siteDir() . '/' . $copy->location)
        );
    }

    // =========================================================================
    // slugs (HAXCMSSite::getUniqueSlugName through the route)
    // =========================================================================

    #[TestDox("slugs: pathauto nests a page's slug under its ancestors' slugs")]
    public function testPathautoNestsSlugs(): void
    {
        $this->buildSite(true);
        $result = $this->save(array(
            $this->newPage('p', 'Parent'),
            $this->newPage('c', 'Child', array('parent' => 'p', 'indent' => 1)),
            $this->newPage('g', 'Grand Child', array('parent' => 'c', 'indent' => 2)),
        ));
        $this->assertArrayHasKey('items', $result);
        $this->assertSame('parent', $this->byTitle('Parent')->slug);
        $this->assertSame('parent/child', $this->byTitle('Child')->slug);
        $this->assertSame('parent/child/grand-child', $this->byTitle('Grand Child')->slug);
    }

    /**
     * A Kit ships starter pages whose slugs do not follow the canonical rule
     * (lesson-1-introduction under lesson-1) (haxtheweb/issues#3466).
     */
    private function buildKitLikeSite(): void
    {
        $this->buildSite(true);
        $result = $this->save(array(
            $this->newPage('l', 'Lesson 1'),
            $this->newPage('i', 'Introduction', array('parent' => 'l', 'indent' => 1)),
            $this->newPage('s', 'Start Here', array('order' => 1)),
            $this->newPage('o', 'Other', array('order' => 2)),
        ));
        $this->assertArrayHasKey('items', $result);
        $file = $this->siteDir() . '/site.json';
        $json = json_decode(file_get_contents($file));
        foreach ($json->items as $item) {
            if ($item->title === 'Introduction') {
                $item->slug = 'lesson-1-introduction';
            }
        }
        file_put_contents($file, json_encode($json, JSON_PRETTY_PRINT));
    }

    #[TestDox('slugs: a save that leaves a branch alone keeps its non-canonical slugs')]
    public function testASaveThatLeavesABranchAloneKeepsItsNonCanonicalSlugs(): void
    {
        $this->buildKitLikeSite();
        $items = $this->readItems();
        $startHere = $this->byTitle('Start Here');
        $sent = array();
        foreach ($items as $item) {
            $sent[] = $item->title === 'Other'
                ? $this->sent($item, array('parent' => $startHere->id, 'indent' => 1, 'order' => 0))
                : $this->sent($item);
        }
        $result = $this->save($sent);
        $this->assertArrayHasKey('items', $result);
        $this->assertSame('lesson-1-introduction', $this->byTitle('Introduction')->slug);
        $this->assertSame('lesson-1', $this->byTitle('Lesson 1')->slug);
        $this->assertSame('start-here/other', $this->byTitle('Other')->slug);
    }

    #[TestDox('slugs: renaming a parent re-slugs its non-canonical children')]
    public function testRenamingAParentReslugsItsNonCanonicalChildren(): void
    {
        $this->buildKitLikeSite();
        $sent = array();
        foreach ($this->readItems() as $item) {
            $sent[] = $item->title === 'Lesson 1'
                ? $this->sent($item, array('title' => 'Lesson One', 'slug' => ''))
                : $this->sent($item);
        }
        $result = $this->save($sent);
        $this->assertArrayHasKey('items', $result);
        $this->assertSame('lesson-one', $this->byTitle('Lesson One')->slug);
        $this->assertSame('lesson-one/introduction', $this->byTitle('Introduction')->slug);
    }

    #[TestDox("slugs: pathauto off keeps a child's slug flat")]
    public function testPathautoOffKeepsAChildSlugFlat(): void
    {
        $this->buildSite(false);
        $result = $this->save(array(
            $this->newPage('p', 'Parent'),
            $this->newPage('c', 'Child', array('parent' => 'p', 'indent' => 1, 'slug' => 'child')),
            $this->newPage('d', 'Derived', array('parent' => 'p', 'indent' => 1, 'order' => 1)),
        ));
        $this->assertArrayHasKey('items', $result);
        $this->assertSame('child', $this->byTitle('Child')->slug);
        // a page sent without a slug gets one from its title; with pathauto
        // off a new page's derived slug still nests
        $this->assertSame('parent/derived', $this->byTitle('Derived')->slug);
    }

    #[TestDox('slugs: clashing slugs are numbered -1, -2 in request order')]
    public function testClashingSlugsAreNumbered(): void
    {
        $this->buildSite(true);
        $result = $this->save(array(
            $this->newPage('p', 'Parent'),
            $this->newPage('s1', 'Same', array('parent' => 'p', 'indent' => 1, 'order' => 0)),
            $this->newPage('s2', 'Same', array('parent' => 'p', 'indent' => 1, 'order' => 1)),
            $this->newPage('s3', 'Same', array('parent' => 'p', 'indent' => 1, 'order' => 2)),
        ));
        $this->assertArrayHasKey('items', $result);
        $idMap = $result['idMap'];
        $this->assertSame('parent/same', $this->byId($idMap->s1)->slug);
        $this->assertSame('parent/same-1', $this->byId($idMap->s2)->slug);
        $this->assertSame('parent/same-2', $this->byId($idMap->s3)->slug);
        // saving the same outline again keeps every page's own slug
        $again = $this->save(array_map(function ($item) {
            return $this->sent($item);
        }, $this->readItems()));
        $this->assertArrayHasKey('items', $again);
        $this->assertSame('parent/same', $this->byId($idMap->s1)->slug);
        $this->assertSame('parent/same-1', $this->byId($idMap->s2)->slug);
        $this->assertSame('parent/same-2', $this->byId($idMap->s3)->slug);
    }

    #[TestDox('slugs: an ancestor with an empty slug adds no leading slash')]
    public function testAnEmptyAncestorSlugAddsNoLeadingSlash(): void
    {
        $this->buildSite(true);
        $this->assertArrayHasKey('items', $this->save(array($this->newPage('p', 'Parent'))));
        // a legacy site.json can hold a page whose slug is empty
        $site = $this->reloadSite();
        $parent = $site->manifest->items[0];
        $parent->slug = '';
        $site->manifest->save(false);
        $child = $this->save(array(
            $this->newPage('c', 'Child', array('parent' => $parent->id, 'indent' => 1)),
        ));
        $this->assertArrayHasKey('items', $child);
        $this->assertSame('child', $this->byTitle('Child')->slug);
    }

    #[TestDox('slugs: an ancestor with an empty slug adds no leading slash, even when the slug clashes')]
    public function testAnEmptyAncestorSlugAddsNoLeadingSlashOnAClash(): void
    {
        $this->buildSite(true);
        $this->assertArrayHasKey('items', $this->save(array(
            $this->newPage('p', 'Parent'),
            $this->newPage('o', 'Child', array('order' => 1)),
        )));
        $site = $this->reloadSite();
        foreach ($site->manifest->items as $item) {
            if ($item->title === 'Parent') {
                $parent = $item;
            }
        }
        $parent->slug = '';
        $site->manifest->save(false);
        // "child" is taken by the top-level page
        $child = $this->save(array(
            $this->newPage('c', 'Child', array('parent' => $parent->id, 'indent' => 1)),
        ));
        $this->assertArrayHasKey('items', $child);
        $this->assertSame('child-1', $this->byId($child['idMap']->c)->slug);
    }

    #[TestDox("slugs: an empty-slug ancestor between two others adds no '//'")]
    public function testAnEmptyMiddleAncestorSlugAddsNoDoubleSlash(): void
    {
        $this->buildSite(true);
        $this->assertArrayHasKey('items', $this->save(array(
            $this->newPage('g', 'Grand'),
            $this->newPage('p', 'Parent', array('parent' => 'g', 'indent' => 1)),
        )));
        $site = $this->reloadSite();
        foreach ($site->manifest->items as $item) {
            if ($item->title === 'Parent') {
                $parent = $item;
            }
        }
        $parent->slug = '';
        $site->manifest->save(false);
        $child = $this->save(array(
            $this->newPage('c', 'Child', array('parent' => $parent->id, 'indent' => 2)),
        ));
        $this->assertArrayHasKey('items', $child);
        $this->assertSame('grand/child', $this->byId($child['idMap']->c)->slug);
    }

    // =========================================================================
    // the site methods every outline save goes through
    // =========================================================================

    #[TestDox("site methods: updateNode writes site.json in the manifest's order by default")]
    public function testUpdateNodePersistsWithoutReordering(): void
    {
        $this->buildTwoPageSite();
        $site = $this->reloadSite();
        // the manifest lists B (order 1) before A (order 0)
        $site->manifest->items = array_reverse($site->manifest->items);
        $b = $site->manifest->items[0];
        $b->title = 'B renamed';
        $this->assertSame($b, $site->updateNode($b), 'returns the page it stored');
        $this->assertSame(array('B renamed', 'A'), $this->titles(), 'persisted without re-sorting the outline');
    }

    #[TestDox('site methods: updateNode with persist false changes memory only')]
    public function testUpdateNodeWithoutPersistChangesMemoryOnly(): void
    {
        $this->buildTwoPageSite();
        $site = $this->reloadSite();
        foreach ($site->manifest->items as $item) {
            if ($item->title === 'A') {
                $a = $item;
            }
        }
        $a->title = 'A in memory';
        $this->assertSame($a, $site->updateNode($a, false));
        $this->assertSame('A in memory', $site->loadNode($a->id)->title);
        $this->assertSame($a->id, $this->byTitle('A')->id, 'site.json is not written');
    }

    #[TestDox('site methods: updateNode and deleteNode answer false for a page the site does not have')]
    public function testUnknownNodeAnswersFalse(): void
    {
        $this->buildTwoPageSite();
        $site = $this->reloadSite();
        $before = file_get_contents($this->siteDir() . '/site.json');
        $stranger = clone $site->manifest->items[0];
        $stranger->id = 'not-in-this-site';
        $this->assertFalse($site->updateNode($stranger));
        $this->assertFalse($site->deleteNode($stranger));
        $this->assertCount(2, $site->manifest->items);
        $this->assertSame($before, file_get_contents($this->siteDir() . '/site.json'), 'site.json untouched');
    }

    #[TestDox('site methods: deleteNode removes the page from site.json and answers true')]
    public function testDeleteNodeRemovesThePage(): void
    {
        $this->buildTwoPageSite();
        $this->assertArrayHasKey('items', $this->save(array(
            $this->sent($this->byTitle('A')),
            $this->sent($this->byTitle('B')),
            $this->newPage('c', 'C', array('order' => 2)),
        )));
        $site = $this->reloadSite();
        // the manifest lists C (order 2), B, A (order 0)
        $site->manifest->items = array_reverse($site->manifest->items);
        foreach ($site->manifest->items as $item) {
            if ($item->title === 'B') {
                $b = $item;
            }
        }
        $this->assertTrue($site->deleteNode($b));
        $this->assertSame(array('C', 'A'), $this->titles(), 'persisted without re-sorting the outline');
    }

    // =========================================================================
    // page file references (metadata.files)
    // =========================================================================

    #[TestDox('files: a page saved without contents keeps the file references its content has')]
    public function testAPageSavedWithoutContentsKeepsItsFileReferences(): void
    {
        $this->buildSite();
        mkdir($this->siteDir() . '/files', 0777, true);
        file_put_contents($this->siteDir() . '/files/photo.jpg', 'jpg');
        $this->assertArrayHasKey('items', $this->save(array(
            $this->newPage('a', 'A', array('contents' => '<p><img src="files/photo.jpg"></p>')),
            $this->newPage('b', 'B', array('order' => 1, 'contents' => '<p>no files</p>')),
        )));
        $a = $this->byTitle('A');
        $this->assertCount(1, $a->metadata->files, 'the reference is tracked');
        $uuid = $a->metadata->files[0];
        // a reorder sends no contents: the references are read from the page file
        $this->assertArrayHasKey('items', $this->save(array(
            $this->sent($this->byTitle('B'), array('order' => 0)),
            $this->sent($a, array('order' => 1)),
        )));
        $this->assertSame(array($uuid), $this->byTitle('A')->metadata->files);
        $this->assertSame(array(), $this->byTitle('B')->metadata->files);
        // new contents replace the set
        $this->assertArrayHasKey('items', $this->save(array(
            $this->sent($this->byTitle('A'), array('contents' => '<p>image removed</p>')),
        )));
        $this->assertSame(array(), $this->byTitle('A')->metadata->files);
    }

    #[TestDox('alternate formats: a new page sent without contents still gets its sidecar files')]
    public function testANewPageWithoutContentsGetsItsSidecars(): void
    {
        $this->buildSite();
        $result = $this->save(array($this->newPage('a', 'A')));
        $this->assertArrayHasKey('items', $result);
        // (this suite's site double records the alternate format writes
        // instead of rendering them)
        $this->assertContains(
            $this->byTitle('A')->id,
            $this->haxcms->loadedSite->alternateFormatsWritten,
            'the sidecar files are written'
        );
    }

    #[TestDox("alternate formats: a save that sends no contents leaves an existing page's sidecar files alone")]
    public function testASaveWithoutContentsLeavesExistingSidecarsAlone(): void
    {
        $this->buildTwoPageSite();
        $a = $this->byTitle('A');
        $result = $this->save(array(
            $this->sent($a, array('title' => 'A renamed')),
            $this->sent($this->byTitle('B')),
        ));
        $this->assertArrayHasKey('items', $result);
        $this->assertSame(array(), $this->haxcms->loadedSite->alternateFormatsWritten);
    }

    // =========================================================================
    // contents
    // =========================================================================

    #[TestDox('contents: null or empty contents leave the page as it is')]
    public function testNullOrEmptyContentsLeaveThePageAlone(): void
    {
        $this->buildTwoPageSite();
        $a = $this->byTitle('A');
        $b = $this->byTitle('B');
        $result = $this->save(array(
            $this->sent($a, array('contents' => null)),
            $this->sent($b, array('contents' => '')),
        ));
        $this->assertArrayHasKey('items', $result);
        $this->assertSame('<p>Content of A</p>', file_get_contents($this->siteDir() . '/' . $a->location));
        $this->assertSame('<p>Content of B</p>', file_get_contents($this->siteDir() . '/' . $b->location));
    }

    // =========================================================================
    // failure
    // =========================================================================

    #[TestDox('failure: a crash on the first page writes nothing')]
    public function testACrashOnTheFirstPageWritesNothing(): void
    {
        $this->buildTwoPageSite();
        $a = $this->byTitle('A');
        // A's page file is gone, so the save re-creates it from the
        // boilerplate, and that copy fails
        unlink($this->siteDir() . '/' . $a->location);
        rmdir(dirname($this->siteDir() . '/' . $a->location));
        $siteJson = file_get_contents($this->siteDir() . '/site.json');
        SaveOutlineBehaviorsTestSite::$failCopy = true;
        $thrown = null;
        try {
            $this->save(array(
                $this->sent($a, array('title' => 'A renamed')),
                $this->sent($this->byTitle('B')),
            ));
        } catch (Throwable $e) {
            $thrown = $e;
        } finally {
            SaveOutlineBehaviorsTestSite::$failCopy = false;
        }
        $this->assertNotNull($thrown, 'the failure propagates');
        $this->assertSame('copy failed', $thrown->getMessage());
        $this->assertSame($siteJson, file_get_contents($this->siteDir() . '/site.json'), 'site.json untouched');
        $this->assertSame(0, $this->haxcms->loadedSite->feedRebuilds, 'the feeds are not rebuilt');
    }

    #[TestDox("failure: a crash after the structure is saved keeps the new pages' folders")]
    public function testACrashAfterTheStructureIsSavedKeepsNewFolders(): void
    {
        $this->buildTwoPageSite();
        // the delete pass fails after the outline (with the new page) was written
        SaveOutlineBehaviorsTestSite::$failCommitPrefix = 'Page deleted';
        $thrown = null;
        try {
            $this->save(array(
                $this->sent($this->byTitle('A')),
                $this->sent($this->byTitle('B'), array('delete' => true)),
                $this->newPage('n', 'New', array('order' => 2)),
            ));
        } catch (Throwable $e) {
            $thrown = $e;
        } finally {
            SaveOutlineBehaviorsTestSite::$failCommitPrefix = null;
        }
        $this->assertNotNull($thrown, 'the failure propagates');
        $this->assertSame('commit failed', $thrown->getMessage());
        $created = $this->byTitle('New');
        $this->assertNotNull($created, 'site.json lists the new page');
        $this->assertFileExists($this->siteDir() . '/' . $created->location, 'and its page folder is still there');
    }

    // =========================================================================
    // contents and delete, as the client sees them
    // =========================================================================

    #[TestDox('contents: new contents on an existing page rewrite its sidecar files')]
    public function testNewContentsOnAnExistingPageRewriteItsSidecars(): void
    {
        $this->buildTwoPageSite();
        $a = $this->byTitle('A');
        $result = $this->save(array($this->sent($a, array('contents' => '<p>Rewritten body</p>'))));
        $this->assertArrayHasKey('items', $result);
        // (this suite's site double records the alternate format writes
        // instead of rendering them)
        $this->assertSame(array($a->id), $this->haxcms->loadedSite->alternateFormatsWritten);
        $this->assertSame('<p>Rewritten body</p>', file_get_contents($this->siteDir() . '/' . $a->location));
    }

    #[TestDox('contents: contents that are not HTML are refused with a 400')]
    // =========================================================================
    // metadata.updated: when a page last changed (haxtheweb/issues#3559 S3)
    // =========================================================================

    /** stamp every page with an old date, as if it was last changed long ago */
    private function agePages(): void
    {
        $file = $this->siteDir() . '/site.json';
        $manifest = json_decode(file_get_contents($file));
        foreach ($manifest->items as $item) {
            $item->metadata->updated = 1000000;
        }
        file_put_contents($file, json_encode($manifest));
    }

    private function updatedDates(): array
    {
        $out = array();
        foreach ($this->readItems() as $item) {
            $out[$item->title] = $item->metadata->updated === 1000000 ? 'kept' : 'new';
        }
        return $out;
    }

    public function testUpdatedASaveThatChangesNothingKeepsEveryPagesDate(): void
    {
        $this->buildTwoPageSite(true);
        $this->agePages();
        $result = $this->save(array_map(function ($i) { return $this->sent($i); }, $this->readItems()));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame(array('A' => 'kept', 'B' => 'kept'), $this->updatedDates());
    }

    public function testUpdatedOnlyThePageASaveRenamesGetsANewDate(): void
    {
        $this->buildTwoPageSite(true);
        $this->agePages();
        $result = $this->save(array(
            $this->sent($this->byTitle('A')),
            $this->sent($this->byTitle('B'), array('title' => 'Renamed')),
        ));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame(array('A' => 'kept', 'Renamed' => 'new'), $this->updatedDates());
    }

    public function testUpdatedAMovedPageAndAPageGivenNewContentGetANewDate(): void
    {
        $this->buildTwoPageSite(false);
        $this->agePages();
        $a = $this->byTitle('A');
        $result = $this->save(array(
            $this->sent($a),
            $this->sent($this->byTitle('B'), array('parent' => $a->id, 'indent' => 1, 'order' => 0)),
        ));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame(array('A' => 'kept', 'B' => 'new'), $this->updatedDates());
        $this->agePages();
        $result = $this->save(array(
            $this->sent($this->byTitle('A'), array('contents' => '<p>Rewritten</p>')),
            $this->sent($this->byTitle('B')),
        ));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame(array('A' => 'new', 'B' => 'kept'), $this->updatedDates());
    }

    public function testUpdatedAddingAPageDatesTheNewPageAndLeavesTheOthers(): void
    {
        $this->buildTwoPageSite(true);
        $this->agePages();
        $items = array_map(function ($i) { return $this->sent($i); }, $this->readItems());
        $items[] = $this->newPage('c', 'C', array('order' => 2));
        $result = $this->save($items);
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame(array('A' => 'kept', 'B' => 'kept', 'C' => 'new'), $this->updatedDates());
    }

    public function testUpdatedAPageAddedAtTheTopLeavesThePagesItMovesDown(): void
    {
        $this->buildTwoPageSite(true);
        $this->agePages();
        $items = array($this->newPage('c', 'C', array('order' => 0)));
        foreach (array('A', 'B') as $position => $title) {
            $items[] = $this->sent($this->byTitle($title), array('order' => $position + 1));
        }
        $result = $this->save($items);
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame(1, $this->byTitle('A')->order);
        $this->assertSame(2, $this->byTitle('B')->order);
        $dates = $this->updatedDates();
        ksort($dates);
        $this->assertSame(array('A' => 'kept', 'B' => 'kept', 'C' => 'new'), $dates);
    }

    public static function reorderings(): array
    {
        return array(
            'a page moved to the top' => array('EABCD', 'E'),
            'a page moved to the end' => array('BCDEA', 'A'),
            'a page moved past two others' => array('ACDBE', 'B'),
            'two pages moved' => array('CABED', 'CDE'),
            // nothing says which of the two was moved
            'two neighbors trading places' => array('ACBDE', 'BC'),
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reorderings')]
    public function testUpdatedAMovedPageGetsANewDateAndThePagesItPassesDoNot(string $sequence, string $dated): void
    {
        $this->buildSite(true);
        $items = array();
        foreach (str_split('ABCDE') as $order => $title) {
            $items[] = $this->newPage(strtolower($title), $title, array('order' => $order));
        }
        $this->assertArrayHasKey('items', $this->save($items));
        $this->agePages();
        $items = array();
        foreach (str_split($sequence) as $order => $title) {
            $items[] = $this->sent($this->byTitle($title), array('order' => $order));
        }
        $result = $this->save($items);
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $new = array_keys($this->updatedDates(), 'new', true);
        sort($new);
        $this->assertSame($dated, implode('', $new));
    }

    public function testUpdatedDeletingAPageLeavesThePagesThatMoveUp(): void
    {
        $this->buildTwoPageSite(true);
        $this->agePages();
        $result = $this->save(array(
            $this->sent($this->byTitle('A'), array('delete' => true)),
            $this->sent($this->byTitle('B'), array('order' => 0)),
        ));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame(0, $this->byTitle('B')->order);
        $this->assertSame(array('B' => 'kept'), $this->updatedDates());
    }

    public function testTagsSentAsAListAreKeptAsPlainText(): void
    {
        $this->buildTwoPageSite(true);
        $tags = array('Quality & taste', "Tom's", 'a < b');
        $a = $this->byTitle('A');
        $sent = $this->sent($a);
        $sent = json_decode(json_encode($sent), true);
        $sent['metadata']['tags'] = $tags;
        $result = $this->save(array(json_decode(json_encode($sent)), $this->sent($this->byTitle('B'))));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame($tags, $this->byTitle('A')->metadata->tags);
        // a rename elsewhere sends them back, and leaves the page alone
        $this->agePages();
        $result = $this->save(array(
            $this->sent($this->byTitle('A')),
            $this->sent($this->byTitle('B'), array('title' => 'Renamed')),
        ));
        $this->assertArrayHasKey('items', $result, json_encode($result));
        $this->assertSame($tags, $this->byTitle('A')->metadata->tags);
        $this->assertSame(array('A' => 'kept', 'Renamed' => 'new'), $this->updatedDates());
    }

    public function testContentsThatAreNotHtmlAreRefused(): void
    {
        $this->buildTwoPageSite();
        $a = $this->byTitle('A');
        $result = $this->save(array($this->sent($a, array('contents' => 'just text'))));
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('invalid page contents', $result['__failed']['message']);
        $this->assertSame('<p>Content of A</p>', file_get_contents($this->siteDir() . '/' . $a->location));
    }

    #[TestDox("delete: a deleted page is committed as 'Page deleted: <title> (<id>)'")]
    public function testADeletedPageIsCommitted(): void
    {
        $this->buildTwoPageSite();
        $b = $this->byTitle('B');
        $result = $this->save(array($this->sent($this->byTitle('A')), $this->sent($b, array('delete' => true))));
        $this->assertArrayHasKey('items', $result);
        $this->assertContains('Page deleted: B (' . $b->id . ')', $this->haxcms->loadedSite->gitCommits);
    }
}

/**
 * OperationsTestHaxcms subclass with the outlineSchema (newItem for new
 * pages) seam saveOutline needs.
 */
class SaveOutlineBehaviorsTestHaxcms extends OperationsTestHaxcms
{
    public $outlineSchema;
    /** use HAXCMS's own slug rule (keeps "/") instead of the test stand-in */
    public $realSlugRule = false;

    public function generateSlugName($name)
    {
        if (!$this->realSlugRule) {
            return parent::generateSlugName($name);
        }
        $real = (new ReflectionClass('HAXCMS'))->newInstanceWithoutConstructor();
        return $real->generateSlugName($name);
    }

    public function __construct()
    {
        parent::__construct();
        $this->outlineSchema = new JSONOutlineSchema();
    }
}

/**
 * HAXCMSSite double: records git commits and alternate-format writes; real
 * manifest, loadNode, updateNode, addItem, deleteNode, recurseCopy and
 * getPageContent.
 */
class SaveOutlineBehaviorsTestSite extends HAXCMSSite
{
    public $gitCommits = array();
    public $alternateFormatsWritten = array();

    public static $failCommitPrefix = null;

    public function gitCommit($msg = 'Committed changes')
    {
        if (self::$failCommitPrefix !== null && strpos($msg, self::$failCommitPrefix) === 0) {
            throw new RuntimeException('commit failed');
        }
        $this->gitCommits[] = $msg;
        return true;
    }

    public function rebuildManagedFiles($templates = array())
    {
        return null;
    }

    public $feedRebuilds = 0;
    public static $failCopy = false;

    public function updateAlternateFormats($format = null)
    {
        $this->feedRebuilds++;
        return null;
    }

    public function writePageAlternateFormats($page, $htmlContent = '')
    {
        $this->alternateFormatsWritten[] = is_object($page) ? $page->id : strval($page);
        return true;
    }

    public function recurseCopy($src, $dst, $skip = array())
    {
        if (self::$failCopy) {
            throw new RuntimeException('copy failed');
        }
        return parent::recurseCopy($src, $dst, $skip);
    }
}
