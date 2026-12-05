<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/SanitizeContent.php';

/**
 * Site settings are stored the same way by both backends. The
 * SanitizeContent settings helpers and their same-named twins in
 * haxcms-nodejs src/lib/sanitizeContent.js read the same vectors
 * (tests/fixtures/settings-value-vectors.json here,
 * test/fixtures/settings-value-vectors.json there; keep both copies
 * identical).
 */
class SettingsValuesParityTest extends TestCase
{
    private static function cases()
    {
        static $cases = null;
        if ($cases === null) {
            $cases = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/settings-value-vectors.json'), true)['cases'];
        }
        return $cases;
    }

    public function testVectorsFileHasCases(): void
    {
        $this->assertGreaterThanOrEqual(250, count(self::cases()));
    }

    public function testHelpersMatchTheSharedVectors(): void
    {
        foreach (self::cases() as $case) {
            $label = json_encode($case['input'], JSON_UNESCAPED_UNICODE);
            $this->assertSame($case['text'], SanitizeContent::sanitizeSettingText($case['input']), 'text ' . $label);
            $this->assertSame($case['url'], SanitizeContent::sanitizeURLChars($case['input']), 'url ' . $label);
            $this->assertSame($case['email'], SanitizeContent::sanitizeEmailChars($case['input']), 'email ' . $label);
            $this->assertSame($case['boolean'], SanitizeContent::settingBoolean($case['input']), 'boolean ' . $label);
        }
    }

    public function testSettingTextKeepsLettersAndNeverEncodesTwice(): void
    {
        $this->assertSame('José', SanitizeContent::sanitizeSettingText('José'));
        $this->assertSame('Café &amp; crème', SanitizeContent::sanitizeSettingText('Café & crème'));
        $once = SanitizeContent::sanitizeSettingText('Tom & "Jerry\'s" <b>');
        $this->assertSame('Tom &amp; &quot;Jerry&#039;s&quot; &lt;b&gt;', $once);
        $this->assertSame($once, SanitizeContent::sanitizeSettingText($once));
        $this->assertSame('  spaced  ', SanitizeContent::sanitizeSettingText('  spaced  '));
        $this->assertSame('', SanitizeContent::sanitizeSettingText(null));
        $this->assertSame('', SanitizeContent::sanitizeSettingText(array('a')));
    }

    public function testSettingURLsKeepTheirQueryString(): void
    {
        $this->assertSame('https://example.com/?a=1&b=2', SanitizeContent::sanitizeURLChars('https://example.com/?a=1&b=2'));
    }
}
