<?php
/**
 * HAXcms page cache: anonymous visitors' page loads served from a stored copy.
 *
 * Every landing on a site page makes PHP load HAXcms and render the page's HTML
 * from scratch, the same bytes every time until something changes. The cache
 * keeps that HTML and answers the next visitor's request for the same URL right
 * after HAXCMS_ROOT is known in bootstrapHAX.php, before HAXcms itself loads.
 * On by default; on and off in Configuration (Performance), per site in the
 * site's details (Advanced), and HAXCMS_PAGE_CACHE=off in the environment
 * turns it off whatever the settings say.
 *
 * Invariants (the tests in tests/Unit/PageCacheTest.php hold these):
 * - Credentials: a request carrying credentials (Authorization, the HAXcms
 *   user or site token headers, the refresh cookie) is never answered from the
 *   cache and its response is never stored, so editors always get a fresh
 *   render. Access gates that run before PHP (Apache, an SSO module) are not
 *   credentials: whoever passes them gets the same cached page.
 * - What is stored: a site's own index.php page route only (never the API, the
 *   dashboard or the CLI), GET or HEAD, an address with no query string, an
 *   HTML request, a 200, no Set-Cookie,
 *   no PHP error, and only when no plugin marked the render uncacheable
 *   (render context `cacheable`, plugin spec 06) or answered it itself.
 * - Freshness: a stored page is only served while what it was built from is
 *   unchanged. Its key includes the host, scheme and URI, site.json's inode,
 *   size, mtime and ctime (every site write replaces site.json by an atomic
 *   rename, so any save gives it a new inode), the site's index.php and
 *   config.php, the install's config.json (and the HAXiam operator's), the
 *   plugin deployment config, the HAXcms code (lib/HAXCMS.php and BRANCH.txt),
 *   and a stamp file that every config entity write and plugin file write
 *   replaces (changed()). A page under an old key is never served again; it
 *   ages out after TTL.
 * - Isolation: the key includes the site's folder path, so sites, HAXiam
 *   tenants and hosts never share an entry.
 * - Per site: a site whose settings say pageCache false is never cached; the
 *   choice is remembered against that site.json's identity, so changing it
 *   takes effect on the next request.
 *
 * - Ceiling: memory is bounded by APCu's own size (apc.shm_size); on disk
 *   each of the 256 folders holds at most SHARD_MAX_ENTRIES files, and a page
 *   that would go over is rendered but not kept.
 * - Disk folder: only a real folder this PHP user owns, that no other account
 *   can write to, is read or written. Anything else (a link, a folder another
 *   account made first in the shared temp folder) turns the disk cache off
 *   for the request, so nobody else's files are ever replayed to visitors.
 *
 * Storage: memory (APCu) or disk (gzip files under the system temp folder,
 * swept as they expire). "auto" picks disk on HAXiam (many sites, more pages
 * than APCu holds) and memory elsewhere when APCu is loaded. Pages are kept
 * gzipped and sent as they are to browsers that accept gzip.
 */
final class HAXCMSPageCache
{
    const TTL = 600;
    const HEADER = 'X-HAXcms-Page-Cache';
    const STAMP = '.page-cache-stamp';
    const PREFIX = 'haxcms-page:';
    /** one in this many disk stores also sweeps expired files from one folder */
    const SWEEP_ONE_IN = 200;
    /** most files one of the 256 disk folders may hold (about 32,000 pages in all) */
    const SHARD_MAX_ENTRIES = 128;

    /** @var array|null what finish() needs for the response being captured */
    private static $capture = null;
    /** @var bool set when this response must not be stored */
    private static $skip = false;
    /** @var array<string, bool> disk folders already checked in this request */
    private static $trusted = array();

    // ---------------------------------------------------------------- entry

    /**
     * Answer from the cache and exit, or start capturing this response.
     * Called from bootstrapHAX.php once HAXCMS_ROOT is known.
     *
     * @param string $root HAXCMS_ROOT (for HAXiam, the tenant's folder)
     */
    public static function handle($root)
    {
        $server = $_SERVER;
        if (PHP_SAPI === 'cli' || !self::requestIsCacheable($server, $_COOKIE)) {
            return;
        }
        $siteDir = self::siteDirFor($server);
        if ($siteDir === null) {
            return;
        }
        $codeRoot = self::codeRoot();
        $settings = self::settings($root, $codeRoot, getenv('HAXCMS_PAGE_CACHE'));
        if (!$settings['enabled']) {
            return;
        }
        $identity = self::siteIdentity($siteDir);
        if ($identity === null) {
            return;
        }
        $storage = $settings['storage'];
        $siteKey = self::siteKey($identity);
        $siteAllowed = self::fetch($storage, $siteKey);
        $siteKnown = is_array($siteAllowed);
        if ($siteKnown && empty($siteAllowed['allowed'])) {
            return;
        }
        $key = self::pageKey($server, $siteDir, $identity, $root, $codeRoot);
        $hit = self::fetch($storage, $key);
        if (is_array($hit) && isset($hit['headers'], $hit['body'])) {
            self::send($hit, $server);
            exit;
        }
        header(self::HEADER . ': MISS');
        self::$skip = false;
        self::$capture = array(
            'storage' => $storage,
            'key' => $key,
            'siteKey' => $siteKey,
            'siteKnown' => $siteKnown,
        );
        ob_start();
        register_shutdown_function(array('HAXCMSPageCache', 'finishLast'));
    }

    // ------------------------------------------------- what may be cached

    /** GET or HEAD, asking for HTML, with no credentials. */
    public static function requestIsCacheable(array $server, array $cookies)
    {
        $method = isset($server['REQUEST_METHOD']) ? $server['REQUEST_METHOD'] : '';
        if ($method !== 'GET' && $method !== 'HEAD') {
            return false;
        }
        if (self::carriesCredentials($server, $cookies)) {
            return false;
        }
        // Security (SEC-DOS): a query string is never part of a cached page.
        // Anyone can make up as many as they like, and each would be kept as
        // one more copy of the same page
        if (self::hasQueryString($server)) {
            return false;
        }
        // the page route answers markdown, yaml or xml alternates by Accept;
        // only the HTML page a browser asks for is cached
        $accept = isset($server['HTTP_ACCEPT']) ? strtolower((string) $server['HTTP_ACCEPT']) : '';
        return strpos($accept, 'text/html') !== false || strpos($accept, 'application/xhtml+xml') !== false;
    }

    /** Whether the request's address carries a query string (even an empty "?"). */
    public static function hasQueryString(array $server)
    {
        if (isset($server['QUERY_STRING']) && (string) $server['QUERY_STRING'] !== '') {
            return true;
        }
        return isset($server['REQUEST_URI']) && strpos((string) $server['REQUEST_URI'], '?') !== false;
    }

    /** Same test as HAXCMS::requestCarriesCredentials(), usable before HAXcms loads. */
    public static function carriesCredentials(array $server, array $cookies)
    {
        foreach (array('HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'HTTP_X_HAXCMS_USER_TOKEN', 'HTTP_X_HAXCMS_SITE_TOKEN') as $h) {
            if (isset($server[$h]) && is_string($server[$h]) && trim($server[$h]) !== '') {
                return true;
            }
        }
        return isset($cookies['haxcms_refresh_token']) && $cookies['haxcms_refresh_token'] !== '';
    }

    /** The site folder when this request runs a site's own index.php, else null. */
    public static function siteDirFor(array $server)
    {
        $script = isset($server['SCRIPT_FILENAME']) ? (string) $server['SCRIPT_FILENAME'] : '';
        if ($script === '' || basename($script) !== 'index.php') {
            return null;
        }
        $dir = dirname($script);
        return is_file($dir . '/site.json') ? $dir : null;
    }

    /**
     * Whether the cache is on and where it keeps pages.
     *
     * @param string $root HAXCMS_ROOT
     * @param string $codeRoot the HAXcms code folder (differs from $root on HAXiam)
     * @param string|false $env HAXCMS_PAGE_CACHE: off, on, memory, disk (file)
     * @return array{enabled: bool, storage: string}
     */
    public static function settings($root, $codeRoot, $env)
    {
        $env = is_string($env) ? strtolower(trim($env)) : '';
        $iam = is_file(rtrim($codeRoot, '/') . '/_config/IAM');
        $configs = array(rtrim($root, '/') . '/_config/config.json');
        if ($iam && rtrim($codeRoot, '/') !== rtrim($root, '/')) {
            // the HAXiam operator's setting applies to every tenant
            $configs[] = rtrim($codeRoot, '/') . '/_config/config.json';
        }
        $enabled = true;
        $storage = 'auto';
        foreach ($configs as $file) {
            $block = self::readPerformanceBlock($file);
            if ($block['enabled'] === false) {
                $enabled = false;
            }
            if ($block['storage'] !== 'auto') {
                $storage = $block['storage'];
            }
        }
        if ($env === 'off' || $env === '0' || $env === 'false') {
            $enabled = false;
        }
        if ($env === 'memory' || $env === 'disk' || $env === 'file') {
            $storage = $env === 'file' ? 'disk' : $env;
        }
        $apcu = function_exists('apcu_enabled') && apcu_enabled();
        if ($storage === 'auto') {
            $storage = ($iam || !$apcu) ? 'disk' : 'memory';
        }
        if ($storage === 'memory' && !$apcu) {
            $storage = 'disk';
        }
        return array('enabled' => $enabled, 'storage' => $storage);
    }

    /** The performance.pageCache block of a config.json: enabled (bool|null) and storage. */
    public static function readPerformanceBlock($file)
    {
        $out = array('enabled' => null, 'storage' => 'auto');
        if (!is_file($file)) {
            return $out;
        }
        $config = json_decode((string) @file_get_contents($file), true);
        if (!is_array($config) || !isset($config['performance']['pageCache']) || !is_array($config['performance']['pageCache'])) {
            return $out;
        }
        $block = $config['performance']['pageCache'];
        if (array_key_exists('enabled', $block) && is_bool($block['enabled'])) {
            $out['enabled'] = $block['enabled'];
        }
        if (isset($block['storage']) && in_array($block['storage'], array('auto', 'memory', 'disk'), true)) {
            $out['storage'] = $block['storage'];
        }
        return $out;
    }

    // --------------------------------------------------------------- keys

    /** site.json's identity plus the site's own entry files, or null when there is no site.json. */
    public static function siteIdentity($siteDir)
    {
        clearstatcache();
        $manifest = @stat($siteDir . '/site.json');
        if ($manifest === false) {
            return null;
        }
        return $siteDir . "\0" . $manifest['ino'] . '.' . $manifest['size'] . '.' . $manifest['mtime'] . '.' . $manifest['ctime']
            . "\0" . self::fileStamp($siteDir . '/index.php') . "\0" . self::fileStamp($siteDir . '/config.php');
    }

    public static function siteKey($identity)
    {
        return self::PREFIX . 'site:' . hash('xxh128', $identity);
    }

    /** The key of this page: the URL, the site's identity and everything else a render depends on. */
    public static function pageKey(array $server, $siteDir, $identity, $root, $codeRoot)
    {
        $config = rtrim($root, '/') . '/_config';
        $code = rtrim($codeRoot, '/');
        $proto = isset($server['HTTP_X_FORWARDED_PROTO']) ? strtolower((string) $server['HTTP_X_FORWARDED_PROTO']) : '';
        $parts = array(
            isset($server['HTTP_HOST']) ? strtolower((string) $server['HTTP_HOST']) : '',
            (!empty($server['HTTPS']) && $server['HTTPS'] !== 'off') ? 'https' : 'http',
            $proto,
            isset($server['REQUEST_URI']) ? (string) $server['REQUEST_URI'] : '',
            $identity,
            self::fileStamp($config . '/' . self::STAMP),
            self::fileStamp($config . '/config.json'),
            self::fileStamp($config . '/config.php'),
            self::fileStamp($config . '/plugins/plugins.yaml'),
            self::fileStamp($code . '/_config/config.json'),
            // the install-wide stamp: flush() replaces it, so every page of
            // every site (and every HAXiam tenant) on this code is rendered fresh
            self::fileStamp($code . '/_config/' . self::STAMP),
            self::fileStamp($code . '/BRANCH.txt'),
            self::fileStamp(__DIR__ . '/HAXCMS.php'),
            (string) getenv('HAXCMS_PLUGINS'),
            (string) getenv('HAXCMS_PLUGIN_DIRS'),
        );
        // HAXiam's operator config runs on every request and can change what
        // a page prints (its CDN, its front-end context), so a page rendered
        // before an edit to it is never served after one
        if (is_file($code . '/_config/IAM')) {
            foreach (self::iamConfigFiles($code) as $file) {
                $parts[] = self::fileStamp($file);
            }
        }
        return self::PREFIX . hash('xxh128', implode("\0", $parts));
    }

    /** The HAXiam operator config files a render reads, for a code root under cores/. */
    public static function iamConfigFiles($code)
    {
        $iam = dirname(dirname(rtrim($code, '/'))) . '/_iamConfig';
        return array($iam . '/iamConfig.php', $iam . '/HAXcmsConfig.php', '/var/IAMCONFIG.php');
    }

    /**
     * Every stored page of this install stops matching: the install-wide
     * stamp in the code root's _config is replaced, which is part of every
     * page key. Works for disk and memory storage alike, and from the CLI,
     * since nothing has to be deleted. Returns false when the stamp could not
     * be written (no _config folder, or no write access to it).
     *
     * @param string|null $codeRoot the HAXcms code root; defaults to this one
     */
    public static function flush($codeRoot = null)
    {
        $code = rtrim($codeRoot === null ? self::codeRoot() : $codeRoot, '/');
        $dir = $code . '/_config';
        if (!is_dir($dir) || !is_writable($dir)) {
            return false;
        }
        $before = self::fileStamp($dir . '/' . self::STAMP);
        self::changed($code);
        clearstatcache();
        return self::fileStamp($dir . '/' . self::STAMP) !== $before;
    }

    private static function fileStamp($file)
    {
        $s = @stat($file);
        return $s === false ? '-' : $s['ino'] . '.' . $s['size'] . '.' . $s['mtime'];
    }

    public static function codeRoot()
    {
        return dirname(__DIR__, 4);
    }

    // ------------------------------------------------------------ signals

    /**
     * Something a render can depend on changed outside site.json (a config
     * entity, a plugin's settings, records or files): replace the stamp so
     * every page of this install is rendered fresh on its next request.
     *
     * @param string|null $root HAXCMS_ROOT; defaults to the constant
     */
    public static function changed($root = null)
    {
        if ($root === null) {
            if (!defined('HAXCMS_ROOT')) {
                return;
            }
            $root = HAXCMS_ROOT;
        }
        $dir = rtrim($root, '/') . '/_config';
        if (!is_dir($dir)) {
            return;
        }
        $target = $dir . '/' . self::STAMP;
        $tmp = $target . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        // a new file renamed over the old one: a new inode, so the key changes
        // even for two changes in the same second
        if (@file_put_contents($tmp, (string) microtime(true)) !== false && !@rename($tmp, $target)) {
            @unlink($tmp);
        }
    }

    /** This response must not be stored (a plugin's render said so). */
    public static function skipThisResponse()
    {
        self::$skip = true;
    }

    // ------------------------------------------------------------ storing

    /**
     * Shutdown functions run in the order they were registered, and handle()
     * registers before HAXcms loads. A page is not finished until the later
     * ones have run: finishPluginRender() puts in what plugins add, stamps
     * the script nonce, and may say the page must not be kept. So this puts
     * finish() at the end of the line instead of storing the page now.
     */
    public static function finishLast()
    {
        register_shutdown_function(array('HAXCMSPageCache', 'finish'));
    }

    /** Shutdown: keep this response if it is a clean 200 HTML page. */
    public static function finish()
    {
        $c = self::$capture;
        self::$capture = null;
        if ($c === null || self::$skip) {
            return;
        }
        $err = error_get_last();
        if ($err !== null && in_array($err['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR), true)) {
            return;
        }
        if (http_response_code() !== 200 || ob_get_level() < 1) {
            return;
        }
        $allowed = self::siteAllowsCache(isset($GLOBALS['HAXSiteConfig']) ? $GLOBALS['HAXSiteConfig'] : null);
        if (!$c['siteKnown'] || !$allowed) {
            self::put($c['storage'], $c['siteKey'], array('allowed' => $allowed));
        }
        if (!$allowed) {
            return;
        }
        $body = ob_get_contents();
        $entry = self::entryFor(headers_list(), is_string($body) ? $body : '');
        if ($entry !== null) {
            self::put($c['storage'], $c['key'], $entry);
        }
    }

    /** Whether the site just rendered allows it: yes unless its settings say pageCache false. */
    public static function siteAllowsCache($config)
    {
        $settings = (is_object($config) && isset($config->site->manifest->metadata->site->settings))
            ? $config->site->manifest->metadata->site->settings
            : null;
        return !(is_object($settings) && isset($settings->pageCache) && $settings->pageCache === false);
    }

    /**
     * What to keep for a response: its headers (no cookies, no length or
     * encoding, which change with how it is sent) and its body, gzipped.
     * Null when it must not be kept.
     */
    public static function entryFor(array $headerLines, $body)
    {
        if ($body === '') {
            return null;
        }
        $headers = array();
        $html = false;
        foreach ($headerLines as $line) {
            $name = strtolower(trim((string) strtok($line, ':')));
            if ($name === 'set-cookie') {
                return null;
            }
            if (in_array($name, array(strtolower(self::HEADER), 'x-powered-by', 'content-length', 'content-encoding', 'vary'), true)) {
                continue;
            }
            if ($name === 'content-type' && stripos($line, 'text/html') === false) {
                return null;
            }
            if ($name === 'content-type') {
                $html = true;
            }
            $headers[] = $line;
        }
        if (!$html) {
            // PHP's default for a page that set no type
            $headers[] = 'Content-Type: text/html; charset=UTF-8';
        }
        $gz = gzencode($body, 6);
        if ($gz === false) {
            return null;
        }
        return array('headers' => $headers, 'body' => $gz);
    }

    /** Send a stored page: gzipped as kept, or unzipped for a client that did not ask for gzip. */
    public static function send(array $entry, array $server)
    {
        http_response_code(200);
        foreach ($entry['headers'] as $line) {
            header($line, false);
        }
        header(self::HEADER . ': HIT');
        header('Vary: Accept-Encoding', false);
        $gzip = self::acceptsGzip(isset($server['HTTP_ACCEPT_ENCODING']) ? (string) $server['HTTP_ACCEPT_ENCODING'] : '');
        $body = $gzip ? $entry['body'] : (string) gzdecode($entry['body']);
        if ($gzip) {
            header('Content-Encoding: gzip');
        }
        header('Content-Length: ' . strlen($body));
        if (!isset($server['REQUEST_METHOD']) || $server['REQUEST_METHOD'] !== 'HEAD') {
            print $body;
        }
    }

    /** Whether an Accept-Encoding header allows gzip (gzip or *, with a q above 0). */
    public static function acceptsGzip($header)
    {
        foreach (explode(',', strtolower($header)) as $token) {
            $parts = explode(';', $token);
            $name = trim($parts[0]);
            if ($name !== 'gzip' && $name !== '*') {
                continue;
            }
            $q = 1.0;
            for ($i = 1; $i < count($parts); $i++) {
                $pair = explode('=', trim($parts[$i]), 2);
                if (count($pair) === 2 && trim($pair[0]) === 'q') {
                    $q = (float) trim($pair[1]);
                }
            }
            if ($q > 0) {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------ storage

    public static function fetch($storage, $key)
    {
        if ($storage === 'memory') {
            $value = apcu_fetch($key, $ok);
            return $ok && is_array($value) ? $value : null;
        }
        if (!self::diskFolderIsTrusted(self::diskDirectory())) {
            return null;
        }
        $file = self::file($key);
        $s = @stat($file);
        if ($s === false || $s['mtime'] < time() - self::TTL) {
            return null;
        }
        $raw = @file_get_contents($file);
        if (!is_string($raw) || strlen($raw) < 5) {
            return null;
        }
        // disk entries: a JSON header line, then the gzipped body as is
        $split = strpos($raw, "\n");
        if ($split === false) {
            return null;
        }
        $meta = json_decode(substr($raw, 0, $split), true);
        if (!is_array($meta)) {
            return null;
        }
        if (isset($meta['allowed'])) {
            return array('allowed' => (bool) $meta['allowed']);
        }
        if (!isset($meta['headers']) || !is_array($meta['headers'])) {
            return null;
        }
        return array('headers' => $meta['headers'], 'body' => substr($raw, $split + 1));
    }

    public static function put($storage, $key, array $entry)
    {
        if ($storage === 'memory') {
            apcu_store($key, $entry, self::TTL);
            return;
        }
        $file = self::file($key);
        $dir = dirname($file);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            return;
        }
        unset(self::$trusted[self::diskDirectory()]);
        if (!self::diskFolderIsTrusted(self::diskDirectory())) {
            return;
        }
        // Security (SEC-DOS): a full folder is swept, and if it is still full
        // this page is not kept
        if (self::entryCount($dir) >= self::SHARD_MAX_ENTRIES && !is_file($file)) {
            self::sweep($dir);
            if (self::entryCount($dir) >= self::SHARD_MAX_ENTRIES) {
                return;
            }
        }
        $meta = isset($entry['allowed']) ? array('allowed' => (bool) $entry['allowed']) : array('headers' => $entry['headers']);
        $line = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($line === false) {
            return;
        }
        $tmp = $file . '.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $contents = $line . "\n" . (isset($entry['body']) ? $entry['body'] : '');
        if (@file_put_contents($tmp, $contents) !== false) {
            if (!@rename($tmp, $file)) {
                @unlink($tmp);
            }
        }
        if (random_int(1, self::SWEEP_ONE_IN) === 1) {
            self::sweep(dirname($dir) . '/' . bin2hex(random_bytes(1)));
        }
    }

    /** How many files one disk folder holds. */
    public static function entryCount($dir)
    {
        $names = @scandir($dir);
        return is_array($names) ? max(0, count($names) - 2) : 0;
    }

    /**
     * Security (SEC-PATH): whether the disk cache's folder is ours alone. It
     * lives under the system temp folder, which other accounts on the server
     * can write to, so one of them could make the folder first and fill it
     * with pages of its own. Only a real folder (not a link) owned by this PHP
     * user, with no write access for group or others, is used.
     */
    public static function diskFolderIsTrusted($dir)
    {
        if (isset(self::$trusted[$dir])) {
            return self::$trusted[$dir];
        }
        clearstatcache(true, $dir);
        $s = @lstat($dir);
        $ok = is_array($s)
            && ($s['mode'] & 0170000) === 0040000
            && ($s['mode'] & 0022) === 0;
        if ($ok) {
            $uid = self::processUid();
            $ok = $uid === null || $s['uid'] === $uid;
        }
        return self::$trusted[$dir] = $ok;
    }

    /** The user id PHP runs as, or null where it cannot be told (no POSIX extension, Windows). */
    private static function processUid()
    {
        if (function_exists('posix_geteuid')) {
            return posix_geteuid();
        }
        $probe = @tmpfile();
        if ($probe === false) {
            return null;
        }
        $s = @fstat($probe);
        fclose($probe);
        return (is_array($s) && isset($s['uid']) && DIRECTORY_SEPARATOR === '/') ? $s['uid'] : null;
    }

    /** Remove expired entries (and stray temp files) from one of the 256 folders. */
    public static function sweep($dir)
    {
        if (!is_dir($dir)) {
            return 0;
        }
        $removed = 0;
        $before = time() - self::TTL;
        foreach ((array) @scandir($dir) as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $s = @stat($dir . '/' . $name);
            if ($s !== false && $s['mtime'] < $before && @unlink($dir . '/' . $name)) {
                $removed++;
            }
        }
        return $removed;
    }

    /** The disk folder: per user and install, private to the PHP user. */
    public static function diskDirectory()
    {
        $base = getenv('HAXCMS_PAGE_CACHE_DIR');
        if (!is_string($base) || trim($base) === '') {
            $base = rtrim(sys_get_temp_dir(), '/') . '/haxcms-page-cache';
        }
        return rtrim($base, '/') . '/' . substr(hash('xxh128', self::codeRoot()), 0, 12);
    }

    private static function file($key)
    {
        $hash = hash('xxh128', $key);
        return self::diskDirectory() . '/' . substr($hash, 0, 2) . '/' . $hash;
    }
}
