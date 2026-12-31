<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
require_once __DIR__ . '/OperationsTestHaxcms.php';

/**
 * Characterization tests for the Operations settings, list, and app-store
 * route cluster.
 *
 * Each route is tested through its PUBLIC seam (the route method on
 * Operations) using the shared OperationsTestHaxcms collaborator mock
 * (extended here with the extra methods this cluster needs). For every route:
 *   - one GATE test: invalid token (user_token or site_token) -> 403 with the
 *     route's documented failure message.
 *   - one HAPPY-PATH-SHAPE test: valid token -> 200 / persisted JSON file /
 *     expected return object.
 *
 * Expected values come from the contract (status codes, message strings, file
 * paths, normalized/sorted arrays) NOT by re-reading the implementation.
 */
class OperationsSettingsTest extends TestCase
{
    private $haxcms;
    private $ops;
    private $savedHaxcms;
    private $tmpRoot;
    private $siteName = 'my-site';
    private $savedServer = array();
    private $pathsToClean = array();

    protected function setUp(): void
    {
        // where plugins are read from, and the engines, are kept for a request; not from one test to the next
        if (class_exists('HAXCMSPluginSystem', false)) {
            HAXCMSPluginSystem::configure(array());
        }
        // HAXCMS_ROOT is process-global; define once at a stable temp base.
        if (!defined('HAXCMS_ROOT')) {
            define('HAXCMS_ROOT', sys_get_temp_dir() . '/haxcms_ops_settings_haxroot');
        }
        if (!is_dir(HAXCMS_ROOT)) {
            mkdir(HAXCMS_ROOT, 0777, true);
        }

        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }

        // Save/restore $_SERVER entries we mutate.
        foreach (array('SERVER_SOFTWARE', 'REQUEST_METHOD', 'HTTP_X_HAXCMS_SITE_TOKEN') as $key) {
            if (isset($_SERVER[$key])) {
                $this->savedServer[$key] = $_SERVER[$key];
            }
        }
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';

        // Per-test temp root + minimal site fixture.
        $this->tmpRoot = sys_get_temp_dir() . '/haxcms_ops_settings_' . uniqid();
        $this->buildMinimalSiteFixture();

        // Mock with extra methods this cluster needs.
        $this->haxcms = new OperationsSettingsTestHaxcms();
        $this->haxcms->configDirectory = $this->tmpRoot . '/_config';
        mkdir($this->haxcms->configDirectory, 0777, true);
        // coreConfigPath must NOT overlap with configDirectory (else the
        // 'config' and 'core' skeleton scopes resolve to the same dir and
        // the last-mapped scope 'core' wins).
        $this->haxcms->coreConfigPath = $this->tmpRoot . '/_core/';

        // Install mock BEFORE loading the site (HAXCMSSite::load calls
        // $GLOBALS['HAXCMS']->cleanTitle).
        $GLOBALS['HAXCMS'] = $this->haxcms;

        $site = new OperationsSettingsTestSite();
        $site->load($this->tmpRoot, '/', $this->siteName);
        $this->haxcms->loadedSite = $site;

        $this->ops = new Operations();
        $this->ops->params = array();
        $this->ops->rawParams = array();
    }

    protected function tearDown(): void
    {
        // where plugins are read from, and the engines, are kept for a request; not from one test to the next
        if (class_exists('HAXCMSPluginSystem', false)) {
            HAXCMSPluginSystem::configure(array());
        }
        if (isset($this->savedHaxcms)) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
            $this->savedHaxcms = null;
        } else {
            unset($GLOBALS['HAXCMS']);
        }

        foreach ($this->savedServer as $key => $value) {
            $_SERVER[$key] = $value;
        }
        foreach (array('SERVER_SOFTWARE', 'REQUEST_METHOD', 'HTTP_X_HAXCMS_SITE_TOKEN') as $key) {
            if (!array_key_exists($key, $this->savedServer)) {
                unset($_SERVER[$key]);
            }
        }
        $this->savedServer = array();

        $this->rrmdir($this->tmpRoot);
        foreach ($this->pathsToClean as $path) {
            $this->rrmdir($path);
        }
        $this->pathsToClean = array();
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
            if (is_dir($path)) {
                $this->rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function buildMinimalSiteFixture(): void
    {
        $siteDir = $this->tmpRoot . '/' . $this->siteName;
        mkdir($siteDir . '/pages', 0777, true);
        $manifest = (object)array(
            'id' => 'site-uuid',
            'title' => 'Test Site',
            'author' => '',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => (object)array('site' => (object)array('name' => $this->siteName)),
            'items' => array(),
        );
        file_put_contents($siteDir . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
    }

    private function siteJsonPath(): string
    {
        return $this->tmpRoot . '/' . $this->siteName . '/site.json';
    }

    private function settingsPath(string $file): string
    {
        return $this->haxcms->configDirectory . '/settings/' . $file;
    }

    // ===== saveAppearanceSettings =====

    public function testSaveAppearanceSettingsFailsWithInvalidSiteToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('site_token' => 'bad', 'site' => array('name' => $this->siteName));
        $result = $this->ops->saveAppearanceSettings();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid site token', $result['__failed']['message']);
    }

    public function testSaveAppearanceSettingsReturnsSuccessShape(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'manifest' => array('theme' => array()),
        );
        $result = $this->ops->saveAppearanceSettings();
        $this->assertSame(200, $result['status']);
        $this->assertTrue($result['data']['saved']);
        $this->assertTrue($result['data']['appearance']['theme']);
    }

    // ===== savePlatformSettings =====

    public function testSavePlatformSettingsFailsWithInvalidSiteToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('site_token' => 'bad', 'site' => array('name' => $this->siteName));
        $result = $this->ops->savePlatformSettings();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid site token', $result['__failed']['message']);
    }

    public function testSavePlatformSettingsWritesFeaturesToManifest(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('site_token' => 'good', 'site' => array('name' => $this->siteName));
        $this->ops->rawParams = array('platform' => array('features' => array('addPage' => true)));
        $result = $this->ops->savePlatformSettings();
        $this->assertTrue(property_exists($result, 'metadata'));
        $this->assertTrue(property_exists($result->metadata->platform->features, 'addPage'));
        $this->assertTrue($result->metadata->platform->features->addPage);
    }

    // ===== saveEditorSettings =====

    public function testSaveEditorSettingsFailsWithMissingSiteName(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('site_token' => 'good');
        $result = $this->ops->saveEditorSettings();
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('missing site name', $result['__failed']['message']);
    }

    public function testSaveEditorSettingsFailsWithInvalidSiteToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('site_token' => 'bad', 'site' => array('name' => $this->siteName));
        $result = $this->ops->saveEditorSettings();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid site token', $result['__failed']['message']);
    }

    public function testSaveEditorSettingsWritesAudienceToManifest(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('site_token' => 'good', 'site' => array('name' => $this->siteName));
        $this->ops->rawParams = array('platform' => array('audience' => 'novice'));
        $result = $this->ops->saveEditorSettings();
        $this->assertTrue(property_exists($result, 'metadata'));
        $this->assertSame('novice', $result->metadata->platform->audience);
    }

    // haxtheweb/issues#3574; same cases in haxcms-nodejs save-settings-routes.test.cjs
    public function testSaveEditorSettingsKeepsHiddenButtonsUntilTheyAreSent(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('site_token' => 'good', 'site' => array('name' => $this->siteName));
        $save = function ($platform) {
            $this->ops->rawParams = array('platform' => $platform);
            return $this->ops->saveEditorSettings()->metadata->platform;
        };
        $stored = $save(array('audience' => 'expert', 'hiddenButtons' => array('keyboardKey', 'code', 'code')));
        $this->assertSame(array('code', 'keyboardKey'), $stored->hiddenButtons);
        // an older editor sends the level alone
        $stored = $save(array('audience' => 'novice'));
        $this->assertSame(array('code', 'keyboardKey'), $stored->hiddenButtons);
        $stored = $save(array('audience' => 'novice', 'hiddenButtons' => array()));
        $this->assertFalse(isset($stored->hiddenButtons));
    }

    // ===== saveAllowedBlocks =====

    public function testSaveAllowedBlocksFailsWithInvalidSiteToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('site_token' => 'bad', 'site' => array('name' => $this->siteName));
        $result = $this->ops->saveAllowedBlocks();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid site token', $result['__failed']['message']);
    }

    public function testSaveAllowedBlocksWritesSortedUniqueTagsToManifest(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('site_token' => 'good', 'site' => array('name' => $this->siteName));
        $this->ops->rawParams = array('platform' => array('allowedBlocks' => array('p', 'a', 'p')));
        $result = $this->ops->saveAllowedBlocks();
        $this->assertTrue(property_exists($result, 'metadata'));
        // HTML primitives 'p' and 'a' pass the tag validation; unique + sort.
        $this->assertSame(array('a', 'p'), $result->metadata->platform->allowedBlocks);
    }

    // a block that a plugin of the site adds is on the Blocks screen like any
    // other, so saving that screen sends its tag; same cases in haxcms-nodejs
    // save-settings-routes.test.cjs
    public function testSaveAllowedBlocksKeepsBlocksOfTheSitesPluginsAndRefusesOthers(): void
    {
        include_once dirname(__DIR__, 2) . '/lib/plugins/HAXCMSPluginSystem.php';
        $root = $this->tmpRoot . '/_plugins';
        $config = $root . '/_config';
        $record = $config . '/plugins/pokeapi.json';
        mkdir(dirname($record), 0777, true);
        file_put_contents($record, json_encode(array('enabled' => true)));
        HAXCMSPluginSystem::configure(array('root' => $root, 'configDirectory' => $config));
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('site_token' => 'good', 'site' => array('name' => $this->siteName));
        $save = function ($blocks) {
            $this->ops->rawParams = array('platform' => array('allowedBlocks' => $blocks));
            return $this->ops->saveAllowedBlocks();
        };
        $result = $save(array('p', 'pokeapi-card'));
        $this->assertIsObject($result, json_encode($result));
        $this->assertSame(array('p', 'pokeapi-card'), $result->metadata->platform->allowedBlocks);
        $result = $save(array('pokeapi-card', 'other-card'));
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('invalid tag name in allowedBlocks at index 1: other-card', $result['__failed']['message']);
        // the plugin is gone; the screen still sends the tag the site has stored
        unlink($record);
        HAXCMSPluginSystem::configure(array('root' => $root, 'configDirectory' => $config));
        $result = $save(array('a', 'pokeapi-card'));
        $this->assertIsObject($result, json_encode($result));
        $this->assertSame(array('a', 'pokeapi-card'), $result->metadata->platform->allowedBlocks);
    }

    // ===== refused site settings saves write nothing =====
    // The plugin platform wraps these saves in manifest hooks; a refused save
    // must answer its status and leave site.json exactly as it was, so the
    // after-save hooks have nothing to report. Same statuses in haxcms-nodejs
    // (test/unit/save-settings-routes.test.cjs).

    public static function refusedSettingsSaveProvider(): array
    {
        return array(
            'editor: no platform' => array('saveEditorSettings', null, 400),
            'editor: audience missing' => array('saveEditorSettings', array(), 400),
            'editor: audience not a string' => array('saveEditorSettings', array('audience' => 7), 400),
            'editor: unknown audience' => array('saveEditorSettings', array('audience' => 'wizard'), 400),
            'editor: hiddenButtons not a list' => array('saveEditorSettings', array('audience' => 'expert', 'hiddenButtons' => 'bold'), 400),
            'editor: hiddenButtons null' => array('saveEditorSettings', array('audience' => 'expert', 'hiddenButtons' => null), 400),
            'editor: a button id that is not one' => array('saveEditorSettings', array('audience' => 'expert', 'hiddenButtons' => array('bold', '<b>')), 400),
            'editor: a button id with a line break' => array('saveEditorSettings', array('audience' => 'expert', 'hiddenButtons' => array("bold\n")), 400),
            'editor: a button id not a string' => array('saveEditorSettings', array('audience' => 'expert', 'hiddenButtons' => array(1)), 400),
            'editor: too many buttons' => array('saveEditorSettings', array('audience' => 'expert', 'hiddenButtons' => array_fill(0, 101, 'bold')), 400),
            'platform: no platform' => array('savePlatformSettings', null, 400),
            'platform: no features' => array('savePlatformSettings', array('audience' => 'expert'), 400),
            'platform: non-boolean value' => array('savePlatformSettings', array('features' => array('insights' => 'sometimes')), 400),
            'platform: unknown feature' => array('savePlatformSettings', array('features' => array('teleport' => true)), 400),
            'blocks: no platform' => array('saveAllowedBlocks', null, 400),
            'blocks: allowedBlocks missing' => array('saveAllowedBlocks', array('audience' => 'expert'), 400),
            'blocks: allowedBlocks not a list' => array('saveAllowedBlocks', array('allowedBlocks' => 'p'), 400),
            'blocks: entry not a string' => array('saveAllowedBlocks', array('allowedBlocks' => array('p', 3)), 400),
            'blocks: empty tag' => array('saveAllowedBlocks', array('allowedBlocks' => array('  ')), 400),
            'blocks: unknown element' => array('saveAllowedBlocks', array('allowedBlocks' => array('not-a-real-element')), 400),
        );
    }

    #[DataProvider('refusedSettingsSaveProvider')]
    public function testRefusedSettingsSaveAnswersItsStatusAndWritesNothing(string $method, ?array $platform, int $status): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('site_token' => 'good', 'site' => array('name' => $this->siteName));
        $this->ops->rawParams = is_null($platform) ? array() : array('platform' => json_decode(json_encode((object) $platform)));
        $before = file_get_contents($this->siteJsonPath());
        $result = $this->ops->$method();
        $this->assertIsArray($result);
        $this->assertSame($status, $result['__failed']['status'], json_encode($result));
        $this->assertSame($before, file_get_contents($this->siteJsonPath()), 'site.json unchanged');
    }

    public static function featureGatedSettingsSaveProvider(): array
    {
        return array(
            'editor' => array('saveEditorSettings', array('audience' => 'expert'), 'Editor settings are disabled for this site'),
            'platform' => array('savePlatformSettings', array('features' => array('insights' => false)), 'Platform settings are disabled for this site'),
            'blocks' => array('saveAllowedBlocks', array('allowedBlocks' => array('p')), 'Allowed blocks settings are disabled for this site'),
        );
    }

    // a site whose siteManifest feature is off refuses all three with 403
    #[DataProvider('featureGatedSettingsSaveProvider')]
    public function testSettingsSaveIsRefusedWhenSiteManifestIsOff(string $method, array $platform, string $message): void
    {
        $site = $this->haxcms->loadedSite;
        $site->manifest->metadata->platform = (object) array(
            'features' => (object) array('siteManifest' => false),
        );
        $site->manifest->save(false);
        $before = file_get_contents($this->siteJsonPath());
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('site_token' => 'good', 'site' => array('name' => $this->siteName));
        $this->ops->rawParams = array('platform' => json_decode(json_encode((object) $platform)));
        $result = $this->ops->$method();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame($message, $result['__failed']['message']);
        $this->assertSame($before, file_get_contents($this->siteJsonPath()), 'site.json unchanged');
    }

    // ===== saveEnabledBlocks =====

    public function testSaveEnabledBlocksFailsWithInvalidUserToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad');
        $result = $this->ops->saveEnabledBlocks();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testSaveEnabledBlocksIsRefusedUnderHaxiam(): void
    {
        $this->haxcms->validRequestToken = true;
        if (!isset($this->haxcms->config) || !is_object($this->haxcms->config)) {
            $this->haxcms->config = new stdClass();
        }
        $this->haxcms->config->iam = true;
        $this->ops->params = array('user_token' => 'good', 'enabledBlocks' => array('grid-plate'));
        $result = $this->ops->saveEnabledBlocks();
        unset($this->haxcms->config->iam);
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertFileDoesNotExist($this->settingsPath('enabledBlocks.json'));
    }

    public function testSaveEnabledBlocksPersistsSortedJsonFile(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'user_token' => 'good',
            'enabledBlocks' => array('video-player', 'grid-plate', 'Video-Player'),
        );
        $result = $this->ops->saveEnabledBlocks();
        $this->assertSame(200, $result['status']);
        // Normalized (lowercase), unique, sorted; saved as the enabledBlocks
        // config entity document (haxtheweb/issues#2818).
        $expected = array('grid-plate', 'video-player');
        $this->assertSame($expected, $result['data']['enabledBlocks']);
        $this->assertFileExists($this->settingsPath('enabledBlocks.json'));
        $persisted = json_decode(file_get_contents($this->settingsPath('enabledBlocks.json')), true);
        $this->assertSame(array('enabled' => $expected), $persisted);

        // a block the system doesn't have is refused and nothing changes
        $this->ops->params = array('user_token' => 'good', 'enabledBlocks' => array('my-tag'));
        $refused = $this->ops->saveEnabledBlocks();
        $this->assertSame(400, $refused['__failed']['status']);
        $this->assertSame('unknown-block', $refused['__failed']['reason']);
        $this->assertSame(array('enabled' => $expected), json_decode(file_get_contents($this->settingsPath('enabledBlocks.json')), true));

        // null removes the choice
        $this->ops->params = array('user_token' => 'good', 'enabledBlocks' => null);
        $reset = $this->ops->saveEnabledBlocks();
        $this->assertSame(200, $reset['status']);
        $this->assertNull($reset['data']['enabledBlocks']);
        $this->assertFileDoesNotExist($this->settingsPath('enabledBlocks.json'));
    }

    // ===== saveEnabledThemes =====

    public function testSaveEnabledThemesFailsWithInvalidUserToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad');
        $result = $this->ops->saveEnabledThemes();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testSaveEnabledThemesPersistsJsonFile(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'user_token' => 'good',
            'enabledThemes' => array('my-theme'),
        );
        $result = $this->ops->saveEnabledThemes();
        $this->assertSame(200, $result['status']);
        $this->assertContains('my-theme', $result['data']['enabledThemes']);
        $this->assertFileExists($this->settingsPath('enabledThemes.json'));
        $persisted = json_decode(file_get_contents($this->settingsPath('enabledThemes.json')), true);
        $this->assertArrayHasKey('enabledThemes', $persisted);
        $this->assertArrayHasKey('my-theme', $persisted['enabledThemes']);
        $this->assertTrue($persisted['enabledThemes']['my-theme']);
    }

    // ===== saveEnabledSkeletons =====

    public function testSaveEnabledSkeletonsFailsWithInvalidUserToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad');
        $result = $this->ops->saveEnabledSkeletons();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testSaveEnabledSkeletonsPersistsJsonFile(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'user_token' => 'good',
            'enabledSkeletons' => array('my-skeleton'),
        );
        $result = $this->ops->saveEnabledSkeletons();
        $this->assertSame(200, $result['status']);
        $this->assertContains('my-skeleton', $result['data']['enabledSkeletons']);
        $this->assertFileExists($this->settingsPath('enabledSkeletons.json'));
        $persisted = json_decode(file_get_contents($this->settingsPath('enabledSkeletons.json')), true);
        $this->assertArrayHasKey('enabledSkeletons', $persisted);
        $this->assertArrayHasKey('my-skeleton', $persisted['enabledSkeletons']);
        $this->assertTrue($persisted['enabledSkeletons']['my-skeleton']);
    }

    // ===== saveSeoSettings =====

    public function testSaveSeoSettingsFailsWithMissingSiteName(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('site_token' => 'good');
        $result = $this->ops->saveSeoSettings();
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('missing site name', $result['__failed']['message']);
    }

    public function testSaveSeoSettingsFailsWithInvalidSiteToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('site_token' => 'bad', 'site' => array('name' => $this->siteName));
        $result = $this->ops->saveSeoSettings();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid site token', $result['__failed']['message']);
    }

    public function testSaveSeoSettingsWritesDescriptionToManifest(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'seo' => array('description' => 'Test description'),
        );
        $result = $this->ops->saveSeoSettings();
        $this->assertTrue(property_exists($result, 'description'));
        $this->assertSame('Test description', $result->description);
    }

    public function testSaveSeoSettingsKeepsLettersAndQueryStringsAndDoesNotReencode(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'author' => array(
                'name' => 'José & Tom',
                'website' => 'https://example.com/?a=1&b=2',
                'email' => 'jose @example.com',
            ),
            'seo' => array('description' => 'Café "crème"'),
        );
        $result = $this->ops->saveSeoSettings();
        $this->assertSame('José & Tom', $result->metadata->author->name);
        $this->assertSame('https://example.com/?a=1&b=2', $result->metadata->author->website);
        $this->assertSame('jose@example.com', $result->metadata->author->email);
        $this->assertSame('Café "crème"', $result->description);
        // the editor sends the stored values back: nothing changes
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'author' => array(
                'name' => $result->metadata->author->name,
                'website' => $result->metadata->author->website,
            ),
            'seo' => array('description' => $result->description),
        );
        $result = $this->ops->saveSeoSettings();
        $this->assertSame('José & Tom', $result->metadata->author->name);
        $this->assertSame('https://example.com/?a=1&b=2', $result->metadata->author->website);
        $this->assertSame('Café "crème"', $result->description);
    }

    // ===== saveApiKeys =====

    public function testSaveApiKeysFailsWithInvalidUserToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad');
        $result = $this->ops->saveApiKeys();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testSaveApiKeysFailsWithoutAdminAccess(): void
    {
        // valid token but active user is NOT the super-user.
        $this->haxcms->validRequestToken = true;
        $this->haxcms->activeUserName = 'testuser';
        $this->ops->params = array('user_token' => 'good');
        $result = $this->ops->saveApiKeys();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('Admin access required', $result['__failed']['message']);
    }

    public function testSaveApiKeysPersistsJsonFile(): void
    {
        $this->haxcms->validRequestToken = true;
        // Elevate to the super-user name so the admin check passes.
        $this->haxcms->activeUserName = $this->haxcms->superUser->name;
        $this->ops->params = array(
            'user_token' => 'good',
            'apiKeys' => array('anthropic' => 'my-anthropic-key'),
        );
        $result = $this->ops->saveApiKeys();
        $this->assertSame(200, $result['status']);
        $this->assertSame('my-anthropic-key', $result['data']['anthropic']);
        $this->assertFileExists($this->settingsPath('apiKeys.json'));
        $persisted = json_decode(file_get_contents($this->settingsPath('apiKeys.json')), true);
        $this->assertSame('my-anthropic-key', $persisted['anthropic']);
    }

    // ===== saveMediaSettings =====

    public function testSaveMediaSettingsFailsWithInvalidUserToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad');
        $result = $this->ops->saveMediaSettings();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testSaveMediaSettingsPersistsJsonFile(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'user_token' => 'good',
            'mediaSettings' => array('jpegQuality' => 90, 'maxUploadSizeMb' => 512),
        );
        $result = $this->ops->saveMediaSettings();
        $this->assertSame(200, $result['status']);
        $this->assertSame(90, $result['data']['jpegQuality']);
        $this->assertSame(512, $result['data']['maxUploadSizeMb']);
        // MediaSettingsService writes to settings/media.json (not mediaSettings.json).
        $this->assertFileExists($this->settingsPath('media.json'));
        $persisted = json_decode(file_get_contents($this->settingsPath('media.json')), true);
        $this->assertSame(90, $persisted['jpegQuality']);
        $this->assertSame(512, $persisted['maxUploadSizeMb']);
    }

    public function testSaveMediaSettingsRefusesFormatsHaxcmsCanNeverStore(): void
    {
        // haxtheweb/issues#3054, parity with haxcms-nodejs
        // save-settings-routes.test.cjs
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'user_token' => 'good',
            'mediaSettings' => array('acceptedFormats' => 'png, SVG, pdf, .exe'),
        );
        $result = $this->ops->saveMediaSettings();
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('Invalid acceptedFormats value: unsupported svg, exe', $result['__failed']['message']);
        $this->assertFileDoesNotExist($this->settingsPath('media.json'));

        $this->ops->params = array(
            'user_token' => 'good',
            'mediaSettings' => array('acceptedFormats' => 'png,pdf'),
        );
        $result = $this->ops->saveMediaSettings();
        $this->assertSame(200, $result['status']);
        $this->assertSame('png,pdf', $result['data']['acceptedFormats']);
    }

    // ===== getMediaSettings =====

    public function testGetMediaSettingsFailsWithInvalidUserToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad');
        $result = $this->ops->getMediaSettings();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testGetMediaSettingsReturnsEffectiveDefaultsWhenNoFile(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('user_token' => 'good');
        $result = $this->ops->getMediaSettings();
        $this->assertSame(200, $result['status']);
        // Documented effective defaults (parity with Node getEffectiveMediaSettings).
        $this->assertSame(80, $result['data']['jpegQuality']);
        $this->assertSame(256, $result['data']['maxUploadSizeMb']);
        $this->assertSame('jpg,jpeg,png,gif,webm,webp,mp4,mp3,mov,csv,ppt,pptx,xlsx,doc,xls,docx,pdf,rtf,txt,vtt,html,md,xml,ics,vcf,h5p,kmz,zip', $result['data']['acceptedFormats']);
    }

    // ===== saveLocalizationSettings =====

    public function testSaveLocalizationSettingsFailsWithInvalidUserToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad');
        $result = $this->ops->saveLocalizationSettings();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testSaveLocalizationSettingsFailsWithMissingPayload(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('user_token' => 'good');
        $result = $this->ops->saveLocalizationSettings();
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('Missing localization settings payload', $result['__failed']['message']);
    }

    public function testSaveLocalizationSettingsFailsWithInvalidLanguage(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'user_token' => 'good',
            'localizationSettings' => array('defaultLanguage' => 'not-a-valid-tag!!'),
        );
        $result = $this->ops->saveLocalizationSettings();
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('Invalid defaultLanguage value', $result['__failed']['message']);
    }

    public function testSaveLocalizationSettingsPersistsToConfigJson(): void
    {
        $this->haxcms->validRequestToken = true;
        // Seed config.json so writeLocalizationSettings can load+preserve it.
        $configPath = $this->haxcms->configDirectory . '/config.json';
        file_put_contents($configPath, json_encode(array(
            'deploymentProfile' => 'self-hosted-multi-site',
            'themes' => new stdClass(),
        ), JSON_PRETTY_PRINT));
        $this->ops->params = array(
            'user_token' => 'good',
            'localizationSettings' => array('defaultLanguage' => 'es-ES'),
        );
        $result = $this->ops->saveLocalizationSettings();
        $this->assertSame(200, $result['status']);
        $this->assertSame('es-ES', $result['data']['defaultLanguage']);
        // Localization settings write to the localization block on config.json
        // (NOT a separate settings file), so verify config.json was updated.
        $this->assertFileExists($configPath);
        $persisted = json_decode(file_get_contents($configPath), true);
        $this->assertSame('es-ES', $persisted['localization']['defaultLanguage']);
        // Sibling keys must be preserved.
        $this->assertSame('self-hosted-multi-site', $persisted['deploymentProfile']);
    }

    // ===== performance settings (the page cache) =====

    public function testSavePerformanceSettingsFailsWithInvalidUserToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad');
        $result = $this->ops->savePerformanceSettings();
        $this->assertSame(403, $result['__failed']['status']);
    }

    public static function invalidPerformancePayloads(): array
    {
        return array(
            'no payload' => array(null, 'Missing performance settings payload'),
            'no pageCache' => array(array('other' => true), 'Missing performance settings payload'),
            'empty pageCache' => array(array('pageCache' => array()), 'Missing performance settings payload'),
            'enabled not boolean' => array(array('pageCache' => array('enabled' => 'yes')), 'Invalid pageCache.enabled value'),
            'unknown storage' => array(array('pageCache' => array('storage' => 'redis')), 'Invalid pageCache.storage value'),
        );
    }

    #[DataProvider('invalidPerformancePayloads')]
    public function testSavePerformanceSettingsRejectsInvalidPayloads($payload, string $message): void
    {
        $this->haxcms->validRequestToken = true;
        $configPath = $this->haxcms->configDirectory . '/config.json';
        file_put_contents($configPath, '{"keep":1}');
        $this->ops->params = array('user_token' => 'good');
        if ($payload !== null) {
            $this->ops->params['performanceSettings'] = $payload;
        }
        $result = $this->ops->savePerformanceSettings();
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame($message, $result['__failed']['message']);
        $this->assertSame('{"keep":1}', file_get_contents($configPath), 'a rejected payload writes nothing');
    }

    public function testSavePerformanceSettingsPersistsAndKeepsSiblings(): void
    {
        $this->haxcms->validRequestToken = true;
        $configPath = $this->haxcms->configDirectory . '/config.json';
        file_put_contents($configPath, json_encode(array(
            'localization' => array('defaultLanguage' => 'fr-FR'),
            'performance' => array('other' => 'kept'),
        )));
        $this->ops->params = array(
            'user_token' => 'good',
            'performanceSettings' => array('pageCache' => array('enabled' => false)),
        );
        $result = $this->ops->savePerformanceSettings();
        $this->assertSame(200, $result['status']);
        $this->assertFalse($result['data']['pageCache']['enabled']);
        $this->assertFalse($result['data']['pageCache']['active']);
        $this->assertNull($result['data']['pageCache']['activeStorage']);
        $persisted = json_decode(file_get_contents($configPath), true);
        $this->assertSame(array('enabled' => false, 'storage' => 'auto'), $persisted['performance']['pageCache']);
        $this->assertSame('kept', $persisted['performance']['other']);
        $this->assertSame('fr-FR', $persisted['localization']['defaultLanguage']);
        // only storage sent: enabled stays as stored
        $this->ops->params['performanceSettings'] = array('pageCache' => array('storage' => 'disk'));
        $result = $this->ops->savePerformanceSettings();
        $this->assertSame(200, $result['status']);
        $persisted = json_decode(file_get_contents($configPath), true);
        $this->assertSame(array('enabled' => false, 'storage' => 'disk'), $persisted['performance']['pageCache']);
        // a save replaces the page cache stamp, so cached pages render fresh
        $this->assertFileExists($this->haxcms->configDirectory . '/' . HAXCMSPageCache::STAMP);
    }

    public function testGetPerformanceSettingsDefaultsToOn(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('user_token' => 'good');
        putenv('HAXCMS_PAGE_CACHE');
        $result = $this->ops->getPerformanceSettings();
        $this->assertSame(200, $result['status']);
        $this->assertTrue($result['data']['pageCache']['enabled']);
        $this->assertSame('auto', $result['data']['pageCache']['storage']);
        $this->assertTrue($result['data']['pageCache']['active']);
        $this->assertContains($result['data']['pageCache']['activeStorage'], array('memory', 'disk'));
        $this->assertFalse($result['data']['pageCache']['environmentOff']);
    }

    public function testGetPerformanceSettingsReportsTheEnvironmentOverride(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('user_token' => 'good');
        putenv('HAXCMS_PAGE_CACHE=off');
        try {
            $result = $this->ops->getPerformanceSettings();
        } finally {
            putenv('HAXCMS_PAGE_CACHE');
        }
        $this->assertTrue($result['data']['pageCache']['enabled'], 'the stored setting is still on');
        $this->assertFalse($result['data']['pageCache']['active']);
        $this->assertTrue($result['data']['pageCache']['environmentOff']);
    }

    // ===== getLocalizationSettings =====

    public function testGetLocalizationSettingsFailsWithInvalidUserToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad');
        $result = $this->ops->getLocalizationSettings();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testGetLocalizationSettingsReturnsEffectiveDefaultsWhenNoConfig(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('user_token' => 'good');
        $result = $this->ops->getLocalizationSettings();
        $this->assertSame(200, $result['status']);
        // Documented effective default (parity with Node getEffectiveLocalizationSettings).
        $this->assertSame('en-US', $result['data']['defaultLanguage']);
    }

    public function testGetLocalizationSettingsReturnsPersistedValue(): void
    {
        $this->haxcms->validRequestToken = true;
        $configPath = $this->haxcms->configDirectory . '/config.json';
        file_put_contents($configPath, json_encode(array(
            'localization' => array('defaultLanguage' => 'fr-FR'),
        ), JSON_PRETTY_PRINT));
        $this->ops->params = array('user_token' => 'good');
        $result = $this->ops->getLocalizationSettings();
        $this->assertSame(200, $result['status']);
        $this->assertSame('fr-FR', $result['data']['defaultLanguage']);
    }

    // ===== getSkeleton =====

    public function testGetSkeletonFailsWithInvalidUserToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad', 'name' => 'test-skeleton');
        $result = $this->ops->getSkeleton();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testGetSkeletonReturns404WhenNotFound(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('user_token' => 'good', 'name' => 'nonexistent');
        $result = $this->ops->getSkeleton();
        $this->assertSame(404, $result['__failed']['status']);
        $this->assertSame('skeleton not found', $result['__failed']['message']);
    }

    public function testGetSkeletonReturnsDataWhenFound(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->writeSkeletonFile('test-skel', '{"meta":{"machineName":"test-skel","name":"Test Skel"},"site":{},"build":{}}');
        $this->ops->params = array('user_token' => 'good', 'name' => 'test-skel');
        $result = $this->ops->getSkeleton();
        $this->assertSame(200, $result['status']);
        $this->assertTrue(is_object($result['data']));
        $this->assertSame('test-skel', $result['data']->meta->machineName);
    }

    // ===== skeletonsList =====

    public function testSkeletonsListFailsWithInvalidUserToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad');
        $result = $this->ops->skeletonsList();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testSkeletonsListReturnsArrayDataShape(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('user_token' => 'good');
        $result = $this->ops->skeletonsList();
        $this->assertSame(200, $result['status']);
        $this->assertIsArray($result['data']);
    }

    public function testSkeletonsListDiscoversSkeletonFromFileSystem(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->writeSkeletonFile('discover-me', '{"meta":{"machineName":"discover-me","name":"Discover Me"},"site":{},"build":{}}');
        $this->ops->params = array('user_token' => 'good');
        $result = $this->ops->skeletonsList();
        $this->assertSame(200, $result['status']);
        $found = false;
        foreach ($result['data'] as $item) {
            if (isset($item['machineName']) && $item['machineName'] === 'discover-me') {
                $found = true;
                $this->assertTrue($item['enabled']);
                $this->assertSame('config', $item['scope']);
                break;
            }
        }
        $this->assertTrue($found, 'skeletonsList should include the discovered skeleton');
    }

    // ===== themesList =====

    public function testThemesListFailsWithInvalidUserToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad');
        $result = $this->ops->themesList();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testThemesListReturnsArrayDataShape(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('user_token' => 'good');
        $result = $this->ops->themesList();
        $this->assertSame(200, $result['status']);
        $this->assertIsArray($result['data']);
    }

    // ===== theme / skeleton lists when the settings folder cannot be written =====
    // Listing fills newly detected themes / skeletons into the enabled map and
    // saves it under <configDirectory>/settings/. That save is housekeeping:
    // when it fails (full disk, read-only or wrongly owned config folder) the
    // list is still answered from the map in memory. Scenario ids are shared
    // with haxcms-nodejs test/unit/fault-injection-settings-lists.test.cjs.

    private function settingsPathFault(string $op, string $errno): array
    {
        $settingsDir = $this->haxcms->configDirectory . '/settings';
        return array(array(
            'op' => $op,
            'match' => function ($path) use ($settingsDir) {
                return $path === $settingsDir || strpos($path, $settingsDir . '/') === 0;
            },
            'errno' => $errno,
        ));
    }

    private function withFaults(array $rules, callable $fn)
    {
        require_once __DIR__ . '/FaultInjectionFileWrapper.php';
        set_error_handler(function () {
            return true;
        });
        // the expected "could not save" line goes to error_log; keep it out of the run
        $savedLog = ini_set('error_log', '/dev/null');
        try {
            FaultInjectionFileWrapper::install($rules);
            return $fn();
        } finally {
            FaultInjectionFileWrapper::uninstall();
            ini_set('error_log', $savedLog === false ? '' : $savedLog);
            restore_error_handler();
        }
    }

    // FI-SET-01 GET /system/api/v1/themes, the settings folder cannot be created
    public function testFiSet01ThemesListAnswers200WhenTheEnabledMapCannotBeSaved(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->haxcms->themesForTest = array(
            'theme-a' => array('element' => 'theme-a', 'name' => 'Theme A'),
            'theme-b' => array('element' => 'theme-b', 'name' => 'Theme B'),
        );
        $this->ops->params = array('user_token' => 'good', 'includeDisabled' => 'true');
        $result = $this->withFaults($this->settingsPathFault('mkdir', 'ENOSPC'), function () {
            return $this->ops->themesList();
        });
        $this->assertNotEmpty(FaultInjectionFileWrapper::$fired, 'fault fired');
        $this->assertArrayNotHasKey('__failed', $result);
        $this->assertSame(200, $result['status']);
        $names = array_map(function ($item) {
            return $item['machineName'];
        }, $result['data']);
        $this->assertContains('theme-a', $names);
        $this->assertContains('theme-b', $names);
        foreach ($result['data'] as $item) {
            $this->assertTrue($item['enabled'], 'newly detected themes default to enabled');
        }
        $this->assertFileDoesNotExist($this->settingsPath('enabledThemes.json'));
    }

    // FI-SET-02 GET /system/api/v1/skeletons, the settings file cannot be written
    public function testFiSet02SkeletonsListAnswers200WhenTheEnabledMapCannotBeSaved(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->writeSkeletonFile('fi-set-skeleton', '{"meta":{"name":"FI set"},"site":{},"build":{}}');
        $this->ops->params = array('user_token' => 'good', 'includeDisabled' => 'true');
        $rules = array_merge(
            $this->settingsPathFault('mkdir', 'EACCES'),
            $this->settingsPathFault('open', 'EACCES')
        );
        $result = $this->withFaults($rules, function () {
            return $this->ops->skeletonsList();
        });
        $this->assertNotEmpty(FaultInjectionFileWrapper::$fired, 'fault fired');
        $this->assertSame(200, $result['status']);
        $found = null;
        foreach ($result['data'] as $item) {
            if ($item['machineName'] === 'fi-set-skeleton') {
                $found = $item;
            }
        }
        $this->assertNotNull($found, 'the skeleton is listed');
        $this->assertTrue($found['enabled']);
        $this->assertFileDoesNotExist($this->settingsPath('enabledSkeletons.json'));
    }

    // FI-SET-03 the shared save helpers (also used by GET /x/api/v1/themes)
    // report a failed save instead of throwing, and save normally otherwise
    public function testFiSet03SettingsSaveHelpersReturnFalseOnAFailedWrite(): void
    {
        $this->assertTrue(HAXCMSThemeSettingsService::persistDetectedThemeDefaults($this->haxcms, array('theme-a' => true)));
        $this->assertTrue(HAXCMSSkeletonSettingsService::persistDetectedSkeletonDefaults($this->haxcms, array('skel-a' => true)));
        $stored = json_decode(file_get_contents($this->settingsPath('enabledThemes.json')), true);
        $this->assertSame(array('theme-a' => true), $stored['enabledThemes']);
        $results = $this->withFaults($this->settingsPathFault('open', 'EROFS'), function () {
            return array(
                HAXCMSThemeSettingsService::persistDetectedThemeDefaults($this->haxcms, array('theme-b' => true)),
                HAXCMSSkeletonSettingsService::persistDetectedSkeletonDefaults($this->haxcms, array('skel-b' => true)),
            );
        });
        $this->assertSame(array(false, false), $results);
        // the saved map is left as it was
        $stored = json_decode(file_get_contents($this->settingsPath('enabledThemes.json')), true);
        $this->assertSame(array('theme-a' => true), $stored['enabledThemes']);
    }

    // ===== systemBlocksList =====

    public function testSystemBlocksListFailsWithInvalidUserToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad');
        $result = $this->ops->systemBlocksList();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testSystemBlocksListReturnsDataShapeWithDefaultAutoloader(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('user_token' => 'good');
        $result = $this->ops->systemBlocksList();
        $this->assertSame(200, $result['status']);
        // haxtheweb/issues#2818: every block that can be chosen (here only the
        // ones HAXcms ships, as tag => import); with no config autoloader and
        // nothing chosen, grid-plate is what is on.
        $autoloader = (array) $result['autoloader'];
        $this->assertSame('@haxtheweb/video-player/video-player.js', $autoloader['video-player']);
        $this->assertSame(array('grid-plate'), $result['enabledBlocks']);
        $this->assertFalse($result['chosen']);
        $this->assertIsArray($result['apps']);
        $this->assertIsArray($result['stax']);
    }

    // ===== systemStatus (systemSystem) =====

    public function testSystemStatusFailsWithNonPostMethod(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('user_token' => 'good');
        $result = $this->ops->systemStatus();
        $this->assertSame(405, $result['__failed']['status']);
        $this->assertSame('method not allowed', $result['__failed']['message']);
    }

    public function testSystemStatusFailsWithInvalidUserToken(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad');
        $result = $this->ops->systemStatus();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testSystemStatusReturnsReportShape(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('user_token' => 'good');
        $result = $this->ops->systemStatus();
        $this->assertSame(200, $result['status']);
        $this->assertIsArray($result['data']);
        $this->assertArrayHasKey('summary', $result['data']);
        $this->assertArrayHasKey('rows', $result['data']);
        $this->assertIsArray($result['data']['rows']);
    }

    // ===== connectionSettings =====

    public function testConnectionSettingsFailsWhenIamDenies(): void
    {
        $this->haxcms->iamAllowed = false;
        $result = $this->ops->connectionSettings();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('Access denied', $result['__failed']['message']);
    }

    public function testConnectionSettingsReturnsNoEncodeJavaScript(): void
    {
        $this->haxcms->iamAllowed = true;
        $result = $this->ops->connectionSettings();
        $this->assertSame(200, $result['__noencode']['status']);
        $this->assertSame('application/javascript', $result['__noencode']['contentType']);
        $this->assertStringStartsWith(
            'window.MicroFrontendRegistryConfig = window.MicroFrontendRegistryConfig || {};',
            $result['__noencode']['message']
        );
        $this->assertStringContainsString('window.appSettings =', $result['__noencode']['message']);
    }

    // ===== listSites =====

    public function testListSitesFailsWithInvalidUserToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad');
        $result = $this->ops->listSites();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testListSitesReturnsDiscoveredSites(): void
    {
        $this->haxcms->validRequestToken = true;
        // Create a site under HAXCMS_ROOT/sitesDirectory.
        $sitesDir = HAXCMS_ROOT . '/' . $this->haxcms->sitesDirectory;
        $listedName = 'listed-site-' . uniqid();
        $listedDir = $sitesDir . '/' . $listedName;
        mkdir($listedDir, 0777, true);
        $this->pathsToClean[] = $listedDir;
        file_put_contents($listedDir . '/site.json', json_encode((object)array(
            'id' => 'listed-uuid',
            'title' => 'Listed Site',
            'metadata' => (object)array('site' => (object)array('name' => $listedName)),
            'items' => array(),
        )));
        $this->ops->params = array('user_token' => 'good');
        $result = $this->ops->listSites();
        $this->assertSame(200, $result['status']);
        $this->assertIsArray($result['data']['items']);
        $found = false;
        foreach ($result['data']['items'] as $item) {
            if (isset($item->title) && $item->title === 'Listed Site') {
                $found = true;
                break;
            }
        }
        $this->assertTrue($found, 'listSites should include the discovered site');
    }

    public function testListSitesCarriesStoredPageCheckStatusOnlyForSitesWithResults(): void
    {
        require_once dirname(__DIR__, 2) . '/lib/PageCheckStatus.php';
        $this->haxcms->validRequestToken = true;
        $sitesDir = HAXCMS_ROOT . '/' . $this->haxcms->sitesDirectory;
        $items = array((object)array('id' => 'item-1'), (object)array('id' => 'item-2'));
        $sites = array(
            'Checked Site' => '8f1c2a3b-0000-4000-8000-' . substr(bin2hex(random_bytes(6)), 0, 12),
            'Unchecked Site' => '11111111-2222-4333-8444-' . substr(bin2hex(random_bytes(6)), 0, 12),
        );
        foreach ($sites as $title => $uuid) {
            $dir = $sitesDir . '/status-site-' . uniqid();
            mkdir($dir, 0777, true);
            $this->pathsToClean[] = $dir;
            file_put_contents($dir . '/site.json', json_encode((object)array(
                'id' => $uuid,
                'title' => $title,
                'metadata' => (object)array('site' => (object)array('name' => basename($dir))),
                'items' => $items,
            )));
        }
        PageCheckStatus::writeReport($this->haxcms->configDirectory, $sites['Checked Site'], array(
            'source' => 'save',
            'pages' => array('item-2' => array('fix' => 0, 'check' => 1)),
        ), 42);
        $this->ops->params = array('user_token' => 'good');
        $result = $this->ops->listSites();
        $byTitle = array();
        foreach ($result['data']['items'] as $item) {
            if (isset($item->title)) {
                $byTitle[$item->title] = $item;
            }
        }
        $this->assertEquals((object)array('pageCheck' => (object)array(
            'state' => 'check',
            'fix' => 0,
            'check' => 1,
            'pagesChecked' => 1,
            'pagesTotal' => 2,
            'checked' => 42,
        )), $byTitle['Checked Site']->metadata->site->status);
        $this->assertFalse(isset($byTitle['Unchecked Site']->metadata->site->status));
        $this->assertFalse(isset($byTitle['Checked Site']->items));
    }

    // ===== siteSearch =====

    public function testSiteSearchFailsWithMissingSiteName(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('site_token' => 'good', 'search' => 'test');
        $result = $this->ops->siteSearch();
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('siteName is required', $result['__failed']['message']);
    }

    public function testSiteSearchFailsWithInvalidSiteToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('site_token' => 'bad', 'site' => array('name' => $this->siteName), 'search' => 'test');
        $result = $this->ops->siteSearch();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('Authentication required', $result['__failed']['message']);
    }

    public function testSiteSearchReturnsEmptyMatchShapeForEmptySite(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'search' => 'test',
        );
        $result = $this->ops->siteSearch();
        $this->assertSame(200, $result['status']);
        $this->assertSame('search', $result['data']['operation']);
        $this->assertSame('test', $result['data']['query']);
        $this->assertSame(0, $result['data']['total']);
        $this->assertIsArray($result['data']['matches']);
    }

    // ===== generateAppStore =====

    public function testGenerateAppStoreFailsWithInvalidSiteToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('site_token' => 'bad', 'site' => array('name' => $this->siteName));
        $result = $this->ops->generateAppStore();
        $this->assertSame(403, $result['__failed']['status']);
        // generateAppStore uses a nested message structure.
        $this->assertSame(403, $result['__failed']['message']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']['data']['message']);
    }

    public function testGenerateAppStoreReturnsAppsStaxAutoloaderShape(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
        );
        $result = $this->ops->generateAppStore();
        $this->assertSame(200, $result['status']);
        $this->assertIsArray($result['apps']);
        // The local-files connection is always appended.
        $this->assertNotEmpty($result['apps']);
        $this->assertTrue(isset($result['stax']));
        $this->assertTrue(isset($result['autoloader']));
        $this->assertIsArray($result['autoloader']);
    }

    private function editorSourceApps(): array
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('site_token' => 'good', 'site' => array('name' => $this->siteName));
        $result = json_decode(json_encode($this->ops->generateAppStore()), true);
        $this->assertSame(200, $result['status']);
        $this->assertStringNotContainsString('-secret', json_encode($result), 'no key is sent');
        return $result['apps'];
    }

    private function editorSources(): array
    {
        $titles = array_map(function ($app) {
            return strtolower($app['details']['title']);
        }, $this->editorSourceApps());
        sort($titles);
        return $titles;
    }

    // a source that needs a key is its plugin's (haxtheweb/issues#3567): one
    // whose key was saved in core is listed once, before and after the move,
    // and goes away when its plugin is turned off
    public function testAMediaSourceWithASavedKeyIsListedOnceAndFollowsItsPlugin(): void
    {
        mkdir($this->haxcms->configDirectory . '/settings', 0777, true);
        file_put_contents(
            $this->settingsPath('apiKeys.json'),
            json_encode(array('youtube' => 'yt-secret', 'flickr' => 'fl-secret'))
        );
        $expected = array('flickr', 'local files', 'wikipedia', 'youtube');
        $this->assertSame($expected, $this->editorSources());
        $this->assertSame($expected, $this->editorSources());
        foreach ($this->editorSourceApps() as $app) {
            $id = strtolower($app['details']['title']);
            if ($id === 'youtube' || $id === 'flickr') {
                // its search is its plugin's own route on this site
                $this->assertMatchesRegularExpression("#^[^/]+/.*x/api/v1/plugins/$id$#", $app['connection']['url']);
                $this->assertSame('good', $app['connection']['headers']['X-HAXCMS-Site-Token']);
            }
        }
        $this->assertSame(200, HAXCMSPluginSystem::disable(null, 'youtube')['status']);
        $this->assertSame(array('flickr', 'local files', 'wikipedia'), $this->editorSources());
    }

    // ===== appStoreSearch =====

    public function testAppStoreSearchFailsWithUnsupportedProvider(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('provider' => 'not-a-real-provider');
        $result = $this->ops->appStoreSearch();
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('Unsupported app store provider', $result['__failed']['message']['message']);
    }

    public function testAppStoreSearchFailsWithMissingSiteToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array(
            'provider' => 'wikipedia',
            'siteName' => $this->siteName,
        );
        $result = $this->ops->appStoreSearch();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']['message']);
    }

    public function testAppStoreSearchHappyPathNeedsNetwork(): void
    {
        $this->markTestSkipped('appStoreSearch happy path requires a live HTTP request to an upstream provider');
    }

    // ===== helpers =====

    private function writeSkeletonFile(string $machineName, string $json): void
    {
        $dir = $this->haxcms->configDirectory . '/skeletons';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($dir . '/' . $machineName . '.json', $json);
    }
}

/**
 * Extended OperationsTestHaxcms with the extra methods this route cluster
 * calls on $GLOBALS['HAXCMS'] (generateMachineName, dispatchEvent,
 * getWCRegistryJson, appJWTConnectionSettings, siteConnectionJSON,
 * validateIAMRouteAuthorization) plus properties read by the routes
 * (coreConfigPath, systemRequestBase, protocol, domain, publishedDirectory).
 */
class OperationsSettingsTestHaxcms extends OperationsTestHaxcms
{
    public $coreConfigPath = '';
    public $systemRequestBase = 'system/api';
    public $protocol = 'https';
    public $domain = 'test.example.com';
    public $publishedDirectory = '_published';
    public $iamAllowed = true;
    public $iamStatus = 403;
    public $iamMessage = 'Access denied';
    /** @var array|null theme registry getThemes() answers; null keeps the parent's empty one */
    public $themesForTest = null;

    public function getThemes()
    {
        if (is_array($this->themesForTest)) {
            return json_decode(json_encode($this->themesForTest));
        }
        return parent::getThemes();
    }

    public function generateMachineName($name)
    {
        // Mirror HAXCMS::generateMachineName contract: filesystem-safe slug.
        $name = str_replace(chr(0), '', $name);
        $name = urldecode($name);
        $name = preg_replace('/\.{2,}/', '', $name);
        $name = str_replace(array('\\', '/'), '', $name);
        $name = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $name);
        $name = preg_replace('/[-_]{2,}/', '-', $name);
        $name = trim($name, '-_');
        $name = strtolower($name);
        if (empty($name)) {
            $name = 'default';
        }
        return $name;
    }

    public function dispatchEvent($eventName, $context)
    {
        // no-op: tests do not hook events.
        return null;
    }

    public function getWCRegistryJson($site, $base = './')
    {
        return new stdClass();
    }

    public function appJWTConnectionSettings($basePath = '/')
    {
        return array('basePath' => $basePath, 'jwt' => 'test-jwt-token');
    }

    public function siteConnectionJSON($siteToken = '', $siteName = '')
    {
        return json_encode(array(
            'details' => array(
                'title' => 'Local files',
                'icon' => 'perm-media',
                'color' => 'light-blue',
                'author' => 'HAXCMS',
                'description' => 'HAXCMS integration for HAX',
                'tags' => array('media', 'hax'),
            ),
            'connection' => array(
                'protocol' => $this->protocol,
                'url' => $this->domain . $this->basePath,
                'headers' => array('X-HAXCMS-Site-Token' => (string) $siteToken),
                'operations' => array(
                    'browse' => array(
                        'method' => 'GET',
                        'endPoint' => $this->sitesDirectory . '/' . rawurlencode((string) $siteName) . '/x/api/v1/files',
                    ),
                ),
            ),
        ));
    }

    public function validateIAMRouteAuthorization($requireAdmin = false)
    {
        return array(
            'allowed' => $this->iamAllowed,
            'status' => $this->iamStatus,
            'message' => $this->iamMessage,
        );
    }
}

/**
 * HAXCMSSite test subclass that no-ops the git/twig collaborators while
 * keeping the real manifest load + JSONOutlineSchema::save. This lets the
 * site-scoped settings routes (saveAppearanceSettings, savePlatformSettings,
 * saveEditorSettings, saveAllowedBlocks, saveSeoSettings) mutate + persist
 * against a temp fixture without a git binary or twig template tree.
 */
class OperationsSettingsTestSite extends HAXCMSSite
{
    public $gitCommits = array();
    public $rebuiltManagedFiles = false;
    public $updatedAlternateFormats = false;

    public function gitCommit($msg = 'Committed changes')
    {
        $this->gitCommits[] = $msg;
        return true;
    }

    public function rebuildManagedFiles($templates = array())
    {
        $this->rebuiltManagedFiles = true;
        return null;
    }

    public function updateAlternateFormats($format = null)
    {
        $this->updatedAlternateFormats = true;
        return null;
    }
}
