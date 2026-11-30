<?php
use PHPUnit\Framework\TestCase;

/**
 * haxtheweb/issues#3202: on *.github.io the site boilerplate takes its
 * <base href> from the URL's own folder, so a site at any depth
 * (org.github.io/, /repo/ or /repo/folder/) loads. The behavior itself is
 * exercised in haxcms-nodejs test/unit/boilerplate-base-href.test.cjs
 * against the identical script; this guards that both PHP copies carry it.
 */
class BoilerplateBaseHrefTest extends TestCase
{
    public static function files(): array
    {
        return array(array('index.html'), array('ghpages.html'));
    }

    /**
     * @dataProvider files
     */
    public function testGithubIoBaseUsesTheUrlFolder(string $file): void
    {
        $html = file_get_contents(__DIR__ . '/../../../../boilerplate/site/' . $file);
        $this->assertNotFalse($html, $file . ' exists');
        $this->assertStringContainsString(
            "document.location.pathname.substring(0, document.location.pathname.lastIndexOf('/') + 1)",
            $html
        );
        $this->assertStringNotContainsString("pathname.split('/')[1]", $html, 'first-segment rule removed');
    }

    /**
     * haxtheweb/issues#3341: GitLab Pages and Codeberg Pages project sites
     * take the URL's folder as their base too, in every static file
     * (index.html, ghpages.html and the 404.html deep-link redirect).
     *
     * @dataProvider staticFiles
     */
    public function testPagesHostsShareTheFolderRule(string $file): void
    {
        $html = file_get_contents(__DIR__ . '/../../../../boilerplate/site/' . $file);
        $this->assertNotFalse($html, $file . ' exists');
        $this->assertStringContainsString(
            '/(^|\\.)(github\\.io|gitlab\\.io|codeberg\\.page)$/',
            $html
        );
    }

    /**
     * haxtheweb/issues#3427: a static export (or a generator) names the
     * site's folder in <meta name="haxcms-base-path">: index.html and
     * ghpages.html read it before the host patterns, and 404.html sends a
     * missing address there, or looks for the nearest folder with a
     * site.json without one. Exercised in haxcms-nodejs
     * test/unit/boilerplate-base-href.test.cjs and boilerplate-404.test.cjs
     * against the identical files; this guards that the PHP copies match.
     *
     * @dataProvider staticFiles
     */
    public function testBasePathMetaIsRead(string $file): void
    {
        $html = file_get_contents(__DIR__ . '/../../../../boilerplate/site/' . $file);
        $this->assertNotFalse($html, $file . ' exists');
        $this->assertStringContainsString("meta[name=\"haxcms-base-path\"]", $html);
        // only a plain absolute path, never one that starts with "//"
        $this->assertStringContainsString("/^\\/(?!\\/)([^'\"<>\\s\\\\]*\\/)?$/", $html);
        if ($file === '404.html') {
            $this->assertStringContainsString("folder + 'site.json'", $html);
        }
    }

    public static function staticFiles(): array
    {
        return array(array('index.html'), array('ghpages.html'), array('404.html'));
    }
}
