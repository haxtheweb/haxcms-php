<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/PageCheckStatus.php';
require_once dirname(__DIR__, 2) . '/lib/Notifications.php';
require_once dirname(__DIR__, 2) . '/lib/plugins/HAXCMSPluginSystem.php';

/**
 * Notifications for the workbench bell (haxtheweb/issues#3172):
 * lib/Notifications.php (the hook, item contract and core sources) and
 * GET v1/notifications, v1/notifications/whats-new, v1/notifications/tips
 * (lib/systemRoutes/v1/notifications.php). Mirrors haxcms-nodejs
 * test/unit/notifications.test.cjs.
 */
class NotificationsTest extends TestCase
{
    const RELEASE = '6f1c2b0e-3d4a-4e8f-9a51-7c2d8b6e0f13';
    const TYPE = array(
        'uuid' => '1d0d9f37-8a0d-4b35-98c5-5a2612df1370',
        'key' => 'feature',
        'label' => 'Feature',
        'icon' => 'icons:stars',
        'color' => '--ddd-primary-8',
        'ink' => 'black',
    );

    private $savedHaxcms = null;
    private $sites = '';
    private $lib = '';
    private $created = array();
    private $pluginRoot = '';

    protected function setUp(): void
    {
        $this->savedHaxcms = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        $suffix = bin2hex(random_bytes(5));
        $stub = new NotificationsHaxcmsStub();
        $stub->sitesDirectory = '_sites_' . $suffix;
        $stub->configDirectory = HAXCMS_ROOT . '/_config_' . $suffix;
        $stub->basePath = '/';
        mkdir($stub->configDirectory, 0777, true);
        $GLOBALS['HAXCMS'] = $stub;
        $this->sites = HAXCMS_ROOT . '/' . $stub->sitesDirectory;
        $this->lib = HAXCMS_ROOT . '/build/es6/node_modules/@haxtheweb/app-hax/lib/whats-new';
        $this->created = array($this->sites, $stub->configDirectory);
        // plugins for these tests live in their own HAXcms root
        $this->pluginRoot = sys_get_temp_dir() . '/haxcms-notify-plugins-' . $suffix;
        mkdir($this->pluginRoot . '/_config/plugins', 0777, true);
        $this->created[] = $this->pluginRoot;
        HAXCMSPluginSystem::configure(array('root' => $this->pluginRoot));
    }

    protected function tearDown(): void
    {
        foreach ($this->created as $dir) {
            $this->removeTree($dir);
        }
        foreach (array('whats-new.json', 'tips.json') as $f) {
            if (is_file($this->lib . '/' . $f) && is_file($this->lib . '/.test-' . $f)) {
                unlink($this->lib . '/' . $f);
                unlink($this->lib . '/.test-' . $f);
            }
        }
        HAXCMSPluginSystem::configure(array('root' => HAXCMS_ROOT));
        HAXCMSPluginSystem::rescan();
        if ($this->savedHaxcms !== null) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
    }

    private function removeTree($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($dir);
    }

    /** put What's New and tips data in the build, unless the build has its own */
    private function withBuildData()
    {
        if (!is_dir($this->lib)) {
            mkdir($this->lib, 0777, true);
            $this->created[] = HAXCMS_ROOT . '/build/es6/node_modules/@haxtheweb/app-hax';
        }
        $files = array(
            'whats-new.json' => array(
                'types' => array(self::TYPE),
                'releases' => array(array(
                    'uuid' => self::RELEASE,
                    'items' => array(array(
                        'uuid' => '8d80b1ee-82b8-4a37-9912-e0c430195761',
                        'kind' => 'update',
                        'type' => self::TYPE['uuid'],
                        'label' => 'My Workbench',
                        'description' => 'Pick up where you left off.',
                    )),
                )),
            ),
            'tips.json' => array(
                'types' => array(self::TYPE),
                'items' => array($this->tip('t-1', 'Say Ok Future'), $this->tip('t-2', 'Drop a file')),
            ),
        );
        foreach ($files as $name => $data) {
            if (is_file($this->lib . '/' . $name)) {
                $this->markTestSkipped('this checkout ships its own ' . $name);
            }
            file_put_contents($this->lib . '/' . $name, json_encode($data));
            touch($this->lib . '/.test-' . $name);
        }
    }

    /**
     * An enabled plugin in the test root's system contrib tier. $hooks maps
     * a hook name to the body of its PHP method ($ctx is the argument).
     * Class names can't be reused in one process, so every call makes a
     * plugin id of its own.
     */
    private function addPlugin($name, $hooks)
    {
        // plugins load only where the plugin spec is installed (HAXCMS_PLUGIN_SPEC_DIR); the plugins workflow
        // runs these with it and fails on a skip
        if (!HAXCMSPluginSystem::specRoot()) {
            $this->markTestSkipped('the plugin spec is not installed here (set HAXCMS_PLUGIN_SPEC_DIR)');
        }
        $id = $name . '-' . bin2hex(random_bytes(4));
        $dir = $this->pluginRoot . '/_plugins/' . $id;
        mkdir($dir . '/src/php', 0777, true);
        file_put_contents($dir . '/plugin.yaml', \Symfony\Component\Yaml\Yaml::dump(array(
            'specVersion' => '0.1.0',
            'id' => $id,
            'uuid' => '2ce035c0-be67-49e5-8718-eb581dcf031d',
            'title' => $id,
            'description' => 'The ' . $name . ' test plugin',
            'version' => '0.0.1',
            'runtimes' => array('php'),
            'entry' => array('php' => 'src/php/Plugin.php'),
            'hooks' => array_map(function ($h) {
                return array('name' => $h);
            }, array_keys($hooks)),
        ), 4));
        $methods = '';
        foreach ($hooks as $hook => $body) {
            $methods .= '  public function ' . HAXCMSPluginEngine::camelHook($hook) . '($ctx) { ' . $body . " }\n";
        }
        file_put_contents($dir . '/src/php/Plugin.php', "<?php\nclass " . HAXCMSPluginEngine::studly($id) . " {\n" . $methods . "}\n");
        // enabled for the system: its record on the plugin entity
        file_put_contents($this->pluginRoot . '/_config/plugins/' . $id . '.json', json_encode(array('enabled' => true)));
        HAXCMSPluginSystem::rescan();
        return $id;
    }

    private function tip($uuid, $label)
    {
        return array('uuid' => $uuid, 'slug' => $uuid, 'kind' => 'tip', 'type' => self::TYPE['uuid'], 'label' => $label, 'description' => 'About ' . $label);
    }

    private function writeSite($name, $id, $report = null)
    {
        $dir = $this->sites . '/' . $name;
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/site.json', json_encode(array(
            'id' => $id,
            'title' => 'Site ' . $name,
            'metadata' => array('site' => array('name' => $name)),
            'items' => array(array('id' => 'item-1')),
        )));
        if ($report !== null) {
            PageCheckStatus::writeReport($GLOBALS['HAXCMS']->configDirectory, $id, array(
                'source' => 'save',
                'pages' => array('item-1' => $report),
            ), 7);
        }
    }

    private function ctx()
    {
        return array('user' => 'admin', 'now' => gmmktime(12, 0, 0, 12, 2, 2026));
    }

    private function invoke($route)
    {
        $context = new stdClass();
        $context->method = 'GET';
        $context->params = array();
        $context->apiBasePath = '/system/api';
        $context->routeSuffix = $route;
        $handler = include dirname(__DIR__, 2) . '/lib/systemRoutes/v1/notifications.php';
        ob_start();
        $handler($context);
        return json_decode(ob_get_clean(), true);
    }

    public function testItemsAreNamespacedAndGetSafeDefaults(): void
    {
        $item = Notifications::normalizeItem('log', array('id' => 'errors', 'title' => '100 errors in the last 24 hours'));
        $this->assertSame('log/errors', $item['id']);
        $this->assertSame('log', $item['source']);
        $this->assertSame('status', $item['kind']);
        $this->assertSame('info', $item['severity']);
        $this->assertSame('snooze', $item['dismiss']);
        $this->assertTrue($item['counts']);
        $this->assertFalse($item['toast']);
        $this->assertNull($item['action']);
    }

    public function testRefusesScriptAndProtocolRelativeLinks(): void
    {
        foreach (array('javascript:alert(1)', '//evil.example/x', '/\\evil.example', 'data:text/html,x') as $href) {
            $item = Notifications::normalizeItem('log', array('id' => 'x', 'title' => 'x', 'action' => array('type' => 'link', 'href' => $href)));
            $this->assertNull($item['action'], $href);
        }
        $ok = Notifications::normalizeItem('log', array('id' => 'x', 'title' => 'x', 'action' => array('type' => 'link', 'href' => '/x/admin/log')));
        $this->assertSame(array('type' => 'link', 'href' => '/x/admin/log'), $ok['action']);
    }

    public function testDropsItemsWithoutAnIdOrTitle(): void
    {
        $this->assertNull(Notifications::normalizeItem('log', array('title' => 'x')));
        $this->assertNull(Notifications::normalizeItem('log', array('id' => 'x')));
        $this->assertNull(Notifications::normalizeItem('log', array('id' => '<b>', 'title' => 'x')));
    }

    public function testTipsDoNotCountAndJobsKeepTheirState(): void
    {
        $this->assertFalse(Notifications::normalizeItem('x', array('id' => 't', 'title' => 't', 'kind' => 'tip'))['counts']);
        $job = Notifications::normalizeItem('x', array(
            'id' => 'pdf',
            'title' => 'Building PDF',
            'kind' => 'job',
            'job' => array('state' => 'working', 'step' => 'page 12 of 40', 'progress' => 1.7),
        ));
        $this->assertSame(array('state' => 'working', 'step' => 'page 12 of 40', 'progress' => 1), $job['job']);
    }

    public function testAPluginAddsItemsThroughNotificationsAfterReadNamespacedByItsId(): void
    {
        $log = $this->addPlugin('log', array(
            'notifications.after.read' => '$items = $ctx->subject["items"];
                $items[] = array("id" => "errors", "severity" => "warning", "title" => "100 errors in the last 24 hours", "action" => array("type" => "link", "href" => "/x/admin/log"));
                $items[] = array("id" => "core.page-check", "title" => "Forged");
                $items[] = array("id" => "bad", "title" => "Script", "action" => array("type" => "link", "href" => "javascript:x"));
                return array("items" => $items);',
        ));
        $items = Notifications::collect($this->ctx());
        $mine = array_values(array_filter($items, function ($i) use ($log) {
            return $i['source'] === $log;
        }));
        $this->assertSame(
            array($log . '/errors', $log . '/core.page-check', $log . '/bad'),
            array_column($mine, 'id')
        );
        // the unsafe link is dropped, the item stays
        $this->assertNull($mine[2]['action']);
    }

    public function testAPluginCanLeaveOutACoreSourceAndABrokenOneChangesNothing(): void
    {
        $this->withBuildData();
        $this->writeSite('fix', 'uuid-fix', array('fix' => 3, 'check' => 0));
        $this->addPlugin('quiet', array(
            'notifications.before.read' => 'return array("sources" => array_values(array_diff($ctx->subject["sources"], array("core.page-check"))));',
        ));
        $this->addPlugin('broken', array(
            'notifications.after.read' => 'throw new RuntimeException("boom");',
        ));
        $items = Notifications::collect($this->ctx());
        $this->assertNotEmpty($items);
        foreach ($items as $item) {
            $this->assertNotSame('core.page-check', $item['source']);
        }
    }

    public function testOldPagesOnlyOnSitesThatAskedWithALinkToFreshness(): void
    {
        $now = $this->ctx()['now'];
        $page = function ($days) use ($now) {
            return array('id' => 'p' . $days, 'metadata' => array('updated' => $now - $days * 86400));
        };
        foreach (array(
            array('asked', array($page(400), $page(500), $page(10)), 365),
            array('one', array($page(100)), 90),
            array('fresh', array($page(10)), 90),
            array('silent', array($page(4000)), null),
        ) as list($name, $pages, $days)) {
            $this->writeSite($name, 'uuid-' . $name);
            $file = $this->sites . '/' . $name . '/site.json';
            $site = json_decode(file_get_contents($file), true);
            $site['items'] = $pages;
            file_put_contents($file, json_encode($site));
            if ($days) {
                InsightsStore::saveSettings($GLOBALS['HAXCMS']->configDirectory, 'uuid-' . $name, array('reminderDays' => $days));
            }
        }
        $items = array_values(array_filter(Notifications::collect($this->ctx()), function ($i) {
            return $i['source'] === 'core.stale-pages';
        }));
        $this->assertSame(
            array('core.stale-pages/site.uuid-asked', 'core.stale-pages/site.uuid-one'),
            array_column($items, 'id')
        );
        $this->assertSame('info', $items[0]['severity']);
        $this->assertSame('2 pages not saved in 365 days', $items[0]['description']);
        $this->assertSame('1 page not saved in 90 days', $items[1]['description']);
        $this->assertSame('days-365', $items[0]['fingerprint']);
        $this->assertSame('stalePages', $items[0]['i18n']['description']);
        $this->assertSame(2, $items[0]['i18n']['params']->count);
        $this->assertSame(365, $items[0]['i18n']['params']->days);
        $this->assertSame(array(
            'type' => 'link',
            'href' => '/' . $GLOBALS['HAXCMS']->sitesDirectory . '/asked/?admin=reports-freshness',
        ), $items[0]['action']);
    }

    public function testLinksThatStoppedWorkingOnlyWhereRechecksWereAskedFor(): void
    {
        $this->withBuildData();
        $config = $GLOBALS['HAXCMS']->configDirectory;
        foreach (array('asked' => array(7, 2), 'fine' => array(7, 0), 'not-asked' => array(null, 3), 'one' => array(30, 1)) as $name => list($days, $stopped)) {
            $id = 'uuid-' . $name;
            $this->writeSite($name, $id);
            $links = array();
            foreach (array('a', 'b', 'c') as $i => $page) {
                $link = array('href' => 'https://example.org/' . $page, 'state' => $i < $stopped ? 'broken' : 'ok', 'checked' => 2000);
                if ($i < $stopped) {
                    $link['brokeAt'] = 1000 + $i;
                }
                $links[] = $link;
            }
            LinkRecord::writeLinks($config, $id, $links);
            if ($days) {
                InsightsStore::saveSettings($config, $id, array('linkRecheckDays' => $days));
            }
        }
        $items = array_values(array_filter(Notifications::collect($this->ctx()), function ($i) {
            return $i['source'] === 'core.broken-links';
        }));
        $this->assertSame(
            array('core.broken-links/site.uuid-asked', 'core.broken-links/site.uuid-one'),
            array_column($items, 'id')
        );
        $this->assertSame('warning', $items[0]['severity']);
        $this->assertSame('2 outside links stopped working', $items[0]['description']);
        $this->assertSame('1 outside link stopped working', $items[1]['description']);
        $this->assertSame('broke-1001', $items[0]['fingerprint']);
        $this->assertSame('brokenLinks', $items[0]['i18n']['description']);
        $this->assertSame(2, $items[0]['i18n']['params']->count);
        $this->assertSame(array(
            'type' => 'link',
            'href' => '/' . $GLOBALS['HAXCMS']->sitesDirectory . '/asked/?admin=reports-links',
        ), $items[0]['action']);
    }

    public function testPageCheckWelcomeAndTipWorstFirst(): void
    {
        $this->withBuildData();
        $this->writeSite('review', 'uuid-review', array('fix' => 0, 'check' => 2));
        $this->writeSite('fix', 'uuid-fix', array('fix' => 3, 'check' => 0));
        $this->writeSite('clear', 'uuid-clear', array('fix' => 0, 'check' => 0));
        $this->writeSite('unchecked', 'uuid-unchecked');
        $items = Notifications::collect($this->ctx());
        $this->assertSame(array(
            'core.page-check/site.uuid-fix',
            'core.page-check/site.uuid-review',
            'core.release/welcome.' . self::RELEASE,
            'core.tips/tip-of-the-day',
        ), array_column($items, 'id'));
        list($fix, $review, $welcome, $tip) = $items;
        $this->assertSame('error', $fix['severity']);
        $this->assertSame('fix', $fix['fingerprint']);
        $this->assertSame('Page check: 3 to fix', $fix['description']);
        $this->assertSame('pageCheckFix', $fix['i18n']['description']);
        $this->assertArrayNotHasKey('title', $fix['i18n']);
        $this->assertSame(3, $fix['i18n']['params']->count);
        $this->assertSame(array('type' => 'link', 'href' => '/' . $GLOBALS['HAXCMS']->sitesDirectory . '/fix/'), $fix['action']);
        $this->assertSame('warning', $review['severity']);
        $this->assertSame('check', $review['fingerprint']);
        $this->assertSame('Welcome to HAX 26.12.0', $welcome['title']);
        $this->assertSame('forever', $welcome['dismiss']);
        $this->assertSame('releaseWelcome', $welcome['i18n']['title']);
        $this->assertSame('releaseWelcomeDescription', $welcome['i18n']['description']);
        $this->assertSame('26.12.0', $welcome['i18n']['params']->version);
        $this->assertSame('whatsNew', $welcome['action']['program']);
        $this->assertFalse($tip['counts']);
        $this->assertSame('never', $tip['dismiss']);
        $this->assertSame('tips', $tip['action']['program']);
    }

    public function testTodaysTipIsTheSameAllDayAsThePluginPicksIt(): void
    {
        $pool = array($this->tip('a', 'A'), $this->tip('b', 'B'), $this->tip('c', 'C'));
        $morning = Notifications::tipOfTheDay($pool, gmmktime(1, 0, 0, 12, 2, 2026));
        $night = Notifications::tipOfTheDay($pool, gmmktime(23, 0, 0, 12, 2, 2026));
        $this->assertSame($morning, $night);
        // FNV-1a of "2026-12-02:"; the same pick haxcms-nodejs makes
        $h = 0x811c9dc5;
        foreach (str_split('2026-12-02:') as $c) {
            $h = (($h ^ ord($c)) * 0x01000193) & 0xFFFFFFFF;
        }
        $this->assertSame($pool[$h % 3], $morning);
        $this->assertSame(1653794504, $h, 'matches the Node pick for that day');
    }

    public function testRoutesAnswerItemsWhatsNewAndTips(): void
    {
        $this->withBuildData();
        $this->writeSite('fix', 'uuid-fix', array('fix' => 1, 'check' => 0));
        $list = $this->invoke('v1/notifications');
        $this->assertSame(200, $list['status']);
        $this->assertSame('core.page-check/site.uuid-fix', $list['data']['items'][0]['id']);
        $whatsNew = $this->invoke('v1/notifications/whats-new');
        $this->assertSame('26.12.0', $whatsNew['data']['version']);
        $this->assertSame(self::RELEASE, $whatsNew['data']['release']['uuid']);
        $this->assertSame('My Workbench', $whatsNew['data']['release']['items'][0]['label']);
        $tips = $this->invoke('v1/notifications/tips');
        // core's two, then this backend's own (system/coreConfig/entities/notifications)
        $uuids = array_column($tips['data']['items'], 'uuid');
        $this->assertSame(array('t-1', 't-2', '4c7d2a9e-8b61-4f0a-9d3e-2f5b6c1a7e84'), $uuids);
        $this->assertContains($tips['data']['today'], $uuids);
    }

    /** a folder of layer files */
    private function layerDir($files)
    {
        $dir = HAXCMS_ROOT . '/_layer_' . bin2hex(random_bytes(5));
        mkdir($dir, 0777, true);
        $this->created[] = $dir;
        foreach ($files as $name => $data) {
            file_put_contents($dir . '/' . $name, json_encode($data));
        }
        return $dir;
    }

    private function lctx($platformDir)
    {
        return array_merge($this->ctx(), array('platformDir' => $platformDir));
    }

    public function testThisBackendsFileAddsTipsAndJoinsTheCurrentRelease(): void
    {
        $this->withBuildData();
        $dir = $this->layerDir(array('tips.json' => array(
            'tips' => array($this->tip('p-1', 'Every page keeps its history')),
            'releases' => array(array('uuid' => self::RELEASE, 'items' => array(
                array('uuid' => 'p-update', 'kind' => 'update', 'type' => self::TYPE['uuid'], 'label' => 'Server only'),
            ))),
        )));
        $content = Notifications::loadContent($this->lctx($dir));
        $this->assertSame(array('t-1', 't-2', 'p-1'), array_column($content['tips'], 'uuid'));
        $this->assertSame(array('8d80b1ee-82b8-4a37-9912-e0c430195761', 'p-update'), array_column($content['releases'][0]['items'], 'uuid'));
    }

    public function testAnInstallsConfigEntitiesNotificationsReplacesByUuid(): void
    {
        $this->withBuildData();
        $dir = $GLOBALS['HAXCMS']->configDirectory . '/entities/notifications';
        mkdir($dir, 0777, true);
        file_put_contents($dir . '/campus.json', json_encode(array(
            'tips' => array($this->tip('t-2', 'Ask the help desk'), $this->tip('i-1', 'Log in with Penn State')),
        )));
        $content = Notifications::loadContent($this->lctx($this->layerDir(array())));
        $this->assertSame(
            array(array('t-1', 'Say Ok Future'), array('t-2', 'Ask the help desk'), array('i-1', 'Log in with Penn State')),
            array_map(function ($e) {
                return array($e['uuid'], $e['label']);
            }, $content['tips'])
        );
    }

    public function testAPluginDropsAndAddsEntriesAndItsAdditionsAreChecked(): void
    {
        $this->withBuildData();
        $type = self::TYPE['uuid'];
        $tip = function ($uuid, $label, $extra) use ($type) {
            return 'array_merge(array("uuid" => "' . $uuid . '", "slug" => "' . $uuid . '", "kind" => "tip", "type" => "' . $type . '", "label" => "' . $label . '", "description" => "About ' . $label . '"), ' . $extra . ')';
        };
        $this->addPlugin('browser', array(
            'announcements.after.read' => '$content = $ctx->subject;
                $content["tips"] = array_values(array_filter($content["tips"], function ($e) { return $e["uuid"] !== "t-1"; }));
                $content["tips"][] = ' . $tip('b-1', 'Save your sites to a folder', 'array("visual" => array("mode" => "screenshot", "src" => "/tips/folder.webp", "alt" => "Folder"))') . ';
                $content["tips"][] = ' . $tip('b-2', 'Sneaky', 'array("visual" => array("mode" => "screenshot", "src" => "javascript:alert(1)", "alt" => "x"))') . ';
                $content["tips"][] = ' . $tip('b-3', 'Unknown type', 'array("type" => "nope")') . ';
                return $content;',
        ));
        $content = Notifications::loadContent($this->lctx($this->layerDir(array())));
        $this->assertSame(array('t-2', 'b-1', 'b-2'), array_column($content['tips'], 'uuid'));
        $this->assertSame(array('mode' => 'screenshot', 'alt' => 'Folder', 'src' => '/tips/folder.webp'), $content['tips'][1]['visual']);
        $this->assertArrayNotHasKey('visual', $content['tips'][2]);
    }

    public function testABrokenPluginChangesNothingAndAPluginCanLeaveOutALayer(): void
    {
        $this->withBuildData();
        $this->addPlugin('broken', array(
            'announcements.after.read' => 'throw new RuntimeException("boom");',
        ));
        $platformDir = $this->layerDir(array(
            'tips.json' => array('tips' => array($this->tip('p-1', 'Every page keeps its history'))),
        ));
        $content = Notifications::loadContent($this->lctx($platformDir));
        $this->assertSame(array('t-1', 't-2', 'p-1'), array_column($content['tips'], 'uuid'));
        $this->addPlugin('no-platform', array(
            'announcements.before.read' => 'return array("layers" => array_values(array_diff($ctx->subject["layers"], array("platform"))));',
        ));
        $content = Notifications::loadContent($this->lctx($platformDir));
        $this->assertSame(array('t-1', 't-2'), array_column($content['tips'], 'uuid'));
    }

    public function testThisBackendsShippedLayerParsesAndEveryTipHasAPicture(): void
    {
        $dir = Notifications::platformDir();
        $this->assertDirectoryExists($dir);
        foreach (glob($dir . '/*.json') as $file) {
            $data = json_decode(file_get_contents($file), true);
            $this->assertIsArray($data, $file);
            foreach (isset($data['tips']) ? $data['tips'] : array() as $e) {
                $this->assertNotEmpty($e['uuid']);
                $this->assertNotEmpty($e['label']);
                $this->assertSame('screenshot', $e['visual']['mode'], $e['uuid'] . ' needs a screenshot');
                $this->assertNotEmpty($e['visual']['file']);
                $this->assertNotEmpty($e['visual']['alt']);
            }
        }
    }

    public function testShippedLayerKeepsThePageRevisionsTip(): void
    {
        // the same file ships in haxcms-nodejs src/coreConfig/entities/notifications
        $data = json_decode(file_get_contents(Notifications::platformDir() . '/tips.json'), true);
        $this->assertSame('4c7d2a9e-8b61-4f0a-9d3e-2f5b6c1a7e84', $data['tips'][0]['uuid']);
    }

    public function tipFor($uuid, $label)
    {
        return $this->tip($uuid, $label);
    }

    // ---- core.jobs: the person's own long-running jobs (haxtheweb/issues#3460) ----
    // Parity: haxcms-nodejs test/unit/notifications.test.cjs "notifications: your jobs".

    public function testAWorkingJobShowsToThePersonWhoStartedItAndToNoOneElse(): void
    {
        include_once __DIR__ . '/../../lib/HAXCMSJobKinds.php';
        // started but not run: it stays working
        HAXCMSJobs::forHAXCMS($GLOBALS['HAXCMS'])->start('site-download', array('siteName' => 'ist256'), 'ada');
        $mine = array_values(array_filter(Notifications::collect(array('user' => 'ada')), function ($i) {
            return $i['source'] === 'core.jobs';
        }));
        $this->assertCount(1, $mine);
        $this->assertSame('job', $mine[0]['kind']);
        $this->assertSame('Downloading a site', $mine[0]['title']);
        $this->assertSame('working', $mine[0]['job']['state']);
        $this->assertFalse($mine[0]['counts'], 'a running job is not a count');
        $this->assertSame('never', $mine[0]['dismiss']);
        $this->assertFalse($mine[0]['toast']);
        $theirs = array_filter(Notifications::collect(array('user' => 'bob')), function ($i) {
            return $i['source'] === 'core.jobs';
        });
        $this->assertCount(0, $theirs);
    }

    public function testAFinishedDownloadIsAReadyItemThatToastsAndLinksToTheZip(): void
    {
        $item = Notifications::normalizeItem('core.jobs', Notifications::jobItem(array(
            'id' => 'job-0123456789abcdef0123',
            'kind' => 'site-download',
            'state' => 'done',
            'result' => array('link' => '/_published/ist256-abc.zip', 'name' => 'ist256.zip'),
        )));
        $this->assertSame('core.jobs/job-0123456789abcdef0123', $item['id']);
        $this->assertSame('ist256.zip is ready', $item['title']);
        // a job that knows the site's title is named by it
        $titled = Notifications::jobItem(array(
            'id' => 'job-0123456789abcdef0123',
            'kind' => 'site-download',
            'state' => 'done',
            'result' => array('link' => '/_published/ist256-abc.zip', 'name' => 'ist256.zip', 'title' => 'IST 256'),
        ));
        $this->assertSame('IST 256 is ready', $titled['title']);
        $this->assertSame('IST 256', $titled['i18n']['params']['name']);
        $this->assertTrue($item['toast']);
        $this->assertSame('forever', $item['dismiss']);
        $this->assertSame('done', $item['fingerprint']);
        $this->assertSame(array('type' => 'link', 'href' => '/_published/ist256-abc.zip'), $item['action']);
        $this->assertSame('jobSiteDownloadReady', $item['i18n']['title']);
        $this->assertSame('jobDownloadIt', $item['i18n']['description']);
        // params is an object so it encodes as {} (Notifications::normalizeI18n)
        $this->assertSame(array('name' => 'ist256.zip'), (array) $item['i18n']['params']);
    }

    public function testAStoppedDownloadSaysWhyCancelledJobsAndUnknownKindsSayNothing(): void
    {
        $failed = Notifications::jobItem(array(
            'id' => 'job-0123456789abcdef0123',
            'kind' => 'site-download',
            'state' => 'failed',
            'error' => 'This site could not be found.',
        ));
        $this->assertSame('error', $failed['severity']);
        $this->assertSame('This site could not be found.', $failed['description']);
        $this->assertTrue($failed['toast']);
        $this->assertNull(Notifications::jobItem(array('id' => 'job-1', 'kind' => 'site-download', 'state' => 'cancelled')));
        $this->assertNull(Notifications::jobItem(array('id' => 'job-1', 'kind' => 'something-else', 'state' => 'done')));
    }

    public function testAStepShowsWhatTheJobIsDoingWithItsProgress(): void
    {
        $item = Notifications::normalizeItem('core.jobs', Notifications::jobItem(array(
            'id' => 'job-0123456789abcdef0123',
            'kind' => 'site-download',
            'state' => 'working',
            'step' => 'zip',
            'progress' => array('done' => 1, 'total' => 4),
        )));
        $this->assertSame('Zipping the site', $item['description']);
        $this->assertSame(array('state' => 'working', 'step' => 'Zipping the site', 'progress' => 0.25), $item['job']);
    }
}

class NotificationsHaxcmsStub
{
    public $sitesDirectory = '_sites';
    public $configDirectory = '';
    public $basePath = '/';

    public function getHAXCMSVersion()
    {
        return "26.12.0\n";
    }

    public function getActiveUserName()
    {
        return 'admin';
    }
}
