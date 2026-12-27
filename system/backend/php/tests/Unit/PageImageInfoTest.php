<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

include_once dirname(__DIR__, 2) . '/lib/PageImageInfo.php';

/**
 * A page image's size and small copy (metadata.imageInfo,
 * haxtheweb/issues#3578). Parity mirror of haxcms-nodejs
 * test/unit/page-image-info.test.cjs: the same cases, sizes and file names.
 */
class PageImageInfoTest extends TestCase
{
    // golden: both backends name the copy of files/big.jpg this
    const SMALL = 'files/haxcms-managed/simple-img/big-e997466c.jpg';

    private $site;

    protected function setUp(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD is not available');
        }
        $this->site = sys_get_temp_dir() . '/page-image-info-' . bin2hex(random_bytes(6));
        mkdir($this->site . '/files', 0755, true);
        mkdir($this->site . '/pages/home', 0755, true);
        $this->photo('big.jpg', 2400, 1600);
    }

    protected function tearDown(): void
    {
        if ($this->site) {
            exec('rm -rf ' . escapeshellarg($this->site));
        }
    }

    /** noise, so the original is heavier than its copy as a photo is */
    private function photo(string $name, int $width, int $height, bool $alpha = false): void
    {
        $img = imagecreatetruecolor($width, $height);
        mt_srand(7);
        for ($i = 0; $i < 4000; $i++) {
            $color = imagecolorallocate($img, mt_rand(0, 255), mt_rand(0, 255), mt_rand(0, 255));
            imagefilledrectangle($img, $x = mt_rand(0, $width), $y = mt_rand(0, $height), $x + 30, $y + 30, $color);
        }
        $file = $this->site . '/files/' . $name;
        if (substr($name, -4) === '.png') {
            imagesavealpha($img, $alpha);
            imagepng($img, $file);
        } elseif (substr($name, -5) === '.webp') {
            imagewebp($img, $file, 90);
        } else {
            imagejpeg($img, $file, 95);
        }
    }

    private function meta(array $values): stdClass
    {
        return json_decode(json_encode((object) $values));
    }

    private function info(stdClass $metadata): ?array
    {
        return isset($metadata->imageInfo) ? json_decode(json_encode($metadata->imageInfo), true) : null;
    }

    public function testRecordsTheSizeAndASmallCopyThatIsThere(): void
    {
        $metadata = $this->meta(array('image' => 'files/big.jpg'));
        $this->assertTrue(PageImageInfo::describe($this->site, $metadata));
        $this->assertSame(
            array('image' => 'files/big.jpg', 'width' => 2400, 'height' => 1600, 'small' => self::SMALL),
            $this->info($metadata)
        );
        $size = getimagesize($this->site . '/' . self::SMALL);
        $this->assertSame(array(1200, 800), array($size[0], $size[1]));
        // saving again changes nothing
        $this->assertFalse(PageImageInfo::describe($this->site, $metadata));
    }

    public function testASmallImageGetsNoCopy(): void
    {
        $this->photo('little.jpg', 600, 400);
        $metadata = $this->meta(array('image' => 'files/little.jpg'));
        PageImageInfo::describe($this->site, $metadata);
        $this->assertSame(array('image' => 'files/little.jpg', 'width' => 600, 'height' => 400), $this->info($metadata));
    }

    public function testATurnedPhotoIsMeasuredAsItDisplays(): void
    {
        if (!function_exists('exif_read_data')) {
            $this->markTestSkipped('exif is not available');
        }
        $this->photo('phone.jpg', 600, 400);
        $file = $this->site . '/files/phone.jpg';
        // an EXIF block that says orientation 6 (turned a quarter)
        $tiff = "MM\x00\x2a\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00\x00\x00\x00\x00";
        $exif = "Exif\x00\x00" . $tiff;
        $jpeg = file_get_contents($file);
        file_put_contents($file, substr($jpeg, 0, 2) . "\xff\xe1" . pack('n', strlen($exif) + 2) . $exif . substr($jpeg, 2));
        $metadata = $this->meta(array('image' => 'files/phone.jpg'));
        PageImageInfo::describe($this->site, $metadata);
        $this->assertSame(array('image' => 'files/phone.jpg', 'width' => 400, 'height' => 600), $this->info($metadata));
    }

    public function testAnImageThatMayBeSeeThroughGetsNoCopy(): void
    {
        $this->photo('clear.png', 2000, 1000, true);
        $this->photo('solid.webp', 2000, 1000);
        $clear = $this->meta(array('image' => 'files/clear.png'));
        PageImageInfo::describe($this->site, $clear);
        $this->assertSame(array('image' => 'files/clear.png', 'width' => 2000, 'height' => 1000), $this->info($clear));
        $this->assertFalse(PageImageInfo::maybeTransparent($this->site . '/files/solid.webp', 'webp'));
        $this->assertTrue(PageImageInfo::maybeTransparent($this->site . '/files/missing.png', 'png'));
        $this->assertTrue(PageImageInfo::maybeTransparent($this->site . '/files/any.gif', 'gif'));
    }

    public static function notDescribed(): array
    {
        return array(
            'no image' => array(null),
            'another host' => array('https://example.com/a.jpg'),
            'missing' => array('files/gone.jpg'),
            'outside the site' => array('files/../../etc/passwd.jpg'),
            'a managed file' => array('files/haxcms-managed/simple-img/a.jpg'),
            'a query string' => array('files/big.jpg?v=2'),
            'not a string' => array(array('files/big.jpg')),
        );
    }

    #[DataProvider('notDescribed')]
    public function testAnythingElseLosesAnOldRecordAndKeepsTheImage($image): void
    {
        $metadata = $this->meta(array('image' => $image, 'imageInfo' => array('image' => 'files/old.jpg', 'width' => 1, 'height' => 1, 'small' => 'https://example.com/x.jpg')));
        $this->assertTrue(PageImageInfo::describe($this->site, $metadata));
        $this->assertNull($this->info($metadata));
        $this->assertEquals($image, $metadata->image);
    }

    public function testAFileThatIsNotTheImageItSaysIsNotDescribed(): void
    {
        file_put_contents($this->site . '/files/fake.jpg', '<?php echo 1;');
        $metadata = $this->meta(array('image' => 'files/fake.jpg'));
        $this->assertFalse(PageImageInfo::describe($this->site, $metadata));
        $this->assertNull($this->info($metadata));
    }

    public function testAPhotoReplacedUnderItsNameGetsANewCopy(): void
    {
        $metadata = $this->meta(array('image' => 'files/big.jpg'));
        PageImageInfo::describe($this->site, $metadata);
        touch($this->site . '/' . self::SMALL, time() - 100);
        $this->photo('big.jpg', 1600, 2400);
        PageImageInfo::describe($this->site, $metadata);
        $this->assertSame(2400, $metadata->imageInfo->height);
        clearstatcache();
        $size = getimagesize($this->site . '/' . self::SMALL);
        $this->assertSame(array(533, 800), array($size[0], $size[1]));
    }

    public function testNoTimeLeftStillRecordsTheSize(): void
    {
        $items = array((object) array('metadata' => $this->meta(array('image' => 'files/big.jpg'))), (object) array('metadata' => new stdClass()), null);
        $this->assertSame(1, PageImageInfo::describeAll($this->site, $items, 0));
        $this->assertSame(array('image' => 'files/big.jpg', 'width' => 2400, 'height' => 1600), $this->info($items[0]->metadata));
    }

    // the cleanup after a page's own simple-img copies must not take these
    public function testCleaningKeepsACopyAPageImageUses(): void
    {
        $metadata = $this->meta(array('image' => 'files/big.jpg'));
        PageImageInfo::describe($this->site, $metadata);
        file_put_contents($this->site . '/site.json', json_encode(array('items' => array(array('metadata' => $metadata)))));
        $html = '<simple-img src="files/big.jpg" width="300" height="200"></simple-img>';
        file_put_contents($this->site . '/pages/home/index.html', $html);
        $this->assertCount(1, SimpleImgVariants::cut($this->site, $html));
        $this->assertFileExists($this->site . '/' . self::SMALL);
        // once no page uses it, it goes
        file_put_contents($this->site . '/site.json', '{"items":[]}');
        $this->assertSame(array(self::SMALL), SimpleImgVariants::clean($this->site, array('big')));
        // and with a site.json that can't be read, nothing is removed
        PageImageInfo::describe($this->site, $metadata);
        file_put_contents($this->site . '/site.json', '{broken');
        $this->assertSame(array(), SimpleImgVariants::clean($this->site, array('big')));
        $this->assertFileExists($this->site . '/' . self::SMALL);
    }
}
