<?php
include_once dirname(__FILE__) . '/../../siteRoutes/SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../SiteAddress.php';
/**
 * A site's address (haxtheweb/issues#3548); the rules are in
 * lib/SiteAddress.php.
 * GET v1/sites/:siteName/rename?newName= says what a rename would do and
 * changes nothing; POST v1/sites/:siteName/rename { newName, redirect? } does
 * it. Mirrors haxcms-nodejs src/systemRoutes/v1/routes/renameSite.js.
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
    $haxcms = $GLOBALS['HAXCMS'];
    $siteName = isset($context->params['siteName']) ? $context->params['siteName'] : '';
    // Security (SEC-ROUTE): object-level authorization before anything else;
    // the site is only ever the one in the path, never one named in the body
    if (!$haxcms->userCanAccessSite($siteName)) {
        $send(403, array('message' => 'Access denied to site'));
        return;
    }
    try {
        if (!SiteAddress::isRenameEnabled($haxcms)) {
            throw new SiteAddressException('disabled');
        }
        $site = $haxcms->loadSite($siteName);
        if ($context->method === 'GET') {
            $newName = isset($_GET['newName']) && is_string($_GET['newName']) ? $_GET['newName'] : '';
            $send(200, SiteAddress::checkRename($haxcms, $site, $newName));
            return;
        }
        $body = is_array($context->body) ? $context->body : array();
        $result = SiteAddress::rename($haxcms, $site, isset($body['newName']) ? $body['newName'] : '', array(
            'redirect' => !isset($body['redirect']) || $body['redirect'] !== false,
        ));
        $send(200, array(
            'name' => $result['name'],
            'previousName' => $result['previousName'],
            'location' => $haxcms->basePath . $haxcms->sitesDirectory . '/' . $result['name'] . '/',
            'redirect' => $result['redirect'],
            'notices' => $result['notices'],
            'detail' => 'Site address changed',
        ));
    } catch (SiteAddressException $e) {
        if ($e->problem === 'busy' && PHP_SAPI !== 'cli' && !headers_sent()) {
            header('Retry-After: ' . SiteWriteLock::RETRY_AFTER_SECONDS);
        }
        $send($e->status, array(
            'message' => $e->getMessage(),
            'problem' => $e->problem,
            // a coded 403 is final: front ends do not try to sign in again on it
            'code' => 'SITE_ADDRESS_' . strtoupper(str_replace('-', '_', $e->problem)),
        ));
    }
};
