<?php
/**
 * Kits carry site config (haxtheweb/issues#3465 Phase 4): the KIT-* cases in
 * tests/conformance/entities/kits.json, this repo's copy of
 * https://github.com/haxtheweb/json-outline-schema/blob/master/conformance/entities/kits.json
 * haxcms-nodejs runs the same cases (test/unit/entity-conformance.test.cjs).
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/KitConfig.php';

class KitConfigConformanceTest extends TestCase
{
    private $base;

    protected function tearDown(): void
    {
        if ($this->base && is_dir($this->base)) {
            self::rrmdir($this->base);
        }
        $this->base = null;
    }

    private static function rrmdir($dir)
    {
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                self::rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private static function doc()
    {
        return json_decode(file_get_contents(__DIR__ . '/../conformance/entities/kits.json'), true);
    }

    public static function kitCases()
    {
        $out = array();
        foreach (self::doc()['cases'] as $case) {
            $out[$case['id'] . ' ' . $case['title']] = array($case);
        }
        return $out;
    }

    private function storage($site, $system, $type)
    {
        $registry = new EntityRegistry($site);
        return new JosIndexStorage($registry->getDefinition($type), array('site' => $site, 'systemDirectory' => $system));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('kitCases')]
    public function testKits($case)
    {
        $this->base = sys_get_temp_dir() . '/hax-kits-' . bin2hex(random_bytes(6));
        $siteDirectory = $this->base . '/sites/demo';
        $system = $this->base . '/_config';
        mkdir($siteDirectory, 0777, true);
        mkdir($system, 0777, true);
        $site = new stdClass();
        $site->siteDirectory = $siteDirectory;
        $site->manifest = new stdClass();
        $site->manifest->id = '3c2f6a1e-8b7d-4e55-9f0a-5d1b2c3e4f60';
        $site->manifest->metadata = new stdClass();
        $context = array('systemDirectory' => $system);
        if ($case['kind'] === 'collect') {
            $site->manifest->metadata->theme = (object) array('element' => $case['site']['theme']);
            foreach ($case['site']['regions'] as $r) {
                $this->storage($site, $system, 'region')->put($r, array('scope' => 'site'));
            }
            foreach ($case['site']['templates'] as $r) {
                $this->storage($site, $system, 'template')->put($r, array('scope' => 'site'));
            }
            foreach ($case['site']['userTemplates'] as $r) {
                $this->storage($site, $system, 'template')->put($r, array('scope' => 'user'));
            }
            foreach ($case['site']['themeSettings'] as $element => $saved) {
                @mkdir($siteDirectory . '/_config/themes', 0777, true);
                file_put_contents($siteDirectory . '/_config/themes/' . $element . '.json', json_encode($saved));
            }
            // compare as JSON, the way both backends write it
            $this->assertEquals(
                json_decode(json_encode($case['expect']['config'])),
                json_decode(json_encode(KitConfig::collect($site, $context)))
            );
            return;
        }
        $theme = array('element' => $case['site']['theme'], 'path' => './custom/build/custom.es6.js');
        if ($case['site']['form'] !== null) {
            $theme['settings'] = 'custom/theme-settings.json';
            mkdir($siteDirectory . '/custom', 0777, true);
            file_put_contents($siteDirectory . '/custom/theme-settings.json', json_encode($case['site']['form']));
            file_put_contents($siteDirectory . '/custom/settings.defaults.json', json_encode($case['site']['defaults']));
        }
        $site->manifest->metadata->theme = json_decode(json_encode($theme));
        $site->manifest->items = array_map(function ($id) {
            return (object) array('id' => $id);
        }, $case['site']['pages']);
        $warnings = KitConfig::apply($site, $case['config'], array('systemDirectory' => $system, 'themes' => new stdClass()));
        $this->assertSame($case['expect']['warnings'], $warnings);
        $ids = function ($type) use ($site, $system) {
            return array_map(function ($i) {
                return $i['id'];
            }, $this->storage($site, $system, $type)->readIndex('site'));
        };
        $this->assertSame($case['expect']['regions'], $ids('region'));
        $this->assertSame($case['expect']['templates'], $ids('template'));
        if (isset($case['expect']['contentExcludes'])) {
            foreach ($case['expect']['contentExcludes'] as $id => $text) {
                $record = $this->storage($site, $system, 'template')->get($id, array('scope' => 'site'));
                if ($record === null) {
                    $record = $this->storage($site, $system, 'region')->get($id, array('scope' => 'site'));
                }
                $this->assertStringNotContainsString($text, $record['content']);
            }
        }
        $saved = ThemeSettingsForm::storageFor($site, $context)->read($case['site']['theme']);
        $this->assertEquals($case['expect']['themeSettings'], $saved === null ? null : $saved['values']);
    }
}
