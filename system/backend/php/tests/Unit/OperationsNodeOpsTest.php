<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/OperationsTestHaxcms.php';

/**
 * Characterization tests for the node-mutation Operations routes:
 * createNode, deleteNode, saveNodeDetails, saveOutline.
 *
 * Each route applies the same two-gate seam before any filesystem mutation:
 *   - site_token: validateRequestToken($site_token, user:sitename) -> 403
 *     'invalid site token'.
 *   - platform: $this->platformAllows($site, $capability) -> 403 when a
 *     platform.features flag is explicitly false.
 *
 * Happy-path slices run the REAL mutation logic (JSONOutlineSchema::save,
 * recurseCopy, manifest addItem/unset, order swap) against a temp site.json
 * fixture. git/twig collaborators (gitCommit, rebuildManagedFiles,
 * updateAlternateFormats, writePageAlternateFormats) are stubbed via a
 * HAXCMSSite test subclass so no git binary or twig template tree is needed.
 * Expected mutation values are derived from the route contract (item count
 * change, page-dir creation, order swap, tree-order reorder) and verified
 * independently by reading the persisted site.json back from disk.
 */
class OperationsNodeOpsTest extends TestCase
{
    private $haxcms;
    private $ops;
    private $savedHaxcms;
    private $savedServerSoftware;
    private $tmpRoot;
    private $bodyFixtureDir = null;
    private $siteName = 'my-site';

    protected function setUp(): void
    {
        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        if (isset($_SERVER['SERVER_SOFTWARE'])) {
            $this->savedServerSoftware = $_SERVER['SERVER_SOFTWARE'];
        }
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';

        // HAXCMS_ROOT is process-global (define can't be undone). Point at a
        // stable temp base so the boilerplate page template persists across
        // tests; per-test site fixtures live in their own uniqid subdirs.
        if (!defined('HAXCMS_ROOT')) {
            define('HAXCMS_ROOT', sys_get_temp_dir() . '/haxcms_ops_node_root');
        }
        $this->ensureBoilerplate();

        $this->tmpRoot = sys_get_temp_dir() . '/haxcms_ops_node_' . uniqid();
        $this->buildSiteFixture();

        // Install the mock as $GLOBALS['HAXCMS'] BEFORE loading the site,
        // because HAXCMSSite::load() calls $GLOBALS['HAXCMS']->cleanTitle().
        $this->haxcms = new OperationsNodeTestHaxcms();
        $this->haxcms->configDirectory = $this->tmpRoot . '/_config';
        mkdir($this->haxcms->configDirectory, 0777, true);
        $GLOBALS['HAXCMS'] = $this->haxcms;

        $site = new OperationsNodeTestSite();
        $site->load($this->tmpRoot, '/', $this->siteName);
        $this->haxcms->loadedSite = $site;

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
        if ($this->bodyFixtureDir !== null) {
            $this->rrmdir($this->bodyFixtureDir);
            $this->bodyFixtureDir = null;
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
            // is_link BEFORE is_dir: is_dir() follows symlinks, so checking it
            // first would recurse INTO the symlink target and delete real repo
            // dirs (e.g. <repoRoot>/build via a newSite ../../build symlink).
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

    /**
     * Ensure the boilerplate page/default template exists under HAXCMS_ROOT
     * so recurseCopy has a source to copy from. Idempotent across tests.
     */
    private function ensureBoilerplate(): void
    {
        $boilerplateDir = HAXCMS_ROOT . '/system/boilerplate/page/default';
        if (!is_dir($boilerplateDir)) {
            mkdir($boilerplateDir, 0777, true);
        }
        if (!file_exists($boilerplateDir . '/index.html')) {
            file_put_contents($boilerplateDir . '/index.html', '<p>Default page content</p>');
        }
    }

    /**
     * Build a minimal temp site fixture: site.json with 2 top-level items
     * (item-a order 0, item-b order 1) plus on-disk page files so saveOutline's
     * getValidatedOutlineWriteTarget containment check passes.
     */
    private function buildSiteFixture(): void
    {
        $siteDir = $this->tmpRoot . '/' . $this->siteName;
        mkdir($siteDir . '/pages/item-a', 0777, true);
        mkdir($siteDir . '/pages/item-b', 0777, true);
        file_put_contents($siteDir . '/pages/item-a/index.html', '<p>Content A</p>');
        file_put_contents($siteDir . '/pages/item-b/index.html', '<p>Content B</p>');

        $manifest = (object)array(
            'id' => 'site-uuid',
            'title' => 'Test Site',
            'author' => '',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => (object)array(
                'site' => (object)array(
                    'name' => $this->siteName,
                    'settings' => (object)array('pathauto' => false),
                ),
                'platform' => (object)array(
                    'features' => (object)array(),
                ),
            ),
            'items' => array(
                (object)array(
                    'id' => 'item-a',
                    'indent' => 0,
                    'location' => 'pages/item-a/index.html',
                    'slug' => 'item-a',
                    'order' => 0,
                    'parent' => null,
                    'title' => 'Item A',
                    'description' => '',
                    'metadata' => (object)array('created' => 1000000, 'updated' => 1000000),
                ),
                (object)array(
                    'id' => 'item-b',
                    'indent' => 0,
                    'location' => 'pages/item-b/index.html',
                    'slug' => 'item-b',
                    'order' => 1,
                    'parent' => null,
                    'title' => 'Item B',
                    'description' => '',
                    'metadata' => (object)array('created' => 1000000, 'updated' => 1000000),
                ),
            ),
        );
        file_put_contents($siteDir . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
    }

    private function siteJsonPath(): string
    {
        return $this->tmpRoot . '/' . $this->siteName . '/site.json';
    }

    /**
     * Read the persisted site.json and return the decoded items as a flat
     * list (handles both array and object encodings that can result from
     * save(false) after an unset).
     */
    private function readPersistedItems(): array
    {
        $raw = file_get_contents($this->siteJsonPath());
        $decoded = json_decode($raw);
        $items = array();
        if (isset($decoded->items)) {
            foreach ($decoded->items as $item) {
                $items[] = $item;
            }
        }
        return $items;
    }

    private function disablePlatformFeature(string $feature): void
    {
        $site = $this->haxcms->loadedSite;
        if (!isset($site->manifest->metadata->platform)) {
            $site->manifest->metadata->platform = new stdClass();
        }
        if (!isset($site->manifest->metadata->platform->features)) {
            $site->manifest->metadata->platform->features = new stdClass();
        }
        $site->manifest->metadata->platform->features->$feature = false;
    }

    // =========================================================================
    // createNode — site_token gate
    // =========================================================================

    public function testCreateNodeFailsWithInvalidSiteToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array(
            'site_token' => 'bad',
            'site' => array('name' => $this->siteName),
            'node' => array('title' => 'New Page'),
        );
        $result = $this->ops->createNode();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid site token', $result['__failed']['message']);
    }

    // =========================================================================
    // createNode — platformAllows gate (addPage)
    // =========================================================================

    public function testCreateNodeFailsWhenAddPageDisabled(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->disablePlatformFeature('addPage');
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('title' => 'New Page'),
        );
        $result = $this->ops->createNode();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('Adding pages is disabled for this site', $result['__failed']['message']);
    }

    // =========================================================================
    // createNode — happy path (single node, no items bulk)
    // =========================================================================

    public function testCreateNodeAddsItemAndCreatesPageDir(): void
    {
        $this->haxcms->validRequestToken = true;
        $initialCount = count($this->haxcms->loadedSite->manifest->items);
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('title' => 'New Page'),
        );
        $result = $this->ops->createNode();

        $this->assertSame(200, $result['status']);
        $this->assertSame('New Page', $result['data']->title);
        $newId = $result['data']->id;
        $this->assertNotSame('', $newId);

        // Observable mutation 1: page directory created on disk via recurseCopy
        $pageFile = $this->tmpRoot . '/' . $this->siteName . '/pages/' . $newId . '/index.html';
        $this->assertTrue(file_exists($pageFile), 'Page directory + index.html created');

        // Observable mutation 2: manifest item count increased by 1
        $this->assertSame($initialCount + 1, count($this->haxcms->loadedSite->manifest->items));

        // Independent source of truth: persisted site.json carries the new item
        $persisted = $this->readPersistedItems();
        $ids = array();
        foreach ($persisted as $item) {
            $ids[] = $item->id;
        }
        $this->assertContains($newId, $ids);
        $this->assertSame($initialCount + 1, count($persisted));
    }

    public function testCreateNodeTitledNullOrBlankGetsTheDefaultTitle(): void
    {
        $this->haxcms->validRequestToken = true;
        foreach (array('null', ' NULL ', '   ') as $title) {
            $this->ops->params = array(
                'site_token' => 'good',
                'site' => array('name' => $this->siteName),
                'node' => array('title' => $title),
            );
            $result = $this->ops->createNode();
            $this->assertSame(200, $result['status'], $title);
            $this->assertSame('New page', $result['data']->title, $title);
        }
    }

    public function testCreateNodeTakesTheOrderItAsksForAndTheRestMoveDown(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('title' => 'Wedge'),
            'order' => 1,
        );
        $result = $this->ops->createNode();
        $this->assertSame(200, $result['status']);
        $this->assertSame(1, (int) $result['data']->order);
        $orders = array();
        foreach ($this->readPersistedItems() as $item) {
            $orders[$item->title] = (int) $item->order;
        }
        $this->assertEquals(array('Item A' => 0, 'Item B' => 2, 'Wedge' => 1), $orders);
    }

    public function testCreateNodeCountsTheOrderAsAPositionWhenSiblingsHaveAGap(): void
    {
        // Item A at 0, Item B at 5: the front end sees them at positions 0
        // and 1, so "add after Item A" sends order 1 and the page must land
        // between them, with the group numbered 0..n-1
        $this->haxcms->validRequestToken = true;
        $this->haxcms->loadedSite->loadNode('item-b')->order = 5;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('title' => 'After A'),
            'order' => 1,
        );
        $result = $this->ops->createNode();
        $this->assertSame(200, $result['status']);
        $orders = array();
        foreach ($this->readPersistedItems() as $item) {
            $orders[$item->title] = (int) $item->order;
        }
        $this->assertEquals(array('Item A' => 0, 'After A' => 1, 'Item B' => 2), $orders);
    }

    public function testCompactSiblingOrdersNumbersEachGroupWithoutGaps(): void
    {
        $item = function ($id, $parent, $order) {
            return (object) array('id' => $id, 'parent' => $parent, 'order' => $order);
        };
        $items = array(
            $item('a', null, 0),
            $item('b', null, 4),
            $item('c', 'a', 3),
            $item('d', null, 4),
            $item('e', 'a', 9),
        );
        $this->assertTrue(OutlineUpkeep::compactSiblingOrders($items));
        $orders = array();
        foreach ($items as $entry) {
            $orders[$entry->id] = $entry->order;
        }
        // ties keep their array position (b before d); same as haxcms-nodejs
        $this->assertSame(array('a' => 0, 'b' => 1, 'c' => 0, 'd' => 2, 'e' => 1), $orders);
        $this->assertFalse(OutlineUpkeep::compactSiblingOrders($items));
        // a page left out keeps its order and is not counted
        $items[] = $item('new', null, 1);
        OutlineUpkeep::compactSiblingOrders($items, $items[5]);
        $this->assertSame(1, $items[5]->order);
        $this->assertSame(2, $items[3]->order);
    }

    public function testCreateNodeWithoutAnOrderGoesToTheEndAndIndentIsItsDepth(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('title' => 'Last'),
        );
        $result = $this->ops->createNode();
        $this->assertSame(200, $result['status']);
        $this->assertSame(2, (int) $result['data']->order);
        $this->assertSame(0, (int) $result['data']->indent);

        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('title' => 'Child'),
            'parent' => 'item-a',
        );
        $child = $this->ops->createNode();
        $this->assertSame(200, $child['status']);
        $this->assertSame('item-a', $child['data']->parent);
        $this->assertSame(0, (int) $child['data']->order);
        $this->assertSame(1, (int) $child['data']->indent);
    }

    public function testDeleteNodeRefusesALockedPage(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->haxcms->loadedSite->loadNode('item-a')->metadata->locked = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('id' => 'item-a'),
        );
        $result = $this->ops->deleteNode();
        $this->assertSame(423, $result['__failed']['status']);
        $this->assertSame('locked', $result['__failed']['reason']);
        $this->assertNotFalse($this->haxcms->loadedSite->loadNode('item-a'));
    }

    public function testDeleteNodeMovesChildrenToTheTopLevelWithAddressesToMatch(): void
    {
        $this->haxcms->validRequestToken = true;
        $site = $this->haxcms->loadedSite;
        $site->manifest->metadata->site->settings->pathauto = true;
        $child = $site->loadNode('item-b');
        $child->parent = 'item-a';
        $child->indent = 1;
        $child->order = 0;
        $child->slug = 'item-a/item-b';
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('id' => 'item-a'),
        );
        $result = $this->ops->deleteNode();
        $this->assertSame(200, $result['status']);
        $persisted = $this->readPersistedItems();
        $this->assertCount(1, $persisted);
        $this->assertNull($persisted[0]->parent);
        $this->assertSame('item-b', $persisted[0]->slug);
        $this->assertSame(0, (int) $persisted[0]->indent);
    }

    public function testDeleteNodeLeavesNoGapInItsSiblingsOrders(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('id' => 'item-a'),
        );
        $result = $this->ops->deleteNode();
        $this->assertSame(200, $result['status']);
        $persisted = $this->readPersistedItems();
        $this->assertCount(1, $persisted);
        $this->assertSame('item-b', $persisted[0]->id);
        $this->assertSame(0, (int) $persisted[0]->order);
    }

    // =========================================================================
    // deleteNode — site_token gate
    // =========================================================================

    public function testDeleteNodeFailsWithInvalidSiteToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array(
            'site_token' => 'bad',
            'site' => array('name' => $this->siteName),
            'node' => array('id' => 'item-a'),
        );
        $result = $this->ops->deleteNode();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid site token', $result['__failed']['message']);
    }

    // =========================================================================
    // deleteNode — platformAllows gate (deletePage)
    // =========================================================================

    public function testDeleteNodeFailsWhenDeletePageDisabled(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->disablePlatformFeature('deletePage');
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('id' => 'item-a'),
        );
        $result = $this->ops->deleteNode();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('Delete is disabled for this site', $result['__failed']['message']);
    }

    // =========================================================================
    // deleteNode — happy path
    // =========================================================================

    public function testDeleteNodeRemovesItemFromManifest(): void
    {
        $this->haxcms->validRequestToken = true;
        $initialCount = count($this->haxcms->loadedSite->manifest->items);
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('id' => 'item-a'),
        );
        $result = $this->ops->deleteNode();

        $this->assertSame(200, $result['status']);

        // Observable mutation: item-a removed from manifest (in-memory)
        $this->assertSame($initialCount - 1, count($this->haxcms->loadedSite->manifest->items));
        $this->assertFalse($this->haxcms->loadedSite->loadNode('item-a'));

        // Independent source of truth: persisted site.json no longer has item-a
        $persisted = $this->readPersistedItems();
        $ids = array();
        foreach ($persisted as $item) {
            $ids[] = $item->id;
        }
        $this->assertNotContains('item-a', $ids);
        $this->assertSame($initialCount - 1, count($persisted));

        // The returned data must be the DELETED page (item-a), not the last
        // surviving item. The gitCommit message must also name the deleted page.
        $this->assertSame('item-a', $result['data']->id, 'returns deleted item, not surviving item');
        $site = $this->haxcms->loadedSite;
        $this->assertSame('Page deleted: Item A (item-a)', $site->gitCommits[0], 'commit message names deleted item');
    }

    // deleteNode — refusals and failures change nothing (the plugin platform
    // fires page.after.delete only for a delete that happened)
    public function testDeleteNodeOfAnUnknownPageIs500AndChangesNothing(): void
    {
        $this->haxcms->validRequestToken = true;
        $before = $this->readPersistedItems();
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('id' => 'no-such-page'),
        );
        $result = $this->ops->deleteNode();
        $this->assertSame(500, $result['__failed']['status']);
        $this->assertSame('failed to delete', $result['__failed']['message']);
        $this->assertEquals($before, $this->readPersistedItems());
        $this->assertSame(array(), $this->haxcms->loadedSite->gitCommits, 'nothing committed');
    }

    public function testDeleteNodeWhoseDeleteFailsIs500AndCommitsNothing(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->haxcms->loadedSite->failDeleteNode = true;
        $before = $this->readPersistedItems();
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('id' => 'item-a'),
        );
        $result = $this->ops->deleteNode();
        $this->assertSame(500, $result['__failed']['status']);
        $this->assertSame('failed to delete', $result['__failed']['message']);
        $this->assertEquals($before, $this->readPersistedItems());
        $this->assertSame(array(), $this->haxcms->loadedSite->gitCommits, 'nothing committed');
    }

    // a page whose parent is already gone (left by an older save) goes to
    // the end of the top level when any page is deleted, and is saved so
    public function testDeleteNodeMovesPagesWithAMissingParentToTheTopLevel(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->haxcms->loadedSite->loadNode('item-b')->parent = 'ghost-parent';
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('id' => 'item-a'),
        );
        $result = $this->ops->deleteNode();
        $this->assertSame(200, $result['status']);
        $persisted = $this->readPersistedItems();
        $this->assertCount(1, $persisted);
        $this->assertSame('item-b', $persisted[0]->id);
        $this->assertNull($persisted[0]->parent);
        $this->assertSame(0, (int) $persisted[0]->order);
        $this->assertSame(0, (int) $persisted[0]->indent);
    }

    // =========================================================================
    // saveNodeDetails — site_token gate
    // =========================================================================

    public function testSaveNodeDetailsFailsWithInvalidSiteToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array(
            'site_token' => 'bad',
            'site' => array('name' => $this->siteName),
            'node' => array('id' => 'item-a', 'details' => array('operation' => 'moveDown')),
        );
        $result = $this->ops->saveNodeDetails();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid site token', $result['__failed']['message']);
    }

    // =========================================================================
    // saveNodeDetails — platformAllows gate (outlineDesigner)
    // =========================================================================

    public function testSaveNodeDetailsFailsWhenOutlineDesignerDisabled(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->disablePlatformFeature('outlineDesigner');
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('id' => 'item-a', 'details' => array('operation' => 'moveDown')),
        );
        $result = $this->ops->saveNodeDetails();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('Outline operations are disabled for this site', $result['__failed']['message']);
    }

    // =========================================================================
    // saveNodeDetails — happy path (moveDown swaps order with next sibling)
    // =========================================================================

    public function testSaveNodeDetailsMoveDownSwapsOrderWithNextSibling(): void
    {
        $this->haxcms->validRequestToken = true;
        // item-a is order 0, item-b is order 1. moveDown on item-a should
        // swap: item-a -> order 1, item-b -> order 0.
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array(
                'id' => 'item-a',
                'details' => array('operation' => 'moveDown'),
            ),
        );
        $result = $this->ops->saveNodeDetails();

        $this->assertSame(200, $result['status']);
        $this->assertSame('item-a', $result['data']->id);
        $this->assertSame(1, (int) $result['data']->order);

        // Independent source of truth: persisted site.json reflects the swap.
        // save(false) preserves array order [item-a, item-b] but with updated
        // order values.
        $persisted = $this->readPersistedItems();
        $byId = array();
        foreach ($persisted as $item) {
            $byId[$item->id] = $item;
        }
        $this->assertSame(1, (int) $byId['item-a']->order);
        $this->assertSame(0, (int) $byId['item-b']->order);
    }

    // =========================================================================
    // saveNodeDetails — happy path (setTitle updates title via scoped Details)
    // =========================================================================

    public function testSaveNodeDetailsSetTitleUpdatesTitle(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array(
                'id' => 'item-a',
                'details' => array('operation' => 'setTitle', 'title' => 'Renamed Title'),
            ),
        );
        $result = $this->ops->saveNodeDetails();

        $this->assertSame(200, $result['status']);
        $this->assertSame('item-a', $result['data']->id);
        $this->assertSame('Renamed Title', $result['data']->title);

        // Independent source of truth: persisted site.json carries new title
        $persisted = $this->readPersistedItems();
        $byId = array();
        foreach ($persisted as $item) {
            $byId[$item->id] = $item;
        }
        $this->assertSame('Renamed Title', $byId['item-a']->title);
    }

    // =========================================================================
    // saveNode — a body without a <page-break> is refused instead of a
    // silent 200 (mirrors haxcms-nodejs PR #45 / haxtheweb/issues#3097)
    // =========================================================================

    public function testSaveNodeWithoutPageBreakIsRefusedWith400(): void
    {
        $this->haxcms->validRequestToken = true;
        $pageFile = $this->tmpRoot . '/' . $this->siteName . '/pages/item-a/index.html';
        $before = file_get_contents($pageFile);
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('id' => 'item-a', 'body' => '<p>Hello</p>'),
        );
        $result = $this->ops->saveNode();
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertStringContainsString('<page-break>', $result['__failed']['message']);
        // nothing was written: the page file on disk is unchanged
        $this->assertSame($before, file_get_contents($pageFile));
    }

    // =========================================================================
    // saveNode — body write to an EXISTING page (real pageBreakParser +
    // writeLocation + FileContentScanner + updateNode round trip).
    // The route writes via HAXCMS_ROOT/<sitesDirectory>/<siteName>/ (not
    // $site->directory), so these tests nest a fixture under HAXCMS_ROOT and
    // point sitesDirectory at that folder, mirroring OperationsSiteSearchTest.
    // =========================================================================

    /**
     * Build a nested temp fixture under HAXCMS_ROOT (same 2-item site as
     * buildSiteFixture) and rebind the mock's loadedSite + sitesDirectory so
     * saveNode's HAXCMS_ROOT-based write path resolves onto it.
     */
    private function setUpBodyFixture(): void
    {
        $fixtureDirName = 'fixtures_nodebody_' . uniqid();
        $this->bodyFixtureDir = HAXCMS_ROOT . '/' . $fixtureDirName;
        $siteDir = $this->bodyFixtureDir . '/' . $this->siteName;
        mkdir($siteDir . '/pages/item-a', 0777, true);
        mkdir($siteDir . '/pages/item-b', 0777, true);
        file_put_contents($siteDir . '/pages/item-a/index.html', '<p>Original A</p>');
        file_put_contents($siteDir . '/pages/item-b/index.html', '<p>Original B</p>');
        $manifest = (object)array(
            'id' => 'site-uuid-body',
            'title' => 'Body Site',
            'author' => '',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => (object)array(
                'site' => (object)array(
                    'name' => $this->siteName,
                    'settings' => (object)array('pathauto' => false),
                ),
                'platform' => (object)array(
                    'features' => (object)array(),
                ),
            ),
            'items' => array(
                (object)array(
                    'id' => 'item-a',
                    'indent' => 0,
                    'location' => 'pages/item-a/index.html',
                    'slug' => 'item-a',
                    'order' => 0,
                    'parent' => null,
                    'title' => 'Item A',
                    'description' => 'Old description',
                    'metadata' => (object)array('created' => 1000000, 'updated' => 1000000),
                ),
                (object)array(
                    'id' => 'item-b',
                    'indent' => 0,
                    'location' => 'pages/item-b/index.html',
                    'slug' => 'item-b',
                    'order' => 1,
                    'parent' => null,
                    'title' => 'Item B',
                    'description' => '',
                    'metadata' => (object)array('created' => 1000000, 'updated' => 1000000),
                ),
            ),
        );
        file_put_contents($siteDir . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));

        // saveNode's writeLocation resolves HAXCMS_ROOT/<sitesDirectory>/<siteName>/
        $this->haxcms->sitesDirectory = $fixtureDirName;
        $site = new OperationsNodeTestSite();
        $site->load($this->bodyFixtureDir, '/', $this->siteName);
        $this->haxcms->loadedSite = $site;
    }

    public function testSaveNodeBodyWritesSanitizedContentToExistingPage(): void
    {
        $this->setUpBodyFixture();
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array(
                'id' => 'item-a',
                'body' => '<page-break title="Item A" item-id="item-a" slug="item-a"></page-break><p>Fresh body</p>'
                    . '<grid-plate><img src="https://v.example/pic.png" alt="a"></grid-plate>'
                    . '<a11y-gif-player src="https://v.example/anim.gif"></a11y-gif-player>'
                    . '<video-player source="https://v.example/1"></video-player>',
                // what a client says is in the page is not what is listed
                'schema' => array(
                    array('tag' => 'img', 'properties' => array('src' => 'files/not-in-content.png')),
                ),
            ),
        );
        $result = $this->ops->saveNode();

        $this->assertSame(200, $result['status']);
        $page = $result['data'];
        $this->assertSame('item-a', $page->id);
        $this->assertSame('Item A', $page->title);
        // description auto-generated from stripped body text
        $this->assertSame('Fresh body', $page->description);
        // tiny body -> readtime floor of 1
        $this->assertSame(1, $page->metadata->readtime);
        // images/videos read from the saved content
        $this->assertSame(array('https://v.example/pic.png', 'https://v.example/anim.gif'), $page->metadata->images);
        $this->assertSame(array('https://v.example/1'), $page->metadata->videos);
        // #3043: no files/ references in the content -> empty uuid set
        $this->assertSame(array(), $page->metadata->files);
        // attribute-less booleans default to false
        $this->assertFalse($page->metadata->published);
        $this->assertFalse($page->metadata->locked);
        $this->assertFalse($page->metadata->hideInMenu);
        $this->assertFalse($page->metadata->overridePathauto);

        // observable mutation: sanitized body replaced the original on disk
        $pageFile = $this->bodyFixtureDir . '/' . $this->siteName . '/pages/item-a/index.html';
        $this->assertSame(substr($this->ops->params['node']['body'], strpos($this->ops->params['node']['body'], '<p>')), file_get_contents($pageFile));

        // git collaborator recorded with the canonical message
        $site = $this->haxcms->loadedSite;
        $this->assertSame(array('Page content and details updated: Item A (item-a)'), $site->gitCommits);

        // independent source of truth: persisted site.json carries the new
        // title + the rebuilt (empty) files uuid list
        $persisted = json_decode(file_get_contents($this->bodyFixtureDir . '/' . $this->siteName . '/site.json'));
        $byId = array();
        foreach ($persisted->items as $item) {
            $byId[$item->id] = $item;
        }
        $this->assertSame('Item A', $byId['item-a']->title);
        $this->assertSame('Fresh body', $byId['item-a']->description);
        $this->assertSame(array(), (array) $byId['item-a']->metadata->files);
    }

    /**
     * haxtheweb/issues#3293: site.json is written once per page save, then
     * the generated files are rebuilt from it, so the feeds carry this
     * save's time. Same scenario as haxcms-nodejs save-node-seams.test.cjs.
     */
    public function testSaveNodeWritesSiteJsonOnceThenRebuildsFromIt(): void
    {
        $this->setUpBodyFixture();
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array(
                'id' => 'item-a',
                'body' => '<page-break title="Item A" item-id="item-a" slug="item-a"></page-break><p>Fresh body</p>',
            ),
        );
        $result = $this->ops->saveNode();
        $this->assertSame(200, $result['status']);
        $site = $this->haxcms->loadedSite;
        $updated = $site->manifest->metadata->site->updated;
        $persisted = json_decode(file_get_contents($this->bodyFixtureDir . '/' . $this->siteName . '/site.json'));
        $this->assertSame($updated, $persisted->metadata->site->updated);
        $this->assertSame(array(
            'updateNode persist=false',
            'generated files from site.json updated=' . $updated,
            'commit',
        ), $site->order);
    }

    // =========================================================================
    // saveNode — DRAFT plugin platform (haxtheweb/issues#3356, mirrors the
    // haxcms-nodejs#138 plugin-platform tests): page.before.save runs before
    // the write; a veto stops it, a plugin's declared fields reach site.json.
    // Needs the plugin spec (HAXCMS_PLUGIN_SPEC_DIR); skipped without it.
    // =========================================================================

    private function withPlugins(array $dirs): void
    {
        $spec = HAXCMSPluginEngine::defaultSpecDir();
        if (!is_file($spec . '/schema/plugin.schema.json')) {
            $this->markTestSkipped('plugin spec not found (set HAXCMS_PLUGIN_SPEC_DIR)');
        }
        putenv('HAXCMS_PLUGIN_DIRS=' . implode(PATH_SEPARATOR, array_map(function ($d) use ($spec) {
            return $spec . '/' . $d;
        }, $dirs)));
        HAXCMSPluginSystem::reset();
    }

    public function testSaveNodePluginVetoStopsTheWriteWith409(): void
    {
        $this->withPlugins(array('conformance/fixtures/fx-vetoer'));
        try {
            $this->setUpBodyFixture();
            $this->haxcms->validRequestToken = true;
            $this->ops->params = array(
                'site_token' => 'good',
                'site' => array('name' => $this->siteName),
                'node' => array(
                    'id' => 'item-a',
                    'body' => '<page-break title="Forbidden plans" item-id="item-a" slug="item-a"></page-break><p>Nope</p>',
                ),
            );
            $result = $this->ops->saveNode();
            $this->assertSame(array('status' => 409, 'message' => 'fx-vetoer: forbidden', 'data' => array('plugin' => 'fx-vetoer')), $result['__failed']);
            $this->assertSame('<p>Original A</p>', file_get_contents($this->bodyFixtureDir . '/' . $this->siteName . '/pages/item-a/index.html'));
            $this->assertSame(array(), $this->haxcms->loadedSite->gitCommits);
        } finally {
            putenv('HAXCMS_PLUGIN_DIRS');
            HAXCMSPluginSystem::reset();
        }
    }

    public function testSaveNodePluginFieldsLandInSiteJson(): void
    {
        // fx-backend: the spec's fixture for a backend's own integration tests (page.before.save adds metadata.plugins.fx-backend.words)
        $this->withPlugins(array('conformance/fixtures/fx-backend'));
        try {
            $this->setUpBodyFixture();
            $this->haxcms->validRequestToken = true;
            $words = implode(' ', array_fill(0, 410, 'word'));
            $this->ops->params = array(
                'site_token' => 'good',
                'site' => array('name' => $this->siteName),
                'node' => array(
                    'id' => 'item-a',
                    'body' => '<page-break title="Reading" item-id="item-a" slug="item-a"></page-break><p>' . $words . '</p>',
                ),
            );
            $result = $this->ops->saveNode();
            $this->assertSame(200, $result['status']);
            $persisted = json_decode(file_get_contents($this->bodyFixtureDir . '/' . $this->siteName . '/site.json'), true);
            $item = array_values(array_filter($persisted['items'], function ($i) {
                return $i['id'] === 'item-a';
            }))[0];
            // the same values haxcms-nodejs stores for the same page (plugin-platform.test.cjs)
            $this->assertSame(array('words' => 410), $item['metadata']['plugins']['fx-backend']);
        } finally {
            putenv('HAXCMS_PLUGIN_DIRS');
            HAXCMSPluginSystem::reset();
        }
    }

    // =========================================================================
    // saveNode — body whose item-id does not exist yet creates the page from
    // the boilerplate (recurseCopy + addItem + Page added: / the content save's summary)
    // =========================================================================

    public function testSaveNodeBodyCreatesNewPageWhenItemIdUnknown(): void
    {
        $this->setUpBodyFixture();
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array(
                'id' => 'item-a',
                'body' => '<page-break title="Brand New" item-id="brand-new-page"></page-break><p>Brand new body</p>',
            ),
        );
        $result = $this->ops->saveNode();

        $this->assertSame(200, $result['status']);
        $this->assertSame('brand-new-page', $result['data']->id);

        // manifest grew by one (in memory + persisted)
        $this->assertCount(3, $this->haxcms->loadedSite->manifest->items);
        $persisted = json_decode(file_get_contents($this->bodyFixtureDir . '/' . $this->siteName . '/site.json'));
        $persistedIds = array();
        foreach ($persisted->items as $item) {
            $persistedIds[] = $item->id;
        }
        $this->assertCount(3, $persistedIds);
        $this->assertContains('brand-new-page', $persistedIds);

        // boilerplate page dir was created and then overwritten with the body
        $pageFile = $this->bodyFixtureDir . '/' . $this->siteName . '/pages/brand-new-page/index.html';
        $this->assertFileExists($pageFile);
        $this->assertSame('<p>Brand new body</p>', file_get_contents($pageFile));

        // two commits: Page added: then the content save's summary
        $site = $this->haxcms->loadedSite;
        $this->assertSame('Page added: Brand New (brand-new-page)', $site->gitCommits[0]);
        $this->assertSame('Page content and details updated: Brand New (brand-new-page)', $site->gitCommits[1]);
    }

    // =========================================================================
    // saveNode — unknown item-id + addPage disabled -> 403 refusal, nothing
    // written (the addPage gate sits behind the second loadNode)
    // =========================================================================

    public function testSaveNodeBodyRefusesNewPageWhenAddPageDisabled(): void
    {
        $this->setUpBodyFixture();
        $this->haxcms->validRequestToken = true;
        // must run AFTER setUpBodyFixture replaced loadedSite
        $this->disablePlatformFeature('addPage');
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array(
                'id' => 'item-a',
                'body' => '<page-break title="Nope" item-id="never-created"></page-break><p>x</p>',
            ),
        );
        $result = $this->ops->saveNode();

        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('Adding pages is disabled for this site', $result['__failed']['message']);
        $this->assertFileDoesNotExist(
            $this->bodyFixtureDir . '/' . $this->siteName . '/pages/never-created/index.html'
        );
    }

    // =========================================================================
    // saveOutline — site_token gate
    // =========================================================================

    public function testSaveOutlineFailsWithInvalidSiteToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array(
            'site_token' => 'bad',
            'site' => array('name' => $this->siteName),
        );
        $result = $this->ops->saveOutline();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid site token', $result['__failed']['message']);
    }

    // =========================================================================
    // saveOutline — platformAllows gate (outlineDesigner)
    // =========================================================================

    public function testSaveOutlineFailsWhenOutlineDesignerDisabled(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->disablePlatformFeature('outlineDesigner');
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
        );
        $this->ops->rawParams = array(
            'items' => array(
                array('id' => 'item-a', 'title' => 'Item A', 'order' => 0, 'slug' => 'item-a'),
                array('id' => 'item-b', 'title' => 'Item B', 'order' => 1, 'slug' => 'item-b'),
            ),
        );
        $result = $this->ops->saveOutline();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('Outline operations are disabled for this site', $result['__failed']['message']);
    }

    // =========================================================================
    // saveOutline — happy path (reorders items)
    // =========================================================================

    public function testSaveOutlineReordersItems(): void
    {
        $this->haxcms->validRequestToken = true;
        // Send items in reversed order: item-b first (order 0), item-a second
        // (order 1). After saveOutline's manifest->save() with reorder=true,
        // orderTree sorts by order, so returned items should be [item-b, item-a].
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
        );
        $this->ops->rawParams = array(
            'items' => array(
                array(
                    'id' => 'item-b',
                    'title' => 'Item B',
                    'parent' => null,
                    'indent' => 0,
                    'order' => 0,
                    'slug' => 'item-b',
                    'metadata' => array(),
                ),
                array(
                    'id' => 'item-a',
                    'title' => 'Item A',
                    'parent' => null,
                    'indent' => 0,
                    'order' => 1,
                    'slug' => 'item-a',
                    'metadata' => array(),
                ),
            ),
        );
        $result = $this->ops->saveOutline();

        // Success contract: returns ['items' => [...]] in tree order
        $this->assertArrayHasKey('items', $result);
        $this->assertSame(2, count($result['items']));
        $this->assertSame('item-b', $result['items'][0]->id);
        $this->assertSame('item-a', $result['items'][1]->id);

        // Independent source of truth: persisted site.json is in tree order
        $persisted = $this->readPersistedItems();
        $this->assertSame(2, count($persisted));
        $this->assertSame('item-b', $persisted[0]->id);
        $this->assertSame('item-a', $persisted[1]->id);
    }

    // =========================================================================
    // saveOutline — descriptions are kept and new ids are reported
    // (mirrors haxcms-nodejs PR #46 / haxtheweb/issues#3098 + #3099)
    // =========================================================================

    public function testSaveOutlineKeepsDescriptionsAndReportsIdMap(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
        );
        $this->ops->rawParams = array(
            'items' => array(
                array(
                    'id' => 'item-a',
                    'title' => 'Item A',
                    'description' => 'New <b>text</b>',
                    'parent' => null,
                    'indent' => 0,
                    'order' => 0,
                    'slug' => 'item-a',
                    'metadata' => array(),
                ),
                array(
                    'id' => 'client-1',
                    'title' => 'Child',
                    'description' => 'Child',
                    'parent' => 'item-a',
                    'indent' => 1,
                    'order' => 1,
                    'slug' => '',
                    'metadata' => array(),
                ),
            ),
        );
        $result = $this->ops->saveOutline();

        $this->assertArrayHasKey('items', $result);
        // idMap: client id -> server id for NEW items; object-shaped even
        // when empty (site-spec declares idMap as type: object)
        $this->assertArrayHasKey('idMap', $result);
        $this->assertInstanceOf(stdClass::class, $result['idMap']);
        // item-a already existed: no mapping for it
        $this->assertFalse(isset($result['idMap']->{'item-a'}));
        // client-1 is new: mapped to the server-generated id
        $newId = $result['idMap']->{'client-1'};
        $this->assertIsString($newId);
        $this->assertNotSame('', $newId);

        // Independent source of truth: persisted site.json
        $persisted = $this->readPersistedItems();
        $byId = array();
        foreach ($persisted as $item) {
            $byId[$item->id] = $item;
        }
        // description sent with an existing item is saved (tags stripped)
        $this->assertSame('New text', $byId['item-a']->description);
        // description sent with a new item is saved; the client parent id
        // was remapped to the real id
        $this->assertSame('Child', $byId[$newId]->description);
        $this->assertSame('item-a', $byId[$newId]->parent);
    }

    // =========================================================================
    // Security (SEC-SANITIZE): saveOutline / createNode items[] metadata is
    // sanitised per field instead of mass-assigned
    // =========================================================================

    public function testSaveOutlineSanitizesTitleAndMetadata(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
        );
        $this->ops->rawParams = array(
            'items' => array(
                array(
                    'id' => 'item-a',
                    'title' => '&lt;img src=x onerror=alert(1)&gt;Item A',
                    'parent' => null,
                    'indent' => 0,
                    'order' => 0,
                    'slug' => 'item-a',
                    'metadata' => array(
                        'created' => 1000000,
                        'image' => 'javascript:alert(1)',
                        'linkUrl' => 'javascript:alert(2)',
                        'icon' => '"><svg onload=alert(1)>',
                        'theme' => array('key' => 'not-a-theme'),
                        'published' => true,
                        'customKey' => '<b>x</b>',
                    ),
                ),
                array(
                    'id' => 'item-b',
                    'title' => 'Item B',
                    'parent' => null,
                    'indent' => 0,
                    'order' => 1,
                    'slug' => 'item-b',
                    'metadata' => array(),
                ),
            ),
        );
        $result = $this->ops->saveOutline();
        $this->assertArrayHasKey('items', $result);

        $byId = array();
        foreach ($this->readPersistedItems() as $item) {
            $byId[$item->id] = $item;
        }
        $a = $byId['item-a'];
        $this->assertSame('Item A', $a->title);
        $this->assertFalse(isset($a->metadata->image));
        $this->assertFalse(isset($a->metadata->linkUrl));
        $this->assertStringNotContainsString('<', $a->metadata->icon);
        $this->assertFalse(isset($a->metadata->theme));
        $this->assertTrue($a->metadata->published);
        $this->assertSame('&lt;b&gt;x&lt;/b&gt;', $a->metadata->customKey);
        $this->assertSame(1000000, $a->metadata->created);
    }

    public function testSaveOutlineRoundTripsMetadataUrlsWithAmpersands(): void
    {
        $this->haxcms->validRequestToken = true;
        $images = array('files/a.png?x=1&y=2', "files/tom's.png");
        for ($pass = 0; $pass < 2; $pass++) {
            $metadata = array('images' => $images, 'note' => "Tom's R&D");
            if ($pass === 1) {
                // second save echoes back exactly what was stored
                foreach ($this->readPersistedItems() as $item) {
                    if ($item->id === 'item-a') {
                        $metadata = json_decode(json_encode($item->metadata), true);
                    }
                }
            }
            $this->ops->params = array(
                'site_token' => 'good',
                'site' => array('name' => $this->siteName),
            );
            $this->ops->rawParams = array(
                'items' => array(
                    array('id' => 'item-a', 'title' => 'Item A', 'parent' => null, 'indent' => 0, 'order' => 0, 'slug' => 'item-a', 'metadata' => $metadata),
                    array('id' => 'item-b', 'title' => 'Item B', 'parent' => null, 'indent' => 0, 'order' => 1, 'slug' => 'item-b', 'metadata' => array()),
                ),
            );
            $result = $this->ops->saveOutline();
            $this->assertArrayHasKey('items', $result);
            foreach ($this->readPersistedItems() as $item) {
                if ($item->id === 'item-a') {
                    $this->assertSame($images, $item->metadata->images, 'pass ' . $pass);
                    $this->assertSame("Tom's R&D", $item->metadata->note, 'pass ' . $pass);
                }
            }
        }
    }

    public function testCreateNodeItemsSanitizesTitleAndMetadata(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'items' => array(
                array(
                    // null id: the shared HAXCMS mock has no generateMachineName
                    'id' => null,
                    'parent' => null,
                    'title' => '<b>Imported</b> page',
                    'slug' => 'imported',
                    'indent' => 0,
                    'order' => 2,
                    'contents' => '<p>Imported</p>',
                    'metadata' => array(
                        'image' => 'javascript:alert(1)',
                        'tags' => '"><script>alert(1)</script>',
                        'constructor' => 'x',
                    ),
                ),
            ),
        );
        $this->ops->createNode();

        $page = null;
        foreach ($this->readPersistedItems() as $item) {
            if ($item->id !== 'item-a' && $item->id !== 'item-b') {
                $page = $item;
            }
        }
        $this->assertNotNull($page);
        $this->assertSame('Imported page', $page->title);
        $this->assertFalse(isset($page->metadata->image));
        // tags are normalised to a list on save
        $this->assertStringNotContainsString('<', json_encode($page->metadata->tags, JSON_UNESCAPED_SLASHES));
        $this->assertFalse(isset($page->metadata->constructor));
    }

    // =========================================================================
    // saveNode — page-break attribute handling (set, then clear on re-save)
    // =========================================================================

    private function saveNodeBody(string $body, array $extraNode = array()): array
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array_merge(array('id' => 'item-a', 'body' => $body), $extraNode),
        );
        return $this->ops->saveNode();
    }

    public function testSaveNodePageBreakWithoutTitleKeepsThePageTitle(): void
    {
        // parity with haxcms-nodejs save-node-page-break.test.cjs
        $this->setUpBodyFixture();
        $before = $this->haxcms->loadedSite->loadNode('item-a')->title;
        $this->assertNotSame('New page', $before);
        foreach (array(
            '<page-break item-id="item-a" published></page-break><p>x</p>',
            '<page-break published></page-break><p>x</p>',
        ) as $body) {
            $result = $this->saveNodeBody($body);
            $this->assertSame(200, $result['status'], $body);
            $this->assertSame($before, $result['data']->title, $body);
        }
        // present but blank still means cleared
        $result = $this->saveNodeBody('<page-break title="" item-id="item-a" published></page-break><p>x</p>');
        $this->assertSame('New page', $result['data']->title);
        // and once cleared, no title attribute keeps the cleared default
        $result = $this->saveNodeBody('<page-break item-id="item-a" published></page-break><p>x</p>');
        $this->assertSame('New page', $result['data']->title);
    }

    public function testSaveNodeStoresHideTitleOnlyWhileItIsOn(): void
    {
        // parity with haxcms-nodejs save-settings-routes.test.cjs
        $this->setUpBodyFixture();
        $result = $this->saveNodeBody('<page-break title="Item A" item-id="item-a" published hide-title></page-break><p>x</p>');
        $this->assertSame(200, $result['status']);
        $this->assertTrue($result['data']->metadata->hideTitle);
        // the title shows by default, so nothing is stored once it is shown again
        $result = $this->saveNodeBody('<page-break title="Item A" item-id="item-a" published></page-break><p>x</p>');
        $this->assertSame(200, $result['status']);
        $this->assertFalse(property_exists($result['data']->metadata, 'hideTitle'));
    }

    public function testSaveNodeAppliesEveryPageBreakAttribute(): void
    {
        $this->setUpBodyFixture();
        $this->haxcms->themes = (object) array('polaris-flex' => (object) array('element' => 'polaris-flex'));
        $placeBefore = null;
        foreach ($this->haxcms->loadedSite->manifest->items as $item) {
            if ($item->id === 'item-a') {
                $placeBefore = array(OutlineUpkeep::parentOf($item), OutlineUpkeep::orderOf($item), (int) $item->indent);
            }
        }
        $body = '<page-break title="Item A" item-id="item-a" slug="x" parent="item-b"'
            . ' developer-theme="polaris-flex" depth="2" order="7" published="published" page-type="lesson"'
            . ' hide-in-menu override-pathauto related-items="item-b" image="files/hero.png" tags="one,two"'
            . ' accent-color="blue" icon="icons:star" author="Ada" link-url="https://example.org/x"'
            . ' link-target="_blank" locked="locked" description="Custom &lt;b&gt;desc&lt;/b&gt;">'
            . '</page-break><p>Body</p>'
            . '<media-image source="https://v.example/m.jpg"></media-image>';
        $result = $this->saveNodeBody($body, array(
        ));

        $this->assertSame(200, $result['status']);
        $page = $result['data'];
        $m = $page->metadata;
        $this->assertSame('x-x', $page->slug);
        // every detail applies except the page's place: parent, order and
        // depth stay where the outline has them
        $this->assertSame($placeBefore, array(OutlineUpkeep::parentOf($page), OutlineUpkeep::orderOf($page), (int) $page->indent));
        $this->assertSame('polaris-flex', $m->theme->key);
        $this->assertTrue($m->published);
        $this->assertSame('lesson', $m->pageType);
        $this->assertTrue($m->hideInMenu);
        $this->assertTrue($m->overridePathauto);
        $this->assertSame('files/hero.png', $m->image);
        $this->assertSame('Ada', $m->author);
        $this->assertSame('https://example.org/x', $m->linkUrl);
        $this->assertSame('_blank', $m->linkTarget);
        $this->assertTrue($m->locked);
        $this->assertSame('Custom desc', $page->description);
        $this->assertSame(array('https://v.example/m.jpg'), $m->images);
        foreach (array('relatedItems', 'tags', 'accentColor', 'icon') as $key) {
            $this->assertTrue(isset($m->$key), $key);
        }

        // the save locked the page: a locked page is changed by nothing but
        // unlocking it (the setLocked item operation), so a re-save is refused
        $refused = $this->saveNodeBody('<page-break title="Item A" item-id="item-a" override-pathauto="false"></page-break><p>Body</p>');
        $this->assertSame(423, $refused['__failed']['status']);
        $this->assertSame('locked', $refused['__failed']['reason']);
        $this->assertTrue($this->haxcms->loadedSite->loadNode('item-a')->metadata->locked);
        $this->haxcms->loadedSite->loadNode('item-a')->metadata->locked = false;

        // re-save with none of the optional attributes: every one is cleared
        $result = $this->saveNodeBody('<page-break title="Item A" item-id="item-a" override-pathauto="false"></page-break><p>Body</p>');
        $m = $result['data']->metadata;
        foreach (array('theme', 'pageType', 'relatedItems', 'image', 'tags', 'accentColor', 'icon', 'author', 'linkUrl', 'linkTarget') as $key) {
            $this->assertFalse(isset($m->$key), $key . ' should be cleared');
        }
        $this->assertNull($result['data']->parent);
        $this->assertFalse($m->overridePathauto);
        $this->assertFalse($m->hideInMenu);
        $this->assertFalse($m->locked);
    }

    public function testSaveNodeNeverMovesThePage(): void
    {
        $this->setUpBodyFixture();
        $site = $this->haxcms->loadedSite;
        $before = array();
        $siblingId = null;
        foreach ($site->manifest->items as $item) {
            $before[$item->id] = array(OutlineUpkeep::parentOf($item), OutlineUpkeep::orderOf($item), (int) $item->indent);
            if ($item->id !== 'item-a' && $siblingId === null) {
                $siblingId = $item->id;
            }
        }
        $this->assertNotNull($siblingId);
        // the browser renumbers orders when it loads the outline, so the
        // page-break can carry any parent, order or depth; none of it counts
        $result = $this->saveNodeBody('<page-break title="Item A" item-id="item-a" parent="' . $siblingId . '" order="0" depth="4"></page-break><p>Body</p>');
        $this->assertSame(200, $result['status']);
        $after = array();
        foreach ($site->manifest->items as $item) {
            $after[$item->id] = array(OutlineUpkeep::parentOf($item), OutlineUpkeep::orderOf($item), (int) $item->indent);
        }
        $this->assertSame($before, $after);
    }

    public function testSaveNodeSubRouteSlugAndUnknownThemeAreNeutralised(): void
    {
        $this->setUpBodyFixture();
        $this->haxcms->loadedSite->manifest->items[0]->metadata->theme = (object) array('key' => 'old');
        $result = $this->saveNodeBody('<page-break title="Item A" item-id="item-a" slug="x/sub" developer-theme="nope"></page-break><p>b</p>');
        $this->assertSame(200, $result['status']);
        $this->assertSame('x-x/sub', $result['data']->slug);
        $this->assertFalse(isset($result['data']->metadata->theme));
    }

    public function testSaveNodeMergesDetailsAndDefaultsTitleAndPath(): void
    {
        $this->setUpBodyFixture();
        // no title / path attributes: the page keeps its title, used as path
        $result = $this->saveNodeBody('<page-break item-id="item-a" path="#"></page-break><p>b</p>', array(
            'details' => array('node' => array('configure' => array('a' => 1), 'advanced' => array('b' => 2))),
        ));
        $this->assertSame(200, $result['status']);
        $this->assertSame('Item A', $result['data']->title);
    }

    public function testSaveNodeTitledNullOrBlankSavesTheDefaultTitle(): void
    {
        $this->setUpBodyFixture();
        foreach (array('null', '', '  ') as $title) {
            $result = $this->saveNodeBody('<page-break item-id="item-a" title="' . $title . '"></page-break><p>b</p>');
            $this->assertSame(200, $result['status'], $title);
            $this->assertSame('New page', $result['data']->title, $title);
        }
    }

    public function testSaveNodeTrimsThePageBreakTitle(): void
    {
        $this->setUpBodyFixture();
        $result = $this->saveNodeBody('<page-break item-id="item-a" title="  Padded title  "></page-break><p>b</p>');
        $this->assertSame(200, $result['status']);
        $this->assertSame('Padded title', $result['data']->title);
    }

    public function testSaveNodeUnknownNodeIdFails500(): void
    {
        $this->setUpBodyFixture();
        $result = $this->saveNodeBody('<page-break title="t"></page-break><p>b</p>', array('id' => 'no-such-item'));
        $this->assertSame(500, $result['__failed']['status']);
        $this->assertSame('failed to write', $result['__failed']['message']);
    }

    public function testSaveNodeWriteFailureFails500(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped('root ignores read-only file permissions');
        }
        $this->setUpBodyFixture();
        $pageDir = $this->bodyFixtureDir . '/' . $this->siteName . '/pages/item-a';
        chmod($pageDir . '/index.html', 0444);
        chmod($pageDir, 0555);
        try {
            $result = @$this->saveNodeBody('<page-break title="Item A" item-id="item-a"></page-break><p>b</p>');
        } finally {
            chmod($pageDir, 0777);
            chmod($pageDir . '/index.html', 0666);
        }
        $this->assertSame(500, $result['__failed']['status']);
    }

    public function testSaveNodePathautoRegeneratesPageAndChildSlugs(): void
    {
        $this->setUpBodyFixture();
        $site = $this->haxcms->loadedSite;
        $site->manifest->metadata->site->settings->pathauto = true;
        // item-b becomes a child of item-a; a locked grandchild keeps its slug
        $site->manifest->items[1]->parent = 'item-a';
        $locked = clone $site->manifest->items[1];
        $locked->id = 'item-c';
        $locked->parent = 'item-b';
        $locked->slug = 'keep-me';
        $locked->title = 'Item C';
        $locked->metadata = (object) array('overridePathauto' => true);
        $site->manifest->items[] = $locked;

        $result = $this->saveNodeBody('<page-break title="Renamed Parent" item-id="item-a"></page-break><p>b</p>');

        $this->assertSame(200, $result['status']);
        $this->assertSame('renamed-parent', $result['data']->slug);
        $bySlug = array();
        foreach ($site->manifest->items as $item) {
            $bySlug[$item->id] = $item->slug;
        }
        $this->assertStringStartsWith('renamed-parent/', $bySlug['item-b']);
        $this->assertSame('keep-me', $bySlug['item-c']);
    }

    public function testSaveNodeEmptySlugAttributeKeepsTheSlug(): void
    {
        // an empty slug attribute is no slug: it used to store "blank"
        // (haxtheweb/issues#3520; haxcms-nodejs skips it the same way)
        $this->setUpBodyFixture();
        $site = $this->haxcms->loadedSite;
        $site->manifest->items[0]->slug = 'kept-slug';
        $title = $site->manifest->items[0]->title;
        foreach (array('', '   ') as $empty) {
            $result = $this->saveNodeBody('<page-break title="' . $title . '" slug="' . $empty . '" item-id="item-a"></page-break><p>x</p>');
            $this->assertSame(200, $result['status']);
            $this->assertSame('kept-slug', $result['data']->slug);
        }
        $site->manifest->metadata->site->settings->pathauto = true;
        $result = $this->saveNodeBody('<page-break title="' . $title . '" slug="" item-id="item-a"></page-break><p>y</p>');
        $this->assertSame('kept-slug', $result['data']->slug);
    }

    public function testSaveNodePathautoKeepsTheSlugWhenThePageIsNotRenamed(): void
    {
        // canonical slug rule: a content save that doesn't rename the page
        // never moves its URL, even a hand-set slug that doesn't follow the
        // title (a Kit page shipped as "home"; haxtheweb/issues#3520)
        $this->setUpBodyFixture();
        $site = $this->haxcms->loadedSite;
        $site->manifest->metadata->site->settings->pathauto = true;
        $site->manifest->items[0]->slug = 'home';
        $title = $site->manifest->items[0]->title;

        $sameTitle = $this->saveNodeBody('<page-break title="' . $title . '" item-id="item-a"></page-break><p>edited</p>');
        $this->assertSame(200, $sameTitle['status']);
        $this->assertSame('home', $sameTitle['data']->slug);

        $noTitle = $this->saveNodeBody('<page-break item-id="item-a"></page-break><p>edited again</p>');
        $this->assertSame(200, $noTitle['status']);
        $this->assertSame('home', $noTitle['data']->slug);
    }

    // =========================================================================
    // saveNode — nodejs parity (haxtheweb/issues#3292): auto description from
    // the page body only, and site.json written in tree order
    // =========================================================================

    public function testSaveNodeDescriptionNeverIncludesPageBreakAttributes(): void
    {
        $this->setUpBodyFixture();
        $result = $this->saveNodeBody(
            '<page-break title="a &lt;b&gt;bold&lt;/b&gt;" slug="x" order="6" item-id="item-a"></page-break><p>Hi</p>'
        );
        $this->assertSame(200, $result['status']);
        $this->assertSame('Hi', $result['data']->description);
        $this->assertSame('a bold', $result['data']->title);
    }

    public function testSaveNodeDescriptionCutsAt200CharactersAndTurnsNewlinesIntoSpaces(): void
    {
        $this->setUpBodyFixture();
        $result = $this->saveNodeBody(
            '<page-break title="T" item-id="item-a"></page-break><p>' . str_repeat("日本\n", 150) . '</p>'
        );
        $this->assertSame(200, $result['status']);
        // substr() used to cut at 200 bytes, splitting a character; a line
        // break is one space, never a join (haxtheweb/issues#3520)
        $this->assertSame(mb_substr(str_repeat('日本 ', 67), 0, 200, 'UTF-8'), $result['data']->description);
        $this->assertSame(200, mb_strlen($result['data']->description, 'UTF-8'));
    }

    public function testSaveNodeExplicitDescriptionAttributeIsKept(): void
    {
        $this->setUpBodyFixture();
        $result = $this->saveNodeBody(
            '<page-break title="T" item-id="item-a" description="Mine &lt;b&gt;only&lt;/b&gt;"></page-break><p>Body</p>'
        );
        $this->assertSame(200, $result['status']);
        $this->assertSame('Mine only', $result['data']->description);
    }

    public function testSaveNodeWritesItemsInTreeOrder(): void
    {
        $this->setUpBodyFixture();
        $siteDir = $this->bodyFixtureDir . '/' . $this->siteName;
        $item = function ($id, $parent, $order) {
            return (object) array(
                'id' => $id,
                'indent' => $parent ? 1 : 0,
                'location' => 'pages/' . $id . '/index.html',
                'slug' => $id,
                'order' => $order,
                'parent' => $parent,
                'title' => $id,
                'description' => '',
                'metadata' => (object) array('created' => 1000000, 'updated' => 1000000),
            );
        };
        foreach (array('child-b1', 'top-b', 'top-a', 'child-a1', 'item-1') as $id) {
            if (!is_dir($siteDir . '/pages/' . $id)) {
                mkdir($siteDir . '/pages/' . $id, 0777, true);
            }
            file_put_contents($siteDir . '/pages/' . $id . '/index.html', '<p></p>');
        }
        // stored out of tree order: children before parents, siblings unsorted
        // (same fixture as haxcms-nodejs test/unit/slug-description-parity)
        $manifest = json_decode(file_get_contents($siteDir . '/site.json'));
        $manifest->items = array(
            $item('child-b1', 'top-b', 0),
            $item('top-b', null, 2),
            $item('top-a', null, 0),
            $item('child-a1', 'top-a', 0),
            $item('item-1', null, 1),
        );
        file_put_contents($siteDir . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
        $site = new OperationsNodeTestSite();
        $site->load($this->bodyFixtureDir, '/', $this->siteName);
        $this->haxcms->loadedSite = $site;

        $result = $this->saveNodeBody(
            '<page-break title="item-1" item-id="item-1" order="1"></page-break><p>Saved</p>',
            array('id' => 'item-1')
        );
        $this->assertSame(200, $result['status']);

        $written = json_decode(file_get_contents($siteDir . '/site.json'));
        $ids = array();
        foreach ($written->items as $writtenItem) {
            $ids[] = $writtenItem->id;
        }
        // orderTree: stable sort by order, then each page followed by its
        // children; haxcms-nodejs asserts the same list for the same fixture
        $this->assertSame(array('child-b1', 'top-a', 'child-a1', 'item-1', 'top-b'), $ids);
        $this->assertSame('Saved', $written->items[3]->description);
        $this->assertIsInt($written->metadata->site->updated);
    }

    /**
     * Replace the body fixture's items (page dirs created for each) and
     * reload the site so saveNode sees them.
     */
    private function reloadBodyFixtureWith(array $items, bool $pathauto): string
    {
        $siteDir = $this->bodyFixtureDir . '/' . $this->siteName;
        foreach ($items as $entry) {
            if (!is_dir($siteDir . '/pages/' . $entry->id)) {
                mkdir($siteDir . '/pages/' . $entry->id, 0777, true);
            }
            file_put_contents($siteDir . '/pages/' . $entry->id . '/index.html', '<p></p>');
        }
        $manifest = json_decode(file_get_contents($siteDir . '/site.json'));
        $manifest->metadata->site->settings->pathauto = $pathauto;
        $manifest->items = $items;
        file_put_contents($siteDir . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
        $site = new OperationsNodeTestSite();
        $site->load($this->bodyFixtureDir, '/', $this->siteName);
        $this->haxcms->loadedSite = $site;
        return $siteDir;
    }

    private function outlineItem(string $id, $parent, string $slug, array $metadata = array())
    {
        return (object) array(
            'id' => $id,
            'indent' => $parent ? 1 : 0,
            'location' => 'pages/' . $id . '/index.html',
            'slug' => $slug,
            'order' => 0,
            'parent' => $parent,
            'title' => $id,
            'description' => '',
            'metadata' => (object) array_merge(array('created' => 1000000, 'updated' => 1000000), $metadata),
        );
    }

    private function writtenSlugs(string $siteDir): array
    {
        $slugs = array();
        foreach (json_decode(file_get_contents($siteDir . '/site.json'))->items as $entry) {
            $slugs[$entry->id] = $entry->slug;
        }
        return $slugs;
    }

    public function testSaveNodeCascadesNewSlugToDescendantsButNotOverriddenBranches(): void
    {
        $this->setUpBodyFixture();
        $siteDir = $this->reloadBodyFixtureWith(array(
            $this->outlineItem('parent', null, 'title-with-b-bold-/b'),
            $this->outlineItem('child', 'parent', 'b/child'),
            $this->outlineItem('grandchild', 'child', 'b/child/grandchild'),
            $this->outlineItem('locked', 'parent', 'keep-me', array('overridePathauto' => true)),
            $this->outlineItem('under-locked', 'locked', 'keep-me/under-locked'),
        ), true);
        $result = $this->saveNodeBody(
            '<page-break title="Title with bold" item-id="parent"></page-break><p>x</p>',
            array('id' => 'parent')
        );
        $this->assertSame(200, $result['status']);
        // same expectations as haxcms-nodejs test/unit/slug-description-parity
        $this->assertSame(array(
            'parent' => 'title-with-bold',
            'child' => 'title-with-bold/child',
            'grandchild' => 'title-with-bold/child/grandchild',
            'locked' => 'keep-me',
            'under-locked' => 'keep-me/under-locked',
        ), $this->writtenSlugs($siteDir));
    }

    public function testCascadeAppliesTheReservedRouteRuleToEveryGeneratedSegment(): void
    {
        $this->setUpBodyFixture();
        $siteDir = $this->reloadBodyFixtureWith(array(
            $this->outlineItem('resume', null, 'old'),
            $this->outlineItem('padded', 'resume', 'old/padded-title'),
            $this->outlineItem('leaf', 'padded', 'old/padded-title/x-x'),
            $this->outlineItem('direct', 'resume', 'old/x-x'),
        ), true);
        $site = $this->haxcms->loadedSite;
        foreach ($site->manifest->items as $entry) {
            if ($entry->id === 'padded') {
                $entry->title = 'Padded Title';
            }
            if ($entry->id === 'leaf' || $entry->id === 'direct') {
                // titles that clean to the reserved "x" segment
                $entry->title = 'X';
            }
        }
        $result = $this->saveNodeBody(
            '<page-break title="Résumé" item-id="resume"></page-break><p>x</p>',
            array('id' => 'resume')
        );
        $this->assertSame(200, $result['status']);
        // same expectations as haxcms-nodejs test/unit/slug-description-parity
        $this->assertSame(array(
            'resume' => 'résumé',
            'padded' => 'résumé/padded-title',
            'leaf' => 'résumé/padded-title/x-x',
            'direct' => 'résumé/x-x',
        ), $this->writtenSlugs($siteDir));
    }

    public function testSlugAttributeAndNewPagesNeverUseTheReservedSegment(): void
    {
        $this->setUpBodyFixture();
        $result = $this->saveNodeBody('<page-break title="Item A" item-id="item-a" slug="X"></page-break><p>b</p>');
        $this->assertSame('x-x', $result['data']->slug);
        // str_replace used to rewrite every "x/" ("inbox/" -> "inbox-x/")
        $result = $this->saveNodeBody('<page-break title="Item A" item-id="item-a" slug="x/inbox/a"></page-break><p>b</p>');
        $this->assertSame('x-x/inbox/a', $result['data']->slug);
        $result = $this->saveNodeBody('<page-break title="Item A" item-id="item-a" slug="a/x"></page-break><p>b</p>');
        $this->assertSame('a/x-x', $result['data']->slug);
        // createItem / addPage derive slugs through getUniqueSlugName
        $site = $this->haxcms->loadedSite;
        $this->assertSame('x-x', $site->getUniqueSlugName('x'));
        $this->assertSame('item-a/x-x', $site->getUniqueSlugName('item-a/x'));
    }

    public function testSaveNodeDoesNotCascadeWhenPathautoIsOff(): void
    {
        $this->setUpBodyFixture();
        $siteDir = $this->reloadBodyFixtureWith(array(
            $this->outlineItem('parent', null, 'old-parent'),
            $this->outlineItem('child', 'parent', 'old-parent/child'),
        ), false);
        $result = $this->saveNodeBody(
            '<page-break title="Renamed" item-id="parent"></page-break><p>x</p>',
            array('id' => 'parent')
        );
        $this->assertSame(200, $result['status']);
        $this->assertSame(
            array('parent' => 'old-parent', 'child' => 'old-parent/child'),
            $this->writtenSlugs($siteDir)
        );
    }

    public function testSaveNodeDescriptionNeverIncludesScriptText(): void
    {
        $this->setUpBodyFixture();
        $result = $this->saveNodeBody(
            '<page-break title="T" item-id="item-a"></page-break><script>alert("x")</script><p>After script</p>'
        );
        $this->assertSame(200, $result['status']);
        $this->assertSame('After script', $result['data']->description);
    }
}

/**
 * HAXCMS mock subclass that adds the outlineSchema property (a real
 * JSONOutlineSchema) needed by itemFromParams / saveOutline's newItem() call.
 * All token/access/site behavior is inherited from OperationsTestHaxcms.
 */
class OperationsNodeTestHaxcms extends OperationsTestHaxcms
{
    public $outlineSchema;
    // optional themes map returned by getThemes() (saveNode developer-theme)
    public $themes = null;
    private $realPageBreakParser;

    public function getThemes()
    {
        return $this->themes !== null ? $this->themes : parent::getThemes();
    }

    public function __construct()
    {
        parent::__construct();
        $this->outlineSchema = new JSONOutlineSchema();
    }

    /**
     * Mirror HAXCMS::generateMachineName so itemFromParams can mint ids for
     * saveNode's new-page-from-body path (it is invoked when the page-break
     * carries an item-id). Security filters kept identical to the original.
     */
    public function generateMachineName($name)
    {
        $name = str_replace(chr(0), '', (string) $name);
        $name = urldecode($name);
        $name = preg_replace('/\.{2,}/', '', $name);
        $name = str_replace(array('\\\\', '/'), '', $name);
        $name = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $name);
        $name = preg_replace('/[-_]{2,}/', '-', $name);
        $name = trim($name, '-_');
        $name = strtolower($name);
        return $name === '' ? 'default' : $name;
    }

    /**
     * Use the REAL pageBreakParser, not the shared mock's single-fake-page
     * stub: saveNode's no-page-break refusal (haxcms-nodejs PR #45 parity)
     * depends on the real parser returning an empty list for a body without
     * a <page-break>, which the stub would mask. A ReflectionClass instance
     * skips HAXCMS's stateful constructor (same technique as
     * HAXCMSHelpersTest).
     */
    /**
     * Use the REAL generateSlugName (same reflection seam as
     * pageBreakParser below) so slug assertions reflect production rules,
     * including the reserved "x" route segment applied after generation.
     */
    public function generateSlugName($name)
    {
        if (!isset($this->realPageBreakParser)) {
            $this->realPageBreakParser = (new ReflectionClass(HAXCMS::class))
                ->newInstanceWithoutConstructor();
        }
        return $this->realPageBreakParser->generateSlugName($name);
    }

    public function pageBreakParser($body)
    {
        if (!isset($this->realPageBreakParser)) {
            $this->realPageBreakParser = (new ReflectionClass(HAXCMS::class))
                ->newInstanceWithoutConstructor();
        }
        return $this->realPageBreakParser->pageBreakParser($body);
    }
}

/**
 * HAXCMSSite test subclass that no-ops the git/twig collaborators while
 * keeping the real manifest load/save, recurseCopy, addPage, deleteNode,
 * updateNode, loadNode, getUniqueSlugName, and itemFromParams. This lets
 * the REAL mutation logic in the Operations routes run against a temp
 * fixture without a git binary or twig template tree.
 */
class OperationsNodeTestSite extends HAXCMSSite
{
    public $gitCommits = array();
    // what a save did, in order (haxtheweb/issues#3293)
    public $order = array();

    public function updateNode($page, $persist = true)
    {
        $this->order[] = 'updateNode persist=' . ($persist ? 'true' : 'false');
        return parent::updateNode($page, $persist);
    }
    // set to make the page delete itself fail, as a failed write would
    public $failDeleteNode = false;

    public function deleteNode($page, $rebuild = true)
    {
        if ($this->failDeleteNode) {
            return false;
        }
        return parent::deleteNode($page, $rebuild);
    }

    public function gitCommit($msg = 'Committed changes')
    {
        $this->gitCommits[] = $msg;
        $this->order[] = 'commit';
        return true;
    }

    public function rebuildManagedFiles($templates = array())
    {
        return null;
    }

    public function updateAlternateFormats($format = null)
    {
        // what the rebuild reads: site.json as it is on disk now
        $onDisk = json_decode((string) @file_get_contents($this->manifest->file));
        $this->order[] = 'generated files from site.json updated='
            . (isset($onDisk->metadata->site->updated) ? $onDisk->metadata->site->updated : 'none');
        return null;
    }

    public function writePageAlternateFormats($page, $htmlContent = '')
    {
        return true;
    }
}
