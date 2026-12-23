<?php
use PHPUnit\Framework\TestCase;

/**
 * A site's own plugin list (haxcms-plugins spec/03, "A site's own plugin list"; haxtheweb/issues#3535).
 * Mirrors haxcms-nodejs test/unit/site-plugin-list.test.cjs:
 *   - turning a static-capable plugin on for a site lists it in the site's public _config/plugins/enabled.json, and
 *     off takes it away; a plugin that isn't static-capable is never listed (load-124)
 *   - a single-site deployment with no plugin records (a site built from its folder alone) runs what the list names,
 *     and a published page carries its output (load-125)
 *   - a shared deployment never reads it (load-126)
 *   - a listed id that isn't installed, static-capable and allowed, or a list that can't be read, is skipped with a
 *     warning (load-127, load-128)
 * A stand-in static-capable plugin is installed in <root>/_plugins, so the test doesn't depend on which optional
 * plugins the spec copy carries.
 */
class SitePluginListTest extends TestCase
{
    private $spec;
    private $haxcms;
    // one HAXcms root for the class: PHP declares the stand-in's class once per process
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
        HAXCMSPluginSystem::reset();
        $this->haxcms = $GLOBALS['HAXCMS'] ?? null;
    }

    protected function tearDown(): void
    {
        $GLOBALS['HAXCMS'] = $this->haxcms;
        putenv('HAXCMS_PLUGIN_DIRS');
        HAXCMSPluginSystem::configure([]);
        HAXCMSPluginSystem::reset();
    }

    private function rrmdir($dir)
    {
        self::removeTree($dir);
    }

    /** The deployment profile HAXcms reports. */
    private function asProfile($profile, $config = null)
    {
        $GLOBALS['HAXCMS'] = new class ($profile, $config) {
            private $profile;
            public $config;
            public function __construct($profile, $config)
            {
                $this->profile = $profile;
                $this->config = $config;
            }
            public function getDeploymentProfile()
            {
                return $this->profile;
            }
        };
        HAXCMSPluginSystem::reset();
    }

    /** The stand-in plugin, installed once in the class's HAXcms root. */
    private static function root()
    {
        if (self::$root) {
            return self::$root;
        }
        $root = HAXCMSPluginEngine::tempDir('haxcms-site-plugin-list-');
        self::$root = $root;
        $plugin = "$root/_plugins/top-strip";
        mkdir("$plugin/src/nodejs", 0775, true);
        mkdir("$plugin/src/php", 0775, true);
        file_put_contents("$plugin/plugin.yaml", implode("\n", [
            'specVersion: "0.1.0"',
            'id: top-strip',
            'uuid: 6b1f0c2e-3a4d-4e5f-8a9b-0c1d2e3f4a5b',
            'title: Top strip',
            'description: A strip first in the body of every page.',
            'version: 0.1.0',
            'category: navigation',
            'icon: icons:info',
            'license: Apache-2.0',
            'runtimes: [nodejs, php]',
            'entry:',
            '  nodejs: src/nodejs/index.js',
            '  php: src/php/Plugin.php',
            'staticCapable: true',
            'capabilities: ["output:inject"]',
            'hooks:',
            '  - name: render.before.body',
            '',
        ]));
        file_put_contents("$plugin/src/nodejs/index.js", 'export default { hooks: { "render.before.body": async (ctx) => { ctx.subject.body.start.unshift("<top-strip></top-strip>"); return ctx.subject; } } };' . "\n");
        file_put_contents("$plugin/src/php/Plugin.php", "<?php\nclass TopStripPlugin {\n  public function renderBeforeBody(\$ctx) { \$out = \$ctx->subject; array_unshift(\$out['body']['start'], '<top-strip></top-strip>'); return \$out; }\n}\n");
        return $root;
    }

    /** A real site folder with one page, a new one per test, in the class's HAXcms root. */
    private function site()
    {
        $root = self::root();
        self::$sites++;
        $name = 'demo' . self::$sites;
        $dir = "$root/_sites/$name";
        mkdir("$dir/pages/item-about", 0775, true);
        file_put_contents("$dir/pages/item-about/index.html", '<p>About.</p>');
        file_put_contents("$dir/site.json", json_encode([
            'id' => sprintf('7a2d3b4c-5e6f-4a70-8b9c-%012d', self::$sites), 'title' => 'Demo', 'author' => '', 'description' => '',
            'license' => 'by-sa', 'metadata' => ['site' => ['name' => $name], 'theme' => ['element' => 'clean-one']],
            'items' => [[
                'id' => 'item-about', 'indent' => 0, 'location' => 'pages/item-about/index.html', 'order' => 0,
                'parent' => null, 'title' => 'About', 'slug' => 'about', 'description' => '', 'metadata' => new stdClass(),
            ]],
        ]));
        $m = new JSONOutlineSchema();
        $m->load("$dir/site.json");
        $site = new stdClass();
        $site->directory = "$root/_sites";
        $site->manifest = $m;
        HAXCMSPluginSystem::configure(['root' => $root]);
        return [
            'root' => $root,
            'dir' => $dir,
            'site' => $site,
            'item' => $m->items[0],
            'o' => ['root' => $root, 'user' => HAXCMSPluginSystem::userRecord('admin')],
        ];
    }

    private function entry($s, $id)
    {
        foreach (HAXCMSPluginSystem::registry($s['site'], $s['o']) as $e) {
            if ($e['id'] === $id) {
                return $e;
            }
        }
        return null;
    }

    private function listFile($s)
    {
        return $s['dir'] . '/_config/plugins/enabled.json';
    }

    private function readList($s)
    {
        return json_decode(file_get_contents($this->listFile($s)), true);
    }

    private function writeList($s, $contents)
    {
        @mkdir(dirname($this->listFile($s)), 0775, true);
        file_put_contents($this->listFile($s), $contents);
    }

    /** A site built from its folder alone: none of the system's records for it. */
    private function forgetRecords($s)
    {
        $config = HAXCMSPluginSystem::configDirOf($s['o']);
        $this->rrmdir($config . '/siteData/' . (string) $s['site']->manifest->id . '/plugins');
        HAXCMSPluginSystem::reset();
    }

    private function dirsWith($s, array $more = [])
    {
        return array_merge([
            ['path' => $this->spec . '/optional-plugins/log', 'tier' => 'system-optional'],
            ['path' => $s['root'] . '/_plugins/top-strip', 'tier' => 'system-contrib'],
        ], $more);
    }

    public function testTurningAStaticCapablePluginOnForASiteListsItAndOffTakesItAway(): void
    {
        $s = $this->site();
        $this->asProfile('self-hosted-multi-site');
        $r = HAXCMSPluginSystem::enable($s['site'], 'top-strip', $s['o']);
        $this->assertSame(200, $r['status'], json_encode($r));
        $this->assertEquals(['schemaVersion' => 1, 'enabled' => ['top-strip']], $this->readList($s));
        // log is not static-capable: never listed
        $r = HAXCMSPluginSystem::enable($s['site'], 'log', $s['o']);
        $this->assertSame(200, $r['status'], json_encode($r));
        $this->assertSame(['top-strip'], $this->readList($s)['enabled']);
        // the list holds ids only: who and when stay on the record at the system level
        $this->assertStringNotContainsString('admin', file_get_contents($this->listFile($s)));
        $this->assertSame(200, HAXCMSPluginSystem::disable($s['site'], 'log', $s['o'])['status']);
        $this->assertSame(200, HAXCMSPluginSystem::disable($s['site'], 'top-strip', $s['o'])['status']);
        $this->assertSame([], $this->readList($s)['enabled']);
    }

    public function testASingleSiteDeploymentRunsWhatTheListNamesWithNoRecords(): void
    {
        $s = $this->site();
        $this->asProfile('single-site');
        $r = HAXCMSPluginSystem::enable($s['site'], 'top-strip', $s['o']);
        $this->assertSame(200, $r['status'], json_encode($r));
        $this->forgetRecords($s);
        $this->assertSame('active', $this->entry($s, 'top-strip')['status'], 'on from the site\'s own list');
        $this->assertTrue(HAXCMSPluginRender::mayRun($s['site']), 'the list alone lets the render pipeline run');
        $this->assertTrue(HAXCMSPluginSystem::anyOn($s['site']));
        $started = HAXCMSPluginRender::start($s['site'], $s['item'], '<p>About.</p>', 'publish');
        $this->assertIsArray($started);
        $html = HAXCMSPluginRender::finish($started, '<!doctype html><html><head><title>x</title></head><body><main>' . $started['content'] . '</main></body></html>');
        $this->assertMatchesRegularExpression('/<body[^>]*>\s*<top-strip><\/top-strip>/', $html, 'the plugin\'s output is first in the body');
        // turning it off there takes it off the list, so the next build drops it
        $this->assertSame(200, HAXCMSPluginSystem::disable($s['site'], 'top-strip', $s['o'])['status']);
        $this->assertSame([], $this->readList($s)['enabled']);
        $this->forgetRecords($s);
        $this->assertSame('available', $this->entry($s, 'top-strip')['status']);
    }

    public function testASharedDeploymentNeverReadsTheList(): void
    {
        $s = $this->site();
        $this->writeList($s, json_encode(['schemaVersion' => 1, 'enabled' => ['top-strip']]));
        foreach (['self-hosted-multi-site', 'haxiam-managed'] as $profile) {
            $this->asProfile($profile);
            $this->forgetRecords($s);
            $this->assertSame('available', $this->entry($s, 'top-strip')['status'], "$profile: only the site's records decide");
            $this->assertFalse(HAXCMSSitePluginList::hasList($s['site']), "$profile: the list is not read");
        }
    }

    public function testAServerUnderIamOrWithAnUnknownProfileNeverReadsTheList(): void
    {
        $s = $this->site();
        $this->writeList($s, json_encode(['schemaVersion' => 1, 'enabled' => ['top-strip']]));
        // getDeploymentProfile() reads a blank or unknown profile as single-site; the list is still not read
        $cases = [
            'under IAM' => (object) ['deploymentProfile' => 'single-site', 'iam' => true],
            'a blank profile' => (object) ['deploymentProfile' => ''],
            'a mistyped profile' => (object) ['deploymentProfile' => 'multi-site'],
        ];
        foreach ($cases as $label => $config) {
            $this->asProfile('single-site', $config);
            $this->forgetRecords($s);
            $this->assertFalse(HAXCMSSitePluginList::readsSiteLists(), $label);
            $this->assertSame('available', $this->entry($s, 'top-strip')['status'], "$label: only the site's records decide");
        }
        $this->asProfile('single-site', (object) ['deploymentProfile' => 'Single-Site']);
        $this->forgetRecords($s);
        $this->assertTrue(HAXCMSSitePluginList::readsSiteLists(), 'a single-site deployment');
        $this->assertSame('active', $this->entry($s, 'top-strip')['status']);
    }

    public function testAListedIdThatIsNotInstalledStaticCapableAndAllowedIsSkippedWithAWarning(): void
    {
        $s = $this->site();
        $this->asProfile('single-site');
        $this->writeList($s, json_encode(['schemaVersion' => 1, 'enabled' => ['top-strip', 'log', 'nowhere', 'blocked-one']]));
        $blocked = $s['root'] . '/blocked-one';
        mkdir($blocked, 0775, true);
        file_put_contents("$blocked/plugin.yaml", "id: blocked-one\nstaticCapable: true\n");
        $out = HAXCMSSitePluginList::carried($s['site'], $this->dirsWith($s, [['path' => $blocked, 'tier' => 'system-contrib']]), ['blocked-one']);
        $this->assertSame(['top-strip'], $out['enabled']);
        $this->assertSame([
            "the site's own plugin list names blocked-one, which is blocked by deployment config",
            "the site's own plugin list names log, which is not static-capable",
            "the site's own plugin list names nowhere, which is not installed",
        ], $out['warnings']);
    }

    public function testAListThatCannotBeReadIsSkippedWithAWarning(): void
    {
        $s = $this->site();
        $this->asProfile('single-site');
        foreach ([
            'not json',
            json_encode(['schemaVersion' => 1, 'enabled' => 'top-strip']),
            json_encode(['schemaVersion' => 1, 'enabled' => ['../escape']]),
        ] as $contents) {
            $this->writeList($s, $contents);
            $out = HAXCMSSitePluginList::carried($s['site'], $this->dirsWith($s), []);
            $this->assertSame([], $out['enabled'], $contents);
            $this->assertCount(1, $out['warnings'], $contents);
            $this->assertStringStartsWith("the site's own plugin list was skipped: ", $out['warnings'][0]);
        }
    }
}
