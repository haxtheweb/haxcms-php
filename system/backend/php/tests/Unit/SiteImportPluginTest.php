<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/systemRoutes/v1/imports/convertPluginToSite.php';

/**
 * POST /system/api/v1/site/import/:platform runs an enabled import.platform plugin (haxtheweb/issues#3364): the
 * platform is the plugin's id or the id without "importer-". Uses importer-hugo from the plugin spec this backend
 * carries and the synthetic zip from its own executable case. Mirrors haxcms-nodejs test/unit/site-import-plugin.test.cjs.
 */
class SiteImportPluginTest extends TestCase
{
    private $spec;
    private $root;
    private $savedHaxcms;
    private $hadHaxcms;

    protected function setUp(): void
    {
        $this->spec = HAXCMSPluginEngine::defaultSpecDir();
        if (!is_file($this->spec . '/core-plugins/importer-hugo/plugin.yaml')) {
            $this->markTestSkipped('the plugin spec this backend carries has no importer-hugo');
        }
        $this->root = HAXCMSPluginEngine::tempDir('haxcms-site-import-plugin-');
        mkdir($this->root . '/_config', 0775, true);
        HAXCMSPluginSystem::configure(['root' => $this->root]);
        putenv('HAXCMS_PLUGIN_DIRS');
        // the bulk-import staging root is under HAXcms's config folder
        $this->hadHaxcms = array_key_exists('HAXCMS', $GLOBALS);
        $this->savedHaxcms = $this->hadHaxcms ? $GLOBALS['HAXCMS'] : null;
        $GLOBALS['HAXCMS'] = (object) ['configDirectory' => $this->root . '/_config'];
        $_FILES = [];
    }

    protected function tearDown(): void
    {
        putenv('HAXCMS_PLUGIN_DIRS');
        HAXCMSPluginSystem::configure([]);
        if ($this->hadHaxcms) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        $_FILES = [];
        if ($this->root) {
            $this->rrmdir($this->root);
        }
    }

    private function rrmdir($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $n) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            $p = "$dir/$n";
            is_dir($p) && !is_link($p) ? $this->rrmdir($p) : @unlink($p);
        }
        @rmdir($dir);
    }

    /** importer-hugo and the helpers it depends on, on as development folders */
    private function enableHugo(): void
    {
        $core = $this->spec . '/core-plugins';
        putenv('HAXCMS_PLUGIN_DIRS=' . implode(PATH_SEPARATOR, ["$core/import-frontmatter", "$core/import-source", "$core/importer-hugo"]));
        HAXCMSPluginSystem::reset();
    }

    /** the field-notes.zip fixture from importer-hugo's own executable case */
    private function hugoZip(): string
    {
        $yaml = (string) file_get_contents($this->spec . '/core-plugins/importer-hugo/tests/cases/hugo.yaml');
        $this->assertSame(1, preg_match('/name: field-notes\.zip, data: "([^"]+)"/', $yaml, $m));
        return base64_decode($m[1]);
    }

    private function upload(string $name, string $bytes): void
    {
        $file = $this->root . '/upload-' . $name;
        file_put_contents($file, $bytes);
        $_FILES = ['upload' => ['name' => $name, 'tmp_name' => $file, 'size' => strlen($bytes), 'error' => UPLOAD_ERR_OK]];
    }

    private function import(string $platform, array $body = []): array
    {
        $context = new PluginImportDispatcherContext($platform, $body);
        $dispatcher = include __DIR__ . '/../../lib/systemRoutes/v1/siteImport.php';
        ob_start();
        try {
            $dispatcher($context);
        } finally {
            $printed = ob_get_clean();
        }
        $response = json_decode($printed, true);
        $this->assertIsArray($response, $printed);
        return $response;
    }

    public function testAnImporterThatIsNotEnabledIsNotAPlatform(): void
    {
        $this->upload('field-notes.zip', $this->hugoZip());
        $response = $this->import('hugo');
        $this->assertSame(400, $response['status']);
        $this->assertSame('Unsupported import platform "hugo"', $response['data']['error']);
    }

    public function testEnabledItImportsAnUploadedZipByItsIdOrItsShortName(): void
    {
        $this->enableHugo();
        foreach (['hugo', 'importer-hugo'] as $platform) {
            $this->upload('field-notes.zip', $this->hugoZip());
            $response = $this->import($platform);
            $this->assertSame(200, $response['status'], json_encode($response));
            $data = $response['data'];
            $this->assertSame('importer-hugo', $data['importer']);
            // a site from an uploaded file is named after the file; the source's title comes back as site.title
            $this->assertSame('field-notes', $data['filename']);
            $this->assertSame('Field Notes', $data['site']['title']);
            $this->assertGreaterThan(3, count($data['items']));
            $this->assertSame('Welcome', $data['items'][0]['title']);
            // files the plugin hands over as data are staged for createSite
            $this->assertGreaterThanOrEqual(3, count($data['files']), json_encode($data['files']));
            foreach ($data['files'] as $staged) {
                $this->assertFileExists($staged);
            }
        }
    }

    public function testAHiddenHelperNeverAnswersAndTheDeclaredInputsAreTheOnlyOnesTaken(): void
    {
        $this->enableHugo();
        $hidden = $this->import('import-source', ['url' => 'https://github.com/haxtheweb/haxcms-plugins']);
        $this->assertSame(400, $hidden['status']);
        $this->assertSame('Unsupported import platform "import-source"', $hidden['data']['error']);
        $this->upload('notes.txt', 'hello');
        $wrongType = $this->import('hugo');
        $this->assertSame(400, $wrongType['status']);
        $this->assertSame('INPUT', $wrongType['data']['reason']);
        $_FILES = [];
        $nothing = $this->import('hugo');
        $this->assertSame(400, $nothing['status']);
        $this->assertSame('INPUT', $nothing['data']['reason']);
    }

    public function testWhatTheImporterSaysIsWrongComesBackAsA422WithItsMessage(): void
    {
        $this->enableHugo();
        $this->upload('empty.zip', 'not a zip');
        $response = $this->import('hugo');
        $this->assertSame(422, $response['status']);
        $this->assertNotEmpty($response['data']['error']);
    }

    public function testTheSiteNameAnUploadGives(): void
    {
        $this->assertSame('field-notes', haxcmsImportNameFromUpload('field-notes.zip'));
        $this->assertSame('course.v2', haxcmsImportNameFromUpload('course.v2.imscc'));
        $this->assertSame('notes', haxcmsImportNameFromUpload('../../notes.zip'));
        $this->assertNull(haxcmsImportNameFromUpload(''));
    }
}

/** The bit of request context the site import dispatcher reads. */
class PluginImportDispatcherContext
{
    public $apiBasePath = '/system/api';
    public $routeSuffix = '';
    public $body;
    private $platform;

    public function __construct($platform, $body)
    {
        $this->platform = $platform;
        $this->body = $body;
    }

    public function getParam($name, $fallback = '')
    {
        return $name === 'platform' ? $this->platform : $fallback;
    }
}
