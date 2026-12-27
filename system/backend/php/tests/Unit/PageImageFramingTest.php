<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestDox;
require_once __DIR__ . '/OperationsTestHaxcms.php';
include_once dirname(__DIR__, 2) . '/lib/ImageFraming.php';
include_once dirname(__DIR__, 2) . '/lib/PageImageCuts.php';

/**
 * Framed photos outside page content (haxtheweb/issues#2976,
 * haxtheweb/issues#3408):
 * - a ddd-hero in a site-scope record (a region) is cut when the record is
 *   saved, and by the rebuild, like one in a page;
 * - a page image framed by hand (page-break image-framing, stored as
 *   metadata.imageFraming and shown by site-active-media-banner) is cut by
 *   saveNode and the rebuild;
 * - reframing a photo never removes cuts a region record or a page image
 *   still uses.
 * Parity mirror of haxcms-nodejs test/unit/page-image-framing.test.cjs.
 */
class PageImageFramingTest extends TestCase
{
    const RECT = array('x' => 0.12, 'y' => 0, 'w' => 0.763, 'h' => 1);
    const NEXT = array('x' => 0.2, 'y' => 0, 'w' => 0.6, 'h' => 1);
    // the framing as both backends store it
    const FRAMING = '{"sm":{"x":0.12,"y":0,"w":0.763,"h":1}}';

    private $base;
    private $site;
    private $savedHaxcms;
    private $savedServerSoftware;

    protected function setUp(): void
    {
        if (!function_exists('imagecreatetruecolor')) {
            $this->markTestSkipped('GD is not available');
        }
        $this->base = sys_get_temp_dir() . '/page-image-framing-' . bin2hex(random_bytes(6));
        $this->site = $this->base . '/sites/demo';
        mkdir($this->site . '/files', 0755, true);
        mkdir($this->site . '/pages/home', 0755, true);
        $img = imagecreatetruecolor(1600, 900);
        imagefill($img, 0, 0, imagecolorallocate($img, 0x33, 0x66, 0x99));
        imagejpeg($img, $this->site . '/files/hero.jpg');
        $this->writeManifest(array());
    }

    protected function tearDown(): void
    {
        if ($this->savedHaxcms !== null) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
            $this->savedHaxcms = null;
        }
        if ($this->savedServerSoftware !== null) {
            $_SERVER['SERVER_SOFTWARE'] = $this->savedServerSoftware;
            $this->savedServerSoftware = null;
        }
        if ($this->base) {
            $this->rrmdir($this->base);
        }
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

    private function writeManifest(array $items): void
    {
        file_put_contents($this->site . '/site.json', json_encode(array(
            'id' => '3c2f6a1e-8b7d-4e55-9f0a-5d1b2c3e4f60',
            'metadata' => array('site' => new stdClass(), 'theme' => new stdClass()),
            'items' => $items,
        )));
    }

    private function has(string $location): bool
    {
        return file_exists($this->site . '/' . $location);
    }

    private function hero(array $framing): string
    {
        return "<ddd-hero source=\"files/hero.jpg\" framing='" . json_encode($framing) . "'></ddd-hero>";
    }

    private function regions(): JosIndexStorage
    {
        $site = new stdClass();
        $site->siteDirectory = $this->site;
        $site->manifest = new stdClass();
        $site->manifest->id = '3c2f6a1e-8b7d-4e55-9f0a-5d1b2c3e4f60';
        $registry = new EntityRegistry($site);
        return new JosIndexStorage($registry->getDefinition('region'), array(
            'site' => $site,
            'systemDirectory' => $this->base . '/_config',
        ));
    }

    private function region(string $id, string $content): array
    {
        return array(
            'id' => $id,
            'title' => 'Hero',
            'content' => $content,
            'metadata' => array('region' => 'contentTop', 'visibility' => 'everywhere'),
        );
    }

    #[TestDox('page image framing: only a still image under files/ with a well-formed framing')]
    public function testFramingPhotosOfPage(): void
    {
        $this->assertSame(
            array(array('source' => 'files/hero.jpg', 'framing' => self::FRAMING)),
            ImageFraming::framingPhotosOfPage(array('image' => 'files/hero.jpg', 'imageFraming' => self::FRAMING))
        );
        $this->assertSame(
            array(array('source' => 'files/hero.jpg', 'framing' => self::FRAMING)),
            ImageFraming::framingPhotosOfPage((object) array('image' => 'files/hero.jpg', 'imageFraming' => self::FRAMING))
        );
        $this->assertSame(array(), ImageFraming::framingPhotosOfPage(array('image' => 'files/hero.jpg')));
        $this->assertSame(array(), ImageFraming::framingPhotosOfPage(array('image' => 'https://example.com/a.jpg', 'imageFraming' => self::FRAMING)));
        $this->assertSame(array(), ImageFraming::framingPhotosOfPage(array('image' => 'files/hero.jpg', 'imageFraming' => '{bad')));
        $this->assertSame(array(), ImageFraming::framingPhotosOfPage(null));
        // sizes in order, unknown sizes and rects outside the photo dropped,
        // numbers written the way haxcms-nodejs writes them
        $this->assertSame(
            '{"sm":{"x":0.12,"y":0,"w":0.763,"h":1},"xl":{"x":0.12,"y":0,"w":0.763,"h":1}}',
            ImageFraming::serializeFraming(json_encode(array(
                'xl' => self::RECT,
                'sm' => self::RECT,
                'zz' => self::RECT,
                'md' => array('x' => 0.9, 'y' => 0, 'w' => 0.5, 'h' => 1),
            )))
        );
        $this->assertSame('', ImageFraming::serializeFraming(''));
        $this->assertSame('', ImageFraming::serializeFraming(null));
    }

    #[TestDox('cutPageImageFraming cuts the page image framing and its width variants')]
    public function testCutPageImageFraming(): void
    {
        $sm600 = ImageFraming::framingCutUrl('files/hero.jpg', 'sm', self::RECT, 600);
        $written = PageImageCuts::cutPageImageFraming($this->site, array('image' => 'files/hero.jpg', 'imageFraming' => self::FRAMING));
        $this->assertContains($sm600, $written);
        $this->assertContains(ImageFraming::framingFullUrl('files/hero.jpg', 1920), $written);
        $this->assertTrue($this->has($sm600));
        $this->assertSame(array(), PageImageCuts::cutPageImageFraming($this->site, array('image' => 'files/hero.jpg')));
        $this->assertSame(array(), PageImageCuts::cutPageImageFraming(null, array()));
    }

    #[TestDox('saving a region record at site scope cuts its framed photos')]
    public function testRegionRecordSaveCuts(): void
    {
        $this->regions()->put($this->region('hero', $this->hero(array('sm' => self::RECT))), array('scope' => 'site'));
        $this->assertTrue($this->has(ImageFraming::framingCutUrl('files/hero.jpg', 'sm', self::RECT, 600)));
        $this->assertTrue($this->has(ImageFraming::framingFullUrl('files/hero.jpg', 1920)));
    }

    #[TestDox('a region record whose photo cannot be cut is still saved')]
    public function testRegionRecordWithMissingPhotoIsSaved(): void
    {
        $saved = $this->regions()->put(
            $this->region('hero', "<ddd-hero source=\"files/missing.jpg\" framing='{\"sm\":{\"x\":0,\"y\":0,\"w\":0.5,\"h\":1}}'></ddd-hero>"),
            array('scope' => 'site')
        );
        $this->assertSame('hero', $saved['id']);
        $this->assertDirectoryDoesNotExist($this->site . '/files/haxcms-managed/framing');
    }

    #[TestDox('the rebuild cuts region records and page images framed in metadata')]
    public function testRebuildCutsRecordsAndPageImages(): void
    {
        mkdir($this->site . '/_config/regions', 0755, true);
        file_put_contents($this->site . '/_config/regions/hero.html', $this->hero(array('md' => self::NEXT)));
        file_put_contents($this->site . '/pages/home/index.html', '');
        $item = array(
            'id' => 'item-1',
            'location' => 'pages/home/index.html',
            'metadata' => array('image' => 'files/hero.jpg', 'imageFraming' => self::FRAMING),
        );
        $this->writeManifest(array($item));
        $result = PageImageCuts::rebuild($this->site, array(json_decode(json_encode($item))));
        $this->assertSame(1, $result['records']);
        $this->assertTrue($this->has(ImageFraming::framingCutUrl('files/hero.jpg', 'sm', self::RECT, 600)), 'page image cut');
        $this->assertTrue($this->has(ImageFraming::framingCutUrl('files/hero.jpg', 'md', self::NEXT, 900)), 'region record cut');
    }

    #[TestDox('reframing a page keeps the cuts a region record or a page image still uses')]
    public function testReframingKeepsCutsInUseElsewhere(): void
    {
        $region = array('x' => 0, 'y' => 0, 'w' => 0.5, 'h' => 1);
        $image = array('x' => 0.3, 'y' => 0, 'w' => 0.5, 'h' => 1);
        $this->regions()->put($this->region('hero', $this->hero(array('md' => $region))), array('scope' => 'site'));
        $regionCut = ImageFraming::framingCutUrl('files/hero.jpg', 'md', $region, 900);
        $metadata = array('image' => 'files/hero.jpg', 'imageFraming' => json_encode(array('lg' => $image)));
        $this->writeManifest(array(array('id' => 'item-1', 'location' => 'pages/home/index.html', 'metadata' => $metadata)));
        PageImageCuts::cutPageImageFraming($this->site, $metadata);
        $imageCut = ImageFraming::framingCutUrl('files/hero.jpg', 'lg', $image, 1440);
        $this->assertTrue($this->has($regionCut));
        $this->assertTrue($this->has($imageCut));
        // a page frames the same photo, then reframes it
        $page = $this->site . '/pages/home/index.html';
        file_put_contents($page, $this->hero(array('sm' => self::RECT)));
        ImageFraming::cutFramings($this->site, $this->hero(array('sm' => self::RECT)));
        file_put_contents($page, $this->hero(array('sm' => self::NEXT)));
        ImageFraming::cutFramings($this->site, $this->hero(array('sm' => self::NEXT)));
        $this->assertFalse($this->has(ImageFraming::framingCutUrl('files/hero.jpg', 'sm', self::RECT, 600)), "the page's old cut is removed");
        $this->assertTrue($this->has($regionCut), "the region record's cut stays");
        $this->assertTrue($this->has($imageCut), "the page image's cut stays");
    }

    #[TestDox('saveNode stores the page image framing and cuts it')]
    public function testSaveNodeStoresImageFraming(): void
    {
        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        if (isset($_SERVER['SERVER_SOFTWARE'])) {
            $this->savedServerSoftware = $_SERVER['SERVER_SOFTWARE'];
        }
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        // the site has to sit under HAXCMS_ROOT for pageImageCutsDirectory()
        $dirName = 'fixtures_page_image_framing_' . uniqid();
        $root = HAXCMS_ROOT . '/' . $dirName;
        $this->rrmdir($this->base);
        $this->base = $root;
        $this->site = $root . '/framing-site';
        mkdir($this->site . '/pages', 0777, true);
        mkdir($this->site . '/files', 0777, true);
        $img = imagecreatetruecolor(1600, 900);
        imagefill($img, 0, 0, imagecolorallocate($img, 0x33, 0x66, 0x99));
        imagejpeg($img, $this->site . '/files/hero.jpg');
        $haxcms = new PageImageFramingTestHaxcms();
        $haxcms->configDirectory = $root . '/_config';
        mkdir($haxcms->configDirectory, 0777, true);
        $haxcms->validRequestToken = true;
        $haxcms->sitesDirectory = $dirName;
        $GLOBALS['HAXCMS'] = $haxcms;
        file_put_contents($this->site . '/site.json', json_encode(array(
            'id' => 'site-uuid',
            'title' => 'Framing Site',
            'author' => '',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => array('site' => array('name' => 'framing-site'), 'platform' => array('features' => new stdClass())),
            'items' => array(),
        ), JSON_PRETTY_PRINT));
        $ops = new Operations();
        $call = function (string $method, array $params, array $raw = array()) use ($ops, $haxcms, $root) {
            $ops->params = array_merge(array('site_token' => 'good', 'site' => array('name' => 'framing-site')), $params);
            $ops->rawParams = $raw;
            $site = new PageImageFramingTestSite();
            $site->load($root, '/', 'framing-site');
            $haxcms->loadedSite = $site;
            return $ops->$method();
        };
        $result = $call('saveOutline', array(), array('items' => array(
            array('id' => 'a', 'title' => 'Home', 'parent' => null, 'indent' => 0, 'order' => 0, 'metadata' => array(), 'contents' => '<p>Body</p>', 'new' => true),
        )));
        $id = ((array) $result['idMap'])['a'];
        $item = function () use ($id) {
            foreach (json_decode(file_get_contents($this->site . '/site.json'))->items as $i) {
                if ($i->id === $id) {
                    return $i;
                }
            }
            return null;
        };
        // the editor writes attribute values entity-encoded, in double quotes
        $save = function (array $attributes) use ($call, $id) {
            $attrs = '';
            foreach ($attributes as $k => $v) {
                $attrs .= ' ' . $k . '="' . str_replace('"', '&quot;', $v) . '"';
            }
            return $call('saveNode', array('node' => array(
                'id' => $id,
                'body' => '<page-break title="Home" item-id="' . $id . '"' . $attrs . '></page-break><p>Body</p>',
            )));
        };
        $save(array('image' => 'files/hero.jpg', 'image-framing' => json_encode(array('zz' => self::RECT, 'sm' => self::RECT))));
        $this->assertSame(self::FRAMING, $item()->metadata->imageFraming, 'cleaned and kept');
        $this->assertTrue($this->has(ImageFraming::framingCutUrl('files/hero.jpg', 'sm', self::RECT, 600)));
        // the same save records the image's size (haxtheweb/issues#3578)
        $this->assertSame('files/hero.jpg', $item()->metadata->imageInfo->image);
        $this->assertSame(1600, $item()->metadata->imageInfo->width);
        $this->assertSame(900, $item()->metadata->imageInfo->height);
        // a framing that frames nothing is dropped
        $save(array('image' => 'files/hero.jpg', 'image-framing' => '{nope'));
        $this->assertFalse(property_exists($item()->metadata, 'imageFraming'));
        // no image, no framing
        $save(array('image' => 'files/hero.jpg', 'image-framing' => self::FRAMING));
        $this->assertSame(self::FRAMING, $item()->metadata->imageFraming);
        $save(array('image-framing' => self::FRAMING));
        $this->assertFalse(property_exists($item()->metadata, 'image'));
        $this->assertFalse(property_exists($item()->metadata, 'imageInfo'));
        $this->assertFalse(property_exists($item()->metadata, 'imageFraming'));
    }
}

class PageImageFramingTestHaxcms extends OperationsTestHaxcms
{
    public $outlineSchema;

    public function __construct()
    {
        parent::__construct();
        $this->outlineSchema = new JSONOutlineSchema();
    }

    /** the real parser: these tests are about the attributes it reads */
    public function pageBreakParser($body)
    {
        $real = (new ReflectionClass('HAXCMS'))->newInstanceWithoutConstructor();
        return $real->pageBreakParser($body);
    }
}

/** HAXCMSSite double: skips git, feeds and managed-file rebuilds. */
class PageImageFramingTestSite extends HAXCMSSite
{
    public function gitCommit($msg = 'Committed changes')
    {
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
