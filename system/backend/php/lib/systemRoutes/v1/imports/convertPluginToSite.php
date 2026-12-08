<?php
include_once dirname(__FILE__) . '/../../../siteRoutes/SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../../stageRemoteFile.php';
include_once dirname(__FILE__) . '/../../../SiteZip.php';
include_once dirname(__FILE__) . '/../../../plugins/HAXCMSPluginSystem.php';
include_once dirname(__FILE__) . '/convertHaxcmsToSite.php';

/**
 * POST /system/api/v1/site/import/:platform for a platform core does not
 * import itself: an enabled import.platform plugin (haxtheweb/issues#3364).
 * The platform is the plugin's id (importer-hugo), or its id without
 * "importer-" (hugo). Parity: haxcms-nodejs convertPluginToSite.js.
 *
 * Invariants (the same in haxcms-nodejs):
 * - only an active, non-hidden implementer the person could have picked runs;
 *   a hidden helper (import-source) never answers this route;
 * - the input kinds the plugin declares (implements.input, implements.uploads)
 *   are the only ones it is given;
 * - an uploaded file is read under the conversion upload cap, before the plugin
 *   sees it;
 * - a file the plugin returns as data is staged under the bulk-import root and
 *   a file it returns as a URL is left for createSite, which fetches it with its
 *   SSRF guard; either way createSite's build.files checks decide what is kept;
 * - a site made from an uploaded file is named after the file; the plugin's own
 *   title is returned as site.title for the person to use instead.
 */

if (!function_exists('haxcmsImportPluginSendError')) {
    function haxcmsImportPluginSendError($context, $status, $message, $reason = null)
    {
        $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/system/api';
        $data = array('error' => $message, 'items' => array(), 'filename' => null, 'files' => (object) array());
        if ($reason !== null) {
            $data['reason'] = $reason;
        }
        SiteRouteUtils::sendFormattedResponse(
            array('status' => $status, 'data' => $data),
            array('statusCode' => $status, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
            $context->routeSuffix,
            $apiBasePath
        );
    }
}

if (!function_exists('haxcmsImportPickPlugin')) {
    /** The importer plugin a platform name picks, from the implementers a person could choose, or null. */
    function haxcmsImportPickPlugin(array $implementers, $platform)
    {
        $name = strtolower(trim((string) $platform));
        if ($name === '') {
            return null;
        }
        foreach (array($name, 'importer-' . $name) as $want) {
            foreach ($implementers as $row) {
                if (($row['id'] ?? null) === $want) {
                    return $row;
                }
            }
        }
        return null;
    }
}

if (!function_exists('haxcmsImportNameFromUpload')) {
    /** The site name a file gives: its name without the extension, or null. */
    function haxcmsImportNameFromUpload($fileName)
    {
        $base = basename(str_replace('\\', '/', (string) $fileName));
        $dot = strrpos($base, '.');
        $name = trim($dot !== false && $dot > 0 ? substr($base, 0, $dot) : $base);
        return $name === '' ? null : $name;
    }
}

if (!function_exists('haxcmsImportPluginFiles')) {
    /** build.files for createSite from the plugin's files: a URL stays a URL, data is staged here. */
    function haxcmsImportPluginFiles($list)
    {
        $files = array();
        $warnings = array();
        if (!is_array($list)) {
            return array($files, $warnings);
        }
        foreach ($list as $entry) {
            if (!is_array($entry) || !isset($entry['path']) || !is_string($entry['path']) || $entry['path'] === '') {
                continue;
            }
            $name = preg_replace('#^files/#', '', ltrim($entry['path'], '/'));
            if (isset($entry['url']) && is_string($entry['url']) && preg_match('#^https?://#i', $entry['url'])) {
                $files[$name] = $entry['url'];
            } elseif (isset($entry['data']) && is_string($entry['data'])) {
                $bytes = base64_decode($entry['data'], true);
                $staged = ($bytes === false || $bytes === '') ? false : haxcms_import_stage_bytes($bytes, $name);
                if ($staged !== false) {
                    $files[$name] = $staged;
                } else {
                    $warnings[] = array('file' => $name, 'reason' => 'File could not be staged');
                }
            }
        }
        return array($files, $warnings);
    }
}

if (!function_exists('haxcmsImportConvertPluginToSite')) {
    /**
     * Run an importer plugin for the platform. Returns false when no enabled
     * importer plugin answers to that name, so the caller can refuse the
     * platform as it always has.
     */
    function haxcmsImportConvertPluginToSite($context, $platform)
    {
        $h = HAXCMSPluginSystem::systemHost(array('user' => HAXCMSPluginSystem::activeUser()));
        if (!$h) {
            return false;
        }
        $importer = haxcmsImportPickPlugin($h->contractImplementers('import.platform'), $platform);
        if (!$importer) {
            return false;
        }
        $title = (string) ($importer['title'] ?? $importer['id']);
        $accepts = isset($importer['input']) && is_array($importer['input']) ? $importer['input'] : array('url');
        $upload = haxcmsImportUploadedFile();
        $body = isset($context->body) && is_array($context->body) ? $context->body : array();
        $url = '';
        foreach (array('url', 'repoUrl') as $key) {
            if (isset($body[$key]) && is_string($body[$key]) && trim($body[$key]) !== '') {
                $url = trim($body[$key]);
                break;
            }
        }
        $siteName = null;
        if ($upload) {
            if (!in_array('upload', $accepts, true)) {
                haxcmsImportPluginSendError($context, 400, $title . ' does not take an uploaded file', 'INPUT');
                return true;
            }
            $fileName = isset($upload['name']) ? (string) $upload['name'] : '';
            $dot = strrpos($fileName, '.');
            $ext = $dot !== false ? strtolower(substr($fileName, $dot)) : '';
            $uploads = isset($importer['uploads']) && is_array($importer['uploads']) ? $importer['uploads'] : array();
            if ($uploads && !in_array($ext, $uploads, true)) {
                haxcmsImportPluginSendError($context, 400, $title . ' takes ' . implode(', ', $uploads) . ' files', 'INPUT');
                return true;
            }
            // Security (SEC-DOS): the conversion upload cap; the file is read into memory
            $maxBytes = HAXCMSSiteZip::maxUploadBytes();
            $size = @filesize($upload['tmp_name']);
            if ($size !== false && $size > $maxBytes) {
                haxcmsImportPluginSendError($context, 400, 'File exceeds the maximum upload size of ' . round($maxBytes / (1024 * 1024)) . ' MB', 'UPLOAD_SIZE');
                return true;
            }
            $bytes = @file_get_contents($upload['tmp_name']);
            if (!is_string($bytes)) {
                haxcmsImportPluginSendError($context, 400, 'Unable to read uploaded file');
                return true;
            }
            if (strlen($bytes) > $maxBytes) {
                haxcmsImportPluginSendError($context, 400, 'File exceeds the maximum upload size of ' . round($maxBytes / (1024 * 1024)) . ' MB', 'UPLOAD_SIZE');
                return true;
            }
            $input = array('files' => array(array('name' => $fileName, 'data' => base64_encode($bytes))));
            $siteName = haxcmsImportNameFromUpload($fileName);
        } elseif ($url !== '') {
            if (!in_array('url', $accepts, true)) {
                haxcmsImportPluginSendError($context, 400, $title . ' does not take a URL', 'INPUT');
                return true;
            }
            $input = array('url' => $url);
        } else {
            haxcmsImportPluginSendError($context, 400, in_array('upload', $accepts, true) ? 'missing `url` param or uploaded file' : 'missing `url` param', 'INPUT');
            return true;
        }
        try {
            $answers = $h->callContract('import.platform', 'convert', $input, array('only' => $importer['id']));
        } catch (\Throwable $e) {
            // Security (SEC-ROUTE): what went wrong inside the engine is not shown to the caller
            haxcmsImportPluginSendError($context, 422, $title . ' could not import this');
            return true;
        }
        $result = null;
        foreach ((array) $answers as $a) {
            if (is_array($a) && ($a['plugin'] ?? null) === $importer['id']) {
                $result = $a['result'] ?? null;
                break;
            }
        }
        if (!is_array($result)) {
            // the engine logged why (a thrown error is plugin health, not the person's to read)
            haxcmsImportPluginSendError($context, 422, $title . ' could not import this');
            return true;
        }
        if (isset($result['error']) && is_string($result['error']) && $result['error'] !== '') {
            haxcmsImportPluginSendError($context, 422, $result['error']);
            return true;
        }
        if (!isset($result['items']) || !is_array($result['items']) || count($result['items']) === 0) {
            haxcmsImportPluginSendError($context, 422, $title . ' found no pages to import');
            return true;
        }
        list($files, $warnings) = haxcmsImportPluginFiles($result['files'] ?? null);
        $sourceTitle = isset($result['title']) && is_string($result['title']) && trim($result['title']) !== '' ? trim($result['title']) : null;
        $site = isset($result['site']) && is_array($result['site']) ? $result['site'] : array();
        if ($sourceTitle !== null && empty($site['title'])) {
            $site['title'] = $sourceTitle;
        }
        $data = array(
            'items'    => $result['items'],
            'filename' => $siteName !== null ? $siteName : ($sourceTitle !== null ? $sourceTitle : $title),
            'files'    => (object) $files,
            'site'     => (object) $site,
            'importer' => $importer['id'],
        );
        if (($result['truncated'] ?? false) === true) {
            $data['truncated'] = true;
        }
        if (isset($result['stats']) && is_array($result['stats'])) {
            $data['stats'] = $result['stats'];
        }
        if ($warnings) {
            $data['warnings'] = array_map(function ($w) {
                return array('code' => 'file:not-staged', 'message' => $w['file'] . ': ' . $w['reason']);
            }, $warnings);
        }
        $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/system/api';
        SiteRouteUtils::sendFormattedResponse(
            array('status' => 200, 'data' => $data),
            array('statusCode' => 200, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
            $context->routeSuffix,
            $apiBasePath
        );
        return true;
    }
}
