<?php
/**
 * Mail settings and sign-in links by email (haxtheweb/issues#3579, #3335):
 *   GET    configuration/mail
 *   PATCH  configuration/mail       { mailSettings }         system.mail
 *   DELETE configuration/mail                                system.mail
 *   POST   configuration/mail/test
 *   POST   session/magic-link/request  { username }          anonymous
 * The scope on the right is the fresh sign-in check the route asks for: who
 * sets the mail server decides where sign-in links go.
 * Parity with haxcms-nodejs src/systemRoutes/v1/routes/mail.js.
 */
// the shared helpers; the route it returns is not used here
include_once dirname(__FILE__) . '/account.php';

if (!function_exists('haxcmsMailTestAddress')) {
    // a test goes to the person's own confirmed address, or to the From
    // address; never to one named in the request
    function haxcmsMailTestAddress($name)
    {
        $account = HAXCMSAccountEmail::describe($GLOBALS['HAXCMS'], $name);
        if ($account['email'] !== '') {
            return $account['email'];
        }
        $settings = HAXCMSMail::readSettings($GLOBALS['HAXCMS']);
        return $settings['fromAddress'];
    }
}
if (!function_exists('haxcmsMailAnswer')) {
    function haxcmsMailAnswer($name)
    {
        return haxcmsAccountOk(array_merge(
            HAXCMSMail::describe($GLOBALS['HAXCMS']),
            array('testTo' => haxcmsMailTestAddress($name))
        ));
    }
}
if (!function_exists('haxcmsMailRequestLink')) {
    /**
     * Ask for a sign-in link.
     * Security (SEC-MAGICLINK): the answer is the same, and goes out before
     * anything is looked up, whether or not there is such an account; the
     * link itself is only ever in the message.
     */
    function haxcmsMailRequestLink($context)
    {
        $haxcms = $GLOBALS['HAXCMS'];
        if (!HAXCMSAccountEmail::canSendLinks($haxcms)) {
            return haxcmsReauthenticationUnknownRoute($context);
        }
        if (!$haxcms->isSameOriginRequest()) {
            return haxcmsReauthenticationFail(403, 'Cross-origin request denied');
        }
        $body = haxcmsReauthenticationBody($context->body);
        $username = isset($body['username']) ? $body['username'] : '';
        $answer = array(
            'status' => 202,
            'data' => array('message' => 'If that account has an email address, a link is on its way'),
        );
        if (!empty($GLOBALS['HAXCMS_REAUTHENTICATION_TEST_CAPTURE'])) {
            HAXCMSAccountEmail::sendLink($haxcms, $username);
            return haxcmsReauthenticationRespond(202, $answer);
        }
        ignore_user_abort(true);
        $text = json_encode($answer);
        http_response_code(202);
        header('Content-Type: application/json');
        header('Cache-Control: no-store');
        // the length and an open end let the browser finish while mail is sent
        header('Content-Encoding: none');
        header('Content-Length: ' . strlen($text));
        header('Connection: close');
        while (ob_get_level() > 0 && @ob_end_clean()) {
            continue;
        }
        print $text;
        flush();
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }
        try {
            HAXCMSAccountEmail::sendLink($haxcms, $username);
        }
        catch (Throwable $e) {
            error_log('HAXCMS: a sign-in link could not be sent');
        }
        exit;
    }
}
if (!function_exists('haxcmsMailSettings')) {
    function haxcmsMailSettings($method, $name, $body)
    {
        $haxcms = $GLOBALS['HAXCMS'];
        if ($method === 'GET') {
            return haxcmsMailAnswer($name);
        }
        $next = null;
        if ($method === 'PATCH') {
            $checked = HAXCMSMail::checkSettings(
                isset($body['mailSettings']) ? $body['mailSettings'] : null,
                HAXCMSMail::readSettings($haxcms),
                array_column(HAXCMSMail::transports(), 'id')
            );
            // said before the nonce is used up, so it can be corrected and
            // sent again
            if (isset($checked['field'])) {
                return haxcmsReauthenticationRespond(400, array(
                    'status' => 400,
                    'data' => array(
                        'message' => 'The mail setting ' . $checked['field'] . ' is not right',
                        'field' => $checked['field'],
                    ),
                ));
            }
            $next = $checked['settings'];
        }
        if (!HAXCMSReauthentication::check($haxcms, 'system.mail')) {
            return haxcmsReauthenticationRespond(403, HAXCMSReauthentication::requiredResponse('system.mail'));
        }
        if ($next === null) {
            HAXCMSMail::clearSettings($haxcms);
        }
        else {
            HAXCMSMail::saveSettings($haxcms, $next);
        }
        return haxcmsMailAnswer($name);
    }
}

return function ($context) {
    $route = is_string($context->routeSuffix) ? trim($context->routeSuffix, '/') : '';
    if ($route === 'v1/session/magic-link/request') {
        return haxcmsMailRequestLink($context);
    }
    return haxcmsAccountForSignedIn($context, function ($name, $body) use ($context, $route) {
        if ($route === 'v1/configuration/mail/test') {
            $to = haxcmsMailTestAddress($name);
            $sent = HAXCMSMail::send($GLOBALS['HAXCMS'], 'test', $to, array(), HAXCMSMail::requestLanguage());
            return $sent['ok'] ? haxcmsAccountOk(array('sentTo' => $to)) : haxcmsAccountMailFailure($sent['reason']);
        }
        return haxcmsMailSettings(strtoupper((string) $context->method), $name, $body);
    });
};
