<?php
/**
 * /x/api/v1/entities/{type} and /x/api/v1/entities/{type}/{key}: read and
 * write the records of a jos.index type (regions, templates) for this site
 * (haxtheweb/issues#3055). Every answer comes from EntityRecordsRequest,
 * which the conformance cases (routes.json) also run. Writes are
 * authenticated-site at the route gate (site-spec.yaml). Reads are open at
 * the gate: a signed-in caller must still send a valid site token for this
 * site (the same check /x/api/v1/entities makes), and anyone else reads as
 * "anonymous", which EntityRecordsRequest limits to site scope
 * (haxtheweb/issues#3408: a live server never serves _config as files).
 * Mirrors haxcms-nodejs src/siteRoutes/v1/entityRecords.js.
 */
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../EntityRegistry.php';
include_once dirname(__FILE__) . '/../../EntityRecordsRequest.php';
include_once dirname(__FILE__) . '/../../StorageResolver.php';
include_once dirname(__FILE__) . '/../../plugins/HAXCMSPluginSaves.php';
return function ($context) {
    $site = isset($context->site) ? $context->site : null;
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/x/api';
    $routeSuffix = is_string($context->routeSuffix) ? $context->routeSuffix : '';
    if (!isset($site) || !isset($site->manifest) || StorageResolver::siteDirectoryOf($site) === '') {
        SiteRouteUtils::sendFormattedResponse(
            array('message' => 'Unable to resolve site context for this request'),
            array('statusCode' => 404, 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $routeSuffix,
            $apiBasePath
        );
        return;
    }
    $method = strtoupper((string) $context->method);
    $caller = 'site';
    if ($method === 'GET') {
        $access = SiteRouteUtils::entityReadAccess($context, $site);
        if ($access['status'] !== 0) {
            SiteRouteUtils::sendFormattedResponse(
                array('message' => $access['message']),
                array('statusCode' => $access['status'], 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
                $routeSuffix,
                $apiBasePath
            );
            return;
        }
        $caller = $access['full'] ? 'site' : 'anonymous';
    }
    $registry = new EntityRegistry($site);
    $type = (string) $context->getParam('type', '');
    $key = $context->getParam('key', null);
    // the body decoded without associative arrays, so an object is a
    // stdClass and a list is an array (EntityRecordsRequest tells them apart)
    $body = null;
    if ($method === 'POST' || $method === 'PUT') {
        $raw = $context->getRawBody();
        $body = $raw === '' ? null : json_decode($raw);
    }
    $result = EntityRecordsRequest::answer(
        $registry->getDefinition($type),
        array(
            'method' => $method,
            'key' => is_string($key) ? $key : null,
            'query' => $_GET,
            'body' => $body,
            'caller' => $caller,
        ),
        // HAXiam's user scope is one folder for every user until it resolves
        // per user (haxtheweb/issues#2479)
        array(
            'site' => $site,
            'recordSave' => HAXCMSPluginSaves::recordSaveFor($site),
            'sharedUserScope' => isset($GLOBALS['HAXCMS']) && is_object($GLOBALS['HAXCMS']) &&
                isset($GLOBALS['HAXCMS']->config->iam) && $GLOBALS['HAXCMS']->config->iam ? true : false,
        )
    );
    if (isset($result['retryAfter']) && PHP_SAPI !== 'cli' && !headers_sent()) {
        header('Retry-After: ' . intval($result['retryAfter']));
    }
    SiteRouteUtils::sendFormattedResponse(
        $result['data'],
        array('statusCode' => $result['status'], 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
        $routeSuffix,
        $apiBasePath
    );
};
