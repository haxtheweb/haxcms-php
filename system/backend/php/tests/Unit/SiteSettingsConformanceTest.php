<?php
/**
 * Site settings conformance (haxtheweb/issues#3483).
 *
 * tests/conformance/entities/site-settings.json is this repo's copy of
 * https://github.com/haxtheweb/json-outline-schema/blob/master/conformance/entities/site-settings.json.
 * haxcms-nodejs runs the same cases (test/unit/site-settings-conformance.test.cjs).
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/HAXCMSSiteSettings.php';

class SiteSettingsConformanceTest extends TestCase
{
    // objects for the manifest, as HAXcms loads site.json
    private static function doc()
    {
        return json_decode(file_get_contents(__DIR__ . '/../conformance/entities/site-settings.json'));
    }

    public static function siteSettingsCases()
    {
        $out = array();
        foreach (self::doc()->cases as $case) {
            $out[$case->id . ' ' . $case->title] = array($case);
        }
        return $out;
    }

    private static function sorted($value)
    {
        $value = json_decode(json_encode($value), true);
        $sort = function ($value) use (&$sort) {
            if (!is_array($value)) {
                return $value;
            }
            if (array_keys($value) !== range(0, count($value) - 1)) {
                ksort($value);
            }
            return array_map($sort, $value);
        };
        return $sort($value);
    }

    /**
     * @dataProvider siteSettingsCases
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('siteSettingsCases')]
    public function testCase($case): void
    {
        $before = isset($case->manifest) ? $case->manifest : self::doc()->manifest;
        $site = (object) array('manifest' => json_decode(json_encode($before)));
        if ($case->kind === 'read') {
            $this->assertSame(self::sorted($case->expect->settings), self::sorted(HAXCMSSiteSettings::readSettings($site)));
            return;
        }
        $changes = json_decode(json_encode($case->changes), true);
        $failed = null;
        try {
            if ($case->kind === 'form') {
                HAXCMSSiteSettings::applyForm($site, $changes);
            } else {
                HAXCMSSiteSettings::applySettings($site, $changes);
            }
        } catch (HAXCMSSiteSettingsException $e) {
            $failed = array('status' => $e->status, 'setting' => $e->setting);
        }
        if (isset($case->expect->error)) {
            $this->assertSame((array) $case->expect->error, $failed);
            $this->assertSame(self::sorted($before), self::sorted($site->manifest));
            return;
        }
        $this->assertNull($failed);
        $this->assertSame(self::sorted($case->expect->manifest), self::sorted($site->manifest));
    }

    public function testAPaletteAKitKeepsSurvivesAThemeChange(): void
    {
        $site = (object) array('manifest' => json_decode('{"metadata":{"platform":{"features":{"palette":false}},"theme":{"variables":{"palette":"autumn"}}}}'));
        $restore = HAXCMSSiteSettings::keepLockedPalette($site);
        $site->manifest->metadata->theme = (object) array('element' => 'other');
        $restore();
        $this->assertSame('autumn', $site->manifest->metadata->theme->variables->palette);
    }
}
