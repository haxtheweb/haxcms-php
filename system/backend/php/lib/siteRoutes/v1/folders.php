<?php
include_once dirname(__FILE__) . '/../../Operations.php';
include_once dirname(__FILE__) . '/../SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../FileFolderOperations.php';
/**
 * /x/api/v1/folders (haxtheweb/issues#3525): the folders under a site's
 * files/. Same answers as haxcms-nodejs siteRoutes/v1/folders.js.
 */
return function ($context) {
    $site = isset($context->site) ? $context->site : null;
    $send = function ($payload, $status = 200, $envelope = true) use ($context) {
        SiteRouteUtils::sendFormattedResponse(
            $payload,
            array(
                'statusCode' => $status,
                'allowedFormats' => array('json'),
                'defaultFormat' => 'json',
                'envelope' => $envelope,
            ),
            $context->routeSuffix,
            $context->apiBasePath
        );
    };
    if (!isset($site) || !isset($site->manifest)) {
        $send(array('message' => 'Unable to resolve site context for /x/api/v1/folders'), 404);
        return;
    }
    $method = strtoupper((string) $context->method);
    if ($method === 'GET') {
        $store = new FilesDataStore($site);
        $store->reconcileMissingFromDisk();
        $orphans = array_column($store->flagOrphans(), 'path');
        $folders = FileFolders::listFolders($site, array_filter($store->getRecords(), function ($record) use ($orphans) {
            return !in_array($record['path'] ?? '', $orphans, true);
        }));
        $send(array(
            'count' => count($folders),
            'folders' => $folders,
            'links' => array('self' => $context->apiBasePath . '/v1/folders'),
        ));
        return;
    }
    $body = $context->getBody();
    if (!is_array($body)) {
        $body = array();
    }
    $folder = isset($body['folder']) ? $body['folder'] : null;
    $operation = isset($body['operation']) && is_string($body['operation']) ? strtolower(trim($body['operation'])) : '';
    $operations = new Operations();
    $result = $operations->changeFileFolders($site, function () use ($method, $site, $body, $folder, $operation, $operations) {
        if ($method === 'POST') {
            return FileFolderOperations::createFolder($site, $folder);
        }
        if ($method === 'DELETE') {
            return FileFolderOperations::deleteFolder($site, SiteRouteUtils::getQueryValue('folder', ''));
        }
        if ($operation === 'rename') {
            return FileFolderOperations::renameFolder($site, $folder, isset($body['newName']) ? $body['newName'] : null, $operations->fileMoveOptions($body));
        }
        if ($operation === 'move-files') {
            return FileFolderOperations::moveFiles($site, isset($body['files']) ? $body['files'] : null, $folder, $operations->fileMoveOptions($body));
        }
        throw new FileFolderException($operation === '' ? 'Operation is required' : 'Unsupported file operation');
    });
    if (isset($result['__failed'])) {
        $failed = $result['__failed'];
        $data = array('message' => $failed['message']);
        foreach (array('reason', 'lockedPages', 'conflicts') as $key) {
            if (isset($failed[$key])) {
                $data[$key] = $failed[$key];
            }
        }
        $send($data, intval($failed['status']));
        return;
    }
    $send($result, 200, false);
};
