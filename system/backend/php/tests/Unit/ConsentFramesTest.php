<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/ConsentFrames.php';

/**
 * Frames in server-rendered page HTML wait for consent (ConsentFrames.php).
 * tests/fixtures/consent-frames-vectors.json is the same file haxcms-nodejs
 * tests consentFrames.js with, so both backends write the same HTML.
 */
class ConsentFramesTest extends TestCase
{
    public static function vectors(): array
    {
        $vectors = json_decode(
            file_get_contents(__DIR__ . '/../fixtures/consent-frames-vectors.json'),
            true
        );
        $cases = array();
        foreach ($vectors as $vector) {
            $cases[$vector['name']] = array($vector['input'], $vector['output']);
        }
        return $cases;
    }

    #[DataProvider('vectors')]
    public function testHoldsBackFramesLikeTheNodeBackend(string $input, string $output): void
    {
        $this->assertSame($output, ConsentFrames::holdBack($input));
    }

    public function testHtmlWithoutFramesIsUnchanged(): void
    {
        $html = '<p>a</p><iframe-loader></iframe-loader>';
        $this->assertSame($html, ConsentFrames::holdBack($html));
        $this->assertSame('', ConsentFrames::holdBack(''));
        $this->assertSame('', ConsentFrames::holdBack(null));
    }

    public function testTheShellGetsHeldFramesAndTheStoredPageDoesNot(): void
    {
        $source = file_get_contents(__DIR__ . '/../../lib/HAXSiteConfig.php');
        $this->assertStringContainsString(
            '$content = ConsentFrames::holdBack($this->site->getPageContent($page));',
            $source
        );
        // the API routes and the editor read the stored page, unchanged
        $site = file_get_contents(__DIR__ . '/../../lib/HAXCMSSite.php');
        $this->assertStringNotContainsString('ConsentFrames', $site);
        $index = file_get_contents(__DIR__ . '/../../../../boilerplate/site/index.php');
        $this->assertStringContainsString('$HAXSiteConfig->getPageContent(', $index);
    }
}
