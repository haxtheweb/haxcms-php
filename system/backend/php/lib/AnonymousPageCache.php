<?php
/**
 * PROTOTYPE: full-page cache for anonymous visitors' page routes.
 *
 * A visitor landing on a site page makes PHP bootstrap HAXcms and render the
 * page's HTML from scratch (~7 ms of CPU on a 500-page site), the same bytes
 * every time until the site changes. This keeps that HTML and answers the next
 * anonymous request for the same URL before HAXcms bootstraps at all.
 *
 * Runs first thing in bootstrapHAX.php. Only a site's own index.php (a page
 * route) is cached; the API, the dashboard and the CLI never are.
 *
 * Invariants:
 * - Never serves or stores a response for a request that carries credentials
 *   (Authorization, the HAXcms user/site token headers, the refresh cookie):
 *   the same test as HAXCMS::requestCarriesCredentials().
 * - Only GET/HEAD, only 200 responses, never one that set a cookie, never
 *   after a PHP error.
 * - A stored page is only served while everything it was built from is
 *   unchanged: the cache key includes site.json's inode, mtime, size and ctime
 *   (every site write replaces site.json by an atomic rename, so any write
 *   gives it a new inode), the site's index.php and config.php, the HAXcms
 *   install's _config/config.php and config.json, and this HAXcms code (the
 *   mtime of lib/HAXCMS.php). A page from an old key is never served; it ages
 *   out by TTL.
 * - HAXiam installs (_config/IAM) are not cached by this prototype.
 *
 * Turn it off with the HAXCMS_PAGE_CACHE=off environment variable (or
 * SetEnv in Apache). HAXCMS_PAGE_CACHE=file keeps pages on disk under the
 * system temp folder instead of APCu.
 */
final class AnonymousPageCache
{
    const TTL = 600;
    const HEADER = 'X-HAXcms-Page-Cache';

    /** Serve a cached page and exit, or start capturing this one. */
    public static function handle()
    {
        $mode = self::mode();
        if ($mode === 'off') {
            return;
        }
        $key = self::key();
        if ($key === null) {
            return;
        }
        $hit = self::fetch($mode, $key);
        if (is_array($hit)) {
            http_response_code(200);
            foreach ($hit['headers'] as $line) {
                header($line, false);
            }
            header(self::HEADER . ': HIT');
            if ($_SERVER['REQUEST_METHOD'] !== 'HEAD') {
                print $hit['body'];
            }
            exit;
        }
        header(self::HEADER . ': MISS');
        ob_start();
        register_shutdown_function(function () use ($mode, $key) {
            AnonymousPageCache::store($mode, $key);
        });
    }

    private static function mode()
    {
        $env = getenv('HAXCMS_PAGE_CACHE');
        if ($env === false && isset($_SERVER['HAXCMS_PAGE_CACHE'])) {
            $env = $_SERVER['HAXCMS_PAGE_CACHE'];
        }
        $env = is_string($env) ? strtolower(trim($env)) : '';
        if ($env === 'off' || PHP_SAPI === 'cli') {
            return 'off';
        }
        if ($env === 'file') {
            return 'file';
        }
        return function_exists('apcu_enabled') && apcu_enabled() ? 'apcu' : 'off';
    }

    /** The cache key for this request, or null when it must not be cached. */
    private static function key()
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '';
        if ($method !== 'GET' && $method !== 'HEAD') {
            return null;
        }
        foreach (array('HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'HTTP_X_HAXCMS_USER_TOKEN', 'HTTP_X_HAXCMS_SITE_TOKEN') as $h) {
            if (isset($_SERVER[$h]) && is_string($_SERVER[$h]) && trim($_SERVER[$h]) !== '') {
                return null;
            }
        }
        if (isset($_COOKIE['haxcms_refresh_token'])) {
            return null;
        }
        $script = isset($_SERVER['SCRIPT_FILENAME']) ? (string) $_SERVER['SCRIPT_FILENAME'] : '';
        if (basename($script) !== 'index.php') {
            return null;
        }
        $siteDir = dirname($script);
        $root = dirname(__DIR__, 4);
        if (file_exists($root . '/_config/IAM')) {
            return null;
        }
        $manifest = @stat($siteDir . '/site.json');
        if ($manifest === false) {
            return null; // not a site (the HAXcms dashboard's own index.php)
        }
        // the page route answers by Accept (HTML vs alternates): key on it
        $accept = isset($_SERVER['HTTP_ACCEPT']) ? (string) $_SERVER['HTTP_ACCEPT'] : '';
        $parts = array(
            isset($_SERVER['HTTP_HOST']) ? strtolower((string) $_SERVER['HTTP_HOST']) : '',
            !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https' : 'http',
            isset($_SERVER['HTTP_X_FORWARDED_PROTO']) ? (string) $_SERVER['HTTP_X_FORWARDED_PROTO'] : '',
            isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '',
            $accept,
            $siteDir,
            $manifest['ino'] . '.' . $manifest['mtime'] . '.' . $manifest['size'] . '.' . $manifest['ctime'],
            @filemtime($script),
            @filemtime($siteDir . '/config.php'),
            @filemtime($root . '/_config/config.php'),
            @filemtime($root . '/_config/config.json'),
            @filemtime(__DIR__ . '/HAXCMS.php'),
        );
        return 'haxcms-page:' . hash('xxh128', implode("\0", $parts));
    }

    private static function fetch($mode, $key)
    {
        if ($mode === 'apcu') {
            $value = apcu_fetch($key, $ok);
            return $ok ? $value : null;
        }
        $file = self::file($key);
        if (!is_file($file) || filemtime($file) < time() - self::TTL) {
            return null;
        }
        $value = json_decode((string) @file_get_contents($file), true);
        return is_array($value) && isset($value['headers'], $value['body']) ? $value : null;
    }

    /** Shutdown: keep this response if it is a clean 200 with no cookies. */
    public static function store($mode, $key)
    {
        $err = error_get_last();
        if ($err !== null && in_array($err['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true)) {
            return;
        }
        if (http_response_code() !== 200 || ob_get_level() < 1) {
            return;
        }
        $body = ob_get_contents();
        if (!is_string($body) || $body === '') {
            return;
        }
        $headers = array();
        foreach (headers_list() as $line) {
            $name = strtolower(trim(strtok($line, ':')));
            if ($name === 'set-cookie') {
                return;
            }
            if ($name === strtolower(self::HEADER) || $name === 'x-powered-by') {
                continue;
            }
            $headers[] = $line;
        }
        $entry = array('headers' => $headers, 'body' => $body);
        if ($mode === 'apcu') {
            apcu_store($key, $entry, self::TTL);
            return;
        }
        $file = self::file($key);
        $dir = dirname($file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        $tmp = $file . '.' . getmypid() . '.tmp';
        $json = json_encode($entry, JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json !== false && @file_put_contents($tmp, $json) !== false) {
            @rename($tmp, $file);
        }
    }

    private static function file($key)
    {
        $hash = substr($key, strlen('haxcms-page:'));
        return sys_get_temp_dir() . '/haxcms-page-cache/' . substr($hash, 0, 2) . '/' . $hash;
    }
}
