<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * convertHaxcmsToSite from an uploaded HAXcms site zip (haxtheweb/issues#3405).
 * PHP twin of haxcms-nodejs test/unit/convert-haxcms-zip-to-site.test.cjs:
 * the zip path gives the URL import's result (items with contents, files
 * staged under the bulk-import root), refuses anything that is not a HAX
 * site outline, never reads outside the folder that holds site.json, and
 * answers only while site zip import is on.
 */
require_once __DIR__ . '/../../lib/systemRoutes/v1/imports/convertHaxcmsToSite.php';
require_once __DIR__ . '/../../lib/KitConfig.php';

class ConvertHaxcmsZipToSiteTest extends TestCase
{
    private $savedHaxcms;
    private $savedFiles;
    private $savedEnv;
    private $tmpBase;

    private const SITE_JSON = array(
        'title' => 'My 90s page',
        'description' => 'Under construction',
        'metadata' => array(
            'site' => array('name' => 'my-90s-page'),
            'theme' => array('element' => 'clean-one'),
        ),
        'items' => array(
            array(
                'id' => 'item-1',
                'title' => 'Home',
                'location' => 'pages/home/index.html',
                'parent' => null,
                'indent' => 0,
                'order' => 0,
                'metadata' => array(
                    'files' => array(
                        array('url' => 'files/guestbook.gif'),
                        array('url' => 'files/missing.png'),
                    ),
                ),
            ),
        ),
    );

    protected function setUp(): void
    {
        $this->savedHaxcms = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        $this->savedFiles = $_FILES;
        $this->savedEnv = getenv('HAXCMS_SITE_ZIP_IMPORT');
        // off unless turned on: these tests turn it on and check the off
        // answer on its own
        putenv('HAXCMS_SITE_ZIP_IMPORT=true');
        $this->tmpBase = sys_get_temp_dir() . '/haxcms_zip_test_' . uniqid();
        mkdir($this->tmpBase, 0755, true);
        $mock = new stdClass();
        $mock->configDirectory = $this->tmpBase . '/config';
        $GLOBALS['HAXCMS'] = $mock;
    }

    protected function tearDown(): void
    {
        $_FILES = $this->savedFiles;
        putenv($this->savedEnv === false ? 'HAXCMS_SITE_ZIP_IMPORT' : 'HAXCMS_SITE_ZIP_IMPORT=' . $this->savedEnv);
        if ($this->savedHaxcms !== null) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        $this->rrmdir($this->tmpBase);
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
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function makeZip(string $prefix, ?array $siteJson = null, ?callable $extra = null): string
    {
        $path = $this->tmpBase . '/upload-' . uniqid() . '.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString($prefix . 'site.json', json_encode($siteJson === null ? self::SITE_JSON : $siteJson));
        $zip->addFromString($prefix . 'pages/home/index.html', '<p>Welcome to my homepage</p>');
        $zip->addFromString($prefix . 'files/guestbook.gif', 'GIF89a-fake');
        $zip->addFromString($prefix . 'custom/build/custom.es6.js', '// custom comment script here');
        $zip->addFromString('outside.html', '<p>outside the site folder</p>');
        if ($extra !== null) {
            $extra($zip);
        }
        $zip->close();
        return $path;
    }

    private function importZip(string $path): array
    {
        $_FILES = array('file' => array('name' => 'site.zip', 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)));
        $context = new stdClass();
        $context->apiBasePath = '/system/api';
        $context->routeSuffix = '';
        $context->body = array();
        ob_start();
        haxcmsImportConvertHaxcmsToSite($context);
        return json_decode(ob_get_clean(), true);
    }

    public static function provideRoots(): array
    {
        return array('at the top' => array(''), 'inside a folder' => array('my-90s-page/'));
    }

    #[DataProvider('provideRoots')]
    public function testSiteZipImportsLikeTheUrlImport(string $prefix): void
    {
        $response = $this->importZip($this->makeZip($prefix));
        $this->assertSame(200, $response['status']);
        $data = $response['data'];
        $this->assertSame('my-90s-page', $data['filename']);
        $this->assertSame(array('title' => 'My 90s page', 'description' => 'Under construction', 'theme' => 'clean-one'), $data['site']);
        $this->assertSame('<p>Welcome to my homepage</p>', $data['items'][0]['contents']);
        $this->assertSame(array('files/guestbook.gif'), array_keys($data['files']));
        $staged = $data['files']['files/guestbook.gif'];
        $this->assertStringStartsWith($this->tmpBase . '/config/tmp/imports/', $staged);
        $this->assertSame('GIF89a-fake', file_get_contents($staged));
        // the untouched boilerplate custom build carries nothing
        $this->assertSame(array(), $data['siteFiles']);
    }

    public function testTheRedirectsTheSiteHadComeAsItsPagesOldAddresses(): void
    {
        $site = self::SITE_JSON;
        // a page says nothing about this itself: only the site's redirects do
        $site['items'][0]['oldAddresses'] = array('made-up');
        $response = $this->importZip($this->makeZip('my-90s-page/', $site, function ($zip) {
            $zip->addFromString('my-90s-page/_config/settings/redirects.json', json_encode(array('redirects' => array(
                array('from' => '2019/welcome', 'item' => 'item-1', 'source' => 'auto'),
                array('from' => '../out', 'item' => 'item-1', 'source' => 'auto'),
                array('from' => 'chat', 'url' => 'https://example.org/', 'source' => 'manual'),
                array('from' => 'gone', 'item' => 'item-9', 'source' => 'auto'),
                array('from' => 'hello', 'item' => 'item-1', 'source' => 'import'),
            ))));
        }));
        $this->assertSame(200, $response['status']);
        $this->assertSame(array('2019/welcome', 'hello'), $response['data']['items'][0]['oldAddresses']);
        $broken = $this->importZip($this->makeZip('', $site, function ($zip) {
            $zip->addFromString('_config/settings/redirects.json', '{');
        }));
        $this->assertSame(200, $broken['status']);
        $this->assertArrayNotHasKey('oldAddresses', $broken['data']['items'][0]);
    }

    public function testTheCustomBuildComesBackStagedInSiteFiles(): void
    {
        $response = $this->importZip($this->makeZip('', null, function ($zip) {
            $zip->addFromString('custom/build/custom.es6.js', 'export class GeoTheme {}');
        }));
        $this->assertSame(200, $response['status']);
        $staged = $response['data']['siteFiles']['custom/build/custom.es6.js'];
        $this->assertStringStartsWith($this->tmpBase . '/config/tmp/imports/', $staged);
        $this->assertSame('export class GeoTheme {}', file_get_contents($staged));
    }

    /**
     * A page saved since haxtheweb/issues#3043 lists its files as the ids of
     * files/files.json records; a page made by the CLI lists none.
     */
    public function testFilesComeByIdAndByWhatAPagesHtmlAndBannerName(): void
    {
        $siteJson = self::SITE_JSON;
        $siteJson['items'][0]['metadata'] = array(
            'files' => array('a1b2c3d4-0000-4000-8000-000000000001', 'not-in-the-index'),
            'image' => './files/banner.jpg',
        );
        $response = $this->importZip($this->makeZip('', $siteJson, function ($zip) {
            $zip->addFromString('pages/home/index.html', '<p>Hi</p><media-image source="files/photo.jpg"></media-image><a href="https://example.com/files/x.jpg">x</a>');
            $zip->addFromString('files/files.json', json_encode(array('data' => array('files' => array(
                array('uuid' => 'a1b2c3d4-0000-4000-8000-000000000001', 'path' => 'files/guestbook.gif'),
                array('uuid' => 'a1b2c3d4-0000-4000-8000-000000000002', 'path' => '../x'),
            )))));
            $zip->addFromString('files/photo.jpg', 'photo');
            $zip->addFromString('files/banner.jpg', 'banner');
            $zip->addFromString('files/unused.jpg', 'unused');
        }));
        $this->assertSame(200, $response['status'], json_encode($response));
        $keys = array_keys($response['data']['files']);
        sort($keys);
        $this->assertSame(array('files/banner.jpg', 'files/guestbook.gif', 'files/photo.jpg'), $keys);
    }

    public function testAPageMayListFilesAsIdsButNotAsBadValues(): void
    {
        $siteJson = self::SITE_JSON;
        $siteJson['items'][0]['metadata']['files'] = array('a1b2c3d4-0000-4000-8000-000000000001', array('url' => 'files/guestbook.gif'));
        $this->assertTrue(HAXCMSSiteZip::isSiteOutline($siteJson));
        foreach (array('', '../files/x', 'files/x.gif', array('url' => '../x'), 5) as $bad) {
            $siteJson['items'][0]['metadata']['files'] = array($bad);
            $this->assertFalse(HAXCMSSiteZip::isSiteOutline($siteJson), json_encode($bad));
        }
    }

    public function testASitesOwnThemeBringsItsSettingsFormAndTheFormsDefaults(): void
    {
        $siteJson = self::SITE_JSON;
        $siteJson['metadata']['theme'] = array(
            'element' => 'custom-geo-theme',
            'path' => './custom/build/custom.es6.js',
            'settings' => 'custom/geo-settings/settings.json',
        );
        $form = json_encode(array('configure' => array(array('property' => 'tagline', 'inputMethod' => 'textfield'))));
        $response = $this->importZip($this->makeZip('', $siteJson, function ($zip) use ($form) {
            $zip->addFromString('custom/build/custom.es6.js', 'export class GeoTheme {}');
            $zip->addFromString('custom/geo-settings/settings.json', $form);
            $zip->addFromString('custom/geo-settings/settings.defaults.json', '{"tagline":"Hello"}');
        }));
        $this->assertSame(200, $response['status'], json_encode($response));
        $data = $response['data'];
        $keys = array_keys($data['siteFiles']);
        sort($keys);
        $this->assertSame(array(
            'custom/build/custom.es6.js',
            'custom/geo-settings/settings.defaults.json',
            'custom/geo-settings/settings.json',
        ), $keys);
        $this->assertSame($form, file_get_contents($data['siteFiles']['custom/geo-settings/settings.json']));
        $this->assertSame(array('themeSettings' => array(
            'custom-geo-theme' => array('form' => 'custom/geo-settings/settings.json'),
        )), $data['config']);
    }

    public function testASettingsFormOutsideCustomOrForARegistryThemeDoesNotCome(): void
    {
        foreach (array(
            array('element' => 'custom-geo-theme', 'path' => './custom/build/custom.es6.js', 'settings' => 'geo-settings.json'),
            array('element' => 'clean-one', 'path' => '@haxtheweb/clean-one/clean-one.js', 'settings' => 'custom/geo-settings/settings.json'),
        ) as $theme) {
            $siteJson = self::SITE_JSON;
            $siteJson['metadata']['theme'] = $theme;
            $response = $this->importZip($this->makeZip('', $siteJson, function ($zip) {
                $zip->addFromString('geo-settings.json', '{}');
                $zip->addFromString('custom/geo-settings/settings.json', '{}');
            }));
            $this->assertSame(200, $response['status']);
            // makeZip's custom build is the untouched boilerplate, which
            // carries nothing: only the form could have come
            $this->assertSame(array(), $response['data']['siteFiles']);
            $this->assertNull($response['data']['config']);
        }
    }

    public function testSiteZipImportIsOffUnlessTheOperatorTurnsItOn(): void
    {
        putenv('HAXCMS_SITE_ZIP_IMPORT');
        $response = $this->importZip($this->makeZip(''));
        $this->assertSame(403, $response['status']);
        $this->assertSame('DISABLED', $response['data']['reason']);
        $this->assertSame('site-zip-import is disabled', $response['data']['error']);
        // config security.siteZipImport turns it on too
        $GLOBALS['HAXCMS']->config = new stdClass();
        $GLOBALS['HAXCMS']->config->security = new stdClass();
        $GLOBALS['HAXCMS']->config->security->siteZipImport = true;
        $this->assertSame(200, $this->importZip($this->makeZip(''))['status']);
    }

    /**
     * Security (SEC-UPLOAD): what createSite treats as the site's own
     * JavaScript in build.siteFiles, from a site zip or from a URL.
     * Parity: haxcms-nodejs isSiteScriptPath.
     */
    public function testASiteScriptIsAJsFileWhateverItsCase(): void
    {
        $this->assertTrue(HAXCMSSiteZip::isSiteScript('custom/build/custom.es6.js'));
        $this->assertTrue(HAXCMSSiteZip::isSiteScript('custom/extra.JS'));
        $this->assertFalse(HAXCMSSiteZip::isSiteScript('custom/build/custom.css'));
        $this->assertFalse(HAXCMSSiteZip::isSiteScript('custom/data.json'));
        $this->assertFalse(HAXCMSSiteZip::isSiteScript('custom/js/logo.png'));
        $this->assertFalse(HAXCMSSiteZip::isSiteScript(null));
    }

    public function testAnUploadOverTheConversionCapIsRefusedBeforeItIsRead(): void
    {
        $GLOBALS['HAXCMS']->config = new stdClass();
        $GLOBALS['HAXCMS']->config->security = new stdClass();
        // a cap smaller than the zip
        $GLOBALS['HAXCMS']->config->security->conversionMaxUploadMb = 0.0001;
        $response = $this->importZip($this->makeZip(''));
        $this->assertSame(400, $response['status']);
        $this->assertSame('ZIP_BUDGET', $response['data']['reason']);
    }

    /** haxtheweb/issues#3426. Parity: haxcms-nodejs "a site zip with empty files imports". */
    public function testASiteZipWithEmptyFilesImports(): void
    {
        $result = $this->importZip($this->makeZip('', null, function ($zip) {
            $zip->addFromString('.nojekyll', '');
            $zip->addFromString('files/placeholder.txt', '');
        }));
        $this->assertSame(200, $result['status']);
        $this->assertSame('<p>Welcome to my homepage</p>', $result['data']['items'][0]['contents']);
    }

    public function testAFileThatIsNotAZipIsRefused(): void
    {
        $path = $this->tmpBase . '/not-a-zip.zip';
        file_put_contents($path, '<html>not a zip</html>');
        $response = $this->importZip($path);
        $this->assertSame(400, $response['status']);
        $this->assertSame('NOT_A_ZIP', $response['data']['reason']);
    }

    public function testAZipWithoutSiteJsonIsRefused(): void
    {
        $path = $this->tmpBase . '/plain.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('index.html', '<p>hi</p>');
        $zip->close();
        $response = $this->importZip($path);
        $this->assertSame(400, $response['status']);
        $this->assertSame('INVALID_SITE', $response['data']['reason']);
    }

    public function testSiteJsonDeeperThanOneFolderIsNotASiteZip(): void
    {
        $path = $this->tmpBase . '/deep.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('a/b/site.json', json_encode(self::SITE_JSON));
        $zip->close();
        $response = $this->importZip($path);
        $this->assertSame(400, $response['status']);
        $this->assertSame('INVALID_SITE', $response['data']['reason']);
    }

    public static function provideNotASite(): array
    {
        return array(
            'no items' => array(function (&$site) { unset($site['items']); }),
            'no pages' => array(function (&$site) { $site['items'] = array(); }),
            'a page outside pages/' => array(function (&$site) { $site['items'][0]['location'] = '../outside.html'; }),
            'a page that is not .html' => array(function (&$site) { $site['items'][0]['location'] = 'pages/home/index.php'; }),
            'a file outside files/' => array(function (&$site) { $site['items'][0]['metadata']['files'][] = array('url' => '../../etc/passwd'); }),
            'a file given as an address' => array(function (&$site) { $site['items'][0]['metadata']['files'][] = array('url' => 'https://example.com/a.png'); }),
            'two pages with one id' => array(function (&$site) { $site['items'][] = $site['items'][0]; }),
            'an id with unsafe characters' => array(function (&$site) { $site['items'][0]['id'] = '../item'; }),
            'a title that is not text' => array(function (&$site) { $site['items'][0]['title'] = array('a' => 1); }),
        );
    }

    #[DataProvider('provideNotASite')]
    public function testASiteJsonThatIsNotAHaxSiteIsRefusedWhole(callable $change): void
    {
        $site = self::SITE_JSON;
        $change($site);
        $this->assertFalse(HAXCMSSiteZip::isSiteOutline($site));
        $response = $this->importZip($this->makeZip('', $site));
        $this->assertSame(400, $response['status']);
        $this->assertSame('INVALID_SITE', $response['data']['reason']);
    }

    public function testPageContentComesBackAsWritten(): void
    {
        $response = $this->importZip($this->makeZip('', null, function ($zip) {
            $zip->addFromString('pages/home/index.html', '<p>hi</p><script>alert(1)</script>');
        }));
        $this->assertSame(200, $response['status']);
        $this->assertSame('<p>hi</p><script>alert(1)</script>', $response['data']['items'][0]['contents']);
    }

    public function testSiteRelativePathKeepsPathsInsideTheSiteFolder(): void
    {
        $this->assertSame('files/a.png', HAXCMSSiteZip::siteRelativePath('files/a.png'));
        $this->assertSame('files/a.png', HAXCMSSiteZip::siteRelativePath('./files/a.png?x=1#y'));
        $this->assertSame('files/a.png', HAXCMSSiteZip::siteRelativePath('files/../files/a.png'));
        $this->assertSame('', HAXCMSSiteZip::siteRelativePath('../a.png'));
        $this->assertSame('', HAXCMSSiteZip::siteRelativePath('files/../../a.png'));
        $this->assertSame('', HAXCMSSiteZip::siteRelativePath('/etc/passwd'));
        $this->assertSame('', HAXCMSSiteZip::siteRelativePath('https://example.com/a.png'));
        $this->assertSame('', HAXCMSSiteZip::siteRelativePath('files\\a.png'));
        $this->assertSame('', HAXCMSSiteZip::siteRelativePath(''));
        $this->assertSame('', HAXCMSSiteZip::siteRelativePath(null));
    }

    // Importing a site zip carries its site config (haxtheweb/issues#2743).
    // Parity: haxcms-nodejs test/unit/site-zip-config-import.test.cjs.
    private const LINEAGE = array(array(
        'title' => 'Intro to the Web',
        'source' => 'https://course.example.edu/intro-to-the-web/',
        'author' => array('name' => 'Example University', 'url' => 'https://example.edu/'),
        'license' => array('id' => 'CC-BY-SA-4.0', 'url' => 'https://creativecommons.org/licenses/by-sa/4.0/'),
        'modified' => false,
        'date' => '2026-09-01',
    ));
    private const REGION = array('id' => 'r-footer', 'title' => 'r-footer', 'order' => 0,
        'metadata' => array('region' => 'footerPrimary', 'visibility' => 'everywhere', 'page' => null),
        'content' => '<p>Footer</p>');
    private const TEMPLATE = array('id' => 't-intro', 'title' => 't-intro', 'order' => 0,
        'metadata' => array('templateType' => 'area'), 'content' => '<h2>Intro</h2>');

    /** a site's _config as the storage classes write it, added to the zip */
    private function zipWithConfig(?array $lineage, ?callable $extra = null): string
    {
        $dir = $this->tmpBase . '/source-' . uniqid();
        mkdir($dir, 0755, true);
        $site = new stdClass();
        $site->siteDirectory = $dir;
        $site->manifest = new stdClass();
        $site->manifest->id = 'source-' . uniqid();
        foreach (array('region' => self::REGION, 'template' => self::TEMPLATE) as $type => $record) {
            $registry = new EntityRegistry($site);
            $storage = new JosIndexStorage($registry->getDefinition($type), array('site' => $site));
            $storage->put($record, array('scope' => 'site'));
        }
        mkdir($dir . '/_config/themes', 0755, true);
        file_put_contents($dir . '/_config/themes/clean-one.json', json_encode(array('values' => array('tagline' => 'Hi'), 'schemaVersion' => 1)));
        file_put_contents($dir . '/_config/themes/other-theme.json', json_encode(array('values' => array('x' => 'y'), 'schemaVersion' => 1)));
        if ($lineage !== null) {
            file_put_contents($dir . '/_config/lineage.json', json_encode(array('entries' => $lineage)));
        }
        if ($extra !== null) {
            $extra($dir);
        }
        return $this->makeZip('', null, function ($zip) use ($dir) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir . '/_config', FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $zip->addFromString(substr($file->getPathname(), strlen($dir) + 1), file_get_contents($file->getPathname()));
            }
        });
    }

    public function testTheZipsConfigAndLineageComeBackWithTheActiveThemesSettingsOnly(): void
    {
        $response = $this->importZip($this->zipWithConfig(self::LINEAGE));
        $this->assertSame(200, $response['status'], json_encode($response));
        $this->assertEquals(array(
            'regions' => array(self::REGION),
            'templates' => array(self::TEMPLATE),
            'themeSettings' => array('clean-one' => array('values' => array('tagline' => 'Hi'))),
        ), $response['data']['config']);
        $this->assertSame(self::LINEAGE, $response['data']['lineage']);
        $this->assertSame(array(), glob($this->tmpBase . '/config/tmp/imports/site-config-*'), 'the copy of _config is removed');
    }

    public function testAZipWithNoConfigGivesNullAndABrokenLineageIsLeftOut(): void
    {
        $none = $this->importZip($this->makeZip(''));
        $this->assertNull($none['data']['config']);
        $this->assertNull($none['data']['lineage']);
        $broken = self::LINEAGE;
        $broken[0]['modified'] = true;
        $response = $this->importZip($this->zipWithConfig($broken));
        $this->assertNull($response['data']['lineage']);
        $this->assertNotNull($response['data']['config'], 'the rest still comes back');
    }

    public function testThePluginsTheSiteHadOnComeBackAsIds(): void
    {
        $plugins = function ($enabled) {
            return $this->importZip($this->zipWithConfig(null, function ($dir) use ($enabled) {
                if ($enabled !== null) {
                    mkdir($dir . '/_config/plugins', 0755, true);
                    file_put_contents($dir . '/_config/plugins/enabled.json', json_encode(array('schemaVersion' => 1, 'enabled' => $enabled)));
                }
            }))['data']['plugins'];
        };
        $this->assertSame(array('comments', 'quick-poll'), $plugins(array('quick-poll', 'comments', 'comments')));
        $this->assertNull($plugins(array('../../x')), 'a list that is not one of ids is left out');
        $this->assertNull($plugins(null));
    }

    public function testOnlyTheSiteConfigFilesAreRead(): void
    {
        $response = $this->importZip($this->zipWithConfig(null, function ($dir) {
            file_put_contents($dir . '/_config/config.json', json_encode(array('secret' => 'x')));
            file_put_contents($dir . '/_config/entities/users.json', json_encode(array('items' => array(array('id' => 'admin')))));
        }));
        $text = json_encode($response['data']['config']);
        $this->assertStringNotContainsString('secret', $text);
        $this->assertStringNotContainsString('admin', $text);
    }
}
