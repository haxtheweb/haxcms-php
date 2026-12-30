<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
require_once __DIR__ . '/../../lib/PageCache.php';
require_once __DIR__ . '/../../lib/ConfigStorage.php';

/**
 * The page cache's rules (lib/PageCache.php): what may be served or stored,
 * when a stored page stops matching, and the disk store. The request path
 * itself (handle/finish) is exercised by the server load report in CI and the
 * test/perf harness, which compare cached and fresh pages byte for byte.
 */
class PageCacheTest extends TestCase
{
    private $root;
    private $site;
    private $cacheDir;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/haxcms_page_cache_' . bin2hex(random_bytes(4));
        $this->site = $this->root . '/_sites/demo';
        mkdir($this->root . '/_config', 0777, true);
        mkdir($this->site, 0777, true);
        file_put_contents($this->site . '/site.json', '{"items":[]}');
        file_put_contents($this->site . '/index.php', '<?php');
        file_put_contents($this->root . '/_config/config.json', '{}');
        $this->cacheDir = $this->root . '/cache';
        putenv('HAXCMS_PAGE_CACHE_DIR=' . $this->cacheDir);
        putenv('HAXCMS_PAGE_CACHE');
    }

    protected function tearDown(): void
    {
        putenv('HAXCMS_PAGE_CACHE_DIR');
        putenv('HAXCMS_PAGE_CACHE');
        $this->rrmdir($this->root);
    }

    private function rrmdir($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir), array('.', '..')) as $f) {
            is_dir("$dir/$f") ? $this->rrmdir("$dir/$f") : unlink("$dir/$f");
        }
        rmdir($dir);
    }

    private function request(array $extra = array())
    {
        return $extra + array(
            'REQUEST_METHOD' => 'GET',
            'HTTP_ACCEPT' => 'text/html,application/xhtml+xml,*/*;q=0.8',
            'HTTP_HOST' => 'example.test',
            'REQUEST_URI' => '/_sites/demo/page-one',
            'SCRIPT_FILENAME' => $this->site . '/index.php',
        );
    }

    private function key(array $server = array())
    {
        $identity = HAXCMSPageCache::siteIdentity($this->site);
        return HAXCMSPageCache::pageKey($this->request($server), $this->site, $identity, $this->root, $this->root);
    }

    // ------------------------------------------------ what may be cached

    public static function credentialedRequests(): array
    {
        return array(
            'bearer' => array(array('HTTP_AUTHORIZATION' => 'Bearer x'), array()),
            'redirected bearer' => array(array('REDIRECT_HTTP_AUTHORIZATION' => 'Bearer x'), array()),
            'user token' => array(array('HTTP_X_HAXCMS_USER_TOKEN' => 'x'), array()),
            'site token' => array(array('HTTP_X_HAXCMS_SITE_TOKEN' => 'x'), array()),
            'refresh cookie' => array(array(), array('haxcms_refresh_token' => 'x')),
        );
    }

    #[DataProvider('credentialedRequests')]
    public function testRequestsWithCredentialsAreNeverCached(array $server, array $cookies): void
    {
        $this->assertTrue(HAXCMSPageCache::carriesCredentials($server, $cookies));
        $this->assertFalse(HAXCMSPageCache::requestIsCacheable($this->request($server), $cookies));
    }

    public function testAnSsoCookieIsNotACredential(): void
    {
        // a gate in front of PHP (Apache + Azure) leaves its own cookie: those
        // readers share the cached page
        $this->assertTrue(HAXCMSPageCache::requestIsCacheable($this->request(), array('mod_auth_openidc_session' => 'x')));
    }

    public static function uncacheableRequests(): array
    {
        return array(
            'POST' => array(array('REQUEST_METHOD' => 'POST')),
            'PATCH' => array(array('REQUEST_METHOD' => 'PATCH')),
            'markdown alternate' => array(array('HTTP_ACCEPT' => 'text/markdown')),
            'no accept' => array(array('HTTP_ACCEPT' => '')),
        );
    }

    #[DataProvider('uncacheableRequests')]
    public function testOnlyHtmlGetAndHeadAreCached(array $server): void
    {
        $this->assertFalse(HAXCMSPageCache::requestIsCacheable($this->request($server), array()));
    }

    public function testHeadIsCacheable(): void
    {
        $this->assertTrue(HAXCMSPageCache::requestIsCacheable($this->request(array('REQUEST_METHOD' => 'HEAD')), array()));
    }

    public function testOnlyASitesOwnIndexIsAPageRoute(): void
    {
        $this->assertSame($this->site, HAXCMSPageCache::siteDirFor($this->request()));
        $this->assertNull(HAXCMSPageCache::siteDirFor(array('SCRIPT_FILENAME' => $this->root . '/system/api.php')));
        // the dashboard's own index.php sits beside no site.json
        file_put_contents($this->root . '/index.php', '<?php');
        $this->assertNull(HAXCMSPageCache::siteDirFor(array('SCRIPT_FILENAME' => $this->root . '/index.php')));
    }

    // ------------------------------------------------------------ settings

    private function writeConfig($dir, array $performance)
    {
        file_put_contents($dir . '/_config/config.json', json_encode(array('performance' => $performance)));
    }

    public function testOnByDefault(): void
    {
        $s = HAXCMSPageCache::settings($this->root, $this->root, false);
        $this->assertTrue($s['enabled']);
        $apcu = function_exists('apcu_enabled') && apcu_enabled();
        $this->assertSame($apcu ? 'memory' : 'disk', $s['storage']);
    }

    public function testConfigTurnsItOffAndPicksStorage(): void
    {
        $this->writeConfig($this->root, array('pageCache' => array('enabled' => false)));
        $this->assertFalse(HAXCMSPageCache::settings($this->root, $this->root, false)['enabled']);
        $this->writeConfig($this->root, array('pageCache' => array('enabled' => true, 'storage' => 'disk')));
        $s = HAXCMSPageCache::settings($this->root, $this->root, false);
        $this->assertTrue($s['enabled']);
        $this->assertSame('disk', $s['storage']);
    }

    public function testTheEnvironmentWins(): void
    {
        $this->writeConfig($this->root, array('pageCache' => array('enabled' => true, 'storage' => 'memory')));
        $this->assertFalse(HAXCMSPageCache::settings($this->root, $this->root, 'off')['enabled']);
        $this->assertSame('disk', HAXCMSPageCache::settings($this->root, $this->root, 'file')['storage']);
    }

    public function testMemoryWithoutApcuFallsBackToDisk(): void
    {
        if (function_exists('apcu_enabled') && apcu_enabled()) {
            $this->markTestSkipped('APCu is on in this PHP');
        }
        $this->writeConfig($this->root, array('pageCache' => array('storage' => 'memory')));
        $this->assertSame('disk', HAXCMSPageCache::settings($this->root, $this->root, false)['storage']);
    }

    public function testHaxiamDefaultsToDiskAndTheOperatorCanTurnItOff(): void
    {
        $code = $this->root . '/core';
        $tenant = $this->root . '/users/someone';
        mkdir($code . '/_config', 0777, true);
        mkdir($tenant . '/_config', 0777, true);
        touch($code . '/_config/IAM');
        $s = HAXCMSPageCache::settings($tenant, $code, false);
        $this->assertTrue($s['enabled']);
        $this->assertSame('disk', $s['storage']);
        $this->writeConfig($code, array('pageCache' => array('enabled' => false)));
        $this->assertFalse(HAXCMSPageCache::settings($tenant, $code, false)['enabled'], 'the operator setting applies to every tenant');
    }

    public function testASiteCanOptOut(): void
    {
        $config = new stdClass();
        $config->site = json_decode('{"manifest":{"metadata":{"site":{"settings":{"pageCache":false}}}}}');
        $this->assertFalse(HAXCMSPageCache::siteAllowsCache($config));
        $config->site = json_decode('{"manifest":{"metadata":{"site":{"settings":{"pageCache":true}}}}}');
        $this->assertTrue(HAXCMSPageCache::siteAllowsCache($config));
        $config->site = json_decode('{"manifest":{"metadata":{"site":{"settings":{}}}}}');
        $this->assertTrue(HAXCMSPageCache::siteAllowsCache($config), 'on unless the site says no');
        $this->assertTrue(HAXCMSPageCache::siteAllowsCache(null));
    }

    // ----------------------------------------------------------- freshness

    public function testASiteWriteChangesTheKeyEvenInTheSameSecond(): void
    {
        $before = $this->key();
        // a save replaces site.json by an atomic rename; same size, same second
        ConfigStorage::writeFileAtomic($this->site . '/site.json', '{"items":[]}');
        $this->assertNotSame($before, $this->key());
    }

    public function testAConfigOrPluginChangeChangesTheKey(): void
    {
        $before = $this->key();
        HAXCMSPageCache::changed($this->root);
        $afterStamp = $this->key();
        $this->assertNotSame($before, $afterStamp);
        HAXCMSPageCache::changed($this->root);
        $this->assertNotSame($afterStamp, $this->key(), 'each change gives a new key');
        mkdir($this->root . '/_config/plugins');
        $beforeYaml = $this->key();
        file_put_contents($this->root . '/_config/plugins/plugins.yaml', "locked: []\n");
        $this->assertNotSame($beforeYaml, $this->key());
        $beforeConfig = $this->key();
        ConfigStorage::writeFileAtomic($this->root . '/_config/config.json', '{"x":1}');
        $this->assertNotSame($beforeConfig, $this->key());
    }

    public function testFlushChangesEveryKeyOfTheInstall(): void
    {
        $before = $this->key();
        $this->assertTrue(HAXCMSPageCache::flush($this->root));
        $after = $this->key();
        $this->assertNotSame($before, $after);
        $this->assertTrue(HAXCMSPageCache::flush($this->root));
        $this->assertNotSame($after, $this->key(), 'each flush gives a new key');
    }

    public function testFlushWithoutAConfigFolderReportsFailure(): void
    {
        $this->assertFalse(HAXCMSPageCache::flush($this->root . '/nowhere'));
    }

    public function testHaxiamOperatorConfigIsPartOfTheKey(): void
    {
        // HAXiam layout: <root>/cores/HAXcms-x/ is the code, <root>/_iamConfig/ the operator config
        $code = $this->root . '/iam/cores/HAXcms-1.x.x';
        mkdir($code . '/_config', 0777, true);
        mkdir($this->root . '/iam/_iamConfig', 0777, true);
        $iamConfig = $this->root . '/iam/_iamConfig/iamConfig.php';
        file_put_contents($iamConfig, '<?php // one');
        $key = function () use ($code) {
            $identity = HAXCMSPageCache::siteIdentity($this->site);
            return HAXCMSPageCache::pageKey($this->request(), $this->site, $identity, $this->root, $code);
        };
        // not a HAXiam install: the file is not read, so it is not in the key
        $plain = $key();
        ConfigStorage::writeFileAtomic($iamConfig, '<?php // two');
        $this->assertSame($plain, $key());
        // a HAXiam install: an edit to iamConfig.php gives every page a new key
        file_put_contents($code . '/_config/IAM', '');
        $before = $key();
        ConfigStorage::writeFileAtomic($iamConfig, '<?php // three');
        $this->assertNotSame($before, $key());
        $this->assertContains($iamConfig, HAXCMSPageCache::iamConfigFiles($code));
    }

    public function testConfigEntityWritesReplaceTheStamp(): void
    {
        // ConfigStorage and the plugin host call changed() with no root: HAXCMS_ROOT
        if (!defined('HAXCMS_ROOT')) {
            define('HAXCMS_ROOT', $this->root);
        }
        if (!is_dir(HAXCMS_ROOT . '/_config')) {
            mkdir(HAXCMS_ROOT . '/_config', 0777, true);
        }
        $stamp = HAXCMS_ROOT . '/_config/' . HAXCMSPageCache::STAMP;
        @unlink($stamp);
        HAXCMSPageCache::changed();
        $this->assertFileExists($stamp);
        $first = fileinode($stamp);
        HAXCMSPageCache::changed();
        clearstatcache();
        $this->assertNotSame($first, fileinode($stamp));
    }

    public function testKeysAreSeparatePerHostUrlAndSite(): void
    {
        $base = $this->key();
        $this->assertNotSame($base, $this->key(array('HTTP_HOST' => 'courses.example.test')));
        $this->assertNotSame($base, $this->key(array('REQUEST_URI' => '/_sites/demo/page-two')));
        $this->assertNotSame($base, $this->key(array('HTTPS' => 'on')));
        $other = $this->root . '/_sites/other';
        mkdir($other);
        copy($this->site . '/site.json', $other . '/site.json');
        $this->assertNotSame(
            $base,
            HAXCMSPageCache::pageKey($this->request(), $other, HAXCMSPageCache::siteIdentity($other), $this->root, $this->root)
        );
    }

    // ------------------------------------------------------ what is stored

    public function testAResponseThatSetsACookieIsNotStored(): void
    {
        $this->assertNull(HAXCMSPageCache::entryFor(array('Content-Type: text/html', 'Set-Cookie: a=b'), '<p>x</p>'));
    }

    public function testOnlyHtmlIsStored(): void
    {
        $this->assertNull(HAXCMSPageCache::entryFor(array('Content-Type: text/markdown'), '# x'));
        $this->assertNull(HAXCMSPageCache::entryFor(array('Content-Type: text/html'), ''));
    }

    public function testStoredHeadersAndBody(): void
    {
        $html = str_repeat('<p>page</p>', 200);
        $entry = HAXCMSPageCache::entryFor(array(
            'Content-Type: text/html; charset=utf-8',
            'Cache-Control: private, no-cache',
            'Content-Length: 99',
            'X-Powered-By: PHP',
            HAXCMSPageCache::HEADER . ': MISS',
        ), $html);
        $this->assertSame(array('Content-Type: text/html; charset=utf-8', 'Cache-Control: private, no-cache'), $entry['headers']);
        $this->assertSame($html, gzdecode($entry['body']));
        $this->assertLessThan(strlen($html), strlen($entry['body']), 'kept gzipped');
    }

    public static function encodings(): array
    {
        return array(
            'gzip' => array('gzip, deflate, br', true),
            'gzip with q' => array('br;q=1.0, gzip;q=0.8', true),
            'star' => array('*', true),
            'gzip refused' => array('gzip;q=0, br', false),
            'none' => array('', false),
            'identity' => array('identity', false),
        );
    }

    #[DataProvider('encodings')]
    public function testAcceptsGzip(string $header, bool $expected): void
    {
        $this->assertSame($expected, HAXCMSPageCache::acceptsGzip($header));
    }

    // ---------------------------------------------------------- disk store

    public function testDiskStoreRoundTripsAndExpires(): void
    {
        $key = $this->key();
        $entry = HAXCMSPageCache::entryFor(array('Content-Type: text/html'), "<p>one\ntwo</p>");
        HAXCMSPageCache::put('disk', $key, $entry);
        $this->assertSame($entry, HAXCMSPageCache::fetch('disk', $key));
        HAXCMSPageCache::put('disk', 'site-marker', array('allowed' => false));
        $this->assertSame(array('allowed' => false), HAXCMSPageCache::fetch('disk', 'site-marker'));
        // older than the TTL: never served, and a sweep removes it
        $files = glob($this->cacheDir . '/*/*/*');
        $this->assertNotEmpty($files);
        foreach ($files as $f) {
            touch($f, time() - HAXCMSPageCache::TTL - 5);
        }
        clearstatcache();
        $this->assertNull(HAXCMSPageCache::fetch('disk', $key));
        $removed = 0;
        foreach (glob($this->cacheDir . '/*/*', GLOB_ONLYDIR) as $dir) {
            $removed += HAXCMSPageCache::sweep($dir);
        }
        $this->assertSame(count($files), $removed);
    }

    public function testDiskFolderIsPrivate(): void
    {
        HAXCMSPageCache::put('disk', $this->key(), HAXCMSPageCache::entryFor(array('Content-Type: text/html'), '<p>x</p>'));
        $dirs = glob($this->cacheDir . '/*/*', GLOB_ONLYDIR);
        $this->assertNotEmpty($dirs);
        $this->assertSame(0700, fileperms($dirs[0]) & 0777);
    }

    public function testAnAddressWithAQueryStringIsNotCached(): void
    {
        $this->assertTrue(HAXCMSPageCache::requestIsCacheable($this->request(array()), array()));
        $this->assertFalse(HAXCMSPageCache::requestIsCacheable($this->request(array('QUERY_STRING' => 'n=1')), array()));
        $uri = $this->request(array());
        $uri['REQUEST_URI'] = (isset($uri['REQUEST_URI']) ? $uri['REQUEST_URI'] : '/') . '?n=1';
        $this->assertFalse(HAXCMSPageCache::requestIsCacheable($uri, array()));
    }

    public function testADiskFolderOthersCanWriteToIsNotUsed(): void
    {
        $key = $this->key();
        $entry = HAXCMSPageCache::entryFor(array('Content-Type: text/html'), '<p>x</p>');
        HAXCMSPageCache::put('disk', $key, $entry);
        $this->assertSame($entry, HAXCMSPageCache::fetch('disk', $key));
        $folder = HAXCMSPageCache::diskDirectory();
        $this->assertTrue(HAXCMSPageCache::diskFolderIsTrusted($folder));
        // as if another account had made the folder: open to everyone
        chmod($folder, 0777);
        HAXCMSPageCache::put('disk', $key . 'b', $entry);
        $this->assertNull(HAXCMSPageCache::fetch('disk', $key));
        $this->assertNull(HAXCMSPageCache::fetch('disk', $key . 'b'));
        chmod($folder, 0700);
        HAXCMSPageCache::put('disk', $key . 'c', $entry);
        $this->assertSame($entry, HAXCMSPageCache::fetch('disk', $key . 'c'));
    }

    public function testADiskFolderThatIsALinkIsNotUsed(): void
    {
        $key = $this->key();
        $entry = HAXCMSPageCache::entryFor(array('Content-Type: text/html'), '<p>x</p>');
        HAXCMSPageCache::put('disk', $key, $entry);
        $folder = HAXCMSPageCache::diskDirectory();
        rename($folder, $folder . '-real');
        symlink($folder . '-real', $folder);
        HAXCMSPageCache::put('disk', $key . 'b', $entry);
        $this->assertNull(HAXCMSPageCache::fetch('disk', $key));
        unlink($folder);
        rename($folder . '-real', $folder);
    }

    public function testAFullDiskFolderKeepsNoMorePages(): void
    {
        $key = $this->key();
        $entry = HAXCMSPageCache::entryFor(array('Content-Type: text/html'), '<p>x</p>');
        HAXCMSPageCache::put('disk', $key, $entry);
        $shards = glob($this->cacheDir . '/*/*', GLOB_ONLYDIR);
        $this->assertCount(1, $shards);
        $shard = $shards[0];
        for ($i = HAXCMSPageCache::entryCount($shard); $i < HAXCMSPageCache::SHARD_MAX_ENTRIES; $i++) {
            file_put_contents($shard . '/filler-' . $i, 'x');
        }
        // a key that lands in the same folder
        $other = null;
        for ($i = 0; $i < 100000 && $other === null; $i++) {
            $candidate = 'k' . $i;
            if (substr(hash('xxh128', $candidate), 0, 2) === basename($shard)) {
                $other = $candidate;
            }
        }
        $this->assertNotNull($other);
        HAXCMSPageCache::put('disk', $other, $entry);
        $this->assertNull(HAXCMSPageCache::fetch('disk', $other));
        // the page already there is still replaced and served
        HAXCMSPageCache::put('disk', $key, $entry);
        $this->assertSame($entry, HAXCMSPageCache::fetch('disk', $key));
        // once the old files expire, the folder takes pages again
        foreach (glob($shard . '/filler-*') as $f) {
            touch($f, time() - HAXCMSPageCache::TTL - 5);
        }
        clearstatcache();
        HAXCMSPageCache::put('disk', $other, $entry);
        $this->assertSame($entry, HAXCMSPageCache::fetch('disk', $other));
    }

    /**
     * The page kept is the page sent: what a plugin adds once the shell is
     * printed (HAXSiteConfig::finishPluginRender, a later shutdown function)
     * is in it, and a page a plugin marks as not to be kept there is not kept.
     * Runs in its own process, since shutdown functions only run at the end.
     */
    public function testThePageIsKeptAfterPluginsHaveFinishedIt(): void
    {
        foreach (array(false, true) as $skip) {
            $key = $this->key() . ($skip ? '-skip' : '');
            $script = '<?php
putenv("HAXCMS_PAGE_CACHE_DIR=" . $argv[2]);
require $argv[1];
$capture = new ReflectionProperty("HAXCMSPageCache", "capture");
$capture->setValue(null, array("storage" => "disk", "key" => $argv[3], "siteKey" => $argv[3] . "-site", "siteKnown" => false));
ob_start();
register_shutdown_function(array("HAXCMSPageCache", "finishLast"));
ob_start();
register_shutdown_function(function () use ($argv) {
    $html = ob_get_clean();
    if ($argv[4] === "1") {
        HAXCMSPageCache::skipThisResponse();
    }
    print str_replace("</head>", "<b>plugin</b></head>", $html);
});
http_response_code(200);
print "<head></head>";
';
            $file = tempnam(sys_get_temp_dir(), 'hax-cache-order-');
            file_put_contents($file, $script);
            $out = shell_exec(implode(' ', array_map('escapeshellarg', array(PHP_BINARY, $file, dirname(__DIR__, 2) . '/lib/PageCache.php', $this->cacheDir, $key, $skip ? '1' : '0'))) . ' 2>&1');
            unlink($file);
            $this->assertSame('<head><b>plugin</b></head>', $out);
            $kept = HAXCMSPageCache::fetch('disk', $key);
            if ($skip) {
                $this->assertNull($kept);
            } else {
                $this->assertIsArray($kept);
                $this->assertSame($out, gzdecode($kept['body']));
            }
        }
    }
}
