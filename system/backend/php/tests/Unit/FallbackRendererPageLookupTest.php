<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Regression test for the single-site fallback renderer
 * (system/boilerplate/site/config.php + index.php): the page matching the
 * requested URL must drive the server-rendered title / metadata, not always
 * the first item.
 *
 * The fallback defines classes at include time, so each request renders in a
 * fresh PHP process against a throwaway copy of the boilerplate.
 */
class FallbackRendererPageLookupTest extends TestCase
{
    private $workDir;
    private $siteDir;

    private function writeHomePageId($homePageId): void
    {
        $manifest = json_decode(file_get_contents($this->siteDir . '/site.json'), true);
        $manifest['metadata']['site']['homePageId'] = $homePageId;
        file_put_contents($this->siteDir . '/site.json', json_encode($manifest));
    }

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir() . '/haxcms_fallback_lookup_' . getmypid() . '_' . bin2hex(random_bytes(4));
        $this->siteDir = $this->workDir . '/site';
        mkdir($this->siteDir . '/pages', 0777, true);
        // __DIR__ = <repo>/system/backend/php/tests/Unit
        $boilerplate = dirname(__DIR__, 4) . '/boilerplate/site';
        $this->assertFileExists($boilerplate . '/config.php');
        copy($boilerplate . '/config.php', $this->siteDir . '/config.php');
        copy($boilerplate . '/index.php', $this->siteDir . '/index.php');
        file_put_contents($this->siteDir . '/wc-registry.json', '{}');
        $items = array();
        foreach (array('one' => 'One', 'two' => 'Two', 'two/child' => 'Child') as $slug => $title) {
            mkdir($this->siteDir . '/pages/' . $slug, 0777, true);
            file_put_contents($this->siteDir . '/pages/' . $slug . '/index.html', '<p>body of ' . $slug . '</p>');
            $items[] = array(
                'id' => 'item-' . str_replace('/', '-', $slug), 'indent' => 0,
                'location' => 'pages/' . $slug . '/index.html',
                'slug' => $slug, 'order' => count($items), 'parent' => null,
                'title' => $title, 'description' => 'about ' . $slug, 'metadata' => new stdClass(),
            );
        }
        file_put_contents($this->siteDir . '/site.json', json_encode(array(
            'title' => 'Lookup test',
            'description' => 'desc',
            'metadata' => array(
                'site' => array('name' => 'fallback-test'),
                'theme' => array('variables' => array('cssVariable' => '--simple-colors-default-theme-blue-7')),
            ),
            'items' => $items,
        )));
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->workDir);
    }

    private function rrmdir($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) && !is_link($path) ? $this->rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function render($requestUri, $scriptName, $env = null)
    {
        $code = '$_SERVER["REQUEST_URI"]=' . var_export($requestUri, true)
            . '; $_SERVER["SCRIPT_NAME"]=' . var_export($scriptName, true)
            . '; $_SERVER["SERVER_NAME"]="x.test"; $_SERVER["SCRIPT_URI"]="https://x.test/"; include "index.php"; echo "\n[STATUS:" . http_response_code() . "]";';
        $cmd = escapeshellarg(PHP_BINARY) . ' -d display_errors=0 -r ' . escapeshellarg($code);
        $proc = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $this->siteDir, $env);
        $out = stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        return $out;
    }

    public static function pageRequests(): array
    {
        return array(
            'web root'                => array('/two', '/index.php', 'Two'),
            'web root trailing slash' => array('/two/', '/index.php', 'Two'),
            'sub-directory'           => array('/site/two', '/site/index.php', 'Two'),
            'query string ignored'    => array('/site/two?x=1', '/site/index.php', 'Two'),
            'path-info style'         => array('/site/index.php/two', '/site/index.php', 'Two'),
            'nested slug'             => array('/site/two/child', '/site/index.php', 'Child'),
            'url encoded'             => array('/site/%74wo', '/site/index.php', 'Two'),
        );
    }

    #[DataProvider('pageRequests')]
    public function testRequestedPageDrivesTheRenderedShell($uri, $script, $expectedTitle): void
    {
        $html = $this->render($uri, $script);
        $this->assertStringContainsString('<haxcms-site-builder', $html, 'shell rendered');
        $this->assertStringContainsString('<title>Lookup test | ' . $expectedTitle . '</title>', $html);
    }

    public static function homeRequests(): array
    {
        return array(
            'site root'          => array('/site/', '/site/index.php'),
            'site root no slash' => array('/site', '/site/index.php'),
            'index.php itself'   => array('/site/index.php', '/site/index.php'),
        );
    }

    #[DataProvider('homeRequests')]
    public function testHomeRequestsRenderTheFirstPage($uri, $script): void
    {
        $html = $this->render($uri, $script);
        $this->assertStringContainsString('<haxcms-site-builder', $html);
        $this->assertStringContainsString('<title>Lookup test | One</title>', $html);
        $this->assertStringNotContainsString('haxcms-page-miss', $html);
        $this->assertStringNotContainsString('[STATUS:404]', $html);
    }

    public static function unknownRequests(): array
    {
        return array(
            'unknown slug'      => array('/site/nope', '/site/index.php'),
            'unknown nested'    => array('/site/two/nope', '/site/index.php'),
            'unknown web root'  => array('/nope', '/index.php'),
            'traversal attempt' => array('/site/../../etc/passwd', '/site/index.php'),
            'real dir, no slug' => array('/site/pages', '/site/index.php'),
        );
    }

    #[DataProvider('unknownRequests')]
    public function testUnknownSlugIsA404WithThePageMissShell($uri, $script): void
    {
        $html = $this->render($uri, $script);
        $this->assertStringContainsString('[STATUS:404]', $html, 'HTTP status is 404');
        $this->assertStringContainsString('<haxcms-site-builder', $html, 'shell still renders');
        $this->assertStringContainsString('haxcms-page-miss', $html, 'page miss markup shown');
        $this->assertStringContainsString('Page not found', $html);
        // site title only, never another page's metadata or body
        $this->assertStringContainsString('<title>Lookup test</title>', $html);
        $this->assertStringNotContainsString('| One', $html);
        $this->assertStringNotContainsString('body of one', $html);
        $this->assertStringNotContainsString('rel="prev"', $html);
        $this->assertStringNotContainsString('rel="next"', $html);
    }

    public function testAnAddressTheFrontEndDrawsIsNotMissing(): void
    {
        $html = $this->render('/site/x/displays/search?search=a', '/site/index.php');
        $this->assertStringNotContainsString('[STATUS:404]', $html);
        $this->assertStringNotContainsString('haxcms-page-miss', $html);
        $this->assertStringContainsString('<title>Lookup test</title>', $html);
        $this->assertStringContainsString('[STATUS:404]', $this->render('/site/x/nope', '/site/index.php'));
    }

    public function testKnownPageIsNot404(): void
    {
        $html = $this->render('/site/two', '/site/index.php');
        $this->assertStringNotContainsString('[STATUS:404]', $html);
        $this->assertStringNotContainsString('haxcms-page-miss', $html);
        $this->assertStringContainsString('body of two', $html);
    }

    public function testProxyPathPrefixCanBeNamedInHaxsiteBaseUrl(): void
    {
        $env = array('HAXSITE_BASE_URL' => 'https://example.com/proxy/');
        $known = $this->render('/proxy/two', '/index.php', $env);
        $this->assertStringContainsString('<title>Lookup test | Two</title>', $known);
        $this->assertStringNotContainsString('[STATUS:404]', $known);
        $home = $this->render('/proxy/', '/index.php', $env);
        $this->assertStringContainsString('<title>Lookup test | One</title>', $home);
        $unknown = $this->render('/proxy/nope', '/index.php', $env);
        $this->assertStringContainsString('[STATUS:404]', $unknown);
    }

    public static function homeRoots(): array
    {
        return array(
            'site root'          => array('/site/'),
            'site root no slash' => array('/site'),
            'index.php itself'   => array('/site/index.php'),
        );
    }

    #[DataProvider('homeRoots')]
    public function testHomeRequestLoadsTheConfiguredHomePage($uri): void
    {
        $this->writeHomePageId('item-two');
        $html = $this->render($uri, '/site/index.php');
        $this->assertStringContainsString('<title>Lookup test | Two</title>', $html);
        $this->assertStringContainsString('body of two', $html);
        $this->assertStringNotContainsString('[STATUS:404]', $html);
    }

    public function testAPageThatIsNotPublishedGivesNothingAboutItself(): void
    {
        $manifest = json_decode(file_get_contents($this->siteDir . '/site.json'), true);
        foreach ($manifest['items'] as $key => $item) {
            if ($item['id'] === 'item-two') {
                $manifest['items'][$key]['metadata'] = array('published' => false);
            }
        }
        file_put_contents($this->siteDir . '/site.json', json_encode($manifest));
        $html = $this->render('/site/two', '/site/index.php');
        $this->assertStringContainsString('[STATUS:404]', $html);
        $this->assertStringNotContainsString('body of two', $html);
        // chosen as the home page, the site still opens, without it
        $this->writeHomePageId('item-two');
        $html = $this->render('/site/', '/site/index.php');
        $this->assertStringContainsString('<haxcms-site-builder', $html);
        $this->assertStringNotContainsString('body of two', $html);
        $this->assertStringContainsString('<title>Lookup test</title>', $html);
        $this->assertStringNotContainsString('[STATUS:404]', $html);
    }

    public function testHomePageIdThatMatchesNothingFallsBackToTheFirstPage(): void
    {
        $this->writeHomePageId('item-gone');
        $html = $this->render('/site/', '/site/index.php');
        $this->assertStringContainsString('<title>Lookup test | One</title>', $html);
        $this->assertStringNotContainsString('[STATUS:404]', $html);
    }

    public function testHomePageIdOfTheWrongTypeIsIgnored(): void
    {
        $this->writeHomePageId(array('item-two'));
        $html = $this->render('/site/', '/site/index.php');
        $this->assertStringContainsString('<title>Lookup test | One</title>', $html);
    }

    public function testHomePageIdDoesNotAffectOtherPagesOrUnknownSlugs(): void
    {
        $this->writeHomePageId('item-two');
        $this->assertStringContainsString('<title>Lookup test | One</title>', $this->render('/site/one', '/site/index.php'));
        $this->assertStringContainsString('[STATUS:404]', $this->render('/site/nope', '/site/index.php'));
    }

    public static function baseTagRequests(): array
    {
        return array(
            'web root, home'              => array('/', '/index.php', '/'),
            'web root, one level'         => array('/two', '/index.php', '/'),
            'web root, two levels'        => array('/two/child', '/index.php', '/'),
            'web root, two levels slash'  => array('/two/child/', '/index.php', '/'),
            'web root, unknown two deep'  => array('/project/nope', '/index.php', '/'),
            'sub-directory, home'         => array('/site/', '/site/index.php', '/site/'),
            'sub-directory, one level'    => array('/site/two', '/site/index.php', '/site/'),
            'sub-directory, two levels'   => array('/site/two/child', '/site/index.php', '/site/'),
            'path-info, two levels'       => array('/site/index.php/two/child', '/site/index.php', '/site/'),
            'nested sub-directory'        => array('/a/b/two/child', '/a/b/index.php', '/a/b/'),
        );
    }

    /**
     * The shell links build.js, site.json and files relatively, so the <base>
     * tag must name the site folder at every page depth, never the requested
     * page (which put two-level pages' assets under the first segment).
     */
    #[DataProvider('baseTagRequests')]
    public function testBaseTagIsTheSiteFolderAtEveryDepth($uri, $script, $expectedBase): void
    {
        $html = $this->render($uri, $script);
        $this->assertStringContainsString('<base href="' . $expectedBase . '" />', $html);
        $this->assertSame(1, substr_count($html, '<base '), 'exactly one base tag');
    }

    public function testBaseTagUsesHaxsiteBaseUrlWhenSet(): void
    {
        $env = array('HAXSITE_BASE_URL' => 'https://example.com/proxy');
        $html = $this->render('/proxy/two/child', '/index.php', $env);
        $this->assertStringContainsString('<base href="https://example.com/proxy/" />', $html);
    }

    public function testBaseTagCannotBeSetFromTheRequestUrl(): void
    {
        $html = $this->render('/two/"><script>alert(1)</script>', '/index.php');
        $this->assertStringContainsString('<base href="/" />', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
    }

    public function testServiceWorkerScopeIsTheSiteFolder(): void
    {
        $manifest = json_decode(file_get_contents($this->siteDir . '/site.json'), true);
        $manifest['metadata']['site']['settings']['sw'] = true;
        file_put_contents($this->siteDir . '/site.json', json_encode($manifest));
        $html = $this->render('/site/two/child', '/site/index.php');
        if (strpos($html, 'var sitePath') === false) {
            $this->markTestSkipped('service worker not enabled for this fixture');
        }
        $this->assertStringContainsString('var sitePath = "\/site\/";', $html);
        $this->assertStringNotContainsString('fallback-test', substr($html, strpos($html, 'var sitePath'), 60));
    }

    public function testCanonicalDoesNotDoubleTheSlashAfterTheDomain(): void
    {
        $manifest = json_decode(file_get_contents($this->siteDir . '/site.json'), true);
        $manifest['metadata']['site']['domain'] = 'https://example.com/';
        $manifest['metadata']['site']['settings']['canonical'] = true;
        file_put_contents($this->siteDir . '/site.json', json_encode($manifest));
        $html = $this->render('/two', '/index.php');
        $this->assertStringContainsString('<link rel="canonical" href="https://example.com/two" />', $html);
    }

    // old page addresses (haxtheweb/issues#3580), over HTTP: the CLI SAPI
    // keeps no headers
    private function writeRedirects(): void
    {
        $manifest = json_decode(file_get_contents($this->siteDir . '/site.json'), true);
        $manifest['items'][0]['metadata'] = array('published' => false);
        $manifest['items'][2]['slug'] = "two/it's café";
        file_put_contents($this->siteDir . '/site.json', json_encode($manifest));
        mkdir($this->siteDir . '/_config/settings', 0777, true);
        file_put_contents($this->siteDir . '/_config/settings/redirects.json', json_encode(array('redirects' => array(
            array('from' => 'old', 'item' => 'item-two', 'source' => 'auto'),
            array('from' => 'a/child', 'item' => 'item-two-child', 'source' => 'auto'),
            array('from' => 'was-one', 'item' => 'item-one', 'source' => 'auto'),
            array('from' => 'gone', 'item' => 'nobody', 'source' => 'auto'),
            array('from' => 'two', 'item' => 'item-two-child', 'source' => 'auto'),
            array('from' => 'away', 'url' => 'https://example.com/x?y=1', 'source' => 'manual'),
            array('from' => 'bad', 'url' => 'javascript:alert(1)', 'source' => 'manual'),
        ))));
    }

    public static function movedRequests(): array
    {
        return array(
            'web root'             => array('/old', '/index.php', null, 'GET', '/two'),
            'sub-directory, query' => array('/site/old?a=1', '/site/index.php', null, 'GET', '/site/two?a=1'),
            'closing slash'        => array('/site/old/', '/site/index.php', null, 'GET', '/site/two'),
            'vanity address'       => array('/dept/old', '/index.php', '/dept/', 'GET', '/dept/two'),
            'letters to encode'    => array('/a/child', '/index.php', null, 'GET', '/two/it%27s%20caf%C3%A9'),
            'another website'      => array('/away?a=1', '/index.php', null, 'GET', 'https://example.com/x?y=1'),
            'HEAD'                 => array('/old', '/index.php', null, 'HEAD', '/two'),
            'POST'                 => array('/old', '/index.php', null, 'POST', null),
            'unpublished page'     => array('/was-one', '/index.php', null, 'GET', null),
            'page that is gone'    => array('/gone', '/index.php', null, 'GET', null),
            'not http or https'    => array('/bad', '/index.php', null, 'GET', null),
            'never a page'         => array('/nope', '/index.php', null, 'GET', null),
        );
    }

    #[DataProvider('movedRequests')]
    public function testAnOldAddressLeadsToThePage($uri, $script, $base, $method, $expected): void
    {
        $this->writeRedirects();
        list($status, $location) = $this->serve($uri, $script, $base, $method);
        $this->assertSame($expected === null ? 404 : 301, $status);
        $this->assertSame($expected, $location);
    }

    public function testAPageWinsOverARedirectAtItsAddress(): void
    {
        $this->writeRedirects();
        $this->assertSame(array(200, null), $this->serve('/two', '/index.php', null, 'GET'));
    }

    /** One request over HTTP: [status, Location or null]. */
    private function serve($uri, $script, $base, $method): array
    {
        $router = $this->workDir . '/router.php';
        file_put_contents($router, '<?php $_SERVER["SCRIPT_NAME"] = ' . var_export($script, true) . '; chdir(' . var_export($this->siteDir, true) . '); include ' . var_export($this->siteDir . '/index.php', true) . ';');
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($probe, false);
        fclose($probe);
        $env = getenv();
        unset($env['HAXSITE_BASE_URL']);
        if ($base !== null) {
            $env['HAXSITE_BASE_URL'] = $base;
        }
        $proc = proc_open(array(PHP_BINARY, '-S', $address, $router), array(1 => array('file', '/dev/null', 'w'), 2 => array('file', '/dev/null', 'w')), $pipes, $this->siteDir, $env);
        try {
            $headers = false;
            for ($i = 0; $i < 100 && $headers === false; $i++) {
                usleep(50000);
                $headers = @get_headers('http://' . $address . $uri, true, stream_context_create(array('http' => array('method' => $method, 'follow_location' => 0, 'ignore_errors' => true))));
            }
            $this->assertIsArray($headers);
            return array((int) substr($headers[0], 9, 3), $headers['Location'] ?? null);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
        }
    }
}
