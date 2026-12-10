<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SiteRoutesTestHelpers.php';
require_once __DIR__ . '/../../lib/ThemeSettingsService.php';

/**
 * listThemes (/x/api/v1/themes) carries what each theme is for, so the theme
 * browser in site settings can search and filter it the way the workbench
 * does. The same cases as haxcms-nodejs test/unit/theme-browsing-fields.test.cjs.
 */
class ThemeBrowsingFieldsTest extends TestCase
{
    protected function setUp(): void
    {
        unset($_GET);
        $_GET = array();
        unset($GLOBALS['HAXCMS']);
    }

    public function testThemesJsonEntryGivesEveryBrowsingField(): void
    {
        $this->assertSame(
            array(
                'priority' => 3,
                'terrible' => false,
                'legacy' => false,
                'category' => array('Blog', 'Website'),
                'layout' => 'Single column',
                'designSystem' => null,
                'inspiredBy' => 'Hugo',
                'inspiredByTheme' => 'PaperMod',
                'acceptsDesignSystems' => true,
            ),
            HAXCMSThemeSettingsService::themeBrowsingFields(array(
                'element' => 'papermod-theme',
                'priority' => 3,
                'category' => array('Blog', ' Website ', '', 4),
                'layout' => 'Single column',
                'designSystem' => null,
                'inspiredBy' => 'Hugo',
                'inspiredByTheme' => 'PaperMod',
                'acceptsDesignSystems' => true,
            ))
        );
    }

    public function testThemeThatSetsNoneGetsTheSameKeysEmpty(): void
    {
        $this->assertSame(
            array(
                'priority' => 0,
                'terrible' => false,
                'legacy' => false,
                'category' => array(),
                'layout' => null,
                'designSystem' => null,
                'inspiredBy' => null,
                'inspiredByTheme' => null,
                'acceptsDesignSystems' => false,
            ),
            HAXCMSThemeSettingsService::themeBrowsingFields(array('element' => 'custom-theme'))
        );
    }

    public function testFlagsOnlyCountWhenTrue(): void
    {
        $fields = HAXCMSThemeSettingsService::themeBrowsingFields((object) array(
            'terrible' => 'yes',
            'deprecated' => true,
            'acceptsDesignSystems' => 'true',
            'priority' => 'not a number',
            'layout' => '   ',
        ));
        $this->assertFalse($fields['terrible']);
        $this->assertTrue($fields['legacy']);
        $this->assertFalse($fields['acceptsDesignSystems']);
        $this->assertSame(0, $fields['priority']);
        $this->assertNull($fields['layout']);
    }

    public function testListThemesRecordCarriesTheBrowsingFields(): void
    {
        $site = new SiteRoutesFakeSite();
        $site->manifest->metadata->theme = new stdClass();
        $site->manifest->metadata->theme->element = 'clean-two';
        $context = makeSiteRouteContext($site, array(), 'v1/themes');
        $result = invokeSiteRouteHandler('themes.php', $context);
        $record = $result['data']['data']['themes'][0];
        $this->assertSame(array(), $record['category']);
        foreach (array('layout', 'designSystem', 'inspiredBy', 'inspiredByTheme', 'acceptsDesignSystems', 'priority') as $key) {
            $this->assertArrayHasKey($key, $record);
        }
    }
}
