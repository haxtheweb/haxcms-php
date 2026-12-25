<?php
/**
 * A bearer token a plugin issued (the oauth plugin's), accepted as the person who approved it.
 *
 * Core's own access token is a JWT. A bearer that is anything else is offered to the plugins, once, before any route
 * checks who is calling: the system engine fires rest.before.request (haxcms-plugins spec/06) and a plugin that knows
 * the token either refuses it or names the person as subject user. The rest of core then sees an ordinary signed-in
 * request. Mirrors haxcms-nodejs src/lib/plugins/pluginCredential.js.
 *
 * Security (SEC-SESSION), invariants:
 * - a token is only ever as good as the plugin's answer for this one request: its method, its path and, for a plugin's
 *   own operation, which one; a write the person did not approve is refused here, before the route;
 * - the access token made for the rest of the request never leaves the server. The one route that answers with the
 *   caller's own token gives back the one the caller sent, and the routes that hand out new ones are refused;
 * - the request keeps no cookie, so a session that came along with it can never add to what the token allows;
 * - a deployment with IAM (HAXiam) accepts no plugin token.
 */
class HAXCMSPluginCredential
{
    /** The token the caller sent, when it was a plugin's and was accepted; null for every other request. */
    public static $presented = null;

    // the session answers a client needs to work as the person; every other one signs in, out or hands out tokens
    const SESSION_READS = ['v1/session', 'v1/session/user', 'v1/session/connection-settings'];

    /**
     * @param string $method
     * @param string $scope system or site
     * @param string $suffix the path after system/api/ or x/api/ (v1/...)
     * @param object|null $site
     * @return bool true when the request was refused and has been answered
     */
    public static function accept($method, $scope, $suffix, $site = null)
    {
        $haxcms = $GLOBALS['HAXCMS'] ?? null;
        $token = is_object($haxcms) ? (string) SiteRouteUtils::getBearerTokenFromRequest() : '';
        if (
            $token === '' || preg_match('/^[^.\s]+\.[^.\s]+\.[^.\s]+$/', $token) ||
            getenv('HAXCMS_PLUGINS') === 'off' || $haxcms->isCLI() || (isset($haxcms->config->iam) && $haxcms->config->iam)
        ) {
            return false;
        }
        try {
            include_once __DIR__ . '/HAXCMSPluginRoutes.php';
            $h = HAXCMSPluginSystem::enabled() ? HAXCMSPluginSystem::systemHost(['user' => null]) : null;
            if (!$h || !$h->hasActive()) {
                return false;
            }
            return self::offer($h, $haxcms, $token, $method, $scope, $suffix, $site);
        } catch (\Throwable $e) {
            error_log('HAXcms plugins: credential: ' . $e->getMessage());
            return self::refuse(503, 'this token could not be checked; try again');
        }
    }

    /** Asks the plugins of $h about $token and applies the answer. @return bool as accept() */
    public static function offer($h, $haxcms, $token, $method, $scope, $suffix, $site = null)
    {
        $method = strtoupper((string) $method);
        $suffix = ltrim((string) $suffix, '/');
        // what is decided on is one spelling of the path (haxcms-nodejs matches routes in any letter case)
        $path = rtrim(strtolower(($scope === 'site' ? '/x/api/' : '/system/api/') . $suffix), '/');
        // Security (SEC-ROUTE): one address, one API. This router serves what it decides on, but haxcms-nodejs mounts
        // its routes under the sites folder as well, where an address naming both APIs could be read as one and
        // served as the other; both backends refuse it the same way, before any plugin is asked
        if (preg_match_all('#/(?:system|x)/api(?=/|$)#', $path) > 1) {
            self::refuse(400, 'this address names more than one API');
            return true;
        }
        $answer = $h->fire('rest.before.request', array_merge([
            'method' => $method,
            'path' => $path,
            'operationId' => null,
            'plugin' => null,
        ], self::pluginOperation($h, $method, $scope, $suffix), [
            'site' => $site && isset($site->manifest->metadata->site->name) ? (string) $site->manifest->metadata->site->name : null,
            'headers' => HAXCMSPluginRoutes::requestHeaders(),
            'query' => HAXCMSPluginRoutes::requestQuery(),
            'body' => [],
            'user' => null,
        ]));
        HAXCMSPluginSystem::settle($h);
        if (!empty($answer['veto'])) {
            return self::refuse((int) ($answer['veto']['status'] ?? 403), (string) ($answer['veto']['message'] ?? ''));
        }
        $name = self::userName($haxcms, $answer['subject']['user']['id'] ?? null);
        if ($name === null) {
            // no plugin knows it: the route answers as it does for any bearer it cannot use
            return false;
        }
        $route = $scope === 'site' ? '' : substr($path, strlen('/system/api/'));
        if (strpos($route, 'v1/session') === 0 && !($method === 'GET' && in_array($route, self::SESSION_READS, true))) {
            return self::refuse(403, 'access denied');
        }
        self::$presented = $token;
        $jwt = $haxcms->getJWT($name);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $jwt;
        $haxcms->sessionJwt = $jwt; // read from the header at boot, before any plugin could answer
        unset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['HTTP_COOKIE']);
        $_COOKIE = [];
        return false;
    }

    /** Which plugin operation a path is; a null operationId for any other route under plugins/<id>/. */
    private static function pluginOperation($h, $method, $scope, $suffix)
    {
        // contributions, elements.json, webmcp.json and openapi.* are core's own, not plugin ids (spec/05)
        if (!preg_match('#^v1/plugins/([^/]+)(/.*)?$#i', $suffix, $m) || preg_match('#^contributions$|\.#i', $m[1])) {
            return [];
        }
        $p = $h->get($m[1]);
        $match = $p && $p->status === 'active' ? HAXCMSPluginRoutes::matchOperation($p, $method, ($m[2] ?? '') !== '' ? $m[2] : '/', $scope) : null;
        return ['plugin' => $m[1], 'operationId' => $match ? $match['operationId'] : null];
    }

    /** The account a plugin named, as core spells it, or null when there is none. Plugins see the machine name. */
    private static function userName($haxcms, $id)
    {
        if (!is_string($id) || $id === '') {
            return null;
        }
        foreach ([$id, $haxcms->superUser->name ?? null] as $name) {
            if (is_string($name) && $name !== '' && ($name === $id || $haxcms->generateMachineName($name) === $id) && $haxcms->validateUser($name)) {
                return $name;
            }
        }
        return null;
    }

    private static function refuse($status, $message)
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json');
            header('Cache-Control: no-store');
            if ($status === 401) {
                header('WWW-Authenticate: Bearer error="invalid_token"');
            }
        }
        echo json_encode(['status' => $status, 'data' => ['message' => $message]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return true;
    }
}
