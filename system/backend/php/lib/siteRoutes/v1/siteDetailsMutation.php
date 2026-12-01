<?php
include_once dirname(__FILE__) . '/../../SiteDetailOperations.php';
/**
 * PATCH /x/api/v1/site/details (updateSiteDetails)
 * One field of the site per request, named by operation, the same shape as
 * PATCH /x/api/v1/items/{idOrSlug} (updateItem) for a page. Kept the same as
 * haxcms-nodejs src/siteRoutes/v1/siteDetails.js.
 */
return function ($context) {
    $body = $context->getBody();
    if (!is_array($body)) {
        $body = array();
    }
    if (!isset($context->site) || !isset($context->site->manifest)) {
        SiteRouteUtils::sendFormattedResponse(
            array('message' => 'Unable to resolve site context for /x/api/v1/site/details'),
            array('statusCode' => 404, 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $context->routeSuffix,
            $context->apiBasePath
        );
        return;
    }
    $result = SiteDetailOperations::apply($context->site, $body);
    if (isset($result['__failed'])) {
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
