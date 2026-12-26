<?php
/**
 * GET and PATCH /x/api/v1/site/settings: what a site says about itself in
 * site.json (haxtheweb/issues#3483), by the rules in HAXCMSSiteSettings.php.
 * Both are authenticated-site at the route gate (site-spec.yaml).
 * Mirrors haxcms-nodejs src/siteRoutes/v1/siteSettings.js.
 */
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../HAXCMSSiteSettings.php';
return function ($context) {
    $site = isset($context->site) ? $context->site : null;
    $send = function ($status, $data) use ($context) {
        SiteRouteUtils::sendFormattedResponse(
            $data,
            array('statusCode' => $status, 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            is_string($context->routeSuffix) ? $context->routeSuffix : '',
            isset($context->apiBasePath) ? $context->apiBasePath : '/x/api'
        );
    };
    if (!isset($site) || !isset($site->manifest)) {
        $send(404, array('message' => 'Unable to resolve site context for this request'));
        return;
    }
    if (strtoupper((string) $context->method) === 'PATCH') {
        $body = $context->getBody();
        try {
            HAXCMSSiteSettings::applySettings($site, is_array($body) && isset($body['settings']) ? $body['settings'] : null);
        } catch (HAXCMSSiteSettingsException $e) {
            $data = array('message' => $e->getMessage());
            if ($e->setting !== '') {
                $data['setting'] = $e->setting;
            }
            $send($e->status, $data);
            return;
        }
        $site->manifest->metadata->site->updated = time();
        // this writes site.json, so it is a manifest save like the settings
        // screens (manifest.before.save): a veto refuses it before it is written
        include_once dirname(__FILE__) . '/../../plugins/HAXCMSPluginSystem.php';
        $name = $site->manifest->metadata->site->name;
        $pluginSave = HAXCMSPluginSystem::siteSave($site, array(
            'stored' => function () use ($name) {
                return $GLOBALS['HAXCMS']->loadSite($name);
            },
            'user' => HAXCMSPluginSystem::activeUser(),
        ));
        if (!empty($pluginSave['veto'])) {
            $failed = HAXCMSPluginSystem::vetoFailure($pluginSave['veto']);
            $failed = $failed['__failed'];
            $send(intval($failed['status']), array('message' => $failed['message']) + (isset($failed['data']) ? $failed['data'] : array()));
            return;
        }
        $site->manifest->save(false);
        HAXCMSPluginSystem::saved($site, $pluginSave['state']);
        $site->rebuildManagedFiles();
        $site->updateAlternateFormats();
        $site->gitCommit('Site settings updated');
    }
    $send(200, array('settings' => HAXCMSSiteSettings::readSettings($site)));
};
