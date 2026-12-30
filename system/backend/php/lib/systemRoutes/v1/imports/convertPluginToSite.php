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

if (!function_exists('haxcmsImportForgetUploads')) {
    /** The upload handles a request's input carries, forgotten once the plugin has answered. */
    function haxcmsImportForgetUploads($input)
    {
        foreach ((is_array($input) && isset($input['files']) && is_array($input['files'])) ? $input['files'] : array() as $f) {
            if (is_array($f) && isset($f['upload']) && is_string($f['upload'])) {
                HAXCMSPluginEngine::forgetUpload($f['upload']);
            }
        }
    }
}

if (!function_exists('haxcmsImportStageArchiveEntries')) {
    /**
     * Copy entries of the uploaded archive into the bulk-import staging root, a part at a time, under ctx->archive's
     * per-entry guards (haxtheweb/issues#3493). All of them in one call, so a gzipped tar is read once
     * (haxtheweb/issues#3585). $wanted is [[entry, name, inside?]], inside naming the archive in the archive that holds
     * the entry; returns [path] or [problem] for each, in order.
     * Parity: haxcms-nodejs stageArchiveEntries.
     */
    function haxcmsImportStageArchiveEntries($archivePath, $wanted)
    {
        $results = array();
        $copy = array();
        $root = haxcms_import_get_staging_root();
        foreach ($wanted as $i => $w) {
            $results[$i] = array('problem' => $archivePath ? 'copy failed' : 'no uploaded archive to copy it from');
            if (!$archivePath || $root === false) {
                continue;
            }
            // Security (SEC-SSRF, SEC-UPLOAD): an allowlisted extension, an unguessable name, created exclusively and
            // readable by the server user only, as haxcms_import_stage_bytes does
            $ext = haxcms_import_staged_extension($w['name']);
            $staged = $root . '/haxbi_' . bin2hex(random_bytes(16)) . ($ext !== '' ? '.' . $ext : '');
            $h = @fopen($staged, 'xb');
            if ($h === false) {
                continue;
            }
            fclose($h);
            @chmod($staged, 0600);
            $copy[$i] = array('entry' => $w['entry'], 'dest' => $staged, 'inside' => $w['inside'] ?? null);
        }
        if (!$copy) {
            return $results;
        }
        try {
            $done = HAXCMSPluginEngine::extractArchiveEntries(array('path' => $archivePath), array_values($copy), array('maxEntries' => HAXCMSPluginEngine::ARCHIVE_IMPORT_ENTRIES));
        } catch (\Throwable $e) {
            $done = array_fill(0, count($copy), array('problem' => $e->getMessage()));
        }
        foreach (array_keys($copy) as $n => $i) {
            if (!isset($done[$n]['problem'])) {
                $results[$i] = array('path' => $copy[$i]['dest']);
                continue;
            }
            @unlink($copy[$i]['dest']);
            // Security (SEC-ROUTE): only the reader's own message (an entry name and a limit), never a path
            $results[$i] = array('problem' => str_replace($root, '', $done[$n]['problem']));
        }
        return $results;
    }
}

if (!function_exists('haxcmsImportPluginFiles')) {
    /**
     * build.files for createSite from the plugin's files: a URL stays a URL, data is staged here, and an entry of the
     * uploaded archive is copied out of it into the staging root (haxtheweb/issues#3493).
     */
    function haxcmsImportPluginFiles($list, $archivePath = null)
    {
        $files = array();
        $warnings = array();
        $wanted = array();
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
            } elseif (isset($entry['entry']) && is_string($entry['entry']) && $entry['entry'] !== '') {
                $wanted[] = array('entry' => $entry['entry'], 'name' => $name, 'inside' => isset($entry['inside']) && is_string($entry['inside']) ? $entry['inside'] : null);
            }
        }
        foreach (haxcmsImportStageArchiveEntries($archivePath, $wanted) as $i => $staged) {
            if (isset($staged['path'])) {
                $files[$wanted[$i]['name']] = $staged['path'];
            } else {
                $warnings[] = array('file' => $wanted[$i]['name'], 'reason' => 'File could not be copied from the upload: ' . $staged['problem']);
            }
        }
        return array($files, $warnings);
    }
}

if (!function_exists('haxcmsImportKindName')) {
    /** Is this a kind of content as importers name them (quiz, assignment, pages, ...)? */
    function haxcmsImportKindName($kind)
    {
        return is_string($kind) && preg_match('/^[a-z][a-z0-9_-]{0,39}$/iD', $kind) === 1;
    }
}

if (!function_exists('haxcmsImportIncludeFrom')) {
    /**
     * The kinds of content a request asks to bring over (`include`,
     * haxtheweb/issues#3585): a list, or names separated by commas, as a
     * multipart form sends them. Returns null when none is named (everything
     * comes over), false when it is not a list of kind names.
     * Parity: haxcms-nodejs includeFrom.
     */
    function haxcmsImportIncludeFrom($body)
    {
        $given = is_array($body) && isset($body['include']) ? $body['include'] : null;
        if ($given === null || $given === '') {
            return null;
        }
        $list = is_string($given) ? explode(',', $given) : $given;
        if (!is_array($list) || !array_is_list($list) || count($list) > 50) {
            return false;
        }
        $kinds = array();
        foreach ($list as $entry) {
            $kind = is_string($entry) ? trim($entry) : '';
            if (!haxcmsImportKindName($kind)) {
                return false;
            }
            if (!in_array($kind, $kinds, true)) {
                $kinds[] = $kind;
            }
        }
        return $kinds ? $kinds : null;
    }
}

if (!function_exists('haxcmsImportPluginRequest')) {
    /**
     * The importer plugin a request names and the input to give it:
     * [h, importer, title, input, siteName]. Returns false when no enabled
     * importer plugin answers to that name, so the caller can refuse the
     * platform as it always has, and null once a refused input has been
     * answered here.
     */
    function haxcmsImportPluginRequest($context, $platform)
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
        $include = haxcmsImportIncludeFrom($body);
        if ($include === false) {
            haxcmsImportPluginSendError($context, 400, '`include` must be a list of kinds of content', 'INPUT');
            return null;
        }
        $siteName = null;
        $uploadPath = null;
        if ($upload) {
            if (!in_array('upload', $accepts, true)) {
                haxcmsImportPluginSendError($context, 400, $title . ' does not take an uploaded file', 'INPUT');
                return null;
            }
            $fileName = isset($upload['name']) ? (string) $upload['name'] : '';
            $dot = strrpos($fileName, '.');
            $ext = $dot !== false ? strtolower(substr($fileName, $dot)) : '';
            $uploads = isset($importer['uploads']) && is_array($importer['uploads']) ? $importer['uploads'] : array();
            if ($uploads && !in_array($ext, $uploads, true)) {
                haxcmsImportPluginSendError($context, 400, $title . ' takes ' . implode(', ', $uploads) . ' files', 'INPUT');
                return null;
            }
            // Security (SEC-DOS): the conversion upload cap, on the file as saved
            $maxBytes = HAXCMSSiteZip::maxUploadBytes();
            $size = @filesize($upload['tmp_name']);
            if ($size === false) {
                haxcmsImportPluginSendError($context, 400, 'Unable to read uploaded file');
                return null;
            }
            if ($size > $maxBytes) {
                haxcmsImportPluginSendError($context, 400, 'File exceeds the maximum upload size of ' . round($maxBytes / (1024 * 1024)) . ' MB', 'UPLOAD_SIZE');
                return null;
            }
            // the plugin gets a handle to the saved file, never its bytes: ctx->archive reads it in place and media comes
            // back as entries for core to copy (haxtheweb/issues#3493)
            $uploadPath = $upload['tmp_name'];
            $input = array('files' => array(array('name' => $fileName, 'upload' => HAXCMSPluginEngine::registerUpload($upload['tmp_name']), 'size' => $size)));
            $siteName = haxcmsImportNameFromUpload($fileName);
        } elseif ($url !== '') {
            if (!in_array('url', $accepts, true)) {
                haxcmsImportPluginSendError($context, 400, $title . ' does not take a URL', 'INPUT');
                return null;
            }
            $input = array('url' => $url);
        } else {
            haxcmsImportPluginSendError($context, 400, in_array('upload', $accepts, true) ? 'missing `url` param or uploaded file' : 'missing `url` param', 'INPUT');
            return null;
        }
        if ($include) {
            $input['include'] = $include;
        }
        return array($h, $importer, $title, $input, $siteName, $uploadPath);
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
        $ask = haxcmsImportPluginRequest($context, $platform);
        if ($ask === false) {
            return false;
        }
        if ($ask === null) {
            return true;
        }
        list($h, $importer, $title, $input, $siteName, $uploadPath) = $ask;
        try {
            $answers = $h->callContract('import.platform', 'convert', $input, array('only' => $importer['id']));
        } catch (\Throwable $e) {
            // Security (SEC-ROUTE): what went wrong inside the engine is not shown to the caller
            haxcmsImportPluginSendError($context, 422, $title . ' could not import this');
            return true;
        } finally {
            haxcmsImportForgetUploads($input);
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
        list($files, $warnings) = haxcmsImportPluginFiles($result['files'] ?? null, $uploadPath);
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

if (!function_exists('haxcmsImportInspectCounts')) {
    /** The counts a plugin gave: non-negative whole numbers by kind name. */
    function haxcmsImportInspectCounts($kinds)
    {
        $out = array();
        if (!is_array($kinds)) {
            return $out;
        }
        foreach ($kinds as $kind => $n) {
            if (haxcmsImportKindName($kind) && is_int($n) && $n >= 0) {
                $out[$kind] = $n;
            }
        }
        return $out;
    }
}

if (!function_exists('haxcmsImportInspectSelectable')) {
    /** The kinds a person can leave out: those the plugin says it can, that it also counted. */
    function haxcmsImportInspectSelectable($list, array $counts)
    {
        $out = array();
        foreach (is_array($list) ? $list : array() as $kind) {
            if (is_string($kind) && array_key_exists($kind, $counts) && !in_array($kind, $out, true)) {
                $out[] = $kind;
            }
        }
        return $out;
    }
}

if (!function_exists('haxcmsImportInspectOutline')) {
    /** The outline a plugin gave, titles only, as text, no deeper than six levels. */
    function haxcmsImportInspectOutline($list, $depth = 0)
    {
        if (!is_array($list) || $depth >= 6) {
            return array();
        }
        $out = array();
        foreach ($list as $node) {
            if (!is_array($node) || !isset($node['title']) || !is_string($node['title'])) {
                continue;
            }
            $entry = array('title' => $node['title']);
            $children = haxcmsImportInspectOutline($node['children'] ?? null, $depth + 1);
            if ($children) {
                $entry['children'] = $children;
            }
            $out[] = $entry;
        }
        return $out;
    }
}

if (!function_exists('haxcmsImportInspectPlugin')) {
    /**
     * Count what an importer plugin would bring over, before importing
     * (import.platform inspect, haxtheweb/issues#3364). Takes the same request
     * as the import; nothing is staged and no file data comes back. An importer
     * without inspect answers counted false, and the screen imports without
     * showing counts. Returns false when no enabled importer plugin answers to
     * that name. Parity: haxcms-nodejs inspectPluginImport.
     */
    function haxcmsImportInspectPlugin($context, $platform)
    {
        $ask = haxcmsImportPluginRequest($context, $platform);
        if ($ask === false) {
            return false;
        }
        if ($ask === null) {
            return true;
        }
        list($h, $importer, $title, $input, $siteName) = $ask;
        $data = array('importer' => $importer['id'], 'filename' => $siteName);
        try {
            $answers = $h->callContract('import.platform', 'inspect', $input, array('only' => $importer['id']));
        } catch (\Throwable $e) {
            // Security (SEC-ROUTE): what went wrong inside the engine is not shown to the caller
            haxcmsImportPluginSendError($context, 422, $title . ' could not read this');
            return true;
        } finally {
            haxcmsImportForgetUploads($input);
        }
        $result = null;
        foreach ((array) $answers as $a) {
            if (is_array($a) && ($a['plugin'] ?? null) === $importer['id']) {
                $result = $a['result'] ?? null;
                break;
            }
        }
        if (!is_array($result)) {
            // no answer: the importer has no inspect (optional), or it failed and the
            // engine logged why; either way the import itself still runs, uncounted
            $data['counted'] = false;
            haxcmsImportInspectSend($context, $data);
            return true;
        }
        if (isset($result['error']) && is_string($result['error']) && $result['error'] !== '') {
            haxcmsImportPluginSendError($context, 422, $result['error']);
            return true;
        }
        $data['counted'] = true;
        $counts = haxcmsImportInspectCounts($result['kinds'] ?? null);
        $data['kinds'] = (object) $counts;
        $selectable = haxcmsImportInspectSelectable($result['selectable'] ?? null, $counts);
        if ($selectable) {
            $data['selectable'] = $selectable;
        }
        if (isset($result['title']) && is_string($result['title']) && trim($result['title']) !== '') {
            $data['title'] = trim($result['title']);
        }
        if ($data['filename'] === null) {
            $data['filename'] = isset($data['title']) ? $data['title'] : $title;
        }
        $data['outline'] = haxcmsImportInspectOutline($result['outline'] ?? null);
        if (isset($result['warnings']) && is_array($result['warnings'])) {
            $warnings = array_values(array_filter($result['warnings'], function ($w) {
                return is_string($w) && $w !== '';
            }));
            $data['warnings'] = array_slice($warnings, 0, 100);
        }
        haxcmsImportInspectSend($context, $data);
        return true;
    }
}

if (!function_exists('haxcmsImportInspectSend')) {
    function haxcmsImportInspectSend($context, array $data)
    {
        $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/system/api';
        SiteRouteUtils::sendFormattedResponse(
            array('status' => 200, 'data' => $data),
            array('statusCode' => 200, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
            $context->routeSuffix,
            $apiBasePath
        );
    }
}
