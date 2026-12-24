<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/GitHistory.php';

/**
 * A save whose git commit fails is logged and named on the Status page, and a
 * lock a dead git process left behind is removed. Real git in temp folders.
 * Mirrors test/unit/git-history.test.cjs in haxcms-nodejs.
 */
class GitHistoryTest extends TestCase
{
    private $root;
    private $haxcms;
    private $errorLog;

    protected function setUp(): void
    {
        $gitBin = trim((string) shell_exec('which git 2>/dev/null'));
        if ($gitBin === '') {
            $this->markTestSkipped('git binary not available');
        }
        Git::set_bin($gitBin);
        $this->root = sys_get_temp_dir() . '/haxcms_githistory_' . uniqid();
        mkdir($this->root . '/_sites', 0777, true);
        $this->haxcms = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        $GLOBALS['HAXCMS'] = new stdClass();
        $GLOBALS['HAXCMS']->configDirectory = $this->root . '/_config';
        $this->errorLog = ini_set('error_log', $this->root . '/error.log');
    }

    protected function tearDown(): void
    {
        if ($this->root === null) {
            return;
        }
        ini_set('error_log', (string) $this->errorLog);
        $GLOBALS['HAXCMS'] = $this->haxcms;
        shell_exec('rm -rf ' . escapeshellarg($this->root));
    }

    private function makeSite(string $name): HAXCMSSite
    {
        $dir = $this->root . '/_sites/' . $name;
        mkdir($dir);
        file_put_contents($dir . '/site.json', "{}\n");
        $site = new HAXCMSSite();
        $site->directory = $this->root . '/_sites';
        $site->manifest = new stdClass();
        $site->manifest->id = 'id-' . $name;
        $site->manifest->metadata = new stdClass();
        $site->manifest->metadata->site = new stdClass();
        $site->manifest->metadata->site->name = $name;
        return $site;
    }

    private function commits(string $name): int
    {
        return (int) shell_exec('git -C ' . escapeshellarg($this->root . '/_sites/' . $name) . ' rev-list --count HEAD');
    }

    private function change(string $name, string $text): void
    {
        file_put_contents($this->root . '/_sites/' . $name . '/page.html', $text);
    }

    private function failures(): array
    {
        return GitHistory::listFailures($this->root . '/_config', $this->root . '/_sites');
    }

    private function log(): string
    {
        return is_file($this->root . '/error.log') ? (string) file_get_contents($this->root . '/error.log') : '';
    }

    public function testNothingToCommitIsNotAFailure(): void
    {
        $site = $this->makeSite('same');
        $site->gitCommit('first');
        $first = $this->commits('same');
        $site->gitCommit('again');
        $this->assertSame($first, $this->commits('same'));
        $this->assertSame(array(), $this->failures());
        $this->assertStringNotContainsString('not recorded', $this->log());
    }

    public function testStaleLockIsRemovedAndTheChangeRecorded(): void
    {
        $site = $this->makeSite('stale');
        $site->gitCommit('first');
        $first = $this->commits('stale');
        $this->change('stale', 'two');
        $lock = $this->root . '/_sites/stale/.git/index.lock';
        touch($lock, time() - GitHistory::STALE_LOCK_SECONDS - 1);
        $site->gitCommit('second');
        $this->assertSame($first + 1, $this->commits('stale'));
        $this->assertFileDoesNotExist($lock);
    }

    public function testFreshLockIsLeftAndTheFailureLoggedListedAndCleared(): void
    {
        $site = $this->makeSite('busy');
        $site->gitCommit('first');
        $first = $this->commits('busy');
        $this->change('busy', 'two');
        $lock = $this->root . '/_sites/busy/.git/index.lock';
        touch($lock);
        $this->assertTrue($site->gitCommit('second'));
        $this->assertFileExists($lock);
        $this->assertStringContainsString('history of site busy not recorded', $this->log());
        $this->assertSame(array('busy'), array_column($this->failures(), 'site'));

        unlink($lock);
        $site->gitCommit('third');
        $this->assertSame($first + 1, $this->commits('busy'));
        $this->assertSame(array(), $this->failures());
    }

    public function testStatusNamesAtMostFiveSites(): void
    {
        $row = function ($failures) {
            $report = HAXCMSSystemStatusService::buildStatusReport(array('gitVersion' => 'git version 2', 'historyFailures' => $failures));
            foreach ($report['rows'] as $row) {
                if ($row['key'] === 'git-installed') {
                    return $row;
                }
            }
            return array();
        };
        $this->assertSame('ok', $row(array())['tone']);
        $many = array();
        foreach (range('a', 'g') as $name) {
            $many[] = array('site' => $name, 'since' => '2026-12-23T10:00:00Z');
        }
        $this->assertSame('warning', $row($many)['tone']);
        $this->assertStringContainsString('a (since 2026-12-23)', $row($many)['description']);
        $this->assertStringContainsString('and 2 more', $row($many)['description']);
    }

    public function testRecordsOfMissingSitesAndBadRecordsAreLeftOut(): void
    {
        $this->makeSite('here');
        $records = $this->root . '/_config/tmp/git-history';
        mkdir($records, 0777, true);
        file_put_contents($records . '/gone.json', '{"site":"gone","since":""}');
        file_put_contents($records . '/up.json', '{"site":"../_sites/here","since":""}');
        file_put_contents($records . '/bad.json', '{');
        $this->assertSame(array(), $this->failures());
    }
}
