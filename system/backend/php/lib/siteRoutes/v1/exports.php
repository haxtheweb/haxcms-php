<?php
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
include_once dirname(__FILE__) . '/ExportConverters.php';
return function ($context) {
    $site = isset($context->site) ? $context->site : null;
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/x/api';
    $routeSuffix = isset($context->routeSuffix) ? (string) $context->routeSuffix : '';
    $sendTopLevelError = function ($statusCode, $message, $extra = array()) use ($routeSuffix, $apiBasePath) {
        $payload = array_merge(
            array(
                'message' => (string) $message,
            ),
            is_array($extra) ? $extra : array()
        );
        SiteRouteUtils::sendFormattedResponse(
            $payload,
            array(
                'statusCode' => intval($statusCode),
                'allowedFormats' => array('json'),
                'defaultFormat' => 'json',
            ),
            $routeSuffix,
            $apiBasePath
        );
    };
    if (!isset($site) || !isset($site->manifest)) {
        $sendTopLevelError(404, 'Unable to resolve site context for export endpoint');
        return;
    }
    $SITE_EXPORT_FORMATS = array('zip', 'markdown', 'md', 'pdf', 'docx', 'epub', 'html', 'skeleton');
    $ITEM_EXPORT_FORMATS = ExportConverters::getItemExportFormats();
    $normalizeFormatValue = function ($value = '') {
        return strtolower(trim((string) $value));
    };
    $getSystemApiBasePath = function ($apiBasePath = '/x/api') {
        $systemRequestBase = 'system/api';
        if (
            isset($GLOBALS['HAXCMS']) &&
            is_object($GLOBALS['HAXCMS']) &&
            isset($GLOBALS['HAXCMS']->systemRequestBase) &&
            trim((string) $GLOBALS['HAXCMS']->systemRequestBase) != ''
        ) {
            $systemRequestBase = trim((string) $GLOBALS['HAXCMS']->systemRequestBase, '/');
        }
        return preg_replace('/\/x\/api$/', '/' . $systemRequestBase, (string) $apiBasePath);
    };
    $buildSiteExportDetails = function ($format = '') use ($site, $apiBasePath, $getSystemApiBasePath) {
        $siteBasePath = SiteRouteUtils::getSiteBasePath($site);
        $systemApiBasePath = $getSystemApiBasePath($apiBasePath);
        $siteName = (isset($site->manifest->metadata->site->name) && is_string($site->manifest->metadata->site->name))
            ? (string) $site->manifest->metadata->site->name
            : '';
        $descriptors = array(
            'markdown' => array(
                'rel' => 'download',
                'mediaType' => 'text/markdown',
                'href' => $apiBasePath . '/v1/site/export/md',
            ),
            'zip' => array(
                'rel' => 'download',
                'mediaType' => 'application/zip',
                'href' => $systemApiBasePath . '/v1/sites/' . rawurlencode($siteName) . '/download',
                'authenticatedEndpoint' => $systemApiBasePath . '/v1/sites/' . rawurlencode($siteName) . '/download',
                'method' => 'POST',
            ),
            'pdf' => array(
                'rel' => 'download',
                'mediaType' => 'application/pdf',
                'href' => $apiBasePath . '/v1/site/export/pdf',
            ),
            'docx' => array(
                'rel' => 'download',
                'mediaType' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'href' => $apiBasePath . '/v1/site/export/docx',
            ),
            'epub' => array(
                'rel' => 'download',
                'mediaType' => 'application/epub+zip',
                'href' => $apiBasePath . '/v1/site/export/epub',
            ),
            'html' => array(
                'rel' => 'download',
                'mediaType' => 'text/html',
                'href' => $apiBasePath . '/v1/site/export/html',
            ),
            'skeleton' => array(
                'rel' => 'download',
                'mediaType' => 'application/json',
                'href' => $systemApiBasePath . '/v1/sites/' . rawurlencode($siteName) . '/download-skeleton',
                'authenticatedEndpoint' => $systemApiBasePath . '/v1/sites/' . rawurlencode($siteName) . '/download-skeleton',
                'method' => 'POST',
            ),
        );
        return array_key_exists($format, $descriptors) ? $descriptors[$format] : null;
    };
    $format = isset($context->params['format']) ? $normalizeFormatValue($context->params['format']) : '';
    if ($format == '') {
        $sendTopLevelError(400, 'Export format is required');
        return;
    }
    if (strpos($routeSuffix, 'v1/site/export/') === 0) {
        if (!in_array($format, $SITE_EXPORT_FORMATS, true)) {
            $sendTopLevelError(
                400,
                'Unsupported site export format "' . $format . '"',
                array('supportedFormats' => $SITE_EXPORT_FORMATS)
            );
            return;
        }
        $ancestor = SiteRouteUtils::getQueryValue('filter.ancestor', '');
        $siteBasePath = SiteRouteUtils::getSiteBasePath($site);
        $siteFileBaseName = ExportConverters::getSiteExportFileBaseName($site);
        $isAnonymousRequest = SiteRouteUtils::isAnonymousSiteApiRequest($context);
        // Security: the magic CDN becomes a <script src> in the wrapped
        // document, so anonymous callers can't choose it and it is only ever
        // an absolute http(s) base URL (see ExportConverters::exportMagicCdn)
        $magic = $isAnonymousRequest
            ? ''
            : ExportConverters::exportMagicCdn(SiteRouteUtils::getQueryValue('magic', ''));
        if ($format == 'pdf' || $format == 'docx' || $format == 'epub') {
            // Binary whole-site exports render the entire site on every request
            // (500+ page sites are common), so they are reserved for logged-in
            // users. Anonymous agents get the cheap html / markdown exports.
            if ($isAnonymousRequest) {
                $sendTopLevelError(401, 'Authentication required for ' . $format . ' site exports');
                return;
            }
            // haxtheweb/issues#3460: ?job=true answers with a site-export job
            // at once; the file is made by the site-export job kind
            // (lib/HAXCMSJobKinds.php), run after the answer by the site API
            // router, and the client polls GET /system/api/v1/jobs/{jobId}.
            // Without it the answer is the file, as before.
            if (strtolower((string) SiteRouteUtils::getQueryValue('job', '')) === 'true') {
                include_once dirname(__FILE__) . '/../../HAXCMSJobKinds.php';
                // the signed-in person the site API saw (the same JWT user the
                // jobs routes read), so only they can follow the job
                $owner = isset($context->auth['userName']) ? (string) $context->auth['userName'] : '';
                if ($owner === '') {
                    $owner = (string) $GLOBALS['HAXCMS']->getActiveUserName();
                }
                if ($owner === '') {
                    $sendTopLevelError(401, 'Authentication required for ' . $format . ' site exports');
                    return;
                }
                $job = HAXCMSJobs::startJob(
                    $GLOBALS['HAXCMS'],
                    'site-export',
                    array(
                        'siteName' => (string) $site->manifest->metadata->site->name,
                        'format' => $format,
                        'ancestor' => (string) $ancestor,
                        'baseUrl' => '',
                    ),
                    $owner
                );
                SiteRouteUtils::sendFormattedResponse(
                    array('job' => $job),
                    array(
                        'statusCode' => 200,
                        'allowedFormats' => array('json'),
                        'defaultFormat' => 'json',
                    ),
                    $routeSuffix,
                    $apiBasePath
                );
                return;
            }
            try {
                $output = ExportConverters::buildSiteExportBinary($site, $format, $ancestor);
            }
            catch (Exception $e) {
                @error_log('haxcms site export failed: ' . $e->getMessage());
                $sendTopLevelError(502, 'Export conversion failed');
                return;
            }
            ExportConverters::sendFileDownload(
                $output,
                ExportConverters::resolveExportMediaType($format),
                $siteFileBaseName . '.' . $format
            );
            return;
        }
        if ($format == 'md') {
            // Whole site as one markdown document for agents (also served as
            // llms-full.txt). Pages are concatenated from their save-time
            // markdown sidecars, so this stays cheap on large sites.
            try {
                $siteMarkdown = ExportConverters::buildSiteExportMarkdown($site, $ancestor, $isAnonymousRequest);
            }
            catch (Exception $e) {
                @error_log('haxcms site export markdown failed: ' . $e->getMessage());
                $sendTopLevelError(500, 'Unable to build site export markdown');
                return;
            }
            ExportConverters::sendCacheableText(
                $siteMarkdown,
                'text/markdown; charset=utf-8',
                $isAnonymousRequest
            );
            return;
        }
        if ($format == 'html') {
            try {
                // anonymous callers only ever see pages they could open directly
                $siteHtml = ExportConverters::buildSiteExportHtml($site, $ancestor, $magic, $isAnonymousRequest);
            }
            catch (Exception $e) {
                @error_log('haxcms site export HTML failed: ' . $e->getMessage());
                $sendTopLevelError(500, 'Unable to build site export HTML');
                return;
            }
            ExportConverters::sendFileDownload(
                $siteHtml,
                'text/html; charset=utf-8',
                $siteFileBaseName . '.html'
            );
            return;
        }
        SiteRouteUtils::sendFormattedResponse(
            array(
                'format' => $format,
                'supportedFormats' => $SITE_EXPORT_FORMATS,
                'export' => $buildSiteExportDetails($format),
                'links' => array(
                    'self' => $apiBasePath . '/v1/site/export/' . rawurlencode($format),
                    'site' => $apiBasePath . '/v1/site',
                ),
            ),
            array('allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $routeSuffix,
            $apiBasePath
        );
        return;
    }
    $idOrSlug = isset($context->params['idOrSlug']) ? (string) $context->params['idOrSlug'] : '';
    $item = SiteRouteUtils::findItemByIdOrSlug($site, $idOrSlug);
    if (!$item) {
        $sendTopLevelError(404, 'Item not found for idOrSlug "' . $idOrSlug . '"');
        return;
    }
    if (SiteRouteUtils::isAnonymousSiteApiRequest($context) && !SiteRouteUtils::isItemVisibleToAnonymous($item)) {
        $sendTopLevelError(404, 'Item not found for idOrSlug "' . $idOrSlug . '"');
        return;
    }
    if (!in_array($format, $ITEM_EXPORT_FORMATS, true)) {
        $sendTopLevelError(
            400,
            'Unsupported item export format "' . $format . '"',
            array('supportedFormats' => $ITEM_EXPORT_FORMATS)
        );
        return;
    }
    $lookup = SiteRouteUtils::getItemLookupValue($item);
    $fileBaseName = ExportConverters::getItemExportFileBaseName($item);
    $siteBasePath = SiteRouteUtils::getSiteBasePath($site);
    if ($format == 'pdf' || $format == 'docx') {
        // rendered binaries are generated per request; logged-in users only
        if (SiteRouteUtils::isAnonymousSiteApiRequest($context)) {
            $sendTopLevelError(401, 'Authentication required for ' . $format . ' exports');
            return;
        }
        try {
            $content = SiteRouteUtils::getItemContent($site, $item);
            $itemHtml = ExportConverters::buildItemExportHtml($item, $content, $site);
        }
            catch (Exception $e) {
                @error_log('haxcms item export HTML failed: ' . $e->getMessage());
                $sendTopLevelError(500, 'Unable to build item export HTML');
                return;
            }
        try {
            if ($format == 'pdf') {
                $output = ExportConverters::htmlToPdfString($itemHtml, $siteBasePath, $site);
            }
            else {
                $output = ExportConverters::htmlToDocxString($itemHtml, $siteBasePath, $site);
            }
        }
            catch (Exception $e) {
                @error_log('haxcms item export failed: ' . $e->getMessage());
                $sendTopLevelError(502, 'Export conversion failed');
                return;
            }
            ExportConverters::sendFileDownload(
                $output,
                ExportConverters::resolveExportMediaType($format),
                $fileBaseName . '.' . $format
            );
        return;
    }
    if ($format == 'html') {
        try {
            $content = SiteRouteUtils::getItemContent($site, $item);
            $itemHtml = ExportConverters::buildItemExportHtml($item, $content, $site);
        }
        catch (Exception $e) {
            $sendTopLevelError(500, 'Unable to build item export HTML: ' . $e->getMessage());
            return;
        }
        ExportConverters::sendFileDownload(
            $itemHtml,
            'text/html; charset=utf-8',
            $fileBaseName . '.html'
        );
        return;
    }
    if ($format == 'md') {
        $content = SiteRouteUtils::getItemContent($site, $item);
        $markdown = ExportConverters::convertItemHtmlToMarkdown($item, $content);
        ExportConverters::sendFileDownload(
            $markdown,
            'text/markdown; charset=utf-8',
            $fileBaseName . '.md'
        );
        return;
    }
    if ($format == 'epub') {
        // rendered per request like pdf/docx (zips a full chapter package
        // with its images); logged-in users only. Mirrors the site-level
        // epub gate above.
        if (SiteRouteUtils::isAnonymousSiteApiRequest($context)) {
            $sendTopLevelError(401, 'Authentication required for ' . $format . ' exports');
            return;
        }
        try {
            $output = ExportConverters::buildItemEpubString($site, $item, $siteBasePath);
        }
            catch (Exception $e) {
                @error_log('haxcms item epub export failed: ' . $e->getMessage());
                $sendTopLevelError(502, 'Export conversion failed');
                return;
            }
            ExportConverters::sendFileDownload(
                $output,
                'application/epub+zip',
                $fileBaseName . '.epub'
            );
        return;
    }
    try {
        $content = SiteRouteUtils::getItemContent($site, $item);
        $record = SiteRouteUtils::itemToSummary($item, $apiBasePath);
        $record['content'] = $content;
        $serialized = SiteRouteUtils::serializePayload($record, $format);
    }
            catch (Exception $e) {
                @error_log('haxcms item export record failed: ' . $e->getMessage());
                $sendTopLevelError(500, 'Unable to build item export record');
                return;
            }
    ExportConverters::sendFileDownload(
        $serialized,
        ExportConverters::resolveExportMediaType($format),
        $fileBaseName . '.' . $format
    );
};
