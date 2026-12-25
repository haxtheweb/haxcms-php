<?php
use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/../../lib/HAXCMSMediaSourcePlugins.php';

/**
 * The media sources that need a key are plugins (haxtheweb/issues#3567): a
 * key saved in core moves to its plugin, which is turned on for every site.
 * Twin of haxcms-nodejs test/unit/media-source-plugins.test.cjs. What the
 * editor lists is in OperationsSettingsTest.
 */
class MediaSourcePluginsTest extends TestCase
{
    const ALL = array('youtube', 'vimeo', 'giphy', 'unsplash', 'flickr');
    private $root;
    private $dir;
    private $haxcms;
    private $saved;
    private $pluginsEnv;

    protected function setUp(): void
    {
        $this->saved = $GLOBALS['HAXCMS'] ?? null;
        $this->pluginsEnv = getenv('HAXCMS_PLUGINS');
        $this->root = sys_get_temp_dir() . '/haxcms-media-sources-' . bin2hex(random_bytes(6));
        $this->dir = $this->root . '/_config';
        mkdir($this->dir . '/settings', 0777, true);
        $this->haxcms = new stdClass();
        $this->haxcms->configDirectory = $this->dir;
        $this->haxcms->config = new stdClass();
        $GLOBALS['HAXCMS'] = $this->haxcms;
        HAXCMSPluginSystem::configure(array('root' => $this->root, 'configDirectory' => $this->dir));
    }

    protected function tearDown(): void
    {
        putenv($this->pluginsEnv === false ? 'HAXCMS_PLUGINS' : 'HAXCMS_PLUGINS=' . $this->pluginsEnv);
        HAXCMSPluginSystem::configure(array());
        $GLOBALS['HAXCMS'] = $this->saved;
        $this->remove($this->root);
    }

    private function remove($path)
    {
        if (is_dir($path) && !is_link($path)) {
            @chmod($path, 0700);
            foreach (array_diff(scandir($path), array('.', '..')) as $name) {
                $this->remove($path . '/' . $name);
            }
            @rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            @unlink($path);
        }
    }

    private function saveInCore(array $keys)
    {
        file_put_contents($this->dir . '/settings/apiKeys.json', json_encode($keys));
    }

    private function json($file)
    {
        return is_file($this->dir . '/' . $file) ? json_decode(file_get_contents($this->dir . '/' . $file), true) : array();
    }

    private function record($id)
    {
        return $this->json("plugins/$id.json");
    }

    private function key($id)
    {
        return $this->json("plugins/secrets/$id.json")['apiKey'] ?? null;
    }

    private function coreKeys()
    {
        return $this->json('settings/apiKeys.json');
    }

    private function move()
    {
        return HAXCMSMediaSourcePlugins::moveSavedKeys($this->haxcms);
    }

    public function testEverySavedKeyMovesToItsPluginWhichIsTurnedOn(): void
    {
        $file = array('anthropic' => 'ant-secret');
        foreach (self::ALL as $id) {
            $file[$id] = "$id-secret";
        }
        $this->saveInCore($file);
        $this->assertSame(array(), $this->move());
        foreach (self::ALL as $id) {
            $this->assertTrue($this->record($id)['enabled'], $id);
            $this->assertSame("$id-secret", $this->key($id), $id);
            $this->assertStringNotContainsString('-secret', json_encode($this->record($id)), $id);
            $this->assertSame('', $this->coreKeys()[$id], $id);
            $this->assertSame('active', HAXCMSPluginSystem::systemHost()->get($id)->status, $id);
        }
        $this->assertSame('ant-secret', $this->coreKeys()['anthropic']);
        $this->assertSame(0600, fileperms($this->dir . '/plugins/secrets/youtube.json') & 0777);
    }

    public function testWithNoKeySavedNothingIsTurnedOn(): void
    {
        $this->assertSame(array(), $this->move());
        $this->assertSame(array(), $this->record('youtube'));
    }

    public function testTurningThePluginOffItStaysOff(): void
    {
        $this->saveInCore(array('youtube' => 'yt-secret'));
        $this->move();
        $this->assertSame(200, HAXCMSPluginSystem::disable(null, 'youtube')['status']);
        $this->assertSame(array(), $this->move());
        $this->assertFalse($this->record('youtube')['enabled']);
    }

    public function testAKeyInConfigJsonMovesOnceAndConfigJsonIsLeftAlone(): void
    {
        $this->haxcms->config->appStore = (object) array('apiKeys' => (object) array('vimeo' => 'vm-secret'));
        $this->move();
        $this->assertSame('vm-secret', $this->key('vimeo'));
        $this->assertSame('vm-secret', $this->haxcms->config->appStore->apiKeys->vimeo);
        HAXCMSPluginSystem::saveSettings(null, 'vimeo', array('apiKey' => 'new-secret'));
        $this->move();
        $this->assertSame('new-secret', $this->key('vimeo'));
        HAXCMSPluginSystem::disable(null, 'vimeo');
        $this->move();
        $this->assertFalse($this->record('vimeo')['enabled']);
    }

    public function testAPluginAlreadyTurnedOffStaysOffAndGetsTheKeyWhenTurnedOn(): void
    {
        HAXCMSPluginSystem::enable(null, 'giphy');
        HAXCMSPluginSystem::disable(null, 'giphy');
        $this->saveInCore(array('giphy' => 'gp-secret'));
        $this->assertSame(array(), $this->move());
        $this->assertFalse($this->record('giphy')['enabled']);
        $this->assertSame('gp-secret', $this->coreKeys()['giphy']);
        HAXCMSPluginSystem::enable(null, 'giphy');
        $this->assertSame(array(), $this->move());
        $this->assertSame('gp-secret', $this->key('giphy'));
        $this->assertSame('', $this->coreKeys()['giphy']);
    }

    public function testAKeyThePluginAlreadyHasIsKept(): void
    {
        HAXCMSPluginSystem::enable(null, 'youtube');
        HAXCMSPluginSystem::saveSettings(null, 'youtube', array('apiKey' => 'own-secret'));
        $this->saveInCore(array('youtube' => 'old-secret'));
        $this->move();
        $this->assertSame('own-secret', $this->key('youtube'));
        $this->assertSame('', $this->coreKeys()['youtube']);
    }

    public function testABlockedPluginIsNotTurnedOnAndCoreDoesNotOfferIt(): void
    {
        $this->saveInCore(array('youtube' => 'yt-secret'));
        mkdir($this->dir . '/plugins', 0777, true);
        file_put_contents($this->dir . '/plugins/plugins.yaml', "version: 1\nblocked: [youtube]\n");
        HAXCMSPluginSystem::reset();
        $this->assertSame(array(), $this->move());
        $this->assertSame(array(), $this->record('youtube'));
        $this->assertSame('yt-secret', $this->coreKeys()['youtube']);
    }

    public function testOnHaxiamEverythingStaysAsItWas(): void
    {
        $file = array('youtube' => 'yt-secret');
        foreach (array(array('iam' => true), array('deploymentProfile' => 'haxiam-managed')) as $config) {
            $this->saveInCore($file);
            $this->haxcms->config = (object) $config;
            $this->assertSame(self::ALL, $this->move());
            $this->assertSame($file, $this->coreKeys());
            $this->assertSame(array(), $this->record('youtube'));
            $this->assertSame('yt-secret', HAXCMSMediaSourcePlugins::readSettingsKeys($this->haxcms)['youtube']);
            $saved = HAXCMSMediaSourcePlugins::saveSettingsKeys($this->haxcms, array('youtube' => 'two-secret'));
            $this->assertSame('two-secret', $saved['youtube']);
            $this->assertSame('two-secret', $this->coreKeys()['youtube']);
        }
    }

    public function testWithPluginsSwitchedOffEverythingStaysAsItWas(): void
    {
        $this->saveInCore(array('youtube' => 'yt-secret'));
        putenv('HAXCMS_PLUGINS=off');
        $this->assertSame(self::ALL, $this->move());
        $this->assertSame('yt-secret', $this->coreKeys()['youtube']);
    }

    public function testWhenAMoveFailsCoreGoesOnOfferingTheSourceAndTriesAgain(): void
    {
        $this->saveInCore(array('youtube' => 'yt-secret'));
        // a file where the secrets folder has to go
        mkdir($this->dir . '/plugins', 0777, true);
        file_put_contents($this->dir . '/plugins/secrets', '');
        $log = $this->root . '/error.log';
        $was = ini_set('error_log', $log);
        set_error_handler(function () {
            return true;
        });
        try {
            $this->assertSame(array('youtube'), $this->move());
        } finally {
            restore_error_handler();
            ini_set('error_log', (string) $was);
        }
        $this->assertSame('yt-secret', $this->coreKeys()['youtube']);
        $this->assertStringContainsString('youtube', file_get_contents($log));
        $this->assertStringNotContainsString('yt-secret', file_get_contents($log));
        unlink($this->dir . '/plugins/secrets');
        HAXCMSPluginSystem::reset();
        $this->assertSame(array(), $this->move());
        $this->assertSame('yt-secret', $this->key('youtube'));
    }

    public function testTheApiKeysScreenLeavesOutPluginKeysAndNeverSendsOne(): void
    {
        $this->saveInCore(array('youtube' => 'yt-secret', 'anthropic' => 'ant-key'));
        $this->assertSame(array('anthropic' => 'ant-key'), HAXCMSMediaSourcePlugins::readSettingsKeys($this->haxcms));
    }

    public function testAKeyTypedOnTheApiKeysScreenGoesToThePlugin(): void
    {
        $this->saveInCore(array('youtube' => 'yt-secret'));
        $saved = HAXCMSMediaSourcePlugins::saveSettingsKeys(
            $this->haxcms,
            array('youtube' => '', 'giphy' => 'gp-secret', 'anthropic' => 'a')
        );
        $this->assertSame(array('anthropic' => 'a'), $saved);
        $this->assertSame('gp-secret', $this->key('giphy'));
        $this->assertTrue($this->record('giphy')['enabled']);
        // an empty field is not a request to forget the plugin's key
        $this->assertSame('yt-secret', $this->key('youtube'));
        $this->assertTrue($this->record('youtube')['enabled']);
        $this->assertSame('', $this->coreKeys()['giphy']);
        $this->assertSame('a', $this->coreKeys()['anthropic']);
    }

    public function testRemoveApiKeysLeavesTheOtherKeysAndDoesNotCreateAFile(): void
    {
        HAXCMSAPIKeysService::removeAPIKeys($this->haxcms, array('youtube'));
        $this->assertFileDoesNotExist($this->dir . '/settings/apiKeys.json');
        HAXCMSAPIKeysService::writeAPIKeys($this->haxcms, array('youtube' => 'a', 'vimeo' => 'b'));
        HAXCMSAPIKeysService::removeAPIKeys($this->haxcms, array('youtube'));
        $this->assertSame('', $this->coreKeys()['youtube']);
        $this->assertSame('b', $this->coreKeys()['vimeo']);
    }
}
