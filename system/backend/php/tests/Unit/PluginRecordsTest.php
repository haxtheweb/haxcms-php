<?php
/**
 * Plugin records on the plugin entity (haxtheweb/issues#3465 Phase 1B): lib/plugins/HAXCMSPluginRecords.php.
 * Mirrors haxcms-nodejs test/unit/plugin-records.test.cjs; the same cases, the same ids.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/plugins/HAXCMSPluginRecords.php';

class PluginRecordsTest extends TestCase
{
    private $tmp = [];

    protected function tearDown(): void
    {
        foreach ($this->tmp as $dir) {
            $this->removeTree($dir);
        }
        $this->tmp = [];
    }

    private function removeTree($dir)
    {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $name) {
            $this->removeTree("$dir/$name");
        }
        @rmdir($dir);
    }

    private function setupRoot()
    {
        $root = sys_get_temp_dir() . '/plugin-records-' . bin2hex(random_bytes(6));
        mkdir("$root/_config", 0775, true);
        mkdir("$root/_sites/one", 0775, true);
        $this->tmp[] = $root;
        return [
            'configDir' => "$root/_config",
            'site' => ['siteDirectory' => "$root/_sites/one", 'id' => '0d2f5a52-8a0b-4cb7-9d1e-7d1d7f0c2a11'],
        ];
    }

    public function testPR01EnableWritesOneRecordAtSystemScope(): void
    {
        $r = $this->setupRoot();
        HAXCMSPluginRecords::markEnabled($r['configDir'], null, 'logging', ['version' => '1.2.0', 'by' => 'admin']);
        $doc = json_decode(file_get_contents($r['configDir'] . '/plugins/logging.json'), true);
        $this->assertTrue($doc['enabled']);
        $this->assertSame('1.2.0', $doc['version']);
        $this->assertSame('admin', $doc['by']);
        $this->assertNotFalse(strtotime($doc['enabledAt']));
        $this->assertSame(['logging'], HAXCMSPluginRecords::enabledIds($r['configDir'], null));
    }

    public function testPR02ASitesRecordIsPrivate(): void
    {
        $r = $this->setupRoot();
        HAXCMSPluginRecords::markEnabled($r['configDir'], $r['site'], 'poll', ['version' => '1.0.0']);
        $this->assertFileExists($r['configDir'] . '/siteData/' . $r['site']['id'] . '/plugins/poll.json');
        $this->assertDirectoryDoesNotExist($r['site']['siteDirectory'] . '/_config');
        $this->assertSame(['poll'], HAXCMSPluginRecords::enabledIds($r['configDir'], $r['site']));
        $this->assertSame([], HAXCMSPluginRecords::enabledIds($r['configDir'], null));
    }

    public function testPR03EnablingOnePluginNeverRewritesAnothersRecord(): void
    {
        $r = $this->setupRoot();
        HAXCMSPluginRecords::markEnabled($r['configDir'], null, 'alpha', ['version' => '1']);
        $file = $r['configDir'] . '/plugins/alpha.json';
        $before = file_get_contents($file);
        clearstatcache();
        $mtime = filemtime($file);
        $inode = fileinode($file);
        HAXCMSPluginRecords::markEnabled($r['configDir'], null, 'beta', ['version' => '1']);
        clearstatcache();
        $this->assertSame($before, file_get_contents($file));
        $this->assertSame($mtime, filemtime($file));
        $this->assertSame($inode, fileinode($file));
        $this->assertSame(['alpha', 'beta'], HAXCMSPluginRecords::enabledIds($r['configDir'], null));
    }

    public function testPR04DisableKeepsTheSettings(): void
    {
        $r = $this->setupRoot();
        HAXCMSPluginRecords::markEnabled($r['configDir'], null, 'logging', ['version' => '1']);
        HAXCMSPluginRecords::saveSettings($r['configDir'], null, 'logging', ['level' => 'warn']);
        HAXCMSPluginRecords::markDisabled($r['configDir'], null, 'logging');
        $this->assertSame(['enabled' => false, 'settings' => ['level' => 'warn']], HAXCMSPluginRecords::read($r['configDir'], null, 'logging'));
        $this->assertSame([], HAXCMSPluginRecords::enabledIds($r['configDir'], null));
        HAXCMSPluginRecords::markEnabled($r['configDir'], null, 'logging', ['version' => '1']);
        $this->assertSame(['level' => 'warn'], HAXCMSPluginRecords::settingsOf($r['configDir'], null, 'logging'));
    }

    public function testPR05SettingsWithoutAnEnableAreNotEnabled(): void
    {
        $r = $this->setupRoot();
        HAXCMSPluginRecords::saveSettings($r['configDir'], $r['site'], 'poll', ['question' => 'Why?']);
        $this->assertSame(['settings' => ['question' => 'Why?']], HAXCMSPluginRecords::read($r['configDir'], $r['site'], 'poll'));
        $this->assertSame([], HAXCMSPluginRecords::enabledIds($r['configDir'], $r['site']));
        HAXCMSPluginRecords::saveSettings($r['configDir'], $r['site'], 'poll', []);
        $this->assertSame([], HAXCMSPluginRecords::read($r['configDir'], $r['site'], 'poll'));
        $this->assertSame("{}\n", file_get_contents($r['configDir'] . '/siteData/' . $r['site']['id'] . '/plugins/poll.json'));
    }

    public function testPR06ARecordThatIsNotThePluginRecordShapeIsRefused(): void
    {
        $r = $this->setupRoot();
        HAXCMSPluginRecords::markEnabled($r['configDir'], null, 'logging', ['version' => '1']);
        $file = $r['configDir'] . '/plugins/logging.json';
        $before = file_get_contents($file);
        try {
            HAXCMSPluginRecords::saveSettings($r['configDir'], null, 'logging', 'not an object');
            $this->fail('a string was accepted as settings');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('object', $e->getMessage());
        }
        try {
            HAXCMSPluginRecords::markEnabled($r['configDir'], null, 'logging', ['version' => str_repeat('x', 65)]);
            $this->fail('a version longer than the value schema allows was written');
        } catch (ConfigStorageException $e) {
            $this->assertSame('invalid-document', $e->errorCode ?? 'invalid-document');
        }
        $this->assertSame($before, file_get_contents($file));
    }

    public function testPR07IdsThatAreNotMachineNamesReachNothing(): void
    {
        $r = $this->setupRoot();
        $this->assertNull(HAXCMSPluginRecords::read($r['configDir'], null, '../etc'));
        $this->assertNull(HAXCMSPluginRecords::secretsFile($r['configDir'], null, '../etc'));
        foreach (['../etc', 'Logging'] as $bad) {
            try {
                HAXCMSPluginRecords::markEnabled($r['configDir'], null, $bad);
                $this->fail("\"$bad\" was accepted as a plugin id");
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString('machine name', $e->getMessage());
            }
        }
    }

    public function testPR08ASiteIdClaimedByAnotherSiteFolderReachesNoRecords(): void
    {
        $r = $this->setupRoot();
        HAXCMSPluginRecords::markEnabled($r['configDir'], $r['site'], 'poll', ['version' => '1']);
        $twinDirectory = dirname($r['site']['siteDirectory']) . '/twin';
        mkdir($twinDirectory, 0775, true);
        $twin = ['siteDirectory' => $twinDirectory, 'id' => $r['site']['id']];
        $this->assertSame([], HAXCMSPluginRecords::enabledIds($r['configDir'], $twin));
        $this->assertNull(HAXCMSPluginRecords::read($r['configDir'], $twin, 'poll'));
        $this->assertNull(HAXCMSPluginRecords::secretsFile($r['configDir'], $twin, 'poll'));
        $this->assertNull(HAXCMSPluginRecords::siteDataDirectory($r['configDir'], $twin));
        $this->expectException(Throwable::class);
        HAXCMSPluginRecords::markEnabled($r['configDir'], $twin, 'poll');
    }

    public function testPR09SecretsAreNeverPartOfARecord(): void
    {
        $r = $this->setupRoot();
        $this->assertSame($r['configDir'] . '/plugins/secrets/stripe.json', HAXCMSPluginRecords::secretsFile($r['configDir'], null, 'stripe'));
        $this->assertSame(
            $r['configDir'] . '/siteData/' . $r['site']['id'] . '/plugins/stripe.secrets.json',
            HAXCMSPluginRecords::secretsFile($r['configDir'], $r['site'], 'stripe')
        );
    }

    public function testPR10FilesInTheRecordsFolderThatAreNotRecordsAreNotListed(): void
    {
        $r = $this->setupRoot();
        $dir = $r['configDir'] . '/plugins';
        mkdir("$dir/secrets", 0775, true);
        file_put_contents("$dir/plugins.yaml", "version: 1\n");
        file_put_contents("$dir/.rate.json", '{}');
        file_put_contents("$dir/secrets/x.json", '{}');
        HAXCMSPluginRecords::markEnabled($r['configDir'], null, 'logging', ['version' => '1']);
        $this->assertSame(['logging'], array_keys(HAXCMSPluginRecords::all($r['configDir'], null)));
    }

    public function testPR11ARecordKeepsItsEnableChoicesUntilDisabled(): void
    {
        $r = $this->setupRoot();
        $configDir = $r['configDir'];
        $site = $r['site'];
        HAXCMSPluginRecords::markEnabled($configDir, $site, 'remix-button', array('version' => '0.1.0', 'options' => array('region' => 'footerSecondary')));
        $this->assertSame(array('region' => 'footerSecondary'), HAXCMSPluginRecords::optionsOf($configDir, $site, 'remix-button'));
        HAXCMSPluginRecords::saveSettings($configDir, $site, 'remix-button', array('a' => 'b'));
        HAXCMSPluginRecords::markDisabled($configDir, $site, 'remix-button');
        $this->assertNull(HAXCMSPluginRecords::optionsOf($configDir, $site, 'remix-button'));
        $this->assertSame(array('a' => 'b'), HAXCMSPluginRecords::settingsOf($configDir, $site, 'remix-button'));
        // enabled again with no choices: none on the record
        HAXCMSPluginRecords::markEnabled($configDir, $site, 'remix-button', array('version' => '0.1.0'));
        $this->assertNull(HAXCMSPluginRecords::optionsOf($configDir, $site, 'remix-button'));
    }
}
