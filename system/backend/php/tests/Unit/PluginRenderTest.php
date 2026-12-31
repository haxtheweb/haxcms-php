<?php
use PHPUnit\Framework\TestCase;

/**
 * The plugins this backend ships and the render pipeline over real page output (haxcms-plugins spec/03, spec/06).
 * Mirrors haxcms-nodejs test/unit/plugin-render.test.cjs:
 *   - the optional plugins the spec copy carries are installed and available, off until enabled (spec/03)
 *   - a <root>/_plugins copy of a shipped plugin replaces it
 *   - with nothing enabled, no plugin runs and core's output is used as it is
 *   - with a site's plugins enabled, a page view runs the render hooks: google-analytics adds its consent-gated
 *     loader to the head and asks with hax-consent-gate before </body>; glossary explains a term in the content
 *   - splice keeps core's output when nothing was added and finds an opening body tag whose attribute holds a >
 *   - HAXSiteConfig prints the plugins' content into the shell and splices their head and body additions once the
 *     shell is printed, in a process of its own that reads the glossary term back from the plugin's store
 */
class PluginRenderTest extends TestCase
{
    private $spec;
    private $tmp = [];

    protected function setUp(): void
    {
        $this->spec = HAXCMSPluginEngine::defaultSpecDir();
        if (!is_file($this->spec . '/schema/plugin.schema.json')) {
            $this->markTestSkipped('plugin spec not found (set HAXCMS_PLUGIN_SPEC_DIR)');
        }
        if (!is_dir($this->spec . '/optional-plugins/google-analytics')) {
            $this->markTestSkipped('the spec copy carries no optional plugins');
        }
        putenv('HAXCMS_PLUGIN_DIRS');
        HAXCMSPluginSystem::reset();
    }

    protected function tearDown(): void
    {
        putenv('HAXCMS_PLUGIN_DIRS');
        putenv('HAXCMS_PLUGINS');
        HAXCMSPluginSystem::configure([]);
        foreach ($this->tmp as $d) {
            $this->rrmdir($d);
        }
    }

    private function rrmdir($dir)
    {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);
            return;
        }
        foreach (scandir($dir) as $e) {
            if ($e !== '.' && $e !== '..') {
                $this->rrmdir("$dir/$e");
            }
        }
        @rmdir($dir);
    }

    private function copyDir($from, $to)
    {
        mkdir($to, 0775, true);
        foreach (scandir($from) as $e) {
            if ($e === '.' || $e === '..') {
                continue;
            }
            is_dir("$from/$e") ? $this->copyDir("$from/$e", "$to/$e") : copy("$from/$e", "$to/$e");
        }
    }

    /** A real site folder with one page, loaded through JSONOutlineSchema; this root is the HAXcms the system uses. */
    private function site()
    {
        $root = HAXCMSPluginEngine::tempDir('haxcms-plugin-render-');
        $this->tmp[] = $root;
        $dir = "$root/_sites/demo";
        mkdir("$dir/pages/item-terms", 0775, true);
        file_put_contents("$dir/pages/item-terms/index.html", '<p>HTML rocks, and HTML again.</p>');
        file_put_contents("$dir/site.json", json_encode([
            'id' => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4c', 'title' => 'Demo', 'author' => '', 'description' => '',
            'license' => 'by-sa', 'metadata' => ['site' => ['name' => 'demo'], 'theme' => ['element' => 'clean-one']],
            'items' => [[
                'id' => 'item-terms', 'indent' => 0, 'location' => 'pages/item-terms/index.html', 'order' => 0,
                'parent' => null, 'title' => 'Terms', 'slug' => 'terms', 'description' => '', 'metadata' => new stdClass(),
            ]],
        ]));
        $m = new JSONOutlineSchema();
        $m->load("$dir/site.json");
        $site = new stdClass();
        $site->directory = "$root/_sites";
        $site->manifest = $m;
        HAXCMSPluginSystem::configure(['root' => $root]);
        return ['root' => $root, 'dir' => $dir, 'site' => $site, 'item' => $m->items[0]];
    }

    private function entry($site, $id, array $o)
    {
        foreach (HAXCMSPluginSystem::registry($site, $o) as $e) {
            if ($e['id'] === $id) {
                return $e;
            }
        }
        return null;
    }

    const SHELL = '<!doctype html><html><head><title>x</title></head><body><haxcms-site-builder>%s</haxcms-site-builder></body></html>';

    public function testShippedOptionalPluginsAreAvailableUntilEnabled(): void
    {
        $s = $this->site();
        $o = ['root' => $s['root'], 'user' => HAXCMSPluginSystem::userRecord('admin')];
        foreach (['google-analytics', 'feeds', 'glossary', 'youtube'] as $id) {
            $e = $this->entry($s['site'], $id, $o);
            $this->assertNotNull($e, "$id is installed");
            $this->assertSame('available', $e['status'], "$id is off until enabled");
            $this->assertSame('system-optional', $e['tier'], "$id is a shipped optional plugin");
        }
        $this->assertFalse(HAXCMSPluginSystem::listening($s['site'], $o), 'nothing is active, so nothing listens');
    }

    public function testAnInstalledCopyReplacesAShippedPlugin(): void
    {
        $s = $this->site();
        $o = ['root' => $s['root'], 'user' => HAXCMSPluginSystem::userRecord('admin')];
        $installed = $s['root'] . '/_plugins/feeds';
        $this->copyDir($this->spec . '/optional-plugins/feeds', $installed);
        $yaml = file_get_contents("$installed/plugin.yaml");
        file_put_contents("$installed/plugin.yaml", preg_replace('/^version: .*$/m', 'version: 9.9.9', $yaml));
        HAXCMSPluginSystem::reset();
        $feeds = $this->entry($s['site'], 'feeds', $o);
        $this->assertSame('9.9.9', $feeds['version'], 'the installed copy, not the shipped one');
        $this->assertSame('system-contrib', $feeds['tier'], 'an installed copy is system contrib');
    }

    public function testNothingEnabledRunsNoPlugin(): void
    {
        $s = $this->site();
        // a page view asks anyOn before building an engine (describe.before, the render pipeline)
        $this->assertFalse(HAXCMSPluginSystem::anyOn($s['site']));
        $this->assertFalse(HAXCMSPluginRender::mayRun($s['site']), 'no record: no plugin code is loaded');
        $this->assertNull(HAXCMSPluginRender::start($s['site'], $s['item'], '<p>HTML</p>', 'dynamic'));
        $this->assertNull(HAXCMSPluginRender::start($s['site'], null, '', 'dynamic'), 'a page miss runs no plugin');
    }

    /** Enable google-analytics (with a measurement id) and glossary (with one term) for the site. */
    private function enableGaAndGlossary(array $s)
    {
        $o = ['root' => $s['root'], 'user' => HAXCMSPluginSystem::userRecord('admin')];
        $r = HAXCMSPluginSystem::enable($s['site'], 'google-analytics', $o);
        $this->assertSame(200, $r['status'], json_encode($r));
        $r = HAXCMSPluginSystem::saveSettings($s['site'], 'google-analytics', ['measurementId' => 'G-ABC1234'], $o);
        $this->assertSame(200, $r['status'], json_encode($r));
        $r = HAXCMSPluginSystem::enable($s['site'], 'glossary', $o);
        $this->assertSame(200, $r['status'], json_encode($r));
        $h = HAXCMSPluginSystem::host($s['site'], $o);
        $created = $h->call('glossaryCreate', ['body' => ['term' => 'HTML', 'definition' => 'The language of web pages']]);
        HAXCMSPluginSystem::settle($h);
        $this->assertLessThan(300, $created['status'] ?? 200, json_encode($created));
    }

    private function assertPluginOutput($html, $glossary = true)
    {
        $loader = strpos($html, 'var id="G-ABC1234"');
        $this->assertNotFalse($loader, 'google-analytics put its loader in the page');
        $this->assertLessThan(strpos($html, '</head>'), $loader, 'the loader is in the head');
        $ask = strpos($html, 'createElement("hax-consent-gate")');
        $this->assertGreaterThan(strpos($html, '<body'), $ask, 'the ask is in the body');
        $this->assertLessThan(strrpos($html, '</body>'), $ask, 'the ask is before </body>');
        if (!$glossary) {
            return;
        }
        $this->assertSame(1, substr_count($html, '<vocab-term term="HTML" information="The language of web pages" popover-mode>HTML</vocab-term>'));
    }

    public function testAPageViewRunsTheSitesRenderHooks(): void
    {
        $s = $this->site();
        $this->enableGaAndGlossary($s);
        $this->assertTrue(HAXCMSPluginRender::mayRun($s['site']));
        $this->assertTrue(HAXCMSPluginSystem::anyOn($s['site']));
        $started = HAXCMSPluginRender::start($s['site'], $s['item'], '<p>HTML rocks, and HTML again.</p>', 'dynamic');
        $this->assertIsArray($started);
        $this->assertArrayHasKey('content', $started);
        $html = HAXCMSPluginRender::finish($started, sprintf(self::SHELL, $started['content']));
        $this->assertPluginOutput($html);
    }

    /** haxtheweb/issues#3596: a page that stands in for the real one is a 503, so search engines keep the page. */
    public function testMaintenanceAnswersWithA503(): void
    {
        $s = $this->site();
        $o = ['root' => $s['root'], 'user' => HAXCMSPluginSystem::userRecord('admin')];
        $r = HAXCMSPluginSystem::enable(null, 'maintenance-mode', $o);
        $this->assertSame(200, $r['status'], json_encode($r));
        $r = HAXCMSPluginSystem::saveSettings(null, 'maintenance-mode', ['on' => true, 'message' => 'Back at five'], $o);
        $this->assertSame(200, $r['status'], json_encode($r));
        $started = HAXCMSPluginRender::start($s['site'], $s['item'], '<p>HTML</p>', 'dynamic');
        $this->assertSame(503, $started['status']);
        $this->assertStringContainsString('Back at five', $started['respond']);
        $this->assertNull(HAXCMSPluginRender::start($s['site'], $s['item'], '<p>HTML</p>', 'publish')['respond'] ?? null, 'a static build is the real page');
    }

    /** haxtheweb/issues#3518: the front end draws a page's content itself on every page change. */
    public function testWhatAPluginDoesToContentIsWhereTheFrontEndReadsIt(): void
    {
        $s = $this->site();
        $this->assertFalse(HAXCMSPluginRender::changesContent($s['site']), 'nothing is on');
        $own = '<p>HTML rocks, and HTML again.</p>';
        $this->assertSame($own, HAXCMSPluginRender::renderContent($s['site'], $s['item'], $own, 'dynamic'));
        $o = ['root' => $s['root'], 'user' => HAXCMSPluginSystem::userRecord('admin')];
        $this->assertSame(200, HAXCMSPluginSystem::enable($s['site'], 'google-analytics', $o)['status']);
        $this->assertFalse(HAXCMSPluginRender::changesContent($s['site']), 'google-analytics adds to the head, not to the content');
        $this->enableGaAndGlossary($s);
        $this->assertTrue(HAXCMSPluginRender::changesContent($s['site']));
        $drawn = HAXCMSPluginRender::renderContent($s['site'], $s['item'], $own, 'dynamic');
        $this->assertSame(1, substr_count($drawn, '<vocab-term term="HTML"'));
        $this->assertStringNotContainsString('hax-consent-gate', $drawn, 'the content alone');
        $this->assertContains(['get', '/content.html', false], HAXCMSPluginRoutes::SITE_PLATFORM_ROUTES);
        // the route: visitors get the drawing, and nothing for a page they can't read
        $site = new class($s) {
            public $manifest;
            public $directory;
            public $dir;
            public function __construct($s)
            {
                $this->manifest = $s['site']->manifest;
                $this->directory = $s['site']->directory;
                $this->dir = $s['dir'];
            }
            public function loadNode($id)
            {
                foreach ($this->manifest->items as $item) {
                    if ($item->id === $id) {
                        return $item;
                    }
                }
                return false;
            }
            public function getPageContent($item)
            {
                return file_get_contents($this->dir . '/' . $item->location);
            }
        };
        $route = new ReflectionMethod(HAXCMSPluginRoutes::class, 'pageContent');
        $route->setAccessible(true);
        $ask = function ($id) use ($route, $site) {
            $_GET['page'] = $id;
            ob_start();
            try {
                $this->assertTrue($route->invoke(null, 'content.html', $site, (object) ['method' => 'GET']));
            } finally {
                $text = ob_get_clean();
                unset($_GET['page']);
            }
            return $text;
        };
        $this->assertStringContainsString('<vocab-term term="HTML"', $ask('item-terms'));
        $this->assertStringContainsString('not found', $ask('nope'));
        $site->manifest->items[0]->metadata = (object) ['published' => false];
        $this->assertStringContainsString('not found', $ask('item-terms'), 'an unpublished page');
    }

    public function testSpliceKeepsCoreOutputAndFindsTheBodyTag(): void
    {
        $shell = '<!doctype html><html><head><title>x</title></head><body data-x="a > b"><main></main></body></html>';
        $none = ['head' => [], 'content' => '', 'body' => ['start' => [], 'end' => []]];
        $this->assertSame($shell, HAXCMSPluginRender::splice($shell, $none));
        $added = HAXCMSPluginRender::splice($shell, ['head' => [], 'content' => '', 'body' => ['start' => ['<i>s</i>'], 'end' => []]]);
        $this->assertStringContainsString("<body data-x=\"a > b\">\n<i>s</i>", $added);
        $this->assertFalse(HAXCMSPluginRender::wellFormed(['head' => 'x', 'content' => '', 'body' => ['start' => [], 'end' => []]]));
        $this->assertTrue(HAXCMSPluginRender::wellFormed($none));
    }

    /**
     * The page view as index.php prints it, in its own process (the shell is finished at shutdown): HAXSiteConfig
     * hands the shell the plugins' content and the finished page carries their head and body additions.
     */
    public function testHaxSiteConfigPrintsThePluginsOutput(): void
    {
        $s = $this->site();
        $this->enableGaAndGlossary($s);
        $lib = realpath(__DIR__ . '/../../lib');
        $bootstrap = realpath(__DIR__ . '/../phpunit-bootstrap.php');
        $script = $s['root'] . '/view.php';
        file_put_contents($script, '<?php
require ' . var_export($bootstrap, true) . ';
require_once ' . var_export("$lib/HAXSiteConfig.php", true) . ';
HAXCMSPluginSystem::configure(["root" => ' . var_export($s['root'], true) . ']);
class ViewSite {
  public $directory; public $manifest; public $name = "demo"; public $lastPathLookupMiss = false;
  public function loadNodeByLocation() { return $this->manifest->items[0]; }
  public function getPageContent($page) { return file_get_contents(' . var_export($s['dir'], true) . ' . "/" . $page->location); }
}
$site = new ViewSite();
$site->directory = ' . var_export($s['root'] . '/_sites', true) . ';
$site->manifest = new JSONOutlineSchema();
$site->manifest->load(' . var_export($s['dir'] . '/site.json', true) . ');
$c = new HAXSiteConfig($site);
print "<!doctype html><html><head><title>x</title></head><body><haxcms-site-builder>" . $c->getPageContent($c->page) . "</haxcms-site-builder></body></html>";
');
        $out = [];
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $out, $code);
        $html = implode("\n", $out);
        $this->assertSame(0, $code, $html);
        // the glossary term was saved by another process: it reaches this page view only because it was written to
        // the glossary's declared store (haxcms-plugins spec/04, Plugin entity storage; haxtheweb/issues#3517)
        $this->assertPluginOutput($html);
        $this->assertStringContainsString(' rocks, and HTML again.</p>', $html, 'the page content is in the shell');
        $this->assertFileExists($s['dir'] . '/_config/data/glossary/terms.json', 'the term is in the glossary\'s store');
        $this->assertSame(1, substr_count($html, '</html>'), 'the page is printed once');
    }

    /** Search and tags have no page behind them; the site's plugins are there anyway, a missing page has none. */
    public function testAnAddressTheFrontEndDrawsRunsTheHooksWithNoPage(): void
    {
        $s = $this->site();
        $this->enableGaAndGlossary($s);
        $view = function ($internal) use ($s) {
            $lib = realpath(__DIR__ . '/../../lib');
            $script = $s['root'] . '/view-' . ($internal ? 'route' : 'missing') . '.php';
            file_put_contents($script, '<?php
require ' . var_export(realpath(__DIR__ . '/../phpunit-bootstrap.php'), true) . ';
require_once ' . var_export("$lib/HAXSiteConfig.php", true) . ';
HAXCMSPluginSystem::configure(["root" => ' . var_export($s['root'], true) . ']);
class ViewSite {
  public $directory; public $manifest; public $name = "demo"; public $lastPathLookupMiss = true;
  public function isInternalRouteRequest() { return ' . var_export($internal, true) . '; }
  public function loadNodeByLocation() { return new JSONOutlineSchemaItem(); }
  public function getPageContent($page) { return $page ? "a page" : ""; }
}
$site = new ViewSite();
$site->directory = ' . var_export($s['root'] . '/_sites', true) . ';
$site->manifest = new JSONOutlineSchema();
$site->manifest->load(' . var_export($s['dir'] . '/site.json', true) . ');
$c = new HAXSiteConfig($site);
print "<!doctype html><html><head><title>x</title></head><body><haxcms-site-builder>" . $c->getPageContent($c->page) . "</haxcms-site-builder></body></html>";
');
            $out = [];
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1', $out, $code);
            $html = implode("\n", $out);
            $this->assertSame(0, $code, $html);
            return $html;
        };
        $route = $view(true);
        $this->assertPluginOutput($route, false);
        $this->assertStringContainsString('<haxcms-site-builder></haxcms-site-builder>', $route, 'no page content');
        $this->assertStringNotContainsString('hax-consent-gate', $view(false), 'a missing page runs no plugin');
    }

    /** A page view tells plugins who is looking only when core's own session check does. */
    public function testPageViewUserIsTheSessionCoreAccepts()
    {
        $before = $GLOBALS['HAXCMS'] ?? null;
        $core = function ($answer) {
            return new class ($answer) {
                private $answer;
                public function __construct($answer) { $this->answer = $answer; }
                public function getAuthenticatedUserName($raw = false)
                {
                    if ($this->answer instanceof \Throwable) { throw $this->answer; }
                    return $this->answer;
                }
            };
        };
        try {
            $GLOBALS['HAXCMS'] = $core(null);
            $this->assertNull(HAXCMSPluginRender::pageViewUser(), 'a visitor is nobody');
            $GLOBALS['HAXCMS'] = $core('ada');
            $this->assertSame(
                ['id' => 'ada', 'name' => 'ada', 'displayName' => 'ada', 'roles' => ['admin'], 'avatar' => null],
                HAXCMSPluginRender::pageViewUser()
            );
            $GLOBALS['HAXCMS'] = $core(new \RuntimeException('no'));
            $this->assertNull(HAXCMSPluginRender::pageViewUser(), 'a failed check is a visitor, never an error on the page');
        } finally {
            $GLOBALS['HAXCMS'] = $before;
        }
    }

    /** ctx->fetch goes through SsrfGuard: loading the plugin host alone has to bring it, no page or route does. */
    public function testThePluginHostBringsTheGuardItsFetchUses()
    {
        $host = (new \ReflectionClass('HAXCMSPluginHost'))->getFileName();
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $code = 'require ' . var_export($autoload, true) . '; require ' . var_export($host, true) . '; echo class_exists("SsrfGuard", false) ? "yes" : "no";';
        $this->assertSame('yes', trim((string) shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>/dev/null')));
    }
}
