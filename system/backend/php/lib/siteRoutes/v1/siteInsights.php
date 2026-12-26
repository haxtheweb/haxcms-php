<?php
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../InsightsStore.php';
include_once dirname(__FILE__) . '/../../LinkRecord.php';
/**
 * What Reports keeps for a site (haxtheweb/issues#3574):
 *   GET   x/api/v1/site/insights
 *   PATCH x/api/v1/site/insights        { settings: { <name>: number | null } }
 *   POST  x/api/v1/site/insights/scans  { totals: { pages, words, ... } }
 * Private: every route is authenticated-site at the route gate
 * (site-spec.yaml), and the record lives in siteData, never in the site
 * folder. See lib/InsightsStore.php. Mirrors haxcms-nodejs
 * src/siteRoutes/v1/insights.js.
 */
return function ($context) {
    $site = isset($context->site) ? $context->site : null;
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/x/api';
    $send = function ($statusCode, $data) use ($context, $apiBasePath) {
        SiteRouteUtils::sendFormattedResponse(
            $data,
            array(
                'statusCode' => $statusCode,
                'allowedFormats' => array('json'),
                'defaultFormat' => 'json',
            ),
            $context->routeSuffix,
            $apiBasePath
        );
    };
    $answer = function ($record) use ($send) {
        $send(200, array('settings' => (object) $record['settings'], 'scans' => $record['scans']));
    };
    $manifest = (isset($site) && isset($site->manifest)) ? $site->manifest : null;
    if (!$manifest || !isset($manifest->id) || $manifest->id === '') {
        $send(404, array('message' => 'Unable to resolve site context for /x/api/v1/site/insights'));
        return;
    }
    $configDirectory = isset($GLOBALS['HAXCMS']) && isset($GLOBALS['HAXCMS']->configDirectory) ? $GLOBALS['HAXCMS']->configDirectory : '';
    if (InsightsStore::recordPath($configDirectory, $manifest->id) === null) {
        $send(400, array('message' => 'invalid site value (its id cannot hold insights)'));
        return;
    }
    $method = strtoupper((string) $context->method);
    if ($method === 'PATCH') {
        $checked = InsightsStore::validateSettings($context->getBody());
        $record = isset($checked['error']) ? $checked : InsightsStore::saveSettings($configDirectory, $manifest->id, $checked['changes']);
    } elseif ($method === 'POST') {
        $checked = InsightsStore::validateScan($context->getBody());
        $record = isset($checked['error']) ? $checked : InsightsStore::addScan($configDirectory, $manifest->id, $checked['totals']);
        if (!isset($record['error'])) {
            LinkRecord::forgetRemoved($site, $configDirectory);
        }
    } else {
        $record = InsightsStore::readRecord($configDirectory, $manifest->id);
    }
    if (isset($record['error'])) {
        $send(400, array('message' => $record['error']));
        return;
    }
    $answer($record);
};
