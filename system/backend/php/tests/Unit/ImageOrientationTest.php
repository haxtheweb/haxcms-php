<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/OperationsTestHaxcms.php';
require_once __DIR__ . '/../../lib/ImageOrientation.php';
require_once __DIR__ . '/../../lib/HAXCMSFile.php';

/**
 * A phone photo stays the right way up through an upload and every image
 * operation, though GD drops the EXIF data that says how to turn it
 * (haxtheweb/issues#3596).
 */
class ImageOrientationTest extends TestCase
{
    private $dir;
    private $savedHaxcms;

    protected function setUp(): void
    {
        $this->savedHaxcms = $GLOBALS['HAXCMS'] ?? null;
        $this->dir = sys_get_temp_dir() . '/haxcms_orientation_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/settings', 0777, true);
    }

    protected function tearDown(): void
    {
        $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        $all = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($all as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
    }

    /** a 60x40 JPEG, red on the left and blue on the right, with an EXIF orientation */
    private function photo($name, $orientation, $order = 'MM', $quality = 95)
    {
        $image = imagecreatetruecolor(60, 40);
        imagefilledrectangle($image, 0, 0, 29, 39, 0xdc0000);
        imagefilledrectangle($image, 30, 0, 59, 39, 0x0000dc);
        ob_start();
        imagejpeg($image, null, $quality);
        $jpeg = ob_get_clean();
        if ($orientation !== null) {
            list($s, $l) = $order === 'MM' ? array('n', 'N') : array('v', 'V');
            $exif = "Exif\0\0" . $order . pack($s, 42) . pack($l, 8) . pack($s, 1) .
                pack($s, 0x0112) . pack($s, 3) . pack($l, 1) . pack($s, $orientation) . "\0\0" . pack($l, 0);
            $jpeg = substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2);
        }
        file_put_contents($this->dir . '/' . $name, $jpeg);
        return $this->dir . '/' . $name;
    }

    /** where the red half of the saved photo is */
    private function redSide($path)
    {
        clearstatcache();
        $image = imagecreatefromjpeg($path);
        $w = imagesx($image);
        $h = imagesy($image);
        $red = function ($x, $y) use ($image) {
            $c = imagecolorat($image, $x, $y);
            return (($c >> 16) & 255) > ($c & 255);
        };
        if ($w > $h) {
            return $red(intdiv($w, 8), intdiv($h, 2)) ? 'left' : 'right';
        }
        return $red(intdiv($w, 2), intdiv($h, 8)) ? 'top' : 'bottom';
    }

    public static function orientations()
    {
        return array(
            array(1, 'left'), array(2, 'right'), array(3, 'right'), array(4, 'left'),
            array(5, 'top'), array(6, 'top'), array(7, 'bottom'), array(8, 'bottom'),
        );
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('orientations')]
    public function testReadsAndAppliesEveryOrientationInBothByteOrders($orientation, $side)
    {
        foreach (array('MM', 'II') as $order) {
            $path = $this->photo('o.jpg', $orientation, $order);
            $this->assertSame($orientation, ImageOrientation::ofFile($path));
            $upright = ImageOrientation::upright(imagecreatefromjpeg($path), $orientation);
            imagejpeg($upright, $this->dir . '/out.jpg', 95);
            $this->assertSame($side, $this->redSide($this->dir . '/out.jpg'));
        }
    }

    public function testAnythingElseIsAlreadyUpright()
    {
        $this->assertSame(1, ImageOrientation::ofFile($this->photo('plain.jpg', null)));
        $this->assertSame(1, ImageOrientation::ofFile($this->photo('bad.jpg', 99)));
        $this->assertSame(1, ImageOrientation::ofFile($this->dir . '/missing.jpg'));
        $this->assertSame(1, ImageOrientation::ofBytes("\xff\xd8\xff\xe1\x00\x0aExif\0\0MM"));
        $this->assertSame(1, ImageOrientation::ofBytes("\xff\xd8\xff\xff\xff\xe1\x00\x00"));
        $this->assertSame(1, ImageOrientation::ofBytes('not a jpeg'));
        $this->assertFalse(ImageOrientation::hasMetadata($this->photo('plain.jpg', null)));
        $this->assertTrue(ImageOrientation::hasMetadata($this->photo('six.jpg', 6)));
    }

    public function testEveryOperationKeepsAPhonePhotoUpright()
    {
        $ops = new Operations();
        $calls = array(
            'compressImageInPlaceFile' => array(array(30), 'top'),
            'scaleImageInPlaceFile' => array(array(20, 30, 90), 'top'),
            // a quarter turn clockwise from the way it is shown
            'rotateImageInPlaceFile' => array(array(90), 'right'),
        );
        foreach ($calls as $method => list($args, $side)) {
            $path = $this->photo('op.jpg', 6);
            $result = (new ReflectionMethod('Operations', $method))->invokeArgs($ops, array_merge(array($path), $args));
            $this->assertTrue($result['success'], $method);
            $this->assertSame($side, $this->redSide($path), $method);
        }
        $path = $this->photo('op.jpg', 6);
        $convert = new ReflectionMethod('Operations', 'convertImageToJpgFile');
        $this->assertTrue($convert->invoke($ops, $path, $path, 'none', 90)['success']);
        $this->assertSame('top', $this->redSide($path));
    }

    public function testResizedImagesAreUpright()
    {
        $image = (new HAXCMSImageResize($this->photo('r.jpg', 8)))->getSourceImage();
        $this->assertSame(array(40, 60), array(imagesx($image), imagesy($image)));
    }

    public function testTheUploadQualityTurnsAPhotoUprightAndNeverGrowsAPlainOne()
    {
        $GLOBALS['HAXCMS'] = new OperationsTestHaxcms();
        $GLOBALS['HAXCMS']->configDirectory = $this->dir;
        file_put_contents($this->dir . '/settings/media.json', '{"jpegQuality": 90}');
        $apply = new ReflectionMethod('HAXCMSFile', 'applyConfiguredJpegUploadQuality');

        $path = $this->photo('phone.jpg', 6, 'MM', 30);
        $this->assertTrue($apply->invoke(new HAXCMSFile(), $path));
        $this->assertSame('top', $this->redSide($path));
        // rewritten though it grew: its metadata may hold a location
        $this->assertFalse(ImageOrientation::hasMetadata($path));

        $path = $this->photo('small.jpg', null, 'MM', 30);
        $before = file_get_contents($path);
        $this->assertFalse($apply->invoke(new HAXCMSFile(), $path));
        $this->assertSame($before, file_get_contents($path));

        $path = $this->photo('large.jpg', null, 'MM', 100);
        $size = filesize($path);
        $this->assertTrue($apply->invoke(new HAXCMSFile(), $path));
        clearstatcache();
        $this->assertLessThan($size, filesize($path));
        $this->assertSame(array(), glob($this->dir . '/*.jpeg-quality-*'));
    }
}
