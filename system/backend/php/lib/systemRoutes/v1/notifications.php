<?php
include_once dirname(__FILE__) . '/../../siteRoutes/SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../Notifications.php';
/**
 * Notifications for the workbench bell (haxtheweb/issues#3172):
 * GET v1/notifications            everything the bell lists
 * GET v1/notifications/whats-new  the newest release's What's New entries
 * GET v1/notifications/tips       the tip pool, with today's tip marked
 *
 * Sources and the item contract are in lib/Notifications.php.
 * Mirrors haxcms-nodejs src/systemRoutes/v1/routes/notifications.js.
 */
return function ($context) {
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/system/api';
    $send = function ($statusCode, $data) use ($context, $apiBasePath) {
        SiteRouteUtils::sendFormattedResponse(
            $data,
            array('statusCode' => $statusCode, 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $context->routeSuffix,
            $apiBasePath
        );
    };
    $route = isset($context->routeSuffix) && is_string($context->routeSuffix) ? $context->routeSuffix : '';
    $now = time();
    if (preg_match('#/whats-new$#', $route) === 1) {
        $send(200, Notifications::whatsNew());
        return;
    }
    if (preg_match('#/tips$#', $route) === 1) {
        $send(200, Notifications::tips($now));
        return;
    }
    $haxcms = $GLOBALS['HAXCMS'];
    $user = method_exists($haxcms, 'getActiveUserName') ? $haxcms->getActiveUserName() : '';
    $send(200, array('items' => Notifications::collect(array(
        'user' => is_string($user) ? $user : '',
        'now' => $now,
    ))));
};
