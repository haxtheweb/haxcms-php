<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/plugins/PluginSystem.php';

/**
 * The plugin platform's first landing, browser first (haxtheweb/issues#3172;
 * haxtheweb/haxcms-plugins spec/10): lib/plugins/PluginSystem.php and
 * GET v1/plugins (lib/systemRoutes/v1/plugins.php). Mirrors haxcms-nodejs
 * test/unit/plugin-system.test.cjs.
 */
class PluginSystemTest extends TestCase
{
    const UUID = '2ce035c0-be67-49e5-8718-eb581dcf031d';

    private $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/haxcms-plugins-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/_config/plugins', 0777, true);
        $this->registry(array());
    }

    protected function tearDown(): void
    {
        putenv('HAXCMS_TARGET');
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->root);
        PluginSystem::configure(array('root' => HAXCMS_ROOT));
        PluginSystem::rescan();
    }

    private function registry($registry)
    {
        file_put_contents(
            $this->root . '/_config/plugins/plugins.yaml',
            \Symfony\Component\Yaml\Yaml::dump(array_merge(array('version' => 1), $registry))
        );
        PluginSystem::configure(array('root' => $this->root, 'version' => '26.12.0', 'pinned' => true));
    }

    /** a unique id: PHP can't define a plugin class twice in one process */
    private function id($name)
    {
        return $name . '-' . bin2hex(random_bytes(4));
    }

    /**
     * A plugin folder in system contrib. $methods maps a hook to the body of
     * its PHP method; $files are written relative to the folder.
     */
    private function plugin($id, $manifest = array(), $methods = array(), $files = array())
    {
        $dir = $this->root . '/_plugins/' . $id;
        mkdir($dir . '/src/php', 0777, true);
        file_put_contents($dir . '/plugin.yaml', \Symfony\Component\Yaml\Yaml::dump(array_merge(array(
            'specVersion' => '0.1.0',
            'id' => $id,
            'uuid' => self::UUID,
            'title' => 'Plugin ' . $id,
            'description' => 'A test plugin',
            'version' => '0.0.1',
            'runtimes' => array('php'),
            'entry' => array('php' => 'src/php/Plugin.php'),
        ), $manifest), 4));
        $body = '';
        foreach ($methods as $hook => $code) {
            $body .= '  public function ' . PluginSystem::methodName($hook) . '($ctx) { ' . $code . " }\n";
        }
        file_put_contents($dir . '/src/php/Plugin.php', "<?php\nclass " . PluginSystem::className($id) . " {\n" . $body . "}\n");
        foreach ($files as $rel => $text) {
            if (!is_dir(dirname($dir . '/' . $rel))) {
                mkdir(dirname($dir . '/' . $rel), 0777, true);
            }
            file_put_contents($dir . '/' . $rel, $text);
        }
        PluginSystem::rescan();
        return $dir;
    }

    private function statuses()
    {
        $out = array();
        foreach (PluginSystem::registry() as $p) {
            $out[$p['id']] = array($p['status'], $p['reason']);
        }
        return $out;
    }

    public function testNoPluginsNothingFoundAndHooksHandTheSubjectBack(): void
    {
        $this->assertSame(array(), PluginSystem::registry());
        $subject = array('items' => array(array('id' => 'a')));
        $this->assertSame($subject, PluginSystem::fire('notifications.after.read', $subject));
    }

    public function testInstalledButNotEnabledIsAvailableAndNoneOfItsCodeLoads(): void
    {
        $id = $this->id('idle');
        $this->plugin($id, array('hooks' => array(array('name' => 'notifications.after.read'))), array(
            'notifications.after.read' => 'throw new RuntimeException("should not run");',
        ));
        $this->assertSame(array($id => array('available', '')), $this->statuses());
        $subject = array('items' => array());
        $this->assertSame($subject, PluginSystem::fire('notifications.after.read', $subject));
        $this->assertFalse(class_exists(PluginSystem::className($id), false));
    }

    public function testManifestsThatFailTheirChecksAreRefusedWithTheReason(): void
    {
        $this->registry(array(
            'enabled' => array('odd-key', 'wrong-id', 'node-only', 'newer-spec', 'blocked-one'),
            'blocked' => array('blocked-one'),
        ));
        $this->plugin('odd-key', array('colour' => 'blue'));
        $this->plugin('wrong-id', array('id' => 'other'));
        $this->plugin('node-only', array('runtimes' => array('nodejs'), 'entry' => array('nodejs' => 'src/nodejs/index.js')));
        $this->plugin('newer-spec', array('specVersion' => '0.9.0'));
        $this->plugin('blocked-one');
        $s = $this->statuses();
        $this->assertSame('refused', $s['odd-key'][0]);
        $this->assertStringContainsString('unknown key colour', $s['odd-key'][1]);
        $this->assertStringContainsString('does not match its folder', $s['wrong-id'][1]);
        $this->assertStringContainsString('no php implementation', $s['node-only'][1]);
        $this->assertStringContainsString('needs plugin spec 0.9.0', $s['newer-spec'][1]);
        $this->assertStringContainsString('blocked', $s['blocked-one'][1]);
    }

    public function testTargetsRuleABackendOutAndKeysThisLandingDoesNotLoadKeepAPluginInactive(): void
    {
        $this->registry(array('locked' => array('browser-only', 'routes')));
        $this->plugin('browser-only', array('targets' => array('browser')));
        $this->plugin('routes', array('openapi' => 'config/openapi.yaml'));
        $s = $this->statuses();
        $this->assertSame('inactive', $s['browser-only'][0]);
        $this->assertStringContainsString('runs on browser only; this backend is server', $s['browser-only'][1]);
        $this->assertSame('inactive', $s['routes'][0]);
        $this->assertStringContainsString('openapi is not loaded by this backend yet', $s['routes'][1]);
        putenv('HAXCMS_TARGET=browser');
        PluginSystem::rescan();
        $s = $this->statuses();
        $this->assertSame('active', $s['browser-only'][0]);
    }

    public function testAHookThisBackendDoesNotFireIsReportedAsLimited(): void
    {
        $this->registry(array('enabled' => array('saver')));
        $this->plugin('saver', array('hooks' => array(
            array('name' => 'page.after.save'),
            array('name' => 'notifications.after.read'),
        )));
        $entry = PluginSystem::registry()[0];
        $this->assertSame('active', $entry['status']);
        $this->assertSame(array('hook page.after.save is not fired by this backend yet'), $entry['limited']);
    }

    public function testSubscribersRunByPriorityThenCascadeEachSeeingTheLastResult(): void
    {
        $ids = array($this->id('a'), $this->id('b'), $this->id('c'));
        sort($ids);
        $this->registry(array('enabled' => $ids));
        foreach (array($ids[0] => 0, $ids[1] => 10, $ids[2] => 0) as $id => $priority) {
            $this->plugin($id, array('hooks' => array(array('name' => 'announcements.before.read', 'priority' => $priority))), array(
                'announcements.before.read' => '$l = $ctx->subject["layers"]; $l[] = "' . $id . '"; return array("layers" => $l);',
            ));
        }
        $out = PluginSystem::fire('announcements.before.read', array('layers' => array()));
        $this->assertSame(array($ids[1], $ids[0], $ids[2]), $out['layers']);
    }

    public function testCoreChecksWhatAHookReturnsAndAThrowLeavesTheSubjectAsItWas(): void
    {
        $thrower = $this->id('thrower');
        $adder = $this->id('adder');
        $this->registry(array('enabled' => array($thrower, $adder)));
        $this->plugin($thrower, array('hooks' => array(array('name' => 'notifications.after.read'))), array(
            'notifications.after.read' => 'throw new RuntimeException("boom");',
        ));
        $this->plugin($adder, array('hooks' => array(array('name' => 'notifications.after.read'))), array(
            'notifications.after.read' => '$i = $ctx->subject["items"]; $i[] = array("id" => "x"); return array("items" => $i);',
        ));
        $calls = array();
        $out = PluginSystem::fire('notifications.after.read', array('items' => array()), array(
            'check' => function ($next, $pluginId, $previous) use (&$calls) {
                $calls[] = $pluginId;
                return count($next['items']) > 5 ? $previous : $next;
            },
        ));
        $this->assertSame(array(array('id' => 'x')), $out['items']);
        // only the hook that answered reached the check
        $this->assertSame(array($adder), $calls);
    }

    public function testAnEntryGetsSettingsPackageReadAndHaxcms(): void
    {
        $id = $this->id('real');
        $this->registry(array('locked' => array($id)));
        $this->plugin($id, array('settings' => 'config/settings.schema.json', 'hooks' => array(array('name' => 'announcements.after.read'))), array(
            'announcements.after.read' => '$extra = json_decode($ctx->package->read("data/tips.json"), true);
                $c = $ctx->subject;
                $c["tips"] = array_merge($c["tips"], $extra["tips"]);
                $c["seen"] = array("greeting" => $ctx->settings["greeting"], "folder" => $ctx->settings["folder"], "haxcms" => $ctx->haxcms, "plugin" => $ctx->plugin["id"]);
                return $c;',
        ), array(
            'data/tips.json' => json_encode(array('tips' => array(array('uuid' => 'b-1')))),
            'config/settings.schema.json' => json_encode(array('configure' => array())),
            'config/settings.defaults.json' => json_encode(array('greeting' => 'hello', 'folder' => false)),
        ));
        mkdir($this->root . '/_config/plugins/config', 0777, true);
        file_put_contents($this->root . '/_config/plugins/config/' . $id . '.json', json_encode(array('folder' => true)));
        PluginSystem::rescan();
        $out = PluginSystem::fire('announcements.after.read', array('types' => array(), 'releases' => array(), 'tips' => array()));
        $this->assertSame(array(array('uuid' => 'b-1')), $out['tips']);
        $this->assertSame(array(
            'greeting' => 'hello',
            'folder' => true,
            'haxcms' => array('version' => '26.12.0', 'runtime' => 'php', 'target' => 'server'),
            'plugin' => $id,
        ), $out['seen']);
    }

    public function testPackageReadStaysInsideData(): void
    {
        $id = $this->id('nosy');
        $this->registry(array('enabled' => array($id)));
        $this->plugin($id, array('hooks' => array(array('name' => 'notifications.before.read'))), array(
            'notifications.before.read' => 'try { $ctx->package->read("plugin.yaml"); } catch (Throwable $e) { return array("sources" => array($e->getMessage())); }',
        ), array('data/ok.json' => '{}'));
        $out = PluginSystem::fire('notifications.before.read', array('sources' => array('core.tips')));
        $this->assertSame(array("package.read is limited to the plugin's data/ folder"), $out['sources']);
    }

    public function testAnEntryThatWillNotLoadTurnsThePluginOffAsFailed(): void
    {
        $id = $this->id('broken');
        $this->registry(array('enabled' => array($id)));
        $dir = $this->plugin($id, array('hooks' => array(array('name' => 'notifications.after.read'))));
        // the entry defines some other class
        file_put_contents($dir . '/src/php/Plugin.php', "<?php\nclass NotThe" . str_replace('-', '', $id) . "Plugin {}\n");
        $subject = array('items' => array());
        $this->assertSame($subject, PluginSystem::fire('notifications.after.read', $subject));
        $entry = PluginSystem::registry()[0];
        $this->assertSame('failed', $entry['status']);
        $this->assertStringContainsString('entry did not load', $entry['reason']);
    }

    public function testOnlyTheHooksThisLandingFiresCanBeFired(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PluginSystem::fire('page.after.save', array());
    }

    public function testGetPluginsAnswersTheRegistryWithTheTargetAndSpecVersion(): void
    {
        $this->registry(array('enabled' => array('one')));
        $this->plugin('one', array('targets' => array('server', 'browser')));
        $this->assertSame('server', PluginSystem::target());
        $this->assertSame('0.1.0', PluginSystem::specVersion());
        $this->assertSame(array(array(
            'id' => 'one',
            'title' => 'Plugin one',
            'description' => 'A test plugin',
            'version' => '0.0.1',
            'tier' => 'system-contrib',
            'kind' => 'plugin',
            'status' => 'active',
            'reason' => '',
            'enabled' => true,
            'required' => false,
            'unmet' => array(),
            'limited' => array(),
            'targets' => array('server', 'browser'),
        )), PluginSystem::registry());
    }
}
