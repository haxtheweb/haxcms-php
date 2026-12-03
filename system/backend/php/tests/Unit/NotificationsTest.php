<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/PageCheckStatus.php';
require_once dirname(__DIR__, 2) . '/lib/Notifications.php';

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
        Notifications::unregisterSource('log');
        Notifications::unregisterSource('broken');
        Notifications::unregisterSource('fine');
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

    public function testAPluginAddsItemsAndCoreIdsAreReserved(): void
    {
        Notifications::registerSource('log', function () {
            return array(array(
                'id' => 'errors',
                'severity' => 'warning',
                'title' => '100 errors in the last 24 hours',
                'action' => array('type' => 'link', 'href' => '/x/admin/log'),
            ));
        });
        $ids = array_column(Notifications::collect($this->ctx()), 'id');
        $this->assertContains('log/errors', $ids);
        $this->expectException(InvalidArgumentException::class);
        Notifications::registerSource('core.page-check', function () {
            return array();
        });
    }

    public function testABrokenSourceCostsOnlyItsOwnItems(): void
    {
        Notifications::registerSource('broken', function () {
            throw new RuntimeException('boom');
        });
        Notifications::registerSource('fine', function () {
            return array(array('id' => 'ok', 'title' => 'Still here'));
        });
        $ids = array_column(Notifications::collect($this->ctx()), 'id');
        $this->assertContains('fine/ok', $ids);
        foreach ($ids as $id) {
            $this->assertStringStartsNotWith('broken/', $id);
        }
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
        $this->assertCount(2, $tips['data']['items']);
        $this->assertContains($tips['data']['today'], array('t-1', 't-2'));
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
