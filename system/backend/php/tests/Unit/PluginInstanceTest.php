<?php
use PHPUnit\Framework\TestCase;

/**
 * Plugins on HAXiam (haxtheweb/issues#3561): the instance decides in its own
 * config which plugins site owners are offered, and sets keys for everyone.
 *  - a plugin that needs a key is hidden, and refused, until the key is there
 *  - one key serves every person's sites, and wins over one of their own
 *  - the key is never shown, never saved into a person's config or site
 *  - taking the key away stops and hides the plugin; its record stays
 *  - everywhere else nothing changes
 */
class PluginInstanceTest extends TestCase
{
    const KEY = 'INSTANCE-KEY-1234';
    private $before;
    private $roots = array();
    private static $ids = 0;

    protected function setUp(): void
    {
        if (!is_dir(HAXCMSPluginEngine::defaultSpecDir() . '/optional-plugins/youtube')) {
            $this->markTestSkipped('the spec copy carries no optional plugins');
        }
        putenv('HAXCMS_PLUGIN_DIRS');
        putenv('HAXCMS_PLUGINS');
        $this->before = $GLOBALS['HAXCMS'] ?? null;
        $this->deployment(true);
    }

    protected function tearDown(): void
    {
        $GLOBALS['HAXCMS'] = $this->before;
        HAXCMSPluginSystem::configure(array());
        HAXCMSPluginSystem::reset();
        foreach ($this->roots as $root) {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }

    private function deployment($iam, $overrides = null, $profile = null)
    {
        $GLOBALS['HAXCMS'] = new class {
            public $config;
            public $profile;
            public function getDeploymentProfile()
            {
                return $this->profile;
            }
        };
        $GLOBALS['HAXCMS']->profile = $profile !== null ? $profile : ($iam ? 'haxiam-managed' : 'self-hosted-multi-site');
        $GLOBALS['HAXCMS']->config = new stdClass();
        $GLOBALS['HAXCMS']->config->deploymentProfile = $GLOBALS['HAXCMS']->profile;
        if ($iam) {
            $GLOBALS['HAXCMS']->config->iam = true;
        }
        if ($overrides !== null) {
            $GLOBALS['HAXCMS']->config->pluginOverrides = $overrides;
        }
        HAXCMSPluginSystem::reset();
    }

    private function key($plugins = array('youtube', 'glossary'), $key = self::KEY)
    {
        return (object) array('sitePlugins' => $plugins, 'settings' => array('youtube' => array('apiKey' => $key)));
    }

    /** A person's space with one site. */
    private function person($n)
    {
        $root = HAXCMSPluginEngine::tempDir('haxcms-instance-');
        $this->roots[] = $root;
        $dir = "$root/_sites/site$n";
        mkdir("$dir/pages/home", 0775, true);
        file_put_contents("$dir/pages/home/index.html", '<p>Home.</p>');
        file_put_contents("$dir/site.json", json_encode(array(
            'id' => sprintf('9c4e4c5d-6f70-4a81-9cad-%012d', ++self::$ids), 'title' => 'Site', 'author' => '', 'description' => '', 'license' => 'by-sa',
            'metadata' => array('site' => array('name' => "site$n", 'settings' => new stdClass()), 'theme' => array('element' => 'clean-one')),
            'items' => array(array('id' => 'home', 'indent' => 0, 'location' => 'pages/home/index.html', 'order' => 0, 'parent' => null, 'title' => 'Home', 'slug' => 'home', 'description' => '', 'metadata' => new stdClass())),
        )));
        $manifest = new JSONOutlineSchema();
        $manifest->load("$dir/site.json");
        $site = new stdClass();
        $site->directory = "$root/_sites";
        $site->manifest = $manifest;
        return array($site, array('root' => $root, 'user' => HAXCMSPluginSystem::userRecord("person$n")));
    }

    private function entry($person, $id)
    {
        foreach (HAXCMSPluginSystem::registry($person[0], $person[1]) as $e) {
            if ($e['id'] === $id) {
                return $e;
            }
        }
        return null;
    }

    private function offered($person)
    {
        $out = array();
        foreach (HAXCMSPluginSystem::registry($person[0], $person[1]) as $e) {
            if ($e['offered']) {
                $out[] = $e['id'];
            }
        }
        sort($out);
        return $out;
    }

    private function assertNowhereIn($person, $text)
    {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($person[1]['root'], FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $this->assertStringNotContainsString($text, (string) file_get_contents($file->getPathname()), $file->getPathname());
        }
    }

    public function testUntilTheInstanceSaysOtherwiseSitesAreOfferedLittle(): void
    {
        $this->assertSame(array('log', 'nasa'), $this->offered($this->person(1)));
        $person = $this->person(2);
        $this->assertSame(409, HAXCMSPluginSystem::enable($person[0], 'webhooks', $person[1])['status']);
    }

    public function testAPluginThatNeedsAKeyIsHiddenAndRefusedUntilTheKeyIsThere(): void
    {
        foreach (array(array('youtube', 'glossary'), array('webhooks' => false)) as $list) {
            foreach (array(array(), array('youtube' => array('apiKey' => ''))) as $settings) {
                $this->deployment(true, array('sitePlugins' => $list, 'settings' => $settings));
                $person = $this->person(1);
                $this->assertNull($this->entry($person, 'youtube'));
                $refused = HAXCMSPluginSystem::enable($person[0], 'youtube', $person[1]);
                $this->assertSame(array(409, 'not offered to sites by this deployment'), array($refused['status'], $refused['body']['error']));
                // needs no key
                $this->assertTrue($this->entry($person, 'glossary')['offered']);
                $this->assertSame(200, HAXCMSPluginSystem::enable($person[0], 'glossary', $person[1])['status']);
            }
        }
    }

    public function testOneKeyServesEveryPersonAndIsNeverWrittenOrShown(): void
    {
        $this->deployment(true, $this->key());
        foreach (array($this->person(1), $this->person(2)) as $person) {
            $this->assertTrue($this->entry($person, 'youtube')['offered']);
            $this->assertSame(200, HAXCMSPluginSystem::enable($person[0], 'youtube', $person[1])['status']);
            HAXCMSPluginSystem::reset();
            $this->assertSame('active', $this->entry($person, 'youtube')['status']);
            $host = HAXCMSPluginSystem::host($person[0], $person[1]);
            $this->assertSame(self::KEY, $host->effectiveSettings($host->get('youtube'))['apiKey']);
            $seen = json_encode(array(HAXCMSPluginSystem::settings($person[0], 'youtube', $person[1]), HAXCMSPluginSystem::registry($person[0], $person[1]), HAXCMSPluginSystem::settings(null, 'youtube', $person[1])));
            $this->assertStringNotContainsString(self::KEY, $seen);
            $this->assertSame(200, HAXCMSPluginSystem::disable($person[0], 'youtube', $person[1])['status']);
            $this->assertNowhereIn($person, self::KEY);
        }
    }

    public function testAKeyOfAPersonsOwnIsNotUsedAndCannotReplaceTheInstances(): void
    {
        $person = $this->person(1);
        $config = $person[1]['root'] . '/_config';
        mkdir("$config/plugins/secrets", 0775, true);
        file_put_contents("$config/plugins/secrets/youtube.json", '{"apiKey":"PERSONAL-KEY"}');
        // alone it does not count
        $this->deployment(true, array('sitePlugins' => array('youtube')));
        $this->assertNull($this->entry($person, 'youtube'));
        $this->deployment(true, $this->key());
        HAXCMSPluginSystem::enable($person[0], 'youtube', $person[1]);
        $host = HAXCMSPluginSystem::host($person[0], $person[1]);
        $this->assertSame(self::KEY, $host->effectiveSettings($host->get('youtube'))['apiKey']);
        $this->assertSame(409, HAXCMSPluginSystem::saveSettings($person[0], 'youtube', array('apiKey' => 'MINE'), $person[1])['status']);
        HAXCMSPluginSystem::saveSettings(null, 'youtube', array('apiKey' => 'MINE'), $person[1]);
        HAXCMSPluginSystem::reset();
        $host = HAXCMSPluginSystem::host($person[0], $person[1]);
        $this->assertSame(self::KEY, $host->effectiveSettings($host->get('youtube'))['apiKey']);
        $this->assertNowhereIn($person, self::KEY);
    }

    public function testWithoutItsKeyAPluginStopsAndHidesAndComesBackWithIt(): void
    {
        $this->deployment(true, $this->key());
        $person = $this->person(1);
        HAXCMSPluginSystem::enable($person[0], 'youtube', $person[1]);
        $this->deployment(true, array('sitePlugins' => array('youtube', 'glossary')));
        $this->assertNull($this->entry($person, 'youtube'));
        $this->assertSame('inactive', HAXCMSPluginSystem::host($person[0], $person[1])->get('youtube')->status);
        $this->deployment(true, $this->key());
        $this->assertSame('active', $this->entry($person, 'youtube')['status']);
    }

    public function testTheInstancesListLimitsEveryPerson(): void
    {
        $this->deployment(true, array('sitePlugins' => array('glossary', '../x', 5)));
        foreach (array($this->person(1), $this->person(2)) as $person) {
            mkdir($person[1]['root'] . '/_config/settings', 0775, true);
            file_put_contents($person[1]['root'] . '/_config/settings/sitePlugins.json', '{"sitePlugins":["webhooks"]}');
            $this->assertSame(array('glossary'), $this->offered($person));
        }
        $this->deployment(true, array('sitePlugins' => array()));
        $this->assertSame(array(), $this->offered($this->person(3)));
    }

    /** A setting saved by a site stays the site's; one the instance made leaves its form and is not saved with it. */
    public function testASiteStillSavesItsOwnSettings(): void
    {
        $this->deployment(true, array('sitePlugins' => array('google-analytics', 'pagespeed'), 'settings' => array('pagespeed' => array('apiKey' => self::KEY))));
        $person = $this->person(1);
        HAXCMSPluginSystem::enable($person[0], 'google-analytics', $person[1]);
        $saved = HAXCMSPluginSystem::saveSettings($person[0], 'google-analytics', array('measurementId' => 'G-ABCDEF1234'), $person[1]);
        $this->assertSame(200, $saved['status']);
        $this->assertSame('G-ABCDEF1234', ((array) $saved['body']['values'])['measurementId']);

        $this->assertSame(200, HAXCMSPluginSystem::enable($person[0], 'pagespeed', $person[1])['status']);
        $view = HAXCMSPluginSystem::settings($person[0], 'pagespeed', $person[1])['body'];
        $this->assertNotContains('apiKey', array_column($view['fields'], 'property'));
        $this->assertArrayNotHasKey('apiKey', (array) $view['values']);
        $this->assertSame(200, HAXCMSPluginSystem::saveSettings($person[0], 'pagespeed', array('apiKey' => 'MINE'), $person[1])['status']);
        HAXCMSPluginSystem::reset();
        $host = HAXCMSPluginSystem::host($person[0], $person[1]);
        $this->assertSame(self::KEY, $host->effectiveSettings($host->get('pagespeed'))['apiKey']);
        $this->assertNowhereIn($person, self::KEY);
        $this->assertNowhereIn($person, 'MINE');
    }

    /** config.json is one file for everyone on HAXiam: one person's enable must not take the key out of it. */
    public function testAKeyInTheSharedConfigStaysThere(): void
    {
        $person = $this->person(1);
        mkdir($person[1]['root'] . '/_config', 0775, true);
        $shared = json_encode(array('appStore' => array('apiKeys' => array('youtube' => 'SHARED-KEY'))));
        file_put_contents($person[1]['root'] . '/_config/config.json', $shared);
        $this->deployment(true, array('sitePlugins' => array('youtube')));
        $this->assertNull($this->entry($person, 'youtube'));
        $this->deployment(true, $this->key());
        $this->assertSame(200, HAXCMSPluginSystem::enable($person[0], 'youtube', $person[1])['status']);
        $this->assertSame($shared, file_get_contents($person[1]['root'] . '/_config/config.json'));
    }

    public function testCoreLeavesASourceToItsPluginOnceTheInstanceSetsItUp(): void
    {
        $this->assertContains('youtube', HAXCMSMediaSourcePlugins::moveSavedKeys($GLOBALS['HAXCMS']));
        $this->deployment(true, $this->key(array('glossary')));
        $this->assertContains('youtube', HAXCMSMediaSourcePlugins::moveSavedKeys($GLOBALS['HAXCMS']));
        $this->deployment(true, $this->key());
        $core = HAXCMSMediaSourcePlugins::moveSavedKeys($GLOBALS['HAXCMS']);
        $this->assertNotContains('youtube', $core);
        $this->assertContains('vimeo', $core);
    }

    public function testNothingChangesAnywhereElse(): void
    {
        foreach (array('self-hosted-multi-site', 'single-site') as $profile) {
            $seen = array();
            foreach (array(null, $this->key(array('glossary'))) as $overrides) {
                $this->deployment(false, $overrides, $profile);
                $person = $this->person(1);
                $youtube = $this->entry($person, 'youtube');
                $this->assertTrue($youtube['offered'], $profile);
                $this->assertSame(200, HAXCMSPluginSystem::enable($person[0], 'youtube', $person[1])['status']);
                $this->assertSame('inactive', $this->entry($person, 'youtube')['status']);
                $this->assertContains('apiKey', array_column(HAXCMSPluginSystem::settings(null, 'youtube', $person[1])['body']['fields'], 'property'));
                $seen[] = $this->offered($person);
            }
            $this->assertSame($seen[0], $seen[1], $profile);
        }
    }
}
