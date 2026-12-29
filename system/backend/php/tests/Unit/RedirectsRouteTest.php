<?php
/**
 * GET, POST and DELETE /x/api/v1/redirects (haxtheweb/issues#3580).
 * haxcms-nodejs runs the same steps over HTTP in
 * test/unit/app-server-multisite.test.cjs.
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/siteRoutes/SiteApiRequestContext.php';
require_once __DIR__ . '/../../lib/SiteRedirects.php';

class RedirectsRouteTestContext extends SiteApiRequestContext
{
    public $sent = null;

    public function getBody()
    {
        return $this->sent;
    }
}

class RedirectsRouteTestSite
{
    public $siteDirectory;
    public $manifest;
    public $commits = 0;

    public function gitCommit($message)
    {
        $this->commits++;
    }
}

class RedirectsRouteTest extends TestCase
{
    private $site;

    protected function setUp(): void
    {
        http_response_code(200);
        $this->site = new RedirectsRouteTestSite();
        $this->site->siteDirectory = sys_get_temp_dir() . '/haxcms_redirects_route_' . uniqid();
        mkdir($this->site->siteDirectory);
        $this->site->manifest = json_decode('{"id":"7b0f4c1d-2a6e-4d8f-9c35-1e2d3c4b5a69","items":[{"id":"a","slug":"here"}],"metadata":{"site":{"name":"demo"}}}');
    }

    protected function tearDown(): void
    {
        $_GET = array();
        $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->site->siteDirectory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($all as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->site->siteDirectory);
    }

    private function call($method, $body = null, $query = array())
    {
        $_GET = $query;
        $context = (new ReflectionClass('RedirectsRouteTestContext'))->newInstanceWithoutConstructor();
        $context->apiBasePath = '/x/api';
        $context->routeSuffix = 'v1/redirects';
        $context->method = $method;
        $context->site = $this->site;
        $context->sent = $body;
        $handler = require __DIR__ . '/../../lib/siteRoutes/v1/redirects.php';
        ob_start();
        $handler($context);
        $answer = json_decode(ob_get_clean(), true);
        return array('data' => $answer['data'], 'code' => http_response_code());
    }

    public function testListsAddsDeletesAndClears(): void
    {
        $this->assertSame(array('redirects' => array(), 'recording' => true), $this->call('GET')['data']);
        $added = $this->call('POST', array('from' => '/start/', 'item' => 'a'));
        $this->assertSame(200, $added['code']);
        $this->assertEquals(array(array('from' => 'start', 'item' => 'a', 'source' => 'manual')), $added['data']['redirects']);
        $this->assertSame(1, $this->site->commits);

        SiteRedirects::remember($this->site, array('a' => array('slug' => 'was')), array('a' => array('slug' => 'here')));
        $this->assertCount(2, $this->call('GET')['data']['redirects']);
        foreach (array(array(), array('source' => 'manual'), array('from' => 'start', 'source' => 'auto')) as $bad) {
            $this->assertSame(400, $this->call('DELETE', null, $bad)['code']);
        }
        $this->assertSame(array('start'), array_column($this->call('DELETE', null, array('source' => 'auto'))['data']['redirects'], 'from'));
        $this->assertSame(404, $this->call('DELETE', null, array('from' => 'nothing'))['code']);
        http_response_code(200);
        $this->assertSame(array(), $this->call('DELETE', null, array('from' => 'start'))['data']['redirects']);
        $this->assertSame(3, $this->site->commits);
    }

    public function testARefusalSaysWhyAndWritesNothing(): void
    {
        foreach (array(
            array(array('from' => 'here', 'item' => 'a'), 409, 'page-has-address'),
            array(array('from' => 'b', 'item' => 'nobody'), 400, 'unknown-page'),
            array(array('from' => 'b', 'url' => 'javascript:alert(1)'), 400, 'invalid-redirects'),
            array(array('from' => 'b', 'url' => 'https://example.org/' . str_repeat('a', 2100)), 400, 'invalid-document'),
            array(array(), 400, 'invalid-redirects'),
        ) as list($sent, $status, $reason)) {
            $refused = $this->call('POST', $sent);
            $this->assertSame($status, $refused['code'], $reason);
            $this->assertSame($reason, $refused['data']['reason']);
        }
        $this->assertFileDoesNotExist($this->site->siteDirectory . '/_config/settings/redirects.json');
        $this->assertSame(0, $this->site->commits);
    }

    public function testAPlatformThatTurnsSeoSettingsOffRefusesAll(): void
    {
        $this->site->manifest->metadata->platform = json_decode('{"features":{"seoManifest":false}}');
        foreach (array('GET', 'POST', 'DELETE') as $method) {
            $this->assertSame(403, $this->call($method, array('from' => 'b', 'item' => 'a'), array('source' => 'auto'))['code']);
        }
    }
}
