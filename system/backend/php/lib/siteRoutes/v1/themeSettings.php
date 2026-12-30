<?php
/**
 * /x/api/v1/themes/{themeName}/settings (haxtheweb/issues#3467): the
 * theme's settings form and this site's values for it, kept at
 * _config/themes/<element>.json. Anyone may read them (they are published
 * with the site); saving is authenticated-site at the route gate
 * (site-spec.yaml). Spec: json-outline-schema ENTITIES.md, Theme settings.
 * Mirrors haxcms-nodejs src/siteRoutes/v1/themes.js themeSettings and
 * saveThemeSettings.
 */
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../ThemeSettingsForm.php';
include_once dirname(__FILE__) . '/../../StorageResolver.php';
include_once dirname(__FILE__) . '/../../SiteWriteLock.php';
include_once dirname(__FILE__) . '/../../plugins/HAXCMSPluginSaves.php';
return function ($context) {
    $site = isset($context->site) ? $context->site : null;
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/x/api';
    $routeSuffix = is_string($context->routeSuffix) ? $context->routeSuffix : '';
    $send = function ($status, $data) use ($routeSuffix, $apiBasePath) {
        SiteRouteUtils::sendFormattedResponse(
            $data,
            array('statusCode' => $status, 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $routeSuffix,
            $apiBasePath
        );
    };
    if (!isset($site) || !isset($site->manifest) || StorageResolver::siteDirectoryOf($site) === '') {
        $send(404, array('message' => 'Unable to resolve site context for /x/api/v1/themes/:themeName/settings'));
        return;
    }
    $themeName = trim((string) $context->getParam('themeName', ''));
    $themes = isset($GLOBALS['HAXCMS']) && is_object($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS']->getThemes() : null;
    $form = ThemeSettingsForm::loadForm($themes, $site, $themeName);
    if ($form === null) {
        // a theme this site can use that has no settings form has nothing to
        // set: reading it answers an empty form, so a site on such a theme
        // does not log a 404 on every load. An unknown theme is not found,
        // and nothing can be saved for a theme without a form.
        if (strtoupper((string) $context->method) !== 'POST' && ThemeSettingsForm::isKnownTheme($themes, $site, $themeName)) {
            $send(200, ThemeSettingsForm::emptyView($themeName));
            return;
        }
        $send(404, array('message' => 'Theme "' . $themeName . '" not found'));
        return;
    }
    $storage = ThemeSettingsForm::storageFor($site);
    try {
        if (strtoupper((string) $context->method) === 'POST') {
            // decoded without associative arrays, so an object of values is
            // told apart from a list
            $raw = $context->getRawBody();
            $body = $raw === '' ? null : json_decode($raw, false);
            $values = $body instanceof stdClass && property_exists($body, 'values') ? $body->values : null;
            $data = ThemeSettingsForm::save($storage, $form, $values, HAXCMSPluginSaves::themeSettings($site, $form['element']));
        } else {
            $data = ThemeSettingsForm::readView($storage, $form);
        }
    } catch (HAXCMSPluginRefusal $e) {
        $send($e->status(), $e->data());
        return;
    } catch (ConfigStorageException $e) {
        $send($e->status, array('message' => $e->getMessage(), 'reason' => $e->errorCode));
        return;
    } catch (SiteLockedException $e) {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            header('Retry-After: ' . SiteWriteLock::RETRY_AFTER_SECONDS);
        }
        $send(503, array('message' => $e->getMessage(), 'reason' => $e->errorCode));
        return;
    }
    $send(200, $data);
};
