<?php
/**
 * Plugin front-end delivery (haxcms-plugins spec/07 8.3). Invariant: the example plugin's block reaches the appstore
 * autoloader with its haxProperties at an absolute URL under the site; its app points at the site API with the site
 * token; its Merlin module program and elements are served from its assets; a disabled plugin adds no blocks, apps
 * or Merlin options but keeps its elements in the registry; the system engine serves files under system/api; core's
 * appstore entries come first and plugin blocks go through enabledBlocks. Parity: the spec's
 * tests/check-front-end.mjs and haxcms-nodejs test/unit/plugin-front-end.test.cjs.
 */
use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/../../lib/plugins/HAXCMSPluginFrontEnd.php';
include_once __DIR__ . '/../../lib/plugins/HAXCMSPluginRoutes.php';

class PluginFrontEndTest extends TestCase
{
    private $spec;

    protected function setUp(): void
    {
        $this->spec = HAXCMSPluginEngine::defaultSpecDir();
        if (!is_file($this->spec . '/conformance/reference/example/plugin.yaml')) {
            $this->markTestSkipped('plugin spec not found (set HAXCMS_PLUGIN_SPEC_DIR)');
        }
    }

    private function engine($site)
    {
        $e = new HAXCMSPluginEngine(['specDir' => $this->spec, 'site' => $site]);
        $e->load([$this->spec . '/conformance/reference/example'], ['enabled' => ['example'], 'settings' => ['example' => ['greeting' => 'hi']]]);
        return $e;
    }

    public function testAnEnabledPluginsBlockAppMerlinAndElementsReachTheFrontEnd(): void
    {
        $e = $this->engine(['id' => '00000000-0000-4000-8000-000000000001', 'name' => 'demo', 'path' => sys_get_temp_dir()]);
        $base = 'https://haxcms.example.edu/sites/demo/';
        $asset = function ($f) use ($base) {
            return "{$base}x/api/v1/plugins/example/assets/$f";
        };
        $fe = $e->frontEnd($base, ['siteToken' => 'tok']);
        $this->assertSame($asset('awesome-explosion.js'), $fe['autoloader']['awesome-explosion']['import']);
        $this->assertIsArray($fe['autoloader']['awesome-explosion']['haxProperties']);
        $this->assertArrayNotHasKey('awesome-counter', $fe['autoloader'], 'an injected element is not an insertable block');
        // relative to the registry's own address, so it is right on any host (haxtheweb/issues#3513)
        $this->assertSame('./example/assets/awesome-counter.js', $fe['registry']['awesome-counter']);
        $app = null;
        foreach ($fe['apps'] as $a) {
            if (($a['details']['title'] ?? '') === 'Awesome explosions') {
                $app = $a;
            }
        }
        $this->assertSame('https', $app['connection']['protocol']);
        $this->assertSame('haxcms.example.edu/sites/demo/x/api/v1/plugins/example/appstore', $app['connection']['url']);
        $this->assertSame('tok', $app['connection']['headers']['X-HAXCMS-Site-Token']);
        $module = null;
        foreach ($fe['merlin'] as $m) {
            if (($m['program']['kind'] ?? '') === 'module') {
                $module = $m['program']['module'];
            }
        }
        $this->assertSame($asset('explode-program.js'), $module);

        // core first, plugin blocks through enabledBlocks
        $merged = HAXCMSPluginFrontEnd::mergeAppStore(['status' => 200, 'apps' => [['details' => ['title' => 'core']]], 'stax' => [], 'autoloader' => ['grid-plate']], $fe, null);
        $this->assertSame('grid-plate', ((array) $merged['autoloader'])[0]);
        $this->assertSame($asset('awesome-explosion.js'), ((array) $merged['autoloader'])['awesome-explosion']['import']);
        $this->assertSame('core', $merged['apps'][0]['details']['title']);
        $filtered = HAXCMSPluginFrontEnd::mergeAppStore(['status' => 200, 'apps' => [], 'stax' => [], 'autoloader' => ['grid-plate']], $fe, ['grid-plate' => true]);
        $this->assertSame(['grid-plate'], $filtered['autoloader']);

        // off: nothing offered to authors, but placed blocks keep rendering
        $e->disable('example');
        $off = $e->frontEnd($base);
        $this->assertSame([], $off['autoloader']);
        $this->assertSame([], $off['apps']);
        $this->assertSame([], $off['merlin']);
        $this->assertSame('./example/assets/awesome-explosion.js', $off['registry']['awesome-explosion']);
        $this->assertSame([], $off['webmcp']);

        try {
            $e->frontEnd('javascript:alert(1)');
            $this->fail('a base URL that is not http(s) is refused');
        } catch (RuntimeException $ex) {
            $this->assertStringContainsString('http(s)', $ex->getMessage());
        }
    }

    /**
     * haxtheweb/issues#3567: NASA, Sketchfab, Dailymotion and CC Mixter are plugins. Their searches go through this
     * server, as they did in core; a source a plugin serves itself is left as it is.
     */
    public function testPluginMediaSourcesSearchThroughThisServer(): void
    {
        $saved = $GLOBALS['HAXCMS'] ?? null;
        $GLOBALS['HAXCMS'] = (object) ['protocol' => 'https', 'domain' => 'haxcms.example.edu', 'basePath' => '/', 'systemRequestBase' => 'system/api'];
        try {
            $ops = new Operations();
            $ops->params = ['site_token' => 'tok'];
            $broker = new ReflectionMethod(Operations::class, 'brokerAppStoreItem');
            $broker->setAccessible(true);
            $mapOf = new ReflectionMethod(Operations::class, 'generateAppStoreProviderConnectionMap');
            $mapOf->setAccessible(true);
            $map = $mapOf->invoke($ops);
            $only = new ReflectionProperty(Operations::class, 'appStorePluginProviders');
            $only->setAccessible(true);
            foreach (['nasa', 'sketchfab', 'dailymotion', 'ccmixter'] as $id) {
                $files = glob($this->spec . "/optional-plugins/$id/registries/appstore/*.json");
                $app = json_decode(file_get_contents($files[0]), true)['apps'][0];
                $out = json_decode(json_encode($broker->invoke($ops, $app, $map, 'demo', $only->getValue())), true);
                $this->assertSame('https', $out['connection']['protocol'], $id);
                $this->assertSame('haxcms.example.edu', $out['connection']['url'], $id);
                $this->assertStringEndsWith("/providers/$id/search", $out['connection']['operations']['browse']['endPoint']);
                $this->assertSame('tok', $out['connection']['headers']['X-HAXCMS-Site-Token'], $id);
                $this->assertSame($app['connection']['operations']['browse']['resultMap'], $out['connection']['operations']['browse']['resultMap'], $id);
            }
            $own = ['details' => ['title' => 'own'], 'connection' => ['protocol' => 'https', 'url' => 'haxcms.example.edu/x/api/v1/plugins/own/appstore', 'operations' => ['browse' => ['endPoint' => '']]]];
            $this->assertSame($own, $broker->invoke($ops, $own, $map, 'demo', $only->getValue()));
        } finally {
            if ($saved === null) {
                unset($GLOBALS['HAXCMS']);
            } else {
                $GLOBALS['HAXCMS'] = $saved;
            }
        }
    }

    public function testTheSystemEngineServesPluginFilesUnderSystemApi(): void
    {
        $e = $this->engine(null);
        $fe = $e->frontEnd('https://haxcms.example.edu/');
        $module = null;
        foreach ($fe['merlin'] as $m) {
            if (($m['program']['kind'] ?? '') === 'module') {
                $module = $m['program']['module'];
            }
        }
        $this->assertSame('https://haxcms.example.edu/system/api/v1/plugins/example/assets/explode-program.js', $module);
    }

    public function testBaseUrlIsTheSitesAbsoluteUrl(): void
    {
        $haxcms = (object) ['protocol' => 'https', 'domain' => 'haxcms.example.edu', 'basePath' => '/', 'sitesDirectory' => 'sites'];
        $this->assertSame('https://haxcms.example.edu/sites/my%20site/', HAXCMSPluginFrontEnd::baseUrl($haxcms, 'my site'));
        $this->assertSame('https://haxcms.example.edu/', HAXCMSPluginFrontEnd::baseUrl($haxcms));
    }

    public function testElementsJsonAnswersTheRegistryAsAPlainPublicMap(): void
    {
        $m = new ReflectionMethod(HAXCMSPluginRoutes::class, 'elements');
        $m->setAccessible(true);
        $get = (object) ['method' => 'GET'];
        $this->assertFalse($m->invoke(null, 'contributions', null, $get), 'another route is not answered here');
        $this->assertFalse($m->invoke(null, 'elements.json', null, (object) ['method' => 'POST']));
        ob_start();
        $answered = $m->invoke(null, 'elements.json', null, $get);
        $body = ob_get_clean();
        $this->assertTrue($answered);
        // a plain registry map (no API envelope), {} when no plugin has elements
        $this->assertSame('{}', $body);
    }

    /** haxtheweb/issues#3515: the same list haxcms-nodejs gives, one refused tool for every rule. */
    public function testPluginsOfferTheWebMCPToolsTheirOperationsAllow(): void
    {
        $dir = $this->spec . '/conformance/fixtures/fx-webmcp';
        $site = ['id' => '00000000-0000-4000-8000-000000000001', 'name' => 'demo', 'path' => sys_get_temp_dir()];
        $e = new HAXCMSPluginEngine(['specDir' => $this->spec, 'site' => $site]);
        $e->load([$dir], ['enabled' => ['fx-webmcp']]);
        $fe = $e->frontEnd('https://haxcms.example.edu/sites/demo/');
        $this->assertJsonStringEqualsJsonString(file_get_contents("$dir/tools.expected.json"), json_encode($fe['webmcp']));
        // an operation with no inputs still has a JSON object of them
        $this->assertStringContainsString('"properties":{}', json_encode($fe['webmcp']));

        $open = (object) ['manifest' => json_decode('{"metadata":{"site":{"name":"demo","settings":{"private":false}}}}')];
        $names = array_column(HAXCMSPluginFrontEnd::publicTools($fe, $open), 'name');
        $this->assertSame(['fx_webmcp_notes', 'fx_webmcp_note'], $names, 'only tier 0 is for anyone');
        $open->manifest->metadata->site->settings->private = true;
        $this->assertSame([], HAXCMSPluginFrontEnd::publicTools($fe, $open), 'and none on a private site');
        $this->assertSame([], HAXCMSPluginFrontEnd::publicTools($fe, null));

        $system = new HAXCMSPluginEngine(['specDir' => $this->spec, 'site' => null]);
        $system->load([$dir], ['enabled' => ['fx-webmcp']]);
        $this->assertSame([], $system->frontEnd('https://haxcms.example.edu/')['webmcp']);
    }

    public function testWebMCPJsonAnswersWithoutCredentials(): void
    {
        $m = new ReflectionMethod(HAXCMSPluginRoutes::class, 'elements');
        $m->setAccessible(true);
        ob_start();
        $answered = $m->invoke(null, 'webmcp.json', null, (object) ['method' => 'GET']);
        $body = ob_get_clean();
        $this->assertTrue($answered);
        $this->assertSame('{"tools":[]}', $body);
        $this->assertContains(['get', '/webmcp.json', false], HAXCMSPluginRoutes::PLATFORM_ROUTES);
    }

    /** haxtheweb/issues#3507: the same vocabulary haxcms-nodejs gives, one refused block for every rule. */
    public function testPluginsSayWhatTheirBlocksTrack(): void
    {
        $dir = $this->spec . '/conformance/fixtures/fx-xapi';
        $site = ['id' => '00000000-0000-4000-8000-000000000001', 'name' => 'demo', 'path' => sys_get_temp_dir()];
        $e = new HAXCMSPluginEngine(['specDir' => $this->spec, 'site' => $site]);
        $e->load([$dir], ['enabled' => ['fx-xapi']]);
        $base = 'https://haxcms.example.edu/sites/demo/';
        // the same document, key order included
        $this->assertSame(
            json_encode(json_decode(file_get_contents("$dir/xapi.expected.json"), true)),
            json_encode($e->frontEnd($base)['xapi'])
        );
        $e->disable('fx-xapi');
        $this->assertSame([], $e->frontEnd($base)['xapi'], 'a disabled plugin counts toward nothing');

        $system = new HAXCMSPluginEngine(['specDir' => $this->spec, 'site' => null]);
        $system->load([$dir], ['enabled' => ['fx-xapi']]);
        $this->assertSame([], $system->frontEnd('https://haxcms.example.edu/')['xapi']);
    }

    public function testXapiJsonIsASitesOwnPublicMap(): void
    {
        $this->assertContains(['get', '/xapi.json', false], HAXCMSPluginRoutes::SITE_PLATFORM_ROUTES);
        $m = new ReflectionMethod(HAXCMSPluginRoutes::class, 'elements');
        $m->setAccessible(true);
        $get = (object) ['method' => 'GET'];
        $this->assertFalse($m->invoke(null, 'xapi.json', null, $get), 'the system has no pages to count');
        ob_start();
        $answered = $m->invoke(null, 'xapi.json', (object) ['manifest' => new stdClass()], $get);
        $body = ob_get_clean();
        $this->assertTrue($answered);
        $this->assertSame('{}', $body);
    }

    public function testPlatformRoutesListElementsJsonWithoutCredentials(): void
    {
        $this->assertContains(['get', '/elements.json', false], HAXCMSPluginRoutes::PLATFORM_ROUTES);
    }
}
