<?php
use PHPUnit\Framework\TestCase;

/**
 * index.html serves the live site, where HAXcms asks the backend for its
 * connection settings ("php" context). ghpages.html is the static copy (the
 * HAX CLI swaps it in as index.html for surge / netlify / vercel, and it is
 * what GitHub Pages publishing uses), where no backend exists: it says
 * "published", so HAXcms neither asks for one (a request that can only 404)
 * nor loads the editor. haxcms-nodejs keeps the same rule
 * (test/unit/boilerplate-static-context.test.cjs).
 *
 * index.php (the live page a PHP backend renders) prints the context
 * HAXCMS::getFrontEndContext() gives: "php" unless the deployment says this
 * host can never edit (a HAXiam open or vanity host sets "published"), and
 * only ever one of those two words.
 */
class BoilerplateStaticContextTest extends TestCase
{
    private function contexts(string $file): array
    {
        $html = file_get_contents(__DIR__ . '/../../../../boilerplate/site/' . $file);
        $this->assertNotFalse($html, $file . ' exists');
        preg_match_all('/globalThis\.HAXCMSContext\s*=\s*"([^"]*)"/', $html, $m);
        return $m[1];
    }

    public function testTheLivePageAsksTheBackend(): void
    {
        $this->assertSame(array('php'), $this->contexts('index.html'));
    }

    public function testTheStaticCopyNeverAsksForABackend(): void
    {
        $this->assertSame(array('published'), $this->contexts('ghpages.html'));
    }

    public function testTheLivePhpPagePrintsTheBackendsContext(): void
    {
        $php = file_get_contents(__DIR__ . '/../../../../boilerplate/site/index.php');
        $this->assertNotFalse($php);
        $this->assertStringNotContainsString('HAXCMSContext="php"', $php);
        $this->assertStringContainsString("getFrontEndContext()", $php);
    }

    public function testFrontEndContextDefaultsToPhp(): void
    {
        $haxcms = (new ReflectionClass('HAXCMS'))->newInstanceWithoutConstructor();
        $this->assertSame('php', $haxcms->getFrontEndContext());
    }

    public function testFrontEndContextCanBePublished(): void
    {
        $haxcms = (new ReflectionClass('HAXCMS'))->newInstanceWithoutConstructor();
        $haxcms->frontEndContext = 'published';
        $this->assertSame('published', $haxcms->getFrontEndContext());
    }

    public function testFrontEndContextOnlyAllowsKnownWords(): void
    {
        $haxcms = (new ReflectionClass('HAXCMS'))->newInstanceWithoutConstructor();
        foreach (array('nodejs', '"</script><script>alert(1)</script>', '', null, array('published')) as $bad) {
            $haxcms->frontEndContext = $bad;
            $this->assertSame('php', $haxcms->getFrontEndContext());
        }
    }

    public function testTheLivePhpPageSaysASiteApiIsThere(): void
    {
        $php = file_get_contents(__DIR__ . '/../../../../boilerplate/site/index.php');
        $this->assertSame(1, substr_count($php, 'globalThis.HAXCMSSiteApi=true;'));
        foreach (array('index.html', 'ghpages.html') as $file) {
            $html = file_get_contents(__DIR__ . '/../../../../boilerplate/site/' . $file);
            $this->assertStringNotContainsString('HAXCMSSiteApi', $html, $file);
        }
    }
}
