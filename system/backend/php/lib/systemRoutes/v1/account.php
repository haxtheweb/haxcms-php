<?php
/**
 * The signed-in account's own password and passkeys (haxtheweb/issues#3505):
 *   POST   user/password           { newPassword }           user.password
 *   GET    user/passkeys
 *   POST   user/passkeys/options   start a new one           user.passkeys
 *   POST   user/passkeys           { name, credential }
 *   PATCH  user/passkeys/:id       { name }
 *   DELETE user/passkeys/:id                                 user.passkeys
 *   GET    user/email
 *   POST   user/email              { email }: sends a code   user.email
 *   POST   user/email/verify       { code }
 *   DELETE user/email                                        user.email
 * The scope on the right is the fresh sign-in check the route asks for.
 * Keeping a new passkey asks for none of its own: it answers a challenge that
 * was only handed out after one, and the prompt can take longer than a nonce.
 * Parity with haxcms-nodejs src/systemRoutes/v1/routes/account.js.
 */
// the shared helpers; the route it returns is not used here
include_once dirname(__FILE__) . '/reauthentication.php';
include_once dirname(__FILE__) . '/../../HAXCMSAccountEmail.php';

if (!function_exists('haxcmsAccountOk')) {
    function haxcmsAccountOk($data, $extra = array())
    {
        return haxcmsReauthenticationRespond(200, array_merge(array('status' => 200, 'data' => $data), $extra));
    }
}
if (!function_exists('haxcmsAccountListed')) {
    function haxcmsAccountListed($name)
    {
        $party = HAXCMSPasskeys::relyingParty($GLOBALS['HAXCMS']);
        $listed = array();
        foreach (HAXCMSPasskeys::listFor($GLOBALS['HAXCMS'], $name) as $passkey) {
            $listed[] = HAXCMSPasskeys::describe($passkey, $party === null ? '' : $party['rpId']);
        }
        return array('passkeys' => $listed);
    }
}
if (!function_exists('haxcmsAccountChangePassword')) {
    function haxcmsAccountChangePassword($name, $body)
    {
        $haxcms = $GLOBALS['HAXCMS'];
        if (!HAXCMSAccountPassword::isChangeable($haxcms, $name)) {
            return haxcmsReauthenticationFail(409, 'This password is set outside of HAXcms');
        }
        // said before the nonce is used up, so it can be corrected and sent again
        $problem = HAXCMSAccountPassword::problemWith(isset($body['newPassword']) ? $body['newPassword'] : null);
        if ($problem !== '') {
            return haxcmsReauthenticationFail(400, $problem === 'short'
                ? 'A new password needs at least 12 characters'
                : "That new password can't be used");
        }
        $recovery = HAXCMSReauthentication::recoveryUntil($haxcms, $name);
        if (!HAXCMSReauthentication::check($haxcms, 'user.password')) {
            return haxcmsReauthenticationRespond(403, HAXCMSReauthentication::requiredResponse('user.password'));
        }
        HAXCMSAccountPassword::change($haxcms, $name, $body['newPassword']);
        // Security (SEC-ACCOUNT, SEC-SESSION): sign out everywhere, drop unused
        // one-time links, and give only this browser a new session
        $haxcms->revokeAllRefreshSessions($name);
        try {
            MagicLinkService::revoke($haxcms, $name);
        }
        catch (Exception $e) {
            // best-effort: links expire on their own
        }
        $refreshToken = $haxcms->getRefreshToken($name);
        if ($recovery > 0) {
            HAXCMSReauthentication::startRecovery($haxcms, $refreshToken, null, $recovery);
        }
        if (empty($GLOBALS['HAXCMS_REAUTHENTICATION_TEST_CAPTURE'])) {
            $haxcms->setRefreshTokenCookie($refreshToken);
        }
        else {
            $GLOBALS['HAXCMS_REAUTHENTICATION_TEST_COOKIE'] = $refreshToken;
        }
        return haxcmsAccountOk(array('changed' => true), array('jwt' => $haxcms->getJWT($name)));
    }
}
if (!function_exists('haxcmsAccountPasskeys')) {
    /** @param string $id what follows user/passkeys/ in the address, or '' */
    function haxcmsAccountPasskeys($method, $id, $name, $body)
    {
        $haxcms = $GLOBALS['HAXCMS'];
        $party = HAXCMSPasskeys::relyingParty($haxcms);
        if ($method === 'GET') {
            return haxcmsAccountOk(haxcmsAccountListed($name));
        }
        if ($method === 'POST' && $id === 'options') {
            if ($party === null) {
                return haxcmsReauthenticationFail(409, 'Passkeys need a domain name, not an IP address');
            }
            if (!HAXCMSReauthentication::check($haxcms, 'user.passkeys')) {
                return haxcmsReauthenticationRespond(403, HAXCMSReauthentication::requiredResponse('user.passkeys'));
            }
            return haxcmsAccountOk(HAXCMSPasskeys::registrationOptions($haxcms, $name, $party));
        }
        if ($method === 'POST') {
            $outcome = $party === null
                ? array('ok' => false, 'reason' => 'invalid')
                : HAXCMSPasskeys::register(
                    $haxcms,
                    $name,
                    $party,
                    isset($body['credential']) ? $body['credential'] : null,
                    isset($body['name']) ? $body['name'] : ''
                );
            if (!$outcome['ok']) {
                if ($outcome['reason'] === 'exists') {
                    return haxcmsReauthenticationFail(409, 'That passkey is already added');
                }
                if ($outcome['reason'] === 'limit') {
                    return haxcmsReauthenticationFail(409, 'This account has the most passkeys it can have');
                }
                return haxcmsReauthenticationFail(400, 'That passkey could not be added');
            }
            return haxcmsAccountOk(array('passkey' => HAXCMSPasskeys::describe($outcome['passkey'], $party['rpId'])));
        }
        if ($method === 'PATCH') {
            $newName = HAXCMSPasskeys::cleanName(isset($body['name']) ? $body['name'] : '');
            if ($newName === '') {
                return haxcmsReauthenticationFail(400, 'A passkey needs a name');
            }
            $kept = HAXCMSPasskeys::rename($haxcms, $name, $id, $newName);
            return $kept !== null
                ? haxcmsAccountOk(array('passkey' => HAXCMSPasskeys::describe($kept, $party === null ? '' : $party['rpId'])))
                : haxcmsReauthenticationFail(404, 'That passkey was not found');
        }
        // DELETE
        if (!HAXCMSReauthentication::check($haxcms, 'user.passkeys')) {
            return haxcmsReauthenticationRespond(403, HAXCMSReauthentication::requiredResponse('user.passkeys'));
        }
        return HAXCMSPasskeys::remove($haxcms, $name, $id)
            ? haxcmsAccountOk(haxcmsAccountListed($name))
            : haxcmsReauthenticationFail(404, 'That passkey was not found');
    }
}

if (!function_exists('haxcmsAccountMailFailure')) {
    function haxcmsAccountMailFailure($reason)
    {
        $failures = array(
            'off' => array(409, 'Mail is not set up'),
            'recipient' => array(400, 'That is not an email address'),
            'limit' => array(429, 'Too many messages were sent. Try again later'),
            'auth' => array(502, 'The mail server refused the user name or password'),
            'tls' => array(502, 'The mail server could not be reached over a secure connection'),
            'refused' => array(502, 'The mail server refused the message'),
            'connect' => array(502, 'The mail server could not be reached'),
            'service' => array(502, 'The plugin that sends mail could not send it'),
        );
        $failure = isset($failures[$reason]) ? $failures[$reason] : $failures['connect'];
        return haxcmsReauthenticationFail($failure[0], $failure[1]);
    }
}
if (!function_exists('haxcmsAccountEmail')) {
    function haxcmsAccountEmail($route, $method, $name, $body)
    {
        $haxcms = $GLOBALS['HAXCMS'];
        $answer = function () use ($haxcms, $name) {
            return haxcmsAccountOk(array_merge(
                HAXCMSAccountEmail::describe($haxcms, $name),
                array('mailReady' => HAXCMSMail::isAvailable($haxcms))
            ));
        };
        if ($method === 'GET') {
            return $answer();
        }
        if ($route === 'v1/user/email/verify') {
            $code = isset($body['code']) && is_string($body['code']) ? preg_replace('/\s+/', '', $body['code']) : '';
            return HAXCMSAccountEmail::confirm($haxcms, $name, $code)
                ? $answer()
                : haxcmsReauthenticationFail(400, 'That code is not correct or has expired');
        }
        $email = '';
        if ($method === 'POST') {
            if (!HAXCMSMail::isAvailable($haxcms)) {
                return haxcmsAccountMailFailure('off');
            }
            $email = isset($body['email']) && is_string($body['email']) ? trim($body['email']) : '';
            if (!HAXCMSMail::isEmail($email)) {
                return haxcmsAccountMailFailure('recipient');
            }
        }
        if (!HAXCMSReauthentication::check($haxcms, 'user.email')) {
            return haxcmsReauthenticationRespond(403, HAXCMSReauthentication::requiredResponse('user.email'));
        }
        if ($method === 'DELETE') {
            HAXCMSAccountEmail::remove($haxcms, $name);
            return $answer();
        }
        $sent = HAXCMSAccountEmail::start($haxcms, $name, $email);
        return $sent['ok'] ? $answer() : haxcmsAccountMailFailure($sent['reason']);
    }
}
if (!function_exists('haxcmsAccountForSignedIn')) {
    /** Runs $fn($name, $body) for a real account, else answers why not. */
    function haxcmsAccountForSignedIn($context, $fn)
    {
        if (!HAXCMSReauthentication::isAvailable($GLOBALS['HAXCMS'])) {
            return haxcmsReauthenticationUnknownRoute($context);
        }
        $signedIn = haxcmsReauthenticationSignedInUser();
        if (isset($signedIn['refused'])) {
            return $signedIn['refused'];
        }
        $body = haxcmsReauthenticationBody($context->body);
        try {
            return $fn($signedIn['raw'], $body === null ? array() : $body);
        }
        catch (Exception $e) {
            return haxcmsReauthenticationFail(500, 'Sign-in settings could not be read or saved');
        }
    }
}

return function ($context) {
    return haxcmsAccountForSignedIn($context, function ($name, $body) use ($context) {
        $route = is_string($context->routeSuffix) ? trim($context->routeSuffix, '/') : '';
        $method = strtoupper((string) $context->method);
        if ($route === 'v1/user/password') {
            return haxcmsAccountChangePassword($name, $body);
        }
        if (strpos($route, 'v1/user/email') === 0) {
            return haxcmsAccountEmail($route, $method, $name, $body);
        }
        $id = (string) substr($route, strlen('v1/user/passkeys/'));
        return haxcmsAccountPasskeys($method, $id, $name, $body);
    });
};
