<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/OperationsTestHaxcms.php';
require_once __DIR__ . '/../../lib/plugins/HAXCMSPluginSystem.php';

/**
 * DRAFT plugin platform: an outline save and a new page are page events
 * (spec/06). Mirrors the "outline saves and new pages fire the page hooks"
 * tests in haxcms-nodejs test/unit/plugin-platform.test.cjs.
 *
 * The page hooks fire for each page inside one bulk transaction whose origin
 * names the operation, a veto refuses the whole request before anything is
 * written, what the hooks return is not applied, and with no plugin active
 * nothing fires and the save is the same.
 */
class PluginOutlineHooksTest extends TestCase
{
    private $ops;
    private $savedHaxcms;
    private $savedServerSoftware;
    private $tmpRoot;
    private $fixtureDirName;
    private $siteName = 'plugin-outline';
    private $spec;

    protected function setUp(): void
    {
        $this->spec = HAXCMSPluginEngine::defaultSpecDir();
        if (!is_file($this->spec . '/schema/plugin.schema.json')) {
            $this->markTestSkipped('plugin spec not found (set HAXCMS_PLUGIN_SPEC_DIR)');
        }
        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        if (isset($_SERVER['SERVER_SOFTWARE'])) {
            $this->savedServerSoftware = $_SERVER['SERVER_SOFTWARE'];
        }
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        $boilerplateDir = HAXCMS_ROOT . '/system/boilerplate/page/default';
        if (!is_dir($boilerplateDir)) {
            mkdir($boilerplateDir, 0777, true);
        }
        if (!file_exists($boilerplateDir . '/index.html')) {
            file_put_contents($boilerplateDir . '/index.html', '<p>Default page content</p>');
        }
        $this->fixtureDirName = 'fixtures_plugin_outline_' . uniqid();
        $this->tmpRoot = HAXCMS_ROOT . '/' . $this->fixtureDirName;
        putenv('HAXCMS_PLUGINS');
        putenv('HAXCMS_PLUGIN_DIRS');
        HAXCMSPluginSystem::reset();
    }

    protected function tearDown(): void
    {
        putenv('HAXCMS_PLUGINS');
        putenv('HAXCMS_PLUGIN_DIRS');
        HAXCMSPluginSystem::reset();
        if (isset($this->savedHaxcms)) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
            $this->savedHaxcms = null;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        if (isset($this->savedServerSoftware)) {
            $_SERVER['SERVER_SOFTWARE'] = $this->savedServerSoftware;
            $this->savedServerSoftware = null;
        } else {
            unset($_SERVER['SERVER_SOFTWARE']);
        }
        if ($this->tmpRoot) {
            $this->rrmdir($this->tmpRoot);
        }
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function plugins(array $names): void
    {
        $dirs = array();
        foreach ($names as $n) {
            $dirs[] = $this->spec . '/conformance/fixtures/' . $n;
        }
        putenv('HAXCMS_PLUGIN_DIRS=' . implode(PATH_SEPARATOR, $dirs));
        HAXCMSPluginSystem::reset();
    }

    /** pages A, B at the top level and A1 under A, on disk */
    private function buildSite(): PluginOutlineTestSite
    {
        $siteDir = $this->tmpRoot . '/' . $this->siteName;
        $items = array();
        foreach (array(array('a', 'A', null, 0, 0), array('a1', 'A1', 'a', 0, 1), array('b', 'B', null, 1, 0)) as $p) {
            mkdir($siteDir . '/pages/' . $p[0], 0777, true);
            file_put_contents($siteDir . '/pages/' . $p[0] . '/index.html', '<p>' . $p[1] . '</p>');
            $items[] = (object) array(
                'id' => $p[0],
                'indent' => $p[4],
                'location' => 'pages/' . $p[0] . '/index.html',
                'slug' => $p[0],
                'order' => $p[3],
                'parent' => $p[2],
                'title' => $p[1],
                'description' => '',
                'metadata' => (object) array('created' => 1000000, 'updated' => 1000000),
            );
        }
        file_put_contents($siteDir . '/site.json', json_encode((object) array(
            'id' => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4c',
            'title' => 'Test Site',
            'author' => '',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => (object) array(
                'site' => (object) array(
                    'name' => $this->siteName,
                    'settings' => (object) array('pathauto' => false),
                ),
                'platform' => (object) array('features' => (object) array()),
            ),
            'items' => $items,
        ), JSON_PRETTY_PRINT));
        $haxcms = new PluginOutlineTestHaxcms();
        $haxcms->configDirectory = $this->tmpRoot . '/_config';
        @mkdir($haxcms->configDirectory, 0777, true);
        $haxcms->validRequestToken = true;
        $haxcms->sitesDirectory = $this->fixtureDirName;
        $GLOBALS['HAXCMS'] = $haxcms;
        $site = new PluginOutlineTestSite();
        $site->load($this->tmpRoot, '/', $this->siteName);
        $haxcms->loadedSite = $site;
        $this->ops = new Operations();
        return $site;
    }

    private function sent(): array
    {
        return array(
            array('id' => 'a', 'title' => 'A renamed', 'parent' => null, 'indent' => 0, 'order' => 0, 'metadata' => array()),
            array('id' => 'a1', 'title' => 'A1', 'parent' => 'a', 'indent' => 1, 'order' => 0, 'metadata' => array()),
            array('id' => 'b', 'title' => 'B', 'parent' => null, 'indent' => 0, 'order' => 1, 'delete' => true, 'metadata' => array()),
            array('id' => 'client-new', 'title' => 'Added in the outline', 'parent' => null, 'indent' => 0, 'order' => 2,
                'metadata' => array(), 'new' => true),
        );
    }

    private function runOutline(array $items)
    {
        $this->ops->params = array('site_token' => 'good', 'site' => array('name' => $this->siteName));
        $this->ops->rawParams = array('items' => $items);
        return $this->ops->saveOutline();
    }

    private function createNode(array $extra)
    {
        $this->ops->params = array_merge(array('site_token' => 'good', 'site' => array('name' => $this->siteName)), $extra);
        $this->ops->rawParams = $extra;
        return $this->ops->createNode();
    }

    private function messages($site): array
    {
        $h = HAXCMSPluginSystem::host($site);
        return array_values(array_filter(array_map(function ($l) {
            return (string) ($l['message'] ?? '');
        }, $h->log), function ($m) {
            return strpos($m, 'fx-probe-a:') === 0;
        }));
    }

    private function seen(array $messages, string $text): int
    {
        return count(array_keys($messages, $text, true));
    }

    private function siteJson(): string
    {
        return file_get_contents($this->tmpRoot . '/' . $this->siteName . '/site.json');
    }

    public function testOutlineChangesNamesWhatASaveWillDoToEachPage(): void
    {
        $stored = array((object) array('id' => 'a', 'title' => 'A', 'slug' => 'a'), (object) array('id' => 'b', 'title' => 'B'));
        $changes = HAXCMSPluginSystem::outlineChanges($stored, array(
            array('id' => 'a', 'title' => 'A2', 'contents' => '<p>x</p>'),
            array('id' => 'b', 'delete' => true),
            array('id' => 'gone', 'delete' => true),
            array('id' => 'n', 'title' => 'New', 'content' => '<p>y</p>'),
        ));
        $this->assertSame(array(
            array('op' => 'update', 'record' => array('id' => 'a', 'title' => 'A2', 'slug' => 'a'), 'previous' => array('id' => 'a', 'title' => 'A', 'slug' => 'a')),
            array('op' => 'delete', 'record' => array('id' => 'b', 'title' => 'B'), 'previous' => null),
            array('op' => 'create', 'record' => array('id' => 'n', 'title' => 'New'), 'previous' => null),
        ), $changes);
    }

    public function testSaveOutlineFiresThePageHooksInOneTransactionEachSide(): void
    {
        $site = $this->buildSite();
        $this->plugins(array('fx-probe-a'));
        $result = $this->runOutline($this->sent());
        $this->assertArrayNotHasKey('__failed', $result, json_encode($result));
        $saved = json_decode($this->siteJson());
        $titles = array_map(function ($i) {
            return $i->title;
        }, $saved->items);
        sort($titles);
        $this->assertSame(array('A renamed', 'A1', 'Added in the outline'), $titles);
        $log = $this->messages($site);
        // a, a1 and the new page are saves; b is a delete, which the probe does not listen for
        $this->assertSame(3, $this->seen($log, 'fx-probe-a:page.before.save'));
        $this->assertSame(3, $this->seen($log, 'fx-probe-a:page.after.save'));
        // one transaction for the whole save (spec/06): started once, and ended once, after the last after hook
        $this->assertSame(1, $this->seen($log, 'fx-probe-a:transaction.before.start'));
        $this->assertSame(1, $this->seen($log, 'fx-probe-a:transaction.after.end'));
        $this->assertSame('fx-probe-a:transaction.before.start', $log[0]);
        $this->assertLessThan(
            array_search('fx-probe-a:transaction.after.end', $log, true),
            max(array_keys($log, 'fx-probe-a:page.after.save', true))
        );
        $lastBefore = max(array_keys($log, 'fx-probe-a:page.before.save', true));
        $firstAfter = min(array_keys($log, 'fx-probe-a:page.after.save', true));
        $this->assertLessThan($firstAfter, $lastBefore);
    }

    public function testSaveOutlineIsTheSameWithAndWithoutAListeningPlugin(): void
    {
        $this->buildSite();
        $plain = $this->runOutline($this->sent());
        $this->rrmdir($this->tmpRoot);
        $this->buildSite();
        $this->plugins(array('fx-probe-a'));
        $hooked = $this->runOutline($this->sent());
        $shape = function ($r) {
            $out = array();
            foreach ($r['items'] as $i) {
                $out[] = array($i->title, $i->slug, $i->order, $i->indent, $i->location === '' ? '' : 'set');
            }
            return array($out, count((array) $r['idMap']));
        };
        $this->assertSame($shape($plain), $shape($hooked));
    }

    public function testSaveOutlineVetoRefusesTheWholeSaveAndWritesNothing(): void
    {
        $this->buildSite();
        $this->plugins(array('fx-probe-a', 'fx-vetoer'));
        $stored = $this->siteJson();
        $items = $this->sent();
        $items[3]['title'] = 'forbidden page';
        $result = $this->runOutline($items);
        $this->assertSame(409, $result['__failed']['status']);
        $this->assertSame('fx-vetoer: forbidden', $result['__failed']['message']);
        $this->assertSame($stored, $this->siteJson());
        $this->assertDirectoryExists($this->tmpRoot . '/' . $this->siteName . '/pages/b');
        $this->assertDirectoryDoesNotExist($this->tmpRoot . '/' . $this->siteName . '/pages/forbidden-page');
    }

    public function testPluginsOffMeansAnOutlineSaveFiresNothing(): void
    {
        $this->buildSite();
        $this->plugins(array('fx-vetoer'));
        putenv('HAXCMS_PLUGINS=off');
        HAXCMSPluginSystem::reset();
        $items = $this->sent();
        $items[3]['title'] = 'forbidden page';
        $result = $this->runOutline($items);
        $this->assertArrayNotHasKey('__failed', $result, json_encode($result));
    }

    // ---- the other places core writes site.json or a page (spec/06) ----

    public function testAThemeChangedOnAnyScreenFiresTheThemeHook(): void
    {
        $site = $this->buildSite();
        $this->plugins(array('fx-probe-a'));
        $stored = function () {
            $fresh = new PluginOutlineTestSite();
            $fresh->load($this->tmpRoot, '/', $this->siteName);
            return $fresh;
        };
        // a save that leaves the theme alone is a manifest save and not a theme change
        $site->manifest->metadata->site->updated = 1;
        $plain = HAXCMSPluginSystem::siteSave($site, array('stored' => $stored));
        $this->assertNull($plain['veto']);
        $this->assertNotNull($plain['state']);
        HAXCMSPluginSystem::saved($site, $plain['state']);
        $this->assertSame(0, $this->seen($this->messages($site), 'fx-probe-a:theme.before.change'));
        // the theme changes
        $site->manifest->metadata->theme = (object) array('element' => 'clean-two');
        $themed = HAXCMSPluginSystem::siteSave($site, array('stored' => $stored));
        $this->assertNull($themed['veto']);
        $this->assertSame(1, $this->seen($this->messages($site), 'fx-probe-a:theme.before.change'));
    }

    public function testASettingsScreenGoesThroughTheManifestHooksAndStillSaves(): void
    {
        $site = $this->buildSite();
        $this->plugins(array('fx-probe-a'));
        $this->ops->params = array('site_token' => 'good', 'site' => array('name' => $this->siteName));
        $this->ops->rawParams = array('platform' => array('audience' => 'expert'));
        $result = $this->ops->saveEditorSettings();
        $this->assertFalse(is_array($result) && isset($result['__failed']), json_encode($result));
        $saved = json_decode($this->siteJson());
        $this->assertSame('expert', $saved->metadata->platform->audience);
        // the hooks were given the stored site to compare with: it was loaded a second time
        $this->assertSame(2, $GLOBALS['HAXCMS']->loads);

        // with no plugin on, the same screen loads the site once and saves the same way
        $this->plugins(array());
        $GLOBALS['HAXCMS']->loads = 0;
        $this->ops->rawParams = array('platform' => array('audience' => 'novice'));
        $again = $this->ops->saveEditorSettings();
        $this->assertFalse(is_array($again) && isset($again['__failed']), json_encode($again));
        $this->assertSame(1, $GLOBALS['HAXCMS']->loads);
        $this->assertSame('novice', json_decode($this->siteJson())->metadata->platform->audience);
    }

    /** The same as haxcms-nodejs: the title, icon, logo or author edited where it shows is a manifest save too. */
    public function testEditingOneSiteFieldInPlaceIsAManifestSaveAndAVetoWritesNothing(): void
    {
        $site = $this->buildSite();
        $dir = $this->tmpRoot . '/fixtures/fx-site-guard';
        mkdir($dir . '/src/php', 0777, true);
        file_put_contents($dir . '/plugin.yaml', implode("\n", array(
            'specVersion: "0.1.0"', 'id: fx-site-guard', 'uuid: 7c2f4b1e-93a8-4d57-8e21-5f0b6c9d3a14',
            'title: fx-site-guard (test fixture)', 'description: Refuses a site title that contains forbidden.',
            'version: 0.1.0', 'runtimes: [php]', 'entry:', '  php: src/php/Plugin.php', 'hooks:',
            '  - name: manifest.before.save', '  - name: manifest.after.save', '',
        )));
        file_put_contents($dir . '/src/php/Plugin.php', '<?php
class FxSiteGuardPlugin {
  private function title($r) { return (string) (((array) $r)["title"] ?? ""); }
  public function manifestBeforeSave($ctx) {
    $ctx->log->info("asked " . $this->title($ctx->previous) . " > " . $this->title($ctx->subject));
    if (stripos($this->title($ctx->subject), "forbidden") !== false) { return $ctx->veto("that title is not allowed"); }
  }
  public function manifestAfterSave($ctx) { $ctx->log->info("saved " . $this->title($ctx->subject)); }
}
');
        putenv('HAXCMS_PLUGIN_DIRS=' . $dir);
        HAXCMSPluginSystem::reset();
        $beforeSave = function ($changed) {
            return HAXCMSPluginSystem::siteSave($changed, array('stored' => function () {
                $fresh = new PluginOutlineTestSite();
                $fresh->load($this->tmpRoot, '/', $this->siteName);
                return $fresh;
            }));
        };
        $heard = function () use ($site) {
            return array_values(array_filter(array_column(HAXCMSPluginSystem::host($site)->log, 'message'), function ($m) {
                return preg_match('/^(asked|saved) /', $m) === 1;
            }));
        };
        $rename = function ($title) use ($site, $beforeSave) {
            return SiteDetailOperations::apply($site, array('operation' => 'setTitle', 'title' => $title), $beforeSave);
        };
        $this->assertSame(200, $rename('Renamed in place')['status'] ?? null);
        $this->assertSame('Renamed in place', json_decode($this->siteJson())->title);
        // the before hook compares with what is on disk
        $this->assertSame(array('asked Test Site > Renamed in place', 'saved Renamed in place'), $heard());
        $refused = $rename('A forbidden title');
        $this->assertSame(
            array('status' => 409, 'message' => 'that title is not allowed', 'data' => array('plugin' => 'fx-site-guard')),
            $refused['__failed'] ?? null
        );
        $this->assertSame('Renamed in place', json_decode($this->siteJson())->title);
        $this->assertCount(3, $heard(), 'and nothing was saved');
        // with no plugin on it saves as before
        $this->plugins(array());
        $this->assertSame(200, $rename('A forbidden title')['status'] ?? null);
    }

    public function testNoPluginMeansASettingsScreenAsksTheEngineNothing(): void
    {
        $site = $this->buildSite();
        $called = false;
        $idle = HAXCMSPluginSystem::siteSave($site, array('stored' => function () use (&$called) {
            $called = true;
            return null;
        }));
        $this->assertSame(array('veto' => null, 'state' => null), $idle);
        $this->assertFalse($called, 'the stored site was loaded with no plugin listening');
    }

    public function testAChangeToAPagesDetailsIsAPageSaveAndAVetoRefusesIt(): void
    {
        $site = $this->buildSite();
        $this->plugins(array('fx-probe-a', 'fx-vetoer'));
        $details = function ($id, $title) {
            $this->ops->params = array(
                'site_token' => 'good',
                'site' => array('name' => $this->siteName),
                'node' => array('id' => $id, 'details' => array('operation' => 'setTitle', 'title' => $title)),
            );
            $this->ops->rawParams = $this->ops->params;
            return $this->ops->saveNodeDetails();
        };
        $ok = $details('b', 'B renamed');
        $this->assertArrayNotHasKey('__failed', $ok, json_encode($ok));
        $log = $this->messages($site);
        $this->assertSame(1, $this->seen($log, 'fx-probe-a:page.before.save'));
        $this->assertSame(1, $this->seen($log, 'fx-probe-a:page.after.save'));
        // a page a plugin refuses is left as it is
        $json = json_decode($this->siteJson());
        foreach ($json->items as $i) {
            if ($i->id === 'a') {
                $i->title = 'forbidden';
            }
        }
        file_put_contents($this->tmpRoot . '/' . $this->siteName . '/site.json', json_encode($json, JSON_PRETTY_PRINT));
        $GLOBALS['HAXCMS']->loadedSite->load($this->tmpRoot, '/', $this->siteName);
        $stored = $this->siteJson();
        $no = $details('a', 'Anything');
        $this->assertSame(409, $no['__failed']['status'] ?? null, json_encode($no));
        $this->assertSame('fx-vetoer: forbidden', $no['__failed']['message']);
        $this->assertSame($stored, $this->siteJson());
    }

    public function testAPageWriteOutsideThePageSaveFiresThePageHooks(): void
    {
        $site = $this->buildSite();
        $this->plugins(array('fx-probe-a', 'fx-vetoer'));
        $page = $site->loadNode('a');
        $ok = HAXCMSPluginSystem::pageSave($site, array_merge(json_decode(json_encode($page), true), array('content' => '<p>new</p>')), $page);
        $this->assertNull($ok['veto']);
        HAXCMSPluginSystem::saved($site, $ok['state']);
        $log = $this->messages($site);
        $this->assertSame(1, $this->seen($log, 'fx-probe-a:page.before.save'));
        $this->assertSame(1, $this->seen($log, 'fx-probe-a:page.after.save'));
        $no = HAXCMSPluginSystem::pageSave($site, array_merge(json_decode(json_encode($page), true), array('title' => 'forbidden')), $page);
        $this->assertSame('fx-vetoer: forbidden', $no['veto']['message']);
        $this->assertNull($no['state']);
    }

    public function testCreateNodeFiresThePageHooksAndAVetoRefusesThePage(): void
    {
        $site = $this->buildSite();
        $this->plugins(array('fx-probe-a', 'fx-vetoer'));
        $ok = $this->createNode(array('node' => array('title' => 'Made by createNode')));
        $this->assertSame(200, $ok['status'] ?? null, json_encode($ok));
        $log = $this->messages($site);
        $this->assertSame(1, $this->seen($log, 'fx-probe-a:page.before.save'));
        $this->assertSame(1, $this->seen($log, 'fx-probe-a:page.after.save'));
        $stored = $this->siteJson();
        $no = $this->createNode(array('node' => array('title' => 'forbidden')));
        $this->assertSame(409, $no['__failed']['status']);
        $this->assertSame($stored, $this->siteJson());
    }

    /**
     * spec/13 7a, core's activity: with the log plugin on at info, an outline save writes one info entry naming the
     * site and what changed, and with Record traces on its trace is kept (haxtheweb/issues#3485). Mirrors "core's
     * activity reaches the log" in haxcms-nodejs test/unit/plugin-platform.test.cjs.
     */
    public function testAnOutlineSaveIsAnInfoEntryAndATraceInTheLogPlugin(): void
    {
        $site = $this->buildSite();
        putenv('HAXCMS_PLUGIN_DIRS');
        HAXCMSPluginSystem::reset();
        $this->assertSame(200, HAXCMSPluginSystem::enable(null, 'log', array())['status']);
        $this->assertSame(200, HAXCMSPluginSystem::saveSettings(null, 'log', array('traces' => true, 'level' => 'info', 'maxEntries' => 2000, 'maxTraces' => 200))['status']);
        HAXCMSPluginSystem::reset();
        try {
            $this->outlineSaveIsLogged($site);
        } finally {
            // the plugin is on in the system records; leave none on for the tests after this one
            HAXCMSPluginSystem::disable(null, 'log', array());
            HAXCMSPluginSystem::reset();
        }
    }

    private function outlineSaveIsLogged($site): void
    {
        $result = $this->runOutline($this->sent());
        $this->assertArrayNotHasKey('__failed', $result, json_encode($result));
        $sys = HAXCMSPluginSystem::systemHost();
        $entries = $sys->call('logList', array('query' => array('plugin' => 'core')), 'both')['body']['items'];
        $messages = array_map(function ($e) { return $e['message']; }, $entries);
        $name = $site->manifest->metadata->site->name;
        $this->assertContains('Outline saved on site ' . $name . ': 1 page created, 2 saved, 1 deleted', $messages, json_encode($messages));
        // the activity entry is info, from the site's engine (other core entries, such as a failure the environment
        // causes, may sit beside it: printed, not asserted)
        foreach ($entries as $e) {
            if (strpos($e['message'], 'Outline saved on site ') === 0) {
                $this->assertSame('info', $e['level']);
                $this->assertStringStartsWith('site:', $e['scope']);
            } elseif ($e['level'] !== 'info') {
                fwrite(STDERR, 'core log entry beside the activity: [' . $e['level'] . '] ' . $e['message'] . "\n");
            }
        }
        $traces = $sys->call('logTraceList', array('query' => array()), 'both')['body'];
        $this->assertSame(1, $traces['total'], json_encode($traces));
        $this->assertSame('saveOutline', $traces['items'][0]['op']);
        $this->assertSame(200, $traces['items'][0]['status']);
    }

    /**
     * Apache rewrites every API request to api.php?op=<path>; that routing value never reaches a plugin's query (the
     * log plugin's op filter matched the route path and hid every trace), while an op the client sent does.
     */
    public function testThePluginQueryLeavesOutTheRewritesOp(): void
    {
        include_once __DIR__ . '/../../lib/plugins/HAXCMSPluginRoutes.php';
        $uri = '/system/api/v1/plugins/log/traces?page=2';
        $this->assertSame(array('page' => '2'), HAXCMSPluginRoutes::requestQuery(array('op' => 'api/v1/plugins/log/traces', 'page' => '2'), $uri));
        $this->assertSame(array('op' => 'saveOutline'), HAXCMSPluginRoutes::requestQuery(array('op' => 'saveOutline'), $uri));
        $this->assertSame(array('flag' => 'veto'), HAXCMSPluginRoutes::requestQuery(array('flag' => 'veto'), $uri));
    }

    public function testCoreActivityNamesRecordsByTitleAndIdAndSiteEventsByName(): void
    {
        $this->assertSame('Intro (item-1)', HAXCMSPluginSystem::activityLabel('page', array('id' => 'item-1', 'title' => 'Intro')));
        $this->assertSame('my-site', HAXCMSPluginSystem::activityLabel('site', array('id' => 'u', 'metadata' => array('site' => array('name' => 'my-site')))));
        $this->assertSame(81, mb_strlen(HAXCMSPluginSystem::activityName(str_repeat('x', 200))));
        $this->assertSame('(unnamed)', HAXCMSPluginSystem::activityName(''));
        $this->assertSame('Site created: a', HAXCMSPluginSystem::activityEvent('site.after.create', array('name' => 'a')));
        $this->assertSame('Site duplicated: a to b', HAXCMSPluginSystem::activityEvent('site.after.duplicate', array('source' => 'a', 'name' => 'b')));
        $this->assertSame('Site archived: a (as a-2)', HAXCMSPluginSystem::activityEvent('site.after.archive', array('name' => 'a', 'archivedName' => 'a-2')));
        $this->assertSame('Site restored: a', HAXCMSPluginSystem::activityEvent('site.after.restore', array('name' => 'a')));
        $this->assertSame('Site exported: a', HAXCMSPluginSystem::activityEvent('site.after.export', array('name' => 'a')));
        $this->assertNull(HAXCMSPluginSystem::activityEvent('user.after.login', array('name' => 'ada')));
        // haxtheweb/issues#3542 H4: plain words, never an operation's code
        // name; same lines as haxcms-nodejs plugin-platform.test.cjs
        $site = (object) array('manifest' => (object) array('metadata' => (object) array('site' => (object) array('name' => 'blog'))));
        $this->assertSame(
            'File renamed: files/old.png → files/new.png on site blog',
            HAXCMSPluginSystem::recordActivity('file', 'update', array('id' => 'u2', 'name' => 'new.png', 'path' => 'files/new.png'), array('id' => 'u1', 'name' => 'old.png', 'path' => 'files/old.png'), $site)
        );
        $this->assertSame(
            'File resized: a.png (u1) on site blog',
            HAXCMSPluginSystem::recordActivity('file', 'update', array('id' => 'u1', 'name' => 'a.png', 'path' => 'files/a.png', 'operation' => 'scale'), array('id' => 'u1', 'name' => 'a.png', 'path' => 'files/a.png'), $site)
        );
        // haxtheweb/issues#3546: an operation says what it did, not "saved"
        foreach (array('rotate-90' => 'File rotated', 'duplicate' => 'File duplicated') as $operation => $said) {
            $this->assertSame(
                $said . ': a.png (u1) on site blog',
                HAXCMSPluginSystem::recordActivity('file', 'update', array('id' => 'u1', 'name' => 'a.png', 'path' => 'files/a.png', 'operation' => $operation), array('id' => 'u1', 'name' => 'a.png', 'path' => 'files/a.png'), $site)
            );
        }
        foreach (array(array(true, 'Page locked'), array(false, 'Page unlocked')) as $case) {
            $this->assertSame(
                $case[1] . ': Intro (item-1) on site blog',
                HAXCMSPluginSystem::recordActivity('page', 'update', array('id' => 'item-1', 'title' => 'Intro', 'metadata' => array('locked' => $case[0])), array('id' => 'item-1', 'title' => 'Intro', 'metadata' => array()), $site, 'setLocked')
            );
        }
        $this->assertSame(
            'Page saved: Intro (item-1) on site blog',
            HAXCMSPluginSystem::recordActivity('page', 'update', array('id' => 'item-1', 'title' => 'Intro'), array('id' => 'item-1', 'title' => 'Intro'), $site)
        );
        $this->assertSame(
            'Site settings saved: blog',
            HAXCMSPluginSystem::recordActivity('site', 'update', array('id' => 'u', 'metadata' => array('site' => array('name' => 'blog'))), array(), $site)
        );
        $this->assertSame('Outline saved on site blog: 2 pages saved, 1 deleted', HAXCMSPluginSystem::bulkActivity('page', 'saveOutline', array(array('update', 2), array('delete', 1)), $site));
        $this->assertSame('Pages added on site blog: 1 page created', HAXCMSPluginSystem::bulkActivity('page', 'createNode', array(array('create', 1)), $site));
        $this->assertSame('Bulk change on site blog: no pages changed', HAXCMSPluginSystem::bulkActivity('page', 'somethingElse', array(), $site));
    }

    /** the trace subscriber's last delivery (fx-trace keeps it in its system store) */
    private function traced($site): array
    {
        // the system config folder the site's engine writes to (where a test run puts it can differ)
        $file = HAXCMSPluginSystem::host($site)->configDir . '/systemData/fx-trace/traces.json';
        $this->assertFileExists($file);
        return json_decode(file_get_contents($file), true);
    }

    /**
     * spec/06 Traces (haxtheweb/issues#3485): an outline save is one transaction for the whole request, and its
     * trace shows the site lock, the before hooks, core's real file writes, the after hooks and the response, in
     * that order, with paths relative to their scope (never absolute). Mirrors "an outline save's trace" in
     * haxcms-nodejs test/unit/plugin-platform.test.cjs.
     */
    public function testAnOutlineSaveTraceIsOneTransactionWithTheWritesBetweenTheHooks(): void
    {
        $site = $this->buildSite();
        $this->plugins(array('fx-probe-a', 'fx-trace'));
        SiteWriteLock::$requestWaitedMs = 7;
        try {
            $result = $this->runOutline($this->sent());
        } finally {
            SiteWriteLock::$requestWaitedMs = null;
        }
        $this->assertArrayNotHasKey('__failed', $result, json_encode($result));
        $t = $this->traced($site);
        $this->assertTrue($t['hasTrace']);
        $this->assertSame('saveOutline', $t['origin']);
        $ev = $t['events'];
        $this->assertSame(array('request', 'saveOutline'), array($ev[0]['kind'], $ev[0]['op'] ?? null));
        $this->assertSame(array('lock', 'acquired', 'site', 7), array($ev[1]['kind'], $ev[1]['lock'], $ev[1]['scope'], $ev[1]['waitedMs']));
        $last = $ev[count($ev) - 1];
        $this->assertSame(array('response', 'saveOutline', 200), array($last['kind'], $last['op'] ?? null, $last['status']));
        $this->assertSame(array('lock', 'released'), array($ev[count($ev) - 2]['kind'], $ev[count($ev) - 2]['lock']));
        $hooks = array_values(array_map(function ($e) {
            return $e['hook'];
        }, array_filter($ev, function ($e) {
            return $e['kind'] === 'hook';
        })));
        $this->assertSame(1, count(array_keys($hooks, 'transaction.before.start', true)));
        $this->assertSame(1, count(array_keys($hooks, 'transaction.before.end', true)));
        $lastBefore = -1;
        $firstAfter = PHP_INT_MAX;
        foreach ($ev as $i => $e) {
            if (strpos($e['hook'] ?? '', 'entity.before.') === 0) {
                $lastBefore = $i;
            }
            if (strpos($e['hook'] ?? '', 'entity.after.') === 0 && $i < $firstAfter) {
                $firstAfter = $i;
            }
        }
        $sitePaths = array();
        foreach ($ev as $i => $e) {
            if (isset($e['path'])) {
                $this->assertStringStartsNotWith('/', $e['path']);
                $this->assertStringEndsNotWith('.tmp', $e['path']);
            }
            if (in_array($e['kind'], array('write', 'delete'), true) && $e['scope'] === 'site') {
                $sitePaths[] = $e['kind'] . ' ' . $e['path'];
                $this->assertGreaterThan($lastBefore, $i, $e['path']);
                $this->assertLessThan($firstAfter, $i, $e['path']);
            }
        }
        $this->assertContains('write site.json', $sitePaths);
        // b is deleted: its page leaves the site folder
        $this->assertContains('delete pages/b/index.html', $sitePaths, json_encode($sitePaths));
        $this->assertNotEmpty(preg_grep('#^write pages/.+/index\.html$#', $sitePaths), json_encode($sitePaths));
        $this->assertStringNotContainsString($this->tmpRoot, json_encode($ev));
    }

    /**
     * spec/06 Traces, "Where it came from" (haxtheweb/issues#3486): the trace subscriber is handed traceInfo with the
     * backend that recorded it and the client the request declared in X-HAX-Client, read by the request layer. Mirrors
     * "a trace says where it came from" in haxcms-nodejs test/unit/plugin-platform.test.cjs.
     */
    public function testAnOutlineSaveTraceSaysWhereItCameFrom(): void
    {
        $site = $this->buildSite();
        $this->plugins(array('fx-trace'));
        $_SERVER['HTTP_X_HAX_CLIENT'] = 'haxcms-mcp/1.4.0';
        try {
            $result = $this->runOutline($this->sent());
        } finally {
            unset($_SERVER['HTTP_X_HAX_CLIENT']);
        }
        $this->assertArrayNotHasKey('__failed', $result, json_encode($result));
        $info = $this->traced($site)['info'];
        $this->assertSame(1, $info['format']);
        $this->assertSame(array('php', 'server'), array($info['haxcms']['runtime'], $info['haxcms']['target']));
        $this->assertIsString($info['haxcms']['version']);
        $this->assertSame(array('name' => 'haxcms-mcp', 'version' => '1.4.0', 'declared' => true), $info['caller']);
    }

    /**
     * spec/06 Traces, "Where it came from": who the request said drove it (X-HAX-Actor), agent or human in any case,
     * and nothing else; mirrors the actor test in haxcms-nodejs test/unit/plugin-platform.test.cjs.
     */
    public function testAnOutlineSaveTraceRecordsTheActor(): void
    {
        $site = $this->buildSite();
        $this->plugins(array('fx-trace'));
        $seen = array();
        foreach (array('Agent', 'human', 'robot<b>', null) as $actor) {
            if ($actor === null) {
                unset($_SERVER['HTTP_X_HAX_ACTOR']);
            } else {
                $_SERVER['HTTP_X_HAX_ACTOR'] = $actor;
            }
            try {
                $result = $this->runOutline($this->sent());
            } finally {
                unset($_SERVER['HTTP_X_HAX_ACTOR']);
            }
            $this->assertArrayNotHasKey('__failed', $result, json_encode($result));
            $traced = $this->traced($site);
            $seen[] = $traced['info']['actor'] ?? null;
            $this->assertStringNotContainsString('robot', json_encode($traced));
        }
        $this->assertSame(array('agent', 'human', null, null), $seen);
    }

    public function testADeclaredActorIsOnlyAgentOrHuman(): void
    {
        $engine = new HAXCMSPluginEngine(array('site' => null));
        $this->assertSame('agent', $engine->declaredActor('AGENT'));
        $this->assertSame('human', $engine->declaredActor(array(' human ')));
        $this->assertNull($engine->declaredActor('robot'));
        $this->assertNull($engine->declaredActor(''));
        $this->assertNull($engine->declaredActor(null));
        $this->assertSame('agent', HAXCMSPluginEngine::actorHeader(array('X-HAX-Actor' => 'agent')));
    }

    /** A request with no X-HAX-Client records no caller; the save answers exactly as with one. */
    public function testAnOutlineSaveWithNoDeclaredClientRecordsNoCaller(): void
    {
        $site = $this->buildSite();
        $this->plugins(array('fx-trace'));
        unset($_SERVER['HTTP_X_HAX_CLIENT']);
        $result = $this->runOutline($this->sent());
        $this->assertArrayNotHasKey('__failed', $result, json_encode($result));
        $info = $this->traced($site)['info'];
        $this->assertArrayNotHasKey('caller', $info);
        $this->assertSame('php', $info['haxcms']['runtime']);
    }

    /**
     * The caller rule (schema/trace-callers.json): a known name with a valid version is kept; anything else is
     * "unknown" and never copied, including a trailing newline that PHP's $ would otherwise let through.
     */
    public function testADeclaredCallerIsKeptOnlyAsAKnownNameAndVersion(): void
    {
        $engine = new HAXCMSPluginEngine(array('site' => null));
        $unknown = array('name' => 'unknown', 'declared' => true);
        $this->assertSame(array('name' => 'workbench', 'version' => '26.12.0', 'declared' => true), $engine->declaredCaller('workbench/26.12.0'));
        $this->assertSame(array('name' => 'hax-cli', 'version' => '1.0.0-beta.2', 'declared' => true), $engine->declaredCaller(array('hax-cli/1.0.0-beta.2')));
        $this->assertNull($engine->declaredCaller(null));
        $this->assertNull($engine->declaredCaller(''));
        $this->assertSame($unknown, $engine->declaredCaller('my-scraper/2.0.0'));
        $this->assertSame($unknown, $engine->declaredCaller('haxcms-mcp/<img src=x onerror=alert(1)>'));
        $this->assertSame($unknown, $engine->declaredCaller("haxcms-mcp/1.4.0\n"));
        $this->assertSame($unknown, $engine->declaredCaller('haxcms-mcp'));
        $this->assertSame($unknown, $engine->declaredCaller('haxcms-mcp/1.4.0' . str_repeat('0', 60)));
        $this->assertSame('x', HAXCMSPluginEngine::callerHeader(array('X-Hax-Client' => 'x')));
        $this->assertNull(HAXCMSPluginEngine::callerHeader(array('Accept' => 'x')));
    }

    public function testCreateNodeWithItemsFiresOneBulkTransactionAndAVetoAddsNoPage(): void
    {
        $site = $this->buildSite();
        $this->plugins(array('fx-probe-a', 'fx-vetoer'));
        $ok = $this->createNode(array('items' => array(
            array('id' => 'n1', 'title' => 'One', 'parent' => null, 'indent' => 0, 'order' => 5),
            array('id' => 'n2', 'title' => 'Two', 'parent' => null, 'indent' => 0, 'order' => 6),
        )));
        $this->assertArrayNotHasKey('__failed', $ok, json_encode($ok));
        $log = $this->messages($site);
        $this->assertSame(2, $this->seen($log, 'fx-probe-a:page.before.save'));
        $this->assertSame(2, $this->seen($log, 'fx-probe-a:page.after.save'));
        // one transaction for the whole request (spec/06)
        $this->assertSame(1, $this->seen($log, 'fx-probe-a:transaction.before.start'));
        $stored = $this->siteJson();
        $no = $this->createNode(array('items' => array(
            array('id' => 'n3', 'title' => 'Fine', 'parent' => null, 'indent' => 0, 'order' => 7),
            array('id' => 'n4', 'title' => 'forbidden', 'parent' => null, 'indent' => 0, 'order' => 8),
        )));
        $this->assertSame(409, $no['__failed']['status']);
        $this->assertSame($stored, $this->siteJson());
    }
}

class PluginOutlineTestHaxcms extends OperationsTestHaxcms
{
    public $outlineSchema;
    /** how many times an operation asked for the site */
    public $loads = 0;

    public function loadSite($name, $create = false, $domain = null, $build = null)
    {
        $this->loads++;
        return parent::loadSite($name, $create, $domain, $build);
    }

    /** who logout() revoked, for PluginCoreEventsTest */
    public $revoked = array();

    public function decodeRefreshToken($token)
    {
        return (object) array('user' => 'ada', 'family' => 'f1');
    }

    public function revokeRefreshSession($user, $family = null)
    {
        $this->revoked[] = $user;
    }

    public function setRefreshTokenCookie($value = '', $ttl = null)
    {
        return true;
    }

    public function __construct()
    {
        parent::__construct();
        $this->outlineSchema = new JSONOutlineSchema();
    }

    public function generateMachineName($name)
    {
        $name = preg_replace('/[^a-zA-Z0-9_-]+/', '-', (string) $name);
        $name = strtolower(trim($name, '-_'));
        return $name === '' ? 'default' : $name;
    }
}

/** HAXCMSSite double: git and the generated-file rebuilds are stubbed */
class PluginOutlineTestSite extends HAXCMSSite
{
    public function gitCommit($msg = 'Committed changes')
    {
        return true;
    }

    public function rebuildManagedFiles($templates = array())
    {
        return null;
    }

    public function updateAlternateFormats($format = null)
    {
        return null;
    }

    public function writePageAlternateFormats($page, $htmlContent = '')
    {
        return true;
    }
}
