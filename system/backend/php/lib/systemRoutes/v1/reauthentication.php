<?php
/**
 * A fresh sign-in check for sensitive actions (haxtheweb/issues#3505):
 *   GET  session/assurance       what proof this account can give
 *   POST session/reauthenticate  { scope, password } -> a nonce for that scope
 * Parity with haxcms-nodejs src/systemRoutes/v1/routes/reauthentication.js.
 * Security (SEC-REAUTH): see HAXCMSReauthentication.php for the rules.
 */
include_once dirname(__FILE__) . '/../../HAXCMSReauthentication.php';
include_once dirname(__FILE__) . '/../../HAXCMSApiMessageCodes.php';

if (!function_exists('haxcmsReauthenticationRespond')) {
    /**
     * Send a JSON answer and stop. With
     * $GLOBALS['HAXCMS_REAUTHENTICATION_TEST_CAPTURE'] set (PHPUnit) it is
     * returned instead, so tests can inspect it without exit().
     */
    function haxcmsReauthenticationRespond($status, $payload, $headers = array())
    {
        $headers['Content-Type'] = 'application/json';
        $headers['Cache-Control'] = 'no-store';
        // failures carry a code (AUTH_REQUIRED, REAUTH_PASSWORD_INVALID, ...) like other routes
        $body = HAXCMSApiMessageCodes::annotate($payload, $status);
        if (!empty($GLOBALS['HAXCMS_REAUTHENTICATION_TEST_CAPTURE'])) {
            return array('status' => $status, 'headers' => $headers, 'body' => $body);
        }
        http_response_code($status);
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
        print json_encode($body);
        exit;
    }
}
if (!function_exists('haxcmsReauthenticationSignedInUser')) {
    /**
     * The signed-in user of this request: array('user' => as request tokens
     * name them, 'raw' => as written in the access token), or the answer that
     * says why not.
     * Security (SEC-REAUTH): a real access token and that user's own request
     * token, both checked here whatever the route layer let through.
     */
    function haxcmsReauthenticationSignedInUser()
    {
        $haxcms = $GLOBALS['HAXCMS'];
        $user = HAXCMSReauthentication::bearerUser($haxcms);
        if ($user === '') {
            return array('refused' => haxcmsReauthenticationRespond(401, array(
                'status' => 401,
                'data' => array('message' => 'Authentication required'),
            )));
        }
        $userToken = (isset($_SERVER['HTTP_X_HAXCMS_USER_TOKEN']) && is_string($_SERVER['HTTP_X_HAXCMS_USER_TOKEN']))
            ? $_SERVER['HTTP_X_HAXCMS_USER_TOKEN']
            : '';
        if (!$haxcms->safeStringCompare($haxcms->getRequestToken($user), $userToken)) {
            return array('refused' => haxcmsReauthenticationRespond(403, array(
                'status' => 403,
                'data' => array('message' => 'Invalid X-HAXCMS-User-Token header'),
            )));
        }
        return array('user' => $user, 'raw' => $haxcms->getBearerTokenRawUserName());
    }
}

return function ($context) {
    $haxcms = $GLOBALS['HAXCMS'];
    // a deployment without the check answers exactly as SystemApiRouter does
    // for a route that does not exist, before setting any header of our own
    if (!HAXCMSReauthentication::isAvailable($haxcms)) {
        $unknown = array(
            'message' => 'Unknown system API route',
            'route' => $context->routeSuffix,
        );
        if (!empty($GLOBALS['HAXCMS_REAUTHENTICATION_TEST_CAPTURE'])) {
            return array('status' => 404, 'headers' => array(), 'body' => $unknown, 'unknownRoute' => true);
        }
        SiteRouteUtils::sendFormattedResponse(
            $unknown,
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
    $signedIn = haxcmsReauthenticationSignedInUser();
    if (isset($signedIn['refused'])) {
        return $signedIn['refused'];
    }
    $route = is_string($context->routeSuffix) ? trim($context->routeSuffix, '/') : '';
    if ($route === 'v1/session/assurance') {
        return haxcmsReauthenticationRespond(200, array(
            'status' => 200,
            'data' => array(
                // passkeys join this list in a later phase of haxtheweb/issues#3505
                'methods' => array('password'),
                'passkeyCount' => 0,
                'passkeysAvailable' => false,
                'expiresInSeconds' => HAXCMSReauthentication::NONCE_TTL_SECONDS,
            ),
        ));
    }
    $body = is_array($context->body) ? $context->body : null;
    if (
        $body === null ||
        ($body !== array() && array_keys($body) === range(0, count($body) - 1)) ||
        !isset($body['scope']) || !HAXCMSReauthentication::isScope($body['scope']) ||
        !isset($body['password']) || !is_string($body['password']) || $body['password'] === '' ||
        strlen($body['password']) > HAXCMSReauthentication::MAX_PASSWORD_BYTES
    ) {
        return haxcmsReauthenticationRespond(400, array(
            'status' => 400,
            'data' => array('message' => 'A scope and a password are required'),
        ));
    }
    // Security (SEC-REAUTH): the same limit, counted in the same place, as
    // session/login, so this is not a second way to guess a password.
    $name = $signedIn['raw'];
    $settings = $haxcms->getLoginRateLimitSettings();
    $nowMs = (int) floor(microtime(true) * 1000);
    if ($settings->enabled) {
        $retryAfterSeconds = intval($haxcms->loginThrottleRetryAfter($name, $nowMs));
        if ($retryAfterSeconds > 0) {
            return haxcmsReauthenticationRespond(429, array(
                'status' => 429,
                'data' => array('message' => 'Too many failed login attempts. Please try again later.'),
            ), array('Retry-After' => (string) $retryAfterSeconds));
        }
    }
    if (!$haxcms->testLogin($name, $body['password'], true)) {
        if ($settings->enabled) {
            $haxcms->loginThrottleRecordFailure($name, $nowMs);
        }
        return haxcmsReauthenticationRespond(401, array(
            'status' => 401,
            'data' => array('message' => 'That password is not correct'),
        ));
    }
    $haxcms->loginThrottleClear($name);
    return haxcmsReauthenticationRespond(200, array(
        'status' => 200,
        'data' => HAXCMSReauthentication::issue($haxcms, $signedIn['user'], $body['scope']),
    ));
};
