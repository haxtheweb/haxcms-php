<?php
/**
 * GET and PUT /x/api/v1/lineage (haxtheweb/issues#2743).
 * Mirrors haxcms-nodejs test/unit/lineage-routes.test.cjs.
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/siteRoutes/SiteApiRequestContext.php';
require_once __DIR__ . '/../../lib/HAXCMSLineage.php';

class LineageRouteTestContext extends SiteApiRequestContext
{
    public $raw = '';

    public function getRawBody()
    {
        return $this->raw;
    }
}

class LineageRouteTest extends TestCase
{
    private $base;
    private $site;

    protected function setUp(): void
    {
        http_response_code(200);
        $this->base = sys_get_temp_dir() . '/hax-lineage-route-' . bin2hex(random_bytes(6));
        $dir = $this->base . '/sites/demo';
        mkdir($dir, 0700, true);
        $this->site = new stdClass();
        $this->site->siteDirectory = $dir;
        $this->site->manifest = new stdClass();
        $this->site->manifest->id = '3c2f6a1e-8b7d-4e55-9f0a-5d1b2c3e4f60';
        $this->site->manifest->items = array();
    }

    protected function tearDown(): void
    {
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

    private static function entry($over = array())
    {
        return array_merge(array(
            'title' => 'Intro to the Web',
            'source' => 'https://course.example.edu/intro/',
            'author' => array('name' => 'Example University'),
            'license' => array('id' => 'CC-BY-4.0', 'url' => 'https://creativecommons.org/licenses/by/4.0/'),
            'modified' => false,
            'date' => '2026-09-01',
        ), $over);
    }

    private function call($method, $body = null)
    {
        $context = (new ReflectionClass('LineageRouteTestContext'))->newInstanceWithoutConstructor();
        $context->apiBasePath = '/x/api';
        $context->routeSuffix = 'v1/lineage';
        $context->method = $method;
        $context->site = $this->site;
        $context->raw = $body === null ? '' : json_encode($body);
        $handler = require __DIR__ . '/../../lib/siteRoutes/v1/lineage.php';
        ob_start();
        $handler($context);
        $raw = ob_get_clean();
        return array('data' => json_decode($raw, true), 'code' => http_response_code());
    }

    public function testNoLineageAnswersNoEntries()
    {
        $read = $this->call('GET');
        $this->assertSame(200, $read['code']);
        $this->assertSame(array(), $read['data']['data']['entries']);
    }

    public function testPutSavesThenOnlyAcceptsExtensions()
    {
        $first = $this->call('PUT', array('entries' => array(self::entry())));
        $this->assertSame(200, $first['code']);
        $this->assertCount(1, $first['data']['data']['entries']);
        $extended = $this->call('PUT', array('entries' => array(
            self::entry(),
            self::entry(array('title' => 'Remix', 'modified' => true, 'date' => '2026-11-01')),
        )));
        $this->assertSame(200, $extended['code']);
        $rewrite = $this->call('PUT', array('entries' => array(self::entry(array('title' => 'Not the original')))));
        $this->assertSame(409, $rewrite['code']);
        $this->assertSame('lineage-not-extended', $rewrite['data']['data']['reason']);
        $read = $this->call('GET');
        $this->assertCount(2, $read['data']['data']['entries']);
    }

    public function testALineageThatBreaksTheRulesIs400()
    {
        $bad = $this->call('PUT', array('entries' => array(self::entry(array('source' => 'javascript:alert(1)')))));
        $this->assertSame(400, $bad['code']);
        $this->assertSame('invalid-lineage', $bad['data']['data']['reason']);
        $empty = $this->call('PUT', array());
        $this->assertSame(400, $empty['code']);
    }
}
