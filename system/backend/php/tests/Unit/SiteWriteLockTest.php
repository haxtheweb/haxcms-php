<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestDox;

/**
 * haxtheweb/issues#3466: one write at a time per site. Parity mirror of
 * haxcms-nodejs test/unit/site-write-lock.test.cjs (same TestDox names).
 */
class SiteWriteLockTest extends TestCase
{
    private $saved;
    private $config;
    private $children = array();

    protected function setUp(): void
    {
        $this->saved = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        $this->config = sys_get_temp_dir() . '/site-write-lock-' . uniqid('', true);
        mkdir($this->config, 0777, true);
        $haxcms = (new ReflectionClass('HAXCMS'))->newInstanceWithoutConstructor();
        $haxcms->configDirectory = $this->config;
        $GLOBALS['HAXCMS'] = $haxcms;
    }

    protected function tearDown(): void
    {
        if ($this->saved === null) {
            unset($GLOBALS['HAXCMS']);
        } else {
            $GLOBALS['HAXCMS'] = $this->saved;
        }
        foreach ($this->children as $child) {
            @proc_terminate($child, 9);
            @proc_close($child);
        }
        foreach (glob($this->config . '/tmp/site-locks/*.queue') ?: array() as $queue) {
            foreach (glob($queue . '/{,.}[!.]*', GLOB_BRACE) ?: array() as $ticket) {
                @unlink($ticket);
            }
            @rmdir($queue);
        }
        foreach (glob($this->config . '/tmp/site-locks/*') ?: array() as $file) {
            @unlink($file);
        }
        @unlink($this->config . '/order.log');
        @rmdir($this->config . '/tmp/site-locks');
        @rmdir($this->config . '/tmp');
        @rmdir($this->config);
    }

    private function site($id)
    {
        $site = new stdClass();
        $site->manifest = new stdClass();
        $site->manifest->id = $id;
        return $site;
    }

    #[TestDox('write lock: reads never take it')]
    public function testReadsNeverLock(): void
    {
        foreach (array('GET', 'head', 'OPTIONS') as $method) {
            $this->assertTrue(SiteWriteLock::isReadMethod($method));
        }
        foreach (array('POST', 'PATCH', 'PUT', 'DELETE') as $method) {
            $this->assertFalse(SiteWriteLock::isReadMethod($method));
        }
    }

    #[TestDox('write lock: checking links does not wait for, or hold up, a save')]
    public function testCheckingLinksTakesNoWriteLock(): void
    {
        $this->assertFalse(SiteWriteLock::takesWriteLock('POST', 'v1/site/check-links'));
        $this->assertFalse(SiteWriteLock::takesWriteLock('GET', 'v1/items'));
        $this->assertTrue(SiteWriteLock::takesWriteLock('POST', 'v1/items'));
        $this->assertTrue(SiteWriteLock::takesWriteLock('POST', 'v1/site/media-index'));
    }

    /** start one writer in its own process (tests/fixtures/site-write-lock-child.php) */
    private function writer($siteId, $label, $waitSeconds = 10, $holdMs = 20)
    {
        $command = array(PHP_BINARY, dirname(__DIR__) . '/fixtures/site-write-lock-child.php',
            $this->config, $siteId, (string) $label, $this->config . '/order.log', (string) $waitSeconds, (string) $holdMs);
        $pipes = array();
        $process = proc_open($command, array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes);
        $this->assertIsResource($process);
        $this->children[] = $process;
        return $process;
    }

    private function queueDir($siteId)
    {
        return $this->config . '/tmp/site-locks/' . $siteId . '.lock.queue';
    }

    /** ticket names waiting in the queue (not the ones still being made) */
    private function waitingTickets($siteId)
    {
        return array_values(array_filter(@scandir($this->queueDir($siteId)) ?: array(), function ($name) {
            return $name[0] !== '.';
        }));
    }

    /** wait until $count writers are queued for $siteId */
    private function waitForQueue($siteId, $count)
    {
        $deadline = microtime(true) + 10;
        while (count($this->waitingTickets($siteId)) < $count && microtime(true) < $deadline) {
            usleep(5000);
        }
        $this->assertCount($count, $this->waitingTickets($siteId));
    }

    private function finish(array $processes)
    {
        foreach ($processes as $process) {
            $deadline = microtime(true) + 20;
            while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
                usleep(5000);
            }
        }
    }

    private function order()
    {
        return array_values(array_filter(explode("\n", (string) @file_get_contents($this->config . '/order.log'))));
    }

    #[TestDox('write lock: writes to one site run one after another, in order')]
    public function testWritesRunInArrivalOrder(): void
    {
        $first = SiteWriteLock::acquire($this->site('site-a'));
        $this->assertIsResource($first);
        // eight writers arrive one at a time while the lock is held
        $writers = array();
        for ($i = 1; $i <= 8; $i++) {
            $writers[] = $this->writer('site-a', 'w' . $i);
            $this->waitForQueue('site-a', $i);
        }
        SiteWriteLock::release($first);
        $this->finish($writers);
        $this->assertSame(array('w1', 'w2', 'w3', 'w4', 'w5', 'w6', 'w7', 'w8'), $this->order());
        // nobody leaves a ticket behind
        $this->assertSame(array(), $this->waitingTickets('site-a'));
    }

    #[TestDox('write lock: a writer that arrives while others wait goes to the back')]
    public function testLateArrivalDoesNotJumpTheQueue(): void
    {
        $first = SiteWriteLock::acquire($this->site('site-a'));
        $early = $this->writer('site-a', 'early', 10, 150);
        $this->waitForQueue('site-a', 1);
        SiteWriteLock::release($first);
        // the lock is free for an instant here: a newcomer must still not pass the one waiting
        $late = SiteWriteLock::acquire($this->site('site-a'), 10);
        $this->assertIsResource($late);
        file_put_contents($this->config . '/order.log', "late\n", FILE_APPEND);
        SiteWriteLock::release($late);
        $this->finish(array($early));
        $this->assertSame(array('early', 'late'), $this->order());
    }

    #[TestDox('write lock: a waiting writer that dies does not hold up the ones behind it')]
    public function testDeadWaiterIsSkipped(): void
    {
        $first = SiteWriteLock::acquire($this->site('site-a'));
        $doomed = $this->writer('site-a', 'doomed');
        $this->waitForQueue('site-a', 1);
        $next = $this->writer('site-a', 'next');
        $this->waitForQueue('site-a', 2);
        proc_terminate($doomed, 9);
        $this->finish(array($doomed));
        // its ticket file is still there, but nothing holds it
        $this->assertCount(2, $this->waitingTickets('site-a'));
        SiteWriteLock::release($first);
        $started = microtime(true);
        $this->finish(array($next));
        $this->assertSame(array('next'), $this->order());
        $this->assertLessThan(2, microtime(true) - $started);
        $this->assertSame(array(), $this->waitingTickets('site-a'));
    }

    #[TestDox('write lock: a writer that gives up leaves the queue')]
    public function testGivingUpLeavesTheQueue(): void
    {
        $first = SiteWriteLock::acquire($this->site('site-a'));
        $this->assertFalse(SiteWriteLock::acquire($this->site('site-a'), 0.2));
        $this->assertSame(array(), $this->waitingTickets('site-a'));
        // and the next writer is not kept waiting behind it
        SiteWriteLock::release($first);
        $started = microtime(true);
        $second = SiteWriteLock::acquire($this->site('site-a'), 5);
        $this->assertIsResource($second);
        $this->assertLessThan(0.5, microtime(true) - $started);
        SiteWriteLock::release($second);
    }

    #[TestDox('write lock: a write nobody else wants makes no queue')]
    public function testUncontendedWriteMakesNoQueue(): void
    {
        $handle = SiteWriteLock::acquire($this->site('site-a'));
        $this->assertIsResource($handle);
        SiteWriteLock::release($handle);
        $this->assertDirectoryDoesNotExist($this->queueDir('site-a'));
    }

    #[TestDox('write lock: with nowhere to queue the write still waits its turn by retrying')]
    public function testNoQueueFolderFallsBackToRetrying(): void
    {
        $first = SiteWriteLock::acquire($this->site('site-a'));
        // a file where the queue folder would go: no ticket can be made
        file_put_contents($this->queueDir('site-a'), 'in the way');
        $started = microtime(true);
        $this->assertFalse(SiteWriteLock::acquire($this->site('site-a'), 0.2));
        $this->assertGreaterThanOrEqual(0.15, microtime(true) - $started);
        SiteWriteLock::release($first);
        $second = SiteWriteLock::acquire($this->site('site-a'), 1);
        $this->assertIsResource($second);
        SiteWriteLock::release($second);
        unlink($this->queueDir('site-a'));
    }

    #[TestDox('write lock: a second write to the same site waits, then gives up')]
    public function testSecondWriteWaits(): void
    {
        $first = SiteWriteLock::acquire($this->site('site-a'));
        $this->assertIsResource($first);
        $started = microtime(true);
        $this->assertFalse(SiteWriteLock::acquire($this->site('site-a'), 0.3));
        $this->assertGreaterThanOrEqual(0.25, microtime(true) - $started);
        SiteWriteLock::release($first);
        $second = SiteWriteLock::acquire($this->site('site-a'), 0.3);
        $this->assertIsResource($second);
        SiteWriteLock::release($second);
    }

    // haxtheweb/issues#3293: work a write asks to run once the site is free
    // (a git push) runs after the lock is released, so the next write does
    // not wait on it
    #[TestDox('write lock: work queued after release does not hold up the next write')]
    public function testQueuedWorkRunsAfterRelease(): void
    {
        $lock = SiteWriteLock::acquire($this->site('site-f'));
        $this->assertIsResource($lock);
        SiteWriteLock::beginHold();
        $log = array();
        SiteWriteLock::afterRelease(function () use (&$log) {
            // the next write can take the lock while this runs
            $next = SiteWriteLock::acquire($this->site('site-f'), 0);
            $log[] = is_resource($next) ? 'push:site free' : 'push:site held';
            SiteWriteLock::release($next);
        });
        $log[] = 'write:end';
        $this->assertSame(array('write:end'), $log, 'nothing ran while the lock was held');
        SiteWriteLock::release($lock);
        SiteWriteLock::endHold();
        $this->assertSame(array('write:end', 'push:site free'), $log);
    }

    #[TestDox('write lock: work queued outside a locked request runs now')]
    public function testQueuedWorkOutsideALockRunsNow(): void
    {
        $ran = false;
        SiteWriteLock::afterRelease(function () use (&$ran) {
            $ran = true;
        });
        $this->assertTrue($ran);
    }

    #[TestDox('write lock: work queued after release that fails never fails the write')]
    public function testQueuedWorkThatFailsIsContained(): void
    {
        $lock = SiteWriteLock::acquire($this->site('site-g'));
        SiteWriteLock::beginHold();
        $after = false;
        SiteWriteLock::afterRelease(function () {
            throw new RuntimeException('remote unreachable');
        });
        SiteWriteLock::afterRelease(function () use (&$after) {
            $after = true;
        });
        SiteWriteLock::release($lock);
        $previous = ini_set('error_log', '/dev/null');
        try {
            SiteWriteLock::endHold();
        } finally {
            ini_set('error_log', $previous === false ? '' : $previous);
        }
        $this->assertTrue($after, 'the next queued work still runs');
        $again = SiteWriteLock::acquire($this->site('site-g'), 0);
        $this->assertIsResource($again);
        SiteWriteLock::release($again);
        // nothing is held any more: new work runs at once
        $ran = false;
        SiteWriteLock::afterRelease(function () use (&$ran) {
            $ran = true;
        });
        $this->assertTrue($ran);
    }

    #[TestDox('write lock: writes to different sites do not wait on each other')]
    public function testDifferentSitesDoNotWait(): void
    {
        $a = SiteWriteLock::acquire($this->site('site-a'));
        $b = SiteWriteLock::acquire($this->site('site-b'), 0);
        $this->assertIsResource($a);
        $this->assertIsResource($b);
        SiteWriteLock::release($a);
        SiteWriteLock::release($b);
    }

    #[TestDox('write lock: with nowhere to keep a lock the write goes ahead')]
    public function testNoConfigGoesAhead(): void
    {
        $GLOBALS['HAXCMS']->configDirectory = $this->config . '/missing';
        $this->assertTrue(SiteWriteLock::acquire($this->site('site-a')));
        // releasing what acquire() answered is always safe
        SiteWriteLock::release(true);
        $this->assertTrue(true);
    }

    #[TestDox('write lock: a site id that is not a plain token is never used as a path')]
    public function testOddIdIsHashed(): void
    {
        $site = $this->site('../../etc');
        $site->manifest->metadata = (object) array('site' => (object) array('name' => 'odd'));
        $path = SiteWriteLock::lockPath($site);
        $this->assertSame($this->config . '/tmp/site-locks', dirname($path));
        $this->assertStringStartsWith('name-', basename($path));
    }
}
