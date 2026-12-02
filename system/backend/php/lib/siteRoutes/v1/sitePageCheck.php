<?php
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../PageCheckStatus.php';
/**
 * POST x/api/v1/site/page-check
 * Body: { source: "save" | "insights", pages: { <itemId>: { fix, check } } }
 *
 * Stores page check results reported by the browser (the editor after a
 * save, or a site Insights scan) so the workbench can show them
 * (haxtheweb/issues#3455). See lib/PageCheckStatus.php for where the record
 * lives and what it keeps. Mirrors haxcms-nodejs
 * src/siteRoutes/v1/pageCheck.js.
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
    $manifest = (isset($site) && isset($site->manifest)) ? $site->manifest : null;
    if (!$manifest || !isset($manifest->id) || $manifest->id === '' || !isset($manifest->items) || !is_array($manifest->items)) {
        $send(404, array('message' => 'Unable to resolve site context for /x/api/v1/site/page-check'));
        return;
    }
    $report = PageCheckStatus::validateReport($context->getBody(), $manifest->items);
    if (isset($report['error'])) {
        $send(400, array('message' => $report['error']));
        return;
    }
    $configDirectory = isset($GLOBALS['HAXCMS']) && isset($GLOBALS['HAXCMS']->configDirectory) ? $GLOBALS['HAXCMS']->configDirectory : '';
    if (PageCheckStatus::recordPath($configDirectory, $manifest->id) === null) {
        $send(400, array('message' => 'invalid site value (its id cannot hold page check status)'));
        return;
    }
    $record = PageCheckStatus::writeReport($configDirectory, $manifest->id, $report);
    $send(200, PageCheckStatus::summarize($record, $manifest->items));
};
