<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/OperationsTestHaxcms.php';

/**
 * createNode (lib/operations/createNode.php), single-node mode: the
 * `node.duplicate` and `node.contents` branches had no coverage. These are
 * how the editor's "duplicate page" and the import flows (docx/html/pdf
 * converted client-side to HTML) put content onto a brand new page, so they
 * are a stored-content write path:
 *
 *   - duplicate copies the source page's body onto the new page, through
 *     sanitizeHTMLForStorage
 *   - an unknown duplicate source still creates the page, from boilerplate
 *   - contents are written through sanitizeHTMLForStorage (script and inline
 *     event handlers never reach disk)
 *   - contents with no inline images leave page.metadata.files empty
 *   - a client-supplied node id with traversal cannot escape pages/
 *   - the commit message names the new page
 *   - items (bulk): deleted entries are skipped; an all-delete or empty
 *     payload answers 400 instead of 200 with no page
 *   - (skipped, bug) the single-node title should be stored as plain text
 *
 * The route builds write paths from HAXCMS_ROOT/<sitesDirectory>/<site>/, so
 * the fixture is nested under the bootstrap's temp HAXCMS_ROOT with
 * sitesDirectory rebound (same pattern as OperationsSaveOutlineGapsTest).
 */
class OperationsCreateNodeContentTest extends TestCase
{
    private $haxcms;
    private $ops;
    private $savedHaxcms;
    private $savedServerSoftware;
    private $tmpRoot;
    private $fixtureDirName;
    private $siteName = 'create-node-site';

    protected function setUp(): void
    {
        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        if (isset($_SERVER['SERVER_SOFTWARE'])) {
            $this->savedServerSoftware = $_SERVER['SERVER_SOFTWARE'];
        }
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        $boilerplateDir = HAXCMS_ROOT . '/system/boilerplate/page/default';
        if (!is_dir($boilerplateDir)) {
            mkdir($boilerplateDir, 0777, true);
        }
        if (!file_exists($boilerplateDir . '/index.html')) {
            file_put_contents($boilerplateDir . '/index.html', '<p>Default page content</p>');
        }
        $this->fixtureDirName = 'fixtures_create_node_' . bin2hex(random_bytes(6));
        $this->tmpRoot = HAXCMS_ROOT . '/' . $this->fixtureDirName;
        $this->buildSite();

        $this->haxcms = new CreateNodeContentTestHaxcms();
        $this->haxcms->configDirectory = $this->tmpRoot . '/_config';
        mkdir($this->haxcms->configDirectory, 0777, true);
        $this->haxcms->validRequestToken = true;
        $this->haxcms->sitesDirectory = $this->fixtureDirName;
        $GLOBALS['HAXCMS'] = $this->haxcms;

        $site = new CreateNodeContentTestSite();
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
        $this->rrmdir($this->tmpRoot);
    }

    /**
     * A list or an object where a page's text belongs: PHP failed with a 500 (urldecode() given an array) and
     * haxcms-nodejs made a page named "[object Object]". Both refuse it. Same cases in haxcms-nodejs
     * test/unit/create-node-fields.test.cjs.
     *
     * @dataProvider notTextPages
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('notTextPages')]
    public function testAPageFieldThatIsNotTextIsRefused(array $params, string $field): void
    {
        $manifest = $this->tmpRoot . '/' . $this->siteName . '/site.json';
        $before = file_get_contents($manifest);
        $this->ops->params = $params + array('site' => array('name' => $this->siteName), 'site_token' => 'token');
        $result = $this->ops->createNode();
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('Invalid ' . $field . ' value', $result['__failed']['message']);
        $this->assertSame($before, file_get_contents($manifest), 'nothing was written');
    }

    public static function notTextPages(): array
    {
        return array(
            'title' => array(array('node' => array('title' => array('a' => 1))), 'title'),
            'id' => array(array('node' => array('title' => 'A', 'id' => array('x'))), 'id'),
            'contents' => array(array('node' => array('title' => 'A', 'contents' => array('x'))), 'contents'),
            'parent' => array(array('items' => array(array('title' => 'A', 'parent' => array('x')))), 'parent'),
            'second of a list' => array(array('items' => array(array('title' => 'A'), array('title' => 'B', 'slug' => array('x')))), 'slug'),
        );
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir) || is_link($dir)) {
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

    private function buildSite(): void
    {
        $siteDir = $this->siteDir();
        mkdir($siteDir . '/pages/item-a', 0777, true);
        file_put_contents(
            $siteDir . '/pages/item-a/index.html',
            '<p>Source body</p><img src="x" onerror="alert(1)"><script>alert(2)</script>'
        );
        $manifest = (object) array(
            'id' => 'site-uuid',
            'title' => 'Create Node Site',
            'author' => '',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => (object) array(
                'site' => (object) array(
                    'name' => $this->siteName,
                    'settings' => (object) array('pathauto' => false),
                ),
                'platform' => (object) array('features' => (object) array()),
            ),
            'items' => array(
                (object) array(
                    'id' => 'item-a',
                    'indent' => 0,
                    'location' => 'pages/item-a/index.html',
                    'slug' => 'item-a',
                    'order' => 0,
                    'parent' => null,
                    'title' => 'Item A',
                    'description' => '',
                    'metadata' => (object) array('created' => 1000000, 'updated' => 1000000),
                ),
            ),
        );
        file_put_contents($siteDir . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
    }

    private function siteDir(): string
    {
        return $this->tmpRoot . '/' . $this->siteName;
    }

    private function persistedById(): array
    {
        $decoded = json_decode(file_get_contents($this->siteDir() . '/site.json'));
        $byId = array();
        foreach ($decoded->items as $item) {
            $byId[$item->id] = $item;
        }
        return $byId;
    }

    private function create(array $node, array $extra = array()): array
    {
        $this->ops->params = $extra + array(
            'site_token' => 'accepted-by-double',
            'site' => array('name' => $this->siteName),
            'node' => $node,
        );
        return $this->ops->createNode();
    }

    private function pageBody(string $id): string
    {
        return file_get_contents($this->siteDir() . '/pages/' . $id . '/index.html');
    }

    /**
     * Replace the outline with a chain l1 > l2 > ... > l<depth> and reload
     * the site from disk.
     */
    private function buildChain(int $depth): void
    {
        $file = $this->siteDir() . '/site.json';
        $manifest = json_decode(file_get_contents($file));
        $manifest->items = array();
        for ($level = 1; $level <= $depth; $level++) {
            $id = 'l' . $level;
            if (!is_dir($this->siteDir() . '/pages/' . $id)) {
                mkdir($this->siteDir() . '/pages/' . $id, 0777, true);
            }
            file_put_contents($this->siteDir() . '/pages/' . $id . '/index.html', '<p>' . $id . '</p>');
            $manifest->items[] = (object) array(
                'id' => $id,
                'indent' => $level - 1,
                'location' => 'pages/' . $id . '/index.html',
                'slug' => $id,
                'order' => 0,
                'parent' => $level === 1 ? null : 'l' . ($level - 1),
                'title' => 'Level ' . $level,
                'description' => '',
                'metadata' => (object) array('created' => 1000000, 'updated' => 1000000),
            );
        }
        file_put_contents($file, json_encode($manifest, JSON_PRETTY_PRINT));
        $site = new CreateNodeContentTestSite();
        $site->load($this->tmpRoot, '/', $this->siteName);
        $this->haxcms->loadedSite = $site;
    }

    private function createUnder(string $parent, array $node): array
    {
        $this->ops->params = array(
            'site_token' => 'accepted-by-double',
            'site' => array('name' => $this->siteName),
            'node' => $node,
            'parent' => $parent,
        );
        return $this->ops->createNode();
    }

    // =========================================================================
    // depth cap (haxtheweb/issues#3466; haxcms-nodejs create-node-depth)
    // =========================================================================

    public function testAPageAtTheTenthLevelIsCreated(): void
    {
        $this->buildChain(9);
        $result = $this->createUnder('l9', array('title' => 'New Child'));
        $this->assertSame(200, $result['status']);
        $this->assertSame('l9', $result['data']->parent);
    }

    public function testAnEleventhLevelIsRefusedAndNothingIsWritten(): void
    {
        $this->buildChain(10);
        $before = file_get_contents($this->siteDir() . '/site.json');
        $pagesBefore = scandir($this->siteDir() . '/pages');
        $result = $this->createUnder('l10', array('title' => 'New Child'));
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('tooDeep', $result['__failed']['reason']);
        $this->assertSame($before, file_get_contents($this->siteDir() . '/site.json'));
        $this->assertSame($pagesBefore, scandir($this->siteDir() . '/pages'));
    }

    // a bulk create (items: [...]) obeys the cap too: before, it went
    // straight to addPage and could put a page at level 11
    // (haxtheweb/issues#3520; haxcms-nodejs create-node-depth)
    private function createBulk(array $items): array
    {
        $this->ops->params = array(
            'site_token' => 'accepted-by-double',
            'site' => array('name' => $this->siteName),
            'items' => $items,
        );
        return $this->ops->createNode();
    }

    public function testABulkPageAtTheTenthLevelIsCreated(): void
    {
        $this->buildChain(9);
        $result = $this->createBulk(array(
            array('id' => 'b10', 'title' => 'Bulk ten', 'parent' => 'l9', 'indent' => 9),
        ));
        $this->assertSame(200, $result['status']);
        $this->assertArrayHasKey('b10', $this->persistedById());
    }

    public function testABulkEleventhLevelIsRefusedAndNothingIsWritten(): void
    {
        $this->buildChain(9);
        $before = file_get_contents($this->siteDir() . '/site.json');
        $pagesBefore = scandir($this->siteDir() . '/pages');
        // the tenth level is fine on its own; the page under it, in the same
        // request, is not, so the whole request is refused
        $result = $this->createBulk(array(
            array('id' => 'b10', 'title' => 'Bulk ten', 'parent' => 'l9', 'indent' => 9),
            array('id' => 'b11', 'title' => 'Bulk eleven', 'parent' => 'b10', 'indent' => 10),
        ));
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('tooDeep', $result['__failed']['reason']);
        $this->assertSame($before, file_get_contents($this->siteDir() . '/site.json'));
        $this->assertSame($pagesBefore, scandir($this->siteDir() . '/pages'));
    }

    public function testABulkItemThatIsNotAPageObjectIsRefusedAndNothingIsWritten(): void
    {
        $this->buildChain(1);
        $before = file_get_contents($this->siteDir() . '/site.json');
        $pagesBefore = scandir($this->siteDir() . '/pages');
        // same answer as haxcms-nodejs createNode
        foreach (array(array('a', 1, null), array(array('title' => 'ok'), 'not a page')) as $items) {
            $result = $this->createBulk($items);
            $this->assertSame(400, $result['__failed']['status'], json_encode($items));
            $this->assertSame('Invalid items payload', $result['__failed']['message']);
        }
        $this->assertSame($before, file_get_contents($this->siteDir() . '/site.json'));
        $this->assertSame($pagesBefore, scandir($this->siteDir() . '/pages'));
    }

    public function testANodeThatIsAListIsRefused(): void
    {
        $this->buildChain(1);
        $result = $this->create(array('a', 'b'));
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('Node payload is required', $result['__failed']['message']);
    }

    // =========================================================================
    // duplicate
    // =========================================================================

    public function testDuplicateCopiesSanitizedSourceBody(): void
    {
        $result = $this->create(array('title' => 'Copy of A', 'duplicate' => 'item-a'));
        $this->assertSame(200, $result['status']);
        $newId = $result['data']->id;
        $this->assertNotSame('item-a', $newId);
        $body = $this->pageBody($newId);
        $this->assertStringContainsString('Source body', $body);
        $this->assertStringNotContainsStringIgnoringCase('<script', $body);
        $this->assertStringNotContainsStringIgnoringCase('onerror', $body);
        // the source is untouched
        $this->assertStringContainsString('<script>alert(2)</script>', $this->pageBody('item-a'));
    }

    /** haxtheweb/issues#3596 T2: a copy of a draft must not go live */
    public function testDuplicateOfAnUnpublishedPageStaysUnpublished(): void
    {
        $source = $this->haxcms->loadedSite->loadNode('item-a');
        $source->metadata->published = false;
        $source->metadata->hideInMenu = true;
        $result = $this->create(array('title' => 'Copy of draft', 'duplicate' => 'item-a'));
        $this->assertSame(200, $result['status']);
        $copy = $this->persistedById()[$result['data']->id];
        $this->assertFalse($copy->metadata->published);
        $this->assertTrue($copy->metadata->hideInMenu);
        // the request can still say otherwise
        $result = $this->create(
            array('title' => 'Live copy', 'duplicate' => 'item-a'),
            array('metadata' => array('published' => true))
        );
        $copy = $this->persistedById()[$result['data']->id];
        $this->assertTrue($copy->metadata->published);
        $this->assertTrue($copy->metadata->hideInMenu);
    }

    public function testDuplicateOfAPublishedPageIsPublished(): void
    {
        $result = $this->create(array('title' => 'Copy of A', 'duplicate' => 'item-a'));
        $copy = $this->persistedById()[$result['data']->id];
        $this->assertTrue($copy->metadata->published);
        $this->assertFalse($copy->metadata->hideInMenu);
    }

    public function testDuplicateOfUnknownSourceStillCreatesPageFromBoilerplate(): void
    {
        $result = $this->create(array('title' => 'Orphan copy', 'duplicate' => 'no-such-page'));
        $this->assertSame(200, $result['status']);
        $newId = $result['data']->id;
        $this->assertArrayHasKey($newId, $this->persistedById());
        $this->assertSame(
            file_get_contents(HAXCMS_ROOT . '/system/boilerplate/page/default/index.html'),
            $this->pageBody($newId)
        );
    }

    // =========================================================================
    // contents
    // =========================================================================

    public function testContentsAreSanitizedBeforeTheyReachDisk(): void
    {
        $result = $this->create(array(
            'title' => 'Imported',
            'contents' => '<h2>Imported heading</h2><p onclick="steal()">Body</p>'
                . '<script>alert(1)</script><a href="javascript:alert(1)">link</a>',
        ));
        $this->assertSame(200, $result['status']);
        $body = $this->pageBody($result['data']->id);
        $this->assertStringContainsString('Imported heading', $body);
        $this->assertStringContainsString('Body', $body);
        $this->assertStringNotContainsStringIgnoringCase('<script', $body);
        $this->assertStringNotContainsStringIgnoringCase('onclick', $body);
        $this->assertStringNotContainsStringIgnoringCase('javascript:', $body);
    }

    /**
     * haxtheweb/issues#3542 A9: an HTML file dropped on Content becomes a
     * page through the HTML importer, then createNode with its contents.
     * Every block of a multi-paragraph document is kept, and a whole
     * document (doctype, head, body) keeps only its body.
     */
    public function testAMultiParagraphImportKeepsEveryBlock(): void
    {
        $document = "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n"
            . "<meta name=\"viewport\" content=\"width=device-width\">\n<title>Field Guide Import</title>\n"
            . "<link rel=\"stylesheet\" href=\"style.css\">\n<style>body { color: red; }</style>\n</head>\n<body>\n"
            . "<h1>Field Guide</h1>\n<p>First paragraph.</p>\n<p>Second paragraph with <strong>bold</strong>.</p>\n"
            . "<h2>Section Two</h2>\n<ul>\n<li>Item one</li>\n<li>Item two</li>\n</ul>\n"
            . "<ol><li>Step A</li><li>Step B</li></ol>\n<p>Third paragraph at the end.</p>\n</body>\n</html>\n";
        foreach (array('document' => $document) as $label => $contents) {
            $result = $this->create(array('title' => 'field-guide.html', 'contents' => $contents));
            $this->assertSame(200, $result['status'], $label);
            $body = $this->pageBody($result['data']->id);
            foreach (array('Field Guide', 'First paragraph.', 'Second paragraph', 'Section Two', 'Item two', 'Step B', 'Third paragraph at the end.') as $text) {
                $this->assertStringContainsString($text, $body, $label . ': ' . $text);
            }
            foreach (array('<!DOCTYPE', '<html', '<head', '<meta', '<title', 'Field Guide Import', '<link', '<style', '<body') as $leftover) {
                $this->assertStringNotContainsStringIgnoringCase($leftover, $body, $label . ': ' . $leftover);
            }
        }
    }

    /**
     * haxtheweb/issues#3542 D11: a page made by createNode has the
     * published, locked and hideInMenu keys a Kit page has, with the values
     * the editor shows when they are missing; flags the request sets are
     * kept. Same cases in haxcms-nodejs new-page-flags.test.cjs.
     */
    public function testANewPageHasThePublishedLockedAndMenuFlags(): void
    {
        $result = $this->create(array('title' => 'Fresh page'));
        $this->assertSame(200, $result['status']);
        $page = $this->haxcms->loadedSite->loadNode($result['data']->id);
        $this->assertTrue($page->metadata->published);
        $this->assertFalse($page->metadata->locked);
        $this->assertFalse($page->metadata->hideInMenu);
        $stored = json_decode(file_get_contents($this->siteDir() . '/site.json'));
        foreach ($stored->items as $item) {
            if ($item->id === $result['data']->id) {
                $this->assertSame(array(true, false, false), array($item->metadata->published, $item->metadata->locked, $item->metadata->hideInMenu));
            }
        }
        $page = (object) array('metadata' => (object) array('published' => 'false', 'locked' => 'true', 'hideInMenu' => null, 'tags' => 'x'));
        SanitizeContent::applyNewPageFlags($page);
        $this->assertSame(array(false, true, false, 'x'), array($page->metadata->published, $page->metadata->locked, $page->metadata->hideInMenu, $page->metadata->tags));
    }

    public function testContentsWithoutInlineImagesHaveNoFilesList(): void
    {
        // a page that brought no files has no files list (same as haxcms-nodejs)
        $result = $this->create(array('title' => 'Plain', 'contents' => '<p>No images here</p>'));
        $this->assertSame(200, $result['status']);
        $page = $this->haxcms->loadedSite->loadNode($result['data']->id);
        $this->assertIsObject($page->metadata);
        $this->assertFalse(isset($page->metadata->files));
    }

    public function testDuplicateWinsOverContentsWhenBothAreSent(): void
    {
        $result = $this->create(array(
            'title' => 'Both',
            'duplicate' => 'item-a',
            'contents' => '<p>Ignored contents</p>',
        ));
        $this->assertSame(200, $result['status']);
        $body = $this->pageBody($result['data']->id);
        $this->assertStringContainsString('Source body', $body);
        $this->assertStringNotContainsString('Ignored contents', $body);
    }

    // =========================================================================
    // id / commit
    // =========================================================================

    public function testTraversalNodeIdStaysInsidePages(): void
    {
        $result = $this->create(array(
            'title' => 'Sneaky',
            'id' => '../../../escaped',
            'contents' => '<p>sneaky</p>',
        ));
        $this->assertSame(200, $result['status']);
        $item = $result['data'];
        $this->assertStringNotContainsString('..', $item->id);
        $this->assertStringNotContainsString('/', $item->id);
        $this->assertSame('pages/' . $item->id . '/index.html', $item->location);
        $this->assertFileExists($this->siteDir() . '/' . $item->location);
        $this->assertDirectoryDoesNotExist($this->tmpRoot . '/escaped');
        $this->assertDirectoryDoesNotExist(HAXCMS_ROOT . '/escaped');
    }

    public function testSingleNodeTitleIsStoredAsPlainText(): void
    {
        // Security (SEC-SANITIZE): single-node createNode stores plain text
        // titles, like saveOutline / saveNodeDetails / the bulk items path
        $result = $this->create(array('title' => '<img src=x onerror=alert(1)><b>Hello</b>'));
        $this->assertSame(200, $result['status']);
        $this->assertSame('Hello', $this->persistedById()[$result['data']->id]->title);
    }

    // =========================================================================
    // items (bulk create)
    // =========================================================================

    private function createWith(array $extra): array
    {
        $this->ops->params = array_merge(array(
            'site_token' => 'accepted-by-double',
            'site' => array('name' => $this->siteName),
        ), $extra);
        return $this->ops->createNode();
    }

    public function testItemsAllMarkedDeleteAnswer400AndChangeNothing(): void
    {
        $before = file_get_contents($this->siteDir() . '/site.json');
        $result = $this->createWith(array('items' => array(
            array('title' => 'Gone 1', 'delete' => true),
            array('title' => 'Gone 2', 'delete' => true),
        )));
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('Invalid items payload (every item is marked delete)', $result['__failed']['message']);
        $this->assertSame($before, file_get_contents($this->siteDir() . '/site.json'));
        $this->assertSame(array(), $this->haxcms->loadedSite->gitCommits);
    }

    public function testEmptyItemsWithoutNodeAnswer400(): void
    {
        $result = $this->createWith(array('items' => array()));
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('Node payload is required', $result['__failed']['message']);
        $this->assertSame(array(), $this->haxcms->loadedSite->gitCommits);
    }

    public function testEmptyItemsWithNodeCreatesTheNode(): void
    {
        // the items route treats an empty items array as no bulk payload and
        // lets a node through; the node is what gets created
        $result = $this->createWith(array(
            'items' => array(),
            'node' => array('title' => 'Single from node'),
        ));
        $this->assertSame(200, $result['status']);
        $this->assertSame('Single from node', $result['data']->title);
        $this->assertArrayHasKey($result['data']->id, $this->persistedById());
    }

    public function testItemsSkipDeletedEntriesAndReturnTheLastCreated(): void
    {
        $result = $this->createWith(array('items' => array(
            array('title' => 'Kept 1'),
            array('title' => 'Dropped', 'delete' => true),
            array('title' => 'Kept 2'),
        )));
        $this->assertSame(200, $result['status']);
        $this->assertSame('Kept 2', $result['data']->title);
        $titles = array_map(function ($item) { return $item->title; }, array_values($this->persistedById()));
        $this->assertContains('Kept 1', $titles);
        $this->assertContains('Kept 2', $titles);
        $this->assertNotContains('Dropped', $titles);
        $this->assertCount(1, $this->haxcms->loadedSite->gitCommits);
    }

    // =========================================================================
    // an id the site already has: a page's id is its folder, so a second page
    // under the same id would share the first page's file and replace its
    // content. Refused before anything is written (mirrors haxcms-nodejs).
    // =========================================================================

    private function itemsNamed(string $id): array
    {
        $decoded = json_decode(file_get_contents($this->siteDir() . '/site.json'));
        return array_values(array_filter($decoded->items, function ($item) use ($id) {
            return $item->id === $id;
        }));
    }

    public function testSingleNodeUnderATakenIdIsRefusedAndKeepsTheFirstPage(): void
    {
        $first = $this->create(array('id' => 'dup-check', 'title' => 'First', 'contents' => '<p>first-body</p>'));
        $this->assertSame(200, $first['status']);
        $firstBody = $this->pageBody('dup-check');
        $commits = count($this->haxcms->loadedSite->gitCommits);
        $second = $this->create(array('id' => 'dup-check', 'title' => 'Second', 'contents' => '<p>second-body</p>'));
        $this->assertSame(400, $second['__failed']['status']);
        $this->assertSame('Each new outline item requires its own id', $second['__failed']['message']);
        // another spelling of the same stored id
        $respelled = $this->create(array('id' => '../dup-check', 'title' => 'Third', 'contents' => '<p>third</p>'));
        $this->assertSame(400, $respelled['__failed']['status']);
        $this->assertCount(1, $this->itemsNamed('dup-check'));
        $this->assertSame('First', $this->itemsNamed('dup-check')[0]->title);
        $this->assertSame($firstBody, $this->pageBody('dup-check'));
        $this->assertCount($commits, $this->haxcms->loadedSite->gitCommits);
    }

    public function testBulkItemsUnderATakenIdCreateNothing(): void
    {
        $this->assertSame(200, $this->create(array('id' => 'dup-check', 'title' => 'First', 'contents' => '<p>first-body</p>'))['status']);
        $firstBody = $this->pageBody('dup-check');
        $before = file_get_contents($this->siteDir() . '/site.json');
        // an id the site has: no page of that request is made
        $existing = $this->createWith(array('items' => array(
            array('id' => 'dup-bulk-new', 'title' => 'Bulk new', 'contents' => '<p>x</p>'),
            array('id' => 'dup-check', 'title' => 'Bulk clash', 'contents' => '<p>bulk-body</p>'),
        )));
        $this->assertSame(400, $existing['__failed']['status']);
        $this->assertSame('Each new outline item requires its own id', $existing['__failed']['message']);
        // one id twice within a single request
        $twice = $this->createWith(array('items' => array(
            array('id' => 'dup-twice', 'title' => 'One', 'contents' => '<p>one</p>'),
            array('id' => 'dup-twice', 'title' => 'Two', 'contents' => '<p>two</p>'),
        )));
        $this->assertSame(400, $twice['__failed']['status']);
        $this->assertSame($before, file_get_contents($this->siteDir() . '/site.json'));
        $this->assertSame($firstBody, $this->pageBody('dup-check'));
        $this->assertFalse(is_dir($this->siteDir() . '/pages/dup-bulk-new'));
        $this->assertFalse(is_dir($this->siteDir() . '/pages/dup-twice'));
    }

    public function testFreeIdsAndRequestsWithoutIdsStillCreatePages(): void
    {
        $result = $this->createWith(array('items' => array(
            array('id' => 'dup-free-a', 'title' => 'A', 'contents' => '<p>a</p>'),
            array('title' => 'No id one', 'contents' => '<p>b</p>'),
            array('title' => 'No id two', 'contents' => '<p>c</p>'),
            // an entry marked delete is not created, so its id is not a clash
            array('id' => 'dup-free-a', 'title' => 'Dropped', 'delete' => true),
        )));
        $this->assertSame(200, $result['status']);
        $this->assertCount(1, $this->itemsNamed('dup-free-a'));
        $titles = array_map(function ($item) { return $item->title; }, array_values($this->persistedById()));
        $this->assertContains('No id one', $titles);
        $this->assertContains('No id two', $titles);
    }

    public function testCommitMessageNamesTheNewPage(): void
    {
        $result = $this->create(array('title' => 'Committed page', 'contents' => '<p>x</p>'));
        $this->assertSame(200, $result['status']);
        $this->assertContains(
            'Page added: Committed page (' . $result['data']->id . ')',
            $this->haxcms->loadedSite->gitCommits
        );
    }

    // =========================================================================
    // image files the content asks for (haxtheweb/issues#3439): the same
    // cases as haxcms-nodejs test/unit/page-image-cuts.test.cjs
    // =========================================================================

    const HERO = '<ddd-hero source="files/hero.jpg"></ddd-hero>';
    const IMG = '<simple-img src="files/hero.jpg"></simple-img>';

    private function writeHeroPhoto(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD is not available');
        }
        if (!is_dir($this->siteDir() . '/files')) {
            mkdir($this->siteDir() . '/files', 0777, true);
        }
        $img = imagecreatetruecolor(1600, 900);
        imagefill($img, 0, 0, imagecolorallocate($img, 0xcc, 0x33, 0x00));
        imagejpeg($img, $this->siteDir() . '/files/hero.jpg');
    }

    private function heroFull(): string
    {
        return ImageFraming::framingFullUrl('files/hero.jpg', 1920);
    }

    private function imgVariant(): string
    {
        return SimpleImgVariants::variantUrl(array('src' => 'files/hero.jpg'));
    }

    private function siteHas(string $location): bool
    {
        return file_exists($this->siteDir() . '/' . $location);
    }

    public function testContentsMakeTheHeroAndSimpleImgFiles(): void
    {
        $this->writeHeroPhoto();
        $this->assertFalse($this->siteHas($this->heroFull()));
        $result = $this->create(array('title' => 'Home', 'contents' => self::HERO . self::IMG));
        $this->assertSame(200, $result['status']);
        $this->assertTrue($this->siteHas($this->heroFull()), $this->heroFull());
        $this->assertTrue($this->siteHas($this->imgVariant()), $this->imgVariant());
    }

    public function testAnItemsBatchMakesTheFilesForEveryPage(): void
    {
        $this->writeHeroPhoto();
        $result = $this->createWith(array('items' => array(
            array('id' => 'cut-home', 'title' => 'Home', 'contents' => self::HERO),
            array('id' => 'cut-menu', 'title' => 'Menu', 'content' => self::IMG),
        )));
        $this->assertSame(200, $result['status']);
        $this->assertTrue($this->siteHas($this->heroFull()), $this->heroFull());
        $this->assertTrue($this->siteHas($this->imgVariant()), $this->imgVariant());
    }

    public function testAPhotoThatCantBeCutNeverFailsTheCreate(): void
    {
        if (!is_dir($this->siteDir() . '/files')) {
            mkdir($this->siteDir() . '/files', 0777, true);
        }
        file_put_contents($this->siteDir() . '/files/hero.jpg', 'not a jpeg');
        $result = $this->create(array('title' => 'Broken hero', 'contents' => self::HERO . self::IMG));
        $this->assertSame(200, $result['status']);
        $this->assertFalse($this->siteHas($this->heroFull()));
        $this->assertCount(1, $this->itemsNamed($result['data']->id));
    }

    public function testRebuildPageImagesCutsForPagesWrittenByHand(): void
    {
        $this->writeHeroPhoto();
        // content copied in by hand: no cuts were made for it
        file_put_contents($this->siteDir() . '/pages/item-a/index.html', self::HERO . self::IMG);
        $site = $this->haxcms->loadedSite;
        $first = $site->rebuildPageImages();
        $this->assertGreaterThanOrEqual(1, $first['pages']);
        $this->assertContains($this->heroFull(), $first['framings']);
        $this->assertContains($this->imgVariant(), $first['variants']);
        $this->assertTrue($this->siteHas($this->heroFull()));
        // a second run writes nothing new
        $second = $site->rebuildPageImages();
        $this->assertSame(array(), $second['framings']);
        $this->assertSame(array(), $second['variants']);
    }

    public function testRebuildPageImagesSkipsAPageOutsideTheSite(): void
    {
        $result = PageImageCuts::rebuild($this->siteDir(), array(
            (object) array('id' => 'evil', 'location' => '../outside/index.html'),
            'not an item',
        ));
        $this->assertSame(0, $result['pages']);
        $this->assertSame(array(), PageImageCuts::cut($this->siteDir(), '')['framings']);
    }
}

/**
 * OperationsTestHaxcms plus the outlineSchema seam itemFromParams needs and
 * the REAL generateMachineName (id sanitization is what is under test).
 */
class CreateNodeContentTestHaxcms extends OperationsTestHaxcms
{
    public $outlineSchema;
    private $real;

    public function __construct()
    {
        parent::__construct();
        $this->outlineSchema = new JSONOutlineSchema();
        $this->real = (new ReflectionClass('HAXCMS'))->newInstanceWithoutConstructor();
    }

    public function generateMachineName($name)
    {
        return $this->real->generateMachineName($name);
    }
}

/** HAXCMSSite double: no git or feed rebuilds; real manifest + file writes. */
class CreateNodeContentTestSite extends HAXCMSSite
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
        return true;
    }

    // haxtheweb/issues#3559 S62
    public function testDuplicateKeepsTheTagsUnlessTheRequestSendsItsOwn(): void
    {
        $site = json_decode(file_get_contents($this->siteDir() . '/site.json'));
        foreach ($site->items as $item) {
            if ($item->id === 'item-a') {
                if (!isset($item->metadata) || !is_object($item->metadata)) {
                    $item->metadata = new stdClass();
                }
                $item->metadata->tags = array('one', 'two');
            }
        }
        file_put_contents($this->siteDir() . '/site.json', json_encode($site));
        $result = $this->create(array('title' => 'Copy of A', 'duplicate' => 'item-a'));
        $this->assertSame(200, $result['status']);
        $stored = json_decode(file_get_contents($this->siteDir() . '/site.json'));
        foreach ($stored->items as $item) {
            if ($item->id === $result['data']->id) {
                $this->assertSame(array('one', 'two'), (array) $item->metadata->tags);
                return;
            }
        }
        $this->fail('the copy is in site.json');
    }

    // haxtheweb/issues#3559 S61
    public function testBulkPagesAreStoredAtTheirDepthWhateverIndentWasSent(): void
    {
        $this->createWith(array('items' => array(
            array('id' => 'deep-1', 'title' => 'Deep 1', 'parent' => 'item-a', 'indent' => 0, 'contents' => '<p>1</p>'),
            array('id' => 'deep-2', 'title' => 'Deep 2', 'parent' => 'deep-1', 'indent' => 1, 'contents' => '<p>2</p>'),
        )));
        $depth = array();
        foreach (json_decode(file_get_contents($this->siteDir() . '/site.json'))->items as $item) {
            $depth[$item->id] = $item->indent;
        }
        $this->assertSame($depth['item-a'] + 1, $depth['deep-1']);
        $this->assertSame($depth['item-a'] + 2, $depth['deep-2']);
    }
}
