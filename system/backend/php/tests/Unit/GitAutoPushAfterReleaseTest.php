<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/OperationsTestHaxcms.php';

/**
 * haxtheweb/issues#3293: with autoPush on, gitCommit commits inside the
 * save and the push to the remote runs once the site write lock is
 * released, so a slow remote never holds up the next save to the site.
 * Uses a real git repository and a local bare remote. Mirrors the
 * haxcms-nodejs test "an auto-push runs after the site write lock is
 * released" (test/unit/site-build-bulk.test.cjs).
 */
class GitAutoPushAfterReleaseTest extends TestCase
{
    private $savedHaxcms;
    private $tmpRoot;
    private $siteName = 'pushsite';

    protected function setUp(): void
    {
        if (!is_executable('/usr/bin/git') && trim((string) @shell_exec('command -v git')) === '') {
            $this->markTestSkipped('git is not installed');
        }
        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        $this->tmpRoot = sys_get_temp_dir() . '/haxcms_autopush_' . uniqid();
        mkdir($this->tmpRoot . '/_config', 0777, true);
        $haxcms = new GitAutoPushTestHaxcms();
        $haxcms->configDirectory = $this->tmpRoot . '/_config';
        $GLOBALS['HAXCMS'] = $haxcms;
    }

    protected function tearDown(): void
    {
        if (isset($this->savedHaxcms)) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
            $this->savedHaxcms = null;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        if (is_string($this->tmpRoot) && is_dir($this->tmpRoot)) {
            exec('rm -rf ' . escapeshellarg($this->tmpRoot));
        }
    }

    private function git(string $dir, string $args): string
    {
        $out = array();
        exec(
            'git -C ' . escapeshellarg($dir)
            . ' -c user.name=Tester -c user.email=tester@example.com -c commit.gpgsign=false '
            . $args . ' 2>&1',
            $out
        );
        return trim(implode("\n", $out));
    }

    private function buildSite(): HAXCMSSite
    {
        $siteDir = $this->tmpRoot . '/' . $this->siteName;
        mkdir($siteDir . '/pages/item-1', 0777, true);
        file_put_contents($siteDir . '/pages/item-1/index.html', '<p>Hello</p>');
        $manifest = (object) array(
            'id' => 'site-autopush-uuid',
            'title' => 'Auto Push Site',
            'author' => 'Tester',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => (object) array(
                'site' => (object) array(
                    'name' => $this->siteName,
                    'git' => (object) array('autoPush' => true, 'branch' => 'main'),
                ),
            ),
            'items' => array(),
        );
        file_put_contents($siteDir . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
        $remote = $this->tmpRoot . '/remote.git';
        exec('git init -q --bare ' . escapeshellarg($remote));
        $this->git($siteDir, 'init -q -b main');
        // an identity of its own, so gitCommit never falls back to the
        // placeholder identity (GitWrapperTest covers that, and its
        // environment would outlive these tests on a machine without one)
        $this->git($siteDir, 'config user.name Tester');
        $this->git($siteDir, 'config user.email tester@example.com');
        $this->git($siteDir, 'add -A');
        $this->git($siteDir, 'commit -q -m start');
        $this->git($siteDir, 'remote add origin ' . escapeshellarg($remote));
        $this->git($siteDir, 'push -q origin main');
        $site = new HAXCMSSite();
        $site->load($this->tmpRoot, '/', $this->siteName);
        return $site;
    }

    private function remoteHead(): string
    {
        return $this->git($this->tmpRoot . '/remote.git', 'rev-parse main');
    }

    private function localHead(): string
    {
        return $this->git($this->tmpRoot . '/' . $this->siteName, 'rev-parse main');
    }

    public function testAnAutoPushRunsAfterTheSiteWriteLockIsReleased(): void
    {
        $site = $this->buildSite();
        $siteDir = $this->tmpRoot . '/' . $this->siteName;
        $lock = SiteWriteLock::acquire($site);
        $this->assertIsResource($lock);
        SiteWriteLock::beginHold();
        file_put_contents($siteDir . '/pages/item-1/index.html', '<p>Hello again</p>');
        $site->gitCommit('Page details updated: test');
        $this->assertNotSame($this->localHead(), $this->remoteHead(), 'committed, not yet pushed, while the lock is held');
        SiteWriteLock::release($lock);
        SiteWriteLock::endHold();
        $this->assertSame($this->localHead(), $this->remoteHead(), 'pushed once the lock was released');
    }

    public function testOutsideALockedRequestItPushesBeforeGitCommitReturns(): void
    {
        $site = $this->buildSite();
        $siteDir = $this->tmpRoot . '/' . $this->siteName;
        file_put_contents($siteDir . '/pages/item-1/index.html', '<p>From the CLI</p>');
        $site->gitCommit('Page details updated: cli');
        $this->assertSame($this->localHead(), $this->remoteHead());
    }
}

class GitAutoPushTestHaxcms extends OperationsTestHaxcms
{
}
