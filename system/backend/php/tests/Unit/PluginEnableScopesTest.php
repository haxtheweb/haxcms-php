<?php
use PHPUnit\Framework\TestCase;

/**
 * Where a plugin can be turned on (enableScopes) and which plugins a shared deployment offers its site owners (the
 * sitePlugins enabled list), haxcms-plugins spec/03. Mirrors haxcms-nodejs test/unit/plugin-enable-scopes.test.cjs.
 */
class PluginEnableScopesTest extends TestCase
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
            self::$root = HAXCMSPluginEngine::tempDir('haxcms-enable-scopes-');
        }
        $root = self::$root;
        self::$sites++;
        $name = 'scopes' . self::$sites;
        $dir = "$root/_sites/$name";
        mkdir("$dir/pages/item-home", 0775, true);
        file_put_contents("$dir/pages/item-home/index.html", '<p>Home.</p>');
        file_put_contents("$dir/site.json", json_encode([
            'id' => sprintf('8b3e4c5d-6f70-4a81-9cad-%012d', self::$sites), 'title' => 'Scopes', 'author' => '', 'description' => '',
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

    private function writeSitePlugins($root, $value)
    {
        $file = "$root/_config/settings/sitePlugins.json";
        if ($value === null) {
            @unlink($file);
        } else {
            @mkdir(dirname($file), 0775, true);
            file_put_contents($file, is_string($value) ? $value : json_encode(['sitePlugins' => $value]));
        }
        // engines are cached; an administrator rescans after editing the file
        HAXCMSPluginSystem::reset();
    }

    private function entry(array $list, $id)
    {
        foreach ($list as $e) {
            if ($e['id'] === $id) {
                return $e;
            }
        }
        return null;
    }

    public function testASystemOnlyImporterCannotBeTurnedOnForASite(): void
    {
        $s = $this->site();
        $this->writeSitePlugins($s['o']['root'], null);
        $r = HAXCMSPluginSystem::enable($s['site'], 'importer-elmsln', $s['o']);
        $this->assertSame(409, $r['status']);
        $this->assertSame('this plugin is not turned on in this scope', $r['body']['error']);
        $e = $this->entry(HAXCMSPluginSystem::registry($s['site'], $s['o']), 'importer-elmsln');
        $this->assertSame(['system'], $e['enableScopes']);
        $this->assertFalse($e['offered']);
        $sys = HAXCMSPluginSystem::enable(null, 'importer-elmsln', $s['o']);
        $this->assertSame(200, $sys['status']);
        HAXCMSPluginSystem::disable(null, 'importer-elmsln', $s['o']);
    }

    public function testASiteOnlyPluginCannotBeTurnedOnForTheSystem(): void
    {
        $s = $this->site();
        $this->writeSitePlugins($s['o']['root'], null);
        $sys = HAXCMSPluginSystem::enable(null, 'glossary', $s['o']);
        $this->assertSame(409, $sys['status']);
        $this->assertSame('this plugin is not turned on in this scope', $sys['body']['error']);
        $r = HAXCMSPluginSystem::enable($s['site'], 'glossary', $s['o']);
        $this->assertSame(200, $r['status']);
        $list = HAXCMSPluginSystem::registry($s['site'], $s['o']);
        $this->assertSame(['site'], $this->entry($list, 'glossary')['enableScopes']);
        $this->assertTrue($this->entry($list, 'glossary')['offered']);
        $this->assertSame(['site', 'system'], $this->entry($list, 'youtube')['enableScopes']);
    }

    public function testRemixButtonIsNeverTurnedOnByAPlainSystemEnable(): void
    {
        $s = $this->site();
        $this->writeSitePlugins($s['o']['root'], null);
        $plain = HAXCMSPluginSystem::enable(null, 'remix-button', $s['o']);
        $this->assertSame(409, $plain['status']);
        $this->assertSame('this plugin is not turned on in this scope', $plain['body']['error']);
    }

    public function testTheSitePluginsAllowListDecidesWhatSiteOwnersAreOffered(): void
    {
        $s = $this->site();
        $this->writeSitePlugins($s['o']['root'], ['glossary']);
        $list = HAXCMSPluginSystem::registry($s['site'], $s['o']);
        $this->assertTrue($this->entry($list, 'glossary')['offered']);
        $this->assertFalse($this->entry($list, 'youtube')['offered']);
        $refused = HAXCMSPluginSystem::enable($s['site'], 'youtube', $s['o']);
        $this->assertSame(409, $refused['status']);
        $this->assertSame('not offered to sites by this deployment', $refused['body']['error']);
        $this->assertSame(200, HAXCMSPluginSystem::enable($s['site'], 'glossary', $s['o'])['status']);
        // the system screen says the same, and the administrator can still turn it on for everyone
        $this->assertFalse($this->entry(HAXCMSPluginSystem::registry(null, $s['o']), 'youtube')['offered']);
        $this->assertSame(200, HAXCMSPluginSystem::enable(null, 'youtube', $s['o'])['status']);
        HAXCMSPluginSystem::disable(null, 'youtube', $s['o']);
        $this->writeSitePlugins($s['o']['root'], null);
    }

    public function testASitePluginsMapTurnsOffOnlyWhatItNamesAndAMalformedFileOffersEverything(): void
    {
        $s = $this->site();
        $this->writeSitePlugins($s['o']['root'], ['giphy' => false]);
        $list = HAXCMSPluginSystem::registry($s['site'], $s['o']);
        $this->assertFalse($this->entry($list, 'giphy')['offered']);
        $this->assertTrue($this->entry($list, 'youtube')['offered']);
        // an empty map is told apart from an empty allow list: it offers everything
        $this->writeSitePlugins($s['o']['root'], '{"sitePlugins": {}}');
        $this->assertTrue($this->entry(HAXCMSPluginSystem::registry($s['site'], $s['o']), 'giphy')['offered']);
        $this->writeSitePlugins($s['o']['root'], '{ not json');
        $this->assertTrue($this->entry(HAXCMSPluginSystem::registry($s['site'], $s['o']), 'giphy')['offered']);
        $this->writeSitePlugins($s['o']['root'], null);
    }

    public function testAListSaysWhichSettingsItsScopeSaves(): void
    {
        $s = $this->site();
        $this->writeSitePlugins($s['o']['root'], null);
        HAXCMSPluginSystem::enable(null, 'log', $s['o']);
        HAXCMSPluginSystem::enable($s['site'], 'feeds', $s['o']);
        $list = HAXCMSPluginSystem::registry($s['site'], $s['o']);
        $sys = HAXCMSPluginSystem::registry(null, $s['o']);
        // log keeps its settings for the system, feeds for each site
        $this->assertTrue($this->entry($list, 'log')['settingsForm']);
        $this->assertFalse($this->entry($list, 'log')['settingsEditable']);
        $this->assertTrue($this->entry($sys, 'log')['settingsEditable']);
        $this->assertTrue($this->entry($list, 'feeds')['settingsEditable']);
        $this->assertFalse($this->entry($sys, 'feeds')['settingsEditable']);
        // no settings form, nothing to save
        $this->assertFalse($this->entry($list, 'glossary')['settingsEditable']);
        $this->assertSame(409, HAXCMSPluginSystem::saveSettings($s['site'], 'log', [], $s['o'])['status']);
        $this->assertSame(200, HAXCMSPluginSystem::saveSettings($s['site'], 'feeds', [], $s['o'])['status']);
        $this->assertSame(200, HAXCMSPluginSystem::saveSettings(null, 'log', [], $s['o'])['status']);
        HAXCMSPluginSystem::disable(null, 'log', $s['o']);
    }

    public function testSavingTheFeedsSettingsRewritesTheFeeds(): void
    {
        // haxtheweb/issues#3559 S9
        $s = $this->site();
        $manifest = $s['site']->manifest;
        $second = clone $manifest->items[0];
        $second->id = 'item-second';
        $second->slug = 'second';
        $second->title = 'Second';
        $second->order = 1;
        $manifest->items[] = $second;
        // a feed is only written for a site with an address
        $manifest->metadata->site->domain = 'https://example.org/feeds/';
        $manifest->save();
        $this->assertSame(200, HAXCMSPluginSystem::enable($s['site'], 'feeds', $s['o'])['status']);
        $rss = $s['o']['root'] . '/_sites/' . $manifest->metadata->site->name . '/rss.xml';
        $this->assertSame(200, HAXCMSPluginSystem::saveSettings($s['site'], 'feeds', ['limit' => 2], $s['o'])['status']);
        $this->assertSame(2, substr_count(file_get_contents($rss), '<item>'));
        $this->assertSame(200, HAXCMSPluginSystem::saveSettings($s['site'], 'feeds', ['limit' => 1], $s['o'])['status']);
        $this->assertSame(1, substr_count(file_get_contents($rss), '<item>'));
        // a page saved later, in another request
        HAXCMSPluginSystem::reset();
        HAXCMSPluginSystem::rebuild($s['site'], 'save', $s['o']);
        $this->assertSame(1, substr_count(file_get_contents($rss), '<item>'));
    }

    public function testASingleSiteDeploymentIgnoresTheList(): void
    {
        $GLOBALS['HAXCMS'] = new class {
            public function getDeploymentProfile()
            {
                return 'single-site';
            }
        };
        $this->assertNull(HAXCMSPluginSystem::readSitePlugins(HAXCMSPluginEngine::tempDir('haxcms-scopes-single-')));
        $this->assertSame(['site', 'system'], HAXCMSPluginEngine::enableScopesOf([]));
        $this->assertTrue(HAXCMSPluginEngine::offeredBySitePlugins(null, 'giphy'));
        $this->assertFalse(HAXCMSPluginEngine::offeredBySitePlugins([], 'giphy'));
    }

    public function testASiteThatIsTheWholeHaxcmsSetsASystemApiKey(): void
    {
        $s = $this->site();
        $root = $s['o']['root'];
        $this->writeSitePlugins($root, null);
        $had = $GLOBALS['HAXCMS'] ?? null;
        $as = function ($config) {
            HAXCMSPluginSystem::reset();
            $GLOBALS['HAXCMS'] = new class ((object) $config) {
                public $config;
                public function __construct($config)
                {
                    $this->config = $config;
                }
                public function getDeploymentProfile()
                {
                    return $this->config->deploymentProfile ?? 'single-site';
                }
            };
        };
        $editable = function () use ($s) {
            return $this->entry(HAXCMSPluginSystem::registry($s['site'], $s['o']), 'flickr')['settingsEditable'];
        };
        $save = function ($key) use ($s) {
            return HAXCMSPluginSystem::saveSettings($s['site'], 'flickr', ['apiKey' => $key], $s['o']);
        };
        try {
            $as(['deploymentProfile' => 'self-hosted-multi-site']);
            $this->assertSame(200, HAXCMSPluginSystem::enable($s['site'], 'flickr', $s['o'])['status']);
            // many sites, HAXiam (a site owner is not the administrator), and an older config that names no profile
            foreach ([
                ['deploymentProfile' => 'self-hosted-multi-site'],
                ['deploymentProfile' => 'haxiam-managed'],
                ['deploymentProfile' => 'single-site', 'iam' => true, 'pluginOverrides' => ['settings' => ['flickr' => ['apiKey' => 'the instance\'s']]]],
                [],
            ] as $config) {
                $as($config);
                $this->assertFalse($editable(), json_encode($config));
                $this->assertSame(409, $save('no')['status'], json_encode($config));
            }
            $as(['deploymentProfile' => 'single-site']);
            $this->assertTrue($editable());
            $r = $save('k-123');
            $this->assertSame(200, $r['status']);
            $this->assertSame('active', $r['body']['status']);
            // kept with the system's secrets, nowhere in the site's folder
            $this->assertStringContainsString('k-123', file_get_contents("$root/_config/plugins/secrets/flickr.json"));
            $dir = $s['site']->directory . '/' . $s['site']->manifest->metadata->site->name;
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
                if ($file->isFile()) {
                    $this->assertStringNotContainsString('k-123', file_get_contents($file->getPathname()));
                }
            }
            // a config folder inside the site's own folder would publish the key with it
            HAXCMSPluginSystem::reset();
            $inside = $this->entry(HAXCMSPluginSystem::registry($s['site'], ['root' => $dir]), 'flickr');
            $this->assertTrue($inside['settingsForm']);
            $this->assertFalse($inside['settingsEditable']);
        } finally {
            HAXCMSPluginSystem::reset();
            HAXCMSPluginSystem::disable($s['site'], 'flickr', $s['o']);
            $GLOBALS['HAXCMS'] = $had;
        }
    }
}
