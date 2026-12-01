<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/SkeletonSettingsService.php';

/**
 * A skeleton (template, Kit) card shows the skeleton's own picture when it
 * supplies one, and its theme's screenshot when it does not
 * (haxtheweb/issues#3438). haxcms-nodejs: test/unit/skeleton-image.test.cjs.
 */
class SkeletonImageTest extends TestCase
{
    private function themes(): array
    {
        return array(
            'clean-one' => array(
                'thumbnail' => '@haxtheweb/haxcms-elements/lib/theme-screenshots/theme-clean-one-thumb.jpg',
            ),
        );
    }

    private function skeleton($theme)
    {
        return json_decode(json_encode(array('site' => array('theme' => $theme))));
    }

    public function testASkeletonsOwnPictureWins(): void
    {
        $meta = (object) array('useCaseImage' => ' files/kit.png ');
        $this->assertSame('files/kit.png', HAXCMSSkeletonSettingsService::skeletonImage($this->themes(), $this->skeleton('clean-one'), $meta));
    }

    public function testWithoutOneTheThemesRegistryThumbnailIsUsed(): void
    {
        $want = '@haxtheweb/haxcms-elements/lib/theme-screenshots/theme-clean-one-thumb.jpg';
        foreach (array('clean-one', array('element' => 'clean-one')) as $theme) {
            $this->assertSame($want, HAXCMSSkeletonSettingsService::skeletonImage($this->themes(), $this->skeleton($theme), new stdClass()));
        }
        $blank = (object) array('useCaseImage' => '  ');
        $this->assertSame($want, HAXCMSSkeletonSettingsService::skeletonImage($this->themes(), $this->skeleton('clean-one'), $blank));
    }

    public function testAThemeMissingFromTheRegistryGetsTheConventionalPath(): void
    {
        $this->assertSame(
            '@haxtheweb/haxcms-elements/lib/theme-screenshots/theme-pocket-theme-thumb.jpg',
            HAXCMSSkeletonSettingsService::skeletonImage($this->themes(), $this->skeleton('pocket-theme'), new stdClass())
        );
    }

    public function testNoThemeOrANonElementNameGivesNoPicture(): void
    {
        $this->assertSame('', HAXCMSSkeletonSettingsService::skeletonImage($this->themes(), new stdClass(), new stdClass()));
        $this->assertSame('', HAXCMSSkeletonSettingsService::skeletonImage($this->themes(), $this->skeleton('../../etc/passwd'), new stdClass()));
    }

    public function testEveryCoreSkeletonKeepsAPicture(): void
    {
        foreach (glob(dirname(__DIR__, 4) . '/coreConfig/skeletons/*.json') as $file) {
            $skeleton = json_decode(file_get_contents($file));
            $meta = isset($skeleton->meta) ? $skeleton->meta : new stdClass();
            $this->assertNotSame('', HAXCMSSkeletonSettingsService::skeletonImage($this->themes(), $skeleton, $meta), basename($file));
        }
    }
}
