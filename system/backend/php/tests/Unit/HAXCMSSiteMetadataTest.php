<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/OperationsTestHaxcms.php';

/**
 * Characterization tests for HAXCMSSite::getSiteMetadata(), the rendered
 * <head> metadata blob (lib/HAXCMSSite.php): title/description fallbacks,
 * robots, canonical + prev/next + alternate links, modulepreload/content-tag
 * preload emission (and dedup), theme + license + social tags, and the
 * JSON-LD @graph structured data. The HAXCMS collaborator mock records
 * buildShellModulepreloadPaths / getContentTagPath / dispatchEvent calls.
 *
 * A real temp-site fixture provides two pages (second nested under home) so
 * manifest lookups, breadcrumbs and prev/next run against real data.
 */
class HAXCMSSiteMetadataTest extends TestCase
{
    private $haxcms;
    private $savedHaxcms;
    private $savedServer;
    private $tmpRoot;
    private $siteName = 'metasite';
    private $site;

    protected function setUp(): void
    {
        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        $this->savedServer = $_SERVER;
        unset($_SERVER['SCRIPT_NAME']);
        $this->tmpRoot = sys_get_temp_dir() . '/haxcms_metadata_' . uniqid();
        $this->buildSiteFixture($this->siteName);
        $this->haxcms = new HAXCMSMetadataTestHaxcms();
        $GLOBALS['HAXCMS'] = $this->haxcms;
        $this->site = new HAXCMSSiteMetadataTestSite();
        $this->site->load($this->tmpRoot, '/', $this->siteName);
    }

    protected function tearDown(): void
    {
        if (isset($this->savedHaxcms)) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
            $this->savedHaxcms = null;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        $_SERVER = $this->savedServer;
        $this->rrmdir($this->tmpRoot);
    }

    private function rrmdir($dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function siteDir(): string
    {
        return $this->tmpRoot . '/' . $this->siteName;
    }

    private function buildSiteFixture($name): void
    {
        $dir = $this->tmpRoot . '/' . $name;
        mkdir($dir . '/pages/item-page-1', 0777, true);
        mkdir($dir . '/pages/item-page-2', 0777, true);
        file_put_contents($dir . '/pages/item-page-1/index.html', '<p>Home content</p>');
        file_put_contents($dir . '/pages/item-page-2/index.html', '<p>Second content</p>');
        $manifest = (object) array(
            'id' => 'site-metadata-uuid',
            'title' => 'Meta Test Site',
            'author' => 'Tester',
            'description' => 'A site for metadata',
            'license' => 'by-sa',
            'metadata' => (object) array(
                'site' => (object) array(
                    'name' => $name,
                    'domain' => 'https://meta.example.com',
                    'settings' => (object) array(
                        'lang' => 'en',
                        'private' => false,
                        'canonical' => true,
                    ),
                ),
                'theme' => (object) array(
                    'path' => '@haxtheweb/base-theme/haxcms-theme.js',
                    'variables' => (object) array(
                        'hexCode' => '#81adc4',
                        'image' => 'https://example.com/banner.jpg',
                    ),
                ),
            ),
            'items' => array(
                (object) array(
                    'id' => 'item-page-1', 'title' => 'Home', 'slug' => 'home',
                    'location' => 'pages/item-page-1/index.html', 'order' => 0,
                    'parent' => null, 'indent' => 0, 'description' => 'Home page',
                    'metadata' => (object) array('created' => 1000, 'updated' => 2000),
                ),
                (object) array(
                    'id' => 'item-page-2', 'title' => 'Second', 'slug' => 'second',
                    'location' => 'pages/item-page-2/index.html', 'order' => 1,
                    'parent' => 'item-page-1', 'indent' => 1, 'description' => 'Second page',
                    'metadata' => (object) array('created' => 3000, 'updated' => 4000),
                ),
            ),
        );
        file_put_contents($dir . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
    }

    private function homePage()
    {
        return $this->site->loadNode('item-page-1');
    }

    private function extractJsonLd(string $metadata): array
    {
        $this->assertMatchesRegularExpression(
            '/<script type="application\/ld\+json">(.*?)<\/script>/s',
            $metadata
        );
        preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $metadata, $m);
        $decoded = json_decode($m[1], true);
        $this->assertIsArray($decoded);
        $this->assertSame('https://schema.org', $decoded['@context']);
        return $decoded['@graph'];
    }

    private function graphNodeByType(array $graph, string $type): array
    {
        foreach ($graph as $node) {
            if (isset($node['@type']) && $node['@type'] === $type) {
                return $node;
            }
        }
        $this->fail('No @graph node of type ' . $type);
    }

    // =========================================================================
    // Core head tags
    // =========================================================================

    public function testGetSiteMetadataReturnsCoreHeadTags(): void
    {
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertIsString($metadata);
        $this->assertStringContainsString('<meta charset="utf-8">', $metadata);
        $this->assertStringContainsString('<link rel="preload" href="./build.js" as="script" />', $metadata);
        $this->assertStringContainsString('<link rel="preload" href="./build-haxcms.js" as="script" />', $metadata);
        $this->assertStringContainsString('<meta name="generator" content="HAXcms" />', $metadata);
        $this->assertStringContainsString('<link rel="manifest" href="manifest.json" />', $metadata);
        $this->assertStringContainsString('<link rel="llms" href="llms.txt" title="LLM Content Map" />', $metadata);
        $this->assertStringContainsString('<link rel="alternate" type="text/markdown" href="llms.txt" title="Markdown Summary" />', $metadata);
        $this->assertStringContainsString('.well-known/agent-skills/index.json', $metadata);
    }

    public function testAPageHasAnAbsoluteCanonicalAndOgUrlOrNone(): void
    {
        // haxtheweb/issues#3559 S4: an empty href resolves to the site's home
        // page, so every page named the home page as its canonical
        $second = $this->site->loadNode('item-page-2');
        unset($this->site->manifest->metadata->site->domain);
        // a server that does not say what address was asked for
        $GLOBALS['HAXCMS']->uri = null;
        foreach (array(null, '', '/sites/test/second') as $domain) {
            $metadata = $this->site->getSiteMetadata($second, $domain);
            $this->assertStringNotContainsString('rel="canonical"', $metadata);
            $this->assertStringNotContainsString('og:url', $metadata);
        }
        $this->site->manifest->metadata->site->domain = 'https://unit.example';
        $metadata = $this->site->getSiteMetadata($second);
        $this->assertStringContainsString('<link rel="canonical" href="https://unit.example/second" />', $metadata);
        $this->assertStringContainsString('property="og:url" content="https://unit.example/second" />', $metadata);
    }

    // haxtheweb/issues#3593 T4: the Host a request arrives with is whatever
    // the caller sent (SCRIPT_URI is built from it), so a site with no Domain
    // set writes no canonical, og:url or structured data URL, and a site with
    // one uses it whatever host the request named. Same in haxcms-nodejs.
    public function testAPagesOwnAddressIsNeverReadFromTheRequest(): void
    {
        $had = array_key_exists('SCRIPT_URI', $_SERVER) ? $_SERVER['SCRIPT_URI'] : null;
        $_SERVER['SCRIPT_URI'] = 'https://caller-sent.example/sites/x/about';
        try {
            $page = $this->site->loadNode('item-page-2');
            $this->site->manifest->metadata->site->domain = '';
            $metadata = $this->site->getSiteMetadata($page);
            $this->assertStringNotContainsString('caller-sent.example', $metadata);
            $this->assertStringNotContainsString('rel="canonical"', $metadata);
            $this->assertStringNotContainsString('og:url', $metadata);
            $this->site->manifest->metadata->site->domain = 'https://unit.example';
            $named = $this->site->getSiteMetadata($page);
            $this->assertStringNotContainsString('caller-sent.example', $named);
            $this->assertStringContainsString('<link rel="canonical" href="https://unit.example/second" />', $named);
        } finally {
            if ($had === null) {
                unset($_SERVER['SCRIPT_URI']);
            } else {
                $_SERVER['SCRIPT_URI'] = $had;
            }
        }
    }

    public function testGetSiteMetadataCarriesTheViewTransitionMarkup(): void
    {
        // haxtheweb/issues#3468: once, after the boot imports
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $markup = HAXCMSSite::viewTransitionsMarkup();
        $this->assertNotSame('', $markup);
        $this->assertSame(1, substr_count($metadata, $markup));
        $boot = strpos($metadata, 'data-haxcms-boot');
        if ($boot !== false) {
            $this->assertLessThan(strpos($metadata, $markup), $boot);
        }
        $this->assertLessThan(strpos($metadata, 'rel="llms"'), strpos($metadata, $markup));
    }

    public function testGetSiteMetadataPreloadsActivePageSiteRelative(): void
    {
        $expected = '<link rel="preload" href="./pages/item-page-1/index.html" as="fetch" crossorigin="anonymous" fetchpriority="high" />';
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString($expected, $metadata);
        // the CDN base is for build assets only; page data stays on the site
        $viaCdn = $this->site->getSiteMetadata($this->homePage(), NULL, 'https://cdn.example/');
        $this->assertStringContainsString($expected, $viaCdn);
        $none = $this->site->getSiteMetadata(NULL);
        $this->assertStringNotContainsString('href="./pages/', $none);
    }

    public function testGetPreloadablePageLocationOnlyAllowsPlainRelativePaths(): void
    {
        $ok = new \stdClass();
        $ok->location = 'pages/a/index.html';
        $this->assertSame('pages/a/index.html', \HAXCMSSite::getPreloadablePageLocation($ok));
        foreach ([
            '',
            'hax-internal-route.html',
            '/pages/a/index.html',
            'https://evil.example/x.html',
            'pages/../../x.html',
            'pages\\a\\index.html',
            'pages/a/index.html?x=1',
            'pages/a/index.html#x',
            'pages/a/data.json',
        ] as $bad) {
            $item = new \stdClass();
            $item->location = $bad;
            $this->assertSame('', \HAXCMSSite::getPreloadablePageLocation($item), $bad);
        }
        $this->assertSame('', \HAXCMSSite::getPreloadablePageLocation(NULL));
        $num = new \stdClass();
        $num->location = 5;
        $this->assertSame('', \HAXCMSSite::getPreloadablePageLocation($num));
    }

    public function testGetSiteMetadataTitleCombinesSiteAndPageTitle(): void
    {
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString('<title>Meta Test Site | Home</title>', $metadata);
        $this->assertStringContainsString('<meta name="og:site_name" property="og:site_name" content="Meta Test Site" />', $metadata);
        $this->assertStringContainsString('<meta name="og:title" property="og:title" content="Home" />', $metadata);
        $this->assertStringContainsString('<meta name="apple-mobile-web-app-title" content="Home" />', $metadata);
    }

    public function testGetSiteMetadataDescriptionUsesPageDescription(): void
    {
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString('<meta name="description" content="Home page" />', $metadata);
        $this->assertStringContainsString('<meta name="og:description" property="og:description" content="Home page" />', $metadata);
    }

    public function testGetSiteMetadataRobotsDefaultsToIndexFollow(): void
    {
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString('<meta name="robots" content="index, follow" />', $metadata);
    }

    public function testGetSiteMetadataThemeColorFromThemeVariables(): void
    {
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString('<meta name="theme-color" content="#81adc4" />', $metadata);
        $this->assertStringContainsString('<meta name="msapplication-TileColor" content="#81adc4" />', $metadata);
    }

    public function testGetSiteMetadataDefaultIconPaths(): void
    {
        $metadata = $this->site->getSiteMetadata($this->homePage());
        // the boilerplate has no 16/32 icon; those sizes are the 32x32 favicon
        $this->assertStringContainsString('<link rel="icon" href="assets/favicon.png" />', $metadata);
        $this->assertStringNotContainsString('icon-16x16', $metadata);
        $this->assertStringContainsString('href="assets/icon-192x192.png"', $metadata);
    }

    public function testGetSiteMetadataCanonicalFromSiteDomainAndSlug(): void
    {
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString('<link rel="canonical" href="https://meta.example.com/home" />', $metadata);
    }

    public function testGetSiteMetadataNextAndPrevLinks(): void
    {
        // Home is the first item: it only gets a next link.
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString('<link rel="next" href="second" />', $metadata);
        $this->assertStringNotContainsString('<link rel="prev"', $metadata);
        // Second gets a prev link instead.
        $metadata = $this->site->getSiteMetadata($this->site->loadNode('item-page-2'));
        $this->assertStringContainsString('<link rel="prev" href="home" />', $metadata);
        $this->assertStringNotContainsString('<link rel="next"', $metadata);
    }

    /**
     * Prev, next and the front page follow the outline, not the order pages
     * are stored in (haxtheweb/issues#3593). Same case as haxcms-nodejs
     * test/unit/haxcms-site-operations.test.cjs.
     */
    public function testGetSiteMetadataPrevNextAndFrontPageFollowTheOutline(): void
    {
        $page = function ($id, $parent, $order, $published = true) {
            return (object) array(
                'id' => $id,
                'parent' => $parent,
                'order' => $order,
                'indent' => $parent ? 1 : 0,
                'title' => $id,
                'slug' => $parent ? $parent . '/' . $id : $id,
                'location' => 'pages/' . $id . '/index.html',
                'metadata' => (object) ($published ? array() : array('published' => false)),
            );
        };
        // stored the way a Kit stores them: a sub-page first, top-level pages
        // and sub-pages mixed
        $this->site->manifest->items = array(
            $page('kid-a', 'journal', 0),
            $page('home', null, 0),
            $page('kid-b', 'journal', 1),
            $page('talk', null, 1),
            $page('draft', null, 2, false),
            $page('journal', null, 3),
            $page('about', null, 4),
        );
        $links = function ($id) {
            foreach ($this->site->manifest->items as $item) {
                if ($item->id === $id) {
                    $html = $this->site->getSiteMetadata($item);
                    preg_match('/<link rel="prev" href="([^"]*)"/', $html, $prev);
                    preg_match('/<link rel="next" href="([^"]*)"/', $html, $next);
                    preg_match('/property="og:type" content="([^"]*)"/', $html, $type);
                    return array($prev[1] ?? null, $next[1] ?? null, $type[1] ?? null);
                }
            }
            return null;
        };
        $this->assertSame(array(null, 'talk', 'website'), $links('home'));
        // the unpublished page between them is skipped
        $this->assertSame(array('home', 'journal', 'article'), $links('talk'));
        $this->assertSame(array('talk', 'journal/kid-a', 'article'), $links('journal'));
        // the page stored first is a sub-page, not the front page
        $this->assertSame(array('journal', 'journal/kid-b', 'article'), $links('kid-a'));
        $this->assertSame(array('journal/kid-a', 'about', 'article'), $links('kid-b'));
        $this->assertSame(array('journal/kid-b', null, 'article'), $links('about'));
        // a page visitors can't open names no neighbours
        $draft = $links('draft');
        $this->assertNull($draft[0]);
        $this->assertNull($draft[1]);
    }

    /**
     * A title with a double quote leaves valid JSON-LD (haxtheweb/issues#3593).
     */
    public function testGetSiteMetadataJsonLdStaysValidWithQuotedTitles(): void
    {
        $this->site->manifest->title = 'Rerun "quoted" & done';
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertSame(1, preg_match('/<script type="application\/ld\+json">(.*?)<\/script>/s', $metadata, $found));
        $data = json_decode($found[1], true);
        $this->assertIsArray($data);
        $names = array_column($data['@graph'], 'name');
        $this->assertContains('Rerun "quoted" & done', $names);
    }

    public function testGetSiteMetadataLicenseLink(): void
    {
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString(
            '<link rel="license" href="https://creativecommons.org/licenses/by-sa/4.0/" title="Creative Commons: Attribution-ShareAlike" />',
            $metadata
        );
    }

    public function testGetSiteMetadataSocialImageFromThemeBanner(): void
    {
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString('<meta name="og:image" property="og:image" content="https://example.com/banner.jpg" />', $metadata);
        $this->assertStringContainsString('<meta name="twitter:image" property="twitter:image" content="https://example.com/banner.jpg" />', $metadata);
    }

    public function testGetSiteMetadataEmitsAlternateFormatLinkTags(): void
    {
        // Only index.html exists, so just the html alternate is emitted.
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString('<link rel="alternate" type="text/html" href="/home.html" />', $metadata);
        $this->assertStringNotContainsString('type="text/markdown" href="/home.md"', $metadata);
    }

    // =========================================================================
    // Modulepreload + content-tag preloads
    // =========================================================================

    public function testGetSiteMetadataShellModulepreloadEmission(): void
    {
        $this->haxcms->shellPaths = array('@haxtheweb/haxcms-elements/lib/base-haxcms.js');
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString(
            '  <link rel="modulepreload" href="./build/es6/node_modules/@haxtheweb/haxcms-elements/lib/base-haxcms.js" crossorigin="anonymous" />',
            $metadata
        );
    }

    public function testGetSiteMetadataContentTagPreloadFromPageMarkup(): void
    {
        file_put_contents(
            $this->siteDir() . '/pages/item-page-1/index.html',
            '<p>x</p><video-player></video-player>'
        );
        // Tag extraction quirks: '<video-player>' yields '<video-player', while
        // '</video-player>' loses its '<' entirely when '</' is stripped, yielding
        // 'video-player'. Both resolve to the same path so the preload is deduped.
        $this->haxcms->contentTagPaths['<video-player'] = '@haxtheweb/video-player/video-player.js';
        $this->haxcms->contentTagPaths['video-player'] = '@haxtheweb/video-player/video-player.js';
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertSame(array('<video-player', 'video-player'), $this->haxcms->contentTagRequests);
        // modulepreload only: a preload as=script for the same URL is a
        // second request the module loader never reuses
        $this->assertStringNotContainsString(
            'video-player/video-player.js" as="script"',
            $metadata
        );
        $this->assertStringContainsString(
            '<link rel="modulepreload" href="./build/es6/node_modules/@haxtheweb/video-player/video-player.js" crossorigin="anonymous" />',
            $metadata
        );
    }

    public function testGetSiteMetadataContentTagPreloadDedupedAgainstShellSet(): void
    {
        file_put_contents(
            $this->siteDir() . '/pages/item-page-1/index.html',
            '<video-player></video-player>'
        );
        $shared = '@haxtheweb/video-player/video-player.js';
        $this->haxcms->shellPaths = array($shared);
        $this->haxcms->contentTagPaths['<video-player'] = $shared;
        $metadata = $this->site->getSiteMetadata($this->homePage());
        // Only the shell modulepreload remains; no duplicate preload pair.
        $this->assertSame(1, substr_count($metadata, $shared));
    }

    public function testGetSiteMetadataDuplicateTagsEmittedOnce(): void
    {
        file_put_contents(
            $this->siteDir() . '/pages/item-page-1/index.html',
            '<video-player>one</video-player><video-player>two</video-player>'
        );
        $this->haxcms->contentTagPaths['<video-player'] = '@haxtheweb/video-player/video-player.js';
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertSame(1, substr_count($metadata, 'video-player/video-player.js"'));
    }

    // =========================================================================
    // Settings-driven variations
    // =========================================================================

    public function testGetSiteMetadataPrivateSiteNoindex(): void
    {
        $this->site->manifest->metadata->site->settings->private = true;
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString('<meta name="robots" content="none" />', $metadata);
    }

    public function testGetSiteMetadataCanonicalOnWhenSettingMissing(): void
    {
        // sites made before createSite stored the flag still get a canonical
        unset($this->site->manifest->metadata->site->settings->canonical);
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString('rel="canonical"', $metadata);
    }

    public function testGetSiteMetadataSocialAndPreconnectHints(): void
    {
        $metadata = $this->site->getSiteMetadata($this->homePage());
        // twitter:site is an @handle, never a URL; HAXcms has none to give
        $this->assertStringNotContainsString('twitter:site', $metadata);
        $this->assertStringContainsString('<meta name="og:type" property="og:type" content="website" />', $metadata);
        // HAX serves its own fonts (webcomponents d-d-d/lib/fonts): a site
        // never opens a connection to Google Fonts
        $this->assertStringNotContainsString('fonts.googleapis.com', $metadata);
        $this->assertStringNotContainsString('fonts.gstatic.com', $metadata);
        $this->assertStringNotContainsString('cdnjs.cloudflare.com', $metadata);
    }

    public function testGetSiteMetadataCanonicalDisabledOmitsCanonical(): void
    {
        $this->site->manifest->metadata->site->settings->canonical = false;
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringNotContainsString('rel="canonical"', $metadata);
    }

    public function testGetSiteMetadataCustomThemePathEmitsDirectLinks(): void
    {
        $this->site->manifest->metadata->theme->path = './custom/build/custom.es6.js';
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString(
            '<link rel="modulepreload" href="./custom/build/custom.es6.js" crossorigin="anonymous" />',
            $metadata
        );
        $this->assertStringNotContainsString(
            '<link rel="preload" href="./custom/build/custom.es6.js"',
            $metadata
        );
        // Registry-prefixed preload for the old theme must not be emitted.
        $this->assertStringNotContainsString(
            'build/es6/node_modules/@haxtheweb/base-theme/haxcms-theme.js',
            $metadata
        );
    }

    public function testGetSiteMetadataNewPageTitleFallsBackToSiteTitle(): void
    {
        $page = $this->homePage();
        $page->title = 'New item';
        $metadata = $this->site->getSiteMetadata($page);
        $this->assertStringContainsString('<title>Meta Test Site</title>', $metadata);
        $this->assertStringContainsString('<meta name="og:title" property="og:title" content="Meta Test Site" />', $metadata);
    }

    public function testGetSiteMetadataPageNamedLikeSiteTitlesOnce(): void
    {
        // a homepage named the same as its site reads "Site", not "Site | Site"
        $page = $this->homePage();
        $page->title = ' Meta Test Site ';
        $metadata = $this->site->getSiteMetadata($page);
        $this->assertStringContainsString('<title>Meta Test Site</title>', $metadata);
        $this->assertStringNotContainsString('Meta Test Site | ', $metadata);
    }

    public function testGetSiteMetadataNullPageUsesManifestDefaults(): void
    {
        $metadata = $this->site->getSiteMetadata();
        $this->assertStringContainsString('<title>Meta Test Site</title>', $metadata);
        $this->assertStringContainsString('<meta name="description" content="A site for metadata" />', $metadata);
    }

    public function testGetSiteMetadataCdnParameterOverridesBase(): void
    {
        $this->haxcms->shellPaths = array('@haxtheweb/haxcms-elements/lib/base-haxcms.js');
        $metadata = $this->site->getSiteMetadata($this->homePage(), null, 'https://cdn.example.com/');
        $this->assertStringContainsString('<link rel="preconnect" crossorigin href="https://cdn.example.com/">', $metadata);
        $this->assertStringContainsString('<link rel="preload" href="https://cdn.example.com/build.js" as="script" />', $metadata);
        $this->assertStringContainsString(
            'href="https://cdn.example.com/build/es6/node_modules/@haxtheweb/haxcms-elements/lib/base-haxcms.js"',
            $metadata
        );
    }

    public function testGetSiteMetadataExplicitDomainUsedForCanonical(): void
    {
        $this->site->manifest->metadata->site->domain = '';
        $metadata = $this->site->getSiteMetadata($this->homePage(), 'https://other.example.com');
        // Without a site domain, the canonical is the bare domain (no slug appended).
        $this->assertStringContainsString('<link rel="canonical" href="https://other.example.com" />', $metadata);
    }

    // =========================================================================
    // JSON-LD structured data
    // =========================================================================

    public function testGetSiteMetadataJsonLdGraphNodes(): void
    {
        $graph = $this->extractJsonLd($this->site->getSiteMetadata($this->homePage()));
        $types = array_map(function ($node) {
            return $node['@type'];
        }, $graph);
        $this->assertContains('Person', $types);
        $this->assertContains('Organization', $types);
        $this->assertContains('WebSite', $types);
        $this->assertContains('BreadcrumbList', $types);
        $this->assertContains('WebPage', $types);
    }

    public function testGetSiteMetadataJsonLdWebPageNode(): void
    {
        $graph = $this->extractJsonLd($this->site->getSiteMetadata($this->homePage()));
        $webPage = $this->graphNodeByType($graph, 'WebPage');
        $this->assertSame('https://meta.example.com/home#webpage', $webPage['@id']);
        $this->assertSame('https://meta.example.com/home', $webPage['url']);
        $this->assertSame('Home', $webPage['name']);
        $this->assertSame('Home page', $webPage['description']);
        $this->assertSame('en', $webPage['inLanguage']);
        $this->assertSame('1970-01-01T00:16:40.000Z', $webPage['datePublished']);
        $this->assertSame('1970-01-01T00:33:20.000Z', $webPage['dateModified']);
        $this->assertSame('item-page-1', $webPage['identifier']);
        $this->assertSame('https://meta.example.com#website', $webPage['isPartOf']['@id']);
    }

    public function testGetSiteMetadataJsonLdWebSiteSearchAction(): void
    {
        $graph = $this->extractJsonLd($this->site->getSiteMetadata($this->homePage()));
        $webSite = $this->graphNodeByType($graph, 'WebSite');
        $this->assertSame('https://meta.example.com#website', $webSite['@id']);
        $this->assertSame('https://meta.example.com', $webSite['url']);
        $this->assertSame('Meta Test Site', $webSite['name']);
        $this->assertSame('en', $webSite['inLanguage']);
        $this->assertSame(
            'https://meta.example.com/x/displays/search?search={search_term_string}',
            $webSite['potentialAction']['target']['urlTemplate']
        );
        $this->assertSame('required name=search_term_string', $webSite['potentialAction']['query-input']);
    }

    public function testGetSiteMetadataJsonLdBreadcrumbTrailForNestedPage(): void
    {
        $graph = $this->extractJsonLd($this->site->getSiteMetadata($this->site->loadNode('item-page-2')));
        $breadcrumb = $this->graphNodeByType($graph, 'BreadcrumbList');
        $this->assertSame('https://meta.example.com/second#breadcrumb', $breadcrumb['@id']);
        $this->assertSame('Meta Test Site', $breadcrumb['itemListElement'][0]['name']);
        $this->assertSame('Home', $breadcrumb['itemListElement'][1]['name']);
        $this->assertSame('https://meta.example.com/home', $breadcrumb['itemListElement'][1]['item']);
        $this->assertSame('Second', $breadcrumb['itemListElement'][2]['name']);
        $this->assertSame('https://meta.example.com/second', $breadcrumb['itemListElement'][2]['item']);
    }

    public function testGetSiteMetadataJsonLdAuthorFromObjectAuthor(): void
    {
        $this->site->manifest->author = (object) array(
            'name' => 'Test Author',
            'email' => 'author@example.com',
            'socialLink' => 'https://x.com/author',
            'image' => 'https://example.com/author.png',
        );
        $graph = $this->extractJsonLd($this->site->getSiteMetadata($this->homePage()));
        $author = $this->graphNodeByType($graph, 'Person');
        $this->assertSame('https://meta.example.com#author', $author['@id']);
        $this->assertSame('Test Author', $author['name']);
        // author email is deliberately not published in structured data
        $this->assertArrayNotHasKey('email', $author);
        $this->assertSame(array('https://x.com/author'), $author['sameAs']);
        $this->assertSame('https://example.com/author.png', $author['image']['url']);
    }

    public function testGetSiteMetadataJsonLdSameAsOnOrganizationAndPerson(): void
    {
        // haxtheweb/issues#3367: the site's profiles elsewhere go on the
        // Organization node; both author social links go on the Person
        $this->site->manifest->metadata->site->sameAs = array(
            'https://github.com/haxtheweb',
            'javascript:alert(1)',
            'https://www.linkedin.com/company/haxtheweb',
        );
        $this->site->manifest->metadata->author = (object) array(
            'name' => 'Author',
            'socialLink' => 'https://mastodon.social/@author',
            'socialLink2' => 'https://github.com/author',
        );
        $graph = $this->extractJsonLd($this->site->getSiteMetadata($this->homePage()));
        $this->assertSame(
            array('https://github.com/haxtheweb', 'https://www.linkedin.com/company/haxtheweb'),
            $this->graphNodeByType($graph, 'Organization')['sameAs']
        );
        $this->assertSame(
            array('https://mastodon.social/@author', 'https://github.com/author'),
            $this->graphNodeByType($graph, 'Person')['sameAs']
        );
        unset($this->site->manifest->metadata->site->sameAs);
        $plain = $this->extractJsonLd($this->site->getSiteMetadata($this->homePage()));
        $this->assertArrayNotHasKey('sameAs', $this->graphNodeByType($plain, 'Organization'));
    }

    public function testGetSiteMetadataJsonLdOrganizationDescriptionAndContactPoint(): void
    {
        // same behavior as haxcms-nodejs: the site's description, and its
        // published Contact page (never the author's email) as contactPoint
        $this->site->manifest->description = '  A site about units.  ';
        $contact = $this->site->manifest->items[1];
        $contact->slug = '/contact/';
        $contact->metadata->published = true;
        $org = $this->graphNodeByType($this->extractJsonLd($this->site->getSiteMetadata($this->homePage())), 'Organization');
        $this->assertSame('A site about units.', $org['description']);
        $this->assertSame(
            array('@type' => 'ContactPoint', 'contactType' => 'customer support', 'url' => 'https://meta.example.com/contact'),
            $org['contactPoint']
        );
        $this->assertDoesNotMatchRegularExpression('/mailto:|[\w.+-]+@[\w-]+\.[\w.]+/', json_encode($org));
        // an unpublished Contact page is not offered
        $contact->metadata->published = false;
        $org = $this->graphNodeByType($this->extractJsonLd($this->site->getSiteMetadata($this->homePage())), 'Organization');
        $this->assertArrayNotHasKey('contactPoint', $org);
        // no description and no Contact page: neither key
        $this->site->manifest->description = '';
        $contact->slug = 'elsewhere';
        $contact->metadata->published = true;
        $org = $this->graphNodeByType($this->extractJsonLd($this->site->getSiteMetadata($this->homePage())), 'Organization');
        $this->assertArrayNotHasKey('description', $org);
        $this->assertArrayNotHasKey('contactPoint', $org);
    }

    public function testGetSiteMetadataSaysPublicSitesAreFreeToRead(): void
    {
        // same behavior as haxcms-nodejs: a free-access flag and a zero-price
        // Offer on the WebSite node; a private site says nothing about access
        $webSite = $this->graphNodeByType($this->extractJsonLd($this->site->getSiteMetadata($this->homePage())), 'WebSite');
        $this->assertTrue($webSite['isAccessibleForFree']);
        $this->assertSame(
            array(
                '@type' => 'Offer',
                'price' => '0',
                'priceCurrency' => 'USD',
                'availability' => 'https://schema.org/InStock',
                'url' => $webSite['url'],
                'description' => 'Free to read; no account or payment needed.',
            ),
            $webSite['offers']
        );
        $this->site->manifest->metadata->site->settings->private = true;
        $webSite = $this->graphNodeByType($this->extractJsonLd($this->site->getSiteMetadata($this->homePage())), 'WebSite');
        $this->assertArrayNotHasKey('isAccessibleForFree', $webSite);
        $this->assertArrayNotHasKey('offers', $webSite);
    }

    public function testGetArdCatalogListsSkillsAndThePublicApi(): void
    {
        $skills = $this->siteDir() . '/.well-known/agent-skills';
        mkdir($skills, 0777, true);
        file_put_contents($skills . '/index.json', json_encode(array(
            'skills' => array(
                array('name' => 'hax-site-structure', 'type' => 'skill-md', 'description' => 'Read a HAX site.', 'url' => 'hax-site-structure/SKILL.md'),
                array('name' => 'escape', 'url' => '../../outside.md'),
                array('name' => 'elsewhere', 'url' => 'https://example.com/SKILL.md'),
            ),
        )));
        $expected = <<<'JSON'
{
    "specVersion": "1.0",
    "host": {
        "displayName": "Meta Test Site",
        "documentationUrl": "https://meta.example.com/sites/meta/llms.txt"
    },
    "entries": [
        {
            "identifier": "urn:air:meta.example.com:api:sites.meta.site",
            "displayName": "Meta Test Site site API",
            "type": "application/vnd.oai.openapi+json",
            "url": "https://meta.example.com/sites/meta/x/api/openapi.json?profile=public",
            "description": "Read this site's pages, outline and search without logging in.",
            "representativeQueries": [
                "What is on Meta Test Site?",
                "Search the pages of Meta Test Site"
            ],
            "tags": [
                "haxcms",
                "openapi",
                "read-only"
            ],
            "auth": {
                "status": "none"
            }
        },
        {
            "identifier": "urn:air:meta.example.com:skill:sites.meta.hax-site-structure",
            "displayName": "hax-site-structure",
            "type": "application/agent-skills+md",
            "url": "https://meta.example.com/sites/meta/.well-known/agent-skills/hax-site-structure/SKILL.md",
            "tags": [
                "haxcms",
                "agent-skill"
            ],
            "description": "Read a HAX site.",
            "representativeQueries": [
                "How is a HAXcms site laid out on disk?",
                "Where is a page's content kept in a HAX site?"
            ]
        }
    ]
}

JSON;
        // the same bytes haxcms-nodejs writes for this site
        $this->assertSame($expected, $this->site->getArdCatalog('https://meta.example.com/sites/meta/'));
        // the static copy leaves the API out
        $static = json_decode($this->site->getArdCatalog('https://meta.example.com/sites/meta/', array('staticHost' => true)), true);
        $this->assertCount(1, $static['entries']);
        $this->assertSame('application/agent-skills+md', $static['entries'][0]['type']);
        // relative or non-http addresses, and private sites, get none
        $this->assertSame('', $this->site->getArdCatalog('/sites/meta/'));
        $this->assertSame('', $this->site->getArdCatalog('ftp://meta.example.com/'));
        $this->site->manifest->metadata->site->settings->private = true;
        $this->assertSame('', $this->site->getArdCatalog('https://meta.example.com/'));
    }

    public function testRepresentativeQueriesNameTheSiteAndNothingIsMadeUp(): void
    {
        $this->assertSame(
            array('What is on Cats?', 'Search the pages of Cats', 'What does Cats say about fur?', 'What does Cats say about naps?', 'What does Cats say about toys?'),
            HAXCMSSiteDiscovery::representativeQueries('site', 'Cats', array('fur', 'naps', 'toys', 'fish'))
        );
        $this->assertCount(2, HAXCMSSiteDiscovery::representativeQueries('site', 'Cats'));
        $this->assertCount(2, HAXCMSSiteDiscovery::representativeQueries('mcp', 'mcp.example.com'));
        $this->assertCount(2, HAXCMSSiteDiscovery::representativeQueries('skill', 'hax-a11y-audit'));
        // a skill the site added itself goes without
        $this->assertSame(array(), HAXCMSSiteDiscovery::representativeQueries('skill', 'my-own-skill'));
    }

    public function testStaticCopyDescribesItsFilesWithOpenApi(): void
    {
        // haxtheweb/issues#3550: the files a static copy ships are its
        // readable data; openapi.json says how to read them
        $doc = json_decode($this->site->getStaticOpenApi('https://meta.example.com/sites/meta/'), true);
        $this->assertSame('3.1.0', $doc['openapi']);
        $this->assertSame('https://meta.example.com/sites/meta', $doc['servers'][0]['url']);
        $this->assertSame(
            array('/site.json', '/{slug}.md', '/llms.txt', '/llms-full.txt', '/lunrSearchIndex.json'),
            array_keys($doc['paths'])
        );
        foreach ($doc['paths'] as $route) {
            // files are read, never written; a missing one is the host's page
            $this->assertSame(array('get'), array_keys($route));
            $this->assertSame(array(), $route['get']['security']);
            $this->assertSame(array('text/html'), array_keys($route['get']['responses']['404']['content']));
        }
        $this->assertStringNotContainsString('x/api', json_encode($doc));
        // without an absolute address the document is relative to itself
        $relative = json_decode($this->site->getStaticOpenApi(''), true);
        $this->assertSame('.', $relative['servers'][0]['url']);
        // the same bytes haxcms-nodejs writes for this site (the same two
        // numbers are in its static-pages test)
        $this->assertSame(
            'fb2364b3d23db33a0e1bb10b380f76c4c7154503be5b7e01cfeb4a4c96935fa5',
            hash('sha256', $this->site->getStaticOpenApi('https://meta.example.com/sites/meta/'))
        );
        $this->assertSame(
            'a10eec8cc2627ff1edf92ca8fe82258ba4343cabccf82a609e26fc35d63d98ee',
            hash('sha256', $this->site->getStaticApiCatalog('https://meta.example.com/sites/meta/'))
        );
        $catalog = json_decode($this->site->getStaticApiCatalog('https://meta.example.com/sites/meta/'), true);
        $this->assertSame('https://meta.example.com/sites/meta/', $catalog['linkset'][0]['anchor']);
        $this->assertSame('https://meta.example.com/sites/meta/openapi.json', $catalog['linkset'][0]['service-desc'][0]['href']);
        // the static discovery catalog and llms.txt name it only when told one ships
        $static = json_decode($this->site->getArdCatalog('https://meta.example.com/sites/meta/', array('staticHost' => true, 'openapi' => true)), true);
        $this->assertSame('urn:air:meta.example.com:api:sites.meta.site', $static['entries'][0]['identifier']);
        $this->assertSame('https://meta.example.com/sites/meta/openapi.json', $static['entries'][0]['url']);
        $this->assertSame('', $this->site->getArdCatalog('https://meta.example.com/sites/meta/', array('staticHost' => true)));
        $llms = $this->site->getLLMSTxt('https://meta.example.com/sites/meta/', array('staticHost' => true, 'openapi' => true));
        $this->assertStringContainsString('- [openapi.json](https://meta.example.com/sites/meta/openapi.json): ', $llms);
        $this->assertStringNotContainsString('openapi.json', $this->site->getLLMSTxt('https://meta.example.com/sites/meta/', array('staticHost' => true)));
        $this->assertStringNotContainsString('openapi.json', $this->site->getLLMSTxt('https://meta.example.com/sites/meta/', array('openapi' => true)));
        // relative addresses and private sites
        $this->assertSame('', $this->site->getStaticApiCatalog('/sites/meta/'));
        $this->site->manifest->metadata->site->settings->private = true;
        $this->assertSame('', $this->site->getStaticOpenApi('https://meta.example.com/'));
        $this->assertSame('', $this->site->getStaticApiCatalog('https://meta.example.com/'));
    }

    public function testKeywordsGoInTheHeadAndStructuredData(): void
    {
        // haxtheweb/issues#3550: same output as haxcms-nodejs
        $this->site->manifest->metadata->site->keywords = array('HAX', 'web components', 'a "quoted" <one>');
        $html = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString('<meta name="keywords" content="HAX, web components, a quoted one" />', $html);
        $graph = $this->extractJsonLd($html);
        $this->assertSame('HAX, web components, a quoted one', $this->graphNodeByType($graph, 'WebSite')['keywords']);
        $this->assertSame(array('HAX', 'web components', 'a quoted one'), $this->graphNodeByType($graph, 'Organization')['knowsAbout']);
        unset($this->site->manifest->metadata->site->keywords);
        $html = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringNotContainsString('name="keywords"', $html);
        $this->assertStringNotContainsString('knowsAbout', $html);
    }

    public function testKeywordAndMcpNormalizersMatchNode(): void
    {
        $this->assertSame(
            array('HAX', 'web components', 'OER', 'scriptx/script', 'a'),
            HAXCMSSiteDiscovery::normalizeKeywords("HAX, web  components\nOER,hax,, <script>x</script>,{a}")
        );
        $this->assertSame(array('A', 'b'), HAXCMSSiteDiscovery::normalizeKeywords(array('A', 3, null, 'b', 'a')));
        $this->assertSame(array(str_repeat('é', 64)), HAXCMSSiteDiscovery::normalizeKeywords(array(str_repeat('é', 64))));
        $this->assertSame(array(), HAXCMSSiteDiscovery::normalizeKeywords(array(str_repeat('é', 65))));
        $this->assertSame(
            array('https://mcp.hax.cloud/mcp', 'https://a.example/mcp', 'https://b.example/mcp', 'https://c.example/mcp'),
            HAXCMSSiteDiscovery::normalizeMcpServers(array(
                'https://mcp.hax.cloud/mcp', 'http://plain.example/mcp', 'https://user:pw@example.com/mcp',
                'javascript:alert(1)', 'https://a.example/mcp', 'https://b.example/mcp',
                'https://c.example/mcp', 'https://d.example/mcp',
            ))
        );
    }

    public function testListedMcpServersGetCardsAnArdEntryAndAnLlmsLine(): void
    {
        $this->site->manifest->metadata->site->mcp = array('https://mcp.hax.cloud/mcp', 'https://b.example/mcp');
        $cards = $this->site->getMcpServerCards();
        $this->assertSame(
            array('.well-known/mcp/server-card.json', '.well-known/mcp/server-card-2.json'),
            array_column($cards, 'path')
        );
        // the same bytes haxcms-nodejs writes (the numbers are in its
        // static-pages test)
        $this->assertSame('5beb85ec99dbfe54fd0a332ad2361539c624832fb14a23ed89b9543e167e9341', hash('sha256', $cards[0]['text'] . $cards[1]['text']));
        $this->assertSame('b590e48694b4822d0d0bcabc08940084461643048ec03ff3c5800b580c93bfe1', hash('sha256', $this->site->getArdCatalog('https://meta.example.com/sites/meta/')));
        $llms = $this->site->getLLMSTxt('https://meta.example.com/sites/meta/');
        $this->assertStringContainsString("## MCP servers\n- [mcp.hax.cloud](https://mcp.hax.cloud/mcp): ", $llms);
        // written on rebuild and cleared when no longer listed; a site's own
        // card is never touched
        $folder = $this->siteDir() . '/.well-known/mcp';
        $this->site->writeMcpServerCards();
        $this->assertFileExists($folder . '/server-card.json');
        $this->assertFileExists($folder . '/server-card-2.json');
        $this->site->manifest->metadata->site->mcp = array('https://mcp.hax.cloud/mcp');
        $this->site->writeMcpServerCards();
        $this->assertFileDoesNotExist($folder . '/server-card-2.json');
        file_put_contents($folder . '/server-card.json', '{"name":"mine"}');
        $this->site->writeMcpServerCards();
        $this->assertSame('{"name":"mine"}', file_get_contents($folder . '/server-card.json'));
        unset($this->site->manifest->metadata->site->mcp);
        $this->site->writeMcpServerCards();
        $this->assertSame('{"name":"mine"}', file_get_contents($folder . '/server-card.json'));
        $this->assertStringNotContainsString('MCP servers', $this->site->getLLMSTxt(''));
    }

    public function testLlmsTxtKeepsALargeSitesPageListUnderTheBudget(): void
    {
        // same stages as haxcms-nodejs: summaries go first, then deeper
        // levels, and a note says where every page is
        $make = function ($count, $describe) {
            $items = array();
            for ($i = 0; $i < $count; $i++) {
                $top = ($i % 10) === 0;
                $items[] = (object) array(
                    'id' => 'big-' . $i,
                    'indent' => $top ? 0 : 1,
                    'location' => 'pages/big-' . $i . '/index.html',
                    'order' => $i,
                    'parent' => $top ? null : 'big-' . ($i - ($i % 10)),
                    'title' => 'Page number ' . $i,
                    'slug' => 'page-' . $i,
                    'description' => $describe ? 'A summary of page ' . $i . ' ' . str_repeat('x', 200) : '',
                    'metadata' => (object) array(),
                );
            }
            return $items;
        };
        $pages = function ($text) {
            $from = strpos($text, '## Pages');
            return substr($text, $from, strpos($text, '## Optional') - $from);
        };
        $this->site->manifest->items = $make(20, true);
        $text = $this->site->getLLMSTxt('https://meta.example.com/');
        $this->assertStringNotContainsString('too large to list', $text);
        $this->assertStringContainsString(str_repeat('x', 200), $text);

        $this->site->manifest->items = $make(600, true);
        $text = $this->site->getLLMSTxt('https://meta.example.com/');
        $this->assertLessThan(80000, strlen($pages($text)));
        $this->assertStringNotContainsString(str_repeat('x', 200), $text);
        $this->assertStringContainsString('[Page number 599]', $text);
        $this->assertStringContainsString('- [Every page](https://meta.example.com/llms-full.txt): This site is too large to list in full here', $text);

        $this->site->manifest->items = $make(3000, false);
        $text = $this->site->getLLMSTxt('https://meta.example.com/');
        $this->assertLessThan(80000, strlen($pages($text)));
        $this->assertStringContainsString('[Page number 2990]', $text);
        $this->assertStringNotContainsString('[Page number 2991]', $text);
        $this->assertLessThan(90000, strlen($text));
    }

    public function testGetSiteMetadataJsonLdOmitsPersonWithoutAuthor(): void
    {
        $this->site->manifest->author = '';
        $graph = $this->extractJsonLd($this->site->getSiteMetadata($this->homePage()));
        $types = array_map(function ($node) {
            return $node['@type'];
        }, $graph);
        $this->assertNotContains('Person', $types);
    }

    public function testGetSiteMetadataTwitterCreatorFromTwitterSocialLink(): void
    {
        $this->site->manifest->metadata->author = (object) array(
            'socialLink' => 'https://twitter.com/tester',
        );
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertStringContainsString('<meta name="twitter:creator" content="@tester" />', $metadata);
    }

    // =========================================================================
    // Event dispatch
    // =========================================================================

    public function testGetSiteMetadataPreloadsDDDRobotoOnlyForSitesOnDDDFonts(): void
    {
        $font = $this->tmpRoot . '/roboto-latin-wght-normal.woff2';
        $registry = $this->tmpRoot . '/designSystems.json';
        file_put_contents($font, '');
        file_put_contents($registry, json_encode(array(
            'carbon' => array('name' => 'carbon', 'theme' => 'carbon-theme'),
        )));
        $this->site->buildFiles = array(
            HAXCMSSite::DDD_FONT_PRELOAD => $font,
            '@haxtheweb/haxcms-elements/lib/designSystems.json' => $registry,
        );
        $preload = function ($base) {
            return '<link rel="preload" href="' . $base . 'build/es6/node_modules/@haxtheweb/d-d-d/lib/fonts/roboto/roboto-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin="anonymous" />';
        };
        $theme = $this->site->manifest->metadata->theme;
        $theme->element = 'clean-one';
        $theme->designSystem = '';
        $this->assertStringContainsString($preload('./'), $this->site->getSiteMetadata($this->homePage()));
        // served from the CDN: the font comes from there too
        $this->assertStringContainsString(
            $preload('https://cdn.example/'),
            $this->site->getSiteMetadata($this->homePage(), NULL, 'https://cdn.example/')
        );
        $theme->designSystem = 'ddd';
        $this->assertStringContainsString($preload('./'), $this->site->getSiteMetadata($this->homePage()));
        // another design system brings its own fonts
        $theme->designSystem = 'carbon';
        $this->assertStringNotContainsString('as="font"', $this->site->getSiteMetadata($this->homePage()));
        // so does a bridged theme
        $theme->designSystem = '';
        $theme->element = 'carbon-theme';
        $this->assertStringNotContainsString('as="font"', $this->site->getSiteMetadata($this->homePage()));
        // a build without the font gets no preload (no 404)
        $theme->element = 'clean-one';
        unset($this->site->buildFiles[HAXCMSSite::DDD_FONT_PRELOAD]);
        $this->assertStringNotContainsString('as="font"', $this->site->getSiteMetadata($this->homePage()));
    }

    public function testGetSiteMetadataDispatchesEventWithResult(): void
    {
        $metadata = $this->site->getSiteMetadata($this->homePage());
        $this->assertCount(1, $this->haxcms->dispatchedEvents);
        $this->assertSame('haxcms-site-metadata', $this->haxcms->dispatchedEvents[0]['event']);
        $this->assertSame($metadata, $this->haxcms->dispatchedEvents[0]['value']);
    }
}

/**
 * HAXCMSSite test subclass: metadata rendering is exercised through the real
 * implementation against the temp fixture; only local build lookups can be
 * pointed at fixture files.
 */
class HAXCMSSiteMetadataTestSite extends HAXCMSSite
{
    // build-relative path => absolute fixture path; NULL uses the real lookup
    public $buildFiles = NULL;

    public function localBuildFile($rel)
    {
        if (is_array($this->buildFiles)) {
            return array_key_exists($rel, $this->buildFiles) ? $this->buildFiles[$rel] : NULL;
        }
        return parent::localBuildFile($rel);
    }
}

/**
 * HAXCMS collaborator mock for metadata rendering: configurable URI/CDN,
 * recorded shell + content-tag path lookups, and recorded dispatchEvent calls.
 */
class HAXCMSMetadataTestHaxcms extends OperationsTestHaxcms
{
    public $cdn = './';
    public $uri = 'https://meta.example.com';
    public $shellPaths = array('@haxtheweb/haxcms-elements/lib/base-haxcms.js');
    public $contentTagPaths = array();
    public $contentTagRequests = array();
    public $dispatchedEvents = array();

    public function getURI()
    {
        return $this->uri;
    }

    public function buildShellModulepreloadPaths($site, $base = './', $themePath = '', $cap = 12)
    {
        return $this->shellPaths;
    }

    public function getContentTagPath($site, $base, $tag)
    {
        $this->contentTagRequests[] = $tag;
        return array_key_exists($tag, $this->contentTagPaths) ? $this->contentTagPaths[$tag] : false;
    }

    public function dispatchEvent($event, &$value = null)
    {
        $this->dispatchedEvents[] = array('event' => $event, 'value' => $value);
        return $value;
    }
}
