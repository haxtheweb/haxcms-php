<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/PageCheckStatus.php';

/**
 * Archived sites for the workbench (haxtheweb/issues#3455):
 * GET v1/archived-sites, POST v1/archived-sites/:archivedName/restore and
 * POST v1/archived-sites/:archivedName/download
 * (lib/systemRoutes/v1/archivedSites.php). Downloads leave the archive where
 * it is. Restores go back under the site's
 * own name, never overwrite a live site, and a crafted name cannot move
 * anything outside the archive. Mirrors haxcms-nodejs
 * test/unit/archived-sites.test.cjs.
 */
class ArchivedSitesTest extends TestCase
{
    private $savedHaxcms = null;
    private $sites = '';
    private $archived = '';
    private $published = '';

    protected function setUp(): void
    {
        $this->savedHaxcms = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        $suffix = bin2hex(random_bytes(5));
        $stub = new ArchivedSitesHaxcmsStub();
        $stub->sitesDirectory = '_sites_' . $suffix;
        $stub->archivedDirectory = '_archived_' . $suffix;
        $stub->publishedDirectory = '_published_' . $suffix;
        $stub->configDirectory = HAXCMS_ROOT . '/_config_' . $suffix;
        mkdir($stub->configDirectory, 0777, true);
        $GLOBALS['HAXCMS'] = $stub;
        $this->sites = HAXCMS_ROOT . '/' . $stub->sitesDirectory;
        $this->archived = HAXCMS_ROOT . '/' . $stub->archivedDirectory;
        $this->published = HAXCMS_ROOT . '/' . $stub->publishedDirectory;
    }

    protected function tearDown(): void
    {
        foreach (array($this->sites, $this->archived, $this->published, $GLOBALS['HAXCMS']->configDirectory) as $dir) {
            $this->removeTree($dir);
        }
        if ($this->savedHaxcms !== null) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        }
        else {
            unset($GLOBALS['HAXCMS']);
        }
    }

    private function removeTree($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }

    private function writeSite($dir, $name, $id)
    {
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/site.json', json_encode(array(
            'id' => $id,
            'title' => $name,
            'metadata' => array('site' => array('name' => $name)),
            'items' => array(array('id' => 'item-1')),
        )));
    }

    private function invoke($method, $params = array(), $action = 'restore')
    {
        $context = new stdClass();
        $context->method = $method;
        $context->params = $params;
        $context->apiBasePath = '/system/api';
        $context->routeSuffix = $method === 'GET' ? 'v1/archived-sites' : 'v1/archived-sites/x/' . $action;
        $handler = include dirname(__DIR__, 2) . '/lib/systemRoutes/v1/archivedSites.php';
        ob_start();
        $handler($context);
        $raw = ob_get_clean();
        return json_decode($raw, true);
    }

    public function testListsArchivedSitesWithTheirFolderNameAndStatus(): void
    {
        $this->writeSite($this->archived . '/old-1', 'old', 'uuid-old');
        mkdir($this->archived . '/not-a-site');
        file_put_contents($this->archived . '/.htaccess', 'Require all denied');
        PageCheckStatus::writeReport($GLOBALS['HAXCMS']->configDirectory, 'uuid-old', array(
            'source' => 'save',
            'pages' => array('item-1' => array('fix' => 1, 'check' => 0)),
        ), 7);
        $result = $this->invoke('GET');
        $this->assertSame(200, $result['status']);
        $this->assertCount(1, $result['data']['items']);
        $site = $result['data']['items'][0];
        $this->assertSame('old-1', $site['archivedName']);
        $this->assertTrue($site['metadata']['site']['status']['archived']);
        $this->assertSame('fix', $site['metadata']['site']['status']['pageCheck']['state']);
        $this->assertArrayNotHasKey('items', $site);
    }

    public function testAMissingArchiveListsNothing(): void
    {
        $result = $this->invoke('GET');
        $this->assertSame(array(), $result['data']['items']);
    }

    public function testRestoresUnderTheSitesOwnName(): void
    {
        $this->writeSite($this->archived . '/old-1', 'old', 'uuid-old');
        $result = $this->invoke('POST', array('archivedName' => 'old-1'));
        $this->assertSame(200, $result['status']);
        $this->assertSame('old', $result['data']['name']);
        $this->assertFileExists($this->sites . '/old/site.json');
        $this->assertDirectoryDoesNotExist($this->archived . '/old-1');
    }

    public function testConflictLeavesBothSitesWhereTheyAre(): void
    {
        $this->writeSite($this->archived . '/old', 'old', 'uuid-old');
        $this->writeSite($this->sites . '/old', 'old', 'uuid-live');
        $result = $this->invoke('POST', array('archivedName' => 'old'));
        $this->assertSame(409, $result['status']);
        $this->assertFileExists($this->archived . '/old/site.json');
        $this->assertSame('uuid-live', json_decode(file_get_contents($this->sites . '/old/site.json'))->id);
    }

    public function testNamesThatAreNotArchivedSitesAnswer404(): void
    {
        $this->writeSite($this->sites . '/live', 'live', 'uuid-live');
        mkdir($this->archived, 0777, true);
        foreach (array('missing', '../' . basename($this->sites) . '/live', '..', '%2e%2e', '') as $name) {
            $result = $this->invoke('POST', array('archivedName' => $name));
            $this->assertSame(404, $result['status'], $name);
        }
        $this->assertFileExists($this->sites . '/live/site.json');
    }

    public function testDownloadsAnArchivedSiteAndLeavesItArchived(): void
    {
        $this->writeSite($this->archived . '/old-1', 'old', 'uuid-old');
        $result = $this->invoke('POST', array('archivedName' => 'old-1'), 'download');
        $this->assertSame(200, $result['status']);
        $this->assertSame('old-1.zip', $result['data']['name']);
        $this->assertMatchesRegularExpression('#_published_[0-9a-f]+/old-1-[0-9a-f]{32}\.zip$#', $result['data']['link']);
        $zip = $this->published . '/' . basename($result['data']['link']);
        $this->assertFileExists($zip);
        $archive = new ZipArchive();
        $this->assertTrue($archive->open($zip));
        $this->assertNotFalse($archive->locateName('site.json'));
        $archive->close();
        $this->assertFileExists($this->archived . '/old-1/site.json');
        $this->assertDirectoryDoesNotExist($this->sites . '/old');
    }

    public function testDownloadOfANameThatIsNotAnArchivedSiteAnswers404(): void
    {
        $this->writeSite($this->sites . '/live', 'live', 'uuid-live');
        mkdir($this->archived, 0777, true);
        foreach (array('missing', '../' . basename($this->sites) . '/live', '..', '%2e%2e', '') as $name) {
            $result = $this->invoke('POST', array('archivedName' => $name), 'download');
            $this->assertSame(404, $result['status'], $name);
        }
        $this->assertDirectoryDoesNotExist($this->published);
    }
}

/** Minimal $GLOBALS['HAXCMS'] for the archived sites routes. */
class ArchivedSitesHaxcmsStub
{
    public $sitesDirectory = '';
    public $archivedDirectory = '';
    public $publishedDirectory = '';
    public $basePath = '/';
    public $configDirectory = '';
    public $config;

    public function __construct()
    {
        $this->config = new stdClass();
    }

    public function cleanTitle($value, $stripPage = true)
    {
        return trim((string) $value);
    }

    public function getActiveUserName()
    {
        return 'tester';
    }
}
