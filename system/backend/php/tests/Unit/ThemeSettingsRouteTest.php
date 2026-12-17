<?php
/**
 * GET and POST /x/api/v1/themes/{themeName}/settings (haxtheweb/issues#3467).
 * Mirrors haxcms-nodejs test/unit/theme-settings-routes.test.cjs. The save
 * rules themselves are the shared THS-* cases
 * (ThemeSettingsConformanceTest); these cover where a form is read from and
 * what the route answers.
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/siteRoutes/SiteApiRequestContext.php';
require_once __DIR__ . '/../../lib/ThemeSettingsForm.php';

class ThemeSettingsRouteTestContext extends SiteApiRequestContext
{
    public $raw = '';

    public function getRawBody()
    {
        return $this->raw;
    }
}

// the theme registry HAXCMS gives the route
class ThemeSettingsRouteTestHaxcms
{
    public function getThemes()
    {
        return json_decode(json_encode(array(
            'clean-one' => array(
                'element' => 'clean-one',
                'path' => '@haxtheweb/clean-one/clean-one.js',
                'settings' => 'lib/settings.json',
            ),
            'plain-theme' => array(
                'element' => 'plain-theme',
                'path' => '@haxtheweb/plain-theme/plain-theme.js',
            ),
        )));
    }
}

// a site whose build is a temp folder
class ThemeSettingsRouteTestSite
{
    public $siteDirectory;
    public $manifest;
    public $build;

    public function localBuildFile($rel)
    {
        $file = $this->build . '/' . $rel;
        return is_file($file) ? $file : null;
    }
}

class ThemeSettingsRouteTest extends TestCase
{
    const FORM = array(
        'configure' => array(
            array('property' => 'tagline', 'title' => 'Tagline', 'inputMethod' => 'textfield'),
            array('property' => 'counter', 'title' => 'Counter', 'inputMethod' => 'boolean'),
            array('property' => 'secret', 'inputMethod' => 'textfield', 'x-secret' => true),
        ),
    );

    private $base;
    private $site;
    private $previousHaxcms;

    protected function setUp(): void
    {
        http_response_code(200);
        $this->base = sys_get_temp_dir() . '/hax-theme-settings-route-' . bin2hex(random_bytes(6));
        $dir = $this->base . '/sites/demo';
        mkdir($dir, 0700, true);
        $build = $this->base . '/build/es6/node_modules';
        mkdir($build . '/@haxtheweb/clean-one/lib', 0700, true);
        file_put_contents($build . '/@haxtheweb/clean-one/lib/settings.json', json_encode(self::FORM));
        file_put_contents(
            $build . '/@haxtheweb/clean-one/lib/settings.defaults.json',
            json_encode(array('tagline' => 'Hello', 'counter' => true))
        );
        $this->site = new ThemeSettingsRouteTestSite();
        $this->site->siteDirectory = $dir;
        $this->site->build = $build;
        $this->site->manifest = json_decode(json_encode(array(
            'id' => '3c2f6a1e-8b7d-4e55-9f0a-5d1b2c3e4f60',
            'metadata' => array('theme' => array('element' => 'clean-one')),
            'items' => array(),
        )));
        $this->previousHaxcms = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        $GLOBALS['HAXCMS'] = new ThemeSettingsRouteTestHaxcms();
    }

    protected function tearDown(): void
    {
        $GLOBALS['HAXCMS'] = $this->previousHaxcms;
        $this->removeTree($this->base);
    }

    private function removeTree($dir)
    {
        if (!is_dir($dir) || is_link($dir)) {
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

    private function useSiteTheme($theme)
    {
        $this->site->manifest->metadata->theme = json_decode(json_encode($theme));
    }

    private function call($method, $themeName, $body = null)
    {
        $context = (new ReflectionClass('ThemeSettingsRouteTestContext'))->newInstanceWithoutConstructor();
        $context->apiBasePath = '/x/api';
        $context->routeSuffix = 'v1/themes/' . $themeName . '/settings';
        $context->method = $method;
        $context->site = $this->site;
        $context->params = array('themeName' => $themeName);
        $context->raw = $body === null ? '' : json_encode($body);
        $handler = require __DIR__ . '/../../lib/siteRoutes/v1/themeSettings.php';
        ob_start();
        $handler($context);
        $raw = ob_get_clean();
        return array('data' => json_decode($raw, true), 'code' => http_response_code());
    }

    public function testARegistryThemesFormAndDefaultsWithNoDocumentYet()
    {
        $read = $this->call('GET', 'clean-one');
        $this->assertSame(200, $read['code']);
        $this->assertSame('clean-one', $read['data']['data']['theme']);
        $this->assertSame(array('tagline', 'counter'), array_map(function ($f) {
            return $f['property'];
        }, $read['data']['data']['fields']));
        $this->assertSame(array('tagline' => 'Hello', 'counter' => true), $read['data']['data']['values']);
        $this->assertFalse($read['data']['data']['saved']);
    }

    public function testASaveWritesTheValuesInEffect()
    {
        $saved = $this->call('POST', 'clean-one', array('values' => array('counter' => 'off')));
        $this->assertSame(200, $saved['code']);
        $this->assertSame(array('tagline' => 'Hello', 'counter' => false), $saved['data']['data']['values']);
        $this->assertTrue($saved['data']['data']['saved']);
        $this->assertSame(
            "{\n  \"values\": {\n    \"tagline\": \"Hello\",\n    \"counter\": false\n  },\n  \"schemaVersion\": 1\n}\n",
            file_get_contents($this->site->siteDirectory . '/_config/themes/clean-one.json')
        );
        $read = $this->call('GET', 'clean-one');
        $this->assertSame(array('tagline' => 'Hello', 'counter' => false), $read['data']['data']['values']);
    }

    public function testARefusedSaveIs400AndWritesNothing()
    {
        $refused = $this->call('POST', 'clean-one', array('values' => array('secret' => 'k')));
        $this->assertSame(400, $refused['code']);
        $this->assertSame('unknown-setting', $refused['data']['data']['reason']);
        $this->assertFalse(is_dir($this->site->siteDirectory . '/_config/themes'));
    }

    /**
     * haxtheweb/issues#3542 E6: a site on a theme with no settings read them
     * on every load and logged a 404 each time. Same cases in haxcms-nodejs
     * theme-settings-routes.test.cjs.
     */
    public function testAThemeWithoutAFormReadsAsAnEmptyFormAndCannotBeSaved()
    {
        $read = $this->call('GET', 'plain-theme');
        $this->assertSame(200, $read['code']);
        $this->assertSame(array('theme' => 'plain-theme', 'fields' => array(), 'values' => array(), 'saved' => false), $read['data']['data']);
        http_response_code(200);
        $this->assertSame(404, $this->call('POST', 'plain-theme', array('values' => array('tagline' => 'x')))['code']);
    }

    public function testUnknownThemeAndBadNameAre404()
    {
        foreach (array('not-a-theme', '../clean-one', '') as $name) {
            http_response_code(200);
            $this->assertSame(404, $this->call('GET', $name)['code'], $name);
        }
    }

    public function testASitesOwnThemeNamesItsFormInSiteJson()
    {
        $this->useSiteTheme(array(
            'element' => 'custom-geo-theme',
            'path' => './custom/build/custom.es6.js',
            'settings' => './custom/theme-settings.json',
        ));
        mkdir($this->site->siteDirectory . '/custom', 0700, true);
        file_put_contents($this->site->siteDirectory . '/custom/theme-settings.json', json_encode(self::FORM));
        $read = $this->call('GET', 'custom-geo-theme');
        $this->assertSame(200, $read['code']);
        $this->assertSame(array(), $read['data']['data']['values']);
        http_response_code(200);
        $this->assertSame(404, $this->call('GET', 'custom-other-theme')['code']);
    }

    public function testSiteJsonCannotGiveARegistryThemeADifferentForm()
    {
        $this->useSiteTheme(array(
            'element' => 'plain-theme',
            'path' => '@haxtheweb/plain-theme/plain-theme.js',
            'settings' => 'custom/theme-settings.json',
        ));
        mkdir($this->site->siteDirectory . '/custom', 0700, true);
        file_put_contents($this->site->siteDirectory . '/custom/theme-settings.json', json_encode(self::FORM));
        // the registry's entry (no form) is what counts: an empty form, not
        // the one site.json names
        $read = $this->call('GET', 'plain-theme');
        $this->assertSame(200, $read['code']);
        $this->assertSame(array(), $read['data']['data']['fields']);
    }

    public function testAFormReachedThroughALinkOutOfTheSiteIsNoForm()
    {
        $this->useSiteTheme(array(
            'element' => 'custom-geo-theme',
            'path' => './custom/build/custom.es6.js',
            'settings' => 'custom/theme-settings.json',
        ));
        $outside = $this->base . '/outside';
        mkdir($outside, 0700, true);
        file_put_contents($outside . '/theme-settings.json', json_encode(self::FORM));
        symlink($outside, $this->site->siteDirectory . '/custom');
        // the site's own theme with no readable form: an empty form
        $read = $this->call('GET', 'custom-geo-theme');
        $this->assertSame(200, $read['code']);
        $this->assertSame(array(), $read['data']['data']['fields']);
        http_response_code(200);
        $this->assertSame(404, $this->call('POST', 'custom-geo-theme', array('values' => array('tagline' => 'x')))['code']);
    }
}
