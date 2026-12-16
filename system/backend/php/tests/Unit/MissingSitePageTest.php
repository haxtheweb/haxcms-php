<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestDox;
require_once __DIR__ . '/../../lib/MissingSitePage.php';

/**
 * haxtheweb/issues#3542 A12: an address under a site that does not exist
 * answers 404 with a small, self-contained HTML page (lang, title, h1, a link
 * back to the install's base path), never the dashboard shell. The same page
 * as haxcms-nodejs test/unit/missing-site-page.test.cjs.
 */
class MissingSitePageTest extends TestCase
{
    private $sitesRoot;

    protected function setUp(): void
    {
        $this->sitesRoot = sys_get_temp_dir() . '/haxcms_missing_site_' . uniqid();
        mkdir($this->sitesRoot . '/real-site', 0777, true);
    }

    protected function tearDown(): void
    {
        @rmdir($this->sitesRoot . '/real-site');
        @rmdir($this->sitesRoot);
    }

    #[TestDox('the page has a language, a title, one h1 and a link to the base path')]
    public function testPageShape(): void
    {
        $html = MissingSitePage::render('/hax/', 'gone');
        $this->assertStringStartsWith('<!DOCTYPE html>', $html);
        $this->assertStringContainsString('<html lang="en">', $html);
        $this->assertStringContainsString('<title>Site not found</title>', $html);
        $this->assertSame(1, substr_count($html, '<h1>'));
        $this->assertStringContainsString('<a href="/hax/">Go to your sites</a>', $html);
        $this->assertStringContainsString('<strong>gone</strong>', $html);
        // nothing loads from anywhere: no scripts, no external URLs
        $this->assertDoesNotMatchRegularExpression('/<script|<link|https?:\/\/|src=/i', $html);
    }

    #[TestDox('the site name from the address is escaped and shortened')]
    public function testNameIsEscaped(): void
    {
        $html = MissingSitePage::render('/', '%3Cimg%20src%3Dx%20onerror%3Dalert(1)%3E');
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $html);
        $this->assertStringNotContainsString(str_repeat('a', 101), MissingSitePage::render('/', str_repeat('a', 500)));
        $this->assertStringContainsString('There is no site at this address.', MissingSitePage::render('/', ''));
    }

    #[TestDox('a base path that is not a plain path links to /')]
    public function testUnsafeBasePath(): void
    {
        foreach (array('//evil.example/', 'https://evil.example/', '/x"onmouseover="a', '/x y/', '', null) as $basePath) {
            $this->assertStringContainsString('<a href="/">', MissingSitePage::render($basePath, 's'), (string) $basePath);
        }
        $this->assertStringContainsString('<a href="/hax/">', MissingSitePage::render('/hax', 's'));
    }

    #[TestDox('only page addresses get the page, files keep a plain 404')]
    public function testPageAddresses(): void
    {
        $this->assertTrue(MissingSitePage::isPageAddress('/'));
        $this->assertTrue(MissingSitePage::isPageAddress('/some/page'));
        $this->assertTrue(MissingSitePage::isPageAddress('/index.html'));
        $this->assertFalse(MissingSitePage::isPageAddress('/files/a.png'));
        $this->assertFalse(MissingSitePage::isPageAddress('/build.js'));
    }

    #[TestDox('index.php picks out pages under a site whose folder is missing')]
    public function testMissingSiteName(): void
    {
        $find = function ($path, $base = '/') {
            return MissingSitePage::missingSiteName($path, $base, '_sites', $this->sitesRoot);
        };
        $this->assertSame('no-such-site', $find('/sites/no-such-site/'));
        $this->assertSame('no-such-site', $find('/sites/no-such-site/some/page'));
        $this->assertSame('no-such-site', $find('/_sites/no-such-site/'));
        $this->assertSame('no-such-site', $find('/user1/sites/no-such-site/', '/user1/'));
        $this->assertNull($find('/sites/real-site/'));
        $this->assertNull($find('/sites/no-such-site/files/a.png'));
        $this->assertNull($find('/sites/'));
        $this->assertNull($find('/createSite-step-1'));
        $this->assertSame('..', $find('/sites/../'));
    }

    #[TestDox('both backends render the same bytes')]
    public function testMatchesNodeMarkup(): void
    {
        // the md5 of haxcms-nodejs renderMissingSitePage({ basePath: "/", siteName: "gone" })
        $this->assertSame('ba641a1b7bf8afed97cda36c7ebb4d4a', md5(MissingSitePage::render('/', 'gone')));
    }
}
