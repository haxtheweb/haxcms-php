<?php
/**
 * GET and PATCH /x/api/v1/site/settings (haxtheweb/issues#3483).
 * Mirrors haxcms-nodejs test/unit/site-settings-routes.test.cjs.
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/siteRoutes/SiteApiRequestContext.php';

class SiteSettingsRouteTestContext extends SiteApiRequestContext
{
    public $sent = null;

    public function getBody()
    {
        return $this->sent;
    }
}

class SiteSettingsRouteTestManifest extends stdClass
{
    public $title = 'Demo';
    public $items = array();
    public $metadata;
    private $calls;

    public function __construct($calls)
    {
        $this->calls = $calls;
        $this->metadata = json_decode('{"site":{"name":"demo"}}');
    }

    public function save($reorganize = true)
    {
        $this->calls->append('save');
    }
}

class SiteSettingsRouteTestSite
{
    public $manifest;
    private $calls;

    public function __construct($calls)
    {
        $this->calls = $calls;
        $this->manifest = new SiteSettingsRouteTestManifest($calls);
    }

    public function rebuildManagedFiles()
    {
        $this->calls->append('managed');
    }

    public function updateAlternateFormats()
    {
        $this->calls->append('alternate');
    }

    public function gitCommit($message)
    {
        $this->calls->append('commit');
    }
}

class SiteSettingsRouteTest extends TestCase
{
    private $calls;
    private $site;
    private $plugins;

    protected function setUp(): void
    {
        http_response_code(200);
        $this->plugins = getenv('HAXCMS_PLUGINS');
        putenv('HAXCMS_PLUGINS=off');
        $this->calls = new ArrayObject();
        $this->site = new SiteSettingsRouteTestSite($this->calls);
    }

    protected function tearDown(): void
    {
        putenv($this->plugins === false ? 'HAXCMS_PLUGINS' : 'HAXCMS_PLUGINS=' . $this->plugins);
    }

    private function call($method, $body = null)
    {
        $context = (new ReflectionClass('SiteSettingsRouteTestContext'))->newInstanceWithoutConstructor();
        $context->apiBasePath = '/x/api';
        $context->routeSuffix = 'v1/site/settings';
        $context->method = $method;
        $context->site = $this->site;
        $context->sent = $body;
        $handler = require __DIR__ . '/../../lib/siteRoutes/v1/siteSettings.php';
        ob_start();
        $handler($context);
        $answer = json_decode(ob_get_clean(), true);
        return array('data' => $answer['data'], 'code' => http_response_code());
    }

    public function testGetAnswersTheSettings(): void
    {
        $read = $this->call('GET');
        $this->assertSame(200, $read['code']);
        $this->assertSame('Demo', $read['data']['settings']['title']);
        $this->assertNull($read['data']['settings']['license']);
        $this->assertSame(array(), $this->calls->getArrayCopy());
    }

    public function testPatchSavesAndRebuildsTheGeneratedFiles(): void
    {
        $saved = $this->call('PATCH', array('settings' => array('title' => 'New', 'authorName' => 'Ada')));
        $this->assertSame(200, $saved['code']);
        $this->assertSame('Ada', $saved['data']['settings']['authorName']);
        $this->assertSame('Ada', $this->site->manifest->metadata->author->name);
        $this->assertGreaterThan(0, $this->site->manifest->metadata->site->updated);
        $this->assertSame(array('save', 'managed', 'alternate', 'commit'), $this->calls->getArrayCopy());
    }

    public function testARefusedValueNamesTheSettingAndWritesNothing(): void
    {
        $refused = $this->call('PATCH', array('settings' => array('title' => 'New', 'license' => 'mine')));
        $this->assertSame(400, $refused['code']);
        $this->assertSame('license', $refused['data']['setting']);
        $this->assertSame('Demo', $this->site->manifest->title);
        $none = $this->call('PATCH', array());
        $this->assertSame(400, $none['code']);
        $this->assertSame(array(), $this->calls->getArrayCopy());
    }

    public function testNoSiteAnswers404(): void
    {
        $this->site = null;
        $this->assertSame(404, $this->call('GET')['code']);
    }
}
