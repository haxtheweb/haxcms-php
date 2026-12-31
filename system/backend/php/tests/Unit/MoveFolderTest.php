<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/MoveFolder.php';
require_once __DIR__ . '/FaultInjectionFileWrapper.php';

/**
 * Archiving and restoring a site when _sites and _archived are on different
 * filesystems, as in the Docker image, where each is a volume
 * (lib/MoveFolder.php). rename() refuses to take a folder across; here it is
 * made to, the first time it is asked. Mirrors haxcms-nodejs test/unit/move-folder.test.cjs.
 */
class MoveFolderTest extends TestCase
{
    private $root = '';
    private $sites = '';
    private $archived = '';

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/haxcms_move_' . bin2hex(random_bytes(5));
        $this->sites = $this->root . '/_sites';
        $this->archived = $this->root . '/_archived';
        mkdir($this->sites, 0777, true);
        mkdir($this->archived);
        $from = $this->sites . '/old';
        mkdir($from . '/pages/one', 0777, true);
        file_put_contents($from . '/site.json', '{"title":"old"}');
        file_put_contents($from . '/pages/one/index.html', '<p>one</p>');
        file_put_contents($from . '/.gitignore', 'x');
        symlink('../../elsewhere', $from . '/build');
        touch($from . '/site.json', 1577934245);
    }

    protected function tearDown(): void
    {
        FaultInjectionFileWrapper::uninstall();
        $this->remove($this->root);
    }

    private function remove($path)
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path), array('.', '..')) as $name) {
                $this->remove($path . '/' . $name);
            }
            rmdir($path);
        }
        else {
            unlink($path);
        }
    }

    private function names($dir)
    {
        return array_values(array_diff(scandir($dir), array('.', '..')));
    }

    /** The first rename fails, with the label the warning carries. */
    private function firstRenameFails($errno, array $more = array())
    {
        $calls = 0;
        FaultInjectionFileWrapper::install(array_merge(array(array(
            'op' => 'rename',
            'errno' => $errno,
            'match' => function () use (&$calls) {
                return $calls++ === 0;
            },
        )), $more));
    }

    public function testMovesEverythingAcrossLinksAsLinksAndLeavesNothingBehind(): void
    {
        $this->firstRenameFails('EXDEV');
        $moved = MoveFolder::move($this->sites . '/old', $this->archived . '/old');
        FaultInjectionFileWrapper::uninstall();
        clearstatcache();
        $this->assertTrue($moved);
        $to = $this->archived . '/old';
        $this->assertSame('<p>one</p>', file_get_contents($to . '/pages/one/index.html'));
        $this->assertFileExists($to . '/.gitignore');
        $this->assertSame('../../elsewhere', readlink($to . '/build'));
        $this->assertSame(1577934245, filemtime($to . '/site.json'));
        $this->assertSame(array(), $this->names($this->sites));
        $this->assertSame(array('old'), $this->names($this->archived));
    }

    public function testACopyThatFailsLeavesTheOriginalAndNoPartialCopy(): void
    {
        $archived = $this->archived;
        $this->firstRenameFails('EXDEV', array(array(
            'op' => 'write',
            'errno' => 'ENOSPC',
            'match' => function ($path) use ($archived) {
                return strpos($path, $archived) === 0 && basename($path) === 'index.html';
            },
        )));
        $moved = @MoveFolder::move($this->sites . '/old', $this->archived . '/old');
        FaultInjectionFileWrapper::uninstall();
        clearstatcache();
        $this->assertFalse($moved);
        $this->assertSame('<p>one</p>', file_get_contents($this->sites . '/old/pages/one/index.html'));
        $this->assertSame(array('old'), $this->names($this->sites));
        $this->assertSame(array(), $this->names($this->archived));
    }

    public function testAnyOtherRenameErrorIsNotAnsweredWithACopy(): void
    {
        $this->firstRenameFails('EACCES');
        $moved = MoveFolder::move($this->sites . '/old', $this->archived . '/old');
        FaultInjectionFileWrapper::uninstall();
        clearstatcache();
        $this->assertFalse($moved);
        $this->assertSame(array('old'), $this->names($this->sites));
        $this->assertSame(array(), $this->names($this->archived));
    }
}
