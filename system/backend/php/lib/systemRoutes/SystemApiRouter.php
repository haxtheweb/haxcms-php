<?php
include_once dirname(__FILE__) . '/SystemApiRequestContext.php';
include_once dirname(__FILE__) . '/SystemRoutesMap.php';
include_once dirname(__FILE__) . '/SystemApiSecurity.php';
include_once dirname(__FILE__) . '/../siteRoutes/SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../CommitContext.php';
include_once dirname(__FILE__) . '/../RequestBodyGuard.php';
class SystemApiRouter
{
    public static function dispatch()
    {
        $context = SystemApiRequestContext::create();
        if (!$context->isSystemApiRequest()) {
            return false;
        }
        // System API answers (login JWTs, request tokens, settings) are never
        // stored. The API description docs hold nothing user-bound, so they
        // are only revalidated unless the request carried credentials.
        // Handlers may narrow this afterwards (connection-test does, for an
        // anonymous probe). Same rule as NodeJS app.js (setNoStoreResponseHeaders
        // for system API requests, setUncachedResponseHeaders for the docs).
        HAXCMS::sendUncachedResponseHeaders(
            !self::isPublicApiDocRequest($context->method, $context->routeSuffix)
        );
        if ($context->method == 'OPTIONS') {
            self::sendOptionsResponse();
            return true;
        }
        // a bearer token a plugin issued (the oauth plugin's) becomes the person who approved it, before any route
        // checks who is calling
        include_once dirname(__FILE__) . '/../plugins/HAXCMSPluginCredential.php';
        if (HAXCMSPluginCredential::accept($context->method, 'system', $context->routeSuffix)) {
            return true;
        }
        // DRAFT plugin platform (haxtheweb/issues#3356, mirrors haxcms-nodejs#138): system/api/v1/plugins and
        // system/api/v1/plugins/<id>/...; the plugin engine enforces each operation's declared security
        if (getenv('HAXCMS_PLUGINS') !== 'off' && is_string($context->routeSuffix) && strpos($context->routeSuffix, 'v1/plugins') === 0) {
            include_once dirname(__FILE__) . '/../plugins/HAXCMSPluginRoutes.php';
            if (HAXCMSPluginRoutes::isPluginPath($context->routeSuffix)) {
                // a body the API cannot use is refused first (haxtheweb/issues#3542 V11)
                $bodyFailure = HAXCMSRequestBodyGuard::failureForRequest($context->method);
                if ($bodyFailure !== null) {
                    HAXCMSRequestBodyGuard::sendFailure($bodyFailure, $context->routeSuffix, $context->apiBasePath);
                    return true;
                }
                if (HAXCMSPluginRoutes::dispatchSystem($context)) {
                    return true;
                }
            }
        }
        $allRoutes = SystemRoutesMap::getRoutesMap();
        $allowedMethods = array();
        foreach ($allRoutes as $allowedMethod => $methodRoutes) {
            if (self::matchRoute($context->routeSuffix, $methodRoutes) !== null) {
                $allowedMethods[] = strtoupper((string) $allowedMethod);
            }
        }
        $routes = SystemRoutesMap::getRoutesForMethod($context->method);
        $match = self::matchRoute($context->routeSuffix, $routes);
        if (!$match) {
            if (count($allowedMethods) > 0) {
                sort($allowedMethods);
                header('Allow: ' . implode(', ', $allowedMethods));
                SiteRouteUtils::sendFormattedResponse(
                    array(
                        'message' => 'Method not allowed',
                        'route' => $context->routeSuffix,
                        'methods' => $allowedMethods,
                    ),
                    array(
                        'statusCode' => 405,
                        'allowedFormats' => array('json'),
                        'defaultFormat' => 'json',
                    ),
                    is_string($context->routeSuffix) ? $context->routeSuffix : '',
                    $context->apiBasePath
                );
                return true;
            }
            SiteRouteUtils::sendFormattedResponse(
                array(
                    'message' => 'Unknown system API route',
                    'route' => $context->routeSuffix,
                ),
                array(
                    'statusCode' => 404,
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                ),
                is_string($context->routeSuffix) ? $context->routeSuffix : '',
                $context->apiBasePath
            );
            return true;
        }
        // A JSON body that is not an object or array, does not parse, or is
        // too large is refused before any check or action, as haxcms-nodejs's
        // body parser does (haxtheweb/issues#3542 V11).
        $bodyFailure = HAXCMSRequestBodyGuard::failureForRequest($context->method);
        if ($bodyFailure !== null) {
            HAXCMSRequestBodyGuard::sendFailure($bodyFailure, $context->routeSuffix, $context->apiBasePath);
            return true;
        }
        $routeName = $match['route'];
        // Set route params early so the spec-driven userToken enforcement
        // can resolve :param placeholders (e.g. site/import/:platform) to
        // concrete spec paths for policy lookup.
        $context->setRouteParams(isset($match['params']) ? $match['params'] : array());
        // D1b parity with Node validateSystemV1RouteAccess: block site-scoped
        // requests (URL under /{sitesDirectory}/) from a site-scoped referer
        // from reaching system v1 admin routes. Emits the same 403 + message +
        // D1 envelope as the Node system route handler.
        if (!SystemApiSecurity::validateSystemV1RouteAccess($context, $routeName)) {
            SiteRouteUtils::sendFormattedResponse(
                array('message' => 'system admin route requires system dashboard access'),
                array(
                    'statusCode' => 403,
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                ),
                is_string($context->routeSuffix) ? $context->routeSuffix : '',
                $context->apiBasePath
            );
            return true;
        }
        $security = SystemApiSecurity::validateSystemApiAccess($context, $routeName, $context->method);
        if (!$security['allowed']) {
            if (intval($security['status']) === 429 && isset($security['retryAfterSeconds']) && intval($security['retryAfterSeconds']) > 0) {
                header('Retry-After: ' . intval($security['retryAfterSeconds']));
            }
            SiteRouteUtils::sendFormattedResponse(
                array('message' => $security['message']),
                array(
                    'statusCode' => $security['status'],
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                ),
                is_string($context->routeSuffix) ? $context->routeSuffix : '',
                $context->apiBasePath
            );
            return true;
        }
        // Spec-driven X-HAXCMS-User-Token enforcement (full parity with Node
        // enforceSystemApiUserTokenPolicy). The policy map is built from
        // system-spec.yaml, so this central check covers every route that
        // declares userTokenHeader (~46 routes) without per-handler calls.
        $userTokenFailure = SystemApiSecurity::enforceSystemApiUserTokenHeader($routeName, $context->method, $context);
        if ($userTokenFailure !== null) {
            SiteRouteUtils::sendFormattedResponse(
                array('message' => $userTokenFailure['message']),
                array(
                    'statusCode' => 403,
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                ),
                is_string($context->routeSuffix) ? $context->routeSuffix : '',
                $context->apiBasePath
            );
            return true;
        }
        // Security (SEC-ROUTE): enforce the provider-search site token in the router for a
        // consistent 403 envelope. The spec will be updated by node-backend to
        // declare bearer+siteToken; until the spec sync, this explicit check
        // enforces the Q14 decision. siteName validation stays in the handler.
        $providerSearchFailure = SystemApiSecurity::enforceProviderSearchSiteToken($routeName, $context->method, $context);
        if ($providerSearchFailure !== null) {
            SiteRouteUtils::sendFormattedResponse(
                array('message' => $providerSearchFailure['message']),
                array(
                    'statusCode' => 403,
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                ),
                is_string($context->routeSuffix) ? $context->routeSuffix : '',
                $context->apiBasePath
            );
            return true;
        }
        if (!isset($match['file']) || !is_string($match['file']) || !file_exists($match['file'])) {
            SiteRouteUtils::sendFormattedResponse(
                array('message' => 'System API handler file missing'),
                array(
                    'statusCode' => 500,
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                ),
                is_string($context->routeSuffix) ? $context->routeSuffix : '',
                $context->apiBasePath
            );
            return true;
        }
        $handler = include $match['file'];
        if (!is_callable($handler)) {
            SiteRouteUtils::sendFormattedResponse(
                array('message' => 'System API handler is not callable'),
                array(
                    'statusCode' => 500,
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                ),
                is_string($context->routeSuffix) ? $context->routeSuffix : '',
                $context->apiBasePath
            );
            return true;
        }
        // haxtheweb/issues#3191: commits made by this request carry its
        // actor + operationId + txn (GET routes make no commits)
        if (strtoupper((string) $context->method) !== 'GET') {
            CommitContext::startRequest(
                $context->getHeader('X-HAX-Actor'),
                CommitContext::getOperationId('system', $context->method, $routeName)
            );
        }
        SiteRouteUtils::invokeRouteHandler($handler, $context);
        // haxtheweb/issues#3460: jobs a route started run after its answer
        // has been sent (PHP-FPM); without FPM they already ran in the route
        if (class_exists('HAXCMSJobs', false)) {
            HAXCMSJobs::runDeferred();
        }
        return true;
    }
    /**
     * The API description docs (GET /system/api/v1, /openapi, .json, .yaml):
     * static and the same for every caller. Mirrors NodeJS
     * isPublicSystemApiDocRequest: GET or HEAD on one of those paths.
     */
    public static function isPublicApiDocRequest($method, $routeSuffix)
    {
        $method = strtoupper((string) $method);
        if (($method !== 'GET' && $method !== 'HEAD') || !is_string($routeSuffix)) {
            return false;
        }
        return in_array(
            trim($routeSuffix, '/'),
            array('v1', 'v1/openapi', 'v1/openapi.json', 'v1/openapi.yaml'),
            true
        );
    }
    public static function matchRoute($routeSuffix, $routes = array())
    {
        $targetRoute = trim((string) $routeSuffix, '/');
        foreach ($routes as $pattern => $routeFile) {
            $matchedParams = self::matchPattern($pattern, $targetRoute);
            if ($matchedParams === false) {
                continue;
            }
            return array(
                'file' => $routeFile,
                'params' => $matchedParams,
                'route' => $pattern,
            );
        }
        return null;
    }
    private static function matchPattern($pattern, $targetRoute)
    {
        $trimmedPattern = trim((string) $pattern, '/');
        $trimmedRoute = trim((string) $targetRoute, '/');
        if ($trimmedPattern == '' && $trimmedRoute == '') {
            return array();
        }
        $patternParts = $trimmedPattern == '' ? array() : explode('/', $trimmedPattern);
        $routeParts = $trimmedRoute == '' ? array() : explode('/', $trimmedRoute);
        if (count($patternParts) !== count($routeParts)) {
            return false;
        }
        $params = array();
        for ($i = 0; $i < count($patternParts); $i++) {
            $patternPart = $patternParts[$i];
            $routePart = $routeParts[$i];
            if (substr($patternPart, 0, 1) == ':') {
                $paramName = substr($patternPart, 1);
                if ($paramName == '') {
                    return false;
                }
                $params[$paramName] = urldecode($routePart);
                continue;
            }
            if ($patternPart !== $routePart) {
                return false;
            }
        }
        return $params;
    }
    private static function sendOptionsResponse()
    {
        http_response_code(200);
        header('Allow: GET, POST, PATCH, PUT, DELETE, OPTIONS');
        header('Content-Type: application/json; charset=utf-8');
        print CanonicalFormat::json(array('status' => 200, 'data' => array('methods' => array('GET', 'POST', 'PATCH', 'PUT', 'DELETE', 'OPTIONS'))));
    }
}
