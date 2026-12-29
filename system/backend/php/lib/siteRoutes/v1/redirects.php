<?php
/**
 * GET, POST and DELETE /x/api/v1/redirects: the site's old page addresses
 * (haxtheweb/issues#3580), by the rules in SiteRedirects.php. All are
 * authenticated-site at the route gate (site-spec.yaml). Recording is the
 * site setting recordRedirects (PATCH /x/api/v1/site/settings).
 * Spec: https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#redirects-the-redirects-entity
 * Mirrors haxcms-nodejs src/siteRoutes/v1/redirects.js.
 */
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../HAXCMSSiteSettings.php';
include_once dirname(__FILE__) . '/../../SiteRedirects.php';
include_once dirname(__FILE__) . '/../../StorageResolver.php';
include_once dirname(__FILE__) . '/../../SiteWriteLock.php';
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
    if (!isset($site) || !isset($site->manifest) || StorageResolver::siteDirectoryOf($site) === '') {
        $send(404, array('message' => 'Unable to resolve site context for this request'));
        return;
    }
    if (!HAXCMSSiteSettings::formAllowed($site, 'seoManifest')) {
        $send(403, array('message' => HAXCMSSiteSettings::FORM_REFUSED['seoManifest']));
        return;
    }
    $method = strtoupper((string) $context->method);
    if ($method === 'GET') {
        $send(200, array(
            'redirects' => SiteRedirects::redirectsOf($site),
            'recording' => SiteRedirects::isRecording($site),
        ));
        return;
    }
    $from = null;
    if ($method === 'POST') {
        $body = $context->getBody();
        $input = array_intersect_key(is_array($body) ? $body : array(), array('from' => 1, 'item' => 1, 'url' => 1));
        $domain = $site->manifest->metadata->site->domain ?? '';
        $edit = function ($redirects) use ($site, $input, $domain) {
            return SiteRedirects::add($redirects, $site->manifest->items, $input, is_string($domain) ? $domain : '');
        };
    } else {
        // ?from=<old address> or ?source=auto, one of them
        $from = isset($_GET['from']) && is_string($_GET['from']) && $_GET['from'] !== '' ? $_GET['from'] : null;
        if (($from !== null) === (isset($_GET['source']) && $_GET['source'] === 'auto')) {
            $send(400, array('message' => 'Name one redirect with from, or source=auto'));
            return;
        }
        $edit = $from === null
            ? array('SiteRedirects', 'clearAutomatic')
            : function ($redirects) use ($from) {
                return SiteRedirects::remove($redirects, $from);
            };
    }
    try {
        $result = SiteRedirects::change($site, $edit);
    } catch (SiteRedirectsException $e) {
        $send($e->status, array('message' => $e->getMessage(), 'reason' => $e->errorCode));
        return;
    } catch (ConfigStorageException $e) {
        // longer than a redirect can be stored
        $send(400, array('message' => $e->getMessage(), 'reason' => $e->errorCode));
        return;
    } catch (SiteLockedException $e) {
        header('Retry-After: ' . SiteWriteLock::RETRY_AFTER_SECONDS);
        $send(503, array('message' => $e->getMessage(), 'reason' => $e->errorCode));
        return;
    }
    if (!$result['changed'] && $from !== null) {
        $send(404, array('message' => 'Redirect not found'));
        return;
    }
    if ($result['changed']) {
        $site->gitCommit('Redirects updated');
    }
    $send(200, array('redirects' => $result['redirects'], 'recording' => SiteRedirects::isRecording($site)));
};
