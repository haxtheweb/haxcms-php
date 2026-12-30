<?php
/**
 * A fresh sign-in check for sensitive actions (haxtheweb/issues#3505):
 *   GET  session/assurance       what proof this account can give
 *   POST session/reauthenticate/options  { scope } -> a passkey challenge
 *   POST session/reauthenticate  { scope } and one proof -> a nonce for it:
 *     password, assertion (a passkey's answer) or recovery: true
 * Parity with haxcms-nodejs src/systemRoutes/v1/routes/reauthentication.js.
 * Security (SEC-REAUTH): see HAXCMSReauthentication.php for the rules.
 */
include_once dirname(__FILE__) . '/../../HAXCMSReauthentication.php';
include_once dirname(__FILE__) . '/../../HAXCMSPasskeys.php';
include_once dirname(__FILE__) . '/../../HAXCMSAccountPassword.php';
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

if (!function_exists('haxcmsReauthenticationFail')) {
    function haxcmsReauthenticationFail($status, $message, $headers = array())
    {
        return haxcmsReauthenticationRespond($status, array(
            'status' => $status,
            'data' => array('message' => $message),
        ), $headers);
    }
}
if (!function_exists('haxcmsReauthenticationUnknownRoute')) {
    /**
     * A deployment without the check answers exactly as SystemApiRouter does
     * for a route that does not exist, before setting any header of our own.
     */
    function haxcmsReauthenticationUnknownRoute($context)
    {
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
}
if (!function_exists('haxcmsReauthenticationBody')) {
    /** The request body when it is a JSON object, else null. */
    function haxcmsReauthenticationBody($body)
    {
        return is_array($body) && ($body === array() || array_keys($body) !== range(0, count($body) - 1)) ? $body : null;
    }
}
if (!function_exists('haxcmsReauthenticationProof')) {
    /**
     * What proof this account can give right now, best first.
     * Security (SEC-REAUTH, SEC-ACCOUNT): once it has a passkey the password
     * is not among them, on any host.
     */
    function haxcmsReauthenticationProof($name)
    {
        $haxcms = $GLOBALS['HAXCMS'];
        $party = HAXCMSPasskeys::relyingParty($haxcms);
        $mine = HAXCMSPasskeys::listFor($haxcms, $name);
        $methods = array();
        if (HAXCMSReauthentication::recoveryUntil($haxcms, $name) > 0) {
            $methods[] = 'recovery';
        }
        foreach ($mine as $passkey) {
            if ($party !== null && $passkey['rpId'] === $party['rpId']) {
                $methods[] = 'passkey';
                break;
            }
        }
        if (count($mine) === 0) {
            $methods[] = 'password';
        }
        return array('methods' => $methods, 'mine' => $mine, 'party' => $party);
    }
}

return function ($context) {
    $haxcms = $GLOBALS['HAXCMS'];
    if (!HAXCMSReauthentication::isAvailable($haxcms)) {
        return haxcmsReauthenticationUnknownRoute($context);
    }
    $signedIn = haxcmsReauthenticationSignedInUser();
    if (isset($signedIn['refused'])) {
        return $signedIn['refused'];
    }
    $name = $signedIn['raw'];
    try {
        $proof = haxcmsReauthenticationProof($name);
    }
    catch (Exception $e) {
        // a store that can't be read must not read as "no passkeys"
        return haxcmsReauthenticationFail(500, 'Sign-in settings could not be read or saved');
    }
    $route = is_string($context->routeSuffix) ? trim($context->routeSuffix, '/') : '';
    if ($route === 'v1/session/assurance') {
        return haxcmsReauthenticationRespond(200, array(
            'status' => 200,
            'data' => array(
                'methods' => $proof['methods'],
                'passkeyCount' => count($proof['mine']),
                'passkeysAvailable' => $proof['party'] !== null,
                'passwordChangeable' => HAXCMSAccountPassword::isChangeable($haxcms, $name),
                'passwordMinLength' => HAXCMSAccountPassword::MIN_LENGTH,
                'expiresInSeconds' => HAXCMSReauthentication::NONCE_TTL_SECONDS,
            ),
        ));
    }
    $body = haxcmsReauthenticationBody($context->body);
    if ($body === null || !isset($body['scope']) || !HAXCMSReauthentication::isClientScope($body['scope'])) {
        return haxcmsReauthenticationFail(400, 'A scope and a password are required');
    }
    if ($route === 'v1/session/reauthenticate/options') {
        // what the browser needs to answer with a passkey for one scope
        if (!in_array('passkey', $proof['methods'], true)) {
            return haxcmsReauthenticationFail(404, 'No passkey for this address');
        }
        return haxcmsReauthenticationRespond(200, array(
            'status' => 200,
            'data' => HAXCMSPasskeys::verificationOptions($haxcms, $name, $proof['party'], $body['scope']),
        ));
    }
    $issued = function () use ($haxcms, $signedIn, $body) {
        return haxcmsReauthenticationRespond(200, array(
            'status' => 200,
            'data' => HAXCMSReauthentication::issue($haxcms, $signedIn['user'], $body['scope']),
        ));
    };
    if (isset($body['recovery']) && $body['recovery'] === true) {
        return in_array('recovery', $proof['methods'], true)
            ? $issued()
            : haxcmsReauthenticationFail(403, 'Sign in with a one-time link first');
    }
    if (isset($body['assertion']) && is_array($body['assertion'])) {
        try {
            $proven = $proof['party'] !== null &&
                HAXCMSPasskeys::verify($haxcms, $name, $proof['party'], $body['scope'], $body['assertion']);
        }
        catch (Exception $e) {
            return haxcmsReauthenticationFail(500, 'Sign-in settings could not be read or saved');
        }
        return $proven ? $issued() : haxcmsReauthenticationFail(401, 'That passkey was not accepted');
    }
    if (
        !isset($body['password']) || !is_string($body['password']) || $body['password'] === '' ||
        strlen($body['password']) > HAXCMSReauthentication::MAX_PASSWORD_BYTES
    ) {
        return haxcmsReauthenticationFail(400, 'A scope and a password are required');
    }
    // before the password is looked at, so this says nothing about it
    if (!in_array('password', $proof['methods'], true)) {
        return haxcmsReauthenticationFail(403, 'This account confirms with a passkey');
    }
    // Security (SEC-REAUTH): the same limit, counted in the same place, as
    // session/login, so this is not a second way to guess a password.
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
    return $issued();
};
