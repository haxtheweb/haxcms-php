<?php
use PHPUnit\Framework\TestCase;

/**
 * The plugins a Kit turns on at site creation (haxtheweb/issues#3521). Mirrors haxcms-nodejs
 * test/unit/kit-plugins.test.cjs: build.plugins narrows the Kit's site.plugins; ids the Kit doesn't name, that are
 * invalid or not installed are reported; with no build.plugins every plugin the Kit names is turned on; an empty
 * build.plugins turns nothing on; plugins off reports each; dependency order; site.plugins parsing; the request
 * shape check createSite uses.
 */
class KitPluginsTest extends TestCase
{
    private $spec;
    private $haxcms;
    private static $root = null;
    private static $sites = 0;

    public static function tearDownAfterClass(): void
    {
        if (self::$root) {
            self::removeTree(self::$root);
            self::$root = null;
        }
    }

    private static function removeTree($dir)
    {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);
            return;
        }
        foreach (scandir($dir) as $e) {
            if ($e !== '.' && $e !== '..') {
                self::removeTree("$dir/$e");
            }
        }
        @rmdir($dir);
    }

    protected function setUp(): void
    {
        $this->spec = HAXCMSPluginEngine::defaultSpecDir();
        if (!is_file($this->spec . '/schema/plugin.schema.json')) {
            $this->markTestSkipped('plugin spec not found (set HAXCMS_PLUGIN_SPEC_DIR)');
        }
        if (!is_dir($this->spec . '/optional-plugins/log')) {
            $this->markTestSkipped('the spec copy carries no optional plugins');
        }
        putenv('HAXCMS_PLUGIN_DIRS');
        putenv('HAXCMS_PLUGINS');
        HAXCMSPluginSystem::reset();
        $this->haxcms = $GLOBALS['HAXCMS'] ?? null;
        $GLOBALS['HAXCMS'] = new class {
            public function getDeploymentProfile()
            {
                return 'self-hosted-multi-site';
            }
        };
    }

    protected function tearDown(): void
    {
        $GLOBALS['HAXCMS'] = $this->haxcms;
        putenv('HAXCMS_PLUGIN_DIRS');
        putenv('HAXCMS_PLUGINS');
        HAXCMSPluginSystem::configure([]);
        HAXCMSPluginSystem::reset();
    }

    /** A real site folder with one page, a new one per test. */
    private function site()
    {
        if (!self::$root) {
            self::$root = HAXCMSPluginEngine::tempDir('haxcms-kit-plugins-');
        }
        $root = self::$root;
        self::$sites++;
        $name = 'kit' . self::$sites;
        $dir = "$root/_sites/$name";
        mkdir("$dir/pages/item-home", 0775, true);
        file_put_contents("$dir/pages/item-home/index.html", '<p>Home.</p>');
        file_put_contents("$dir/site.json", json_encode([
            'id' => sprintf('8b3e4c5d-6f70-4a81-9cad-%012d', self::$sites), 'title' => 'Kit', 'author' => '', 'description' => '',
            'license' => 'by-sa', 'metadata' => ['site' => ['name' => $name], 'theme' => ['element' => 'clean-one']],
            'items' => [[
                'id' => 'item-home', 'indent' => 0, 'location' => 'pages/item-home/index.html', 'order' => 0,
                'parent' => null, 'title' => 'Home', 'slug' => 'home', 'description' => '', 'metadata' => new stdClass(),
            ]],
        ]));
        $m = new JSONOutlineSchema();
        $m->load("$dir/site.json");
        $site = new stdClass();
        $site->directory = "$root/_sites";
        $site->manifest = $m;
        HAXCMSPluginSystem::configure(['root' => $root]);
        return ['site' => $site, 'o' => ['root' => $root, 'user' => HAXCMSPluginSystem::userRecord('admin')]];
    }

    private function siteEnabled($s)
    {
        $out = [];
        foreach (HAXCMSPluginSystem::registry($s['site'], $s['o']) as $e) {
            if (($e['scope'] ?? null) === 'site') {
                $out[] = $e['id'];
            }
        }
        return $out;
    }

    private function kit(array $plugins)
    {
        return ['site' => ['name' => 'kit', 'plugins' => $plugins]];
    }

    public function testBuildPluginsNarrowsTheKitsListAndReportsTheRest(): void
    {
        $s = $this->site();
        $r = KitPlugins::enableKitPlugins(
            $s['site'],
            $this->kit(['log', 'not-a-real-plugin']),
            ['log', 'not-a-real-plugin', 'feeds', 'Bad_Id'],
            $s['o']
        );
        $this->assertSame([
            'enabled' => ['log'],
            'skipped' => [
                ['id' => 'feeds', 'reason' => 'not-in-kit'],
                ['id' => 'Bad_Id', 'reason' => 'invalid-id'],
                ['id' => 'not-a-real-plugin', 'reason' => 'not-installed'],
            ],
        ], $r);
        $this->assertSame(['log'], $this->siteEnabled($s));
    }

    public function testAnImportTurnsOnOnlyWhatThePersonKept(): void
    {
        $s = $this->site();
        $this->assertNull(KitPlugins::enableImportPlugins($s['site'], null, $s['o']));
        $this->assertNull(KitPlugins::enableImportPlugins($s['site'], [], $s['o']));
        $this->assertSame([], $this->siteEnabled($s));
        $r = KitPlugins::enableImportPlugins($s['site'], ['log', 'not-a-real-plugin', 'Bad_Id'], $s['o']);
        $this->assertSame([
            'enabled' => ['log'],
            'skipped' => [
                ['id' => 'Bad_Id', 'reason' => 'invalid-id'],
                ['id' => 'not-a-real-plugin', 'reason' => 'not-installed'],
            ],
        ], $r);
        $this->assertSame(['log'], $this->siteEnabled($s));
    }

    public function testWithNoBuildPluginsEveryPluginTheKitNamesIsTurnedOn(): void
    {
        $s = $this->site();
        $r = KitPlugins::enableKitPlugins($s['site'], $this->kit(['log']), null, $s['o']);
        $this->assertSame(['enabled' => ['log'], 'skipped' => []], $r);
        $this->assertSame(['log'], $this->siteEnabled($s));
    }

    public function testAnEmptyBuildPluginsTurnsNothingOn(): void
    {
        $s = $this->site();
        $r = KitPlugins::enableKitPlugins($s['site'], $this->kit(['log']), [], $s['o']);
        $this->assertSame(['enabled' => [], 'skipped' => []], $r);
        $this->assertSame([], $this->siteEnabled($s));
    }

    public function testAKitThatNamesNoPluginsGivesNoResult(): void
    {
        $s = $this->site();
        $this->assertNull(KitPlugins::enableKitPlugins($s['site'], ['site' => ['name' => 'plain']], null, $s['o']));
    }

    public function testWithPluginsOffEachIsReported(): void
    {
        $s = $this->site();
        putenv('HAXCMS_PLUGINS=off');
        $r = KitPlugins::enableKitPlugins($s['site'], $this->kit(['log']), null, $s['o']);
        $this->assertSame([
            'enabled' => [],
            'skipped' => [['id' => 'log', 'reason' => 'plugins-unavailable']],
        ], $r);
    }

    public function testDependenciesTheKitAlsoNamesGoFirst(): void
    {
        $this->assertSame(['a', 'b', 'c'], KitPlugins::dependencyOrder(['b', 'a', 'c'], ['b' => ['a'], 'c' => ['b']]));
        $this->assertSame(['z', 'x', 'y'], KitPlugins::dependencyOrder(['x', 'y', 'z'], ['x' => ['y'], 'y' => ['x']]));
        $this->assertSame(['b'], KitPlugins::dependencyOrder(['b'], ['b' => ['outside']]));
    }

    public function testSitePluginsIsReadAsAListOfValidIdsEachOnce(): void
    {
        $this->assertSame(['log', 'feeds'], KitPlugins::declaredPlugins(['site' => ['plugins' => ['log', 'log', 'Bad', 3, 'feeds']]]));
        $this->assertSame([], KitPlugins::declaredPlugins(['site' => []]));
        $this->assertSame([], KitPlugins::declaredPlugins(null));
    }

    public function testTheRequestShapeCheck(): void
    {
        $this->assertTrue(KitPlugins::validRequest(null));
        $this->assertTrue(KitPlugins::validRequest([]));
        $this->assertTrue(KitPlugins::validRequest(['log']));
        $this->assertFalse(KitPlugins::validRequest('log'));
        $this->assertFalse(KitPlugins::validRequest([1]));
        $this->assertFalse(KitPlugins::validRequest(['log' => true]));
    }
}
