<?php
include_once dirname(__FILE__) . '/../../siteRoutes/SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../plugins/PluginSystem.php';
/**
 * GET v1/plugins: every installed plugin with its status, read only in the
 * plugin platform's first landing (spec/03 "The plugin registry",
 * haxtheweb/issues#3172). Enabling and disabling come with a later landing.
 * Mirrors haxcms-nodejs src/systemRoutes/v1/routes/plugins.js.
 */
return function ($context) {
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/system/api';
    SiteRouteUtils::sendFormattedResponse(
        array(
            'target' => PluginSystem::target(),
            'specVersion' => PluginSystem::specVersion(),
            'items' => PluginSystem::registry(),
        ),
        array('statusCode' => 200, 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
        $context->routeSuffix,
        $apiBasePath
    );
};
