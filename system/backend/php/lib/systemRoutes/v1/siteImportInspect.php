<?php
include_once dirname(__FILE__) . '/../../siteRoutes/SiteRouteUtils.php';
include_once dirname(__FILE__) . '/imports/importUtils.php';
include_once dirname(__FILE__) . '/imports/convertPluginToSite.php';

/**
 * POST /system/api/v1/site/import/:platform/inspect
 * What an import would bring over, counted, before importing (import.platform
 * inspect, haxtheweb/issues#3364). Takes the same request as the import. Core's
 * own platforms and importer plugins without inspect answer counted false; an
 * importer plugin that counts answers
 * { counted: true, importer, filename, title?, kinds, outline, warnings? }.
 * Parity: haxcms-nodejs siteImportInspect (siteImport.js).
 */
return function ($context) {
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/system/api';
    $platform    = strtolower(trim($context->getParam('platform', '')));
    // the platforms core imports itself; none of them counts ahead
    $core = array('haxcms', 'html', 'pressbooks', 'gitbook', 'notion', 'wordpress', 'drupal', 'plone', 'openstax', 'vitepress', 'quarto');
    if (in_array($platform, $core, true)) {
        haxcmsImportInspectSend($context, array('importer' => null, 'filename' => null, 'counted' => false));
        return;
    }
    if (haxcmsImportInspectPlugin($context, $platform) !== false) {
        return;
    }
    SiteRouteUtils::sendFormattedResponse(
        array('status' => 400, 'data' => array(
            'error'    => 'Unsupported import platform "' . $platform . '"',
            'items'    => array(),
            'filename' => null,
        )),
        array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
        $context->routeSuffix,
        $apiBasePath
    );
};
