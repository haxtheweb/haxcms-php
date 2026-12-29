<?php
include_once dirname(__FILE__) . '/../../Operations.php';
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../EntityRegistry.php';
include_once dirname(__FILE__) . '/../../FileStorage.php';
include_once dirname(__FILE__) . '/../../FilesDataStore.php';
if (!function_exists('haxcmsSiteFileCanonicalPath')) {
    function haxcmsSiteFileCanonicalPath($relativePath = '')
    {
        $normalizedPath = ltrim(SiteRouteUtils::normalizePathForResponse((string) $relativePath), '/');
        if ($normalizedPath == '') {
            return 'files';
        }
        if (strpos($normalizedPath, 'files/') === 0) {
            return $normalizedPath;
        }
        return 'files/' . $normalizedPath;
    }
}
if (!function_exists('haxcmsSiteFileUuidFromHash')) {
    function haxcmsSiteFileUuidFromHash($hash = '')
    {
        $normalizedHash = strtolower((string) $hash);
        if (strlen($normalizedHash) < 32) {
            return '';
        }
        return
            substr($normalizedHash, 0, 8) . '-' .
            substr($normalizedHash, 8, 4) . '-' .
            substr($normalizedHash, 12, 4) . '-' .
            substr($normalizedHash, 16, 4) . '-' .
            substr($normalizedHash, 20, 12);
    }
}
if (!function_exists('haxcmsSiteFileUuidSiteName')) {
    function haxcmsSiteFileUuidSiteName($site)
    {
        if (
            isset($site) &&
            isset($site->manifest) &&
            isset($site->manifest->metadata) &&
            isset($site->manifest->metadata->site) &&
            isset($site->manifest->metadata->site->name) &&
            is_string($site->manifest->metadata->site->name) &&
            $site->manifest->metadata->site->name != ''
        ) {
            return $site->manifest->metadata->site->name;
        }
        if (isset($site) && isset($site->name) && is_string($site->name) && $site->name != '') {
            return $site->name;
        }
        return 'site';
    }
}
if (!function_exists('haxcmsSiteDeterministicFileUuid')) {
    function haxcmsSiteDeterministicFileUuid($site, $relativePath = '', $fileSize = 0)
    {
        $canonicalPath = haxcmsSiteFileCanonicalPath($relativePath);
        $canonicalSize = (is_numeric($fileSize) && intval($fileSize) > 0) ? intval($fileSize) : 0;
        $identityString = haxcmsSiteFileUuidSiteName($site) . ':' . $canonicalPath . ':' . $canonicalSize;
        return haxcmsSiteFileUuidFromHash(hash('sha256', $identityString));
    }
}
if (!function_exists('haxcmsResolveRequestedFilePathFromUuid')) {
    function haxcmsResolveRequestedFilePathFromUuid($context, $fileUuid = '')
    {
        $rawToken = trim(rawurldecode((string) $fileUuid));
        if ($rawToken == '') {
            return '';
        }
        // D52: strict UUID only (Node canonical). Reject non-UUID tokens.
        // Previously this fell through to haxcmsSiteFileCanonicalPath for
        // non-UUID tokens, allowing raw file paths. Now returns false to
        // signal an invalid UUID format so the caller can send a 400 error.
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $rawToken) !== 1) {
            return false;
        }
        $site = isset($context->site) ? $context->site : null;
        $siteDirectory = SiteRouteUtils::getSiteDirectory($site);
        if ($siteDirectory == '') {
            return '';
        }
        $siteFilePath = $siteDirectory . '/files';
        $files = SiteRouteUtils::collectSiteFiles($site, $siteFilePath, '');
        foreach ($files as $file) {
            $relativePath = isset($file['relativePath']) ? (string) $file['relativePath'] : '';
            if ($relativePath == '') {
                continue;
            }
            $apiPath = 'files/' . $relativePath;
            $candidateUuid = haxcmsSiteDeterministicFileUuid(
                $site,
                $apiPath,
                isset($file['stats']['size']) ? intval($file['stats']['size']) : 0
            );
            if ($candidateUuid != '' && strcasecmp($candidateUuid, $rawToken) === 0) {
                return $apiPath;
            }
        }
        return '';
    }
}
return function ($context) {
    $body = $context->getBody();
    if (!is_array($body)) {
        $body = array();
    }
    unset($body['jwt']);
    unset($body['user_token']);
    unset($body['site_token']);
    $siteName = '';
    if (
        isset($context->site) &&
        isset($context->site->manifest) &&
        isset($context->site->manifest->metadata) &&
        isset($context->site->manifest->metadata->site) &&
        isset($context->site->manifest->metadata->site->name)
    ) {
        $siteName = (string) $context->site->manifest->metadata->site->name;
    }
    $fileUuid = $context->getParam('fileUuid', '');
    $method = strtoupper((string) $context->method);
    $operations = new Operations();
    $result = null;
    if ($method === 'POST') {
        if (!isset($body['site']) || !is_array($body['site'])) {
            $body['site'] = array();
        }
        // Security (SEC-ROUTE): force the site name to the resolved site so a
        // client cannot target a foreign site (IDOR defense-in-depth).
        $body['site']['name'] = $siteName;
        $siteToken = $context->getHeader('X-HAXCMS-Site-Token');
        if (!is_string($siteToken)) {
            $siteToken = '';
        }
        $body['site_token'] = $siteToken;
        if (isset($body['nodeId']) && (!isset($body['node']) || !isset($body['node']['id']))) {
            if (!isset($body['node']) || !is_array($body['node'])) {
                $body['node'] = array();
            }
            $body['node']['id'] = $body['nodeId'];
        }
        $operations->params = $body;
        $operations->rawParams = array_merge($body, $_FILES);
        $result = $operations->saveFile();
    } else if ($method === 'PATCH' || $method === 'DELETE') {
        // Security (SEC-ROUTE): force the site name to the resolved site.
        $body['siteName'] = $siteName;
        $siteToken = $context->getHeader('X-HAXCMS-Site-Token');
        if (!is_string($siteToken)) {
            $siteToken = '';
        }
        $body['site_token'] = $siteToken;
        // whether file operations are allowed is checked first, before the
        // uuid or the file, as haxcms-nodejs does (haxtheweb/issues#3394)
        if (isset($context->site) && !$operations->platformAllows($context->site, 'uploadMedia')) {
            SiteRouteUtils::sendFormattedResponse(
                array(
                    'message' => 'File operations are disabled for this site',
                ),
                array(
                    'statusCode' => 403,
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                ),
                $context->routeSuffix,
                $context->apiBasePath
            );
            return;
        }
        $patchOperation = '';
        if ($method === 'DELETE') {
            // DELETE deletes: an operation in the body never turns it into
            // another operation (haxcms-nodejs forces delete the same way)
            $body['operation'] = 'delete';
        }
        else if ($method === 'PATCH') {
            // an operation is a string, trimmed and lowercased as in
            // haxcms-nodejs; any other type counts as none
            if (isset($body['operation']) && is_string($body['operation'])) {
                $patchOperation = strtolower(trim($body['operation']));
            }
            $body['operation'] = $patchOperation;
            // D1: reject {operation:'delete'} on PATCH mirroring Node files.js
            // (1148-1153). File deletion must use DELETE /v1/files/{fileUuid}.
            if ($patchOperation === 'delete') {
                SiteRouteUtils::sendFormattedResponse(
                    array(
                        'message' => 'Use DELETE /x/api/v1/files/{fileUuid} for file deletion',
                    ),
                    array(
                        'statusCode' => 400,
                        'allowedFormats' => array('json'),
                        'defaultFormat' => 'json',
                    ),
                    $context->routeSuffix,
                    $context->apiBasePath
                );
                return;
            }
        }
        // #3043: resolve the file path from the UUID via the files.json
        // datastore (O(1) from the uuid index, stable UUID). This replaces
        // the old haxcmsResolveRequestedFilePathFromUuid directory walk +
        // n-hash recompute — THE fix for the sepia 'File not found for
        // fileUuid' bug (the deterministic UUID shifts when file size
        // changes; files.json gives stable persisted UUIDs).
        if ($fileUuid === '') {
            SiteRouteUtils::sendFormattedResponse(
                array(
                    'message' => 'File uuid is required and must be a valid UUID',
                ),
                array(
                    'statusCode' => 400,
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                ),
                $context->routeSuffix,
                $context->apiBasePath
            );
            return;
        }
        // Validate UUID format (D52: strict UUID only).
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', trim((string) $fileUuid)) !== 1) {
            SiteRouteUtils::sendFormattedResponse(
                array(
                    'message' => 'File uuid is required and must be a valid UUID',
                ),
                array(
                    'statusCode' => 400,
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                ),
                $context->routeSuffix,
                $context->apiBasePath
            );
            return;
        }
        $registry = new EntityRegistry($context->site);
        $fileStorage = FileStorage::registerOn($registry);
        $entity = $fileStorage->load($fileUuid);
        if ($entity === null) {
            SiteRouteUtils::sendFormattedResponse(
                array(
                    'message' => 'Requested file was not found',
                ),
                array(
                    'statusCode' => 404,
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                ),
                $context->routeSuffix,
                $context->apiBasePath
            );
            return;
        }
        // the file first, then the operation on it (haxcms-nodejs order)
        if ($method === 'PATCH' && $patchOperation === '') {
            SiteRouteUtils::sendFormattedResponse(
                array(
                    'message' => 'Operation is required',
                ),
                array(
                    'statusCode' => 400,
                    'allowedFormats' => array('json'),
                    'defaultFormat' => 'json',
                ),
                $context->routeSuffix,
                $context->apiBasePath
            );
            return;
        }
        // haxtheweb/issues#3525: put one file in a folder, the same move as
        // PATCH /x/api/v1/folders makes for several
        $isMove = $method === 'PATCH' && $patchOperation === 'move';
        $resolvedPath = (string) $entity->getPath();
        $body['path'] = $resolvedPath;
        $operations->params = $body;
        $operations->rawParams = $body;
        $result = $isMove
            ? $operations->changeFileFolders($context->site, function () use ($context, $body, $fileUuid, $operations) {
                if (!isset($body['folder']) || !is_string($body['folder'])) {
                    throw new FileFolderException('A folder to move the file to is required');
                }
                $moved = FileFolderOperations::moveFiles($context->site, array($fileUuid), $body['folder'], $operations->fileMoveOptions($body));
                $file = isset($moved['data']['files'][0])
                    ? $moved['data']['files'][0]
                    : (new FilesDataStore($context->site))->getByUuid(strtolower(trim((string) $fileUuid)));
                $moved['data'] = array('operation' => 'move') + $moved['data'] + array('path' => $file['path'], 'file' => $file);
                return $moved;
            })
            : $operations->fileOperation();
        // #3043: on DELETE, scrub the uuid from every page's
        // page.metadata.files (one manifest save) via the FileStorage adapter.
        // fileOperation() deletes the disk file + git-commits; this handles
        // the data-layer cleanup so 'used in' references stay clean.
        if ($method === 'DELETE' && is_array($result) && isset($result['status']) && $result['status'] === 200) {
            $fileStorage->delete($fileUuid);
            // the file's record leaving files/files.json belongs to this
            // delete: commit it now, so it is not left as an unsaved change
            // for the next unrelated commit (haxtheweb/issues#3593 T7).
            // haxcms-nodejs makes its one commit after this cleanup.
            $context->site->gitCommit('File deleted: ' . $resolvedPath);
        }
    } else {
        SiteRouteUtils::sendFormattedResponse(
            array('message' => 'Unsupported method for /v1/files'),
            array('statusCode' => 405, 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $context->routeSuffix,
            $context->apiBasePath
        );
        return;
    }
    if (is_array($result) && isset($result['__failed'])) {
        $failedData = array(
            'message' => $result['__failed']['message'],
        );
        // a refused upload type names the extension and the accepted ones
        if (isset($result['__failed']['refusal']) && is_array($result['__failed']['refusal'])) {
            foreach (array('code', 'params', 'extension', 'acceptedExtensions') as $key) {
                if (array_key_exists($key, $result['__failed']['refusal'])) {
                    $failedData[$key] = $result['__failed']['refusal'][$key];
                }
            }
        }
        // a rename refused for locked pages names them (haxtheweb/issues#3542 A3)
        if (intval($result['__failed']['status']) === 423 && isset($result['__failed']['lockedPages']) && is_array($result['__failed']['lockedPages'])) {
            $failedData['reason'] = 'locked';
            $failedData['lockedPages'] = $result['__failed']['lockedPages'];
        }
        // a move whose name is taken says which
        if (isset($result['__failed']['conflicts'])) {
            $failedData['conflicts'] = $result['__failed']['conflicts'];
        }
        SiteRouteUtils::sendFormattedResponse(
            $failedData,
            array(
                'statusCode' => intval($result['__failed']['status']),
                'allowedFormats' => array('json'),
                'defaultFormat' => 'json',
            ),
            $context->routeSuffix,
            $context->apiBasePath
        );
        return;
    }
    if (is_array($result) && isset($result['status']) && isset($result['data'])) {
        SiteRouteUtils::sendFormattedResponse(
            $result,
            array(
                'statusCode' => 200,
                'allowedFormats' => array('json'),
                'defaultFormat' => 'json',
                'envelope' => false,
            ),
            $context->routeSuffix,
            $context->apiBasePath
        );
        return;
    }
    SiteRouteUtils::sendFormattedResponse(
        array('status' => 200, 'data' => $result),
        array(
            'statusCode' => 200,
            'allowedFormats' => array('json'),
            'defaultFormat' => 'json',
            'envelope' => false,
        ),
        $context->routeSuffix,
        $context->apiBasePath
    );
};