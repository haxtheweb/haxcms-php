<?php
use PHPUnit\Framework\TestCase;

/**
 * Tests for lib/HAXSiteConfig.php, the bridge index.php uses to render a
 * site shell. Under the CLI there is no REQUEST_URI, so SiteApiRouter's
 * dispatch() declines and the constructor proceeds; the two exit() branches
 * (API dispatch, page-variant response) are not exercised because they end
 * the process.
 */
require_once __DIR__ . '/../../lib/HAXSiteConfig.php';

class HAXSiteConfigTestSite
{
    public $name = 'cfg-site';
    public $manifest;
    public $lastPathLookupMiss = false;
    public $alternateHeadersFor = 'unset';
    public $calls = array();

    public function __construct()
    {
        $this->manifest = json_decode('{"metadata":{"theme":{"variables":{"cssVariable":"--simple-colors-default-theme-blue-7"}}}}');
    }

    public function loadNodeByLocation()
    {
        return (object) array('id' => 'page-1');
    }

    public function sendPageAlternateHeaders($page)
    {
        $this->alternateHeadersFor = $page;
    }

    public $published = true;

    public function isPagePublished($page = null)
    {
        return $this->published;
    }

    public function __call($name, $args)
    {
        $this->calls[] = array($name, $args);
        return 'site:' . $name;
    }
}

class HAXSiteConfigRobotsSite extends HAXSiteConfigTestSite
{
    public function getSiteMetadata($page = null)
    {
        return '<meta name="robots" content="index, follow">';
    }
}

class HAXSiteConfigTestHaxcms
{
    public function cacheBusterHash()
    {
        return 'hash123';
    }

    public function getCDNForDynamic($site)
    {
        return 'cdn:' . $site->name;
    }
}

class HAXSiteConfigTest extends TestCase
{
    private $savedHaxcms;
    private $savedUri;

    protected function setUp(): void
    {
        $this->savedHaxcms = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        $GLOBALS['HAXCMS'] = new HAXSiteConfigTestHaxcms();
        $this->savedUri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : null;
        unset($_SERVER['REQUEST_URI']);
    }

    protected function tearDown(): void
    {
        if ($this->savedHaxcms !== null) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        if ($this->savedUri !== null) {
            $_SERVER['REQUEST_URI'] = $this->savedUri;
        }
        http_response_code(200);
    }

    public function testConstructorResolvesPageColorAndName(): void
    {
        $site = new HAXSiteConfigTestSite();
        $config = new HAXSiteConfig($site);
        $this->assertSame('page-1', $config->page->id);
        $this->assertSame($config->page, $site->alternateHeadersFor);
        $this->assertSame('var(--simple-colors-default-theme-blue-7, #FF2222)', $config->color);
        $this->assertSame('cfg-site', $config->name);
        $this->assertFalse($config->isPageNotFound());
    }

    public function testPathLookupMissFlagsNotFound(): void
    {
        $site = new HAXSiteConfigTestSite();
        $site->lastPathLookupMiss = true;
        $config = new HAXSiteConfig($site);
        $this->assertTrue($config->isPageNotFound());
        $this->assertSame(404, http_response_code());
    }

    public function testAnAddressTheFrontEndDrawsIsNotMissing(): void
    {
        $site = new class extends HAXSiteConfigTestSite {
            public function isInternalRouteRequest() { return true; }
        };
        $site->lastPathLookupMiss = true;
        $config = new HAXSiteConfig($site);
        $this->assertFalse($config->isPageNotFound());
        $this->assertNull($config->page);
        $this->assertTrue($config->pageUnpublished, 'the shell carries no page and is noindex');
        $this->assertSame(200, http_response_code());
    }

    public function testUnpublishedPageIsKeptOutOfTheShell(): void
    {
        $site = new HAXSiteConfigTestSite();
        $site->published = false;
        $config = new HAXSiteConfig($site);
        // the shell answers 200 without the page: nothing to inline, no
        // alternate-format headers, and robots is noindex
        $this->assertNull($config->page);
        $this->assertTrue($config->pageUnpublished);
        $this->assertFalse($config->isPageNotFound());
        $this->assertSame(200, http_response_code());
        $this->assertNull($site->alternateHeadersFor);
    }

    public function testUnpublishedPageShellIsNoindex(): void
    {
        $config = new HAXSiteConfig(new HAXSiteConfigRobotsSite());
        $this->assertStringContainsString(
            '<meta name="robots" content="index, follow',
            $config->getSiteMetadata($config->page)
        );
        $site = new HAXSiteConfigRobotsSite();
        $site->published = false;
        $config = new HAXSiteConfig($site);
        $this->assertStringContainsString(
            '<meta name="robots" content="noindex, follow',
            $config->getSiteMetadata($config->page)
        );
    }

    public function testDelegatesToSiteAndHaxcms(): void
    {
        $site = new HAXSiteConfigTestSite();
        $config = new HAXSiteConfig($site);
        $this->assertSame('site:getLanguage', $config->getLanguage());
        $this->assertSame('site:getBaseTag', $config->getBaseTag());
        $this->assertSame('site:getSiteMetadata', $config->getSiteMetadata('p'));
        $this->assertSame('site:getServiceWorkerStatus', $config->getServiceWorkerStatus());
        $this->assertSame('site:getServiceWorkerScript', $config->getServiceWorkerScript());
        $this->assertSame('site:getSitePageAttributes', $config->getSitePageAttributes());
        $this->assertSame('site:getPageContent', $config->getPageContent('p'));
        $this->assertSame('site:getGaCode', $config->getGaCode());
        $this->assertSame('site:getGaID', $config->getGaID());
        $this->assertSame('hash123', $config->cacheBusterHash());
        $this->assertSame('cdn:cfg-site', $config->getCDNForDynamic());
        // service worker script is built with the site's own SW status
        $swCall = null;
        foreach ($site->calls as $call) {
            if ($call[0] === 'getServiceWorkerScript') {
                $swCall = $call[1];
            }
        }
        $this->assertSame(array(null, false, 'site:getServiceWorkerStatus'), $swCall);
    }

    public function testPageMissShellMarkupIsAnAccessibleAlert(): void
    {
        $config = new HAXSiteConfig(new HAXSiteConfigTestSite());
        $markup = $config->getPageMissShellMarkup();
        $this->assertStringContainsString('role="alert"', $markup);
        $this->assertStringContainsString('The page miss, it burns!', $markup);
    }

    /**
     * Site pages are embeddable by default (LMS tools like Canvas iframe
     * HAX material), so no frame-ancestors is sent unless
     * config->security->frameAncestors is set; the dashboard stays at 'none'.
     */
    public function testSitePageSecurityHeadersContract(): void
    {
        $src = (string) file_get_contents(__DIR__ . '/../../lib/HAXSiteConfig.php');
        $this->assertStringContainsString('count($frameAncestors) > 0', $src);
        $this->assertStringNotContainsString("frame-ancestors 'self'\"", $src);
        $this->assertStringContainsString('Referrer-Policy: strict-origin-when-cross-origin', $src);
        $dashboard = (string) file_get_contents(__DIR__ . '/../../../../../index.php');
        $this->assertStringContainsString("frame-ancestors 'none'", $dashboard);
    }

    public function testFrameAncestorsDefaultsToEmbeddableAndHonoursConfig(): void
    {
        $saved = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        $GLOBALS['HAXCMS'] = new stdClass();
        $GLOBALS['HAXCMS']->config = new stdClass();
        $GLOBALS['HAXCMS']->config->security = new stdClass();
        $this->assertSame(array(), HAXSiteConfig::configuredFrameAncestors());
        $GLOBALS['HAXCMS']->config->security->frameAncestors = array("'self'", 'https://*.instructure.com', "bad;value", '');
        $this->assertSame(array("'self'", 'https://*.instructure.com'), HAXSiteConfig::configuredFrameAncestors());
        $GLOBALS['HAXCMS']->config->security->frameAncestors = "'self' https://lms.example.edu";
        $this->assertSame(array("'self'", 'https://lms.example.edu'), HAXSiteConfig::configuredFrameAncestors());
        if ($saved === null) { unset($GLOBALS['HAXCMS']); } else { $GLOBALS['HAXCMS'] = $saved; }
    }

    public function testScriptPolicyAllowsOnlyNoncedInlineScripts(): void
    {
        $policy = HAXSiteConfig::scriptPolicy('abc123');
        $this->assertStringContainsString("script-src 'self'", $policy);
        $this->assertStringContainsString("'nonce-abc123'", $policy);
        $this->assertStringNotContainsString("'unsafe-inline'", $policy);
        $this->assertStringContainsString("object-src 'none'", $policy);
        $this->assertStringContainsString("base-uri 'self'", $policy);
        // authored links, images, media and frames are not restricted
        $this->assertStringNotContainsString('default-src', $policy);
        $this->assertStringNotContainsString('frame-src', $policy);
        $this->assertStringNotContainsString('img-src', $policy);
    }

    public function testInjectScriptNonceStampsInlineScriptsOnly(): void
    {
        $html = '<html><head><title>t</title><script type="importmap">{}</script></head>'
            . '<body><script>boot()</script><script src="build.js"></script>'
            . '<script nonce="">fromPage()</script></body></html>';
        $out = HAXSiteConfig::injectScriptNonce($html, 'n0nce');
        $this->assertStringContainsString('<head><meta name="csp-nonce" content="n0nce">', $out);
        $this->assertStringContainsString('<script type="importmap" nonce="n0nce">', $out);
        $this->assertStringContainsString('<script nonce="n0nce">boot()', $out);
        $this->assertStringContainsString('<script src="build.js">', $out);
        // a script pre-marked as page content keeps its empty nonce
        $this->assertStringContainsString('<script nonce="">fromPage()', $out);
        $this->assertSame(1, substr_count($out, 'name="csp-nonce"'));
        // nothing changes without a nonce
        $this->assertSame($html, HAXSiteConfig::injectScriptNonce($html, ''));
    }

    public function testPageContentScriptsNeverReceiveTheNonce(): void
    {
        $content = '<p>x</p><script>alert(1)</script><SCRIPT type="module">y</SCRIPT>';
        $marked = HAXSiteConfig::neutralizeUntrustedScriptNonces($content);
        $this->assertStringContainsString('<script nonce="">alert(1)', $marked);
        $this->assertStringContainsString('<script type="module" nonce="">', $marked);
        $out = HAXSiteConfig::injectScriptNonce('<head></head>' . $marked, 'n0nce');
        $this->assertStringNotContainsString('nonce="n0nce">alert', $out);
        $this->assertStringNotContainsString('module" nonce="n0nce"', $out);
    }

    public function testSiteIndexSendsNoScriptPolicy(): void
    {
        // PHP site pages send no script Content-Security-Policy: the site
        // index.php does not start the nonce policy. It still carries no
        // inline event handlers.
        $index = (string) file_get_contents(__DIR__ . '/../../../../boilerplate/site/index.php');
        $this->assertStringNotContainsString('startScriptPolicy', $index);
        $this->assertStringNotContainsString(' onload=', $index);
        $this->assertStringNotContainsString(' onerror=', $index);
    }

}
