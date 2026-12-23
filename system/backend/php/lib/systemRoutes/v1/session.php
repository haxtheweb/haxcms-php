<?php
include_once dirname(__FILE__) . '/../../operations/OperationsMethodMap.php';
include_once dirname(__FILE__) . '/../../Operations.php';
include_once dirname(__FILE__) . '/../../siteRoutes/SiteRouteUtils.php';
if (!function_exists('haxcmsResolveSessionBearerToken')) {
    function haxcmsResolveSessionBearerToken()
    {
        if (
            !isset($GLOBALS['HAXCMS']) ||
            !is_object($GLOBALS['HAXCMS']) ||
            !method_exists($GLOBALS['HAXCMS'], 'getBearerTokenFromRequest')
        ) {
            return '';
        }
        $bearer = $GLOBALS['HAXCMS']->getBearerTokenFromRequest();
        if (!is_string($bearer)) {
            return '';
        }
        return trim($bearer);
    }
}
if (!function_exists('haxcmsResolveBearerSessionContext')) {
    function haxcmsResolveBearerSessionContext($bearer = '')
    {
        if (!is_string($bearer) || trim($bearer) === '') {
            return null;
        }
        $decoded = $GLOBALS['HAXCMS']->decodeJWT($bearer);
        if (
            $decoded === FALSE ||
            !isset($decoded->id) ||
            !isset($decoded->user) ||
            $decoded->user === '' ||
            // Security (SEC-SESSION): constant-time, type-strict compare.
            !hash_equals((string) $GLOBALS['HAXCMS']->getRequestToken('user'), is_string($decoded->id) ? $decoded->id : '') ||
            !$GLOBALS['HAXCMS']->validateUser($decoded->user)
        ) {
            return null;
        }
        return array(
            // Security (SEC-SESSION): the token the caller sent, never one made for it on the way in
            'jwt' => class_exists('HAXCMSPluginCredential', false) && HAXCMSPluginCredential::$presented !== null ? HAXCMSPluginCredential::$presented : $bearer,
            'user' => $GLOBALS['HAXCMS']->generateMachineName($decoded->user),
        );
    }
}
if (!function_exists('haxcmsResolveRefreshSessionContext')) {
    function haxcmsResolveRefreshSessionContext()
    {
        if (
            !isset($GLOBALS['HAXCMS']) ||
            !is_object($GLOBALS['HAXCMS']) ||
            !method_exists($GLOBALS['HAXCMS'], 'validateRefreshToken')
        ) {
            return null;
        }
        $refreshTokenDecoded = $GLOBALS['HAXCMS']->validateRefreshToken(FALSE);
        if (
            !$refreshTokenDecoded ||
            !isset($refreshTokenDecoded->user) ||
            $refreshTokenDecoded->user === '' ||
            !$GLOBALS['HAXCMS']->validateUser($refreshTokenDecoded->user)
        ) {
            return null;
        }
        // Security (SEC-SESSION): reject a revoked/stolen/unknown
        // refresh family before minting an access token. Only legacy tokens
        // that carry NO family claim are accepted without a store entry. On
        // reject, tombstone ONLY the presented family (legacy -> legacy
        // tombstone); other devices' families are untouched. Parity with
        // NodeJS connectionTest.js getValidatedJWTFromRefresh.
        $presentedFamily = (isset($refreshTokenDecoded->family) && $refreshTokenDecoded->family !== '') ? $refreshTokenDecoded->family : null;
        $sessionOk = $GLOBALS['HAXCMS']->validateRefreshSession(
            $refreshTokenDecoded->user,
            $presentedFamily,
            isset($refreshTokenDecoded->jti) ? $refreshTokenDecoded->jti : null,
            isset($refreshTokenDecoded->iat) ? $refreshTokenDecoded->iat : 0
        );
        if (!$sessionOk) {
            // Security (SEC-SESSION): PHP-only. Store unreadable -> no
            // tombstone, no cookie clear; the caller answers 503.
            if (!empty($GLOBALS['HAXCMS']->refreshStoreError)) {
                return array('storeError' => true);
            }
            $GLOBALS['HAXCMS']->revokeRefreshSession($refreshTokenDecoded->user, $presentedFamily);
            $GLOBALS['HAXCMS']->setRefreshTokenCookie('', 1);
            return null;
        }
        // Rotate the refresh cookie on recovery so a stolen cookie is bounded.
        // Security (SEC-SESSION): no fallback to a plain access token when
        // rotation fails -- that would mint a JWT for a session the store just
        // refused.
        $rotated = $GLOBALS['HAXCMS']->rotateRefreshTokenAndCookie($refreshTokenDecoded);
        if ($rotated === null) {
            if (!empty($GLOBALS['HAXCMS']->refreshStoreError)) {
                return array('storeError' => true);
            }
            $GLOBALS['HAXCMS']->revokeRefreshSession($refreshTokenDecoded->user, $presentedFamily);
            $GLOBALS['HAXCMS']->setRefreshTokenCookie('', 1);
            return null;
        }
        $accessJwt = $rotated;
        return array(
            'jwt' => $accessJwt,
            'user' => $GLOBALS['HAXCMS']->generateMachineName($refreshTokenDecoded->user),
        );
    }
}
if (!function_exists('haxcmsValidateSessionIAMAuthorization')) {
    function haxcmsValidateSessionIAMAuthorization()
    {
        if (
            !isset($GLOBALS['HAXCMS']) ||
            !is_object($GLOBALS['HAXCMS']) ||
            !method_exists($GLOBALS['HAXCMS'], 'validateIAMRouteAuthorization')
        ) {
            return array('allowed' => true, 'status' => 200, 'message' => '');
        }
        $authorization = $GLOBALS['HAXCMS']->validateIAMRouteAuthorization(TRUE);
        if ($authorization === false) {
            return array('allowed' => false, 'status' => 403, 'message' => 'Access denied');
        }
        if (is_array($authorization) && isset($authorization['allowed']) && !$authorization['allowed']) {
            return array(
                'allowed' => false,
                'status' => isset($authorization['status']) ? intval($authorization['status']) : 403,
                'message' => isset($authorization['message']) && $authorization['message'] != ''
                    ? $authorization['message']
                    : 'Access denied',
            );
        }
        return array('allowed' => true, 'status' => 200, 'message' => '');
    }
}
return function ($context) {
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/system/api';
    $operations = new Operations();
    $operations->params = array();
    $operations->rawParams = array();
    if (is_array($context->body)) {
        $operations->params = $context->body;
        $operations->rawParams = $context->body;
    }
    // D2/Q7: keep jwt in params so the login revalidate branch fires (Node
    // supports jwt from body/query). user_token and site_token are still
    // stripped — those are header-based, not body params.
    unset($operations->params['user_token']);
    unset($operations->params['site_token']);
    unset($operations->rawParams['user_token']);
    unset($operations->rawParams['site_token']);
    $route = $context->routeSuffix;
    $method = $context->method;
    $response = null;
    if ($route === 'v1/session/login') {
        $response = $operations->login();
        // If login returns a flat {status, jwt} envelope, emit it directly
        if (is_array($response) && isset($response['status']) && isset($response['jwt']) && !isset($response['__failed'])) {
            header('Content-Type: application/json');
            print CanonicalFormat::json($response);
            exit;
        }
    }
    else if ($route === 'v1/session') {
        $requestedJWT = haxcmsResolveSessionBearerToken();
        if ($requestedJWT === '') {
            SiteRouteUtils::sendFormattedResponse(
                array(
                    'status' => 401,
                    'authenticated' => false,
                    'reason' => 'missing_jwt',
                    'message' => 'Authorization bearer token is required',
                ),
                array(
                    'statusCode' => 401,
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                    'envelope' => false,
                ),
                $context->routeSuffix,
                $apiBasePath
            );
            return;
        }
        $sessionContext = haxcmsResolveBearerSessionContext($requestedJWT);
        if ($sessionContext === null) {
            SiteRouteUtils::sendFormattedResponse(
                array(
                    'status' => 401,
                    'authenticated' => false,
                    'reason' => 'invalid_jwt',
                    'message' => 'Authentication failed',
                ),
                array(
                    'statusCode' => 401,
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                    'envelope' => false,
                ),
                $context->routeSuffix,
                $apiBasePath
            );
            return;
        }
        $authorization = haxcmsValidateSessionIAMAuthorization();
        if (!$authorization['allowed']) {
            SiteRouteUtils::sendFormattedResponse(
                array(
                    'status' => $authorization['status'],
                    'authenticated' => false,
                    'reason' => 'not_authorized',
                    'message' => $authorization['message'],
                ),
                array(
                    'statusCode' => $authorization['status'],
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                    'envelope' => false,
                ),
                $context->routeSuffix,
                $apiBasePath
            );
            return;
        }
        SiteRouteUtils::sendFormattedResponse(
            array(
                'status' => 200,
                'authenticated' => true,
                'jwt' => $sessionContext['jwt'],
                'user' => $sessionContext['user'],
            ),
            array(
                'statusCode' => 200,
                'allowedFormats' => array('json'),
                'defaultFormat' => 'json',
                'envelope' => false,
            ),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }
    else if ($route === 'v1/session/logout') {
        $response = $operations->logout();
    }
    else if ($route === 'v1/session/refresh') {
        $response = $operations->refreshAccessToken();
        // If refresh returns a flat {status, jwt} envelope, emit it directly
        // (same bypass as login — sendFormattedResponse would otherwise
        // double-wrap to {status, data:{status, jwt}} breaking the frontend's
        // response.jwt extraction).
        if (is_array($response) && isset($response['status']) && isset($response['jwt']) && !isset($response['__failed'])) {
            header('Content-Type: application/json');
            print CanonicalFormat::json($response);
            exit;
        }
    }
    else if ($route === 'v1/session/connection-settings') {
        $response = $operations->connectionSettings();
        // connectionSettings returns __noencode with JS content; emit it directly
        if (is_array($response) && isset($response['__noencode'])) {
            $contentType = isset($response['__noencode']['contentType']) ? $response['__noencode']['contentType'] : 'application/javascript';
            header('Content-Type: ' . $contentType);
            print $response['__noencode']['message'];
            exit;
        }
    }
    else if ($route === 'v1/session/connection-test') {
        // Auth-state probes must never be served from cache: a cached
        // authenticated body could be served to a different user (token
        // leak), and a cached anonymous body could mask a now-logged-in
        // session. A probe sent with credentials is never stored; one sent
        // without any is answered `private, no-cache` (always revalidated,
        // still bfcache-friendly) because its answer cannot carry anything
        // about a user (haxtheweb/issues#3244, NodeJS parity). The
        // authenticated answer below is no-store whatever the request carried.
        // sendFormattedResponse sets Vary / Content-Location / Link /
        // Content-Type but never Cache-Control, so these headers are preserved
        // through the formatter.
        HAXCMS::sendUncachedResponseHeaders();
        // Security (SEC-SESSION): JWT must arrive via the Authorization
        // Bearer header, never request params/body. The body jwt/token fallback
        // is removed so HAXiam and other clients use appSettings.jwt as a Bearer
        // source instead of posting credentials in the body.
        $requestedJWT = haxcmsResolveSessionBearerToken();
        $sessionContext = null;
        $refreshed = false;
        if ($requestedJWT !== '') {
            $sessionContext = haxcmsResolveBearerSessionContext($requestedJWT);
        }
        if ($sessionContext === null) {
            // Security (SEC-SESSION): the refresh-cookie recovery below rotates
            // the cookie (state change), so apply the same same-origin gate as
            // session/refresh (incl. Sec-Fetch-Site: cross-site) before it. A
            // valid Bearer above is not cookie-authenticated and is unaffected;
            // like NodeJS, the gate only applies when a refresh cookie is sent.
            if (
                isset($_COOKIE['haxcms_refresh_token']) &&
                $_COOKIE['haxcms_refresh_token'] !== '' &&
                !$GLOBALS['HAXCMS']->isSameOriginRequest()
            ) {
                $GLOBALS['HAXCMS']->setRefreshTokenCookie('', 1);
                SiteRouteUtils::sendFormattedResponse(
                    array(
                        'status' => 403,
                        'authenticated' => false,
                        'reason' => 'cross_origin',
                        'message' => 'Cross-origin request denied',
                    ),
                    array(
                        'statusCode' => 403,
                        'allowedFormats' => array('json'),
                        'defaultFormat' => 'json',
                        'envelope' => false,
                    ),
                    $context->routeSuffix,
                    $apiBasePath
                );
                return;
            }
            $sessionContext = haxcmsResolveRefreshSessionContext();
            if (is_array($sessionContext) && isset($sessionContext['storeError'])) {
                SiteRouteUtils::sendFormattedResponse(
                    array(
                        'status' => 503,
                        'authenticated' => false,
                        'reason' => 'store_unavailable',
                        'message' => 'Session store unavailable',
                    ),
                    array(
                        'statusCode' => 503,
                        'allowedFormats' => array('json'),
                        'defaultFormat' => 'json',
                        'envelope' => false,
                    ),
                    $context->routeSuffix,
                    $apiBasePath
                );
                return;
            }
            $refreshed = $sessionContext !== null;
        }
        if ($sessionContext === null) {
            $GLOBALS['HAXCMS']->setRefreshTokenCookie('', 1);
            // Anonymous probe (no Bearer and no valid refresh cookie): answer
            // 200 with authenticated:false so the logged-out majority doesn't
            // see a 401 in the console / network panel. Reserve 401 for when a
            // credential was actually supplied but rejected (stale/expired
            // Bearer that haxcmsResolveBearerSessionContext rejected).
            if ($requestedJWT !== '') {
                SiteRouteUtils::sendFormattedResponse(
                    array(
                        'status' => 401,
                        'authenticated' => false,
                        'reason' => 'invalid_session',
                        'message' => 'Authentication failed',
                    ),
                    array(
                        'statusCode' => 401,
                        'allowedFormats' => array('json'),
                        'defaultFormat' => 'json',
                        'envelope' => false,
                    ),
                    $context->routeSuffix,
                    $apiBasePath
                );
                return;
            }
            SiteRouteUtils::sendFormattedResponse(
                array(
                    'status' => 200,
                    'authenticated' => false,
                    'reason' => 'no_session',
                    'message' => 'No active session',
                ),
                array(
                    'statusCode' => 200,
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                    'envelope' => false,
                ),
                $context->routeSuffix,
                $apiBasePath
            );
            return;
        }
        $authorization = haxcmsValidateSessionIAMAuthorization();
        if (!$authorization['allowed']) {
            SiteRouteUtils::sendFormattedResponse(
                array(
                    'status' => $authorization['status'],
                    'authenticated' => false,
                    'reason' => 'not_authorized',
                    'message' => $authorization['message'],
                ),
                array(
                    'statusCode' => $authorization['status'],
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                    'envelope' => false,
                ),
                $context->routeSuffix,
                $apiBasePath
            );
            return;
        }
        // Security (SEC-SESSION): include fresh request tokens (userToken, and
        // siteToken when a site context is resolvable) for an editor that
        // booted anonymously from connection-settings (NodeJS parity).
        HAXCMS::sendUncachedResponseHeaders(true);
        SiteRouteUtils::sendFormattedResponse(
            array_merge(
                array(
                    'status' => 200,
                    'authenticated' => true,
                    'jwt' => $sessionContext['jwt'],
                    'refreshed' => $refreshed,
                    'user' => $sessionContext['user'],
                ),
                $GLOBALS['HAXCMS']->getSessionRequestTokens(
                    $sessionContext['user'],
                    is_array($context->body) ? $context->body : array()
                )
            ),
            array(
                'statusCode' => 200,
                'allowedFormats' => array('json'),
                'defaultFormat' => 'json',
                'envelope' => false,
            ),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }
    else if ($route === 'v1/session/user') {
        // X-HAXCMS-User-Token enforcement for sessionUserGet/Post is handled
        // centrally by SystemApiRouter::dispatch() via the spec-derived policy
        // map (getSystemUserTokenPolicyMap). The client header is still fed
        // into params['user_token'] for getUserData's internal
        // validateRequestToken check.
        $headerUserToken = '';
        if (isset($_SERVER['HTTP_X_HAXCMS_USER_TOKEN']) && is_string($_SERVER['HTTP_X_HAXCMS_USER_TOKEN'])) {
            $headerUserToken = $_SERVER['HTTP_X_HAXCMS_USER_TOKEN'];
        }
        $operations->params['user_token'] = $headerUserToken;
        $operations->rawParams['user_token'] = $headerUserToken;
        $response = $operations->getUserData();
    }
    else {
        SiteRouteUtils::sendFormattedResponse(
            array('message' => 'Unknown session route'),
            array('statusCode' => 404, 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }
    if (is_array($response) && isset($response['__failed'])) {
        SiteRouteUtils::sendFormattedResponse(
            array('message' => isset($response['__failed']['message']) ? $response['__failed']['message'] : 'Request failed'),
            array('statusCode' => isset($response['__failed']['status']) ? $response['__failed']['status'] : 500, 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }
    if (is_array($response) && isset($response['__noencode'])) {
        $response = array('status' => $response['__noencode']['status'], 'data' => $response['__noencode']['message']);
    }
    if (!is_array($response) || !isset($response['status'])) {
        $response = array('status' => 200, 'data' => $response);
    }
    SiteRouteUtils::sendFormattedResponse(
        $response,
        array('allowedFormats' => array('json'), 'defaultFormat' => 'json'),
        $context->routeSuffix,
        $apiBasePath
    );
};
