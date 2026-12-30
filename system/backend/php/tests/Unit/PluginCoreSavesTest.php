<?php
/**
 * What plugins hear when a region, a template, a theme's settings or a
 * system setting is saved (haxtheweb/issues#3564): the plugin spec's shared
 * cases (conformance/core-saves.json, which haxcms-nodejs runs too,
 * plugin-core-saves.test.cjs) through the route handlers, first with the
 * fixture plugin on and then with no plugin. Then what only this backend can
 * show: a moved file's regions, the writes core makes on its own, and a hook
 * that throws.
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/PluginOutlineHooksTest.php';
require_once __DIR__ . '/SystemRoutesSettingsTest.php';
require_once __DIR__ . '/../../lib/siteRoutes/SiteApiRequestContext.php';
require_once __DIR__ . '/../../lib/systemRoutes/SystemApiRequestContext.php';
require_once __DIR__ . '/../../lib/plugins/HAXCMSPluginSaves.php';
require_once __DIR__ . '/../../lib/FileRelocation.php';
require_once __DIR__ . '/../../lib/KitConfig.php';
require_once __DIR__ . '/../../lib/ThemeSettingsService.php';

class PluginCoreSavesContext extends SiteApiRequestContext
{
    public $raw = '';

    public function getRawBody()
    {
        return $this->raw;
    }
}

class PluginCoreSavesHaxcms extends SettingsRouteFakeHaxcms
{
    public function getThemes()
    {
        return json_decode('{"clean-one":{"name":"clean-one","element":"clean-one"},"clean-two":{"name":"clean-two","element":"clean-two"}}');
    }
}

class PluginCoreSavesTest extends TestCase
{
    private static $shared;
    private $saved;
    private $root;
    private $dirName;
    private $site;

    /**
     * The cases and their fixture plugin come from haxtheweb/haxcms-plugins.
     * The spec copy is used once it carries them; until then, the same files
     * kept in tests/fixtures/plugin-core-saves.
     */
    private static function conformanceDir()
    {
        $carried = HAXCMSPluginEngine::defaultSpecDir() . '/conformance';
        return is_file($carried . '/core-saves.json') ? $carried : dirname(__DIR__) . '/fixtures/plugin-core-saves';
    }

    private static function shared()
    {
        if (self::$shared === null) {
            self::$shared = json_decode(file_get_contents(self::conformanceDir() . '/core-saves.json'), true);
        }
        return self::$shared;
    }

    protected function setUp(): void
    {
        $this->saved = array('haxcms' => $GLOBALS['HAXCMS'] ?? null, 'get' => $_GET, 'server' => $_SERVER);
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        $this->dirName = 'fixtures_core_saves_' . uniqid();
        $this->root = HAXCMS_ROOT . '/' . $this->dirName;
        putenv('HAXCMS_PLUGINS');
        $this->usePlugin(true);
        $this->buildSite();
    }

    protected function tearDown(): void
    {
        putenv('HAXCMS_PLUGINS');
        putenv('HAXCMS_PLUGIN_DIRS');
        HAXCMSPluginSystem::reset();
        $_GET = $this->saved['get'];
        $_SERVER = $this->saved['server'];
        if ($this->saved['haxcms'] !== null) {
            $GLOBALS['HAXCMS'] = $this->saved['haxcms'];
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        JosIndexStorage::removeTree($this->root);
        http_response_code(200);
    }

    private function usePlugin($on): void
    {
        putenv($on ? 'HAXCMS_PLUGIN_DIRS=' . self::conformanceDir() . '/fixtures/' . self::shared()['setup']['plugin'] : 'HAXCMS_PLUGIN_DIRS');
        HAXCMSPluginSystem::reset();
    }

    private function buildSite(): void
    {
        $setup = self::shared()['setup'];
        $config = $this->root . '/_config';
        $dir = $this->root . '/saves';
        mkdir($config . '/settings', 0777, true);
        mkdir($dir . '/custom', 0777, true);
        mkdir($dir . '/files', 0777, true);
        file_put_contents($config . '/config.json', '{}');
        file_put_contents($dir . '/custom/settings.json', json_encode($setup['theme']['form']));
        file_put_contents($dir . '/site.json', json_encode(array(
            'id' => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4e',
            'title' => 'Saves',
            'author' => '',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => array(
                'site' => array('name' => 'saves', 'settings' => array('pathauto' => false)),
                'theme' => array(
                    'element' => $setup['theme']['element'],
                    'path' => './custom/build/custom.es6.js',
                    'settings' => 'custom/settings.json',
                ),
            ),
            'items' => array(),
        )));
        $haxcms = new PluginCoreSavesHaxcms();
        $haxcms->configDirectory = $config;
        $haxcms->coreConfigPath = $config . '/core/';
        $haxcms->validRequestToken = true;
        $haxcms->sitesDirectory = $this->dirName;
        $haxcms->superUser = (object) array('name' => 'testuser');
        $autoloader = new stdClass();
        foreach ($setup['blocks'] as $tag) {
            $autoloader->{$tag} = "@haxtheweb/$tag/$tag.js";
        }
        $haxcms->config = (object) array('appStore' => (object) array('autoloader' => $autoloader));
        $GLOBALS['HAXCMS'] = $haxcms;
        $this->site = new PluginOutlineTestSite();
        $this->site->load($this->root, '/', 'saves');
        $haxcms->loadedSite = $this->site;
    }

    private function send($method, $address, $body = null): array
    {
        $parts = explode('?', $address, 2);
        $_GET = array();
        if (isset($parts[1])) {
            parse_str($parts[1], $_GET);
        }
        $_SERVER['REQUEST_METHOD'] = $method;
        http_response_code(200);
        $isSite = strpos($parts[0], '/x/api/') === 0;
        $suffix = substr($parts[0], strlen($isSite ? '/x/api/' : '/system/api/'));
        $context = (new ReflectionClass($isSite ? 'PluginCoreSavesContext' : 'SystemApiRequestContext'))->newInstanceWithoutConstructor();
        $context->apiBasePath = $isSite ? '/x/api' : '/system/api';
        $context->routeSuffix = $suffix;
        $context->method = $method;
        $context->params = array();
        if (!$isSite) {
            $context->body = $body === null ? array() : $body;
            $file = 'systemRoutes/v1/settings.php';
        } else {
            $context->site = $this->site;
            $context->raw = $body === null ? '' : json_encode($body);
            $names = explode('/', $suffix);
            if ($names[1] === 'entities') {
                $context->params = array('type' => $names[2], 'key' => $names[3] ?? null);
                $file = 'siteRoutes/v1/entityRecords.php';
            } elseif ($names[1] === 'templates') {
                $context->params = array('key' => $names[2]);
                $file = 'siteRoutes/v1/templateFiles.php';
            } else {
                $context->params = array('themeName' => $names[2]);
                $file = 'siteRoutes/v1/themeSettings.php';
            }
        }
        $handler = require __DIR__ . '/../../lib/' . $file;
        ob_start();
        $handler($context);
        $raw = ob_get_clean();
        $answer = json_decode($raw, true);
        return array('status' => http_response_code(), 'data' => $answer['data'] ?? null, 'raw' => $raw);
    }

    private function logs(): array
    {
        $out = array();
        foreach (array(HAXCMSPluginSystem::host($this->site), HAXCMSPluginSystem::systemHost()) as $host) {
            $lines = array();
            foreach ($host->log as $entry) {
                if (($entry['plugin'] ?? '') === self::shared()['setup']['plugin'] && preg_match('/^entity\.(before|after)\.(create|update|delete) /', $entry['message'])) {
                    $lines[] = $entry['message'];
                }
            }
            $out[] = $lines;
        }
        return $out;
    }

    private function heardIn(callable $work): array
    {
        $from = array_map('count', $this->logs());
        $result = $work();
        $heard = array();
        foreach ($this->logs() as $i => $lines) {
            $heard = array_merge($heard, array_slice($lines, $from[$i]));
        }
        return array($result, $heard);
    }

    private function storageOf($type)
    {
        return new JosIndexStorage((new EntityRegistry($this->site))->getDefinition($type), array('site' => $this->site));
    }

    private function runCases($on): void
    {
        $this->usePlugin($on);
        foreach (self::shared()['cases'] as $case) {
            foreach ($case['seed'] ?? array() as $seed) {
                $this->storageOf($seed['type'])->put($seed['record']);
            }
            foreach ($case['steps'] as $step) {
                $request = $step['request'];
                $label = $case['id'] . ': ' . $request['method'] . ' ' . $request['path'];
                list($answer, $heard) = $this->heardIn(function () use ($request) {
                    return $this->send($request['method'], $request['path'], $request['body'] ?? null);
                });
                $this->assertSame($on || !isset($step['off']) ? $step['status'] : $step['off'], $answer['status'], $label . ' ' . $answer['raw']);
                $this->assertSame($on ? $step['heard'] : array(), $heard, $label);
                foreach ($on ? $step['data'] ?? array() : array() as $key => $value) {
                    $this->assertSame($value, $answer['data'][$key] ?? null, $label . ' ' . $key);
                }
            }
        }
    }

    public function testTheSharedCasesWithThePluginOn(): void
    {
        $this->runCases(true);
    }

    public function testTheSharedCasesWithNoPluginOn(): void
    {
        $this->runCases(false);
    }

    private static function region($id, $title, $content): array
    {
        return array(
            'id' => $id,
            'title' => $title,
            'metadata' => array('region' => 'footerPrimary', 'visibility' => 'everywhere', 'page' => null),
            'content' => $content,
        );
    }

    public function testAMovedFilesRegionsAndThemeSettingsAreUpdatesAndAVetoMovesNothing(): void
    {
        $regions = $this->storageOf('region');
        $regions->put(self::region('r-image', 'Image', '<img src="files/one.jpg" alt="">'));
        $theme = self::shared()['setup']['theme']['element'];
        ThemeSettingsForm::storageFor($this->site)->write($theme, array('values' => array('tagline' => 'files/one.jpg')));
        $moved = 0;
        $move = function ($from, $to) use (&$moved) {
            return FileRelocation::relocate($this->site, array($from => $to), array('move' => function () use (&$moved) {
                $moved++;
            }));
        };
        list(, $heard) = $this->heardIn(function () use ($move) {
            return $move('files/one.jpg', 'files/two.jpg');
        });
        $this->assertSame(1, $moved);
        $this->assertStringContainsString('files/two.jpg', $regions->get('r-image')['content']);
        $this->assertSame('files/two.jpg', ThemeSettingsForm::storageFor($this->site)->read($theme)['values']['tagline']);
        $this->assertSame(array(
            'entity.before.update region r-image was',
            "entity.before.update theme-settings $theme [tagline] was",
            'entity.after.update region r-image was',
            "entity.after.update theme-settings $theme [tagline] was",
        ), $heard);
        try {
            $move('files/two.jpg', 'files/forbidden.jpg');
            $this->fail('the veto did not stop the move');
        } catch (FileFolderException $e) {
            $this->assertSame('fx-core-saves: forbidden', $e->getMessage());
        }
        $this->assertSame(1, $moved, 'no file moved');
        $this->assertStringContainsString('files/two.jpg', $regions->get('r-image')['content']);
    }

    public function testWhatCoreWritesOnItsOwnFiresNothing(): void
    {
        list(, $heard) = $this->heardIn(function () {
            $this->assertTrue(HAXCMSThemeSettingsService::persistDetectedThemeDefaults($GLOBALS['HAXCMS'], array('clean-one' => true)));
            KitConfig::apply($this->site, json_decode(json_encode(array('regions' => array(self::region('r-new', 'forbidden', ''))))));
        });
        $this->assertSame(array(), $heard);
        $this->assertNotNull($this->storageOf('region')->get('r-new'));
    }

    public function testAHookThatThrowsChangesNothingAboutTheSave(): void
    {
        $dir = $this->root . '/fx-core-saves-throws';
        mkdir($dir . '/src/php', 0777, true);
        $from = self::conformanceDir() . '/fixtures/fx-core-saves';
        file_put_contents($dir . '/plugin.yaml', str_replace(
            array('id: fx-core-saves', '[nodejs, php]', "  nodejs: src/nodejs/index.js\n"),
            array('id: fx-core-saves-throws', '[php]', ''),
            file_get_contents($from . '/plugin.yaml')
        ));
        file_put_contents($dir . '/src/php/Plugin.php', '<?php class FxCoreSavesThrowsPlugin { public function __call($n, $a) { throw new Exception("boom"); }'
            . ' public function entityBeforeCreate($ctx) { throw new Exception("boom before"); } public function entityAfterCreate($ctx) { throw new Exception("boom after"); } }');
        putenv('HAXCMS_PLUGIN_DIRS=' . $dir);
        HAXCMSPluginSystem::reset();
        $answer = $this->send('PUT', '/x/api/v1/entities/region/r-throw', self::region('r-throw', 'Kept', '<p>Kept</p>'));
        $this->assertSame(200, $answer['status'], $answer['raw']);
        $this->assertSame('<p>Kept</p>', $this->storageOf('region')->get('r-throw')['content']);
        $log = implode("\n", array_column(HAXCMSPluginSystem::host($this->site)->log, 'message'));
        $this->assertStringContainsString('boom before', $log);
        $this->assertStringContainsString('boom after', $log);
    }
}
