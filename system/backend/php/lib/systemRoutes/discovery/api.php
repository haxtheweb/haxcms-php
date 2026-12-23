<?php
include_once dirname(__FILE__) . '/../../siteRoutes/SiteRouteUtils.php';
return function ($context) {
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/system/api';
    $absoluteApiBasePath = isset($context->absoluteApiBasePath) ? $context->absoluteApiBasePath : $apiBasePath;
    $buildLinkMap = function ($basePath) {
        return array(
            'self' => $basePath,
            'openapi' => $basePath . '/openapi',
            'openapiJson' => $basePath . '/openapi.json',
            'openapiYaml' => $basePath . '/openapi.yaml',
            'sites' => $basePath . '/sites',
            'session' => $basePath . '/session',
            'configuration' => $basePath . '/configuration',
            'integrations' => $basePath . '/integrations',
            'entities' => $basePath . '/entities',
            'schemas' => $basePath . '/schemas',
            'system' => $basePath . '/system',
        );
    };
    $mcpPolicy = function () {
        // the mcp plugin's policy when it is on (haxcms-plugins spec/12), else config->mcp
        try {
            include_once dirname(__DIR__, 2) . '/plugins/HAXCMSPluginSystem.php';
            $h = getenv('HAXCMS_PLUGINS') !== 'off' && HAXCMSPluginSystem::enabled() ? HAXCMSPluginSystem::systemHost(['user' => null]) : null;
            $p = $h ? $h->get('mcp') : null;
            if ($p && $p->status === 'active') {
                return array('enabled' => TRUE, 'readOnly' => ($h->effectiveSettings($p)['readOnly'] ?? TRUE) !== FALSE);
            }
        } catch (\Throwable $e) {
            // no plugin engine: the config below is the policy
        }
        $haxcms = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        $enabled = ($haxcms && method_exists($haxcms, 'isMCPEnabled'))
            ? ($haxcms->isMCPEnabled() === TRUE)
            : FALSE;
        $readOnly = ($haxcms && method_exists($haxcms, 'isMCPReadOnly'))
            ? ($haxcms->isMCPReadOnly() !== FALSE)
            : TRUE;
        return array('enabled' => $enabled, 'readOnly' => $readOnly);
    };
    SiteRouteUtils::sendFormattedResponse(
        array(
            'name' => 'HAXcms System API',
            'mode' => 'admin',
            'links' => $buildLinkMap($apiBasePath),
            'absoluteLinks' => $buildLinkMap($absoluteApiBasePath),
            'supports' => array(
                'formats' => array(
                    'application/json',
                    'application/yaml',
                ),
            ),
            'openapi' => array(
                'source' => 'systemRoutes/openapi/system-spec.yaml',
                'routeDriven' => true,
            ),
            // The instance's MCP policy (config->mcp, defaulted in HAXCMS.php: disabled on
            // haxiam-managed deployments, read-only unless readOnly is set FALSE). Published
            // on this open route so MCP clients (haxcms-mcp) can refuse to operate, or stay
            // read-only, before they authenticate. Exposes only the two booleans.
            'mcp' => $mcpPolicy(),
        ),
        array(
            'allowedFormats' => array('json'),
            'defaultFormat' => 'json',
        ),
        isset($context->routeSuffix) ? $context->routeSuffix : '',
        $apiBasePath
    );
};