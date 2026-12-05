<?php
include_once dirname(__FILE__) . '/../../Operations.php';
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
/**
 * The site's trash (haxtheweb/issues#3466):
 *   GET    /x/api/v1/trash                    listTrash
 *   POST   /x/api/v1/trash/:trashId/restore   restoreTrashItem
 *   DELETE /x/api/v1/trash/:trashId           purgeTrashItem
 *   DELETE /x/api/v1/trash                    emptyTrash
 * Mirrors siteRoutes/v1/trash.js in haxcms-nodejs.
 */
return function ($context) {
    $siteName = '';
    if (isset($context->site->manifest->metadata->site->name)) {
        $siteName = (string) $context->site->manifest->metadata->site->name;
    }
    $siteToken = $context->getHeader('X-HAXCMS-Site-Token');
    if (!is_string($siteToken)) {
        $siteToken = '';
    }
    $trashId = (string) $context->getParam('trashId', '');
    $method = strtoupper((string) $context->method);
    $payload = array(
        'site' => array('name' => $siteName),
        'trash' => array('id' => $trashId),
        'site_token' => $siteToken,
    );
    $operations = new Operations();
    $operations->params = $payload;
    $operations->rawParams = $payload;
    if ($method === 'GET') {
        $result = $operations->listTrash();
    } else if ($method === 'POST' && $trashId !== '') {
        $result = $operations->restoreTrashItem();
    } else if ($method === 'DELETE' && $trashId !== '') {
        $result = $operations->purgeTrashItem();
    } else if ($method === 'DELETE') {
        $result = $operations->emptyTrash();
    } else {
        SiteRouteUtils::sendFormattedResponse(
            array('message' => 'Unsupported method for /v1/trash'),
            array('statusCode' => 405, 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $context->routeSuffix,
            $context->apiBasePath
        );
        return;
    }
    if (is_array($result) && isset($result['__failed'])) {
        SiteRouteUtils::sendFormattedResponse(
            array('message' => $result['__failed']['message']),
            array(
                'statusCode' => intval($result['__failed']['status']),
                'allowedFormats' => array('json'),
                'defaultFormat' => 'json',
            ),
            $context->routeSuffix,
            $context->apiBasePath
        );
        return;
    }
    SiteRouteUtils::sendFormattedResponse(
        $result,
        array(
            'statusCode' => 200,
            'allowedFormats' => array('json'),
            'defaultFormat' => 'json',
            'envelope' => false,
        ),
        $context->routeSuffix,
        $context->apiBasePath
    );
};
