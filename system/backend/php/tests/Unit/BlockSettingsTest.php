<?php
use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/../../lib/HAXCMSBlockSettings.php';

/**
 * HAXCMSBlockSettings: which blocks the editor offers across the install
 * (haxtheweb/issues#2818). Parity: haxcms-nodejs test/unit/block-settings.test.cjs.
 */
class BlockSettingsTest extends TestCase
{
    private $dirs = array();

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            @unlink($dir . '/settings/enabledBlocks.json');
            @rmdir($dir . '/settings');
            @rmdir($dir);
        }
    }

    private function haxcms($autoloader = null)
    {
        $dir = sys_get_temp_dir() . '/block-settings-' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $this->dirs[] = $dir;
        $h = new stdClass();
        $h->configDirectory = $dir;
        $h->config = new stdClass();
        if ($autoloader !== null) {
            $h->config->appStore = new stdClass();
            $h->config->appStore->autoloader = $autoloader;
        }
        return $h;
    }

    private function file($h)
    {
        return $h->configDirectory . '/settings/enabledBlocks.json';
    }

    public function testAvailableBlocksAreConfigsThenTheShippedOnesItLeavesOut(): void
    {
        $h = $this->haxcms((object) array('my-widget' => './custom/my-widget.js'));
        $available = HAXCMSBlockSettings::availableBlocks($h);
        $this->assertSame('my-widget', array_keys($available)[0]);
        $this->assertSame('./custom/my-widget.js', $available['my-widget']);
        $this->assertSame('@haxtheweb/video-player/video-player.js', $available['video-player']);
    }

    public function testConfigKeepsItsOwnImportForAShippedTag(): void
    {
        $h = $this->haxcms((object) array('video-player' => './custom/my-video.js'));
        $this->assertSame('./custom/my-video.js', HAXCMSBlockSettings::availableBlocks($h)['video-player']);
    }

    public function testWithNothingSavedTheEditorGetsConfigsAutoloaderAsItIs(): void
    {
        $list = (object) array('grid-plate' => '@haxtheweb/grid-plate/grid-plate.js');
        $h = $this->haxcms($list);
        $this->assertNull(HAXCMSBlockSettings::readEnabledBlocks($h));
        $this->assertSame($list, HAXCMSBlockSettings::editorAutoloader($h));
        $this->assertSame(array('grid-plate'), HAXCMSBlockSettings::effectiveEnabledBlocks($h));
    }

    public function testASavedChoiceIsAConfigDocumentAndFiltersTheEditor(): void
    {
        $h = $this->haxcms((object) array('grid-plate' => '@haxtheweb/grid-plate/grid-plate.js'));
        $saved = HAXCMSBlockSettings::saveEnabledBlocks($h, array('video-player', 'Grid-Plate', 'grid-plate'));
        $this->assertSame(array('grid-plate', 'video-player'), $saved);
        $this->assertSame(
            array('enabled' => array('grid-plate', 'video-player')),
            json_decode(file_get_contents($this->file($h)), true)
        );
        $this->assertEquals((object) array(
            'grid-plate' => '@haxtheweb/grid-plate/grid-plate.js',
            'video-player' => '@haxtheweb/video-player/video-player.js',
        ), HAXCMSBlockSettings::editorAutoloader($h));
    }

    public function testAnAutoloaderOfBareTagsStaysAList(): void
    {
        $h = $this->haxcms(array('grid-plate', 'my-widget'));
        HAXCMSBlockSettings::saveEnabledBlocks($h, array('my-widget'));
        $this->assertSame(array('my-widget'), HAXCMSBlockSettings::editorAutoloader($h));
    }

    public function testRefusalsWriteNothing(): void
    {
        $h = $this->haxcms(array('grid-plate'));
        $cases = array(
            array(array('no-such-block'), 'unknown-block'),
            array(array(), 'no-blocks'),
            array(array('../etc/passwd'), 'invalid-blocks'),
            array(array(42), 'invalid-blocks'),
            array('grid-plate', 'invalid-blocks'),
        );
        foreach ($cases as $case) {
            try {
                HAXCMSBlockSettings::saveEnabledBlocks($h, $case[0]);
                $this->fail('saved ' . json_encode($case[0]));
            } catch (HAXCMSBlockSettingsException $e) {
                $this->assertSame($case[1], $e->reason, json_encode($case[0]));
                $this->assertSame(400, $e->status);
            }
        }
        $this->assertFileDoesNotExist($this->file($h));
    }

    public function testNullRemovesTheChoice(): void
    {
        $h = $this->haxcms(array('grid-plate'));
        HAXCMSBlockSettings::saveEnabledBlocks($h, array('grid-plate'));
        $this->assertNull(HAXCMSBlockSettings::saveEnabledBlocks($h, null));
        $this->assertFileDoesNotExist($this->file($h));
        $this->assertSame(array('grid-plate'), HAXCMSBlockSettings::editorAutoloader($h));
    }

    public function testAnOlderBareArrayFileIsReadAndAnEmptyOrBrokenOneCountsAsNone(): void
    {
        $h = $this->haxcms(array('grid-plate', 'my-widget'));
        @mkdir($h->configDirectory . '/settings', 0777, true);
        file_put_contents($this->file($h), json_encode(array('My-Widget')));
        $this->assertSame(array('my-widget'), HAXCMSBlockSettings::readEnabledBlocks($h));
        file_put_contents($this->file($h), json_encode(array('enabled' => array())));
        $this->assertNull(HAXCMSBlockSettings::readEnabledBlocks($h));
        file_put_contents($this->file($h), '{not json');
        $this->assertNull(HAXCMSBlockSettings::readEnabledBlocks($h));
    }
}
