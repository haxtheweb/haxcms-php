<?php
/**
 * GET and PUT /x/api/v1/publishing: a site's publishing settings, its
 * Waypoint wiring (haxtheweb/issues#3483, #3422). Private: both are
 * authenticated-site at the route gate (site-spec.yaml), and the record
 * lives in siteData, never in the site folder. A PUT { waypoints, canonical }
 * can turn optional Waypoints on and off, add and remove them; a locked one
 * keeps its settings and stays listed (409 waypoint-locked).
 * Spec: https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#publishing-the-publishing-entity
 * Mirrors haxcms-nodejs src/siteRoutes/v1/publishing.js.
 */
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../HAXCMSPublishing.php';
include_once dirname(__FILE__) . '/../../StorageResolver.php';
include_once dirname(__FILE__) . '/../../SiteWriteLock.php';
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
    if (strtoupper((string) $context->method) === 'PUT') {
        $raw = $context->getRawBody();
        $body = $raw === '' ? null : json_decode($raw, true);
        $doc = array('waypoints' => is_array($body) && array_key_exists('waypoints', $body) ? $body['waypoints'] : null);
        if (is_array($body) && array_key_exists('canonical', $body)) {
            $doc['canonical'] = $body['canonical'];
        }
        try {
            $stored = HAXCMSPublishing::save($site, $doc);
        } catch (HAXCMSPublishingException $e) {
            $send($e->status, array('message' => $e->getMessage(), 'reason' => $e->errorCode));
            return;
        } catch (ConfigStorageException $e) {
            $send(400, array('message' => $e->getMessage(), 'reason' => $e->errorCode));
            return;
        } catch (SiteLockedException $e) {
            header('Retry-After: ' . SiteWriteLock::RETRY_AFTER_SECONDS);
            $send(503, array('message' => $e->getMessage(), 'reason' => $e->errorCode));
            return;
        }
        $send(200, $stored);
        return;
    }
    $send(200, HAXCMSPublishing::settingsFor($site));
};
