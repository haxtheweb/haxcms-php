<?php
/**
 * GET and PUT /x/api/v1/publishing (haxtheweb/issues#3483).
 * Mirrors haxcms-nodejs test/unit/publishing-routes.test.cjs.
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/siteRoutes/SiteApiRequestContext.php';
require_once __DIR__ . '/../../lib/HAXCMSPublishing.php';

class PublishingRouteTestContext extends SiteApiRequestContext
{
    public $raw = '';

    public function getRawBody()
    {
        return $this->raw;
    }
}

class PublishingRouteTest extends TestCase
{
    private $base;
    private $system;
    private $site;
    private $hadHaxcms;
    private $savedHaxcms;

    protected function setUp(): void
    {
        http_response_code(200);
        $this->base = sys_get_temp_dir() . '/hax-publishing-route-' . bin2hex(random_bytes(6));
        $dir = $this->base . '/sites/demo';
        $this->system = $this->base . '/_config';
        mkdir($dir, 0700, true);
        mkdir($this->system, 0700, true);
        $this->hadHaxcms = array_key_exists('HAXCMS', $GLOBALS);
        $this->savedHaxcms = $this->hadHaxcms ? $GLOBALS['HAXCMS'] : null;
        $GLOBALS['HAXCMS'] = (object) array('configDirectory' => $this->system);
        $this->site = new stdClass();
        $this->site->siteDirectory = $dir;
        $this->site->manifest = new stdClass();
        $this->site->manifest->id = '3c2f6a1e-8b7d-4e55-9f0a-5d1b2c3e4f62';
        $this->site->manifest->items = array();
    }

    protected function tearDown(): void
    {
        if ($this->hadHaxcms) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        $this->removeTree($this->base);
    }

    private function removeTree($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            is_dir($path) && !is_link($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function call($method, $body = null)
    {
        $context = (new ReflectionClass('PublishingRouteTestContext'))->newInstanceWithoutConstructor();
        $context->apiBasePath = '/x/api';
        $context->routeSuffix = 'v1/publishing';
        $context->method = $method;
        $context->site = $this->site;
        $context->raw = $body === null ? '' : json_encode($body);
        $handler = require __DIR__ . '/../../lib/siteRoutes/v1/publishing.php';
        ob_start();
        $handler($context);
        $raw = ob_get_clean();
        return array('data' => json_decode($raw, true), 'code' => http_response_code());
    }

    private static function optional($over = array())
    {
        return array_merge(array('waypoint' => 'github#pages', 'mode' => 'optional', 'setBy' => 'site', 'on' => true), $over);
    }

    public function testNoSettingsAnswersNoWaypoints()
    {
        $read = $this->call('GET');
        $this->assertSame(200, $read['code']);
        $this->assertSame(array('waypoints' => array(), 'canonical' => null), $read['data']['data']);
    }

    public function testPutSavesAndGetReadsBack()
    {
        $put = $this->call('PUT', array('waypoints' => array(self::optional()), 'canonical' => 'github#pages'));
        $this->assertSame(200, $put['code']);
        $this->assertSame('github#pages', $put['data']['data']['canonical']);
        $read = $this->call('GET');
        $this->assertCount(1, $read['data']['data']['waypoints']);
        $this->assertNull($read['data']['data']['waypoints'][0]['status']);
        $this->assertFileExists($this->system . '/siteData/' . $this->site->manifest->id . '/publishing.json');
        $this->assertFileDoesNotExist($this->site->siteDirectory . '/_config/publishing.json');
    }

    public function testLockedWaypointCantBeRemoved()
    {
        HAXCMSPublishing::setLocked($this->site, array(array('waypoint' => 'sites.example.edu#oer', 'setBy' => 'install')));
        $put = $this->call('PUT', array('waypoints' => array()));
        $this->assertSame(409, $put['code']);
        $this->assertSame('waypoint-locked', $put['data']['data']['reason']);
    }

    public function testBadAddressIsRefused()
    {
        $put = $this->call('PUT', array('waypoints' => array(self::optional(array('address' => 'ftp://example.edu/')))));
        $this->assertSame(400, $put['code']);
        $this->assertSame('invalid-publishing', $put['data']['data']['reason']);
    }

    public function testBodyWithoutWaypointsIsInvalidDocument()
    {
        $put = $this->call('PUT', array());
        $this->assertSame(400, $put['code']);
        $this->assertSame('invalid-document', $put['data']['data']['reason']);
    }
}
