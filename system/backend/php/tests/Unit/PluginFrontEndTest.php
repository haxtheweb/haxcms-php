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
        $this->assertSame($asset('awesome-counter.js'), $fe['registry']['awesome-counter']);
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
        $this->assertSame($asset('awesome-explosion.js'), $off['registry']['awesome-explosion']);

        try {
            $e->frontEnd('javascript:alert(1)');
            $this->fail('a base URL that is not http(s) is refused');
        } catch (RuntimeException $ex) {
            $this->assertStringContainsString('http(s)', $ex->getMessage());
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

    public function testPlatformRoutesListElementsJsonWithoutCredentials(): void
    {
        $this->assertContains(['get', '/elements.json', false], HAXCMSPluginRoutes::PLATFORM_ROUTES);
    }
}
