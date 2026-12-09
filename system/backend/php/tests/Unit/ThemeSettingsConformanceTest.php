<?php
/**
 * Theme settings conformance (haxtheweb/issues#3467): the THS-* cases in
 * tests/conformance/entities/theme-settings.json, this repo's copy of
 * https://github.com/haxtheweb/json-outline-schema/blob/master/conformance/entities/theme-settings.json
 * haxcms-nodejs runs the same cases (test/unit/entity-conformance.test.cjs).
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/ThemeSettingsForm.php';

class ThemeSettingsConformanceTest extends TestCase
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
        return json_decode(file_get_contents(__DIR__ . '/../conformance/entities/theme-settings.json'), true);
    }

    // {"$repeat": s, "times": n} is s repeated n times
    private static function expand($value)
    {
        if (is_array($value)) {
            if (isset($value['$repeat']) && is_string($value['$repeat'])) {
                return str_repeat($value['$repeat'], $value['times']);
            }
            return array_map(array('ThemeSettingsConformanceTest', 'expand'), $value);
        }
        return $value;
    }

    public static function themeSettingsCases()
    {
        $out = array();
        foreach (self::doc()['cases'] as $case) {
            $out[$case['id'] . ' ' . $case['title']] = array($case);
        }
        return $out;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('themeSettingsCases')]
    public function testThemeSettings($case)
    {
        $doc = self::doc();
        $fields = ThemeSettingsForm::keptFields($doc['form']);
        if ($case['kind'] === 'form') {
            $this->assertSame($case['expect']['properties'], array_map(function ($f) {
                return $f['property'];
            }, $fields));
            return;
        }
        if ($case['kind'] === 'schema') {
            $this->assertEquals($case['expect']['valueSchema'], ThemeSettingsForm::valueSchema($fields));
            return;
        }
        if ($case['kind'] === 'location') {
            $where = ThemeSettingsForm::formLocation($case['registry'], $case['site']);
            $this->assertSame(!empty($case['expect']['none']) ? null : $case['expect'], $where);
            return;
        }
        $this->base = sys_get_temp_dir() . '/hax-theme-settings-' . bin2hex(random_bytes(6));
        $siteDirectory = $this->base . '/sites/demo';
        mkdir($siteDirectory, 0777, true);
        mkdir($this->base . '/_config', 0777, true);
        $site = (object) array(
            'siteDirectory' => $siteDirectory,
            'manifest' => (object) array('id' => '3c2f6a1e-8b7d-4e55-9f0a-5d1b2c3e4f60'),
        );
        $storage = ThemeSettingsForm::storageFor($site, array('systemDirectory' => $this->base . '/_config'));
        $file = $siteDirectory . '/_config/themes/geo-theme.json';
        $before = null;
        if ($case['saved'] !== null) {
            mkdir(dirname($file), 0777, true);
            $before = ConfigStorage::serialize($case['saved']);
            file_put_contents($file, $before);
        }
        $form = array('element' => 'geo-theme', 'fields' => $fields, 'defaults' => $doc['defaults']);
        if ($case['kind'] === 'view') {
            $view = ThemeSettingsForm::readView($storage, $form);
            $values = $view['values'] instanceof stdClass ? array() : $view['values'];
            $this->assertEquals($case['expect']['values'], $values);
            $this->assertSame($case['expect']['saved'], $view['saved']);
            return;
        }
        $refused = null;
        try {
            ThemeSettingsForm::save($storage, $form, self::expand($case['submitted']));
        } catch (ConfigStorageException $e) {
            $refused = $e->errorCode;
        }
        if (isset($case['expect']['file'])) {
            $this->assertNull($refused);
            $this->assertSame($case['expect']['file'], file_get_contents($file));
            return;
        }
        $this->assertSame($case['expect']['refused'], $refused);
        if ($refused !== null) {
            $this->assertSame($before, is_file($file) ? file_get_contents($file) : null);
        }
    }
}
