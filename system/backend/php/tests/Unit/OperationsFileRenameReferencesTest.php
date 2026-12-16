<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestDox;
require_once __DIR__ . '/OperationsTestHaxcms.php';
require_once __DIR__ . '/../../lib/FileReferenceRewrite.php';

/**
 * haxtheweb/issues#3542 A3: renaming a site file rewrites every page that
 * uses it (src, source, poster, srcset candidates, with a query string,
 * fragment or "./" prefix), its metadata and the site's metadata, through the
 * page write path (the page file, its files list, site.json) in the same
 * commit as the move. A locked page that uses the file refuses the rename
 * before anything moves, naming the page (423). Parity mirror of
 * haxcms-nodejs test/unit/files-rename-references.test.cjs.
 */
class OperationsFileRenameReferencesTest extends TestCase
{
    const USING =
        '<p><img src="files/rerun-drop-1.png" alt="one"></p>' .
        '<media-image source="./files/rerun-drop-1.png?v=2#frame" alt="two"></media-image>' .
        '<video-player source="files/clip.mp4" poster="files/rerun-drop-1.png"></video-player>' .
        '<img srcset="files/rerun-drop-1.png 1x, files/other.png 2x" src="files/other.png" alt="three">' .
        '<p>The old name files/rerun-drop-1.png in text stays as written.</p>';

    private $haxcms;
    private $ops;
    private $savedHaxcms;
    private $savedServerSoftware;
    private $tmpRoot;
    private $fixtureDirName;
    private $siteName = 'rename-refs-site';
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
        $this->fixtureDirName = 'fixtures_rename_refs_' . uniqid();
        $this->tmpRoot = HAXCMS_ROOT . '/' . $this->fixtureDirName;
        $this->haxcms = new RenameRefsTestHaxcms();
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

    private function reloadSite(): RenameRefsTestSite
    {
        $site = new RenameRefsTestSite();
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

    private function png(string $path): void
    {
        $img = imagecreatetruecolor(4, 4);
        imagefill($img, 0, 0, imagecolorallocate($img, 255, 0, 0));
        imagepng($img, $path);
    }

    /** a site with "Uses it" (locked or not) using the file and "Does not" */
    private function build(bool $lockUsingPage): RenameRefsTestSite
    {
        mkdir($this->siteDir() . '/pages', 0777, true);
        mkdir($this->siteDir() . '/files', 0777, true);
        $this->png($this->siteDir() . '/files/rerun-drop-1.png');
        $this->png($this->siteDir() . '/files/other.png');
        file_put_contents($this->siteDir() . '/files/clip.mp4', 'mp4-bytes');
        $manifest = (object) array(
            'id' => 'site-uuid',
            'title' => 'Rename Site',
            'author' => '',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => (object) array(
                'site' => (object) array(
                    'name' => $this->siteName,
                    'logo' => 'files/rerun-drop-1.png',
                    'settings' => (object) array('pathauto' => false),
                ),
                'platform' => (object) array('features' => (object) array()),
            ),
            'items' => array(),
        );
        file_put_contents($this->siteDir() . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
        $site = $this->reloadSite();
        $store = new FilesDataStore($site);
        $store->upsertRecord($store->buildFileRecordFromDisk('files/rerun-drop-1.png'));
        $result = $this->callOp('saveOutline', array(), array('items' => array(
            array(
                'id' => 'a', 'title' => 'Uses it', 'parent' => null, 'indent' => 0, 'order' => 0,
                'metadata' => $lockUsingPage ? array('locked' => true) : array(),
                'contents' => self::USING, 'new' => true,
            ),
            array(
                'id' => 'b', 'title' => 'Does not', 'parent' => null, 'indent' => 0, 'order' => 1,
                'metadata' => array(), 'contents' => '<p><img src="files/other.png" alt="x"></p>', 'new' => true,
            ),
        )));
        $this->assertArrayHasKey('idMap', $result);
        foreach ((array) $result['idMap'] as $client => $server) {
            $this->ids[(string) $client] = $server;
        }
        return $this->reloadSite();
    }

    private function rename()
    {
        return $this->callOp('fileOperation', array(
            'operation' => 'rename',
            'path' => 'files/rerun-drop-1.png',
            'newName' => 'rerun-renamed-1',
        ));
    }

    #[TestDox('rewrite: each attribute shape is renamed and its prefix, query and fragment kept')]
    public function testRewriteShapes(): void
    {
        $out = FileReferenceRewrite::rewriteHtml(self::USING, 'files/rerun-drop-1.png', 'files/rerun-renamed-1.png');
        $this->assertSame(4, $out['count']);
        $this->assertStringContainsString('src="files/rerun-renamed-1.png"', $out['content']);
        $this->assertStringContainsString('source="./files/rerun-renamed-1.png?v=2#frame"', $out['content']);
        $this->assertStringContainsString('poster="files/rerun-renamed-1.png"', $out['content']);
        $this->assertStringContainsString('srcset="files/rerun-renamed-1.png 1x, files/other.png 2x"', $out['content']);
        $this->assertStringContainsString('The old name files/rerun-drop-1.png in text', $out['content']);
        $this->assertSame(
            '/_sites/demo/files/b.png',
            FileReferenceRewrite::rewriteValue('/_sites/demo/files/rerun%2Ddrop%2D1.png', 'files/rerun-drop-1.png', 'files/b.png')['value']
        );
        $this->assertSame(
            0,
            FileReferenceRewrite::rewriteValue('files/xrerun-drop-1.png', 'files/rerun-drop-1.png', 'files/b.png')['count']
        );
        $this->assertSame(
            'files/b.png 2x',
            FileReferenceRewrite::rewriteValue('files/rerun-drop-1.png 2x', 'files/rerun-drop-1.png', 'files/b.png')['value']
        );
    }

    #[TestDox('rename: every page that uses the file is rewritten and committed with the move')]
    public function testRenameRewritesPages(): void
    {
        $this->build(false);
        $otherBefore = $this->content('b');
        $result = $this->rename();
        $commits = $this->haxcms->loadedSite->gitCommits;
        $this->assertSame(200, $result['status'], json_encode($result));
        $this->assertSame('files/rerun-renamed-1.png', $result['data']['path']);
        $this->assertSame(1, $result['data']['pagesUpdated']);
        $this->assertSame(array(array('id' => $this->ids['a'], 'title' => 'Uses it')), $result['data']['updatedPages']);
        $html = $this->content('a');
        $this->assertStringNotContainsString('src="files/rerun-drop-1.png"', $html);
        $this->assertStringContainsString('src="files/rerun-renamed-1.png"', $html);
        $this->assertStringContainsString('./files/rerun-renamed-1.png?v=2#frame', $html);
        $this->assertSame($otherBefore, $this->content('b'));
        $manifest = $this->readSite();
        $this->assertSame('files/rerun-renamed-1.png', $manifest->metadata->site->logo);
        // "used in": the page still lists the file's (unchanged) uuid
        $store = new FilesDataStore($this->reloadSite());
        $record = $store->getByPath('files/rerun-renamed-1.png');
        $this->assertIsArray($record);
        $this->assertContains($record['uuid'], (array) $this->item('a')->metadata->files);
        // one commit for the move and the page
        $last = end($commits);
        $this->assertSame(
            'File renamed: files/rerun-drop-1.png -> files/rerun-renamed-1.png (1 page updated)',
            $last
        );
    }

    #[TestDox('rename: a locked page that uses the file refuses the rename and nothing changes')]
    public function testLockedPageRefusesRename(): void
    {
        $this->build(true);
        $before = $this->content('a');
        $result = $this->rename();
        $commits = $this->haxcms->loadedSite->gitCommits;
        $this->assertArrayHasKey('__failed', $result);
        $this->assertSame(423, $result['__failed']['status']);
        $this->assertSame('locked', $result['__failed']['reason']);
        $this->assertSame(array(array('id' => $this->ids['a'], 'title' => 'Uses it')), $result['__failed']['lockedPages']);
        $this->assertStringContainsString('"Uses it"', $result['__failed']['message']);
        $this->assertFileExists($this->siteDir() . '/files/rerun-drop-1.png');
        $this->assertFileDoesNotExist($this->siteDir() . '/files/rerun-renamed-1.png');
        $this->assertSame($before, $this->content('a'));
        $this->assertSame('files/rerun-drop-1.png', $this->readSite()->metadata->site->logo);
        foreach ($commits as $commit) {
            $this->assertStringNotContainsString('File renamed', $commit);
        }
    }
}

class RenameRefsTestHaxcms extends OperationsTestHaxcms
{
    public $outlineSchema;

    public function __construct()
    {
        parent::__construct();
        $this->outlineSchema = new JSONOutlineSchema();
    }
}

/** HAXCMSSite double: records git commits; skips feed and managed-file rebuilds. */
class RenameRefsTestSite extends HAXCMSSite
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
