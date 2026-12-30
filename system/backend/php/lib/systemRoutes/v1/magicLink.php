<?php
/**
 * session/magic-link — redeem a one-time sign-in link (haxtheweb/issues#2854).
 * Parity with haxcms-nodejs src/systemRoutes/v1/routes/magicLink.js.
 *
 * GET renders a confirmation page and never consumes the link, so link
 * scanners / chat unfurlers / prefetch cannot burn it. POST redeems it once,
 * sets the same haxcms_refresh_token cookie as a password login, then 303s to
 * the app root where session/connection-test finishes bootstrapping (or
 * returns {status, jwt} for JSON clients). Every failure is one generic 401.
 */
include_once dirname(__FILE__) . '/../../MagicLinkService.php';
include_once dirname(__FILE__) . '/../../HAXCMSReauthentication.php';
include_once dirname(__FILE__) . '/../../HAXCMSApiMessageCodes.php';

if (!function_exists('haxcmsMagicLinkEscape')) {
    function haxcmsMagicLinkEscape($value)
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
if (!function_exists('haxcmsMagicLinkSubmittedToken')) {
    function haxcmsMagicLinkSubmittedToken($context)
    {
        if (is_array($context->body) && isset($context->body['token']) && is_string($context->body['token']) && $context->body['token'] !== '') {
            return $context->body['token'];
        }
        // HTML form posts are urlencoded; HAXCMS overwrites $_POST with a JSON
        // decode of php://input, so parse the raw body ourselves.
        if (isset($context->rawBody) && is_string($context->rawBody) && $context->rawBody !== '') {
            $form = array();
            parse_str($context->rawBody, $form);
            if (isset($form['token']) && is_string($form['token']) && $form['token'] !== '') {
                return $form['token'];
            }
        }
        if (isset($_GET['token']) && is_string($_GET['token'])) {
            return $_GET['token'];
        }
        return '';
    }
}
if (!function_exists('haxcmsMagicLinkWantsJson')) {
    function haxcmsMagicLinkWantsJson()
    {
        $accept = isset($_SERVER['HTTP_ACCEPT']) ? (string) $_SERVER['HTTP_ACCEPT'] : '';
        $contentType = isset($_SERVER['CONTENT_TYPE']) ? (string) $_SERVER['CONTENT_TYPE'] : '';
        return strpos($accept, 'application/json') !== false || strpos($contentType, 'application/json') !== false;
    }
}
if (!function_exists('haxcmsMagicLinkAppRoot')) {
    // the app root is whatever prefixes /system/api — keeps HAXiam tenant
    // prefixes (/<user>/system/api/v1) pointing back at that tenant
    function haxcmsMagicLinkAppRoot($context)
    {
        $apiBase = isset($context->apiBasePath) && is_string($context->apiBasePath) ? $context->apiBasePath : '';
        $root = preg_replace('/\/system\/api(?:\/v1)?\/?$/', '', $apiBase);
        if (!is_string($root) || $root === $apiBase) {
            $root = isset($GLOBALS['HAXCMS']->basePath) ? rtrim((string) $GLOBALS['HAXCMS']->basePath, '/') : '';
        }
        // Security (SEC-HEADERS, SEC-MAGICLINK): only ever redirect to a same-host path: a single leading slash, no
        // backslashes or control characters (`/\evil.com` and `//evil.com`
        // would be read by browsers as another host)
        if ($root !== '' && !preg_match('/^\/[^\/\\\\\x00-\x1f][^\\\\\x00-\x1f]*$/', $root)) {
            $root = '';
        }
        return $root . '/';
    }
}
if (!function_exists('haxcmsMagicLinkPage')) {
    function haxcmsMagicLinkPage($title, $bodyHtml)
    {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8">' .
            '<meta name="viewport" content="width=device-width, initial-scale=1">' .
            '<meta name="robots" content="noindex, nofollow">' .
            '<title>' . haxcmsMagicLinkEscape($title) . '</title>' .
            '<style>' .
            'body{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;margin:0;min-height:100vh;display:grid;place-items:center;background:#f5f7fa;color:#1e1e1e}' .
            '@media (prefers-color-scheme:dark){body{background:#1e1e1e;color:#f5f7fa}main{background:#262626!important}}' .
            'main{background:#fff;padding:2rem;border-radius:8px;max-width:28rem;margin:1rem;box-shadow:0 2px 8px rgba(0,0,0,.15)}' .
            'h1{font-size:1.5rem;margin:0 0 1rem}p{line-height:1.5}' .
            'button,a.button{font:inherit;font-weight:700;padding:.75rem 1.5rem;border:0;border-radius:4px;background:#001e44;color:#fff;cursor:pointer;text-decoration:none;display:inline-block}' .
            'button:focus-visible,a.button:focus-visible{outline:3px solid #009cde;outline-offset:2px}' .
            '</style></head><body><main>' . $bodyHtml . '</main></body></html>';
    }
}
if (!function_exists('haxcmsMagicLinkRespond')) {
    /**
     * Emit a response and stop. Returns the response instead when
     * $GLOBALS['HAXCMS_MAGIC_LINK_TEST_CAPTURE'] is set, so unit tests can
     * inspect it without exit().
     */
    function haxcmsMagicLinkRespond($status, $headers, $body)
    {
        $headers['Cache-Control'] = 'no-store';
        // Security (SEC-HEADERS, SEC-MAGICLINK): keep the token out of Referer headers sent to other sites. Must not
        // be no-referrer: that makes browsers post the confirm form with
        // Origin: null, which the same-origin check (correctly) rejects.
        $headers['Referrer-Policy'] = 'same-origin';
        if (!empty($GLOBALS['HAXCMS_MAGIC_LINK_TEST_CAPTURE'])) {
            return array('status' => $status, 'headers' => $headers, 'body' => $body);
        }
        http_response_code($status);
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
        print $body;
        exit;
    }
}
if (!function_exists('haxcmsMagicLinkJson')) {
    // JSON bodies go through HAXCMSApiMessageCodes so failures carry a code
    // (AUTH_TOKEN_INVALID, AUTH_RATE_LIMITED, ...) like other routes
    function haxcmsMagicLinkJson($status, $payload)
    {
        return haxcmsMagicLinkRespond($status, array('Content-Type' => 'application/json'), json_encode(
            HAXCMSApiMessageCodes::annotate($payload, $status)
        ));
    }
}
if (!function_exists('haxcmsMagicLinkFailure')) {
    /**
     * $failure = array('page' => friendly sentence for the HTML page,
     *                  'api' => registry message so JSON clients get a code)
     */
    function haxcmsMagicLinkFailure($context, $status, $failure)
    {
        // Security (SEC-SESSION, SEC-MAGICLINK): leave any existing session alone; clearing the refresh cookie here
        // would let a cross-site link to this URL sign people out
        if (haxcmsMagicLinkWantsJson()) {
            return haxcmsMagicLinkJson($status, array(
                'status' => $status,
                'data' => array('message' => $failure['api']),
            ));
        }
        return haxcmsMagicLinkRespond($status, array('Content-Type' => 'text/html; charset=utf-8'), haxcmsMagicLinkPage(
            'Sign-in link not valid',
            '<h1>Sign-in link not valid</h1><p>' . haxcmsMagicLinkEscape($failure['page']) . '</p>' .
            '<p><a class="button" href="' . haxcmsMagicLinkEscape(haxcmsMagicLinkAppRoot($context)) . '">Go to site</a></p>'
        ));
    }
}
if (!function_exists('haxcmsMagicLinkRateKey')) {
    // Security (SEC-RATELIMIT, SEC-MAGICLINK): buckets are client IP + the link's (non-secret) selector, apart from
    // password-login buckets: junk requests (or many users behind one proxy
    // IP) can't lock out everyone else's links, and guessing a link is
    // infeasible anyway (256-bit verifier)
    function haxcmsMagicLinkRateKey($token)
    {
        $selector = MagicLinkService::getTokenSelector($token);
        $ip = method_exists($GLOBALS['HAXCMS'], 'resolveClientIP')
            ? $GLOBALS['HAXCMS']->resolveClientIP()
            : (isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown');
        return 'magic-link-rate:' . sha1((string) $ip . '|' . ($selector !== '' ? $selector : 'malformed'));
    }
}

return function ($context) {
    // Security (SEC-MAGICLINK): when the feature is off (e.g. HAXiam behind
    // OAuth/SSO) the endpoint must be indistinguishable from a route that
    // doesn't exist, so answer exactly as SystemApiRouter does for an unknown
    // route, before setting any header of our own.
    if (!MagicLinkService::isEnabled($GLOBALS['HAXCMS'])) {
        $unknown = array(
            'message' => 'Unknown system API route',
            'route' => $context->routeSuffix,
        );
        if (!empty($GLOBALS['HAXCMS_MAGIC_LINK_TEST_CAPTURE'])) {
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
    $generic = array(
        'page' => 'This sign-in link is invalid or has expired. Generate a new one and try again.',
        'api' => 'Invalid or expired token',
    );
    $token = haxcmsMagicLinkSubmittedToken($context);
    if (strtoupper($context->method) === 'GET') {
        if (!MagicLinkService::isWellFormedToken($token)) {
            return haxcmsMagicLinkFailure($context, 400, $generic);
        }
        if (haxcmsMagicLinkWantsJson()) {
            // METHOD_NOT_ALLOWED: JSON clients complete sign-in with POST
            return haxcmsMagicLinkJson(405, array(
                'status' => 405,
                'data' => array('message' => 'Method not allowed'),
            ));
        }
        return haxcmsMagicLinkRespond(200, array('Content-Type' => 'text/html; charset=utf-8'), haxcmsMagicLinkPage(
            'Sign in to HAXcms',
            '<h1>Sign in to HAXcms</h1>' .
            '<p>This one-time link signs you in. It stops working once used or when it expires.</p>' .
            '<form method="post"><input type="hidden" name="token" value="' . haxcmsMagicLinkEscape($token) . '">' .
            '<button type="submit">Sign in</button></form>'
        ));
    }
    // POST
    // Security (SEC-SESSION, SEC-MAGICLINK): shared with session/refresh and connection-test: Sec-Fetch-Site plus
    // Origin/Referer host (scheme deliberately not compared, see HAXCMS.php)
    if (!$GLOBALS['HAXCMS']->isSameOriginRequest()) {
        return haxcmsMagicLinkFailure($context, 403, array(
            'page' => 'Cross-origin request denied',
            'api' => 'Cross-origin request denied',
        ));
    }
    $settings = $GLOBALS['HAXCMS']->getLoginRateLimitSettings();
    $nowMs = intval(round(microtime(true) * 1000));
    // Security (SEC-RATELIMIT): the same store as the login throttle (HAXcms
    // cache, else APCu); with neither, each failed redemption waits the login
    // throttle's fixed delay instead of going unthrottled
    $throttleBackend = $GLOBALS['HAXCMS']->loginThrottleBackend();
    $rateKey = haxcmsMagicLinkRateKey($token);
    $entry = $throttleBackend !== 'none' ? $GLOBALS['HAXCMS']->loginThrottleRead($rateKey) : null;
    if (!is_array($entry) || ($nowMs - intval($entry['firstAttempt'])) > intval($settings->windowMs)) {
        $entry = array(
            'firstAttempt' => $nowMs,
            'failedAttempts' => 0,
            'blockedUntil' => is_array($entry) && intval($entry['blockedUntil']) > $nowMs ? intval($entry['blockedUntil']) : 0,
        );
    }
    if ($settings->enabled && intval($entry['blockedUntil']) > $nowMs) {
        header('Retry-After: ' . intval(ceil((intval($entry['blockedUntil']) - $nowMs) / 1000)));
        return haxcmsMagicLinkFailure($context, 429, array(
            'page' => 'Too many failed sign-in attempts. Please try again later.',
            'api' => 'Too many failed login attempts. Please try again later.',
        ));
    }
    try {
        $result = MagicLinkService::consume($GLOBALS['HAXCMS'], $token, $nowMs);
    }
    catch (RuntimeException $e) {
        // store can't be locked or written: fail closed, not an attempt
        return haxcmsMagicLinkFailure($context, 503, $generic);
    }
    if (!$result['ok']) {
        if ($settings->enabled && $throttleBackend === 'none') {
            if (intval(HAXCMS::$loginThrottleFallbackSleepUs) > 0) {
                usleep(intval(HAXCMS::$loginThrottleFallbackSleepUs));
            }
        }
        else if ($settings->enabled) {
            // Security (SEC-RATELIMIT): count from the entry as it is stored
            // now, in one step, so failed redemptions that arrive together
            // are each counted (the entry read above is only for the check)
            $GLOBALS['HAXCMS']->loginThrottleUpdate(
                $rateKey,
                intval(ceil((intval($settings->windowMs) + intval($settings->blockMs)) / 1000)) + 60,
                function ($stored) use ($nowMs, $settings) {
                    if (!is_array($stored) || ($nowMs - intval($stored['firstAttempt'])) > intval($settings->windowMs)) {
                        $stored = array(
                            'firstAttempt' => $nowMs,
                            'failedAttempts' => 0,
                            'blockedUntil' => is_array($stored) && intval($stored['blockedUntil']) > $nowMs ? intval($stored['blockedUntil']) : 0,
                        );
                    }
                    $stored['failedAttempts'] = intval($stored['failedAttempts']) + 1;
                    if ($stored['failedAttempts'] >= intval($settings->maxAttempts)) {
                        $stored['blockedUntil'] = $nowMs + intval($settings->blockMs);
                        $stored['failedAttempts'] = 0;
                        $stored['firstAttempt'] = $nowMs;
                    }
                    return $stored;
                }
            );
        }
        return haxcmsMagicLinkFailure($context, 401, $generic);
    }
    if ($throttleBackend !== 'none') {
        $GLOBALS['HAXCMS']->loginThrottleDelete($rateKey);
    }
    $refreshToken = $GLOBALS['HAXCMS']->getRefreshToken($result['user']);
    $GLOBALS['HAXCMS']->setRefreshTokenCookie($refreshToken);
    // Security (SEC-REAUTH): this session may set a new password or change its
    // passkeys for a while without the old ones (haxtheweb/issues#3505)
    HAXCMSReauthentication::startRecovery($GLOBALS['HAXCMS'], $refreshToken, $nowMs);
    if (haxcmsMagicLinkWantsJson()) {
        // same response shape as session/login: JWT plus request tokens
        $body = is_array($context->body) ? $context->body : array();
        return haxcmsMagicLinkJson(200, array_merge(
            array(
                'status' => 200,
                'jwt' => $GLOBALS['HAXCMS']->getJWT($result['user']),
            ),
            $GLOBALS['HAXCMS']->getSessionRequestTokens(
                $GLOBALS['HAXCMS']->generateMachineName($result['user']),
                $body
            )
        ));
    }
    return haxcmsMagicLinkRespond(303, array('Location' => haxcmsMagicLinkAppRoot($context)), '');
};
