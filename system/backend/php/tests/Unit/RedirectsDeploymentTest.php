<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/DeploymentLayouts.php';
require_once __DIR__ . '/../../lib/JSONOutlineSchema.php';
require_once __DIR__ . '/../../lib/SiteRedirects.php';

/**
 * Old page addresses (haxtheweb/issues#3580) over real HTTP, in each way a
 * HAXsite is deployed on PHP: on its own at the web root, in a sub-folder and
 * behind a proxy's path prefix; in a multi-site HAXcms, through /sites/ and on
 * a vanity domain; and in HAXiam, through the tenant's path and on a vanity
 * domain. The answers must be the same in all of them, and lead to the page in
 * the place the visitor came through.
 *
 * PHP's own web server runs them, with the one rewrite a site's .htaccess has.
 * HAX_TEST_APACHE=1 runs the same tests in Apache with mod_php, with the
 * .htaccess files HAXcms ships (Debian and Ubuntu packages: apache2,
 * libapache2-mod-php; run as root or any user).
 */
class RedirectsDeploymentTest extends TestCase
{
    use DeploymentLayouts {
        tearDown as removeLayout;
    }

    private $process;
    private $port;

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            // Apache and PHP's server both stop their workers on SIGTERM
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->removeLayout();
    }

    private static function inApache(): bool
    {
        return getenv('HAX_TEST_APACHE') === '1';
    }

    /**
     * The layouts: how each is made, and how a visitor reaches the site.
     * host, base (the site's path in the address), docroot, script (where the
     * web server finds the site under the docroot), env (HAXSITE_BASE_URL).
     */
    private function layout(string $name): array
    {
        $www = $this->workDir . '/www';
        $ways = array('host' => 'web.example.edu', 'base' => '/', 'script' => '/', 'env' => '', 'core' => true);
        switch ($name) {
            case 'single site':
                $this->makeSite($www);
                return array('site' => $www, 'docroot' => $www, 'core' => false) + $ways;
            case 'single site in a sub-folder':
                mkdir($www);
                $this->makeSite($www . '/odl');
                return array('site' => $www . '/odl', 'docroot' => $www, 'base' => '/odl/', 'script' => '/odl/', 'core' => false) + $ways;
            case 'single site behind a proxy prefix':
                $this->makeSite($www);
                return array('site' => $www, 'docroot' => $www, 'base' => '/courses/odl/', 'env' => '/courses/odl/', 'core' => false) + $ways;
            case 'multi-site':
                list($root, $site) = $this->makeMultisite();
                return array('site' => $site, 'docroot' => $root, 'base' => '/sites/demo/', 'script' => '/sites/demo/') + $ways;
            case 'multi-site with a vanity domain, through /sites/':
                list($root, $site) = $this->makeMultisite('https://vanity.example.edu');
                return array('site' => $site, 'docroot' => $root, 'base' => '/sites/demo/', 'script' => '/sites/demo/') + $ways;
            case 'multi-site on its vanity domain':
                list($root, $site) = $this->makeMultisite('https://vanity.example.edu');
                return array('site' => $site, 'docroot' => $site, 'host' => 'vanity.example.edu') + $ways;
            case 'HAXiam':
                list($root, $site) = $this->makeHaxiam('bto108');
                $this->makeHaxiam('other');
                mkdir($root . '/html');
                foreach (array('bto108', 'other') as $user) {
                    symlink('../users/' . $user, $root . '/html/' . $user);
                }
                return array('site' => $site, 'docroot' => $root . '/html', 'base' => '/bto108/sites/demo/', 'script' => '/bto108/sites/demo/', 'other' => '/other/sites/demo/') + $ways;
            case 'HAXiam vanity domain':
            case 'HAXiam vanity domain, DocumentRoot without its last slash':
                // haxiam's vanity-domain-vhost.sh writes the slash, a vhost
                // made by hand may not
                list($root, $site) = $this->makeHaxiam('bto108', 'https://flourish.example.edu');
                $slash = $name === 'HAXiam vanity domain' ? '/' : '';
                return array('site' => $site, 'docroot' => $site . $slash, 'host' => 'flourish.example.edu', 'env' => '/') + $ways;
        }
        $this->fail('unknown layout ' . $name);
    }

    public static function layouts(): array
    {
        $names = array(
            'single site',
            'single site in a sub-folder',
            'single site behind a proxy prefix',
            'multi-site',
            'multi-site with a vanity domain, through /sites/',
            'multi-site on its vanity domain',
            'HAXiam',
            'HAXiam vanity domain',
            'HAXiam vanity domain, DocumentRoot without its last slash',
        );
        return array_combine($names, array_map(function ($name) {
            return array($name);
        }, $names));
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        return $port;
    }

    private function serve(array $at): void
    {
        $this->port = $this->freePort();
        $env = array('PATH' => (string) getenv('PATH'), 'TMPDIR' => $this->workDir);
        if ($at['env'] !== '') {
            $env['HAXSITE_BASE_URL'] = $at['env'];
        }
        $cmd = self::inApache() ? $this->apacheCommand($at) : $this->phpServerCommand($at);
        $log = array('file', $this->workDir . '/server.log', 'a');
        $this->process = proc_open($cmd, array(1 => $log, 2 => $log), $pipes, $at['docroot'], $env);
        $this->assertIsResource($this->process);
        for ($i = 0; $i < 200; $i++) {
            $socket = @fsockopen('127.0.0.1', $this->port, $code, $message, 0.2);
            if ($socket) {
                fclose($socket);
                return;
            }
            usleep(50000);
        }
        $this->fail('the web server did not start: ' . file_get_contents($this->workDir . '/server.log'));
    }

    private function phpServerCommand(array $at): array
    {
        // every address a site has no file at is its index.php's to answer,
        // with SCRIPT_NAME as Apache gives it
        $router = $this->workDir . '/router.php';
        file_put_contents($router, '<?php
$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$prefix = ' . var_export($at['env'], true) . ';
$inside = $prefix !== "" && strpos($path, $prefix) === 0 ? "/" . substr($path, strlen($prefix)) : $path;
if (preg_match("~^(/(?:[^/]+/)?sites/[^/]+/|' . ($at['script'] === '/' ? '/' : preg_quote($at['script'], '~')) . ')~", $inside, $found) !== 1) {
    http_response_code(404);
    return;
}
$_SERVER["SCRIPT_NAME"] = $_SERVER["PHP_SELF"] = $found[1] . "index.php";
$_SERVER["DOCUMENT_ROOT"] = ' . var_export($at['docroot'], true) . ';
$_SERVER["SCRIPT_FILENAME"] = rtrim($_SERVER["DOCUMENT_ROOT"], "/") . $_SERVER["SCRIPT_NAME"];
' . ($at['env'] === '' ? '' : '$_SERVER["HAXSITE_BASE_URL"] = $prefix;') . '
chdir(dirname($_SERVER["SCRIPT_FILENAME"]));
include $_SERVER["SCRIPT_FILENAME"];
');
        return array(PHP_BINARY, '-d', 'display_errors=stderr', '-S', '127.0.0.1:' . $this->port, '-t', $at['docroot'], $router);
    }

    private function apacheCommand(array $at): array
    {
        $boilerplate = $this->repoRoot() . '/system/boilerplate/site/.htaccess';
        foreach (glob($this->workDir . '/{www,www/odl,haxcms/_sites/demo,iam/users_sites/*/_sites/demo}', GLOB_BRACE) as $dir) {
            if (is_file($dir . '/site.json')) {
                copy($boilerplate, $dir . '/.htaccess');
            }
        }
        if (is_dir($this->workDir . '/haxcms')) {
            copy($this->repoRoot() . '/.htaccess', $this->workDir . '/haxcms/.htaccess');
        }
        $modules = '';
        foreach (array('mpm_prefork', 'authz_core', 'authz_host', 'access_compat', 'dir', 'mime', 'rewrite', 'headers', 'alias', 'env', 'expires', 'filter', 'deflate', 'setenvif') as $module) {
            $modules .= "LoadModule {$module}_module /usr/lib/apache2/modules/mod_$module.so\n";
        }
        $php = glob('/usr/lib/apache2/modules/libphp*.so');
        $this->assertNotEmpty($php, 'HAX_TEST_APACHE=1 needs libapache2-mod-php');
        // a proxy that adds a prefix passes the request on without it, and the
        // site only knows the prefix from HAXSITE_BASE_URL
        $alias = $at['env'] !== '' && $at['env'] !== '/' ? 'Alias ' . $at['env'] . ' ' . $at['docroot'] . '/' : '';
        $user = function_exists('posix_geteuid') && posix_geteuid() === 0 ? "User www-data\nGroup www-data" : '';
        exec('chmod -R a+rwX ' . escapeshellarg($this->workDir));
        file_put_contents($this->workDir . '/httpd.conf', "ServerRoot {$this->workDir}
Listen 127.0.0.1:{$this->port}
ServerName {$at['host']}
PidFile {$this->workDir}/httpd.pid
ErrorLog {$this->workDir}/server.log
DefaultRuntimeDir {$this->workDir}
Mutex posixsem
$user
{$modules}LoadModule php_module $php[0]
TypesConfig /etc/mime.types
<FilesMatch \"\\.php$\">
  SetHandler application/x-httpd-php
</FilesMatch>
DocumentRoot {$at['docroot']}
$alias
" . ($at['env'] === '' ? '' : "SetEnv HAXSITE_BASE_URL {$at['env']}\n") . "<Directory />
  AllowOverride All
  Options FollowSymLinks
  Require all granted
</Directory>
");
        return array('/usr/sbin/apache2', '-X', '-f', $this->workDir . '/httpd.conf');
    }

    /** One request, no redirect followed: status, headers (lower case), body. */
    private function get(array $at, string $path, string $method = 'GET'): array
    {
        $body = file_get_contents('http://127.0.0.1:' . $this->port . $path, false, stream_context_create(array('http' => array(
            'method' => $method,
            'follow_location' => 0,
            'ignore_errors' => true,
            'timeout' => 60,
            'header' => "Host: {$at['host']}\r\nAccept: text/html\r\nConnection: close",
        ))));
        $lines = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : $http_response_header;
        $headers = array();
        foreach (array_slice($lines, 1) as $line) {
            list($name, $value) = explode(':', $line, 2);
            $headers[strtolower($name)] = trim($value);
        }
        return array('status' => (int) explode(' ', $lines[0])[1], 'headers' => $headers, 'body' => (string) $body);
    }

    /** Where a Location leads from an address: the path and query a browser asks for next. */
    private static function follow(string $from, string $location): string
    {
        if ($location === '' || $location[0] === '/' || strpos($location, '://') !== false) {
            return $location;
        }
        $parts = explode('/', substr($from, 0, strrpos(strtok($from, '?'), '/')));
        foreach (explode('/', strtok($location, '?')) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.') {
                $parts[] = $part;
            }
        }
        $query = strstr($location, '?');
        return implode('/', $parts) . ($query === false ? '' : $query);
    }

    private function keep(string $site, array $redirects): void
    {
        is_dir($site . '/_config/settings') || mkdir($site . '/_config/settings', 0777, true);
        file_put_contents($site . '/_config/settings/redirects.json', json_encode(array('redirects' => $redirects)));
    }

    private function assertLeadsTo(string $expected, array $at, string $from, string $note = ''): void
    {
        $answer = $this->get($at, $from);
        $this->assertSame(301, $answer['status'], "$from $note\n" . substr($answer['body'], 0, 300) . "\n" . file_get_contents($this->workDir . '/server.log'));
        $this->assertStringContainsString('no-cache', $answer['headers']['cache-control'], $from);
        $this->assertSame($expected, self::follow($from, $answer['headers']['location']), "$from $note");
    }

    #[DataProvider('layouts')]
    public function testAnOldAddressLeadsToThePageWhereverTheSiteIsServed(string $name): void
    {
        $at = $this->layout($name);
        $base = $at['base'];
        $json = json_decode(file_get_contents($at['site'] . '/site.json'), true);
        $json['items'][] = array('id' => 'item-draft', 'slug' => 'draft', 'title' => 'Draft', 'metadata' => array('published' => false)) + $json['items'][0];
        file_put_contents($at['site'] . '/site.json', json_encode($json));
        $this->keep($at['site'], array(
            array('from' => 'old', 'item' => 'item-child', 'source' => 'auto'),
            array('from' => 'a/much/older place', 'item' => 'item-child', 'source' => 'auto'),
            array('from' => '2019/page.html', 'item' => 'item-two', 'source' => 'import'),
            array('from' => 'apply', 'url' => 'https://example.org/apply?x=1', 'source' => 'manual'),
            array('from' => 'was-draft', 'item' => 'item-draft', 'source' => 'auto'),
            // a page has this address, so the redirect never answers
            array('from' => 'two', 'item' => 'item-child', 'source' => 'manual'),
        ));
        $this->serve($at);

        $this->assertLeadsTo($base . 'two/child', $at, $base . 'old');
        $this->assertLeadsTo($base . 'two/child?a=1&b=2', $at, $base . 'old?a=1&b=2');
        $this->assertLeadsTo($base . 'two/child', $at, $base . 'old/');
        $this->assertLeadsTo($base . 'two/child', $at, $base . 'a/much/older%20place');
        $this->assertLeadsTo($base . 'two', $at, $base . '2019/page.html');
        $this->assertLeadsTo('https://example.org/apply?x=1', $at, $base . 'apply');

        // the page is there, and a page always wins
        foreach (array('two/child' => 'Child', 'two' => 'Two', '' => 'Two') as $path => $title) {
            $page = $this->get($at, $base . $path);
            $this->assertSame(200, $page['status'], $base . $path);
            $this->assertStringContainsString('<title>Layout test | ' . $title . '</title>', $page['body']);
        }

        // an unpublished page's old address says no more than any lost address
        foreach (array('was-draft', 'never-a-page') as $path) {
            $lost = $this->get($at, $base . $path);
            $this->assertSame(404, $lost['status'], $path);
            $this->assertArrayNotHasKey('location', $lost['headers'], $path);
        }

        $head = $this->get($at, $base . 'old', 'HEAD');
        $this->assertSame(301, $head['status']);
        $this->assertSame('', $head['body']);

        if (isset($at['other'])) {
            // another tenant's site of the same name knows nothing of it
            $this->assertSame(200, $this->get($at, $at['other'] . 'two')['status']);
            $this->assertSame(404, $this->get($at, $at['other'] . 'old')['status']);
        }
        if (self::inApache()) {
            // the list itself is never served by a live site
            $this->assertSame(404, $this->get($at, $base . '_config/settings/redirects.json')['status']);
        }
    }

    /**
     * The page cache answers before most code runs: neither the page it kept
     * from before a move nor a lost address may hide the redirect.
     */
    #[DataProvider('layouts')]
    public function testAMoveAnswersAtOnceEvenWhenTheOldAddressWasCached(string $name): void
    {
        $at = $this->layout($name);
        $base = $at['base'];
        $this->serve($at);
        $first = $this->get($at, $base . 'two/child');
        $this->assertSame(200, $first['status']);
        $again = $this->get($at, $base . 'two/child');
        $this->assertSame($first['body'], $again['body']);
        if ($at['core']) {
            $this->assertSame('MISS', $first['headers']['x-haxcms-page-cache']);
            $this->assertSame('HIT', $again['headers']['x-haxcms-page-cache']);
        }
        $this->assertSame(404, $this->get($at, $base . 'by-hand')['status']);

        $site = (object) array('siteDirectory' => $at['site'], 'manifest' => new JSONOutlineSchema());
        $site->manifest->onPagesMoved(function ($before, $after) use ($site) {
            SiteRedirects::remember($site, $before, $after);
        });
        $site->manifest->load($at['site'] . '/site.json');
        foreach ($site->manifest->items as $item) {
            if ($item->id === 'item-child') {
                $item->slug = 'moved/here';
            }
        }
        $site->manifest->save(false);
        if (self::inApache()) {
            exec('chmod -R a+rwX ' . escapeshellarg($at['site']));
        }
        $this->assertLeadsTo($base . 'moved/here', $at, $base . 'two/child', 'after the move');
        $this->assertSame(200, $this->get($at, $base . 'moved/here')['status']);

        // one added by hand changes nothing in site.json, and answers at once too
        $this->keep($at['site'], array_merge(SiteRedirects::redirectsOf($site), array(
            array('from' => 'by-hand', 'item' => 'item-two', 'source' => 'manual'),
        )));
        $this->assertLeadsTo($base . 'two', $at, $base . 'by-hand', 'added by hand');

        // moved back: the page is served there again, and nothing goes round
        foreach ($site->manifest->items as $item) {
            if ($item->id === 'item-child') {
                $item->slug = 'two/child';
            }
        }
        $site->manifest->save(false);
        if (self::inApache()) {
            exec('chmod -R a+rwX ' . escapeshellarg($at['site']));
        }
        $this->assertSame(200, $this->get($at, $base . 'two/child')['status']);
        $this->assertLeadsTo($base . 'two/child', $at, $base . 'moved/here', 'after moving back');
    }
}
