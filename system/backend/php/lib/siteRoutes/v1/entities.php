<?php
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../EntityRegistry.php';
return function ($context) {
    $site = isset($context->site) ? $context->site : null;
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/x/api';
    if (!isset($site) || !isset($site->manifest)) {
        SiteRouteUtils::sendFormattedResponse(
            array('message' => 'Unable to resolve site context for /x/api/v1/entities'),
            array('statusCode' => 404, 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }
    // Source entity descriptors from the single merged entities.yaml registry.
    // Both /x/api/v1/entities and /system/api/v1/entities read from the same
    // EntityRegistry::getDefinitions(), so the API surface and the in-code
    // object are one shape. Optional ?scope=site|system filters the merged set.
    // Security (entity listing scope): the system-scope part of the entity
    // registry (and the endpoints it names) is only listed to a caller that
    // is signed in and sends the X-HAXCMS-Site-Token for this site, the same
    // credential every other signed-in site API route uses (bearer JWT +
    // site token, bound to user and site). Everyone else gets the site scope
    // only, whatever ?scope= asks for, so an unauthenticated request can not
    // fingerprint the build from the system entities. A signed-in caller
    // without a valid site token for this site gets the same 403 messages as
    // the authenticated-site routes. CLI mode is trusted. Kept identical in
    // haxcms-nodejs (src/siteRoutes/v1/entities.js).
    $access = SiteRouteUtils::entityReadAccess($context, $site);
    if ($access['status'] !== 0) {
        SiteRouteUtils::sendFormattedResponse(
            array('message' => $access['message']),
            array('statusCode' => $access['status'], 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }
    $fullListing = $access['full'];
    $registry = new EntityRegistry($site);
    $scope = 'site';
    if ($fullListing) {
        $scope = '';
        if (isset($_GET['scope']) && is_string($_GET['scope'])) {
            $scope = trim($_GET['scope']);
        }
    }
    $definitions = $registry->getDefinitions($scope !== '' ? $scope : null);
    $entities = array();
    foreach ($definitions as $definition) {
        // Security: an internal type (a secret store such as the API keys) is
        // never reachable through an HTTP route, so it is not listed either
        if ($definition->getAuth() === 'internal') {
            continue;
        }
        $entities[] = $definition->toDescriptorArray();
    }
    SiteRouteUtils::sendFormattedResponse(
        array(
            'count' => count($entities),
            'entities' => $entities,
            'links' => array(
                'self' => $apiBasePath . '/v1/entities',
                'site' => $apiBasePath . '/v1/site',
                'schemas' => $apiBasePath . '/v1/schemas',
                'openapi' => $apiBasePath . '/openapi',
                'openapiJson' => $apiBasePath . '/openapi.json',
                'openapiYaml' => $apiBasePath . '/openapi.yaml',
            ),
        ),
        array('allowedFormats' => array('json'), 'defaultFormat' => 'json'),
        $context->routeSuffix,
        $apiBasePath
    );
};
