<?php
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../LinkChecker.php';
include_once dirname(__FILE__) . '/../../LinkRecord.php';
/**
 * GET x/api/v1/site/check-links
 * The last answer for each outside link, with when it stopped working
 * (lib/LinkRecord.php, haxtheweb/issues#3574). Private: authenticated-site at
 * the route gate (site-spec.yaml).
 *
 * POST x/api/v1/site/check-links
 * Body: { links: [href, ...] } (at most LinkChecker::MAX_LINKS)
 *
 * Answers whether each outside link still resolves. Only links that appear in
 * this site's own pages are checked; see lib/LinkChecker.php for the limits.
 * Mirrors haxcms-nodejs src/siteRoutes/v1/linkChecks.js.
 */
return function ($context) {
    $site = isset($context->site) ? $context->site : null;
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/x/api';
    $fail = function ($statusCode, $message, $extra = array()) use ($context, $apiBasePath) {
        SiteRouteUtils::sendFormattedResponse(
            array_merge(array('message' => $message), $extra),
            array(
                'statusCode' => $statusCode,
                'allowedFormats' => array('json'),
                'defaultFormat' => 'json',
            ),
            $context->routeSuffix,
            $apiBasePath
        );
    };
    if (!isset($site) || !isset($site->manifest)) {
        $fail(404, 'Unable to resolve site context for /x/api/v1/site/check-links');
        return;
    }
    $configDirectory = isset($GLOBALS['HAXCMS']->configDirectory) ? $GLOBALS['HAXCMS']->configDirectory : '';
    $siteId = isset($site->manifest->id) ? $site->manifest->id : '';
    if (strtoupper((string) $context->method) === 'GET') {
        $rows = array_map(array('LinkRecord', 'toRow'), LinkRecord::readLinks($configDirectory, $siteId));
        SiteRouteUtils::sendFormattedResponse(
            array('count' => count($rows), 'results' => $rows),
            array('allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }
    $body = $context->getBody();
    $links = (is_array($body) && isset($body['links']) && is_array($body['links'])) ? $body['links'] : null;
    if (!is_array($links) || count($links) === 0) {
        $fail(400, 'links is required');
        return;
    }
    if (count($links) > LinkChecker::MAX_LINKS) {
        $fail(400, 'invalid links value (at most ' . LinkChecker::MAX_LINKS . ' per request)');
        return;
    }
    if (!LinkChecker::isAvailable()) {
        error_log('HAXcms: outside links cannot be checked, the PHP curl extension is missing; install php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-curl and restart PHP-FPM');
        $fail(500, "Outside links can't be checked because this server is missing the PHP curl extension");
        return;
    }
    $siteHtml = LinkRecord::siteHtml($site);
    $siteName = isset($site->manifest->metadata->site->name)
        ? (string) $site->manifest->metadata->site->name
        : (isset($site->name) ? (string) $site->name : '');
    $userName = (isset($context->auth) && is_array($context->auth) && isset($context->auth['userName']))
        ? (string) $context->auth['userName']
        : '';
    $rateSettings = $GLOBALS['HAXCMS']->getLinkCheckRateLimitSettings();
    // Security (SEC-RATELIMIT): read through the accessor; the property is not visible here
    $cache = ((isset($GLOBALS['HAXCMS']) && method_exists($GLOBALS['HAXCMS'], 'getCacheStore')) ? $GLOBALS['HAXCMS']->getCacheStore() : null);
    $outcome = LinkChecker::checkSiteLinks(array(
        'siteHtml' => $siteHtml,
        'links' => $links,
        'siteKey' => $siteName,
        'rateKey' => $userName . '::' . $siteName,
        'rateSettings' => $rateSettings,
        'cache' => $cache,
    ));
    $windowMinutes = max(1, intval(round(intval($rateSettings->windowMs) / 60000)));
    if ($outcome['rateLimited']) {
        $retryAfter = intval($outcome['retryAfterSeconds']);
        @header('Retry-After: ' . $retryAfter);
        $minutes = max(1, intval(ceil($retryAfter / 60)));
        $fail(
            429,
            'Link check limit reached: ' . intval($rateSettings->max) . ' checks per ' . $windowMinutes . ' minute' . ($windowMinutes !== 1 ? 's' : '') . ' for this site. You can retry in ' . $minutes . ' minute' . ($minutes !== 1 ? 's' : '') . '.',
            array('retryAfterSeconds' => $retryAfter)
        );
        return;
    }
    $kept = array();
    foreach (LinkRecord::keep($site, $configDirectory, $outcome['results'], $outcome['siteLinks']) as $entry) {
        $kept[$entry['href']] = $entry;
    }
    foreach ($outcome['results'] as $index => $row) {
        $entry = isset($kept[$row['href']]) ? LinkRecord::toRow($kept[$row['href']]) : null;
        $outcome['results'][$index]['brokeAt'] = $entry ? $entry['brokeAt'] : null;
    }
    SiteRouteUtils::sendFormattedResponse(
        array(
            'count' => count($outcome['results']),
            'checked' => $outcome['checked'],
            'cached' => $outcome['cached'],
            'deferred' => $outcome['deferred'],
            'results' => $outcome['results'],
            'limits' => array(
                'maxLinks' => LinkChecker::MAX_LINKS,
                'windowSeconds' => intval(round(intval($rateSettings->windowMs) / 1000)),
                'maxChecksPerWindow' => intval($rateSettings->max),
                'remaining' => intval($outcome['remaining']),
                'cacheSeconds' => LinkChecker::RESULT_TTL_SECONDS,
            ),
            'links' => array(
                'self' => $apiBasePath . '/v1/site/check-links',
            ),
        ),
        array(
            'allowedFormats' => array('json'),
            'defaultFormat' => 'json',
        ),
        $context->routeSuffix,
        $apiBasePath
    );
};
