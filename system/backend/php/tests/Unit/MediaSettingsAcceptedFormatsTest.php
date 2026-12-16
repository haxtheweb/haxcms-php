<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/../../lib/MediaSettingsService.php';

/**
 * haxtheweb/issues#3054: the Media settings' accepted formats narrow uploads
 * within the safe upload list. Same cases as haxcms-nodejs
 * test/unit/settings.test.cjs ("mediaSettings accepted upload formats").
 */
class MediaSettingsAcceptedFormatsTest extends TestCase
{
    public function testDefaultAcceptsEverySafeFormat(): void
    {
        $this->assertSame(
            implode(',', HAXCMSMediaSettingsService::SAFE_UPLOAD_FORMATS),
            HAXCMSMediaSettingsService::getDefaultAcceptedFormats()
        );
        foreach (array('xml', 'vtt', 'pdf', 'h5p', 'jpg') as $ext) {
            $this->assertTrue(HAXCMSMediaSettingsService::isUploadFormatAccepted(array(), $ext), $ext);
        }
    }

    public function testSavedListNarrowsUploads(): void
    {
        $settings = HAXCMSMediaSettingsService::normalizeMediaSettings(array('acceptedFormats' => 'png,pdf,.CSV'));
        $this->assertTrue(HAXCMSMediaSettingsService::isUploadFormatAccepted($settings, 'png'));
        $this->assertTrue(HAXCMSMediaSettingsService::isUploadFormatAccepted($settings, '.PDF'));
        $this->assertTrue(HAXCMSMediaSettingsService::isUploadFormatAccepted($settings, 'csv'));
        $this->assertFalse(HAXCMSMediaSettingsService::isUploadFormatAccepted($settings, 'jpg'));
        $this->assertFalse(HAXCMSMediaSettingsService::isUploadFormatAccepted($settings, 'vtt'));
    }

    public function testSavedListNeverWidensTheSafeList(): void
    {
        $settings = HAXCMSMediaSettingsService::normalizeMediaSettings(array('acceptedFormats' => 'png,svg,exe,php'));
        $this->assertTrue(HAXCMSMediaSettingsService::isUploadFormatAccepted($settings, 'png'));
        foreach (array('svg', 'exe', 'php', '') as $ext) {
            $this->assertFalse(HAXCMSMediaSettingsService::isUploadFormatAccepted($settings, $ext), $ext);
        }
    }

    public function testUnchosenImagesOnlyListReadsAsTheDefault(): void
    {
        // haxtheweb/issues#3488: any images-only list stored before uploads
        // honored the setting, not only the two earlier defaults
        foreach (array('png', 'jpg,png,gif', 'gif,webp,jpeg', 'JPG, PNG') as $saved) {
            $settings = HAXCMSMediaSettingsService::normalizeMediaSettings(array('acceptedFormats' => $saved));
            $this->assertTrue(HAXCMSMediaSettingsService::isUnchosenImagesOnlyList($settings), $saved);
            $effective = HAXCMSMediaSettingsService::getEffectiveMediaSettings($settings);
            $this->assertSame(HAXCMSMediaSettingsService::getDefaultAcceptedFormats(), $effective['acceptedFormats'], $saved);
            foreach (array('mp4', 'pdf', 'png') as $ext) {
                $this->assertTrue(HAXCMSMediaSettingsService::isUploadFormatAccepted($settings, $ext), $ext);
            }
        }
    }

    public function testChosenImagesOnlyListIsKept(): void
    {
        $settings = HAXCMSMediaSettingsService::normalizeMediaSettings(array(
            'acceptedFormats' => 'jpg,png',
            'acceptedFormatsChosen' => true,
        ));
        $this->assertTrue($settings['acceptedFormatsChosen']);
        $this->assertFalse(HAXCMSMediaSettingsService::isUnchosenImagesOnlyList($settings));
        $this->assertTrue(HAXCMSMediaSettingsService::isUploadFormatAccepted($settings, 'png'));
        $this->assertFalse(HAXCMSMediaSettingsService::isUploadFormatAccepted($settings, 'mp4'));
    }

    public function testNarrowedListWithOtherFormatsIsKeptEvenIfNeverMarked(): void
    {
        $settings = HAXCMSMediaSettingsService::normalizeMediaSettings(array('acceptedFormats' => 'jpg,png,pdf'));
        $this->assertFalse(HAXCMSMediaSettingsService::isUnchosenImagesOnlyList($settings));
        $this->assertTrue(HAXCMSMediaSettingsService::isUploadFormatAccepted($settings, 'pdf'));
        $this->assertFalse(HAXCMSMediaSettingsService::isUploadFormatAccepted($settings, 'mp4'));
    }

    public function testChosenMarkIsOnlyKeptWithAListAndOnlyWhenTrue(): void
    {
        $this->assertArrayNotHasKey(
            'acceptedFormatsChosen',
            HAXCMSMediaSettingsService::normalizeMediaSettings(array('acceptedFormatsChosen' => true))
        );
        $this->assertArrayNotHasKey(
            'acceptedFormatsChosen',
            HAXCMSMediaSettingsService::normalizeMediaSettings(array('acceptedFormats' => 'png', 'acceptedFormatsChosen' => 'yes'))
        );
    }

    public function testSavedEarlierDefaultReadsAsTheDefault(): void
    {
        foreach (array('jpg,jpeg,png,gif,webp,svg', 'jpg,jpeg,png,webp,gif') as $legacy) {
            $settings = HAXCMSMediaSettingsService::normalizeMediaSettings(array('acceptedFormats' => $legacy));
            $effective = HAXCMSMediaSettingsService::getEffectiveMediaSettings($settings);
            $this->assertSame(HAXCMSMediaSettingsService::getDefaultAcceptedFormats(), $effective['acceptedFormats']);
            $this->assertTrue(HAXCMSMediaSettingsService::isUploadFormatAccepted($settings, 'pdf'));
        }
    }

    public function testOneAllowlistPatternMatchesExactlyTheSafeFormats(): void
    {
        $pattern = HAXCMSMediaSettingsService::safeUploadExtensionPattern();
        foreach (HAXCMSMediaSettingsService::SAFE_UPLOAD_FORMATS as $format) {
            $this->assertSame(1, preg_match($pattern, 'a.' . $format), $format);
            $this->assertSame(1, preg_match($pattern, 'A.' . strtoupper($format)), $format);
        }
        foreach (array('a.svg', 'a.php', 'a.png.php', 'a', 'png') as $name) {
            $this->assertSame(0, preg_match($pattern, $name), $name);
        }
    }

    public function testUnsupportedAcceptedFormatsNamesWhatCanNeverBeStored(): void
    {
        $this->assertSame(array('svg', 'exe'), HAXCMSMediaSettingsService::unsupportedAcceptedFormats('png, SVG, pdf, .exe'));
        $this->assertSame(array(), HAXCMSMediaSettingsService::unsupportedAcceptedFormats('png,pdf'));
        $this->assertSame(array(), HAXCMSMediaSettingsService::unsupportedAcceptedFormats(''));
        $this->assertSame(array(), HAXCMSMediaSettingsService::unsupportedAcceptedFormats(null));
        $this->assertSame(array('php'), HAXCMSMediaSettingsService::unsupportedAcceptedFormats(array('jpg', 'php')));
    }

    public function testEffectiveDefaultsMatchNode(): void
    {
        $this->assertSame(
            array(
                'jpegQuality' => 80,
                'maxUploadSizeMb' => 256,
                'acceptedFormats' => HAXCMSMediaSettingsService::getDefaultAcceptedFormats(),
            ),
            HAXCMSMediaSettingsService::getEffectiveMediaSettings(array())
        );
    }

    // haxtheweb/issues#3542 A13: what the files list reports, from the checks
    // the upload runs; same cases as haxcms-nodejs files-routes-handlers
    public function testUploadLimitsFollowTheSettingsAndTheServer(): void
    {
        $previous = HAXCMSMediaSettingsService::$serverUploadLimitOverride;
        try {
            HAXCMSMediaSettingsService::$serverUploadLimitOverride = false;
            $this->assertSame(
                array('maxUploadSizeMb' => 5, 'acceptedExtensions' => array('jpg', 'png', 'pdf')),
                HAXCMSMediaSettingsService::uploadLimits(array(
                    'maxUploadSizeMb' => 5,
                    'acceptedFormats' => 'png,jpg,pdf',
                    'acceptedFormatsChosen' => true,
                ))
            );
            $this->assertSame(
                array(
                    'maxUploadSizeMb' => HAXCMSMediaSettingsService::DEFAULT_MAX_UPLOAD_SIZE_MB,
                    'acceptedExtensions' => HAXCMSMediaSettingsService::SAFE_UPLOAD_FORMATS,
                ),
                HAXCMSMediaSettingsService::uploadLimits(array())
            );
            // never above what the server accepts
            HAXCMSMediaSettingsService::$serverUploadLimitOverride = 10;
            $this->assertSame(10, HAXCMSMediaSettingsService::uploadLimits(array())['maxUploadSizeMb']);
        }
        finally {
            HAXCMSMediaSettingsService::$serverUploadLimitOverride = $previous;
        }
    }
}
