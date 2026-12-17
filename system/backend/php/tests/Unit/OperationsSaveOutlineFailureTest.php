<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/OperationsTestHaxcms.php';

/**
 * saveOutline failures (haxtheweb/issues#3114). Mirrors haxcms-nodejs
 * test/unit/save-outline-failure-parity.test.cjs.
 *
 * The same request leaves the same site on the NodeJS and PHP backends,
 * including when it fails part-way through:
 *   - a crash or rejection in the content or delete phase leaves the whole
 *     new structure saved, new pages included (written once, as a
 *     checkpoint, after the structure pass), so no new page's folder is left
 *     on disk without its outline entry
 *   - a crash during the structure pass leaves the pages before it saved
 * and siblings that share an order keep the order the request sent them in.
 */
class OperationsSaveOutlineFailureTest extends TestCase
{
    private $ops;
    private $savedHaxcms;
    private $savedServerSoftware;
    private $tmpRoot;
    private $fixtureDirName;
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
        $boilerplateDir = HAXCMS_ROOT . '/system/boilerplate/page/default';
        if (!is_dir($boilerplateDir)) {
            mkdir($boilerplateDir, 0777, true);
        }
        if (!file_exists($boilerplateDir . '/index.html')) {
            file_put_contents($boilerplateDir . '/index.html', '<p>Default page content</p>');
        }
        $this->fixtureDirName = 'fixtures_outline_fail_' . uniqid();
        $this->tmpRoot = HAXCMS_ROOT . '/' . $this->fixtureDirName;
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

    /** pages A, B, C at the top level and A1, A2 under A, on disk */
    private function buildSite(): FailureTestSite
    {
        $this->rrmdir($this->tmpRoot);
        $siteDir = $this->tmpRoot . '/' . $this->siteName;
        $pages = array(
            array('a', 'A', null, 0, 0),
            array('a1', 'A1', 'a', 0, 1),
            array('a2', 'A2', 'a', 1, 1),
            array('b', 'B', null, 1, 0),
            array('c', 'C', null, 2, 0),
        );
        $items = array();
        foreach ($pages as $p) {
            mkdir($siteDir . '/pages/' . $p[0], 0777, true);
            file_put_contents($siteDir . '/pages/' . $p[0] . '/index.html', '<p>' . $p[1] . '</p>');
            $items[] = (object)array(
                'id' => $p[0],
                'indent' => $p[4],
                'location' => 'pages/' . $p[0] . '/index.html',
                'slug' => $p[0],
                'order' => $p[3],
                'parent' => $p[2],
                'title' => $p[1],
                'description' => '',
                'metadata' => (object)array('created' => 1000000, 'updated' => 1000000),
            );
        }
        file_put_contents($siteDir . '/site.json', json_encode((object)array(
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
                'platform' => (object)array('features' => (object)array()),
            ),
            'items' => $items,
        ), JSON_PRETTY_PRINT));
        $haxcms = new FailureTestHaxcms();
        $haxcms->configDirectory = $this->tmpRoot . '/_config';
        @mkdir($haxcms->configDirectory, 0777, true);
        $haxcms->validRequestToken = true;
        $haxcms->sitesDirectory = $this->fixtureDirName;
        $GLOBALS['HAXCMS'] = $haxcms;
        $site = new FailureTestSite();
        $site->load($this->tmpRoot, '/', $this->siteName);
        $haxcms->loadedSite = $site;
        $this->ops = new Operations();
        return $site;
    }

    /** every page renamed, C moved first, new page D after B with E under it */
    private function editRequest(): array
    {
        $sent = function ($id, $title, $parent, $order, $indent, $extra = array()) {
            return array_merge(array(
                'id' => $id,
                'title' => $title . ' edited',
                'parent' => $parent,
                'indent' => $indent,
                'order' => $order,
                'metadata' => array(),
            ), $extra);
        };
        return array(
            $sent('c', 'C', null, 0, 0),
            $sent('a', 'A', null, 1, 0),
            $sent('a1', 'A1', 'a', 0, 1),
            $sent('a2', 'A2', 'a', 1, 1, array('contents' => '<p>A2 new contents</p>')),
            $sent('b', 'B', null, 2, 0),
            array('id' => 'client-d', 'title' => 'D', 'parent' => null, 'indent' => 0, 'order' => 3,
                'metadata' => array(), 'contents' => '<p>D</p>', 'new' => true),
            array('id' => 'client-e', 'title' => 'E', 'parent' => 'client-d', 'indent' => 1, 'order' => 0,
                'metadata' => array(), 'contents' => '<p>E</p>', 'new' => true),
        );
    }

    private function runOutline(array $items)
    {
        $this->ops->params = array('site_token' => 'good', 'site' => array('name' => $this->siteName));
        $this->ops->rawParams = array('items' => $items);
        return $this->ops->saveOutline();
    }

    /** site.json on disk as "title<parent" in tree order */
    private function savedTree(): array
    {
        $items = json_decode(file_get_contents($this->tmpRoot . '/' . $this->siteName . '/site.json'))->items;
        $titles = array();
        foreach ($items as $i) {
            $titles[$i->id] = $i->title;
        }
        $out = array();
        $walk = function ($parent) use (&$walk, &$out, $items, $titles) {
            $kids = array();
            foreach ($items as $position => $i) {
                $p = empty($i->parent) ? null : $i->parent;
                if ($p === $parent) {
                    $kids[] = array($i, $position);
                }
            }
            usort($kids, function ($x, $y) {
                return ($x[0]->order <=> $y[0]->order) ?: ($x[1] <=> $y[1]);
            });
            foreach ($kids as $k) {
                $out[] = $k[0]->title . '<' . ($parent === null ? 'root' : $titles[$parent]);
                $walk($k[0]->id);
            }
        };
        $walk(null);
        return $out;
    }

    // what a failure after the structure pass leaves on master: every
    // existing page as sent; D and E are new pages after the last existing
    // page (B), so per-item saving had not written them yet
    private $edited = array(
        'C edited<root',
        'A edited<root',
        'A1 edited<A edited',
        'A2 edited<A edited',
        'B edited<root',
        'D<root',
        'E<D',
    );

    // withDuplicate() also sends a new page, "Copy", after the others
    private $editedWithCopy = array(
        'C edited<root',
        'A edited<root',
        'A1 edited<A edited',
        'A2 edited<A edited',
        'B edited<root',
        'D<root',
        'E<D',
        'Copy<root',
    );

    public function testSavedEditLandsAsSent(): void
    {
        $this->buildSite();
        $result = $this->runOutline($this->editRequest());
        $this->assertArrayNotHasKey('__failed', $result);
        $this->assertSame($this->edited, $this->savedTree());
    }

    public function testContentPhaseCrashKeepsTheNewStructure(): void
    {
        $site = $this->buildSite();
        $site->throwOnAlternate = 2;
        $thrown = null;
        try {
            $this->runOutline($this->editRequest());
        } catch (Throwable $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'the failure is reported');
        $this->assertSame($this->edited, $this->savedTree());
    }

    public function testContentPhaseRejectionKeepsTheNewStructure(): void
    {
        $this->buildSite();
        $items = $this->editRequest();
        $items[4]['contents'] = 'just text, no markup';
        $result = $this->runOutline($items);
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame($this->edited, $this->savedTree());
    }

    public function testDeleteCrashKeepsTheNewStructure(): void
    {
        $site = $this->buildSite();
        $site->throwOnDelete = true;
        $items = $this->editRequest();
        $items[4]['delete'] = true;
        $thrown = null;
        try {
            $this->runOutline($items);
        } catch (Throwable $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'the failure is reported');
        $this->assertSame($this->edited, $this->savedTree());
    }

    public function testStructureCrashLeavesThePagesBeforeItSaved(): void
    {
        $site = $this->buildSite();
        // E is the second new page: creating its folder fails
        $site->throwOnCopy = 2;
        $thrown = null;
        try {
            $this->runOutline($this->editRequest());
        } catch (Throwable $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'the failure is reported');
        $tree = $this->savedTree();
        $this->assertContains('B edited<root', $tree);
        $this->assertContains('A2 edited<A edited', $tree);
        $this->assertContains('C edited<root', $tree);
        foreach ($tree as $row) {
            $this->assertStringStartsNotWith('E<', $row);
        }
    }

    public function testTiedSiblingsKeepTheOrderTheyWereSentIn(): void
    {
        $this->buildSite();
        $result = $this->runOutline(array(
            array('id' => 'a', 'title' => 'A', 'parent' => null, 'indent' => 0, 'order' => 0, 'metadata' => array()),
            array('id' => 'a2', 'title' => 'A2', 'parent' => 'a', 'indent' => 1, 'order' => 0, 'metadata' => array()),
            array('id' => 'a1', 'title' => 'A1', 'parent' => 'a', 'indent' => 1, 'order' => 0, 'metadata' => array()),
            array('id' => 'c', 'title' => 'C', 'parent' => null, 'indent' => 0, 'order' => 1, 'metadata' => array()),
            array('id' => 'b', 'title' => 'B', 'parent' => null, 'indent' => 0, 'order' => 1, 'metadata' => array()),
        ));
        $this->assertArrayNotHasKey('__failed', $result);
        $this->assertSame(array('A<root', 'A2<A', 'A1<A', 'C<root', 'B<root'), $this->savedTree());
    }

    /** the edit plus a duplicate request as the last item */
    private function withDuplicate(string $duplicate): array
    {
        $items = $this->editRequest();
        $items[] = array('id' => 'client-copy', 'title' => 'Copy', 'parent' => null, 'indent' => 0, 'order' => 4,
            'metadata' => array(), 'duplicate' => $duplicate, 'new' => true);
        return $items;
    }

    /** a page whose index.html cannot be written: a directory sits in its place */
    private function makeUnwritable(string $pageId): void
    {
        $file = $this->tmpRoot . '/' . $this->siteName . '/pages/' . $pageId . '/index.html';
        unlink($file);
        mkdir($file);
    }

    public function testDuplicateOfMissingPageIsA400ThatKeepsTheNewStructure(): void
    {
        $this->buildSite();
        $result = $this->runOutline($this->withDuplicate('missing'));
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('invalid duplicate source', $result['__failed']['message']);
        $this->assertSame($this->editedWithCopy, $this->savedTree());
    }

    public function testDuplicateOfPageWithoutHtmlIsA400ThatKeepsTheNewStructure(): void
    {
        $this->buildSite();
        file_put_contents($this->tmpRoot . '/' . $this->siteName . '/pages/b/index.html', 'plain text, no markup');
        $result = $this->runOutline($this->withDuplicate('b'));
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('invalid duplicate content', $result['__failed']['message']);
        $this->assertSame($this->editedWithCopy, $this->savedTree());
    }

    // PHP checks that a page's index.html is an existing file before it
    // writes contents or a duplicate there ("invalid write target"); that
    // early return leaves the same structure as the others
    public function testUnwritableContentsTargetIsA400ThatKeepsTheNewStructure(): void
    {
        $this->buildSite();
        // A2 is sent with new contents, part-way through the request
        $this->makeUnwritable('a2');
        $result = $this->runOutline($this->editRequest());
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('invalid write target', $result['__failed']['message']);
        $this->assertSame($this->edited, $this->savedTree());
    }

    public function testUnwritableDuplicateTargetIsA400ThatKeepsTheNewStructure(): void
    {
        $this->buildSite();
        // C, the first page sent, is a duplicate of B into a location that
        // cannot be written
        $items = $this->editRequest();
        $items[0]['duplicate'] = 'b';
        $this->makeUnwritable('c');
        $result = $this->runOutline($items);
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('invalid write target', $result['__failed']['message']);
        $this->assertSame($this->edited, $this->savedTree());
    }

    // a page file that is not a plain file inside the site: both backends
    // give the same answer for the same site on disk (haxcms-nodejs
    // save-outline-failure-parity.test.cjs mirrors these). A page file may
    // not be a symlink, and its real path must be inside the site
    private function pageFile(string $pageId): string
    {
        return $this->tmpRoot . '/' . $this->siteName . '/pages/' . $pageId . '/index.html';
    }

    public function testSymlinkedPageFileIsA400AndWhatItPointsAtIsUntouched(): void
    {
        $this->buildSite();
        unlink($this->pageFile('a2'));
        symlink($this->pageFile('b'), $this->pageFile('a2'));
        $result = $this->runOutline($this->editRequest());
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('invalid write target', $result['__failed']['message']);
        $this->assertSame('<p>B</p>', file_get_contents($this->pageFile('b')));
        $this->assertSame($this->edited, $this->savedTree());
    }

    public function testPageFolderLinkedOutOfTheSiteIsA400AndTheOutsideFileIsUntouched(): void
    {
        $this->buildSite();
        $outside = $this->tmpRoot . '/outside';
        mkdir($outside, 0777, true);
        file_put_contents($outside . '/index.html', '<p>outside</p>');
        $this->rrmdir(dirname($this->pageFile('a2')));
        symlink($outside, dirname($this->pageFile('a2')));
        $result = $this->runOutline($this->editRequest());
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('invalid write target', $result['__failed']['message']);
        $this->assertSame('<p>outside</p>', file_get_contents($outside . '/index.html'));
        $this->assertSame($this->edited, $this->savedTree());
    }

    public function testPageFolderLinkedToAnotherPagesFolderStillSaves(): void
    {
        $this->buildSite();
        $this->rrmdir(dirname($this->pageFile('a2')));
        symlink(dirname($this->pageFile('b')), dirname($this->pageFile('a2')));
        $result = $this->runOutline($this->editRequest());
        $this->assertArrayNotHasKey('__failed', $result);
        $this->assertSame($this->edited, $this->savedTree());
    }

    public function testDuplicateOfPageWhoseFileIsAFolderIsA400(): void
    {
        $this->buildSite();
        $items = $this->withDuplicate('b');
        // the copy goes first, so the duplicate is read before B is checked
        array_unshift($items, array_pop($items));
        $this->makeUnwritable('b');
        $result = $this->runOutline($items);
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('invalid duplicate content', $result['__failed']['message']);
        $this->assertSame($this->editedWithCopy, $this->savedTree());
    }

    public function testFailedSiteJsonWriteIsNotRetried(): void
    {
        $site = $this->buildSite();
        $siteJson = $this->tmpRoot . '/' . $this->siteName . '/site.json';
        $before = file_get_contents($siteJson);
        $failing = new FailingSaveManifest();
        foreach (get_object_vars($site->manifest) as $k => $v) {
            $failing->$k = $v;
        }
        $site->manifest = $failing;
        $thrown = null;
        try {
            $this->runOutline($this->editRequest());
        } catch (Throwable $e) {
            $thrown = $e;
        }
        $this->assertNotNull($thrown, 'the failure is reported');
        // per-item saving failed on its first write and wrote nothing else
        $this->assertSame(1, FailingSaveManifest::$saves, 'the failed write is not retried');
        $this->assertSame($before, file_get_contents($siteJson));
    }

    // a save never changes where an existing page's file is. A page the save sends whose stored location the
    // outline cannot write (not a path under pages/ or content/) is a 400 before anything is written: carrying on
    // gave the page a new location with no file, so site.json stopped pointing at its content (haxcms-nodejs
    // save-outline-failure-parity.test.cjs mirrors these)
    private function moveStoredLocation(FailureTestSite $site, string $pageId, string $location): string
    {
        $siteDir = $this->tmpRoot . '/' . $this->siteName;
        $to = $siteDir . '/' . $location;
        @mkdir(dirname($to), 0777, true);
        rename($this->pageFile($pageId), $to);
        $json = json_decode(file_get_contents($siteDir . '/site.json'));
        foreach ($json->items as $item) {
            if ($item->id === $pageId) {
                $item->location = $location;
            }
        }
        file_put_contents($siteDir . '/site.json', json_encode($json, JSON_PRETTY_PRINT));
        $site->load($this->tmpRoot, '/', $this->siteName);
        return $to;
    }

    private function siteJson(): string
    {
        return file_get_contents($this->tmpRoot . '/' . $this->siteName . '/site.json');
    }

    private function storedLocation(string $pageId): string
    {
        foreach (json_decode($this->siteJson())->items as $item) {
            if ($item->id === $pageId) {
                return $item->location;
            }
        }
        return '';
    }

    public static function unwritableStoredLocations(): array
    {
        return array(array('docs/a2/index.html'), array('a2.html'), array('pages/../a2.html'));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unwritableStoredLocations')]
    public function testSentPageWithAStoredLocationTheOutlineCannotWriteIsA400AndNothingChanges(string $stored): void
    {
        $site = $this->buildSite();
        $file = $this->moveStoredLocation($site, 'a2', $stored);
        $before = $this->siteJson();
        $folders = scandir($this->tmpRoot . '/' . $this->siteName . '/pages');
        $result = $this->runOutline($this->editRequest());
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('invalid page location', $result['__failed']['message']);
        $this->assertSame($before, $this->siteJson());
        $this->assertSame($folders, scandir($this->tmpRoot . '/' . $this->siteName . '/pages'));
        $this->assertSame('<p>A2</p>', file_get_contents($file));
    }

    public function testDeletingAPageWithAStoredLocationTheOutlineCannotWriteIsTheSame400(): void
    {
        $site = $this->buildSite();
        $file = $this->moveStoredLocation($site, 'a2', 'docs/a2/index.html');
        $before = $this->siteJson();
        $result = $this->runOutline(array(array('id' => 'a2', 'delete' => true)));
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('invalid page location', $result['__failed']['message']);
        $this->assertSame($before, $this->siteJson());
        $this->assertFileExists($file);
    }

    public function testPageTheSaveDoesNotSendKeepsItsStoredLocation(): void
    {
        $site = $this->buildSite();
        $file = $this->moveStoredLocation($site, 'a2', 'docs/a2/index.html');
        $result = $this->runOutline(array(
            array('id' => 'b', 'title' => 'B edited', 'parent' => null, 'indent' => 0, 'order' => 1, 'metadata' => array()),
        ));
        $this->assertArrayNotHasKey('__failed', $result);
        $this->assertSame('docs/a2/index.html', $this->storedLocation('a2'));
        $this->assertContains('B edited<root', $this->savedTree());
        $this->assertFileExists($file);
    }

    public function testPageStoredFlatUnderPagesStillSavesAndKeepsItsLocation(): void
    {
        $site = $this->buildSite();
        $file = $this->moveStoredLocation($site, 'a2', 'pages/a2.html');
        $result = $this->runOutline($this->editRequest());
        $this->assertArrayNotHasKey('__failed', $result);
        $this->assertSame($this->edited, $this->savedTree());
        $this->assertSame('pages/a2.html', $this->storedLocation('a2'));
        $this->assertSame('<p>A2 new contents</p>', file_get_contents($file));
    }

    public function testAnOrderThatIsNotANumberIsSavedAsZero(): void
    {
        $this->buildSite();
        foreach (array('abc', array(), str_repeat('9', 400)) as $order) {
            $result = $this->runOutline(array(
                array('id' => 'c', 'title' => 'C', 'parent' => null, 'indent' => 0, 'order' => $order, 'metadata' => array()),
            ));
            $this->assertArrayNotHasKey('__failed', $result);
            // read as 0, so C ties with A (order 0) and the tie goes by
            // position in site.json, A first: numbered 0..n-1 that makes C
            // 1 (haxtheweb/issues#3542 D12). Never null, never text.
            foreach (json_decode($this->siteJson())->items as $item) {
                if ($item->id === 'c') {
                    $this->assertSame(1, $item->order);
                }
            }
        }
    }
}

class FailureTestHaxcms extends OperationsTestHaxcms
{
    public $outlineSchema;

    public function __construct()
    {
        parent::__construct();
        $this->outlineSchema = new JSONOutlineSchema();
    }

    public function generateMachineName($name)
    {
        $name = preg_replace('/[^a-zA-Z0-9_-]+/', '-', (string) $name);
        $name = strtolower(trim($name, '-_'));
        return $name === '' ? 'default' : $name;
    }
}

/** HAXCMSSite double with failure hooks; git and feed rebuilds stubbed */
class FailureTestSite extends HAXCMSSite
{
    public $throwOnAlternate = 0;
    public $throwOnDelete = false;
    public $throwOnCopy = 0;
    private $alternateWrites = 0;
    private $copies = 0;

    public function gitCommit($msg = 'Committed changes')
    {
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
        $this->alternateWrites++;
        if ($this->throwOnAlternate && $this->alternateWrites === $this->throwOnAlternate) {
            throw new Exception('disk failure');
        }
        return true;
    }

    public function deleteNode($page, $rebuild = true)
    {
        if ($this->throwOnDelete) {
            throw new Exception('disk failure');
        }
        return parent::deleteNode($page, $rebuild);
    }

    public function recurseCopy($src, $dst, $skip = array())
    {
        $this->copies++;
        if ($this->throwOnCopy && $this->copies === $this->throwOnCopy) {
            throw new Exception('disk failure');
        }
        return parent::recurseCopy($src, $dst, $skip);
    }
}

/** manifest whose site.json write always fails */
class FailingSaveManifest extends JSONOutlineSchema
{
    public static $saves = 0;

    public function save($reorder = true)
    {
        self::$saves++;
        throw new Exception('disk failure');
    }
}
