<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
require_once __DIR__ . '/OperationsTestHaxcms.php';

/**
 * Characterization tests for HAXCMSSite public mutation + read methods.
 *
 * A real temp-site fixture (site.json + pages/<id>/index.html) is built under
 * sys_get_temp_dir(), loaded via HAXCMSSite::load(), and exercised through the
 * public seam. The git/twig collaborators (gitCommit, rebuildManagedFiles,
 * updateAlternateFormats) are stubbed via a HAXCMSSite test subclass so the
 * REAL manifest mutation + JSONOutlineSchema::save run against the temp
 * fixture without a git binary or twig template tree. HAXCMS_ROOT is defined
 * once (process-global) pointing at the real repo root so the boilerplate page
 * templates that addPage/newSite recurseCopy from are present.
 *
 * Expected values are derived from independent sources: CC license URLs (the
 * public Creative Commons spec), the generateMachineName contract (computed
 * with a standalone php -r that does NOT import HAXCMS), and relational
 * properties (round-trip persistence, collision suffixing, containment
 * rejection, determinism).
 */
class HAXCMSSiteMutationsTest extends TestCase
{
    private $haxcms;
    private $site;
    private $savedHaxcms;
    private $savedRequestUri;
    private $savedHttpHost;
    private $tmpRoot;
    private $siteName = 'testsite';

    protected function setUp(): void
    {
        // HAXCMS_ROOT is defined once in tests/phpunit-bootstrap.php at a TEMP
        // root (with the real system/boilerplate symlinked in) so newSite/addPage
        // recurseCopy finds the boilerplate WITHOUT ever pointing HAXCMS_ROOT at
        // the real repo root (which previously let a symlink-following rrmdir
        // delete the real build/dist/node_modules dirs).
        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        $this->savedRequestUri = $_SERVER['REQUEST_URI'] ?? null;
        $this->savedHttpHost = $_SERVER['HTTP_HOST'] ?? null;
        $this->tmpRoot = sys_get_temp_dir() . '/haxcms_site_mut_' . uniqid();
        $this->buildSiteFixture($this->siteName);
        // Install the mock as $GLOBALS['HAXCMS'] BEFORE loading the site,
        // because HAXCMSSite::load() calls $GLOBALS['HAXCMS']->cleanTitle().
        $this->haxcms = new HAXCMSSiteTestHaxcms();
        $GLOBALS['HAXCMS'] = $this->haxcms;
        $this->site = new HAXCMSSiteTestSite();
        $this->site->load($this->tmpRoot, '/', $this->siteName);
    }

    protected function tearDown(): void
    {
        if (isset($this->savedHaxcms)) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
            $this->savedHaxcms = null;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        if ($this->savedRequestUri !== null) {
            $_SERVER['REQUEST_URI'] = $this->savedRequestUri;
        } else {
            unset($_SERVER['REQUEST_URI']);
        }
        if ($this->savedHttpHost !== null) {
            $_SERVER['HTTP_HOST'] = $this->savedHttpHost;
        } else {
            unset($_SERVER['HTTP_HOST']);
        }
        $this->rrmdir($this->tmpRoot);
    }

    private function rrmdir($dir): void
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

    private function siteDir(): string
    {
        return $this->tmpRoot . '/' . $this->siteName;
    }

    private function siteJsonPath(): string
    {
        return $this->siteDir() . '/site.json';
    }

    private function buildSiteFixture($name): void
    {
        $dir = $this->tmpRoot . '/' . $name;
        mkdir($dir . '/pages', 0777, true);
        $items = array(
            array(
                'id' => 'item-page-1', 'title' => 'Home Page', 'slug' => 'home',
                'location' => 'pages/item-page-1/index.html', 'order' => 0,
                'parent' => null, 'indent' => 0, 'description' => 'Welcome home',
                'metadata' => (object) array('created' => 1000, 'updated' => 2000),
            ),
            array(
                'id' => 'item-page-2', 'title' => 'About Us', 'slug' => 'about',
                'location' => 'pages/item-page-2/index.html', 'order' => 1,
                'parent' => null, 'indent' => 0, 'description' => 'About this site',
                'metadata' => (object) array('created' => 3000, 'updated' => 4000),
            ),
            array(
                'id' => 'item-page-3', 'title' => 'Contact', 'slug' => 'contact',
                'location' => 'pages/item-page-3/index.html', 'order' => 2,
                'parent' => 'item-page-1', 'indent' => 1, 'description' => 'Get in touch',
                'metadata' => (object) array('created' => 5000, 'updated' => 6000),
            ),
        );
        $manifest = (object) array(
            'id' => 'site-uuid-1234',
            'title' => 'My Test Site',
            'author' => 'Tester',
            'description' => 'A test site description',
            'license' => 'by-sa',
            'metadata' => (object) array('site' => (object) array('name' => $name)),
            'items' => array(),
        );
        foreach ($items as $it) {
            $manifest->items[] = (object) $it;
            $pageDir = $dir . '/pages/' . $it['id'];
            mkdir($pageDir, 0777, true);
            file_put_contents($pageDir . '/index.html', '<p>Content for ' . $it['title'] . '</p>');
        }
        file_put_contents($dir . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
    }

    private function readBackManifest(): stdClass
    {
        return json_decode(file_get_contents($this->siteJsonPath()));
    }

    // ---- getLicenseData ----

    public function testGetLicenseDataReturnsAllLicensesForNonSelectType(): void
    {
        // Contract: $type != 'select' returns the full list keyed by short
        // code with name/link/image. 'by-sa' is not 'select' so it returns
        // the full list. The CC BY-SA 4.0 URL is the independent source of
        // truth (public Creative Commons spec).
        $data = $this->site->getLicenseData('by-sa');
        $this->assertArrayHasKey('by-sa', $data);
        $this->assertSame('Creative Commons: Attribution-ShareAlike', $data['by-sa']['name']);
        $this->assertSame('https://creativecommons.org/licenses/by-sa/4.0/', $data['by-sa']['link']);
        $this->assertSame('https://i.creativecommons.org/l/by-sa/4.0/88x31.png', $data['by-sa']['image']);
    }

    public function testGetLicenseDataAllReturnsSameFullList(): void
    {
        $all = $this->site->getLicenseData('all');
        $this->assertCount(20, $all);
        $this->assertArrayHasKey('by', $all);
        $this->assertArrayHasKey('by-sa', $all);
        $this->assertArrayHasKey('by-nd', $all);
        $this->assertArrayHasKey('by-nc', $all);
        $this->assertArrayHasKey('by-nc-sa', $all);
        $this->assertArrayHasKey('by-nc-nd', $all);
        $this->assertArrayHasKey('cc0', $all);
        $this->assertArrayHasKey('unlicense', $all);
    }

    public function testGetLicenseDataSelectReturnsNameOnlyMap(): void
    {
        // Contract: $type == 'select' returns [code => name] (no link/image).
        $select = $this->site->getLicenseData('select');
        $this->assertSame('Creative Commons: Attribution-ShareAlike', $select['by-sa']);
        $this->assertArrayNotHasKey('link', $select);
    }

    public function testGetLicenseDataByLicenseLinkIsIndependent(): void
    {
        // Independent source of truth: CC Attribution 4.0 canonical URL.
        $data = $this->site->getLicenseData('all');
        $this->assertSame('https://creativecommons.org/licenses/by/4.0/', $data['by']['link']);
    }

    // ---- loadNode ----

    public function testLoadNodeFindsItemById(): void
    {
        $item = $this->site->loadNode('item-page-2');
        $this->assertNotFalse($item);
        $this->assertSame('item-page-2', $item->id);
        $this->assertSame('About Us', $item->title);
    }

    public function testLoadNodeReturnsFalseForUnknownId(): void
    {
        $this->assertFalse($this->site->loadNode('does-not-exist'));
    }

    public function testLoadNodeReturnsFalseForEmptyId(): void
    {
        $this->assertFalse($this->site->loadNode(''));
    }

    // ---- loadNodeByLocation ----

    public function testLoadNodeByLocationFindsBySlug(): void
    {
        // loadNodeByLocation('about') normalizes to pages/about/index.html
        // for the location match, but also matches item->slug == 'about'.
        $item = $this->site->loadNodeByLocation('about');
        $this->assertNotFalse($item);
        $this->assertSame('item-page-2', $item->id);
    }

    public function testLoadNodeByLocationReturnsBlankItemForUnknownPath(): void
    {
        $item = $this->site->loadNodeByLocation('no-such-page');
        $this->assertInstanceOf(JSONOutlineSchemaItem::class, $item);
        $this->assertTrue($this->site->lastPathLookupMiss);
        $this->assertFalse($this->site->isInternalRouteRequest());
        // the front end's own routes (haxcms-site-store.js internalRoutes); any other x/ address is missing
        foreach (array('x/displays/search', 'x/displays/tags', '/x/print/') as $route) {
            $this->site->loadNodeByLocation($route);
            $this->assertTrue($this->site->isInternalRouteRequest(), $route);
        }
        $this->site->loadNodeByLocation('x/nope');
        $this->assertFalse($this->site->isInternalRouteRequest());
    }

    public function testLoadNodeByLocationNullReturnsFirstItemForRootRequest(): void
    {
        // With REQUEST_URI = '/', the relative path is empty, so the root
        // fallback returns the first manifest item.
        $_SERVER['REQUEST_URI'] = '/';
        $item = $this->site->loadNodeByLocation(null);
        $this->assertSame('item-page-1', $item->id);
        $this->assertFalse($this->site->lastPathLookupMiss);
    }

    // ---- getUniqueSlugName ----

    public function testGetUniqueSlugNameNoCollisionReturnsAsIs(): void
    {
        $this->assertSame('fresh-slug', $this->site->getUniqueSlugName('fresh-slug'));
    }

    public function testGetUniqueSlugNameCollisionAppendsSuffix1(): void
    {
        // 'home' collides with item-page-1's slug -> 'home-1'.
        $this->assertSame('home-1', $this->site->getUniqueSlugName('home'));
    }

    public function testGetUniqueSlugNameDoubleCollisionAppendsSuffix2(): void
    {
        // Add a second item with slug 'home-1' so 'home' must skip to '-2'.
        $extra = new JSONOutlineSchemaItem();
        $extra->id = 'item-extra';
        $extra->slug = 'home-1';
        $extra->location = 'pages/item-extra/index.html';
        $this->site->manifest->items[] = $extra;
        $this->assertSame('home-2', $this->site->getUniqueSlugName('home'));
    }

    public function testGetUniqueSlugNameReturnsOwnedSlugWhenPageMatches(): void
    {
        // When the supplied page already owns the colliding slug, it is
        // returned unchanged (no suffix).
        $page1 = $this->site->loadNode('item-page-1');
        $this->assertSame('home', $this->site->getUniqueSlugName('home', $page1));
    }

    // ---- recurseCopy ----

    public function testRecurseCopyCopiesDirTree(): void
    {
        $src = $this->tmpRoot . '/src';
        $dst = $this->tmpRoot . '/dst';
        mkdir($src . '/sub', 0777, true);
        file_put_contents($src . '/index.html', '<p>root</p>');
        file_put_contents($src . '/sub/nested.txt', 'nested');
        $this->site->recurseCopy($src, $dst);
        $this->assertFileExists($dst . '/index.html');
        $this->assertSame('<p>root</p>', file_get_contents($dst . '/index.html'));
        $this->assertFileExists($dst . '/sub/nested.txt');
        $this->assertSame('nested', file_get_contents($dst . '/sub/nested.txt'));
    }

    public function testRecurseCopyRejectsTraversalInDestination(): void
    {
        // Security (SEC-PATH): a '..' segment in $dst must be rejected before any
        // directory is created, preventing escape from the site tree.
        $src = $this->tmpRoot . '/src2';
        mkdir($src, 0777, true);
        file_put_contents($src . '/index.html', 'x');
        $dst = $this->tmpRoot . '/../escape_attempt';
        $result = $this->site->recurseCopy($src, $dst);
        $this->assertFalse($result);
        $this->assertFileDoesNotExist(dirname($this->tmpRoot) . '/escape_attempt/index.html');
    }

    public function testRecurseCopyRejectsNullByteInDestination(): void
    {
        $src = $this->tmpRoot . '/src3';
        mkdir($src, 0777, true);
        file_put_contents($src . '/index.html', 'x');
        $result = $this->site->recurseCopy($src, "bad\0path");
        $this->assertFalse($result);
    }

    // ---- validatePageLocation ----

    public function testValidatePageLocationAcceptsExistingPage(): void
    {
        $this->assertTrue($this->site->validatePageLocation('pages/item-page-1/index.html'));
    }

    public function testValidatePageLocationRejectsNonExistent(): void
    {
        $this->assertFalse($this->site->validatePageLocation('pages/no-such/index.html'));
    }

    public function testValidatePageLocationRejectsTraversal(): void
    {
        $this->assertFalse($this->site->validatePageLocation('../etc/passwd'));
    }

    public function testValidatePageLocationRejectsNullByte(): void
    {
        $this->assertFalse($this->site->validatePageLocation("pages/x\0/index.html"));
    }

    public function testValidatePageLocationRejectsEmpty(): void
    {
        $this->assertFalse($this->site->validatePageLocation(''));
    }

    // ---- save ----

    public function testSavePersistsManifestToSiteJson(): void
    {
        // Independent source of truth: read site.json back from disk.
        $this->site->manifest->title = 'Persisted Title';
        $this->site->save();
        $persisted = $this->readBackManifest();
        $this->assertSame('Persisted Title', $persisted->title);
    }

    // ---- addPage ----

    public function testAddPageCreatesItemAndPageDir(): void
    {
        $countBefore = count($this->site->manifest->items);
        $page = $this->site->addPage(null, 'New Page', 'init', 'new-page');
        $this->assertSame('New Page', $page->title);
        $this->assertSame('new-page', $page->slug);
        $this->assertSame('pages/' . $page->id . '/index.html', $page->location);
        // manifest gained the item
        $this->assertSame($countBefore + 1, count($this->site->manifest->items));
        // page dir was created on disk from the boilerplate template
        $this->assertFileExists($this->siteDir() . '/' . $page->location);
        // loadNode finds it by id
        $this->assertNotFalse($this->site->loadNode($page->id));
    }

    public function testAddPageSlugCollisionGetsUniqueSuffix(): void
    {
        // 'home' already exists as item-page-1's slug -> new page gets 'home-1'.
        $page = $this->site->addPage(null, 'Another Home', 'init', 'home');
        $this->assertSame('home-1', $page->slug);
    }

    public function testAddPageWithExplicitIdSanitizesTraversal(): void
    {
        // generateMachineName strips '..' and slashes, so a crafted id cannot
        // escape the pages dir. Expected 'x' computed independently.
        $page = $this->site->addPage(null, 'Trav', 'init', 'trav', '../../../../x');
        $this->assertSame('x', $page->id);
        $this->assertSame('pages/x/index.html', $page->location);
        $this->assertFileExists($this->siteDir() . '/pages/x/index.html');
    }

    public function testAddPageKeepsImportedTimes(): void
    {
        $before = time();
        $imported = $this->site->addPage(null, 'Old letter', 'init', 'old-letter', null, 0, '<p>x</p>', 1,
            array('created' => 1700000000, 'updated' => 1710000000));
        $this->assertSame(1700000000, $imported->metadata->created);
        $this->assertSame(1710000000, $imported->metadata->updated);
        $fresh = $this->site->addPage(null, 'New letter', 'init', 'new-letter');
        $this->assertGreaterThanOrEqual($before, $fresh->metadata->created);
        $this->assertSame($fresh->metadata->created, $fresh->metadata->updated);
    }

    // ---- bulk addPage (haxtheweb/issues#3248) ----

    public function testBulkAddPageWritesSiteJsonOnceAtFinish(): void
    {
        $before = file_get_contents($this->siteJsonPath());
        $rebuildsBefore = $this->site->alternateFormatRebuilds;
        $bulk = new stdClass();
        $bulk->createdFolders = array();
        $a = $this->site->addPage(null, 'Bulk A', 'html', 'bulk-a', 'bulk-a', 0, '<p>A</p>', 10, null, $bulk);
        $b = $this->site->addPage('bulk-a', 'Bulk B', 'html', 'bulk-b', 'bulk-b', 1, '<p>B</p>', 0, null, $bulk);
        // nothing written or rebuilt per page
        $this->assertSame($before, file_get_contents($this->siteJsonPath()));
        $this->assertSame($rebuildsBefore, $this->site->alternateFormatRebuilds);
        $this->assertCount(2, $bulk->createdFolders);
        $this->assertFileExists($this->siteDir() . '/' . $b->location);
        $this->site->finishBulkAddPages($bulk);
        $stored = json_decode(file_get_contents($this->siteJsonPath()), true);
        $ids = array_map(function ($i) { return $i['id']; }, $stored['items']);
        $this->assertContains('bulk-a', $ids);
        $this->assertContains('bulk-b', $ids);
        $this->assertSame($rebuildsBefore + 1, $this->site->alternateFormatRebuilds);
    }

    public function testBulkFinishFailureRemovesCreatedFoldersAndKeepsSiteJson(): void
    {
        $before = file_get_contents($this->siteJsonPath());
        $bulk = new stdClass();
        $bulk->createdFolders = array();
        $a = $this->site->addPage(null, 'Bulk A', 'html', 'bulk-a', 'bulk-a', 0, '<p>A</p>', 10, null, $bulk);
        $this->assertDirectoryExists($this->siteDir() . '/pages/bulk-a');
        // the one site.json write fails
        $file = $this->site->manifest->file;
        $this->site->manifest->file = $this->tmpRoot . '/missing-dir/site.json';
        try {
            $this->site->finishBulkAddPages($bulk);
            $this->fail('finishBulkAddPages should throw when site.json cannot be written');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('unable to write', $e->getMessage());
        } finally {
            $this->site->manifest->file = $file;
        }
        $this->assertDirectoryDoesNotExist($this->siteDir() . '/pages/bulk-a');
        $this->assertSame($before, file_get_contents($this->siteJsonPath()));
    }

    public function testSingleAddPageStillWritesSiteJsonAndRebuilds(): void
    {
        $rebuildsBefore = $this->site->alternateFormatRebuilds;
        $page = $this->site->addPage(null, 'Single', 'init', 'single');
        $stored = json_decode(file_get_contents($this->siteJsonPath()), true);
        $ids = array_map(function ($i) { return $i['id']; }, $stored['items']);
        $this->assertContains($page->id, $ids);
        $this->assertSame($rebuildsBefore + 1, $this->site->alternateFormatRebuilds);
    }

    // ---- updateNode ----

    public function testUpdateNodeReplacesItemAndPersists(): void
    {
        $item = $this->site->loadNode('item-page-2');
        $item->title = 'About Us Updated';
        $result = $this->site->updateNode($item);
        $this->assertSame($item, $result);
        // manifest reflects the new title
        $this->assertSame('About Us Updated', $this->site->loadNode('item-page-2')->title);
        // independent source of truth: read site.json back
        $persisted = $this->readBackManifest();
        $found = false;
        foreach ($persisted->items as $p) {
            if ($p->id === 'item-page-2') {
                $this->assertSame('About Us Updated', $p->title);
                $found = true;
            }
        }
        $this->assertTrue($found);
    }

    public function testUpdateNodeReturnsFalseForUnknownId(): void
    {
        $ghost = new JSONOutlineSchemaItem();
        $ghost->id = 'nonexistent';
        $this->assertFalse($this->site->updateNode($ghost));
    }

    // ---- deleteNode ----

    public function testDeleteNodeRemovesItemAndPersists(): void
    {
        $item = $this->site->loadNode('item-page-3');
        $this->assertNotFalse($item);
        $countBefore = count($this->site->manifest->items);
        $result = $this->site->deleteNode($item);
        $this->assertTrue($result);
        // manifest no longer has it
        $this->assertFalse($this->site->loadNode('item-page-3'));
        $this->assertSame($countBefore - 1, count($this->site->manifest->items));
        // independent source of truth: read site.json back
        $persisted = $this->readBackManifest();
        foreach ($persisted->items as $p) {
            $this->assertNotSame('item-page-3', $p->id);
        }
    }

    public function testDeleteNodeReturnsFalseForUnknownId(): void
    {
        $ghost = new JSONOutlineSchemaItem();
        $ghost->id = 'nonexistent';
        $this->assertFalse($this->site->deleteNode($ghost));
    }

    // ---- renamePageLocation ----

    public function testRenamePageLocationMovesPageDir(): void
    {
        $oldDir = $this->siteDir() . '/pages/old-dir';
        mkdir($oldDir, 0777, true);
        file_put_contents($oldDir . '/index.html', '<p>moved content</p>');
        $this->site->renamePageLocation('pages/old-dir/index.html', 'pages/new-dir/index.html');
        // new location has the mirrored content
        $this->assertFileExists($this->siteDir() . '/pages/new-dir/index.html');
        $this->assertSame('<p>moved content</p>', file_get_contents($this->siteDir() . '/pages/new-dir/index.html'));
        // old index.html was removed
        $this->assertFileDoesNotExist($oldDir . '/index.html');
    }

    public function testRenamePageLocationRejectsTraversalInNewPath(): void
    {
        // Security (SEC-PATH): '..' in new path is a no-op (returns void).
        $oldDir = $this->siteDir() . '/pages/trav-dir';
        mkdir($oldDir, 0777, true);
        file_put_contents($oldDir . '/index.html', '<p>safe</p>');
        $this->site->renamePageLocation('pages/trav-dir/index.html', '../outside/index.html');
        $this->assertFileDoesNotExist(dirname($this->siteDir()) . '/outside/index.html');
        // original is untouched
        $this->assertFileExists($oldDir . '/index.html');
    }

    public function testRenamePageLocationRejectsNullByte(): void
    {
        $oldDir = $this->siteDir() . '/pages/null-dir';
        mkdir($oldDir, 0777, true);
        file_put_contents($oldDir . '/index.html', '<p>safe</p>');
        $this->site->renamePageLocation("pages/null-dir/index\0.html", 'pages/dest/index.html');
        $this->assertFileDoesNotExist($this->siteDir() . '/pages/dest/index.html');
    }

    // ---- itemFromParams ----

    public function testItemFromParamsBuildsItemWithCleanId(): void
    {
        $params = array(
            'node' => array('title' => 'My Page', 'id' => 'my-custom-id'),
            'indent' => 1,
            'order' => 5,
            'parent' => 'item-page-1',
            'description' => 'A new page',
        );
        $item = $this->site->itemFromParams($params);
        $this->assertSame('my-custom-id', $item->id);
        $this->assertSame('pages/my-custom-id/index.html', $item->location);
        $this->assertSame('My Page', $item->title);
        $this->assertSame(1, $item->indent);
        $this->assertSame(5, $item->order);
        $this->assertSame('item-page-1', $item->parent);
        $this->assertSame('A new page', $item->description);
        // slug derived from title via cleanTitle + getUniqueSlugName with
        // pathAuto=true: parent's slug is prepended, so 'My Page' under
        // item-page-1 (slug 'home') becomes 'home/my-page'.
        $this->assertSame('home/my-page', $item->slug);
        $this->assertTrue(isset($item->metadata->created));
        $this->assertTrue(is_numeric($item->metadata->created));
    }

    public function testItemFromParamsSanitizesTraversalId(): void
    {
        // generateMachineName('../../../../x') = 'x' (computed independently).
        $params = array(
            'node' => array('title' => 'Trav', 'id' => '../../../../x'),
        );
        $item = $this->site->itemFromParams($params);
        $this->assertSame('x', $item->id);
        $this->assertSame('pages/x/index.html', $item->location);
    }

    public function testItemFromParamsUsesLocationForSlugWhenProvided(): void
    {
        $params = array(
            'node' => array('title' => 'Some Title', 'location' => 'custom-path'),
        );
        $item = $this->site->itemFromParams($params);
        // slug derived from node.location, not title
        $this->assertSame('custom-path', $item->slug);
    }

    public function testItemFromParamsNullParentWhenNotSet(): void
    {
        $params = array('node' => array('title' => 'Orphan'));
        $item = $this->site->itemFromParams($params);
        $this->assertNull($item->parent);
    }

    // Security (SEC-SANITIZE): the single-page create path stores plain text
    // titles, like addPage / saveOutline / saveNode (haxtheweb/issues#3251)

    public static function markupTitleProvider(): array
    {
        return array(
            'tags' => array('<img src=x onerror=alert(1)><b>Hello</b>', 'Hello'),
            'encoded tags' => array('&lt;img src=x onerror=alert(1)&gt;Hi', 'Hi'),
            'script' => array('<script>alert(1)</script>Safe', 'alert(1)Safe'),
            'newlines' => array("Line\nOne\nTwo", 'LineOneTwo'),
            'plain' => array('Plain & simple', 'Plain & simple'),
        );
    }

    #[DataProvider('markupTitleProvider')]
    public function testItemFromParamsStoresTitleAsPlainText(string $raw, string $expected): void
    {
        $item = $this->site->itemFromParams(array('node' => array('title' => $raw)));
        $this->assertSame($expected, $item->title);
        $this->assertStringNotContainsString('<', $item->title);
    }

    public function testItemFromParamsSlugComesFromThePlainTitle(): void
    {
        $item = $this->site->itemFromParams(
            array('node' => array('title' => '<b>Bold</b> <i>Move</i>'))
        );
        $this->assertSame('Bold Move', $item->title);
        $this->assertSame('bold-move', $item->slug);
    }

    public function testItemFromParamsMarkupOnlyTitleFallsBackToDefault(): void
    {
        foreach (array('<img src=x onerror=alert(1)>', '', null) as $raw) {
            $item = $this->site->itemFromParams(array('node' => array('title' => $raw)));
            $this->assertSame('New page', $item->title);
        }
    }

    public function testItemFromParamsTrimsTheTitle(): void
    {
        $item = $this->site->itemFromParams(array('node' => array('title' => "  Padded <b>title</b> ")));
        $this->assertSame('Padded title', $item->title);
    }

    public function testAddPageTrimsTheTitle(): void
    {
        // the same characters as JavaScript trim(), so U+00A0 goes too
        $page = $this->site->addPage(null, "  Padded title\u{00A0} ", 'init', 'padded-title');
        $this->assertSame('Padded title', $page->title);
    }

    public function testAddPageMarkupOnlyTitleFallsBackToDefault(): void
    {
        // same default as itemFromParams and haxcms-nodejs addPage
        $page = $this->site->addPage(null, '<img src=x onerror=alert(1)>', 'init', 'markup-only');
        $this->assertSame('New page', $page->title);
    }

    public function testItemFromParamsAcceptsArrayMetadataFromAJsonBody(): void
    {
        // createNode passes json_decode($body, true) params, so metadata is an
        // associative ARRAY; it must merge into the item's stdClass metadata
        // (previously a fatal "attempt to assign property on array").
        $params = array(
            'node' => array('title' => 'With Metadata'),
            'metadata' => array(
                'published' => false,
                'hideInMenu' => true,
                'tags' => 'alpha,beta',
            ),
        );
        $item = $this->site->itemFromParams($params);
        $this->assertInstanceOf(stdClass::class, $item->metadata);
        $this->assertFalse($item->metadata->published);
        $this->assertTrue($item->metadata->hideInMenu);
        $this->assertSame('alpha,beta', $item->metadata->tags);
        $this->assertTrue(is_numeric($item->metadata->created));
        $this->assertTrue(is_numeric($item->metadata->updated));
    }

    public function testItemFromParamsDropsForbiddenMetadataKeys(): void
    {
        // same SEC-SANITIZE rules as addPage(): prototype-pollution style keys
        // are never copied from the request
        $params = array(
            'node' => array('title' => 'Sanitised'),
            'metadata' => array('__proto__' => array('x' => 1), 'published' => true),
        );
        $item = $this->site->itemFromParams($params);
        $this->assertFalse(property_exists($item->metadata, '__proto__'));
        $this->assertTrue($item->metadata->published);
    }

    // ---- getLLMSTxt ----

    public function testGetLLMSTxtProducesNonEmptyStringWithTitle(): void
    {
        $txt = $this->site->getLLMSTxt();
        $this->assertIsString($txt);
        $this->assertNotSame('', $txt);
        // first line is '# ' + safe title
        $this->assertStringStartsWith('# My Test Site', $txt);
    }

    public function testGetLLMSTxtTellsAgentsWhenTheOwnerReservesAllRights(): void
    {
        $this->site->manifest->license = 'by-sa';
        $this->assertStringNotContainsString('Rights notice', $this->site->getLLMSTxt(''));
        $this->site->manifest->license = 'all-rights-reserved';
        $this->assertStringContainsString('Rights notice', $this->site->getLLMSTxt(''));
    }

    public function testGetLLMSTxtLinksThePrawSkillCatalogAfterTheSiteSkills(): void
    {
        $txt = $this->site->getLLMSTxt('https://unit.example');
        $this->assertStringContainsString('[HAX skill catalog](https://raw.githubusercontent.com/haxtheweb/praw/stable/skills/index.json)', $txt);
        $this->assertGreaterThan(
            strpos($txt, '.well-known/agent-skills/index.json'),
            strpos($txt, '[HAX skill catalog]')
        );
    }

    public function testGetLLMSTxtStaticHostCopyListsNoApiRoutes(): void
    {
        // the live copy links the export route; the static-host copy (what
        // haxcms-nodejs renderStaticPages publishes) lists only files
        $live = $this->site->getLLMSTxt('https://unit.example');
        $this->assertStringContainsString('https://unit.example/x/api/v1/site/export/html', $live);
        $static = $this->site->getLLMSTxt('https://unit.example', array('staticHost' => true));
        $this->assertStringNotContainsString('x/api', $static);
        $this->assertStringContainsString('(https://unit.example/llms-full.txt)', $static);
        $this->assertSame(
            str_replace("- [Whole site as HTML](https://unit.example/x/api/v1/site/export/html): Every page in one HTML document.\n", '', $live),
            $static
        );
        // only a real true turns it on
        $this->assertSame($live, $this->site->getLLMSTxt('https://unit.example', array('staticHost' => 'yes')));
    }

    public function testGetLLMSTxtIncludesDescriptionAndPagesSections(): void
    {
        $txt = $this->site->getLLMSTxt('');
        $this->assertStringContainsString('> A test site description', $txt);
        $this->assertStringContainsString('## Pages', $txt);
        $this->assertStringContainsString('## Core resources', $txt);
        // each page with a location gets a markdown link line
        $this->assertStringContainsString('- [Home Page]', $txt);
        $this->assertStringContainsString('- [About Us]', $txt);
    }

    public function testGetLLMSTxtResourceUrlsUseRootBaseWhenDomainEmpty(): void
    {
        // With domain='', getLLMSBaseURL returns '/', so resource URLs are
        // root-relative: /site.json, /pages/<id>/index.md.
        $txt = $this->site->getLLMSTxt('');
        $this->assertStringContainsString('(/site.json)', $txt);
        $this->assertStringContainsString('(/pages/item-page-1/index.md)', $txt);
    }

    public function testGetLLMSTxtSkipsUnpublishedHiddenAndThemeRegionPages(): void
    {
        $this->site->manifest->items[0]->metadata->published = false;
        $this->site->manifest->items[1]->metadata->hideInMenu = true;
        $this->site->manifest->metadata->theme = (object) array(
            'regions' => (object) array('footerPrimary' => array('item-page-3')),
        );
        $txt = $this->site->getLLMSTxt('');
        $this->assertStringNotContainsString('- [Home Page]', $txt);
        $this->assertStringNotContainsString('- [About Us]', $txt);
        $this->assertStringNotContainsString('- [Contact]', $txt);
        $this->assertStringContainsString('No page markdown files are currently available', $txt);
    }

    public function testGetLLMSTxtKeepsDescriptionsThatEndASentence(): void
    {
        $this->site->manifest->items[1]->description = 'All about this site.';
        $txt = $this->site->getLLMSTxt('');
        $this->assertStringContainsString('- [About Us](/pages/item-page-2/index.md): All about this site.', $txt);
    }

    public function testGetLLMSTxtRebuildsCutOffDescriptionFromSidecarMarkdown(): void
    {
        $this->site->manifest->items[1]->description = 'Web content authoring solutions are a mix of trade offs, training and fragmented experiences for people putting their voi';
        file_put_contents(
            $this->siteDir() . '/pages/item-page-2/index.md',
            "## Why\n\nWeb content authoring solutions are a mix of **trade offs** and [fragmented](https://example.com) experiences. HAX changes the game. A third sentence.\n"
        );
        $txt = $this->site->getLLMSTxt('');
        $this->assertStringContainsString(
            '- [About Us](/pages/item-page-2/index.md): Web content authoring solutions are a mix of trade offs and fragmented experiences.',
            $txt
        );
        $this->assertStringNotContainsString('their voi', $txt);
    }

    public function testGetLLMSTxtFallsBackToPageHtmlForSummary(): void
    {
        // fixture description 'Welcome home' has no sentence ending and no sidecar exists
        $txt = $this->site->getLLMSTxt('');
        $this->assertStringContainsString('- [Home Page](/pages/item-page-1/index.md): Content for Home Page', $txt);
    }

    public function testLLMSWordBoundaryTrimAddsEllipsis(): void
    {
        $out = $this->site->getLLMSWordBoundaryTrim(str_repeat('word ', 80), 40);
        $this->assertLessThanOrEqual(41, mb_strlen($out));
        $this->assertStringEndsWith('word…', $out);
    }

    // ---- getSiteMetadata (haxtheweb/issues#3104) ----

    public function testSiteMetadataUsesLicenseLinkAndOmitsAuthorEmail(): void
    {
        $this->site->manifest->metadata->author = (object) array(
            'name' => 'Pat Author',
            'email' => 'pat@example.edu',
        );
        $this->site->manifest->metadata->site->domain = 'https://example.org/course';
        $page = $this->site->manifest->items[1];
        $html = $this->site->getSiteMetadata($page, 'https://example.org/course/about');
        $this->assertStringContainsString('<link rel="license" href="https://creativecommons.org/licenses/by-sa/4.0/"', $html);
        $this->assertStringNotContainsString('cc:license', $html);
        $this->assertStringNotContainsString('pat@example.edu', $html);
        $this->assertStringContainsString('property="og:site_name"', $html);
        $this->assertSame(1, preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $m));
        $graph = json_decode($m[1], true)['@graph'];
        $byType = array();
        foreach ($graph as $node) {
            $byType[$node['@type']] = $node;
        }
        $this->assertSame('https://creativecommons.org/licenses/by-sa/4.0/', $byType['WebSite']['license']);
        $this->assertSame('https://creativecommons.org/licenses/by-sa/4.0/', $byType['WebPage']['license']);
        $this->assertSame('Pat Author', $byType['Person']['name']);
        $this->assertArrayNotHasKey('email', $byType['Person']);
    }

    // ---- describe.before (spec/06): a plugin says what the site sells ----

    /** The page's schema.org graph, from getSiteMetadata with the fx-describe plugin on (or off). */
    private function describedGraph($pageIndex, &$html = null)
    {
        $this->site->manifest->metadata->site->domain = 'https://example.org/course';
        $html = $this->site->getSiteMetadata($this->site->manifest->items[$pageIndex], 'https://example.org/course/about');
        $this->assertSame(1, preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $m));
        return json_decode($m[1], true)['@graph'];
    }

    private function withDescribePlugin(callable $run): void
    {
        include_once HAXCMS_ROOT . '/system/backend/php/lib/plugins/HAXCMSPluginSystem.php';
        $fixture = HAXCMSPluginSystem::specRoot() ? HAXCMSPluginSystem::specRoot() . '/conformance/fixtures/fx-describe' : null;
        if (!$fixture || !is_dir($fixture)) {
            $this->markTestSkipped('plugin spec with fx-describe not found (set HAXCMS_PLUGIN_SPEC_DIR)');
        }
        putenv('HAXCMS_PLUGIN_DIRS=' . $fixture);
        HAXCMSPluginSystem::reset();
        try {
            $run();
        } finally {
            putenv('HAXCMS_PLUGIN_DIRS');
            putenv('HAXCMS_PLUGINS');
            HAXCMSPluginSystem::reset();
        }
    }

    public function testSiteMetadataDescribeBeforeAddsWhatTheSiteSells(): void
    {
        $this->withDescribePlugin(function () {
            $graph = $this->describedGraph(1, $html);
            $types = array_column($graph, '@type');
            $this->assertContains('Service', $types);
            $this->assertContains('WebSite', $types);
            $service = $graph[array_search('Service', $types)];
            $this->assertSame('75', $service['offers']['price']);
            // the plugin's text cannot end the script tag
            $this->assertStringNotContainsString('</script><b>', $html);
            $this->assertStringContainsString('\u003c/script>', $html);
        });
    }

    public function testSiteMetadataDescribeBeforeResultThatIsNotAGraphIsRefused(): void
    {
        $this->withDescribePlugin(function () {
            $this->site->manifest->items[1]->id = 'bad';
            $types = array_column($this->describedGraph(1), '@type');
            $this->assertContains('WebSite', $types);
            $this->assertNotContains('Service', $types);
        });
    }

    public function testSiteMetadataDescribeWithPluginsOffIsCoresGraph(): void
    {
        $this->withDescribePlugin(function () {
            putenv('HAXCMS_PLUGINS=off');
            HAXCMSPluginSystem::reset();
            $this->assertNotContains('Service', array_column($this->describedGraph(1), '@type'));
        });
    }

    public function testSiteMetadataOmitsEmptySocialImageTags(): void
    {
        $page = $this->site->manifest->items[1];
        $html = $this->site->getSiteMetadata($page, '/');
        $this->assertStringNotContainsString('og:image" content=""', $html);
        $this->assertStringNotContainsString('property="og:image"', $html);
        $this->assertStringNotContainsString('property="twitter:image"', $html);
    }

    // ---- jsonFeedFormat ----

    public function testJsonFeedFormatReturnsStructureWithItems(): void
    {
        // Contract: jsonFeedFormat returns a JSON Feed 1.1 structure with the
        // site title and one item per manifest page. When the manifest has no
        // domain, getDomain() returns null and the method builds a
        // root-relative domain via str_replace + concatenation (no deprecation
        // after the (string) cast guard).
        $feed = $this->site->jsonFeedFormat();
        $this->assertIsArray($feed);
        $this->assertSame('https://jsonfeed.org/version/1.1', $feed['version']);
        $this->assertSame('My Test Site', $feed['title']);
        $this->assertArrayHasKey('items', $feed);
        $this->assertIsArray($feed['items']);
        $this->assertSame(3, count($feed['items']));
        $first = $feed['items'][0];
        $this->assertArrayHasKey('guid', $first);
        $this->assertArrayHasKey('url', $first);
        $this->assertArrayHasKey('title', $first);
        $this->assertArrayHasKey('summary', $first);
        $this->assertArrayHasKey('content_html', $first);
        $this->assertArrayHasKey('date_published', $first);
    }

    public function testJsonFeedFormatGuidStripsItemPrefixAndHyphens(): void
    {
        // guid = substr(str_replace('-','',str_replace('item-','',$id)),0,29)
        // For 'item-page-1' -> 'page1'. Independent derivation.
        $feed = $this->site->jsonFeedFormat();
        $this->assertSame('page1', $feed['items'][0]['guid']);
        $this->assertSame('page2', $feed['items'][1]['guid']);
    }

    public function testJsonFeedFormatContentHtmlReadsPageFile(): void
    {
        $feed = $this->site->jsonFeedFormat();
        $this->assertStringContainsString('Content for Home Page', $feed['items'][0]['content_html']);
    }

    public function testJsonFeedFormatRespectsLimit(): void
    {
        $feed = $this->site->jsonFeedFormat(2);
        $this->assertSame(2, count($feed['items']));
    }

    // ---- lunrSearchIndex ----

    public function testLunrSearchIndexReturnsDocumentsForAllItems(): void
    {
        $docs = $this->site->lunrSearchIndex($this->site->manifest->items);
        $this->assertIsArray($docs);
        $this->assertSame(3, count($docs));
        foreach ($docs as $doc) {
            $this->assertArrayHasKey('id', $doc);
            $this->assertArrayHasKey('title', $doc);
            $this->assertArrayHasKey('created', $doc);
            $this->assertArrayHasKey('location', $doc);
            $this->assertArrayHasKey('description', $doc);
            $this->assertArrayHasKey('text', $doc);
        }
    }

    public function testLunrSearchIndexMapsSlugAndCreatedFromMetadata(): void
    {
        $docs = $this->site->lunrSearchIndex($this->site->manifest->items);
        // first doc corresponds to first item (Home Page)
        $this->assertSame('Home Page', $docs[0]['title']);
        $this->assertSame('home', $docs[0]['location']);
        $this->assertSame(1000, $docs[0]['created']);
        $this->assertSame('Welcome home', $docs[0]['description']);
    }

    public function testLunrSearchIndexTextIsCleanedPageContent(): void
    {
        // Page content '<p>Content for Home Page</p>' is stripped, lowercased,
        // and words of one or two letters are removed.
        $docs = $this->site->lunrSearchIndex($this->site->manifest->items);
        $this->assertSame('content for home page', $docs[0]['text']);
    }

    public function testCleanSearchDataMatchesTheVectorsSharedWithNodejs(): void
    {
        $vectors = json_decode(file_get_contents(__DIR__ . '/../fixtures/search-index-vectors.json'), true);
        $this->assertGreaterThan(10, count($vectors['cases']));
        foreach ($vectors['cases'] as $vector) {
            $this->assertSame($vector['expected'], $this->site->cleanSearchData($vector['input']), $vector['name']);
        }
        // not text: nothing to index
        $this->assertSame('', $this->site->cleanSearchData(null));
        $this->assertSame('', $this->site->cleanSearchData(42));
        // bytes that are not UTF-8 separate words and never fail the index
        $this->assertSame('alpha bravo', $this->site->cleanSearchData("alpha\xC3\x28bravo"));
    }

    public function testStripAngleTagsMatchesTheNodejsHelper(): void
    {
        $this->assertSame('a b', HAXCMSSite::stripAngleTags('a<b>b', ' '));
        $this->assertSame('ab', HAXCMSSite::stripAngleTags('a<b>b'));
        $this->assertSame('a<>b', HAXCMSSite::stripAngleTags('a<>b'));
        $this->assertSame('a< b', HAXCMSSite::stripAngleTags('a< b'));
        $this->assertSame('ab', HAXCMSSite::stripAngleTags('a<<x>b'));
        $this->assertSame('plain', HAXCMSSite::stripAngleTags('plain'));
    }

    public function testLunrSearchIndexLeavesOutUnpublishedPagesAndMatchesNodejsShape(): void
    {
        $first = $this->site->manifest->items[0];
        $draft = clone $first;
        $draft->id = 'item-aaaa-bbbb-cccc-dddd-eeee-ffff-0000-1111';
        $draft->title = 'Draft page';
        $draft->slug = 'draft-page';
        $draft->metadata = clone $first->metadata;
        $draft->metadata->published = false;
        $noFile = clone $first;
        $noFile->id = 'item-aaaa-bbbb-cccc-dddd-eeee-ffff-0000-2222';
        $noFile->title = 'No file';
        $noFile->slug = 'no-file';
        $noFile->description = '<b>Bold</b> summary';
        $noFile->location = 'pages/does-not-exist/index.html';
        $noFile->metadata = new stdClass();
        $noFile->metadata->created = 1234;
        $docs = $this->site->lunrSearchIndex(array($first, $draft, $noFile));
        // the unpublished page is not in the public index at all
        $this->assertSame(2, count($docs));
        $this->assertStringNotContainsString('Draft page', json_encode($docs));
        $this->assertSame(array('id', 'title', 'created', 'location', 'description', 'text'), array_keys($docs[0]));
        // "item-" and every dash removed, 29 characters at most
        $this->assertSame('aaaabbbbccccddddeeeeffff00002', $docs[1]['id']);
        $this->assertSame(1234, $docs[1]['created']);
        $this->assertSame('no-file', $docs[1]['location']);
        $this->assertSame('Bold summary', $docs[1]['description']);
        // a page whose file cannot be read is still listed, found by its title
        $this->assertSame('', $docs[1]['text']);
    }

    // ---- sortItems ----

    public function testSortItemsCreatedDescSortsByMetadataCreatedDescending(): void
    {
        // Contract: sortItems('created', 'DESC') sorts by metadata.created
        // descending. Fixture created timestamps: 1000, 3000, 5000 ->
        // descending order is Contact (5000), About Us (3000), Home Page (1000).
        $sorted = $this->site->sortItems('created', 'DESC');
        $titles = array_map(function ($i) { return $i->title; }, $sorted);
        $this->assertSame(array('Contact', 'About Us', 'Home Page'), $titles);
    }

    public function testSortItemsCreatedAscSortsByMetadataCreatedAscending(): void
    {
        $sorted = $this->site->sortItems('created', 'ASC');
        $titles = array_map(function ($i) { return $i->title; }, $sorted);
        $this->assertSame(array('Home Page', 'About Us', 'Contact'), $titles);
    }

    public function testSortItemsTitleAscSortsByTitleAscending(): void
    {
        // Contract: sortItems('title', 'ASC') sorts items by the title key in
        // ascending order. Fixture titles: 'Home Page', 'About Us', 'Contact'.
        // Ascending alphabetical order is 'About Us', 'Contact', 'Home Page'.
        // Expected order is computed independently from the fixture titles, not
        // by calling sortItems to derive it (that would be tautological).
        $sorted = $this->site->sortItems('title', 'ASC');
        $titles = array_map(function ($i) { return $i->title; }, $sorted);
        $this->assertSame(array('About Us', 'Contact', 'Home Page'), $titles);
    }

    public function testSortItemsTitleDescSortsByTitleDescending(): void
    {
        // Contract: sortItems('title', 'DESC') sorts items by the title key in
        // descending order. Fixture titles: 'Home Page', 'About Us', 'Contact'.
        // Descending alphabetical order is 'Home Page', 'Contact', 'About Us'.
        // Expected order is computed independently from the fixture titles, not
        // by calling sortItems to derive it (that would be tautological).
        $sorted = $this->site->sortItems('title', 'DESC');
        $titles = array_map(function ($i) { return $i->title; }, $sorted);
        $this->assertSame(array('Home Page', 'Contact', 'About Us'), $titles);
    }

    public function testSortItemsDoesNotMutateManifest(): void
    {
        // sortItems copies the items array; the manifest order is unchanged.
        $before = array_map(function ($i) { return $i->id; }, $this->site->manifest->items);
        $this->site->sortItems('created', 'DESC');
        $after = array_map(function ($i) { return $i->id; }, $this->site->manifest->items);
        $this->assertSame($before, $after);
    }

    // ---- getPWAScopePath / getBaseTag / getPWABaseTagPath (vanity domain) ----

    /**
     * When no vanity domain is set the PWA scope is the internal multisite
     * basePath + site.name (the legacy behavior).
     */
    public function testGetPWAScopePathNoDomainReturnsInternalBasePath(): void
    {
        // Fixture has no domain set: basePath '/' + name 'testsite' => '/testsite/'.
        $this->assertSame('/testsite/', $this->site->getPWAScopePath());
    }

    /**
     * A non-empty vanity domain means the site is served from the domain
     * root, so the PWA scope / start_url must be '/'.
     */
    public function testGetPWAScopePathWithDomainReturnsRootSlash(): void
    {
        $this->site->manifest->metadata->site->domain = 'https://flourish.hhd.psu.edu/';
        $this->assertSame('/', $this->site->getPWAScopePath());
    }

    public function testGetPWAScopePathWithDomainNoTrailingSlashReturnsRootSlash(): void
    {
        $this->site->manifest->metadata->site->domain = 'https://haxtheweb.org';
        $this->assertSame('/', $this->site->getPWAScopePath());
    }

    public function testGetPWAScopePathEmptyDomainReturnsInternalBasePath(): void
    {
        $this->site->manifest->metadata->site->domain = '';
        $this->assertSame('/testsite/', $this->site->getPWAScopePath());
    }

    public function testGetPWAScopePathWhitespaceDomainReturnsInternalBasePath(): void
    {
        $this->site->manifest->metadata->site->domain = '   ';
        $this->assertSame('/testsite/', $this->site->getPWAScopePath());
    }

    public function testGetBaseTagNoDomainIsInternalPath(): void
    {
        $this->assertSame('<base href="/testsite/" />', $this->site->getBaseTag());
    }

    /**
     * getBaseTag/getPWABaseTagPath are request-time (dynamic) resolutions:
     * a configured vanity domain only resolves to '/' when the CURRENT
     * request's HTTP_HOST actually matches that domain. This mirrors real
     * production behavior where the same site can be reached either via
     * its vanity domain or via an internal/editing host (e.g. HAXiam
     * multisite path), and the <base> tag must remain correct in both
     * cases so the editing host stays reachable.
     */
    public function testGetBaseTagWithDomainAndMatchingHostIsRoot(): void
    {
        $this->site->manifest->metadata->site->domain = 'https://flourish.hhd.psu.edu/';
        $_SERVER['HTTP_HOST'] = 'flourish.hhd.psu.edu';
        $this->assertSame('<base href="/" />', $this->site->getBaseTag());
    }

    public function testGetBaseTagWithDomainButMismatchedHostIsInternalPath(): void
    {
        // Site has a vanity domain configured but is being accessed via a
        // different (internal/editing) host: must fall back to the
        // internal basePath, not '/'.
        $this->site->manifest->metadata->site->domain = 'https://flourish.hhd.psu.edu/';
        $_SERVER['HTTP_HOST'] = 'editing.internal.example.edu';
        $this->assertSame('<base href="/testsite/" />', $this->site->getBaseTag());
    }

    public function testGetBaseTagWithDomainAndNoHttpHostIsInternalPath(): void
    {
        // No HTTP_HOST at all (e.g. CLI context) must not be treated as a
        // match against the configured domain.
        $this->site->manifest->metadata->site->domain = 'https://flourish.hhd.psu.edu/';
        unset($_SERVER['HTTP_HOST']);
        $this->assertSame('<base href="/testsite/" />', $this->site->getBaseTag());
    }

    public function testGetPWABaseTagPathNoDomainIsInternalPath(): void
    {
        $this->assertSame('/testsite/', $this->site->getPWABaseTagPath());
    }

    public function testGetPWABaseTagPathWithDomainAndMatchingHostIsRoot(): void
    {
        $this->site->manifest->metadata->site->domain = 'https://haxtheweb.org';
        $_SERVER['HTTP_HOST'] = 'haxtheweb.org';
        $this->assertSame('/', $this->site->getPWABaseTagPath());
    }

    public function testGetPWABaseTagPathWithDomainButMismatchedHostIsInternalPath(): void
    {
        $this->site->manifest->metadata->site->domain = 'https://haxtheweb.org';
        $_SERVER['HTTP_HOST'] = 'iam.haxtheweb.org';
        $this->assertSame('/testsite/', $this->site->getPWABaseTagPath());
    }

    /**
     * getServiceWorkerScript()'s default (no explicit $basePath) is also a
     * dynamic/request-time resolution, since callers such as
     * HAXSiteConfig::getServiceWorkerScript() invoke it with $basePath =
     * null on every live page request. It must follow the same host-aware
     * rule as getBaseTag()/getPWABaseTagPath(), not the static
     * getPWAScopePath() config check.
     */
    public function testGetServiceWorkerScriptDefaultBasePathWithDomainAndMatchingHostIsRoot(): void
    {
        $this->site->manifest->metadata->site->domain = 'https://haxtheweb.org';
        $_SERVER['HTTP_HOST'] = 'haxtheweb.org';
        $script = $this->site->getServiceWorkerScript(null, TRUE);
        $this->assertStringContainsString("var sitePath = '/';", $script);
    }

    public function testGetServiceWorkerScriptDefaultBasePathWithDomainButMismatchedHostIsInternalPath(): void
    {
        $this->site->manifest->metadata->site->domain = 'https://haxtheweb.org';
        $_SERVER['HTTP_HOST'] = 'iam.haxtheweb.org';
        $script = $this->site->getServiceWorkerScript(null, TRUE);
        $this->assertStringContainsString("var sitePath = '/testsite/';", $script);
    }

    // ---- newSite ----

    public function testNewSiteCreatesSiteTreeAndManifest(): void
    {
        // git binary is required (newSite calls Git::create -> git init).
        $gitBin = '/usr/bin/git';
        if (!file_exists($gitBin)) {
            $macBin = '/usr/local/bin/git';
            if (!file_exists($macBin)) {
                $this->markTestSkipped('git binary not available');
            }
        }
        $name = 'brand-new-site';
        $site = new HAXCMSSiteTestSite();
        $result = $site->newSite($this->tmpRoot, '/', $name, null, null);
        $this->assertSame($site, $result);
        // site directory created from boilerplate
        $this->assertDirectoryExists($this->tmpRoot . '/' . $name);
        // site.json exists with the right title + metadata.site.name
        $this->assertFileExists($this->tmpRoot . '/' . $name . '/site.json');
        $manifest = json_decode(file_get_contents($this->tmpRoot . '/' . $name . '/site.json'));
        $this->assertSame($name, $manifest->title);
        $this->assertSame($name, $manifest->metadata->site->name);
        // default build creates a single Welcome page
        $this->assertTrue(is_array($manifest->items));
        $this->assertGreaterThanOrEqual(1, count($manifest->items));
        // default settings scaffold
        $this->assertSame('en', $manifest->metadata->site->settings->lang);
        $this->assertFalse($manifest->metadata->site->settings->private);
    }
}

/**
 * HAXCMSSite test subclass that no-ops the git/twig collaborators while
 * keeping the real manifest load + JSONOutlineSchema::save. This lets
 * addPage/updateNode/deleteNode/save/newSite mutation+persistence logic run
 * for real against a temp fixture without a git binary or twig template tree.
 */
class HAXCMSSiteTestSite extends HAXCMSSite
{
    public function gitCommit($msg = 'Committed changes')
    {
        return true;
    }

    public function rebuildManagedFiles($templates = array())
    {
        return null;
    }

    public $alternateFormatRebuilds = 0;

    public function updateAlternateFormats($format = null)
    {
        $this->alternateFormatRebuilds++;
        return null;
    }
}

/**
 * HAXCMS collaborator mock extending OperationsTestHaxcms with the extra
 * methods HAXCMSSite reads: generateMachineName (contract-mirroring),
 * outlineSchema->newItem(), staticCache (by-reference), getDomain.
 */
class HAXCMSSiteTestHaxcms extends OperationsTestHaxcms
{
    public $outlineSchema;
    public $cdn = './';
    public $developerMode = false;
    private $cacheData = array();

    // getSiteMetadata collaborators (haxtheweb/issues#3104 head tests)
    public function buildShellModulepreloadPaths($site, $base = './', $themePath = '', $cap = 12)
    {
        return array();
    }

    public function getContentTagPath($site, $base, $tag)
    {
        return null;
    }

    public function getURI()
    {
        return '/';
    }

    public function dispatchEvent($event, &$value = NULL)
    {
        return $value;
    }

    public function __construct()
    {
        parent::__construct();
        $this->outlineSchema = new JSONOutlineSchema();
    }

    public function generateMachineName($name)
    {
        $name = str_replace(chr(0), '', $name);
        $name = urldecode($name);
        $name = preg_replace('/\.{2,}/', '', $name);
        $name = preg_replace('/[\\\\\/]/', '', $name);
        $name = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $name);
        $name = preg_replace('/[-_]{2,}/', '-', $name);
        $name = trim($name, '-_');
        $name = strtolower($name);
        if (empty($name)) {
            $name = 'default';
        }
        return $name;
    }

    public function &staticCache($name, $default_value = null, $reset = false)
    {
        if (!array_key_exists($name, $this->cacheData)) {
            $this->cacheData[$name] = $default_value;
        }
        return $this->cacheData[$name];
    }

    public function getDomain()
    {
        return null;
    }
}
