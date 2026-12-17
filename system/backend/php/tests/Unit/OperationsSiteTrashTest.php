<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestDox;
require_once __DIR__ . '/OperationsTestHaxcms.php';

/**
 * haxtheweb/issues#3466: the site trash, slugs kept through outline saves,
 * and the menu depth cap. Parity mirror of haxcms-nodejs
 * test/unit/site-trash.test.cjs (same TestDox names).
 */
class OperationsSiteTrashTest extends TestCase
{
    private $haxcms;
    private $ops;
    private $savedHaxcms;
    private $savedServerSoftware;
    private $tmpRoot;
    private $fixtureDirName;
    private $siteName = 'trash-site';
    // client id used in a test => the id the backend gave the page
    private $ids = array();

    protected function setUp(): void
    {
        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        if (isset($_SERVER['SERVER_SOFTWARE'])) {
            $this->savedServerSoftware = $_SERVER['SERVER_SOFTWARE'];
        }
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        $this->fixtureDirName = 'fixtures_site_trash_' . uniqid();
        $this->tmpRoot = HAXCMS_ROOT . '/' . $this->fixtureDirName;
        $this->haxcms = new SiteTrashTestHaxcms();
        $this->haxcms->configDirectory = $this->tmpRoot . '/_config';
        mkdir($this->haxcms->configDirectory, 0777, true);
        $this->haxcms->validRequestToken = true;
        $this->haxcms->sitesDirectory = $this->fixtureDirName;
        $GLOBALS['HAXCMS'] = $this->haxcms;
        $this->ops = new Operations();
    }

    protected function tearDown(): void
    {
        if (isset($this->savedHaxcms)) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        if (isset($this->savedServerSoftware)) {
            $_SERVER['SERVER_SOFTWARE'] = $this->savedServerSoftware;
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
            if (is_link($path) || !is_dir($path)) {
                @unlink($path);
            } else {
                $this->rrmdir($path);
            }
        }
        @rmdir($dir);
    }

    private function buildSite(bool $pathauto = true): void
    {
        mkdir($this->siteDir() . '/pages', 0777, true);
        $manifest = (object) array(
            'id' => 'site-uuid',
            'title' => 'Trash Site',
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
        file_put_contents($this->siteDir() . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
        $this->reloadSite();
    }

    private function reloadSite(): SiteTrashTestSite
    {
        $site = new SiteTrashTestSite();
        $site->load($this->tmpRoot, '/', $this->siteName);
        $this->haxcms->loadedSite = $site;
        return $site;
    }

    private function siteDir(): string
    {
        return $this->tmpRoot . '/' . $this->siteName;
    }

    private function trashDir(): string
    {
        return $this->haxcms->configDirectory . '/trash/site-uuid';
    }

    private function readItems(): array
    {
        $decoded = json_decode(file_get_contents($this->siteDir() . '/site.json'));
        return isset($decoded->items) ? array_values((array) $decoded->items) : array();
    }

    private function realId($id)
    {
        if (is_string($id) && isset($this->ids[$id])) {
            return $this->ids[$id];
        }
        return $id;
    }

    private function byId(string $id)
    {
        $id = $this->realId($id);
        foreach ($this->readItems() as $item) {
            if ($item->id === $id) {
                return $item;
            }
        }
        return null;
    }

    private function callOp(string $method, array $params, array $raw = array())
    {
        $this->ops->params = array_merge(array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
        ), $params);
        $this->ops->rawParams = $raw;
        $this->reloadSite();
        return $this->ops->$method();
    }

    private function save(array $items)
    {
        foreach ($items as $key => $item) {
            // pages made by an earlier save are sent by the id they were given
            if (empty($item['new'])) {
                $items[$key]['id'] = $this->realId($item['id']);
            }
            $items[$key]['parent'] = $this->realId(isset($item['parent']) ? $item['parent'] : null);
        }
        $result = $this->callOp('saveOutline', array(), array('items' => $items));
        if (is_array($result) && isset($result['idMap'])) {
            foreach ((array) $result['idMap'] as $client => $server) {
                $this->ids[(string) $client] = $server;
            }
        }
        return $result;
    }

    /** Request params naming a page by its test id. */
    private function node(string $id, array $extra = array()): array
    {
        return array('node' => array_merge(array('id' => $this->realId($id)), $extra));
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

    /** The request outline-designer sends for a page as it is now. */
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

    /** Every page as outline-designer sends it, with changes for some ids. */
    private function sentAll(array $changes = array()): array
    {
        $byReal = array();
        foreach ($changes as $id => $change) {
            $byReal[$this->realId($id)] = $change;
        }
        $out = array();
        foreach ($this->readItems() as $item) {
            $out[] = $this->sent($item, isset($byReal[$item->id]) ? $byReal[$item->id] : array());
        }
        return $out;
    }

    /** Pages with ids p1..p$depth, each the child of the one before. */
    private function buildChain(int $depth): void
    {
        $pages = array();
        for ($i = 1; $i <= $depth; $i++) {
            $pages[] = $this->newPage('p' . $i, 'Level ' . $i, array(
                'parent' => $i === 1 ? null : 'p' . ($i - 1),
                'indent' => $i - 1,
            ));
        }
        $result = $this->save($pages);
        $this->assertArrayHasKey('items', $result);
    }

    // =========================================================================
    // slugs
    // =========================================================================

    #[TestDox('slugs: an outline save keeps the slug of a page whose title and parent did not change')]
    public function testUntouchedSlugIsKept(): void
    {
        $this->buildSite(true);
        $this->save(array(
            $this->newPage('a', 'Lesson 1: Finding your way around HAX'),
            $this->newPage('b', 'Other page', array('order' => 1)),
        ));
        // a hand-set slug that does not match the title, as kits ship them
        $raw = json_decode(file_get_contents($this->siteDir() . '/site.json'));
        foreach ($raw->items as $item) {
            if ($item->id === $this->realId('a')) {
                $item->slug = 'lesson-1';
            }
        }
        file_put_contents($this->siteDir() . '/site.json', json_encode($raw, JSON_PRETTY_PRINT));
        // nest the other page under it: page a itself is sent unchanged
        $result = $this->save($this->sentAll(array('b' => array('parent' => 'a', 'indent' => 1, 'order' => 0))));
        $this->assertArrayHasKey('items', $result);
        $this->assertSame('lesson-1', $this->byId('a')->slug);
        $this->assertSame('lesson-1/other-page', $this->byId('b')->slug);
    }

    #[TestDox('slugs: a changed title still regenerates the slug with pathauto on')]
    public function testRenamedPageGetsANewSlug(): void
    {
        $this->buildSite(true);
        $this->save(array($this->newPage('a', 'First title')));
        $this->assertSame('first-title', $this->byId('a')->slug);
        $this->save($this->sentAll(array('a' => array('title' => 'Second title'))));
        $this->assertSame('second-title', $this->byId('a')->slug);
    }

    #[TestDox('slugs: a page that moves under a new parent gets that parent in its slug')]
    public function testMovedPageGetsANewSlug(): void
    {
        $this->buildSite(true);
        $this->save(array(
            $this->newPage('a', 'Parent'),
            $this->newPage('b', 'Child', array('order' => 1)),
        ));
        $this->save($this->sentAll(array('b' => array('parent' => 'a', 'indent' => 1, 'order' => 0))));
        $this->assertSame('parent/child', $this->byId('b')->slug);
    }

    // =========================================================================
    // depth cap
    // =========================================================================

    #[TestDox('depth: an outline save may nest pages 10 levels deep')]
    public function testTenLevelsAreAllowed(): void
    {
        $this->buildSite(false);
        $this->buildChain(10);
        $this->assertCount(10, $this->readItems());
    }

    #[TestDox('depth: an outline save that nests a page 11 levels deep is refused and writes nothing')]
    public function testElevenLevelsAreRefused(): void
    {
        $this->buildSite(false);
        $this->buildChain(10);
        $before = file_get_contents($this->siteDir() . '/site.json');
        $result = $this->save(array_merge($this->sentAll(), array(
            $this->newPage('p11', 'Level 11', array('parent' => 'p10', 'indent' => 10)),
        )));
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('Pages can be nested at most 10 levels deep', $result['__failed']['message']);
        $this->assertSame($before, file_get_contents($this->siteDir() . '/site.json'));
    }

    #[TestDox('depth: an outline already deeper than the cap can still be saved unchanged')]
    public function testExistingDeepOutlineStillSaves(): void
    {
        $this->buildSite(false);
        $this->buildChain(10);
        // made before the cap: two more levels written straight to site.json
        $raw = json_decode(file_get_contents($this->siteDir() . '/site.json'));
        foreach (array(11, 12) as $level) {
            $item = clone $raw->items[0];
            $item->id = 'p' . $level;
            $item->title = 'Level ' . $level;
            $item->parent = $level === 11 ? $this->realId('p10') : 'p11';
            $item->indent = $level - 1;
            $item->slug = 'level-' . $level;
            $item->location = 'pages/p' . $level . '/index.html';
            mkdir($this->siteDir() . '/pages/p' . $level, 0777, true);
            file_put_contents($this->siteDir() . '/pages/p' . $level . '/index.html', '<p></p>');
            $raw->items[] = $item;
        }
        file_put_contents($this->siteDir() . '/site.json', json_encode($raw, JSON_PRETTY_PRINT));
        $result = $this->save($this->sentAll(array('p12' => array('title' => 'Renamed'))));
        $this->assertArrayHasKey('items', $result);
        $this->assertSame('Renamed', $this->byId('p12')->title);
    }

    #[TestDox('depth: indenting a page past 10 levels with page details is refused')]
    public function testIndentPastTheCapIsRefused(): void
    {
        $this->buildSite(false);
        $this->buildChain(10);
        // a sibling of p10 to indent under it
        $this->save(array_merge($this->sentAll(), array(
            $this->newPage('s', 'Sibling', array('parent' => 'p9', 'indent' => 9, 'order' => 1)),
        )));
        $result = $this->callOp('saveNodeDetails', $this->node('s', array('details' => array('operation' => 'indent'))));
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame($this->realId('p9'), $this->byId('s')->parent);
    }

    // =========================================================================
    // trash
    // =========================================================================

    #[TestDox('trash: a page deleted by an outline save moves to the trash, outside the site')]
    public function testOutlineDeleteMovesThePageToTrash(): void
    {
        $this->buildSite(false);
        $this->save(array(
            $this->newPage('a', 'Keep'),
            $this->newPage('b', 'Gone', array('order' => 1, 'contents' => '<p>Deleted words</p>')),
        ));
        $location = $this->byId('b')->location;
        $result = $this->save($this->sentAll(array('b' => array('delete' => true))));
        $this->assertNull($this->byId('b'));
        $this->assertFileDoesNotExist($this->siteDir() . '/' . $location);
        $trashed = (array) $result['trashed'];
        $this->assertArrayHasKey($this->realId('b'), $trashed);
        $entry = $this->trashDir() . '/' . $trashed[$this->realId('b')];
        $this->assertFileExists($entry . '/entry.json');
        $this->assertStringContainsString('Deleted words', file_get_contents($entry . '/page/index.html'));
        $record = json_decode(file_get_contents($entry . '/entry.json'));
        $this->assertSame('saveOutline', $record->via);
        $this->assertSame($this->realId('b'), $record->item->id);
    }

    #[TestDox('trash: deleting a parent in an outline save moves its children up and trashes only the parent')]
    public function testOutlineDeleteOfAParentKeepsItsChildren(): void
    {
        $this->buildSite(false);
        $this->save(array(
            $this->newPage('a', 'Parent'),
            $this->newPage('c', 'Child', array('parent' => 'a', 'indent' => 1)),
        ));
        $result = $this->save($this->sentAll(array('a' => array('delete' => true))));
        $this->assertNull($this->byId('a'));
        $this->assertNull($this->byId('c')->parent);
        $this->assertSame(array($this->realId('a')), array_keys((array) $result['trashed']));
    }

    #[TestDox('trash: deleteNode moves the page to the trash and answers with the entry id')]
    public function testDeleteNodeMovesThePageToTrash(): void
    {
        $this->buildSite(false);
        $this->save(array($this->newPage('a', 'Alone')));
        $location = $this->byId('a')->location;
        $result = $this->callOp('deleteNode', $this->node('a'));
        $this->assertSame(200, $result['status']);
        $this->assertIsString($result['trashId']);
        $this->assertFileDoesNotExist($this->siteDir() . '/' . $location);
        $this->assertDirectoryExists($this->trashDir() . '/' . $result['trashId'] . '/page');
    }

    #[TestDox('trash: listTrash shows deleted pages, newest first')]
    public function testListTrash(): void
    {
        $this->buildSite(false);
        $this->save(array($this->newPage('a', 'Alone')));
        $deleted = $this->callOp('deleteNode', $this->node('a'));
        $result = $this->callOp('listTrash', array());
        $this->assertSame(200, $result['status']);
        $this->assertCount(1, $result['data']['items']);
        $entry = $result['data']['items'][0];
        $this->assertSame($deleted['trashId'], $entry['id']);
        $this->assertSame($this->realId('a'), $entry['itemId']);
        $this->assertSame('Alone', $entry['title']);
        $this->assertSame('deleteNode', $entry['via']);
    }

    #[TestDox('trash: restoring puts the page back under its parent with its content and removes the entry')]
    public function testRestore(): void
    {
        $this->buildSite(false);
        $this->save(array(
            $this->newPage('a', 'Parent'),
            $this->newPage('b', 'Child', array('parent' => 'a', 'indent' => 1, 'contents' => '<p>Child words</p>')),
            $this->newPage('c', 'Sibling', array('parent' => 'a', 'indent' => 1, 'order' => 1)),
        ));
        $deleted = $this->callOp('deleteNode', $this->node('b'));
        $result = $this->callOp('restoreTrashItem', array('trash' => array('id' => $deleted['trashId'])));
        $this->assertSame(200, $result['status']);
        $restored = $this->byId('b');
        $this->assertSame($this->realId('a'), $restored->parent);
        // back in its previous place: first, with its sibling after it
        $this->assertSame(0, (int) $restored->order);
        $this->assertSame(1, (int) $this->byId('c')->order);
        $this->assertStringContainsString('Child words', file_get_contents($this->siteDir() . '/' . $restored->location));
        $this->assertDirectoryDoesNotExist($this->trashDir() . '/' . $deleted['trashId']);
        $this->assertStringStartsWith('Page restored from trash: Child', end($this->haxcms->loadedSite->gitCommits));
    }

    // haxtheweb/issues#3546: a restored page came back as the last sibling
    #[TestDox('trash: a restored page takes its previous place among its siblings')]
    public function testRestorePreviousPlace(): void
    {
        $this->buildSite(false);
        $this->save(array(
            $this->newPage('a', 'One', array('order' => 0)),
            $this->newPage('b', 'Two', array('order' => 1)),
            $this->newPage('c', 'Three', array('order' => 2)),
            $this->newPage('d', 'Four', array('order' => 3)),
        ));
        $deleted = $this->callOp('deleteNode', $this->node('b'));
        $result = $this->callOp('restoreTrashItem', array('trash' => array('id' => $deleted['trashId'])));
        $this->assertSame(200, $result['status']);
        $pages = array();
        $orders = array();
        foreach (array('a', 'b', 'c', 'd') as $id) {
            $item = $this->byId($id);
            $pages[(int) $item->order] = $item->title;
            $orders[] = (int) $item->order;
        }
        ksort($pages);
        $this->assertSame(array('One', 'Two', 'Three', 'Four'), array_values($pages));
        // no two siblings share an order
        $this->assertCount(4, array_unique($orders));
    }

    #[TestDox('trash: a restored page whose old place is past the end goes last')]
    public function testRestorePastTheEnd(): void
    {
        $this->buildSite(false);
        $this->save(array(
            $this->newPage('a', 'One', array('order' => 0)),
            $this->newPage('b', 'Two', array('order' => 1)),
            $this->newPage('c', 'Three', array('order' => 2)),
        ));
        $deleted = $this->callOp('deleteNode', $this->node('c'));
        $this->callOp('deleteNode', $this->node('b'));
        $result = $this->callOp('restoreTrashItem', array('trash' => array('id' => $deleted['trashId'])));
        $this->assertSame(200, $result['status']);
        $this->assertGreaterThan((int) $this->byId('a')->order, (int) $this->byId('c')->order);
    }

    #[TestDox('trash: a page whose parent is gone is restored at the top level')]
    public function testRestoreWithoutItsParent(): void
    {
        $this->buildSite(false);
        $this->save(array(
            $this->newPage('a', 'Parent'),
            $this->newPage('b', 'Child', array('parent' => 'a', 'indent' => 1)),
        ));
        $deleted = $this->callOp('deleteNode', $this->node('b'));
        $this->callOp('deleteNode', $this->node('a'));
        $result = $this->callOp('restoreTrashItem', array('trash' => array('id' => $deleted['trashId'])));
        $this->assertSame(200, $result['status']);
        $this->assertNull($this->byId('b')->parent);
    }

    #[TestDox('trash: a restored page whose slug was taken gets a unique one')]
    public function testRestoreWithATakenSlug(): void
    {
        $this->buildSite(false);
        $this->save(array($this->newPage('a', 'Same', array('slug' => 'same'))));
        $deleted = $this->callOp('deleteNode', $this->node('a'));
        $this->save(array($this->newPage('n', 'Same', array('slug' => 'same'))));
        $this->callOp('restoreTrashItem', array('trash' => array('id' => $deleted['trashId'])));
        $this->assertSame('same', $this->byId('n')->slug);
        $this->assertNotSame('same', $this->byId('a')->slug);
    }

    #[TestDox('trash: an unknown or malformed entry id is a 404 and touches nothing')]
    public function testUnknownEntry(): void
    {
        $this->buildSite(false);
        foreach (array('nope', '../site-uuid', '') as $id) {
            $result = $this->callOp('restoreTrashItem', array('trash' => array('id' => $id)));
            $this->assertSame(404, $result['__failed']['status']);
            $result = $this->callOp('purgeTrashItem', array('trash' => array('id' => $id)));
            $this->assertSame(404, $result['__failed']['status']);
        }
    }

    #[TestDox('trash: purging deletes one entry for good, emptying deletes them all')]
    public function testPurgeAndEmpty(): void
    {
        $this->buildSite(false);
        $this->save(array(
            $this->newPage('a', 'One'),
            $this->newPage('b', 'Two', array('order' => 1)),
            $this->newPage('c', 'Three', array('order' => 2)),
        ));
        $first = $this->callOp('deleteNode', $this->node('a'));
        $this->callOp('deleteNode', $this->node('b'));
        $this->callOp('deleteNode', $this->node('c'));
        $result = $this->callOp('purgeTrashItem', array('trash' => array('id' => $first['trashId'])));
        $this->assertSame(200, $result['status']);
        $this->assertCount(2, $this->callOp('listTrash', array())['data']['items']);
        $result = $this->callOp('emptyTrash', array());
        $this->assertSame(2, $result['data']['purged']);
        $this->assertCount(0, $this->callOp('listTrash', array())['data']['items']);
    }

    #[TestDox('trash: entries older than 30 days are purged')]
    public function testOldEntriesArePurged(): void
    {
        $this->buildSite(false);
        $this->save(array($this->newPage('a', 'Old')));
        $deleted = $this->callOp('deleteNode', $this->node('a'));
        $file = $this->trashDir() . '/' . $deleted['trashId'] . '/entry.json';
        $record = json_decode(file_get_contents($file));
        $record->deletedAt = time() - (31 * 86400);
        file_put_contents($file, json_encode($record));
        $this->assertCount(0, $this->callOp('listTrash', array())['data']['items']);
        $this->assertDirectoryDoesNotExist($this->trashDir() . '/' . $deleted['trashId']);
    }

    #[TestDox('trash: an invalid site token is refused')]
    public function testInvalidToken(): void
    {
        $this->buildSite(false);
        $this->haxcms->validRequestToken = false;
        $result = $this->callOp('listTrash', array());
        $this->assertSame(403, $result['__failed']['status']);
    }
}

class SiteTrashTestHaxcms extends OperationsTestHaxcms
{
    public $outlineSchema;

    public function __construct()
    {
        parent::__construct();
        $this->outlineSchema = new JSONOutlineSchema();
    }
}

/**
 * HAXCMSSite double: records git commits; skips feed and managed-file
 * rebuilds. Real manifest, loadNode, deleteNode, getUniqueSlugName.
 */
class SiteTrashTestSite extends HAXCMSSite
{
    public $gitCommits = array();

    public function gitCommit($msg = 'Committed changes')
    {
        $this->gitCommits[] = $msg;
        return true;
    }

    public function rebuildManagedFiles($templates = array())
    {
        return null;
    }

    public function updateAlternateFormats($format = null)
    {
        return null;
    }

    public function writePageAlternateFormats($page, $htmlContent = '')
    {
        return null;
    }
}
