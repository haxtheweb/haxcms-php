<?php
/**
 * POST /x/api/v1/templates/{key}/files (carryTemplateFiles) and
 * POST /x/api/v1/templates/{key}/use (useTemplate): a template carries the
 * site files it uses, and using it puts them into this site
 * (haxtheweb/issues#3499, TemplateFiles.php). authenticated-site at the route
 * gate (site-spec.yaml); ?scope= as for the entity routes.
 * Mirrors haxcms-nodejs src/siteRoutes/v1/templateFiles.js.
 */
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../EntityRegistry.php';
include_once dirname(__FILE__) . '/../../JosIndexStorage.php';
include_once dirname(__FILE__) . '/../../TemplateFiles.php';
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
        $send(404, array('message' => 'Unable to resolve site context for this request'));
        return;
    }
    $definition = (new EntityRegistry($site))->getDefinition('template');
    if (!$definition || !$definition->isEnabled()) {
        $send(404, array('message' => 'not found'));
        return;
    }
    $storage = new JosIndexStorage($definition, array('site' => $site));
    $key = (string) $context->getParam('key', '');
    $use = substr($routeSuffix, -4) === '/use';
    try {
        $scope = $storage->scopeFor(
            isset($_GET['scope']) && is_string($_GET['scope']) && $_GET['scope'] !== ''
                ? array('scope' => $_GET['scope'])
                : array()
        );
        // HAXiam's user scope is one folder for every user until it
        // resolves per user (haxtheweb/issues#2479)
        if ($scope === 'user' && isset($GLOBALS['HAXCMS']) && is_object($GLOBALS['HAXCMS']) &&
            isset($GLOBALS['HAXCMS']->config->iam) && $GLOBALS['HAXCMS']->config->iam) {
            $send(400, array('message' => 'the user scope is not per user on this host', 'reason' => 'scope-not-allowed'));
            return;
        }
        if (!$storage->isKey($key)) {
            $send(404, array('message' => 'template not found'));
            return;
        }
        // carrying files changes the template (metadata.files), so for one of
        // the site's own it is an update plugins hear about
        // (haxtheweb/issues#3564)
        $stored = !$use && $scope === 'site' ? $storage->get($key, array('scope' => $scope)) : null;
        $save = $stored !== null ? call_user_func(HAXCMSPluginSaves::recordSaveFor($site), 'template', $stored, $stored) : null;
        if ($save !== null && !empty($save['veto'])) {
            throw new HAXCMSPluginRefusal($save['veto']);
        }
        $answer = $use
            ? TemplateFiles::useIn($site, $storage, $scope, $key)
            : array('files' => TemplateFiles::carry($site, $storage, $scope, $key));
        if ($save !== null) {
            call_user_func($save['saved'], $storage->get($key, array('scope' => $scope)));
        }
        $send(200, array_merge(array('type' => 'template', 'scope' => $scope, 'id' => $key), $answer));
    } catch (HAXCMSPluginRefusal $e) {
        $send($e->status(), $e->data());
    } catch (TemplateFilesException $e) {
        $send($e->status, $e->status === 404
            ? array('message' => $e->getMessage())
            : array('message' => $e->getMessage(), 'reason' => $e->errorCode));
    } catch (JosIndexStorageException $e) {
        $send($e->status, array('message' => $e->getMessage(), 'reason' => $e->errorCode));
    } catch (SiteLockedException $e) {
        if (PHP_SAPI !== 'cli' && !headers_sent()) {
            header('Retry-After: ' . SiteWriteLock::RETRY_AFTER_SECONDS);
        }
        $send(503, array('message' => $e->getMessage(), 'reason' => $e->errorCode));
    }
};
