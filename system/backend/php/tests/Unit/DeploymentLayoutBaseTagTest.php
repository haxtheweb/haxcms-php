<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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
    private $workDir;

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir() . '/haxcms_layout_' . getmypid() . '_' . bin2hex(random_bytes(4));
        mkdir($this->workDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->workDir);
    }

    private function rrmdir($dir)
    {
        if (is_link($dir)) {
            unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            (is_dir($path) && !is_link($path)) ? $this->rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function repoRoot(): string
    {
        // __DIR__ = <repo>/system/backend/php/tests/Unit
        return dirname(__DIR__, 5);
    }

    /**
     * A HAXcms core at $dir running this checkout's code.
     */
    private function makeCore(string $dir): void
    {
        $repo = $this->repoRoot();
        mkdir($dir . '/system/backend/php', 0777, true);
        foreach (scandir($repo . '/system') as $entry) {
            if ($entry[0] !== '.' && $entry !== 'backend') {
                symlink($repo . '/system/' . $entry, $dir . '/system/' . $entry);
            }
        }
        foreach (scandir($repo . '/system/backend') as $entry) {
            if ($entry[0] !== '.' && $entry !== 'php') {
                symlink($repo . '/system/backend/' . $entry, $dir . '/system/backend/' . $entry);
            }
        }
        foreach (scandir($repo . '/system/backend/php') as $entry) {
            if ($entry[0] !== '.' && $entry !== 'bootstrapHAX.php' && $entry !== 'tests') {
                symlink($repo . '/system/backend/php/' . $entry, $dir . '/system/backend/php/' . $entry);
            }
        }
        copy($repo . '/system/backend/php/bootstrapHAX.php', $dir . '/system/backend/php/bootstrapHAX.php');
        foreach (array('BRANCH.txt', 'package.json', 'wc-registry.json') as $file) {
            copy($repo . '/' . $file, $dir . '/' . $file);
        }
        mkdir($dir . '/_config', 0777, true);
    }

    /**
     * A site folder (boilerplate index.php + config.php) with a page two
     * levels deep at "two/child".
     */
    private function makeSite(string $dir, string $domain = ''): void
    {
        $boilerplate = $this->repoRoot() . '/system/boilerplate/site';
        mkdir($dir . '/pages/two', 0777, true);
        mkdir($dir . '/pages/child', 0777, true);
        copy($boilerplate . '/config.php', $dir . '/config.php');
        copy($boilerplate . '/index.php', $dir . '/index.php');
        file_put_contents($dir . '/wc-registry.json', '{}');
        file_put_contents($dir . '/pages/two/index.html', '<p>body of two</p>');
        file_put_contents($dir . '/pages/child/index.html', '<p>body of child</p>');
        $items = array(
            array('id' => 'item-two', 'indent' => 0, 'location' => 'pages/two/index.html', 'slug' => 'two',
                'order' => 0, 'parent' => null, 'title' => 'Two', 'description' => '', 'metadata' => new stdClass()),
            array('id' => 'item-child', 'indent' => 1, 'location' => 'pages/child/index.html', 'slug' => 'two/child',
                'order' => 0, 'parent' => 'item-two', 'title' => 'Child', 'description' => '', 'metadata' => new stdClass()),
        );
        file_put_contents($dir . '/site.json', json_encode(array(
            'id' => 'site-' . basename($dir),
            'title' => 'Layout test',
            'description' => '',
            'license' => 'by',
            'metadata' => array(
                'site' => array('name' => basename($dir), 'domain' => $domain),
                'theme' => array(
                    'element' => 'clean-one',
                    'variables' => array('cssVariable' => '--simple-colors-default-theme-blue-7', 'hexCode' => '#000000'),
                ),
            ),
            'items' => $items,
        )));
    }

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

    private function makeMultisite(string $domain = ''): array
    {
        $root = $this->workDir . '/haxcms';
        $this->makeCore($root);
        mkdir($root . '/_sites', 0777, true);
        symlink('./_sites', $root . '/sites');
        $site = $root . '/_sites/demo';
        $this->makeSite($site, $domain);
        return array($root, $site);
    }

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

    /**
     * The layout haxtheweb/haxiam's IAM::liberate() creates for a user, with
     * _iamConfig/HAXcmsConfig.php reduced to the part that sets the base path
     * (from haxiam system/boilerplate/systemsetup/HAXcmsConfig.php).
     */
    private function makeHaxiam(string $user, string $domain = ''): array
    {
        $root = $this->workDir . '/iam';
        $branch = trim((string) file_get_contents($this->repoRoot() . '/BRANCH.txt'));
        $core = $root . '/cores/HAXcms-' . $branch;
        $this->makeCore($core);
        touch($core . '/_config/IAM');
        mkdir($root . '/_iamConfig', 0777, true);
        file_put_contents($root . '/_iamConfig/HAXcmsConfig.php', <<<'PHP'
<?php
global $HAXCMS;
if (isset($_SERVER['SCRIPT_NAME'])) {
    $base = explode('/', $_SERVER['SCRIPT_NAME']);
    if (isset($base[1]) && file_exists(__DIR__ . '/../users/' . $base[1] . '/')) {
        $HAXCMS->basePath = "/" . $base[1] . '/';
    }
}
PHP
        );
        $userDir = $root . '/users/' . $user;
        $userSites = $root . '/users_sites/' . $user;
        mkdir($userDir . '/_config', 0777, true);
        mkdir($userSites . '/_sites', 0777, true);
        symlink('./_sites', $userSites . '/sites');
        foreach (array('system', 'BRANCH.txt', 'package.json', 'wc-registry.json') as $file) {
            symlink('../../cores/HAXcms-' . $branch . '/' . $file, $userSites . '/' . $file);
            symlink('../../cores/HAXcms-' . $branch . '/' . $file, $userDir . '/' . $file);
        }
        symlink('../../../_iamConfig/HAXcmsConfig.php', $userDir . '/_config/config.php');
        symlink('../../users_sites/' . $user . '/_sites', $userDir . '/sites');
        symlink('../../users_sites/' . $user . '/_sites', $userDir . '/_sites');
        $site = $userSites . '/_sites/demo';
        $this->makeSite($site, $domain);
        return array($root, $site);
    }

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
