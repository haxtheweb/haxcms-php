<?php
/**
 * GET /x/api/v1/lineage: where this site came from, when it was made from a
 * remixed Kit (haxtheweb/issues#2743). Open to anyone: the lineage is in the
 * site's public _config and published with it. site-region reads it to add
 * the attribution notice on a live server.
 * PUT /x/api/v1/lineage { entries }: the Workbench saves it after importing
 * a remix (authenticated-site at the route gate). Append-only: a save keeps
 * every stored entry, or it is 409 lineage-not-extended.
 * Spec: https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#lineage-the-lineage-entity
 * Mirrors haxcms-nodejs src/siteRoutes/v1/lineage.js.
 */
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../HAXCMSLineage.php';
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
        $entries = is_array($body) && isset($body['entries']) ? $body['entries'] : null;
        try {
            HAXCMSLineage::save($site, $entries);
        } catch (HAXCMSLineageException $e) {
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
    }
    $send(200, array('entries' => HAXCMSLineage::entriesOf($site)));
};
