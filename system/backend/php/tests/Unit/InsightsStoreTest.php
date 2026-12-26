<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SiteRoutesTestHelpers.php';
require_once dirname(__DIR__, 2) . '/lib/InsightsStore.php';

/**
 * What Reports keeps per site (haxtheweb/issues#3574): lib/InsightsStore.php
 * and GET/PATCH x/api/v1/site/insights, POST x/api/v1/site/insights/scans
 * (lib/siteRoutes/v1/siteInsights.php). The record lives in the private
 * config cascade (<config>/siteData/<siteUuid>/insights.json); only known
 * settings and totals in range are kept. Mirrors haxcms-nodejs
 * test/unit/insights-store.test.cjs.
 */
class InsightsStoreTest extends TestCase
{
    const SITE_ID = '8f1c2a3b-0000-4000-8000-123456789abc';
    const DAY = 86400;
    const NOON = 1764590400 + 43200;
    private $config = '';
    private $savedHaxcms = null;

    protected function setUp(): void
    {
        $this->config = sys_get_temp_dir() . '/haxcms-insights-' . bin2hex(random_bytes(6));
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
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->config, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->config);
    }

    private function invoke($method, $body = array(), $id = self::SITE_ID)
    {
        $site = new SiteRoutesFakeSite();
        $site->manifest->id = $id;
        $context = new InsightsStoreContext($site);
        $context->method = $method;
        $context->apiBasePath = '/x/api';
        $context->routeSuffix = $method === 'POST' ? 'v1/site/insights/scans' : 'v1/site/insights';
        $context->auth = array('authenticated' => true, 'userName' => 'test-user');
        $context->body = $body;
        return invokeSiteRouteHandler('siteInsights.php', $context);
    }

    public function testRecordPathStaysUnderSiteDataForAUsableUuidOnly(): void
    {
        $this->assertSame('/tmp/c/siteData/' . self::SITE_ID . '/insights.json', InsightsStore::recordPath('/tmp/c', self::SITE_ID));
        foreach (array('', '../evil', 'a/b', '..', str_repeat('x', 129), null) as $bad) {
            $this->assertNull(InsightsStore::recordPath('/tmp/c', $bad), var_export($bad, true));
        }
    }

    public function testOnlyKnownSettingsAsWholeNumbersInRangeOrNull(): void
    {
        foreach (array(
            null,
            array(),
            array('nope' => 1),
            array('reminderDays' => 29),
            array('reminderDays' => 3651),
            array('reminderDays' => '90'),
            array('reminderDays' => 90.5),
            array('reminderDays' => true),
            array(5),
        ) as $settings) {
            $this->assertArrayHasKey('error', InsightsStore::validateSettings(array('settings' => $settings)), json_encode($settings));
        }
        $this->assertSame(
            array('changes' => array('reminderDays' => 90, 'rescanDays' => null)),
            InsightsStore::validateSettings(array('settings' => array('reminderDays' => 90.0, 'rescanDays' => null)))
        );
    }

    public function testAChangeKeepsTheOtherSettingsAndNullGoesBackToTheDefault(): void
    {
        InsightsStore::saveSettings($this->config, self::SITE_ID, array('reminderDays' => 90, 'thinMaxWords' => 60));
        InsightsStore::saveSettings($this->config, self::SITE_ID, array('reminderDays' => null, 'rescanDays' => 7));
        $this->assertSame(array('thinMaxWords' => 60, 'rescanDays' => 7), InsightsStore::readRecord($this->config, self::SITE_ID)['settings']);
    }

    public function testVeryOldIsNeverSoonerThanOld(): void
    {
        InsightsStore::saveSettings($this->config, self::SITE_ID, array('ageWarningYears' => 4));
        $this->assertArrayHasKey('error', InsightsStore::saveSettings($this->config, self::SITE_ID, array('ageDangerYears' => 3)));
        $this->assertSame(array('ageWarningYears' => 4), InsightsStore::readRecord($this->config, self::SITE_ID)['settings']);
    }

    public function testOnlyKnownTotalsAndPagesIsRequired(): void
    {
        foreach (array(
            null,
            array(),
            array(1),
            array('words' => 4),
            array('pages' => -1),
            array('pages' => 1.5),
            array('pages' => '3'),
            array('pages' => 1, 'title' => 'x'),
            array('pages' => 1, 'score' => 101),
        ) as $totals) {
            $this->assertArrayHasKey('error', InsightsStore::validateScan(array('totals' => $totals)), json_encode($totals));
        }
        $this->assertSame(
            array('totals' => array('pages' => 2, 'score' => 88)),
            InsightsStore::validateScan(array('totals' => array('pages' => 2, 'score' => 88)))
        );
    }

    public function testOneEntryPerUtcDayOldestFirstNeverMoreThanTheCap(): void
    {
        InsightsStore::addScan($this->config, self::SITE_ID, array('pages' => 1), self::NOON);
        InsightsStore::addScan($this->config, self::SITE_ID, array('pages' => 2), self::NOON + 60);
        InsightsStore::addScan($this->config, self::SITE_ID, array('pages' => 3), self::NOON + self::DAY);
        $this->assertSame(array(
            array('at' => self::NOON + 60, 'pages' => 2),
            array('at' => self::NOON + self::DAY, 'pages' => 3),
        ), InsightsStore::readRecord($this->config, self::SITE_ID)['scans']);
        $scans = array();
        for ($i = 0; $i < InsightsStore::MAX_SCANS; $i++) {
            $scans[] = array('at' => self::NOON + $i * self::DAY, 'pages' => $i);
        }
        file_put_contents(InsightsStore::recordPath($this->config, self::SITE_ID), json_encode(array('scans' => $scans)));
        $at = self::NOON + InsightsStore::MAX_SCANS * self::DAY;
        $kept = InsightsStore::addScan($this->config, self::SITE_ID, array('pages' => 9), $at)['scans'];
        $this->assertCount(InsightsStore::MAX_SCANS, $kept);
        $this->assertSame(self::NOON + self::DAY, $kept[0]['at']);
        $this->assertSame(array('at' => $at, 'pages' => 9), end($kept));
    }

    public function testSettingsAndScansDoNotDisturbEachOther(): void
    {
        InsightsStore::saveSettings($this->config, self::SITE_ID, array('rescanDays' => 7));
        InsightsStore::addScan($this->config, self::SITE_ID, array('pages' => 1), self::NOON);
        InsightsStore::saveSettings($this->config, self::SITE_ID, array('reminderDays' => 90));
        $this->assertSame(array(
            'version' => 1,
            'settings' => array('reminderDays' => 90, 'rescanDays' => 7),
            'scans' => array(array('at' => self::NOON, 'pages' => 1)),
        ), InsightsStore::readRecord($this->config, self::SITE_ID));
    }

    public function testAnUnreadableOrHandEditedRecordGivesOnlyWhatIsValid(): void
    {
        $file = InsightsStore::recordPath($this->config, self::SITE_ID);
        mkdir(dirname($file), 0777, true);
        file_put_contents($file, '{not json');
        $this->assertSame(array('version' => 1, 'settings' => array(), 'scans' => array()), InsightsStore::readRecord($this->config, self::SITE_ID));
        file_put_contents($file, json_encode(array(
            'settings' => array('rescanDays' => 0, 'thinMaxWords' => 50, 'other' => 1),
            'scans' => array(null, array('pages' => 4), array('at' => 5, 'pages' => 4, 'title' => 'x')),
        )));
        $this->assertSame(array(
            'version' => 1,
            'settings' => array('thinMaxWords' => 50),
            'scans' => array(array('at' => 5, 'pages' => 4)),
        ), InsightsStore::readRecord($this->config, self::SITE_ID));
    }

    public function testStalePagesArePublishedDatedAndOlderThanTheInterval(): void
    {
        $old = self::NOON - 91 * self::DAY;
        $items = json_decode(json_encode(array(
            array('metadata' => array('updated' => $old)),
            array('metadata' => array('updated' => (string) $old)),
            array('metadata' => array('updated' => $old, 'published' => false)),
            array('metadata' => array('updated' => self::NOON - 89 * self::DAY)),
            array('metadata' => array('updated' => 0)),
            array('metadata' => array('updated' => '2020-01-01')),
            array('metadata' => new stdClass()),
            new stdClass(),
            null,
        )));
        $this->assertSame(2, InsightsStore::stalePages($items, 90, self::NOON));
        $this->assertSame(0, InsightsStore::stalePages(null, 90, self::NOON));
    }

    public function testRoutesReadChangeASettingAndKeepAScan(): void
    {
        $first = $this->invoke('GET');
        $this->assertSame(200, $first['data']['status']);
        $this->assertSame(array(), (array) $first['data']['data']['settings']);
        $this->assertSame(array(), $first['data']['data']['scans']);
        $this->assertDirectoryDoesNotExist($this->config . '/siteData');
        $saved = $this->invoke('PATCH', array('settings' => array('reminderDays' => 365)));
        $this->assertSame(array('reminderDays' => 365), (array) $saved['data']['data']['settings']);
        $scanned = $this->invoke('POST', array('totals' => array('pages' => 3, 'words' => 900)));
        $this->assertSame(200, $scanned['data']['status']);
        $this->assertCount(1, $scanned['data']['data']['scans']);
        $this->assertSame(900, $scanned['data']['data']['scans'][0]['words']);
        $this->assertSame(array('reminderDays' => 365), (array) $scanned['data']['data']['settings']);
    }

    public function testABadBodyIsA400AndWritesNothing(): void
    {
        foreach (array(
            array('PATCH', array('settings' => array('nope' => 1))),
            array('PATCH', array()),
            array('POST', array('totals' => array())),
        ) as list($method, $body)) {
            $result = $this->invoke($method, $body);
            $this->assertSame(400, $result['data']['status']);
            $this->assertNotEmpty($result['data']['data']['message']);
        }
        $this->assertDirectoryDoesNotExist($this->config . '/siteData');
    }

    public function testASiteIdThatCannotNameARecordIsRefused(): void
    {
        $result = $this->invoke('POST', array('totals' => array('pages' => 1)), '../../escape');
        $this->assertSame(400, $result['data']['status']);
        $this->assertSame(array(), array_values(array_diff(scandir($this->config), array('.', '..'))));
    }
}

/** A request context with a settable body instead of php://input. */
class InsightsStoreContext extends SiteApiRequestContext
{
    public $body = array();

    public function getBody()
    {
        return is_array($this->body) ? $this->body : array();
    }
}
