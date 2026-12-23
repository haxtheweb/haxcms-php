<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestDox;
require_once __DIR__ . '/OperationsTestHaxcms.php';

/**
 * haxtheweb/issues#3542 A4: a <page-break> with no item-id in saved content
 * never writes over the page being saved. The page keeps the content after
 * its own page-break, its title and its tags; each other id-less page-break
 * is a new page right after it ("content with several page breaks saves as
 * separate pages; title kept on a title-less page break"). Parity mirror of
 * haxcms-nodejs test/unit/save-node-page-break-split.test.cjs.
 */
class OperationsSaveNodePageBreakSplitTest extends TestCase
{
    private $haxcms;
    private $ops;
    private $savedHaxcms;
    private $savedServerSoftware;
    private $tmpRoot;
    private $fixtureDirName;
    private $siteName = 'pb-split-site';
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
        $this->fixtureDirName = 'fixtures_pb_split_' . uniqid();
        $this->tmpRoot = HAXCMS_ROOT . '/' . $this->fixtureDirName;
        $this->haxcms = new PageBreakSplitTestHaxcms();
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

    private function siteDir(): string
    {
        return $this->tmpRoot . '/' . $this->siteName;
    }

    private function reloadSite(): PageBreakSplitTestSite
    {
        $site = new PageBreakSplitTestSite();
        $site->load($this->tmpRoot, '/', $this->siteName);
        $this->haxcms->loadedSite = $site;
        return $site;
    }

    private function readSite()
    {
        return json_decode(file_get_contents($this->siteDir() . '/site.json'));
    }

    private function item(string $id)
    {
        foreach ($this->readSite()->items as $item) {
            if ($item->id === $this->ids[$id]) {
                return $item;
            }
        }
        return null;
    }

    private function content(string $id): string
    {
        return file_get_contents($this->siteDir() . '/' . $this->item($id)->location);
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

    /** a parent page and, under it, "Rerun page" (tagged "kept") and a sibling */
    private function build(bool $addPage = true): void
    {
        mkdir($this->siteDir() . '/pages', 0777, true);
        $features = $addPage ? new stdClass() : (object) array('addPage' => false);
        $manifest = (object) array(
            'id' => 'site-uuid',
            'title' => 'Split Site',
            'author' => '',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => (object) array(
                'site' => (object) array(
                    'name' => $this->siteName,
                    'settings' => (object) array('pathauto' => true),
                ),
                'platform' => (object) array('features' => $features),
            ),
            'items' => array(),
        );
        file_put_contents($this->siteDir() . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
        $result = $this->callOp('saveOutline', array(), array('items' => array(
            array('id' => 'p', 'title' => 'Parent', 'parent' => null, 'indent' => 0, 'order' => 0, 'metadata' => array(), 'new' => true),
            array('id' => 'a', 'title' => 'Rerun page', 'parent' => 'p', 'indent' => 1, 'order' => 0, 'metadata' => array('tags' => 'kept'), 'contents' => '<p>Original words</p>', 'new' => true),
            array('id' => 'b', 'title' => 'Sibling', 'parent' => 'p', 'indent' => 1, 'order' => 1, 'metadata' => array(), 'new' => true),
        )));
        $this->assertArrayHasKey('idMap', $result);
        foreach ((array) $result['idMap'] as $client => $server) {
            $this->ids[(string) $client] = $server;
        }
    }

    private function save(string $body)
    {
        return $this->callOp('saveNode', array('node' => array('id' => $this->ids['a'], 'body' => $body)));
    }

    /** pages that were not made by build() */
    private function added(): array
    {
        $out = array();
        foreach ($this->readSite()->items as $item) {
            if (!in_array($item->id, $this->ids, true)) {
                $out[] = $item;
            }
        }
        return $out;
    }

    private function fileOf($item): string
    {
        return file_get_contents($this->siteDir() . '/' . $item->location);
    }

    #[TestDox('page-break: an appended id-less page-break makes a new page and leaves the page as it was')]
    public function testAppendedPageBreakMakesANewPage(): void
    {
        $this->build();
        $before = $this->item('a');
        $result = $this->save(
            '<page-break item-id="' . $this->ids['a'] . '" title="Rerun page" tags="kept" published="published"></page-break>' .
            '<p>Edited words</p>' .
            '<page-break title="Split off" tags="other" published="published"></page-break>' .
            '<p>Second part</p>'
        );
        $this->assertSame(200, $result['status'], json_encode($result));
        $this->assertSame($this->ids['a'], $result['data']->id);
        $page = $this->item('a');
        $this->assertSame('Rerun page', $page->title);
        $this->assertSame($before->slug, $page->slug);
        $this->assertSame(array('kept'), (array) $page->metadata->tags);
        $html = $this->fileOf($page);
        $this->assertStringContainsString('Edited words', $html);
        $this->assertStringNotContainsString('Second part', $html);
        $added = $this->added();
        $this->assertCount(1, $added);
        $this->assertSame('Split off', $added[0]->title);
        $this->assertSame($this->ids['p'], $added[0]->parent);
        $this->assertSame(array('other'), (array) $added[0]->metadata->tags);
        $this->assertGreaterThan(intval($page->order), intval($added[0]->order));
        $this->assertStringContainsString('Second part', $this->fileOf($added[0]));
        $this->assertStringNotContainsString('Edited words', $this->fileOf($added[0]));
    }

    #[TestDox('page-break: a split page goes before the pages that followed, and no order is shared')]
    public function testASplitPageMovesLaterPagesDown(): void
    {
        // haxtheweb/issues#3559 S31
        $this->build();
        $this->save('<page-break item-id="' . $this->ids['a'] . '" title="Rerun page" published="published"></page-break><p>1</p><page-break title="Split off" published="published"></page-break><p>2</p>');
        $orders = array();
        foreach ($this->readSite()->items as $item) {
            if ($item->parent === $this->ids['p']) {
                $orders[$item->title] = $item->order;
            }
        }
        asort($orders);
        $this->assertSame(array('Rerun page' => 0, 'Split off' => 1, 'Sibling' => 2), $orders);
    }

    #[TestDox('tags: a tag with an ampersand is stored as typed, save after save')]
    public function testATagWithAnAmpersandDoesNotGrow(): void
    {
        // haxtheweb/issues#3559 S55
        $this->build();
        for ($i = 0; $i < 3; $i++) {
            $tags = htmlspecialchars(implode(',', (array) ($i === 0 ? 'Quality & taste' : $this->item('a')->metadata->tags)));
            $this->save('<page-break item-id="' . $this->ids['a'] . '" title="Rerun page" tags="' . $tags . '" published="published"></page-break><p>1</p>');
            $this->assertSame(array('Quality & taste'), (array) $this->item('a')->metadata->tags);
        }
    }

    #[TestDox('page-break: a title-less split page gets the default title, the page keeps its own')]
    public function testTitleLessSplitPages(): void
    {
        $this->build();
        $result = $this->save(
            '<page-break></page-break><p>First part</p>' .
            '<page-break></page-break><p>Second part</p>' .
            '<page-break></page-break><p>Third part</p>'
        );
        $this->assertSame(200, $result['status'], json_encode($result));
        $page = $this->item('a');
        $this->assertSame('Rerun page', $page->title);
        $this->assertStringContainsString('First part', $this->fileOf($page));
        $this->assertStringNotContainsString('Second part', $this->fileOf($page));
        $this->assertStringNotContainsString('Third part', $this->fileOf($page));
        $added = $this->added();
        $this->assertCount(2, $added);
        $texts = '';
        foreach ($added as $item) {
            $this->assertSame('New page', $item->title);
            $texts .= $this->fileOf($item);
        }
        $this->assertStringContainsString('Second part', $texts);
        $this->assertStringContainsString('Third part', $texts);
    }

    #[TestDox('page-break: with adding pages turned off, a split is refused and nothing is written')]
    public function testSplitRefusedWhenPagesCannotBeAdded(): void
    {
        $this->build(false);
        $ids = array_map(function ($i) { return $i->id; }, $this->readSite()->items);
        $result = $this->save(
            '<page-break item-id="' . $this->ids['a'] . '"></page-break><p>Edited words</p>' .
            '<page-break></page-break><p>Second part</p>'
        );
        $this->assertSame(403, $result["__failed"]["status"] ?? null, json_encode($result));
        $this->assertSame($ids, array_map(function ($i) { return $i->id; }, $this->readSite()->items));
        $this->assertStringContainsString('Original words', $this->fileOf($this->item('a')));
    }
}

class PageBreakSplitTestHaxcms extends OperationsTestHaxcms
{
    public $outlineSchema;

    public function __construct()
    {
        parent::__construct();
        $this->outlineSchema = new JSONOutlineSchema();
    }

    /** the real parser: these tests are about how the sections are saved */
    public function pageBreakParser($body)
    {
        $real = (new ReflectionClass('HAXCMS'))->newInstanceWithoutConstructor();
        return $real->pageBreakParser($body);
    }
}

/** HAXCMSSite double: records git commits; skips feed and managed-file rebuilds. */
class PageBreakSplitTestSite extends HAXCMSSite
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
