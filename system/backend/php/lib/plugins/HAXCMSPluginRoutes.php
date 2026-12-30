<?php
/**
 * DRAFT (plugin platform, haxtheweb/issues#3356; mirrors haxcms-nodejs#138 src/lib/plugins/pluginRoutes.js).
 *
 * Plugin operations (spec/05): each plugin's config/openapi.yaml paths live under
 *   site scope    x/api/v1/plugins/<id>/...    (and <sitesDirectory>/<site>/x/api/v1/plugins/<id>/...)
 *   system scope  system/api/v1/plugins/<id>/...
 * plus GET .../plugins/contributions (spec/07). The engine enforces each operation's declared security from the
 * credentials resolved here. Core's own routes are the plugin registry and enablement (spec/03, The plugin registry;
 * the same as haxcms-nodejs pluginRoutes.js):
 *   GET  system/api/v1/plugins                  the registry for the system        (JWT + user token)
 *   POST system/api/v1/plugins/<id>/enable      enable for the whole system        (JWT + user token)
 *   POST system/api/v1/plugins/<id>/disable
 *   GET  x/api/v1/plugins                       the registry as one site sees it   (JWT + site token)
 *   POST x/api/v1/plugins/<id>/enable           enable for that site               (JWT + site token)
 *   POST x/api/v1/plugins/<id>/disable
 *   GET, POST .../plugins/<id>/settings         a plugin's settings form and values; secrets are write-only
 *   GET  .../plugins/<id>/assets/<path>         one of its front-end files (frontend/dist), no credentials
 *   GET  .../plugins/openapi.json|yaml          what the plugins that are on add to the API, for that scope
 *   GET  .../plugins/<id>/openapi.json|yaml     the same for one plugin
 *   POST x/api/v1/plugins/insights.check        results plugins add to core's screens (JWT + site token)
 * assets, enable, disable and settings are reserved sub-paths: a plugin operation cannot take them.
 * and GET <basePath>.well-known/<name> for a public system GET a plugin marks with x-hax-well-known (spec/05). A
 * request for a file that does not exist already reaches index.php (the .htaccess catch-all, nginx try_files), which
 * hands reserved names here; a real file of that name still wins, as in haxcms-nodejs.
 */
require_once __DIR__ . '/HAXCMSPluginSystem.php';

class HAXCMSPluginRoutes
{
    /**
     * The routes core answers itself under .../plugins, the same at system scope (system/api/v1/plugins) and site
     * scope (x/api/v1/plugins): [method, path, credentials]. Both OpenAPI specs document exactly these, and
     * haxcms-nodejs carries the same list (PLATFORM_ROUTES in src/lib/plugins/pluginRoutes.js).
     */
    public const PLATFORM_ROUTES = [
        ['get', '', true],
        ['get', '/contributions', true],
        ['get', '/openapi.json', true],
        ['get', '/openapi.yaml', true],
        ['post', '/{plugin}/enable', true],
        ['post', '/{plugin}/disable', true],
        ['get', '/{plugin}/settings', true],
        ['post', '/{plugin}/settings', true],
        ['get', '/{plugin}/openapi.json', true],
        ['get', '/{plugin}/openapi.yaml', true],
        ['get', '/{plugin}/assets/{assetPath}', false],
        // the plugin element registry (spec/07 8.3): wc-autoload merges it after the built-in wc-registry.json
        ['get', '/elements.json', false],
        // the WebMCP tools for anyone (spec/07 7.3): the page shell names it when it lists something
        ['get', '/webmcp.json', false],
    ];

    /** The routes core answers itself under x/api/v1/plugins only, in the same shape. */
    public const SITE_PLATFORM_ROUTES = [
        // a file of a package the plugin unpacked in the site (spec/07 8.4), in an origin of its own
        ['get', '/{plugin}/unpacked/{filePath}', false],
        // a page's content as the plugins leave it for visitors (spec/07 8.3): the page shell names it when one changes content
        ['get', '/content.html', false],
        // what the plugins' blocks track (spec/07 8.3), for learner progress: the page shell names it when it lists something
        ['get', '/xapi.json', false],
        // core's side of the insights.check contract (HAXCMSInsightsCheck), at the contract's own name: a dot is never
        // in a plugin id
        ['post', '/insights.check', true],
    ];

    /** The routes core answers itself under system/api/v1/plugins only, in the same shape. */
    public const SYSTEM_PLATFORM_ROUTES = [
        ['get', '/{plugin}/page/{tag}', false],
    ];

    /**
     * Whether an API route suffix is the plugins registry (v1/plugins) or under it (v1/plugins/<id>/...), at either
     * scope. Both routers ask this before handing a request over, so neither can miss the registry itself.
     */
    public static function isPluginPath($suffix)
    {
        return is_string($suffix) && ($suffix === 'v1/plugins' || strpos($suffix, 'v1/plugins/') === 0);
    }

    /** @return bool true when the request was a plugin route and has been answered */
    public static function dispatchSite($context, $site)
    {
        $suffix = (string) $context->routeSuffix;
        if (!HAXCMSPluginSystem::enabled() || !self::isPluginPath($suffix)) {
            return false;
        }
        if ($suffix === 'v1/plugins') {
            self::registry($site, $context);
            return true;
        }
        $rest = substr($suffix, strlen('v1/plugins/'));
        if ($rest === 'contributions' && $context->method === 'GET') {
            self::contributions('site', $site, $context);
            return true;
        }
        if ($rest === 'insights.check' && $context->method === 'POST') {
            self::insightsCheck($site, $context);
            return true;
        }
        if (self::pageContent($rest, $site, $context) || self::elements($rest, $site, $context) || self::packageFile($rest, $site, $context)) {
            return true;
        }
        if (self::contract('site', $rest, $site, $context) || self::toggle('site', $rest, $site, $context) || self::settings('site', $rest, $site, $context) || self::asset($rest, $site)) {
            return true;
        }
        self::operation('site', $rest, $site, $context);
        return true;
    }

    /** @return bool */
    public static function dispatchSystem($context)
    {
        $suffix = (string) $context->routeSuffix;
        if (!HAXCMSPluginSystem::enabled() || !self::isPluginPath($suffix)) {
            return false;
        }
        // system-scope work runs on the system engine, never on some site's (spec/13 section 8b)
        if ($suffix === 'v1/plugins') {
            self::registry(null, $context);
            return true;
        }
        $rest = substr($suffix, strlen('v1/plugins/'));
        if ($rest === 'contributions' && $context->method === 'GET') {
            self::contributions('dashboard', null, $context);
            return true;
        }
        if (self::elements($rest, null, $context)) {
            return true;
        }
        if (self::page($rest, $context)) {
            return true;
        }
        if (self::contract('system', $rest, null, $context) || self::toggle('system', $rest, null, $context) || self::settings('system', $rest, null, $context) || self::asset($rest, null)) {
            return true;
        }
        self::operation('system', $rest, null, $context);
        return true;
    }

    // ---- the plugin registry and enablement (spec/03) ----
    /** Both credentials for the system, the site token for one site. */
    private static function allowed($scope, array $auth, $site)
    {
        return $scope === 'site' ? ($site && $auth['jwt'] && $auth['siteToken']) : ($auth['jwt'] && $auth['userToken']);
    }

    /**
     * Security (SEC-ROUTE): what is on for the whole system, and a system plugin's settings, change only for the
     * superUser, the rule SystemApiSecurity keeps for the other system-admin routes (themes, blocks, API keys). A
     * site's own plugins change for whoever holds that site's token. Reads keep allowed().
     */
    private static function allowedToChange($scope, array $auth, $site)
    {
        if (!self::allowed($scope, $auth, $site)) {
            return false;
        }
        return $scope === 'site' || !empty($auth['admin']);
    }

    /**
     * ?lang=fr on the registry, contributions, settings, enable and disable: what plugins say about themselves in that
     * language, where they have it (HAXCMSPluginLocales); anything else answers English.
     */
    private static function lang()
    {
        return isset($_GET['lang']) && is_string($_GET['lang']) ? $_GET['lang'] : '';
    }

    private static function registry($site, $context)
    {
        $auth = self::resolveAuth($context, $site);
        if ($context->method !== 'GET' || !self::allowed($site ? 'site' : 'system', $auth, $site)) {
            self::send(401, ['status' => 401, 'data' => ['message' => 'access denied']]);
            return;
        }
        // a media source key still saved in core goes to its plugin first, so the list says what is really on
        include_once dirname(__DIR__) . '/HAXCMSMediaSourcePlugins.php';
        HAXCMSMediaSourcePlugins::moveSavedKeys($GLOBALS['HAXCMS'] ?? null);
        self::send(200, ['status' => 200, 'data' => HAXCMSPluginSystem::registry($site, ['user' => HAXCMSPluginSystem::userRecord($auth['userName']), 'lang' => self::lang()])]);
    }

    /**
     * GET .../plugins/openapi.json|yaml and .../plugins/<id>/openapi.json|yaml (spec/13 section 5): what the plugins
     * that are on add to the API at this scope, or what one of them adds. @return bool true when answered
     */
    private static function contract($scope, $rest, $site, $context)
    {
        if (!preg_match('#^(?:([^/]+)/)?openapi\.(json|yaml)$#', (string) $rest, $m) || $context->method !== 'GET') {
            return false;
        }
        $auth = self::resolveAuth($context, $site);
        if (!self::allowed($scope, $auth, $site)) {
            self::send(401, ['status' => 401, 'data' => ['message' => 'access denied']]);
            return true;
        }
        try {
            $opts = ['user' => HAXCMSPluginSystem::userRecord($auth['userName'])];
            $h = $scope === 'site' ? HAXCMSPluginSystem::host($site, $opts) : HAXCMSPluginSystem::systemHost($opts);
            $doc = $h
                ? $h->unifiedContract($m[1] !== '' ? ['scope' => $scope, 'plugin' => $m[1]] : ['scope' => $scope])
                : ['openapi' => '3.1.0', 'info' => ['title' => 'HAXcms plugins'], 'paths' => []];
        } catch (\Throwable $e) {
            error_log('HAXcms plugins: contract failed: ' . $e->getMessage());
            self::send(500, ['status' => 500, 'data' => ['message' => 'server error']]);
            return true;
        }
        // one plugin's document exists only while that plugin is on and has operations in this scope
        if ($m[1] !== '' && !$doc['paths']) {
            self::send(404, ['status' => 404, 'data' => ['message' => 'not found']]);
            return true;
        }
        $doc = self::contractForOutput($doc);
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: ' . ($m[2] === 'yaml' ? 'application/yaml; charset=utf-8' : 'application/json'));
        }
        echo $m[2] === 'yaml'
            ? \Symfony\Component\Yaml\Yaml::dump($doc, 12, 2, \Symfony\Component\Yaml\Yaml::DUMP_OBJECT_AS_MAP | \Symfony\Component\Yaml\Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE)
            : json_encode($doc, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return true;
    }

    /**
     * The contract as it is written out: YAML read into PHP arrays loses the difference between {} and [], so the
     * maps that may be empty (paths, an empty security requirement, responses) are objects again.
     */
    public static function contractForOutput(array $doc)
    {
        foreach ($doc['paths'] as $path => $verbs) {
            foreach ($verbs as $verb => $op) {
                if (isset($op['security']) && is_array($op['security'])) {
                    $doc['paths'][$path][$verb]['security'] = array_values(array_map(function ($req) {
                        return (object) (is_array($req) ? $req : []);
                    }, $op['security']));
                }
                if (isset($op['responses']) && is_array($op['responses'])) {
                    $doc['paths'][$path][$verb]['responses'] = (object) $op['responses'];
                }
            }
        }
        $doc['paths'] = (object) $doc['paths'];
        return $doc;
    }

    /**
     * POST x/api/v1/plugins/insights.check: results plugins add to core's screens (HAXCMSInsightsCheck). Not a site
     * write: a check waits for another service, and it must not hold the site's write lock meanwhile (a plugin's own
     * stores lock themselves).
     */
    private static function insightsCheck($site, $context)
    {
        $auth = self::resolveAuth($context, $site);
        if (!self::allowed('site', $auth, $site)) {
            self::send(401, ['status' => 401, 'data' => ['message' => 'access denied']]);
            return;
        }
        try {
            include_once __DIR__ . '/HAXCMSInsightsCheck.php';
            $opts = ['user' => HAXCMSPluginSystem::userRecord($auth['userName'])];
            $h = HAXCMSPluginSystem::host($site, $opts);
            $haxcms = $GLOBALS['HAXCMS'] ?? null;
            $r = HAXCMSInsightsCheck::run($h, $h ? HAXCMSPluginSystem::registry($site, $opts) : [], self::requestBody($context), [
                'rateKey' => $auth['userName'] . '::' . ($site->manifest->metadata->site->name ?? ''),
                'cache' => $haxcms && method_exists($haxcms, 'getCacheStore') ? $haxcms->getCacheStore() : null,
            ]);
            if ($h) {
                // what a plugin logged goes to the log sinks
                HAXCMSPluginSystem::settle($h);
            }
            $headers = ['Cache-Control' => 'no-store'];
            if (isset($r['data']['retryAfterSeconds'])) {
                $headers['Retry-After'] = (string) $r['data']['retryAfterSeconds'];
            }
            self::send($r['status'], ['status' => $r['status'], 'data' => $r['data']], $headers);
        } catch (\Throwable $e) {
            error_log('HAXcms plugins: insights.check failed: ' . $e->getMessage());
            self::send(500, ['status' => 500, 'data' => ['message' => 'server error']]);
        }
    }

    /** GET or POST .../plugins/<id>/settings (spec/13 section 7). @return bool true when answered */
    private static function settings($scope, $rest, $site, $context)
    {
        if (!preg_match('#^([^/]+)/settings$#', (string) $rest, $m) || !in_array($context->method, ['GET', 'POST'], true)) {
            return false;
        }
        $auth = self::resolveAuth($context, $site);
        if (!self::allowed($scope, $auth, $site)) {
            self::send(401, ['status' => 401, 'data' => ['message' => 'access denied']]);
            return true;
        }
        $opts = ['user' => HAXCMSPluginSystem::userRecord($auth['userName']), 'lang' => self::lang()];
        try {
            if ($context->method === 'POST') {
                if (!self::allowedToChange($scope, $auth, $site)) {
                    self::send(403, ['status' => 403, 'data' => ['message' => 'Admin access required']]);
                    return true;
                }
                $body = self::requestBody($context);
                $r = HAXCMSPluginSystem::saveSettings($site, $m[1], is_array($body) && array_key_exists('values', $body) ? $body['values'] : $body, $opts);
            } else {
                $r = HAXCMSPluginSystem::settings($site, $m[1], $opts);
            }
        } catch (\Throwable $e) {
            error_log('HAXcms plugins: settings failed: ' . $e->getMessage());
            self::send(500, ['status' => 500, 'data' => ['message' => 'server error']]);
            return true;
        }
        if ($r['status'] !== 200) {
            self::send($r['status'], ['status' => $r['status'], 'data' => ['message' => $r['body']['error'] ?? 'refused']]);
            return true;
        }
        if ($context->method === 'POST') {
            self::commitSiteConfig($site, 'Plugin settings saved', $m[1]);
        }
        self::send(200, ['status' => 200, 'data' => $r['body']]);
        return true;
    }

    /**
     * A change to a site's plugins writes under its _config folder. It is committed here, with the change that made
     * it, so the site's history says when a plugin was turned on and the files are not left to ride along in the next
     * unrelated commit (haxtheweb/issues#3593 T7). A system-wide change has no site; a commit that fails never fails
     * the change. Same as haxcms-nodejs pluginRoutes.js commitSiteConfig.
     */
    private static function commitSiteConfig($site, $what, $plugin)
    {
        if (!is_object($site) || !method_exists($site, 'gitCommit')) {
            return;
        }
        // a plugin id is lowercase letters, digits and dashes; anything else is left out of the message
        $id = preg_match('/^[a-z0-9][a-z0-9-]*$/', (string) $plugin) ? (string) $plugin : '';
        try {
            $site->gitCommit($id !== '' ? $what . ': ' . $id : $what);
        } catch (\Throwable $e) {
            // the change is saved; its commit is best effort
            error_log('HAXcms plugins: commit failed: ' . $e->getMessage());
        }
    }

    /**
     * GET .../plugins/elements.json (spec/07 8.3): tag => path, relative to this address, for the elements of every
     * installed plugin that is not refused, so placed blocks render for visitors. Public, like assets; {} when there
     * are none. A plain map, not an API envelope: wc-autoload merges it as a registry.
     * GET .../plugins/webmcp.json (spec/07 7.3): the tier 0 WebMCP tools, { tools }, public too.
     * GET x/api/v1/plugins/xapi.json (spec/07 8.3): tag => what the block tracks, for the plugins that are on; public,
     * since learner progress is kept in each visitor's browser. A site's only.
     * @return bool true when answered
     */
    private static function elements($rest, $site, $context)
    {
        $lists = $site ? ['elements.json', 'webmcp.json', 'xapi.json'] : ['elements.json', 'webmcp.json'];
        if (!in_array($rest, $lists, true) || $context->method !== 'GET') {
            return false;
        }
        include_once __DIR__ . '/HAXCMSPluginFrontEnd.php';
        $fe = HAXCMSPluginFrontEnd::frontEndFor($GLOBALS['HAXCMS'] ?? null, $site);
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: application/json');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-cache');
        }
        if ($rest === 'webmcp.json') {
            $answer = ['tools' => HAXCMSPluginFrontEnd::publicTools($fe, $site)];
        } else {
            $answer = (object) ($fe[$rest === 'xapi.json' ? 'xapi' : 'registry'] ?? []);
        }
        echo json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return true;
    }

    /**
     * GET .../plugins/content.html?page=<id> (spec/07 8.3): one page's content after the plugins' content stages, for
     * the front end to draw on a page change (haxtheweb/issues#3518). Public, and only what a visitor may read: an
     * unpublished or unknown page is 404. The same markup the page's own file holds, never a document of its own.
     * @return bool true when answered
     */
    private static function pageContent($rest, $site, $context)
    {
        if ($rest !== 'content.html' || $context->method !== 'GET' || !$site) {
            return false;
        }
        include_once __DIR__ . '/../siteRoutes/SiteRouteUtils.php';
        $id = isset($_GET['page']) && is_string($_GET['page']) ? $_GET['page'] : '';
        $item = $id !== '' ? $site->loadNode($id) : false;
        if (!$item || !SiteRouteUtils::isItemPublished($item)) {
            self::send(404, ['status' => 404, 'data' => ['message' => 'not found']]);
            return true;
        }
        include_once __DIR__ . '/HAXCMSPluginRender.php';
        $html = HAXCMSPluginRender::renderContent($site, $item, (string) $site->getPageContent($item), 'dynamic');
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: text/html; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('X-Robots-Tag: noindex');
            header('Cache-Control: no-cache');
        }
        echo $html;
        return true;
    }

    /**
     * GET .../plugins/<id>/assets/<path> (spec/07, assets): frontend/dist of a plugin that is on, nothing else, with no
     * credentials. @return bool true when the request was for an asset and was answered
     */
    private static function asset($rest, $site)
    {
        if (!preg_match('#^([^/]+)/assets/(.+)$#', (string) $rest, $m)) {
            return false;
        }
        $h = $site ? HAXCMSPluginSystem::host($site, ['user' => null]) : HAXCMSPluginSystem::systemHost(['user' => null]);
        $found = $h ? $h->asset($m[1], $m[2]) : ['status' => 404];
        if ($found['status'] !== 200) {
            self::send(404, ['status' => 404, 'data' => ['message' => 'not found']]);
            return true;
        }
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: ' . $found['type']);
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: public, max-age=300');
        }
        readfile($found['file']);
        return true;
    }

    /**
     * GET x/api/v1/plugins/<id>/unpacked/<path> (spec/07 8.4): a file of a package the plugin unpacked in the site,
     * such as a SCORM course. files/ itself never shows a page; here one runs, and only in an origin of its own
     * (HAXCMSPluginFiles). The address has no files/ in it: every address with one is sent as a download (.htaccess).
     * @return bool true when answered
     */
    private static function packageFile($rest, $site, $context)
    {
        if (!preg_match('#^([^/]+)/unpacked/(.+)$#D', (string) $rest, $m) || !in_array($context->method, ['GET', 'HEAD'], true)) {
            return false;
        }
        include_once __DIR__ . '/HAXCMSPluginFiles.php';
        $h = HAXCMSPluginSystem::host($site, ['user' => null]);
        $found = $h ? HAXCMSPluginFiles::packageFile(HAXCMSPluginSystem::siteDirectory($site), $h->get($m[1]), $m[2]) : null;
        if (!$found) {
            self::send(404, ['status' => 404, 'data' => ['message' => 'not found']]);
            return true;
        }
        $size = (int) filesize($found['file']);
        $etag = '"' . dechex($size) . '-' . dechex((int) filemtime($found['file'])) . '"';
        $range = HAXCMSPluginFiles::byteRange($_SERVER['HTTP_RANGE'] ?? null, $size);
        $unchanged = $range === null && ($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag;
        [$first, $last] = $range ?: [0, $size - 1];
        if (!headers_sent()) {
            // PHP adds its own charset to text types; a package's pages name theirs
            ini_set('default_charset', '');
            http_response_code($unchanged ? 304 : ($range === false ? 416 : ($range ? 206 : 200)));
            foreach (HAXCMSPluginFiles::packageHeaders($found['type']) as $k => $v) {
                header("$k: $v");
            }
            header("ETag: $etag");
            if ($range === false) {
                header("Content-Range: bytes */$size");
            } elseif ($range) {
                header("Content-Range: bytes $first-$last/$size");
            }
            if (!$unchanged && $range !== false) {
                header('Content-Length: ' . ($last - $first + 1));
            }
        }
        if ($unchanged || $range === false || $context->method === 'HEAD') {
            return true;
        }
        $in = fopen($found['file'], 'rb');
        if ($in) {
            fseek($in, $first);
            $left = $last - $first + 1;
            while ($left > 0 && !feof($in) && !connection_aborted()) {
                $part = fread($in, min(65536, $left));
                if ($part === false || $part === '') {
                    break;
                }
                echo $part;
                $left -= strlen($part);
            }
            fclose($in);
        }
        return true;
    }

    // Security (SEC-HEADERS): a page where someone approves something is never framed, runs only this server's own
    // scripts and talks only to this server.
    const PAGE_CSP = "default-src 'none'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'";

    /**
     * GET system/api/v1/plugins/<id>/page/<tag>: one of a plugin's admin elements on a page of its own, for something
     * the dashboard has no place for (the oauth plugin's approval page). Core writes all of it; the plugin only names
     * the element. Mirrors haxcms-nodejs pluginRoutes.js pluginPage. @return bool true when answered
     */
    private static function page($rest, $context)
    {
        if (!preg_match('#^([^/]+)/page/([^/]+)$#', (string) $rest, $m) || $context->method !== 'GET') {
            return false;
        }
        $h = HAXCMSPluginSystem::systemHost(['user' => null]);
        $p = $h ? $h->get($m[1]) : null;
        $file = null;
        foreach ($p && $p->status === 'active' ? $h->elements($p) : [] as $e) {
            if (($e['role'] ?? '') === 'admin' && ($e['tag'] ?? '') === $m[2] && preg_match('#^frontend/dist/([A-Za-z0-9._/-]+)$#', (string) ($e['path'] ?? ''), $at)) {
                $file = $at[1];
            }
        }
        if ($file === null) {
            self::send(404, ['status' => 404, 'data' => ['message' => 'not found']]);
            return true;
        }
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: text/html; charset=utf-8');
            header('Content-Security-Policy: ' . self::PAGE_CSP);
            header('X-Frame-Options: DENY');
            header('Referrer-Policy: no-referrer');
            header('Cache-Control: no-store');
        }
        echo self::pluginPage($m[2], $p->manifest['title'] ?? $p->id, ($GLOBALS['HAXCMS']->basePath ?? '/') . "system/api/v1/plugins/{$p->id}/assets/$file");
        return true;
    }

    public static function pluginPage($tag, $title, $src)
    {
        $esc = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); };
        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{$esc($title)}</title>
<script type="module" src="{$esc($src)}"></script>
</head>
<body>
<main><{$tag}></{$tag}></main>
</body>
</html>

HTML;
    }

    /** POST .../plugins/<id>/enable|disable. @return bool true when the request was one of these and was answered */
    /**
     * The fresh sign-in check a plugin operation or enable asks for (spec/05, haxtheweb/issues#3505).
     * @param string|null $scope the scope it needs, when it needs one
     * @return array scope: the one the caller proved, to hand to the engine; refused: the 403 body when a check is
     *   needed and the request carries no good nonce for it
     */
    public static function presentedReauth($scope)
    {
        if (!is_string($scope) || $scope === '') {
            return ['scope' => null, 'refused' => null];
        }
        include_once dirname(__FILE__) . '/../HAXCMSReauthentication.php';
        return \HAXCMSReauthentication::check($GLOBALS['HAXCMS'], $scope)
            ? ['scope' => $scope, 'refused' => null]
            : ['scope' => null, 'refused' => \HAXCMSReauthentication::requiredResponse($scope)];
    }

    private static function toggle($scope, $rest, $site, $context)
    {
        if (!preg_match('#^([^/]+)/(enable|disable)$#', (string) $rest, $m) || $context->method !== 'POST') {
            return false;
        }
        $auth = self::resolveAuth($context, $site);
        if (!self::allowed($scope, $auth, $site)) {
            self::send(401, ['status' => 401, 'data' => ['message' => 'access denied']]);
            return true;
        }
        if (!self::allowedToChange($scope, $auth, $site)) {
            self::send(403, ['status' => 403, 'data' => ['message' => 'Admin access required']]);
            return true;
        }
        $opts = ['user' => HAXCMSPluginSystem::userRecord($auth['userName']), 'lang' => self::lang()];
        if ($m[2] === 'enable') {
            // Security (SEC-REAUTH): a plugin may ask for a fresh sign-in check before it is turned on (spec/03).
            // Turning one off never asks.
            try {
                $reauth = self::presentedReauth(HAXCMSPluginSystem::enableReauthScope($site, $m[1], $opts));
            } catch (\Throwable $e) {
                error_log('HAXcms plugins: enable failed: ' . $e->getMessage());
                self::send(500, ['status' => 500, 'data' => ['message' => 'server error']]);
                return true;
            }
            if ($reauth['refused'] !== null) {
                self::send(403, $reauth['refused']);
                return true;
            }
            $opts['reauth'] = $reauth['scope'];
            // an enable may carry the plugin's enable choices, and a system enable everySite (spec/03)
            $body = self::requestBody($context);
            $opts['options'] = is_array($body['options'] ?? null) ? $body['options'] : null;
            $opts['everySite'] = $scope === 'system' && ($body['everySite'] ?? null) === true;
        }
        try {
            $r = $m[2] === 'enable' ? HAXCMSPluginSystem::enable($site, $m[1], $opts) : HAXCMSPluginSystem::disable($site, $m[1], $opts);
        } catch (\Throwable $e) {
            error_log('HAXcms plugins: ' . $m[2] . ' failed: ' . $e->getMessage());
            self::send(500, ['status' => 500, 'data' => ['message' => 'server error']]);
            return true;
        }
        if ($r['status'] !== 200) {
            $body = is_array($r['body'] ?? null) ? $r['body'] : [];
            $data = ['message' => $body['error'] ?? 'refused'];
            foreach (['dependencies', 'dependents', 'status', 'previous', 'code', 'scope'] as $k) {
                if (array_key_exists($k, $body)) {
                    $data[$k] = $body[$k];
                }
            }
            self::send($r['status'], ['status' => $r['status'], 'data' => $data]);
            return true;
        }
        self::commitSiteConfig($site, $m[2] === 'enable' ? 'Plugin turned on' : 'Plugin turned off', $m[1]);
        self::send(200, ['status' => 200, 'data' => $r['body']]);
        return true;
    }

    /** Reserved names a plugin may serve at /.well-known/ (spec/05); anything else is never a plugin's. */
    const WELL_KNOWN = ['oauth-authorization-server', 'oauth-protected-resource', 'openid-configuration'];

    /**
     * GET <basePath>.well-known/<name>: the first active plugin on the system engine whose public GET declares
     * x-hax-well-known: <name> answers it, with no credentials. Same rule as haxcms-nodejs pluginRoutes.js. $opts go to
     * systemHost (root, for tests).
     * @return bool true when a plugin answered
     */
    public static function dispatchWellKnown($requestPath, $basePath, $method, array $opts = [])
    {
        if (!HAXCMSPluginSystem::enabled() || strtoupper((string) $method) !== 'GET') {
            return false;
        }
        $prefix = rtrim((string) $basePath, '/') . '/.well-known/';
        if (strpos((string) $requestPath, $prefix) !== 0) {
            return false;
        }
        $name = substr((string) $requestPath, strlen($prefix));
        if (!in_array($name, self::WELL_KNOWN, true)) {
            return false;
        }
        try {
            $h = HAXCMSPluginSystem::systemHost(['user' => null] + $opts);
            if (!$h) {
                return false;
            }
            foreach ($h->plugins as $p) {
                if ($p->status !== 'active' || !is_file("{$p->dir}/config/openapi.yaml")) {
                    continue;
                }
                $api = HAXCMSPluginEngine::readAny("{$p->dir}/config/openapi.yaml");
                foreach ((is_array($api) ? ($api['paths'] ?? []) : []) as $verbs) {
                    $op = is_array($verbs) ? ($verbs['get'] ?? null) : null;
                    if (is_array($op) && ($op['x-hax-well-known'] ?? null) === $name && isset($op['operationId'])) {
                        $r = $h->call($op['operationId'], ['params' => [], 'query' => self::requestQuery(), 'body' => [], 'headers' => self::requestHeaders()], 'none', self::clientAddress());
                        self::send($r['status'] ?? 200, array_key_exists('body', $r) ? $r['body'] : null);
                        return true;
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('HAXcms plugin well-known: ' . $e->getMessage());
            self::send(500, ['status' => 500, 'data' => ['message' => 'server error']]);
            return true;
        }
        return false;
    }

    /**
     * The credentials on this request: ['userName', 'jwt', 'userToken', 'siteToken'] (booleans are "present and
     * valid"). The CLI has every credential, as in haxcms-nodejs.
     */
    public static function resolveAuth($context, $site)
    {
        $haxcms = $GLOBALS['HAXCMS'] ?? null;
        $cli = $haxcms && method_exists($haxcms, 'isCLI') && $haxcms->isCLI();
        $userName = '';
        $rawUserName = '';
        if ($cli) {
            $userName = 'admin';
        } elseif ($haxcms && !is_null(SiteRouteUtils::getBearerTokenFromRequest())) {
            $userName = (string) $haxcms->getBearerTokenUserName();
            $rawUserName = method_exists($haxcms, 'getBearerTokenRawUserName') ? (string) $haxcms->getBearerTokenRawUserName() : $userName;
        }
        // Security (SEC-ROUTE, SEC-SESSION): on HAXiam every tenant shares one signing key, so a credential is an
        // identity only in the tenant the request is rooted in, compared exactly as written: the rule the site router
        // (SiteApiSecurity) and the system router (validateIAMRouteAuthorization) keep. Anywhere else the caller is
        // anonymous here, public operations included.
        if (!$cli && $userName !== '' && !self::credentialMatchesTenant($haxcms, $rawUserName, $site)) {
            $userName = '';
            $rawUserName = '';
        }
        $userToken = (string) $context->getHeader('X-HAXCMS-User-Token');
        $siteToken = (string) $context->getHeader('X-HAXCMS-Site-Token');
        $siteName = $site && isset($site->manifest->metadata->site->name) ? (string) $site->manifest->metadata->site->name : '';
        return [
            'userName' => $userName,
            // the superUser, by the name exactly as written in the credential (never its machine name)
            'admin' => $cli || ($rawUserName !== '' && $haxcms && isset($haxcms->superUser->name) && is_string($haxcms->superUser->name) && $rawUserName === $haxcms->superUser->name),
            'jwt' => $cli || $userName !== '',
            'userToken' => $cli || ($userToken !== '' && $userName !== '' && $haxcms->validateRequestToken($userToken, $userName)),
            'siteToken' => $cli || ($siteToken !== '' && $userName !== '' && $siteName !== '' && $haxcms->validateSiteToken($siteName, $siteToken)),
        ];
    }

    /**
     * Security (SEC-ROUTE): true unless this is a HAXiam deployment and the credential belongs to someone other than
     * the tenant the request is rooted in. A site request takes the site router's rule, a system request the system
     * router's.
     */
    private static function credentialMatchesTenant($haxcms, $rawUserName, $site)
    {
        if (!$haxcms || !(isset($haxcms->config->iam) && $haxcms->config->iam)) {
            return true;
        }
        if ($site) {
            return method_exists($haxcms, 'siteRequestUserMatchesTenant') && $haxcms->siteRequestUserMatchesTenant($rawUserName);
        }
        if (!method_exists($haxcms, 'validateIAMRouteAuthorization')) {
            return false;
        }
        $authorization = $haxcms->validateIAMRouteAuthorization(true);
        return !(is_array($authorization) && isset($authorization['allowed']) && !$authorization['allowed']);
    }

    /**
     * Security (SEC-ROUTE): what an operation's declared security asks of this request, decided here before the
     * engine is called. Returns null when the call may go ahead as it is, 'none' when it goes ahead as an anonymous
     * call, or the 401 body that refuses it.
     *  - x-hax-public: nothing is asked;
     *  - a requirement is met when every scheme in it is: bearerAuth by the access token, siteTokenHeader by this
     *    site's token (a user token never stands in for it), userTokenHeader by the user token or, on a site route,
     *    by that site's token; a scheme this backend does not know is never met;
     *  - an empty requirement next to a real one ({} with { bearerAuth }) makes the operation optional: a caller who
     *    meets none of the real ones is anonymous;
     *  - no security at all, or {} alone, fails closed: the full credentials of the scope are required.
     * @return null|string|array
     */
    public static function operationAccess(array $op, array $auth, $scope)
    {
        if (!empty($op['public'])) {
            return null;
        }
        $scopeAll = $scope === 'site' ? ['bearerAuth' => [], 'siteTokenHeader' => []] : ['bearerAuth' => [], 'userTokenHeader' => []];
        $real = [];
        $optional = false;
        foreach (is_array($op['security'] ?? null) ? $op['security'] : [] as $req) {
            if (is_array($req) && count($req) === 0) {
                $optional = true;
            } elseif (is_array($req)) {
                $real[] = $req;
            }
        }
        if (!$real) {
            $real = [$scopeAll];
            $optional = false;
        }
        $has = [
            'bearerAuth' => !empty($auth['jwt']),
            'siteTokenHeader' => !empty($auth['jwt']) && !empty($auth['siteToken']),
            'userTokenHeader' => !empty($auth['jwt']) && (!empty($auth['userToken']) || ($scope === 'site' && !empty($auth['siteToken']))),
        ];
        $needsSite = false;
        foreach ($real as $req) {
            $met = true;
            foreach (array_keys($req) as $scheme) {
                $met = $met && !empty($has[$scheme]);
                $needsSite = $needsSite || $scheme === 'siteTokenHeader';
            }
            if ($met) {
                return null;
            }
        }
        if ($optional) {
            return 'none';
        }
        if (empty($auth['jwt'])) {
            return ['error' => 'unauthorized'];
        }
        return ['error' => $needsSite ? 'X-HAXCMS-Site-Token header is required for this endpoint' : HAXCMSPluginEngine::USER_TOKEN_REQUIRED];
    }

    /**
     * Security (SEC-RATELIMIT): who an anonymous call is counted against: the client address as the rest of HAXcms
     * resolves it (trusted proxies only), so callers behind one proxy are not one caller.
     */
    private static function clientAddress()
    {
        $haxcms = $GLOBALS['HAXCMS'] ?? null;
        if ($haxcms && method_exists($haxcms, 'resolveClientIP')) {
            try {
                $ip = (string) $haxcms->resolveClientIP();
                if ($ip !== '') {
                    return $ip;
                }
            } catch (\Throwable $e) {
                // fall through to the connection's own address
            }
        }
        return (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    public static function credentialsOf(array $auth)
    {
        return $auth['jwt'] && ($auth['userToken'] || $auth['siteToken']) ? 'both' : ($auth['jwt'] ? 'jwt' : 'none');
    }

    /** Finds the operation whose path template matches; scope must match too. */
    public static function matchOperation($p, $method, $rest, $scope)
    {
        foreach ($p->ops as $operationId => $op) {
            if ($op['verb'] !== strtolower($method) || $op['scope'] !== $scope) {
                continue;
            }
            $names = [];
            $re = preg_replace_callback('/\\\\\{([^}]+)\\\\\}/', function ($m) use (&$names) {
                $names[] = $m[1];
                return '([^/]+)';
            }, preg_quote($op['path'], '#'));
            if (preg_match('#^' . $re . '$#', $rest, $mm)) {
                $params = [];
                foreach ($names as $i => $n) {
                    $params[$n] = rawurldecode($mm[$i + 1]);
                }
                return ['operationId' => $operationId, 'params' => $params];
            }
        }
        return null;
    }

    private static function requestBody($context)
    {
        $raw = (string) file_get_contents('php://input');
        $type = strtolower((string) ($_SERVER['CONTENT_TYPE'] ?? $context->getHeader('Content-Type') ?? ''));
        // plugin operations may declare form-encoded bodies (OAuth token and revocation endpoints, RFC 6749)
        if (strpos($type, 'application/x-www-form-urlencoded') !== false) {
            parse_str($raw, $form);
            return $form;
        }
        $json = json_decode($raw, true);
        return is_array($json) ? $json : [];
    }

    /**
     * The request's query values as the client sent them. Apache rewrites every API request to
     * api.php?op=<path> (system/.htaccess, QSA), so $_GET carries that path as "op" unless the client sent an "op"
     * of its own (which then wins). That routing value is never handed to a plugin: an operation with an "op"
     * parameter (the log plugin's trace filter) would otherwise filter by the route path. haxcms-nodejs has no such
     * value (req.query is the client's).
     */
    public static function requestQuery(?array $get = null, $requestUri = null)
    {
        $query = $get ?? $_GET;
        if (!isset($query['op']) || !is_string($query['op'])) {
            return $query;
        }
        $path = (string) parse_url((string) ($requestUri ?? ($_SERVER['REQUEST_URI'] ?? '')), PHP_URL_PATH);
        $routed = ltrim($query['op'], '/');
        if ($routed !== '' && substr(rtrim($path, '/'), -strlen(rtrim($routed, '/'))) === rtrim($routed, '/')) {
            unset($query['op']);
        }
        return $query;
    }

    /**
     * Security (SEC-SESSION): the request's headers as a plugin gets them. The Cookie header carries the HttpOnly
     * refresh token, which is core's alone, so it is never handed over; Authorization is (spec/12: a plugin that
     * issues its own tokens reads them there).
     */
    public static function requestHeaders()
    {
        $out = self::rawRequestHeaders();
        unset($out['cookie']);
        // a token a plugin issued, as the caller sent it (HAXCMSPluginCredential)
        if (class_exists('HAXCMSPluginCredential', false) && HAXCMSPluginCredential::$presented !== null) {
            $out['authorization'] = 'Bearer ' . HAXCMSPluginCredential::$presented;
        }
        return $out;
    }

    private static function rawRequestHeaders()
    {
        $out = [];
        foreach (function_exists('getallheaders') ? (getallheaders() ?: []) : [] as $k => $v) {
            $out[strtolower($k)] = $v;
        }
        foreach ($_SERVER as $k => $v) {
            if (strpos($k, 'HTTP_') === 0) {
                $out[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
            }
        }
        return $out;
    }

    private static function operation($scope, $rest, $site, $context)
    {
        try {
            $auth = self::resolveAuth($context, $site);
            $user = ['user' => HAXCMSPluginSystem::userRecord($auth['userName'])];
            $h = $scope === 'system' ? HAXCMSPluginSystem::systemHost($user) : HAXCMSPluginSystem::host($site, $user);
            $slash = strpos($rest, '/');
            $id = $slash === false ? $rest : substr($rest, 0, $slash);
            $path = '/' . ltrim($slash === false ? '' : substr($rest, $slash + 1), '/');
            $p = $h ? $h->get($id) : null;
            $match = $p && $p->status === 'active' ? self::matchOperation($p, $context->method, $path, $scope) : null;
            if (!$match) {
                self::send(404, ['status' => 404, 'data' => ['message' => 'not found']]);
                return;
            }
            $credentials = self::credentialsOf($auth);
            $access = self::operationAccess($p->ops[$match['operationId']], $auth, $scope);
            if (is_array($access)) {
                self::send(401, $access);
                return;
            }
            if ($access === 'none') {
                $credentials = 'none';
            }
            // Security (SEC-REAUTH): an operation that names a fresh sign-in check (x-hax-reauth, spec/05) runs only
            // for a caller who presents an unused nonce for that scope, made for them. It is checked and used up
            // here, before any plugin code; the engine refuses the call again without it.
            $reauth = self::presentedReauth($p->ops[$match['operationId']]['reauth'] ?? null);
            if ($reauth['refused'] !== null) {
                self::send(403, $reauth['refused']);
                return;
            }
            $r = $h->call($match['operationId'], [
                'params' => $match['params'],
                'query' => self::requestQuery(),
                'body' => self::requestBody($context),
                'headers' => self::requestHeaders(),
            // an anonymous call is counted against the caller's address (spec/05)
            // who is visiting is only worked out for an operation that asks (x-hax-visitor, spec/05)
            ], $credentials, self::clientAddress(), $reauth['scope'], empty($p->ops[$match['operationId']]['visitor']) ? null : HAXCMSVisitor::of($GLOBALS['HAXCMS'] ?? null, $site, $context->method));
            // what the operation logged goes to the log sinks
            HAXCMSPluginSystem::settle($h);
            self::send($r['status'] ?? 200, array_key_exists('body', $r) ? $r['body'] : null, $r['headers'] ?? []);
        } catch (\Throwable $e) {
            error_log('HAXcms plugin route: ' . $e->getMessage());
            self::send(500, ['status' => 500, 'data' => ['message' => 'server error']]);
        }
    }

    // GET .../plugins/contributions (spec/07): declarative UI from enabled plugins for one surface, plus the
    // advertised core contracts by contract and result name
    private static function contributions($surface, $site, $context)
    {
        $auth = self::resolveAuth($context, $site);
        // both credentials for the dashboard, site credentials for a site's admin screens (spec/13 section 8)
        if (!self::allowed($surface === 'site' ? 'site' : 'system', $auth, $site)) {
            self::send(401, ['status' => 401, 'data' => ['message' => 'access denied']]);
            return;
        }
        $user = ['user' => HAXCMSPluginSystem::userRecord($auth['userName'])];
        $h = $surface === 'site' ? HAXCMSPluginSystem::host($site, $user) : HAXCMSPluginSystem::systemHost($user);
        if (!$h) {
            self::send(200, ['status' => 200, 'data' => ['contributions' => [], 'choices' => new stdClass(), 'contracts' => new stdClass(), 'merlin' => [], 'admin' => [], 'webmcp' => []]]);
            return;
        }
        $items = [];
        foreach ($h->plugins as $p) {
            if ($p->status !== 'active' || !is_dir("{$p->dir}/registries/dashboard")) {
                continue;
            }
            $files = array_values(array_filter(scandir("{$p->dir}/registries/dashboard") ?: [], function ($f) {
                return (bool) preg_match('/\.(ya?ml|json)$/', $f);
            }));
            sort($files, SORT_STRING);
            foreach ($files as $f) {
                try {
                    $c = HAXCMSPluginEngine::readAny("{$p->dir}/registries/dashboard/$f");
                } catch (\Throwable $e) {
                    continue;
                }
                if (is_array($c) && ($c['surface'] ?? 'dashboard') === $surface) {
                    $items[] = ['plugin' => $p->id] + $c;
                }
            }
        }
        usort($items, function ($a, $b) {
            return ($a['order'] ?? 0) <=> ($b['order'] ?? 0);
        });
        // choices (spec/07): the importers (and any other contract a person picks one implementer for) offered on admin
        // screens; ?surface=cli or mcp gives what the hax CLI or haxcms-mcp offers
        $surfaceParam = isset($_GET['surface']) && is_string($_GET['surface']) ? $_GET['surface'] : '';
        $choiceSurface = in_array($surfaceParam, ['admin', 'cli', 'mcp'], true) ? $surfaceParam : 'admin';
        // Merlin declarations and admin elements of enabled plugins, their files at absolute URLs (spec/07 8.3)
        $fe = ['merlin' => [], 'admin' => [], 'webmcp' => []];
        try {
            include_once __DIR__ . '/HAXCMSPluginFrontEnd.php';
            $name = $site && isset($site->manifest->metadata->site->name) ? (string) $site->manifest->metadata->site->name : '';
            $fe = $h->frontEnd(HAXCMSPluginFrontEnd::baseUrl($GLOBALS['HAXCMS'], $surface === 'site' ? $name : ''));
        } catch (\Throwable $e) {
            error_log('plugin front end: ' . $e->getMessage());
        }
        $data = HAXCMSPluginLocales::localizeContributions(
            ['contributions' => $items, 'choices' => $h->contractChoices($choiceSurface), 'contracts' => $h->advertisedContracts(), 'merlin' => $fe['merlin'], 'admin' => $fe['admin'], 'webmcp' => $fe['webmcp']],
            $h->plugins,
            self::lang()
        );
        $data['choices'] = (object) $data['choices'];
        $data['contracts'] = (object) $data['contracts'];
        self::send(200, ['status' => 200, 'data' => $data]);
    }

    private static function send($status, $body, array $headers = [])
    {
        if (!headers_sent()) {
            http_response_code((int) $status);
            header('Content-Type: application/json');
            foreach ($headers as $k => $v) {
                // a plugin names its own response headers; never let one carry a line break
                header(preg_replace('/[\r\n:]/', '', (string) $k) . ': ' . preg_replace('/[\r\n]/', '', (string) $v));
            }
        }
        // the same code / params next to the English message as every other API answer (haxtheweb/issues#3157)
        if (is_array($body)) {
            include_once dirname(__DIR__) . '/HAXCMSApiMessageCodes.php';
            $body = HAXCMSApiMessageCodes::annotate($body, (int) $status);
        }
        echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
