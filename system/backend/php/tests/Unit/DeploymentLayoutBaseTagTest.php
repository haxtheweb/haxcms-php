<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/DeploymentLayouts.php';

/**
 * Where a site's page shell says it lives (the <base> tag, which every
 * relative asset in the shell resolves against: build.js, site.json,
 * wc-registry.json, build/es6/..., files/...) in each way a HAXsite is
 * deployed. Each case builds a throwaway install in that layout, renders a
 * page two levels deep through the site's real index.php and config.php in a
 * fresh PHP process, and checks which code path config.php took (the HAXcms
 * core, or the slim single-site class) and the base tag it printed.
 *
 * Layouts:
 * - single site at the web root, and in a sub-folder (no HAXcms core: the
 *   slim HAXSiteConfig in system/boilerplate/site/config.php)
 * - multi-site HAXcms (<root>/_sites/<name>, "sites" symlink), on its own
 *   host and on the site's vanity domain
 * - HAXiam (haxtheweb/haxiam IAM::liberate layout: cores/HAXcms-<branch>,
 *   users/<user>, users_sites/<user>/_sites/<name>), through the tenant path
 *   and on a vanity domain vhost (DocumentRoot = the real site folder,
 *   SetEnv HAXSITE_BASE_URL /, as haxiam's vanity-domain-vhost.sh writes it)
 *
 * The core in each tree is this checkout's code: bootstrapHAX.php is copied
 * (so its __FILE__, which decides HAXCMS_ROOT, is inside the tree) and the
 * rest of system/ is symlinked. Not covered here: the Docker layout (it is
 * detected from /.dockerenv and /var/www/html, which a test cannot stage) and
 * static hosting (index.html / ghpages.html compute the base in the browser;
 * see BoilerplateBaseHrefTest and haxcms-nodejs boilerplate-base-href tests).
 */
class DeploymentLayoutBaseTagTest extends TestCase
{
    use DeploymentLayouts;

    /**
     * Render $siteDir/index.php as one request. Returns the HTML plus the
     * code path taken: "core" when config.php loaded HAXcms, "single" for the
     * slim single-site class.
     */
    private function render(string $siteDir, array $server, array $env = array()): array
    {
        $code = '';
        foreach ($server as $key => $value) {
            $code .= '$_SERVER[' . var_export($key, true) . ']=' . var_export($value, true) . ';';
        }
        $code .= 'include "index.php";'
            . 'echo "\n[BRANCH:" . (isset($GLOBALS["HAXCMS"]) ? "core" : "single") . "]";'
            . 'echo "[ROOT:" . (defined("HAXCMS_ROOT") ? HAXCMS_ROOT : "") . "]";';
        $cmd = escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -r ' . escapeshellarg($code);
        $procEnv = array_merge(array('PATH' => (string) getenv('PATH')), $env);
        $proc = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $siteDir, $procEnv);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        preg_match('/\[BRANCH:(\w+)\]/', $out, $branch);
        preg_match('/\[ROOT:([^\]]*)\]/', $out, $root);
        preg_match_all('/<base href="([^"]*)"/', $out, $bases);
        return array(
            'html' => $out,
            'stderr' => $err,
            'branch' => isset($branch[1]) ? $branch[1] : '',
            'root' => isset($root[1]) ? $root[1] : '',
            'bases' => $bases[1],
        );
    }

    private function assertRendered(array $result, string $expectedBranch, string $expectedBase, string $expectedTitle = 'Child'): void
    {
        $context = "stderr:\n" . $result['stderr'];
        $this->assertSame($expectedBranch, $result['branch'], 'code path config.php took; ' . $context);
        $this->assertSame(array($expectedBase), $result['bases'], 'exactly one base tag, the site folder; ' . $context);
        $this->assertStringContainsString('<title>Layout test | ' . $expectedTitle . '</title>', $result['html'], $context);
        $this->assertStringContainsString('<haxcms-site-builder', $result['html']);
        $this->assertStringNotContainsString('haxcms-page-miss', $result['html'], 'the requested page was found');
    }

    // ---- single site (no HAXcms core) ---------------------------------------

    public static function singleSiteRequests(): array
    {
        return array(
            'home'       => array('', 'Two'),
            'one level'  => array('two', 'Two'),
            'two levels' => array('two/child', 'Child'),
        );
    }

    #[DataProvider('singleSiteRequests')]
    public function testSingleSiteAtTheWebRoot(string $path, string $title): void
    {
        $site = $this->workDir . '/www';
        $this->makeSite($site);
        $result = $this->render($site, array(
            'REQUEST_URI' => '/' . $path, 'SCRIPT_NAME' => '/index.php',
            'HTTP_HOST' => 'odl.example.edu', 'SERVER_NAME' => 'odl.example.edu', 'DOCUMENT_ROOT' => $site,
        ));
        $this->assertRendered($result, 'single', '/', $title);
    }

    #[DataProvider('singleSiteRequests')]
    public function testSingleSiteInASubFolder(string $path, string $title): void
    {
        $site = $this->workDir . '/www/odl';
        mkdir(dirname($site), 0777, true);
        $this->makeSite($site);
        $result = $this->render($site, array(
            'REQUEST_URI' => '/odl/' . $path, 'SCRIPT_NAME' => '/odl/index.php',
            'HTTP_HOST' => 'web.example.edu', 'SERVER_NAME' => 'web.example.edu', 'DOCUMENT_ROOT' => dirname($site),
        ));
        $this->assertRendered($result, 'single', '/odl/', $title);
    }

    public function testSingleSiteBehindAProxyPrefix(): void
    {
        $site = $this->workDir . '/www';
        $this->makeSite($site);
        $env = array('HAXSITE_BASE_URL' => '/courses/odl/');
        $result = $this->render($site, array(
            'REQUEST_URI' => '/courses/odl/two/child', 'SCRIPT_NAME' => '/index.php',
            'HTTP_HOST' => 'web.example.edu', 'SERVER_NAME' => 'web.example.edu', 'DOCUMENT_ROOT' => $site,
            'HAXSITE_BASE_URL' => '/courses/odl/',
        ), $env);
        $this->assertRendered($result, 'single', '/courses/odl/');
    }

    // ---- multi-site HAXcms ---------------------------------------------------

    public function testMultisiteThroughTheSitesPath(): void
    {
        list($root, $site) = $this->makeMultisite();
        $result = $this->render($site, array(
            'REQUEST_URI' => '/sites/demo/two/child', 'SCRIPT_NAME' => '/sites/demo/index.php',
            'HTTP_HOST' => 'haxcms.example.edu', 'SERVER_NAME' => 'haxcms.example.edu', 'DOCUMENT_ROOT' => $root,
        ));
        $this->assertRendered($result, 'core', '/sites/demo/');
        $this->assertSame(realpath($root), realpath($result['root']), 'HAXCMS_ROOT is the install');
    }

    public function testMultisiteWithAVanityDomainReachedThroughTheSitesPath(): void
    {
        list($root, $site) = $this->makeMultisite('https://vanity.example.edu');
        $result = $this->render($site, array(
            'REQUEST_URI' => '/sites/demo/two/child', 'SCRIPT_NAME' => '/sites/demo/index.php',
            'HTTP_HOST' => 'haxcms.example.edu', 'SERVER_NAME' => 'haxcms.example.edu', 'DOCUMENT_ROOT' => $root,
        ));
        $this->assertRendered($result, 'core', '/sites/demo/');
    }

    public function testMultisiteOnItsVanityDomain(): void
    {
        list($root, $site) = $this->makeMultisite('https://vanity.example.edu');
        $result = $this->render($site, array(
            'REQUEST_URI' => '/two/child', 'SCRIPT_NAME' => '/index.php',
            'HTTP_HOST' => 'vanity.example.edu', 'SERVER_NAME' => 'vanity.example.edu', 'DOCUMENT_ROOT' => $site,
        ));
        $this->assertRendered($result, 'core', '/');
    }

    // ---- HAXiam ----------------------------------------------------------------

    public function testHaxiamThroughTheTenantPath(): void
    {
        list($root, $site) = $this->makeHaxiam('bto108');
        $result = $this->render($site, array(
            'REQUEST_URI' => '/bto108/sites/demo/two/child', 'SCRIPT_NAME' => '/bto108/sites/demo/index.php',
            'HTTP_HOST' => 'iam.example.edu', 'SERVER_NAME' => 'iam.example.edu', 'DOCUMENT_ROOT' => $root . '/html',
        ));
        $this->assertRendered($result, 'core', '/bto108/sites/demo/');
        $this->assertSame($root . '/users/bto108', $result['root'], 'HAXCMS_ROOT is the tenant');
    }

    public function testHaxiamVanityDomainVhost(): void
    {
        list($root, $site) = $this->makeHaxiam('bto108', 'https://flourish.example.edu');
        $env = array('HAXSITE_BASE_URL' => '/');
        $result = $this->render($site, array(
            'REQUEST_URI' => '/two/child', 'SCRIPT_NAME' => '/index.php',
            'HTTP_HOST' => 'flourish.example.edu', 'SERVER_NAME' => 'flourish.example.edu',
            // vanity-domain-vhost.sh: DocumentRoot <real site path>/
            'DOCUMENT_ROOT' => $site . '/', 'HAXSITE_BASE_URL' => '/',
        ), $env);
        $this->assertRendered($result, 'core', '/');
        $this->assertSame($root . '/users/bto108', $result['root'], 'tenant taken from the document root');
    }
}
