<?php
/**
 * The scheduled jobs (haxtheweb/issues#3581), for whoever runs this HAXcms:
 *   GET  configuration/schedules            every job, when it ran and is due
 *   POST configuration/schedules/run { job } run that one now
 * The access and user tokens, and that it is the superUser, are checked before
 * this runs (SystemApiSecurity). Not on HAXiam, where jobs belong to the
 * instance. Parity with haxcms-nodejs src/systemRoutes/v1/routes/schedules.js.
 */
// the shared helpers; the route it returns is not used here
include_once dirname(__FILE__) . '/reauthentication.php';
include_once dirname(__FILE__) . '/../../HAXCMSScheduler.php';

if (!function_exists('haxcmsSchedulesAnswer')) {
    function haxcmsSchedulesAnswer($extra = array())
    {
        // what plugins and their jobs are called in: the first Accept-Language
        $header = isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) && is_string($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? $_SERVER['HTTP_ACCEPT_LANGUAGE'] : 'en';
        $lang = trim(preg_split('/[,;]/', $header)[0]);
        return haxcmsReauthenticationRespond(200, array(
            'status' => 200,
            'data' => HAXCMSScheduler::describe($GLOBALS['HAXCMS'], $lang) + $extra,
        ));
    }
}

return function ($context) {
    $haxcms = $GLOBALS['HAXCMS'];
    if (MagicLinkService::isHaxiamDeployment($haxcms)) {
        return haxcmsReauthenticationUnknownRoute($context);
    }
    if (strtoupper((string) $context->method) !== 'POST') {
        return haxcmsSchedulesAnswer();
    }
    $body = haxcmsReauthenticationBody($context->body);
    $job = isset($body['job']) && is_string($body['job']) ? $body['job'] : '';
    // closing the page does not end a job halfway
    ignore_user_abort(true);
    $result = $job === '' ? array('busy' => false, 'unknown' => true) : HAXCMSScheduler::runDue($haxcms, array('only' => $job));
    if ($result['busy']) {
        return haxcmsReauthenticationFail(409, 'Another scheduled job is running. Try again in a minute');
    }
    if (!empty($result['unknown'])) {
        return haxcmsReauthenticationFail(404, 'Scheduled job not found');
    }
    if ($result['left'] > 0) {
        return haxcmsReauthenticationFail(409, 'This site is busy saving another change; try again');
    }
    return haxcmsSchedulesAnswer(array(
        'outcome' => count($result['ran']) > 0 ? 'ran' : (count($result['failed']) > 0 ? 'failed' : 'skipped'),
    ));
};
