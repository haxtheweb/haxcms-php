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
        foreach (glob($this->config . '/tmp/site-locks/*') ?: array() as $file) {
            @unlink($file);
        }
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
