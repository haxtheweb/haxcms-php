<?php
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../PageMedia.php';
/**
 * POST x/api/v1/site/media-index
 *
 * Rebuilds every page's image and video lists in site.json from its stored
 * HTML (lib/PageMedia.php, haxtheweb/issues#3574), for pages that were
 * imported or written outside the editor.
 *
 * Invariants:
 * - Page content, the outline and every page's updated date are left alone:
 *   nobody edited these pages, and Reports > Freshness goes by those dates.
 * - site.json is written once and committed once, and only when a list
 *   changed.
 * - A page whose HTML cannot be read keeps the lists it has.
 * Mirrors haxcms-nodejs src/siteRoutes/v1/mediaIndex.js.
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
    if (!isset($site) || !isset($site->manifest)) {
        $send(404, array('message' => 'Unable to resolve site context for /x/api/v1/site/media-index'));
        return;
    }
    $totals = array('pages' => 0, 'changed' => 0, 'images' => 0, 'videos' => 0);
    foreach ($site->manifest->items as $page) {
        if (!$page) {
            continue;
        }
        $totals['pages']++;
        $html = $site->getPageContent($page);
        if (!is_string($html) || $html === '') {
            continue;
        }
        $media = PageMedia::extract($html);
        $totals['images'] += count($media['images']);
        $totals['videos'] += count($media['videos']);
        if (PageMedia::rebuild($page, $html)) {
            $totals['changed']++;
        }
    }
    if ($totals['changed'] > 0) {
        $site->manifest->save(false);
        $site->updateAlternateFormats();
        $site->gitCommit('Media index rebuilt: ' . $totals['changed'] . ' of ' . $totals['pages'] . ' pages changed');
    }
    $send(200, $totals);
};
