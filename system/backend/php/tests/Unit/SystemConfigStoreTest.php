<?php
use PHPUnit\Framework\TestCase;

/**
 * The system config stores on the one config adapter (haxtheweb/issues#3467):
 * the enabled theme and skeleton lists, the API keys, the localization block
 * of config.json and the one-time link store keep their files and shapes, and
 * are now written atomically, inside the system write lock, owner-only where
 * they hold secrets. Case ids match haxcms-nodejs
 * test/unit/system-config-store.test.cjs.
 */
class SystemConfigStoreTest extends TestCase
{
    private $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/haxcms-sysconfig-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    private function remove($path)
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) as $name) {
                if ($name !== '.' && $name !== '..') {
                    $this->remove($path . '/' . $name);
                }
            }
            @rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            @unlink($path);
        }
    }

    private function haxcms()
    {
        return new SystemConfigStoreFakeHaxcms($this->root);
    }

    private function tempFiles($dir)
    {
        if (!is_dir($dir)) {
            return array();
        }
        return array_values(array_filter(scandir($dir), function ($name) {
            return substr($name, -4) === '.tmp';
        }));
    }

    public function testSysCfg01EnabledThemeListKeepsItsFileAndShape(): void
    {
        $haxcms = $this->haxcms();
        HAXCMSThemeSettingsService::writeEnabledThemeMap($haxcms, array('theme-b' => false, 'theme-a' => true));
        $file = $this->root . '/settings/enabledThemes.json';
        // the bytes haxcms-nodejs writes: two-space JSON and one newline
        $this->assertSame(
            "{\n  \"enabledThemes\": {\n    \"theme-a\": true,\n    \"theme-b\": false\n  }\n}\n",
            file_get_contents($file)
        );
        $this->assertSame(array('theme-a' => true, 'theme-b' => false), HAXCMSThemeSettingsService::readEnabledThemeMap($haxcms));
        $this->assertSame(array(), $this->tempFiles(dirname($file)));
    }

    public function testSysCfg02EnabledSkeletonListKeepsItsFileAndShape(): void
    {
        $haxcms = $this->haxcms();
        HAXCMSSkeletonSettingsService::writeEnabledSkeletonMap($haxcms, array('skel-a' => true));
        $file = $this->root . '/settings/enabledSkeletons.json';
        $this->assertSame(array('enabledSkeletons' => array('skel-a' => true)), json_decode(file_get_contents($file), true));
        $this->assertSame(array('skel-a' => true), HAXCMSSkeletonSettingsService::readEnabledSkeletonMap($haxcms));
        // an empty list stays a JSON object
        HAXCMSSkeletonSettingsService::writeEnabledSkeletonMap($haxcms, array());
        $this->assertSame("{\n  \"enabledSkeletons\": {}\n}\n", file_get_contents($file));
    }

    public function testSysCfg03OlderAndBrokenEnabledListsStillReadLeniently(): void
    {
        $haxcms = $this->haxcms();
        mkdir($this->root . '/settings', 0777, true);
        file_put_contents($this->root . '/settings/enabledThemes.json', '["theme-a"]');
        $this->assertSame(array('theme-a' => true), HAXCMSThemeSettingsService::readEnabledThemeMap($haxcms));
        file_put_contents($this->root . '/settings/enabledSkeletons.json', '{not json');
        $this->assertSame(array(), HAXCMSSkeletonSettingsService::readEnabledSkeletonMap($haxcms));
        unlink($this->root . '/settings/enabledThemes.json');
        $this->assertSame(array(), HAXCMSThemeSettingsService::readEnabledThemeMap($haxcms));
    }

    public function testSysCfg04ApiKeysAreASecretStoreNoEntityRouteLists(): void
    {
        $haxcms = $this->haxcms();
        $file = HAXCMSAPIKeysService::getAPIKeysFilePath($haxcms);
        mkdir(dirname($file), 0777, true);
        file_put_contents($file, json_encode(array('youtube' => ' yt ')));
        $keys = HAXCMSAPIKeysService::readAPIKeys($haxcms);
        $this->assertSame('yt', $keys['youtube']);
        $registry = new EntityRegistry();
        $definition = $registry->getDefinition('secret-config');
        $this->assertSame('internal', $definition->getAuth());
        $storage = $definition->getStorageBlock();
        $this->assertTrue($storage['secret']);
        if (DIRECTORY_SEPARATOR === '/') {
            // owner-only, also over a file that had looser bits
            chmod($file, 0644);
            HAXCMSAPIKeysService::writeAPIKeys($haxcms, array('youtube' => 'k1'));
            clearstatcache();
            $this->assertSame(0600, fileperms($file) & 0777);
            $this->assertSame('k1', json_decode(file_get_contents($file), true)['youtube']);
            $this->assertSame(array(), $this->tempFiles(dirname($file)));
        }
    }

    public function testSysCfg05LocalizationKeepsEveryOtherConfigKeyAtomically(): void
    {
        $haxcms = $this->haxcms();
        $file = $this->root . '/config.json';
        file_put_contents($file, json_encode(array('deploymentProfile' => 'single-site', 'other' => array('a' => 1))));
        $saved = HAXCMSLocalizationSettingsService::writeLocalizationSettings($haxcms, array('defaultLanguage' => 'es'));
        $this->assertSame('es', $saved['defaultLanguage']);
        $config = json_decode(file_get_contents($file), true);
        $this->assertSame('single-site', $config['deploymentProfile']);
        $this->assertSame(array('a' => 1), $config['other']);
        $this->assertSame('es', $config['localization']['defaultLanguage']);
        $this->assertSame(array(), $this->tempFiles($this->root));
    }

    public function testSysCfg06AConfigJsonThatDoesNotParseIsNeverWrittenOver(): void
    {
        $haxcms = $this->haxcms();
        $file = $this->root . '/config.json';
        file_put_contents($file, '{broken');
        $threw = false;
        try {
            HAXCMSLocalizationSettingsService::writeLocalizationSettings($haxcms, array('defaultLanguage' => 'es'));
        } catch (Exception $e) {
            $threw = true;
        }
        $this->assertTrue($threw);
        $this->assertSame('{broken', file_get_contents($file));
    }
}

class SystemConfigStoreFakeHaxcms
{
    public $configDirectory = '';

    public function __construct($configDirectory)
    {
        $this->configDirectory = $configDirectory;
    }

    public function generateMachineName($name)
    {
        return strtolower(preg_replace('/[^a-zA-Z0-9-]+/', '-', (string) $name));
    }
}
