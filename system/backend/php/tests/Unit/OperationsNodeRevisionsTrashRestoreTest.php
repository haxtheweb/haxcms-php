<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestDox;
require_once __DIR__ . '/OperationsTestHaxcms.php';

/**
 * haxtheweb/issues#3542 A11: a page restored from the trash opens every row
 * of its history. The commit that trashed it has no page file, and a restore
 * that had to use a new folder leaves older commits with the page at its old
 * location; detail, compare and restore read the page from the location that
 * commit's site.json gives it, or as it was just before the commit. Parity
 * mirror of haxcms-nodejs test/unit/revisions-trash-restore.test.cjs. Runs
 * against a real temp git repo with the history a trash and restore leave.
 */
class OperationsNodeRevisionsTrashRestoreTest extends TestCase
{
    private $haxcms;
    private $ops;
    private $savedHaxcms;
    private $savedServerSoftware;
    private $tmpRoot;
    private $siteName = 'rev-trash-site';
    private $siteRoot;
    // newest first: restore, delete, add, site created
    private $hashes = array();

    protected function setUp(): void
    {
        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        if (isset($_SERVER['SERVER_SOFTWARE'])) {
            $this->savedServerSoftware = $_SERVER['SERVER_SOFTWARE'];
        }
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        $this->tmpRoot = sys_get_temp_dir() . '/haxcms_rev_trash_' . uniqid();
        $this->siteRoot = $this->tmpRoot . '/' . $this->siteName;
        $this->haxcms = new RevisionsTrashTestHaxcms();
        $this->haxcms->configDirectory = $this->tmpRoot . '/_config';
        mkdir($this->haxcms->configDirectory, 0777, true);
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

    private function git(array $args): string
    {
        $command = array_merge(array('git', '--no-pager'), $args);
        $pipes = array();
        $proc = proc_open($command, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $this->siteRoot);
        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($proc);
        return (string) $out;
    }

    private function writeManifest(array $items): void
    {
        $manifest = (object) array(
            'id' => 'site-uuid',
            'title' => 'Revisions Trash Site',
            'author' => '',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => (object) array(
                'site' => (object) array('name' => $this->siteName, 'settings' => (object) array('pathauto' => false)),
                'platform' => (object) array('features' => (object) array()),
            ),
            'items' => $items,
        );
        file_put_contents($this->siteRoot . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
    }

    private function item(string $location)
    {
        return (object) array(
            'id' => 'item-a', 'indent' => 0, 'location' => $location, 'slug' => 'alone',
            'order' => 0, 'parent' => null, 'title' => 'Alone', 'description' => '',
            'metadata' => (object) array(),
        );
    }

    private function commit(string $message): void
    {
        $this->git(array('add', '-A'));
        $this->git(array('commit', '-q', '-m', $message));
    }

    /** the history a page leaves when it is added, trashed and restored */
    private function build(bool $newFolder): void
    {
        mkdir($this->siteRoot, 0777, true);
        $this->git(array('init', '-q'));
        $this->git(array('config', 'user.email', 'test@example.com'));
        $this->git(array('config', 'user.name', 'Test User'));
        $this->git(array('config', 'commit.gpgsign', 'false'));
        $this->writeManifest(array());
        $this->commit('[S:siteCreate] A new journey begins');
        $old = 'pages/item-a/index.html';
        mkdir($this->siteRoot . '/pages/item-a', 0777, true);
        file_put_contents($this->siteRoot . '/' . $old, '<p>Alone words</p>');
        $this->writeManifest(array($this->item($old)));
        $this->commit('[H:updateSiteOutline:abcd] Outline updated in bulk');
        // trashed: the folder leaves the site
        $this->rrmdir($this->siteRoot . '/pages/item-a');
        $this->writeManifest(array());
        $this->commit('[H:updateSiteOutline:efgh] Page deleted: Alone (item-a)');
        // restored, into its old folder or a new one
        $location = $newFolder ? 'pages/item-a-restored-abc123/index.html' : $old;
        mkdir(dirname($this->siteRoot . '/' . $location), 0777, true);
        file_put_contents($this->siteRoot . '/' . $location, '<p>Alone words</p>');
        $this->writeManifest(array($this->item($location)));
        $this->commit('[H:restoreTrashItem:ijkl] Page restored from trash: Alone (item-a)');
        $this->hashes = array_values(array_filter(explode("\n", trim($this->git(array('log', '--format=%H'))))));
        $site = new RevisionsTrashTestSite();
        $site->load($this->tmpRoot, '/', $this->siteName);
        $this->haxcms->loadedSite = $site;
    }

    private function call(string $method, array $params)
    {
        $this->ops->params = array_merge(array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'node' => array('id' => 'item-a'),
        ), $params);
        $this->ops->rawParams = array();
        return $this->ops->$method();
    }

    #[TestDox('revisions: the trash restore commit and the delete commit open, with the page\'s content')]
    public function testRestoreAndDeleteRowsOpen(): void
    {
        $this->build(false);
        // restore, delete, add
        for ($i = 0; $i < 3; $i++) {
            $detail = $this->call('getNodeRevision', array('hash' => $this->hashes[$i]));
            $this->assertSame(200, $detail['status'] ?? null, 'row ' . $i . ': ' . json_encode($detail));
            $this->assertStringContainsString('Alone words', $detail['data']['content']);
            $compare = $this->call('compareNodeRevisions', array('hash' => $this->hashes[$i], 'compareHash' => $this->hashes[0]));
            $this->assertSame(200, $compare['status'] ?? null, 'row ' . $i . ': ' . json_encode($compare));
        }
    }

    #[TestDox('revisions: a page restored into a new folder still opens the rows from before')]
    public function testRestoredIntoNewFolder(): void
    {
        $this->build(true);
        $added = $this->hashes[2];
        $detail = $this->call('getNodeRevision', array('hash' => $added));
        $this->assertSame(200, $detail['status'] ?? null, json_encode($detail));
        $this->assertStringContainsString('Alone words', $detail['data']['content']);
        $compare = $this->call('compareNodeRevisions', array('hash' => $added, 'compareHash' => $this->hashes[0]));
        $this->assertSame(200, $compare['status'] ?? null, json_encode($compare));
        $this->assertFalse($compare['data']['contentChanged']);
        $restored = $this->call('restoreNodeRevision', array('hash' => $added));
        $this->assertSame(200, $restored['status'] ?? null, json_encode($restored));
    }

    #[TestDox('revisions: a commit that never had the page is still a 404')]
    public function testCommitWithoutThePageIs404(): void
    {
        $this->build(false);
        $first = $this->hashes[count($this->hashes) - 1];
        $detail = $this->call('getNodeRevision', array('hash' => $first));
        $this->assertSame(404, $detail['__failed']['status']);
    }
}

class RevisionsTrashTestHaxcms extends OperationsTestHaxcms
{
}

/** HAXCMSSite double: no-op commits and alternate formats, real manifest and loadNode */
class RevisionsTrashTestSite extends HAXCMSSite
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
}
