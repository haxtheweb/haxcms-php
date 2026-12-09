<?php
/**
 * A plugin's page saves and deletes keep the rules of core's own page saves (lib/plugins/HAXCMSPluginHost.php): the
 * file is the page's location inside this site's pages/ folder, the content is sanitized, and a delete removes only
 * that page's own files. Mirrors haxcms-nodejs test/unit/plugin-host-page-guards.test.cjs; the same cases, the same
 * ids.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/plugins/HAXCMSPluginHost.php';

class PluginHostPageGuardsTest extends TestCase
{
    private $tmp = [];

    protected function setUp(): void
    {
        if (!is_file(HAXCMSPluginEngine::defaultSpecDir() . '/schema/plugin.schema.json')) {
            $this->markTestSkipped('plugin spec not found (set HAXCMS_PLUGIN_SPEC_DIR)');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->tmp as $dir) {
            $this->removeTree($dir);
        }
        $this->tmp = [];
    }

    private function removeTree($dir)
    {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $name) {
            $this->removeTree("$dir/$name");
        }
        @rmdir($dir);
    }

    private function page($id, $location)
    {
        return ['id' => $id, 'title' => $id, 'slug' => $id, 'description' => '', 'location' => $location, 'order' => 0, 'indent' => 0,
            'parent' => null, 'metadata' => new stdClass()];
    }

    private function setupSite(array $items)
    {
        $root = HAXCMSPluginEngine::tempDir('plugin-host-pages-');
        $this->tmp[] = $root;
        $dir = "$root/_sites/one";
        mkdir("$dir/pages", 0775, true);
        mkdir("$root/_sites/other/pages", 0775, true);
        $keep = "$root/_sites/other/pages/keep.html";
        file_put_contents($keep, '<p>keep</p>');
        foreach ($items as $item) {
            if (strpos($item['location'], '..') === false) {
                $full = "$dir/" . $item['location'];
                if (!is_dir(dirname($full))) {
                    mkdir(dirname($full), 0775, true);
                }
                file_put_contents($full, '<p>' . $item['id'] . '</p>');
            }
        }
        file_put_contents("$dir/site.json", json_encode([
            'id' => '0d2f5a52-8a0b-4cb7-9d1e-7d1d7f0c2a11', 'title' => 'One', 'author' => '', 'description' => '',
            'license' => 'by-sa', 'metadata' => ['site' => ['name' => 'one']], 'items' => $items,
        ]));
        $m = new JSONOutlineSchema();
        $m->load("$dir/site.json");
        $host = new HAXCMSPluginHost(['manifest' => $m, 'siteDirectory' => $dir, 'root' => $root, 'now' => 0]);
        return ['host' => $host, 'dir' => $dir, 'keep' => $keep, 'manifest' => $m];
    }

    public function testPHG01APageSaveWritesSanitizedContent(): void
    {
        $s = $this->setupSite([$this->page('a', 'pages/a/index.html')]);
        $s['host']->saveEntity('page', ['id' => 'a', 'title' => 'a',
            'content' => '<p onclick="x()">ok</p><script>alert(1)</script>']);
        $this->assertSame('<p>ok</p>', file_get_contents($s['dir'] . '/pages/a/index.html'));
    }

    public function testPHG02APageWhoseLocationLeavesTheSiteIsNotWritten(): void
    {
        $s = $this->setupSite([$this->page('out', '../other/pages/keep.html')]);
        try {
            $s['host']->saveEntity('page', ['id' => 'out', 'title' => 'out', 'content' => '<p>x</p>']);
            $this->fail('the save was not refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not a page file inside this site', $e->getMessage());
        }
        $this->assertSame('<p>keep</p>', file_get_contents($s['keep']));
    }

    public function testPHG03APageWhoseLocationIsOutsidePagesIsNotWritten(): void
    {
        $s = $this->setupSite([$this->page('root', 'index.html')]);
        try {
            $s['host']->saveEntity('page', ['id' => 'root', 'title' => 'root', 'content' => '<p>x</p>']);
            $this->fail('the save was not refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('not a page file inside this site', $e->getMessage());
        }
        $this->assertSame('<p>root</p>', file_get_contents($s['dir'] . '/index.html'));
    }

    public function testPHG04ANewPageIsWrittenUnderPages(): void
    {
        $s = $this->setupSite([]);
        $s['host']->saveEntity('page', ['id' => 'new-123456', 'title' => 'Brand New', 'content' => '<p>new</p>']);
        $item = $s['manifest']->getItemById('new-123456');
        $this->assertSame('pages/brand-new-123456/index.html', $item->location);
        $this->assertSame('<p>new</p>', file_get_contents($s['dir'] . '/' . $item->location));
    }

    public function testPHG05DeletingAPageStoredFlatUnderPagesRemovesOnlyItsFile(): void
    {
        $s = $this->setupSite([$this->page('flat', 'pages/flat.html'), $this->page('b', 'pages/b/index.html')]);
        $this->assertSame(['deleted' => true], $s['host']->deleteEntity('page', 'flat'));
        $this->assertFileDoesNotExist($s['dir'] . '/pages/flat.html');
        $this->assertFileExists($s['dir'] . '/pages/b/index.html');
    }

    public function testPHG06DeletingAPageThatSharesItsFolderKeepsTheOtherPage(): void
    {
        $s = $this->setupSite([$this->page('one', 'pages/shared/one.html'), $this->page('two', 'pages/shared/two.html')]);
        $s['host']->deleteEntity('page', 'one');
        $this->assertFileDoesNotExist($s['dir'] . '/pages/shared/one.html');
        $this->assertFileExists($s['dir'] . '/pages/shared/two.html');
    }

    public function testPHG07DeletingAPageWithAFolderOfItsOwnRemovesTheFolder(): void
    {
        $s = $this->setupSite([$this->page('a', 'pages/a/index.html'), $this->page('b', 'pages/b/index.html')]);
        $s['host']->deleteEntity('page', 'a');
        $this->assertDirectoryDoesNotExist($s['dir'] . '/pages/a');
        $this->assertDirectoryExists($s['dir'] . '/pages/b');
    }

    public function testPHG08DeletingAPageWhoseLocationLeavesTheSiteRemovesNoFile(): void
    {
        $s = $this->setupSite([$this->page('out', '../other/pages/keep.html')]);
        $this->assertSame(['deleted' => true], $s['host']->deleteEntity('page', 'out'));
        $this->assertSame('<p>keep</p>', file_get_contents($s['keep']));
        $this->assertCount(0, $s['manifest']->items);
    }
}
