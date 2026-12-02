<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SiteRoutesTestHelpers.php';
require_once dirname(__DIR__, 2) . '/lib/PageCheckStatus.php';

/**
 * Page check status for the workbench (haxtheweb/issues#3455):
 * lib/PageCheckStatus.php and POST x/api/v1/site/page-check
 * (lib/siteRoutes/v1/sitePageCheck.php). The record lives in the private
 * config cascade (<config>/siteData/<siteUuid>/page-check.json), only pages
 * of the site are kept, counts are whole numbers, and a bad site UUID can
 * never resolve a path. Mirrors haxcms-nodejs
 * test/unit/page-check-status.test.cjs.
 */
class PageCheckStatusTest extends TestCase
{
    const SITE_ID = '8f1c2a3b-0000-4000-8000-123456789abc';
    private $config = '';
    private $savedHaxcms = null;

    protected function setUp(): void
    {
        $this->config = sys_get_temp_dir() . '/haxcms-page-check-' . bin2hex(random_bytes(6));
        mkdir($this->config, 0777, true);
        $this->savedHaxcms = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        $stub = new stdClass();
        $stub->configDirectory = $this->config;
        $GLOBALS['HAXCMS'] = $stub;
    }

    protected function tearDown(): void
    {
        if ($this->savedHaxcms !== null) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        }
        else {
            unset($GLOBALS['HAXCMS']);
        }
        $this->removeTree($this->config);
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

    private function items()
    {
        return array(
            makeSiteRouteItem('item-1', 'one', 'One', '', 0),
            makeSiteRouteItem('item-2', 'two', 'Two', '', 1),
            makeSiteRouteItem('item-3', 'three', 'Three', '', 2),
        );
    }

    private function invoke($id, $body)
    {
        $site = new SiteRoutesFakeSite();
        $site->manifest->id = $id;
        $site->manifest->items = $this->items();
        $context = new PageCheckStatusContext($site);
        $context->apiBasePath = '/x/api';
        $context->routeSuffix = 'v1/site/page-check';
        $context->auth = array('authenticated' => true, 'userName' => 'test-user');
        $context->body = $body;
        return invokeSiteRouteHandler('sitePageCheck.php', $context);
    }

    public function testRecordPathStaysUnderSiteDataForAUsableUuidOnly(): void
    {
        $this->assertSame(
            '/tmp/haxcms-config/siteData/' . self::SITE_ID . '/page-check.json',
            PageCheckStatus::recordPath('/tmp/haxcms-config', self::SITE_ID)
        );
        foreach (array('', '../evil', 'a/b', 'a\\b', '..', str_repeat('x', 129), null) as $bad) {
            $this->assertNull(PageCheckStatus::recordPath('/tmp/haxcms-config', $bad), var_export($bad, true));
        }
    }

    public function testAReportKeepsOnlyPagesOfTheSiteAsWholeNumbers(): void
    {
        $report = PageCheckStatus::validateReport(array(
            'source' => 'insights',
            'pages' => array(
                'item-1' => array('fix' => 2.7, 'check' => -4),
                'item-2' => array('fix' => '3', 'check' => 1e12),
                'nope' => array('fix' => 9),
                'item-3' => 'not an object',
            ),
        ), $this->items());
        $this->assertSame(array(
            'source' => 'insights',
            'pages' => array(
                'item-1' => array('fix' => 2, 'check' => 0),
                'item-2' => array('fix' => 3, 'check' => PageCheckStatus::MAX_COUNT),
            ),
        ), $report);
    }

    public function testAReportWithoutPagesOfTheSiteOrWithAnUnknownSourceIsRefused(): void
    {
        $this->assertArrayHasKey('error', PageCheckStatus::validateReport(array(), $this->items()));
        $this->assertArrayHasKey('error', PageCheckStatus::validateReport(array('pages' => array(array('fix' => 1))), $this->items()));
        $this->assertArrayHasKey('error', PageCheckStatus::validateReport(array('pages' => array('nope' => array('fix' => 1))), $this->items()));
        $this->assertArrayHasKey('error', PageCheckStatus::validateReport(array('source' => 'cron', 'pages' => array('item-1' => array('fix' => 1))), $this->items()));
    }

    public function testReportsMergePerPageAndRollUpToTheWorstState(): void
    {
        PageCheckStatus::writeReport($this->config, self::SITE_ID, array(
            'source' => 'insights',
            'pages' => array('item-1' => array('fix' => 0, 'check' => 2), 'item-2' => array('fix' => 0, 'check' => 0)),
        ), 1764600000);
        $record = PageCheckStatus::writeReport($this->config, self::SITE_ID, array(
            'source' => 'save',
            'pages' => array('item-2' => array('fix' => 1, 'check' => 0)),
        ), 1764686400);
        $this->assertSame(array('fix' => 1, 'check' => 0, 'checked' => 1764686400, 'source' => 'save'), $record['pages']['item-2']);
        $this->assertSame(array(
            'state' => 'fix',
            'fix' => 1,
            'check' => 2,
            'pagesChecked' => 2,
            'pagesTotal' => 3,
            'checked' => 1764686400,
        ), PageCheckStatus::summarize($record, $this->items()));
        $record = PageCheckStatus::writeReport($this->config, self::SITE_ID, array(
            'source' => 'save',
            'pages' => array('item-2' => array('fix' => 0, 'check' => 0)),
        ), 1764700000);
        $this->assertSame('check', PageCheckStatus::summarize($record, $this->items())['state']);
        $this->assertSame('clear', PageCheckStatus::summarize($record, array(makeSiteRouteItem('item-2', 'two', 'Two', '', 0)))['state']);
        $this->assertNull(PageCheckStatus::summarize($record, array(makeSiteRouteItem('item-9', 'nine', 'Nine', '', 0))));
        // the stored file keeps pages as a JSON object
        $stored = json_decode(file_get_contents(PageCheckStatus::recordPath($this->config, self::SITE_ID)));
        $this->assertIsObject($stored->pages);
    }

    public function testAnUnreadableRecordReadsAsNoneAndTheNextReportReplacesIt(): void
    {
        $file = PageCheckStatus::recordPath($this->config, self::SITE_ID);
        mkdir(dirname($file), 0777, true);
        file_put_contents($file, '{not json');
        $this->assertSame(array(), PageCheckStatus::readRecord($this->config, self::SITE_ID)['pages']);
        PageCheckStatus::writeReport($this->config, self::SITE_ID, array(
            'source' => 'save',
            'pages' => array('item-1' => array('fix' => 1, 'check' => 0)),
        ), 5);
        $this->assertSame(1, json_decode(file_get_contents($file), true)['pages']['item-1']['fix']);
    }

    public function testRouteStoresTheReportOutsideTheSiteFolderAndAnswersTheStatus(): void
    {
        $result = $this->invoke(self::SITE_ID, array('source' => 'save', 'pages' => array('item-1' => array('fix' => 2, 'check' => 1))));
        $this->assertSame(200, $result['data']['status']);
        $this->assertSame('fix', $result['data']['data']['state']);
        $this->assertSame(2, $result['data']['data']['fix']);
        $this->assertSame(1, $result['data']['data']['pagesChecked']);
        $this->assertSame(3, $result['data']['data']['pagesTotal']);
        $this->assertFileExists($this->config . '/siteData/' . self::SITE_ID . '/page-check.json');
    }

    public function testRouteRefusesAReportWithNoPageOfThisSite(): void
    {
        $result = $this->invoke(self::SITE_ID, array('pages' => array('other' => array('fix' => 1))));
        $this->assertSame(400, $result['data']['status']);
        $this->assertDirectoryDoesNotExist($this->config . '/siteData');
    }

    public function testRouteRefusesASiteIdThatCannotNameARecord(): void
    {
        $result = $this->invoke('../../escape', array('pages' => array('item-1' => array('fix' => 1))));
        $this->assertSame(400, $result['data']['status']);
        $this->assertSame(array(), array_values(array_diff(scandir($this->config), array('.', '..'))));
    }
}

/** A request context with a settable body instead of php://input. */
class PageCheckStatusContext extends SiteApiRequestContext
{
    public $body = array();

    public function getBody()
    {
        return is_array($this->body) ? $this->body : array();
    }
}
