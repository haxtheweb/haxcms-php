<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/../../lib/ManagedFilesStamp.php';

/**
 * Managed-files version stamp, lib/ManagedFilesStamp.php: where the stamp
 * lives, how it is read and written, and what the fingerprint depends on.
 * The site-level refresh is covered in HAXCMSSiteManagedFilesTest.
 * Mirrors haxcms-nodejs test/unit/managed-files-stamp.test.cjs.
 */
class ManagedFilesStampTest extends TestCase
{
    const SITE_ID = '6a1d2c3b-0000-4000-8000-0123456789ab';
    private $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/haxcms_stamp_' . uniqid();
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testRecordPathRefusesUnusableUuidsAndConfigDirectories(): void
    {
        $this->assertNull(ManagedFilesStamp::recordPath('', self::SITE_ID));
        $this->assertNull(ManagedFilesStamp::recordPath(null, self::SITE_ID));
        $this->assertNull(ManagedFilesStamp::recordPath('/cfg', '../escape'));
        $this->assertNull(ManagedFilesStamp::recordPath('/cfg', 'a/b'));
        $this->assertNull(ManagedFilesStamp::recordPath('/cfg', ''));
        $this->assertSame(
            '/cfg/siteData/' . self::SITE_ID . '/managed-files.json',
            ManagedFilesStamp::recordPath('/cfg', self::SITE_ID)
        );
    }

    public function testWriteAndReadRoundTripAndBadRecordsReadAsNone(): void
    {
        $this->assertNull(ManagedFilesStamp::readRecord($this->dir, self::SITE_ID));
        $this->assertTrue(ManagedFilesStamp::writeRecord($this->dir, self::SITE_ID, 'abc', 'started'));
        $record = ManagedFilesStamp::readRecord($this->dir, self::SITE_ID);
        $this->assertSame('abc', $record['fingerprint']);
        $this->assertSame('started', $record['state']);
        $this->assertTrue(ManagedFilesStamp::isCurrent($record, 'abc'));
        $this->assertFalse(ManagedFilesStamp::isCurrent($record, 'def'));
        $this->assertFalse(ManagedFilesStamp::isCurrent(null, 'abc'));
        $this->assertFalse(ManagedFilesStamp::writeRecord($this->dir, self::SITE_ID, 'abc', 'other'));
        $file = ManagedFilesStamp::recordPath($this->dir, self::SITE_ID);
        file_put_contents($file, '{not json');
        $this->assertNull(ManagedFilesStamp::readRecord($this->dir, self::SITE_ID));
        file_put_contents($file, json_encode(array('fingerprint' => 'abc', 'state' => 'weird')));
        $this->assertNull(ManagedFilesStamp::readRecord($this->dir, self::SITE_ID));
    }

    public function testTwoBuildsSharingOneConfigFolderRefreshASiteOnceEachNotOnEveryAlternation(): void
    {
        $cfg = $this->dir;
        $a = str_repeat('a', 64);
        $b = str_repeat('b', 64);
        $rebuilds = 0;
        for ($i = 0; $i < 10; $i++) {
            $fingerprint = $i % 2 === 0 ? $a : $b;
            if (!ManagedFilesStamp::isCurrent(ManagedFilesStamp::readRecord($cfg, self::SITE_ID), $fingerprint)) {
                $this->assertTrue(ManagedFilesStamp::writeRecord($cfg, self::SITE_ID, $fingerprint, 'started'));
                $rebuilds++;
                ManagedFilesStamp::writeRecord($cfg, self::SITE_ID, $fingerprint, 'done');
            }
        }
        $this->assertSame(2, $rebuilds);
        $this->assertSame(array($b, $a), ManagedFilesStamp::readRecord($cfg, self::SITE_ID)['applied']);
    }

    public function testAStampRemembersTheLastAppliedKeepFingerprintsNewestFirst(): void
    {
        $fps = array();
        for ($i = 0; $i < ManagedFilesStamp::APPLIED_KEEP + 2; $i++) {
            $fps[] = str_repeat((string) $i, 8);
            ManagedFilesStamp::writeRecord($this->dir, self::SITE_ID, $fps[$i], 'done');
        }
        $rec = ManagedFilesStamp::readRecord($this->dir, self::SITE_ID);
        $this->assertCount(ManagedFilesStamp::APPLIED_KEEP, $rec['applied']);
        $this->assertSame(end($fps), $rec['applied'][0]);
        $this->assertFalse(ManagedFilesStamp::isCurrent($rec, $fps[0]), 'the oldest has fallen off');
        $this->assertTrue(ManagedFilesStamp::isCurrent($rec, $fps[2]));
    }

    public function testAStampWrittenBeforeTheAppliedListStillReadsAndJunkIsDropped(): void
    {
        $file = ManagedFilesStamp::recordPath($this->dir, self::SITE_ID);
        @mkdir(dirname($file), 0777, true);
        file_put_contents($file, json_encode(array('version' => 1, 'fingerprint' => 'abc', 'state' => 'done')));
        $this->assertSame(array('abc'), ManagedFilesStamp::readRecord($this->dir, self::SITE_ID)['applied']);
        file_put_contents($file, json_encode(array(
            'version' => 1, 'fingerprint' => 'abc', 'state' => 'done',
            'applied' => array('abc', '../x', 7, 'def', 'def'),
        )));
        $this->assertSame(array('abc', 'def'), ManagedFilesStamp::readRecord($this->dir, self::SITE_ID)['applied']);
    }

    public function testFingerprintIsStableAndChangesWithTemplatesVersionAndCode(): void
    {
        file_put_contents($this->dir . '/a.txt', 'one');
        file_put_contents($this->dir . '/b.txt', 'two');
        $code = $this->dir . '/policy.php';
        file_put_contents($code, 'x');
        $fp = ManagedFilesStamp::computeFingerprint($this->dir, array('a.txt', 'b.txt'), '1.0.0', array($code));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $fp);
        $this->assertSame($fp, ManagedFilesStamp::computeFingerprint($this->dir, array('b.txt', 'a.txt', 'a.txt'), '1.0.0', array($code)));
        $this->assertNotSame($fp, ManagedFilesStamp::computeFingerprint($this->dir, array('a.txt', 'b.txt'), '1.0.1', array($code)));
        // the memoized form agrees with a fresh hash
        $this->assertSame($fp, ManagedFilesStamp::fingerprint($this->dir, array('a.txt', 'b.txt'), '1.0.0', array($code)));
        file_put_contents($this->dir . '/b.txt', 'three');
        touch($this->dir . '/b.txt', time() + 5);
        $fp2 = ManagedFilesStamp::computeFingerprint($this->dir, array('a.txt', 'b.txt'), '1.0.0', array($code));
        $this->assertNotSame($fp, $fp2);
        // a changed file is picked up by the memoized form too
        $this->assertSame($fp2, ManagedFilesStamp::fingerprint($this->dir, array('a.txt', 'b.txt'), '1.0.0', array($code)));
        file_put_contents($code, 'y');
        $this->assertNotSame($fp2, ManagedFilesStamp::computeFingerprint($this->dir, array('a.txt', 'b.txt'), '1.0.0', array($code)));
    }

    public function testFingerprintMatchesTheNodejsAlgorithmForKnownInputs(): void
    {
        // same inputs as the haxcms-nodejs vector; both backends must agree
        file_put_contents($this->dir . '/a.txt', 'one');
        file_put_contents($this->dir . '/managedFiles.code', 'policy');
        $fp = ManagedFilesStamp::computeFingerprint(
            $this->dir,
            array('a.txt', 'missing.txt'),
            '26.12.1',
            array($this->dir . '/managedFiles.code')
        );
        $this->assertSame('e27cfba2668b76278b990641387dcf196bf12e16e17e03e078a197631f6bcc07', $fp);
    }
}
