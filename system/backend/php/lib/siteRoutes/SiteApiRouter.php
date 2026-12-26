<?php
include_once dirname(__FILE__) . '/SiteApiRequestContext.php';
include_once dirname(__FILE__) . '/SiteRoutesMap.php';
include_once dirname(__FILE__) . '/SiteRouteUtils.php';
include_once dirname(__FILE__) . '/SiteApiSecurity.php';
include_once dirname(__FILE__) . '/../HAXCMSInstallGate.php';
include_once dirname(__FILE__) . '/../CommitContext.php';
include_once dirname(__FILE__) . '/../SiteWriteLock.php';
include_once dirname(__FILE__) . '/../RequestBodyGuard.php';
class SiteApiRouter
{
    public static function dispatch($site)
    {
        // Security (SEC-ROUTE): startup mutation-security guard mirroring Node
        // assertSiteApiMutationRoutesAreSecured (app.js:1829). Runs once per
        // process so a misconfigured spec (a mutation route resolving to
        // public) is surfaced via error_log without blocking request handling.
        static $mutationGuardChecked = false;
        if (!$mutationGuardChecked) {
            $mutationGuardChecked = true;
            SiteRouteUtils::assertSiteApiMutationRoutesAreSecured(SiteRoutesMap::getRoutesMap());
        }
        $context = SiteApiRequestContext::fromSite($site);
        if (!$context->isSiteApiRequest()) {
            return false;
        }
        // Security (SEC-DEPLOY): in multi-site mode the site API trusts the
        // global _config/config.php; refuse it while that file is missing or
        // still holds the installer placeholder keys/credentials (e.g. a
        // persisted _sites volume next to a fresh/unfinished _config).
        if (
            isset($GLOBALS['HAXCMS']) && $GLOBALS['HAXCMS'] instanceof HAXCMS &&
            isset($GLOBALS['HAXCMS']->configDirectory) &&
            is_string($GLOBALS['HAXCMS']->configDirectory) &&
            $GLOBALS['HAXCMS']->configDirectory !== '' &&
            HAXCMSInstallGate::isNotInstalled($GLOBALS['HAXCMS'], $GLOBALS['HAXCMS']->configDirectory . '/config.php')
        ) {
            HAXCMSInstallGate::sendNotInstalledResponse();
            return true;
        }
        // a bearer token a plugin issued (the oauth plugin's) becomes the person who approved it, before any route
        // checks who is calling
        include_once dirname(__FILE__) . '/../plugins/HAXCMSPluginCredential.php';
        if (HAXCMSPluginCredential::accept($context->method, 'site', $context->routeSuffix, $site)) {
            return true;
        }
        // DRAFT plugin platform (haxtheweb/issues#3356, mirrors haxcms-nodejs#138): x/api/v1/plugins (the registry as
        // this site sees it) and x/api/v1/plugins/<id>/... The plugin engine enforces each operation's declared
        // security (HAXCMS_PLUGINS=off turns this off).
        // (the plugin code is only loaded for a path under v1/plugins)
        if ($context->method !== 'OPTIONS' && getenv('HAXCMS_PLUGINS') !== 'off' && is_string($context->routeSuffix) && strpos($context->routeSuffix, 'v1/plugins') === 0) {
            include_once dirname(__FILE__) . '/../plugins/HAXCMSPluginRoutes.php';
            if (HAXCMSPluginRoutes::isPluginPath($context->routeSuffix)) {
                // a body the API cannot use is refused first (haxtheweb/issues#3542 V11)
                $bodyFailure = HAXCMSRequestBodyGuard::failureForRequest($context->method);
                if ($bodyFailure !== null) {
                    HAXCMSRequestBodyGuard::sendFailure($bodyFailure, $context->routeSuffix, $context->apiBasePath);
                    return true;
                }
                if (HAXCMSPluginRoutes::dispatchSite($context, $site)) {
                    return true;
                }
            }
        }
        $allRoutes = SiteRoutesMap::getRoutesMap();
        $allowedMethods = array();
        foreach ($allRoutes as $method => $routes) {
            if (self::matchRoute($context->routeSuffix, $routes) !== null) {
                $allowedMethods[] = $method;
            }
        }
        $hasAllowedMethods = count($allowedMethods) > 0;
        if ($context->method == 'OPTIONS') {
            $optionsMethods = $allowedMethods;
            if (count($optionsMethods) === 0) {
                $optionsMethods[] = 'GET';
            }
            self::sendOptionsResponse($optionsMethods);
            return true;
        }
        $routes = SiteRoutesMap::getRoutesForMethod($context->method);
        $match = self::matchRoute($context->routeSuffix, $routes);
        if (!$match) {
            // D60: 405+Allow dispatch mirroring SystemApiRouter. If the route
            // exists for another method, return 405 + Allow header + the list
            // of allowed methods. If no method matches, return 404.
            if ($hasAllowedMethods) {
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
                    'message' => 'Unknown site API route',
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
        if (!isset($match['file']) || !is_string($match['file']) || !file_exists($match['file'])) {
            SiteRouteUtils::sendFormattedResponse(
                array(
                    'message' => 'Site API handler file missing',
                ),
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
        // A JSON body that is not an object or array, does not parse, or is
        // too large is refused before any check or action, as haxcms-nodejs's
        // body parser does (haxtheweb/issues#3542 V11).
        $bodyFailure = HAXCMSRequestBodyGuard::failureForRequest($context->method);
        if ($bodyFailure !== null) {
            HAXCMSRequestBodyGuard::sendFailure($bodyFailure, $context->routeSuffix, $context->apiBasePath);
            return true;
        }
        // Security (SEC-ROUTE): pass the matched route PATTERN (e.g. v1/items/:idOrSlug) so the
        // spec-driven auth policy reader can look up the security declaration
        // by route key. Mirrors Node validateSiteApiRouteAccess(req, siteRoute)
        // where siteRoute is the Express route pattern, not the concrete path.
        $authResult = SiteApiSecurity::validateSiteApiAccess(
            $context,
            isset($match['route']) ? $match['route'] : '',
            $context->method
        );
        if (!$authResult['allowed']) {
            if (intval($authResult['status']) === 429 && isset($authResult['retryAfterSeconds']) && intval($authResult['retryAfterSeconds']) > 0) {
                header('Retry-After: ' . intval($authResult['retryAfterSeconds']));
            }
            SiteRouteUtils::sendFormattedResponse(
                array(
                    'message' => $authResult['message'],
                ),
                array(
                    'statusCode' => intval($authResult['status']),
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                ),
                is_string($context->routeSuffix) ? $context->routeSuffix : '',
                $context->apiBasePath
            );
            return true;
        }
        $context->auth = array(
            // public routes report whether an optional identity resolved;
            // every non-public policy only reaches here once authenticated.
            'authenticated' => array_key_exists('authenticated', $authResult)
                ? ($authResult['authenticated'] === true)
                : true,
            'userName' => isset($authResult['userName']) ? $authResult['userName'] : '',
        );
        $handler = include $match['file'];
        if (!is_callable($handler)) {
            SiteRouteUtils::sendFormattedResponse(
                array(
                    'message' => 'Site API handler is not callable',
                ),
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
        $context->setRouteParams(isset($match['params']) ? $match['params'] : array());
        // haxtheweb/issues#3191: commits made by this request carry its
        // actor + operationId + txn (GET routes make no commits)
        if (strtoupper((string) $context->method) !== 'GET') {
            CommitContext::startRequest(
                $context->getHeader('X-HAX-Actor'),
                CommitContext::getOperationId('site', $context->method, isset($match['route']) ? $match['route'] : '')
            );
        }
        // haxtheweb/issues#3466: one write at a time per site; reads are
        // never held up (see SiteWriteLock)
        $writeLock = null;
        if (SiteWriteLock::takesWriteLock($context->method, isset($match['route']) ? $match['route'] : '')) {
            $lockAsked = microtime(true);
            $writeLock = SiteWriteLock::acquire($context->site);
            // spec/06 traces: how long this write waited for the site write lock
            SiteWriteLock::$requestWaitedMs = (int) round((microtime(true) - $lockAsked) * 1000);
            if ($writeLock === false) {
                if (PHP_SAPI !== 'cli' && !headers_sent()) {
                    header('Retry-After: ' . SiteWriteLock::RETRY_AFTER_SECONDS);
                }
                SiteRouteUtils::sendFormattedResponse(
                    array(
                        'message' => 'This site is busy saving another change; try again',
                    ),
                    array(
                        'statusCode' => 503,
                        'allowedFormats' => array('json'),
                        'defaultFormat' => 'json',
                    ),
                    is_string($context->routeSuffix) ? $context->routeSuffix : '',
                    $context->apiBasePath
                );
                return true;
            }
            // the outline may have changed while this request waited
            if (isset($context->site->manifest->file) && is_string($context->site->manifest->file)
                && file_exists($context->site->manifest->file)) {
                try {
                    $context->site->manifest->load($context->site->manifest->file);
                } catch (Throwable $e) {
                    // the handler reloads and answers the unreadable outline
                }
            }
            // haxtheweb/issues#3408: a site with page-based regions
            // (site.json metadata.theme.regions) moves them to region
            // records inside the lock, before the first site API write that
            // reaches it. A failure is logged and the write goes ahead;
            // site.json is left as it was, so the next write tries again.
            try {
                include_once dirname(__FILE__) . '/../Regions.php';
                if (isset($context->site->manifest) && Regions::hasPageRegions($context->site->manifest)) {
                    Regions::moveSitePageRegions($context->site);
                }
            } catch (Throwable $e) {
                @error_log('haxcms: unable to move page-based regions to region records: ' . $e->getMessage());
            }
        }
        if ($writeLock !== null) {
            SiteWriteLock::beginHold();
        }
        try {
            SiteRouteUtils::invokeRouteHandler($handler, $context);
        } finally {
            SiteWriteLock::release($writeLock);
            if ($writeLock !== null) {
                // haxtheweb/issues#3293: what the request queued to run once
                // the site is free again (a git push), after release
                SiteWriteLock::endHold();
            }
        }
        // haxtheweb/issues#3460: jobs a site route started (a site export)
        // run after its answer has been sent (PHP-FPM), outside the site
        // write lock; without FPM they already ran in the route
        if (class_exists('HAXCMSJobs', false)) {
            HAXCMSJobs::runDeferred();
        }
        return true;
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
        $fallbackMatch = self::matchSpecialCaseRoutes($targetRoute, $routes);
        if (is_array($fallbackMatch)) {
            return $fallbackMatch;
        }
        return null;
    }
    private static function matchSpecialCaseRoutes($targetRoute, $routes = array())
    {
        $specialCases = array(
            array(
                'pattern' => '/^v1\/items\/([^\/]+)\/export\/([^\/]+)$/',
                'route' => 'v1/items/:idOrSlug/export/:format',
                'paramMap' => array('idOrSlug' => 1, 'format' => 2),
            ),
            array(
                'pattern' => '/^v1\/items\/([^\/]+)\/revisions\/([^\/]+)\/compare\/([^\/]+)$/',
                'route' => 'v1/items/:idOrSlug/revisions/:revisionId/compare/:compareRevisionId',
                'paramMap' => array('idOrSlug' => 1, 'revisionId' => 2, 'compareRevisionId' => 3),
            ),
            array(
                'pattern' => '/^v1\/items\/([^\/]+)\/revisions\/([^\/]+)\/restore$/',
                'route' => 'v1/items/:idOrSlug/revisions/:revisionId/restore',
                'paramMap' => array('idOrSlug' => 1, 'revisionId' => 2),
            ),
            array(
                'pattern' => '/^v1\/items\/([^\/]+)\/revisions\/([^\/]+)$/',
                'route' => 'v1/items/:idOrSlug/revisions/:revisionId',
                'paramMap' => array('idOrSlug' => 1, 'revisionId' => 2),
            ),
            array(
                'pattern' => '/^v1\/items\/([^\/]+)\/revisions$/',
                'route' => 'v1/items/:idOrSlug/revisions',
                'paramMap' => array('idOrSlug' => 1),
            ),
            array(
                'pattern' => '/^v1\/items\/([^\/]+)$/',
                'route' => 'v1/items/:idOrSlug',
                'paramMap' => array('idOrSlug' => 1),
            ),
            array(
                'pattern' => '/^v1\/content\/([^\/]+)$/',
                'route' => 'v1/content/:idOrSlug',
                'paramMap' => array('idOrSlug' => 1),
            ),
        );
        foreach ($specialCases as $case) {
            if (!isset($case['route']) || !array_key_exists($case['route'], $routes)) {
                continue;
            }
            $matched = array();
            if (preg_match($case['pattern'], $targetRoute, $matched) !== 1) {
                continue;
            }
            $params = array();
            foreach ($case['paramMap'] as $name => $index) {
                if (!isset($matched[$index])) {
                    continue;
                }
                $params[$name] = rawurldecode((string) $matched[$index]);
            }
            return array(
                'file' => $routes[$case['route']],
                'params' => $params,
                'route' => $case['route'],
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
                // an empty segment (/blocks//usage) is no value: the route
                // does not match, as with haxcms-nodejs (Express), and the
                // request gets the "Unknown site API route" 404
                if ($routePart === '') {
                    return false;
                }
                // rawurldecode: a + in a path is a plus, not a space (decodeURIComponent)
                $params[$paramName] = rawurldecode($routePart);
                continue;
            }
            if ($patternPart !== $routePart) {
                return false;
            }
        }
        return $params;
    }
    private static function sendOptionsResponse($methods = array('GET', 'OPTIONS'))
    {
        $normalized = array('OPTIONS');
        foreach ($methods as $m) {
            $upper = strtoupper((string) $m);
            if ($upper !== 'OPTIONS' && !in_array($upper, $normalized, true)) {
                $normalized[] = $upper;
            }
        }
        sort($normalized);
        http_response_code(200);
        header('Allow: ' . implode(', ', $normalized));
        header('Content-Type: application/json; charset=utf-8');
        print CanonicalFormat::json(array('status' => 200, 'data' => array('methods' => $normalized)));
    }
}
