<?php
include_once dirname(__FILE__) . '/../MediaSettingsService.php';
include_once dirname(__FILE__) . '/../FilesDataStore.php';
include_once dirname(__FILE__) . '/../FileContentScanner.php';
include_once dirname(__FILE__) . '/../FileReferenceRewrite.php';
include_once dirname(__FILE__) . '/../pptxDeckHelper.php';
/**
 * #3043: After a file operation (compress, scale, sepia, rotate-90,
 * convert-jpg, rename, duplicate), upsert the updated record into the
 * per-site files.json datastore so the uuid's metadata (size, dimensions,
 * mtime, fullUrl cache-buster) is current.
 *
 * For in-place transforms (compress, scale, sepia, black-and-white,
 * rotate-90) the uuid is preserved — files.json owns identity (hybrid
 * model), so the uuid stays stable across size/content changes while
 * the metadata updates. For new-path operations (convert-jpg to a new
 * filename, duplicate) a new uuid is assigned from the new path+size.
 */
trait OperationsRouteFileOperation {
  /**
   * Upsert a file record into files.json after an operation. Builds a
   * fresh record from disk (current size/dimensions/mtime) and preserves
   * the existing uuid when the path was already indexed (in-place transforms).
   *
   * @param mixed $site The site context.
   * @param string $normalizedPath The 'files/...' API path of the file.
   * @param string|null $oldNormalizedPath For rename: the pre-rename path
   *   so the existing uuid can be carried over to the new path.
   * @return array|null the record as stored, or null when the file is gone
   */
  private function upsertFileRecordInDataStore($site, $normalizedPath, $oldNormalizedPath = null) {
    $dataStore = new FilesDataStore($site);
    // Look up the existing uuid. For in-place ops this is the same path;
    // for rename, look up by the OLD path (the file moved).
    $lookupPath = $oldNormalizedPath !== null ? $oldNormalizedPath : $normalizedPath;
    $existing = $dataStore->getByPath($lookupPath);
    $existingUuid = '';
    if (is_array($existing) && isset($existing['uuid'])) {
      $existingUuid = (string) $existing['uuid'];
    }
    // Build a fresh record from disk (new size, dimensions, mtime, fullUrl).
    $record = $dataStore->buildFileRecordFromDisk($normalizedPath);
    if (!is_array($record)) {
      return null;
    }
    // Preserve the existing uuid for in-place transforms / rename (hybrid
    // model: files.json owns identity, uuid stable across content changes).
    if ($existingUuid !== '' && isset($record['uuid'])) {
      $record['uuid'] = $existingUuid;
    }
    $dataStore->upsertRecord($record);
    // For rename: remove the old-path record if the uuid changed or the
    // old path is now stale. The path index rebuilds on upsert, but if the
    // old path had a different uuid (edge case), scrub it.
    if ($oldNormalizedPath !== null && $oldNormalizedPath !== $normalizedPath) {
      $oldRecord = $dataStore->getByPath($oldNormalizedPath);
      if (is_array($oldRecord) && isset($oldRecord['uuid']) && $oldRecord['uuid'] !== $existingUuid) {
        $dataStore->removeRecord($oldRecord['uuid']);
      }
    }
    return $record;
  }
  private function isPageLockedForRename($page) {
    return is_object($page) && isset($page->metadata) && is_object($page->metadata) &&
      isset($page->metadata->locked) && ($page->metadata->locked === true || $page->metadata->locked === 'true');
  }
  /**
   * haxtheweb/issues#3542 A3: the pages (and site metadata) that name a file
   * about to be renamed, with what each becomes. Nothing is written here.
   * Same as haxcms-nodejs files.js planFileReferenceRename.
   */
  private function planFileReferenceRename($site, $fromPath, $toPath) {
    $pages = array();
    $items = isset($site->manifest->items) && is_array($site->manifest->items) ? $site->manifest->items : array();
    foreach ($items as $item) {
      if (!is_object($item) || !isset($item->id) || $item->id === '') {
        continue;
      }
      $page = $site->loadNode($item->id);
      if (!$page) {
        continue;
      }
      $html = '';
      try {
        $html = (string) $site->getPageContent($page);
      }
      catch (\Throwable $e) {
        $html = '';
      }
      $rewritten = FileReferenceRewrite::rewriteHtml($html, $fromPath, $toPath);
      // a deep copy, changed without touching the loaded page
      $metadata = isset($page->metadata) && is_object($page->metadata)
        ? json_decode(json_encode($page->metadata))
        : new stdClass();
      if (!is_object($metadata)) {
        $metadata = new stdClass();
      }
      $metadataCount = FileReferenceRewrite::rewriteMetadata($metadata, $fromPath, $toPath);
      if ($rewritten['count'] > 0 || $metadataCount > 0) {
        $pages[] = array(
          'page' => $page,
          'previous' => $html,
          'content' => $rewritten['count'] > 0 ? $rewritten['content'] : $html,
          'contentChanged' => $rewritten['count'] > 0,
          'metadata' => $metadata,
        );
      }
    }
    $siteMetadata = isset($site->manifest->metadata) && is_object($site->manifest->metadata)
      ? json_decode(json_encode($site->manifest->metadata))
      : null;
    $siteCount = is_object($siteMetadata)
      ? FileReferenceRewrite::rewriteMetadata($siteMetadata, $fromPath, $toPath)
      : 0;
    return array('pages' => $pages, 'siteMetadata' => $siteCount > 0 ? $siteMetadata : null);
  }
  /**
   * Write a rename plan through the content write path: each page's file, its
   * files list ("used in"), its metadata and alternate formats, then
   * site.json once. The caller commits. True, or a __failed array.
   */
  private function applyFileReferenceRename($site, array $plan) {
    $now = time();
    foreach ($plan['pages'] as $entry) {
      $page = $entry['page'];
      if ($entry['contentChanged']) {
        $siteDirectory = $site->directory . '/' . $site->manifest->metadata->site->name . '/';
        if ($page->writeLocation($entry['content'], $siteDirectory) === false) {
          return array(
            '__failed' => array(
              'status' => 500,
              'message' => 'failed to write',
            )
          );
        }
      }
      $page->metadata = $entry['metadata'];
      FileContentScanner::rebuildPageFilesUuids($site, $page, $entry['content']);
      $page->metadata->updated = $now;
      $site->updateNode($page, false);
      if (method_exists($site, 'writePageAlternateFormats')) {
        $site->writePageAlternateFormats($page, $entry['content']);
      }
    }
    if ($plan['siteMetadata'] !== null) {
      foreach (get_object_vars($plan['siteMetadata']) as $key => $value) {
        if ($key !== '__proto__' && $key !== 'constructor' && $key !== 'prototype') {
          $site->manifest->metadata->{$key} = $value;
        }
      }
    }
    if (count($plan['pages']) > 0 || $plan['siteMetadata'] !== null) {
      if (isset($site->manifest->metadata->site) && is_object($site->manifest->metadata->site)) {
        $site->manifest->metadata->site->updated = $now;
      }
      $site->manifest->save(false);
    }
    return true;
  }
  /**
   * The response's file record carries the uuid files.json keeps for it, so
   * a caller can act on the file right away by that uuid (a rename keeps its
   * uuid; the record built from disk would have a new one). Same as
   * haxcms-nodejs files.js (haxtheweb/issues#3520).
   */
  private function syncResponseUuid(&$fileRecord, $stored) {
    if (is_array($fileRecord) && is_array($stored) && isset($stored['uuid']) && (string) $stored['uuid'] !== '') {
      $fileRecord['uuid'] = (string) $stored['uuid'];
    }
  }
  /**
   * Shared gate for file mutations (fileOperation, replaceFileContent):
   * site token, site name, rate limit, site lookup and the uploadMedia
   * platform feature, then the configured JPEG quality. Returns either a
   * __failed array or array('site' => ..., 'jpegQuality' => ...).
   */
  private function fileOperationGate() {
    if (isset($this->params['site_token']) && !isset($this->params['site']) && !isset($this->params['siteName'])) {
      $tmp = explode('?siteName=', $this->params['site_token']);
      if (count($tmp) == 2) {
        $this->params['site_token'] = $tmp[0];
        $this->params['siteName'] = $tmp[1];
      }
    }
    $siteName = '';
    if (isset($this->params['site']) && isset($this->params['site']['name'])) {
      $siteName = (string) $this->params['site']['name'];
    }
    else if (isset($this->params['siteName'])) {
      $siteName = (string) $this->params['siteName'];
    }
    if (!isset($this->params['site_token'])) {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'Missing site token',
        )
      );
    }
    if ($siteName == '') {
      return array(
        '__failed' => array(
          'status' => 400,
          'message' => 'Missing site name',
        )
      );
    }
    if (!$GLOBALS['HAXCMS']->validateRequestToken($this->params['site_token'], $this->getSiteTokenUserName() . ':' . $siteName)) {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'Invalid site token',
        )
      );
    }
    $rateCheck = $this->checkFileOpsRateLimit(
      $GLOBALS['HAXCMS']->getActiveUserName(),
      $siteName
    );
    if ($rateCheck !== null) {
      return $rateCheck;
    }
    $site = $GLOBALS['HAXCMS']->loadSite($siteName);
    if (!$site) {
      return array(
        '__failed' => array(
          'status' => 404,
          'message' => 'Site not found',
        )
      );
    }
    if (!$this->platformAllows($site, 'uploadMedia')) {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'File operations are disabled for this site',
        )
      );
    }
    $mediaSettings = array();
    try {
      $mediaSettings = HAXCMSMediaSettingsService::readMediaSettings($GLOBALS['HAXCMS']);
    }
    catch (Exception $e) {
      $mediaSettings = array();
    }
    $jpegQuality = null;
    if (is_array($mediaSettings) && array_key_exists('jpegQuality', $mediaSettings)) {
      $jpegQuality = $mediaSettings['jpegQuality'];
    }
    return array('site' => $site, 'jpegQuality' => $jpegQuality);
  }
  /**
   * Whether an upload's temp path came from this request. Kept as its own
   * method so tests can supply a fixture file.
   */
  protected function isReplaceUploadSource($tmpPath) {
    return is_string($tmpPath) && $tmpPath !== '' && is_uploaded_file($tmpPath);
  }
  /**
   * POST /x/api/v1/files/{fileUuid}/content (replaceFileContent): replace a
   * JPG, PNG or WebP image's pixels with an uploaded image (the browser-made
   * crop from haxtheweb/issues#1149), keeping its uuid, path and name.
   * Security (SEC-UPLOAD): the upload is never written to files/ as sent; it
   * is decoded and re-encoded into the existing file's own format, so the
   * bytes on disk always match the file's extension. Mirrors haxcms-nodejs.
   */
  public function replaceFileContent() {
    $gate = $this->fileOperationGate();
    if (isset($gate['__failed'])) {
      return $gate;
    }
    $site = $gate['site'];
    $jpegQuality = $gate['jpegQuality'];
    $upload = null;
    if (isset($this->rawParams['upload']) && is_array($this->rawParams['upload'])) {
      $upload = $this->rawParams['upload'];
    }
    if (
      !is_array($upload) ||
      !isset($upload['tmp_name']) ||
      is_array($upload['tmp_name']) ||
      (isset($upload['error']) && intval($upload['error']) !== UPLOAD_ERR_OK) ||
      !$this->isReplaceUploadSource($upload['tmp_name'])
    ) {
      return array(
        '__failed' => array(
          'status' => 400,
          'message' => 'Missing file upload',
        )
      );
    }
    $requestedPath = isset($this->params['path']) ? $this->params['path'] : '';
    $pathResult = $this->resolveSiteFileOperationPath($site, $requestedPath);
    if (!$pathResult['valid']) {
      return array(
        '__failed' => array(
          'status' => $pathResult['status'],
          'message' => $pathResult['message'],
        )
      );
    }
    // DRAFT plugin platform: file.before.save for the file whose content is about to be replaced
    $pluginSubject = $this->pluginFileSubject($site, $pathResult, 'replace-content');
    if ($pluginSubject !== null) {
      $pre = HAXCMSPluginSystem::before($site, 'file', $pluginSubject, $pluginSubject, array(
        'user' => HAXCMSPluginSystem::userRecord($this->getSiteTokenUserName()),
      ));
      if (!empty($pre['veto'])) {
        return HAXCMSPluginSystem::vetoFailure($pre['veto']);
      }
    }
    $replaceResult = $this->replaceImageContentInPlaceFile(
      $pathResult['resolvedPath'],
      $upload['tmp_name'],
      $jpegQuality
    );
    if (!$replaceResult['success']) {
      return array(
        '__failed' => array(
          'status' => $replaceResult['status'],
          'message' => $replaceResult['message'],
        )
      );
    }
    $fileRecord = $this->buildSiteFileRecord(
      $site,
      $pathResult['resolvedPath'],
      $pathResult['normalizedPath']
    );
    $site->gitCommit('File content replaced: ' . $pathResult['normalizedPath']);
    // in-place change: files.json keeps the uuid, size/dimensions/mtime refresh
    $this->upsertFileRecordInDataStore($site, $pathResult['normalizedPath']);
    $dataStore = new FilesDataStore($site);
    $stored = $dataStore->getByPath($pathResult['normalizedPath']);
    if (is_array($stored) && isset($stored['uuid'])) {
      $fileRecord['uuid'] = (string) $stored['uuid'];
    }
    if ($pluginSubject !== null) {
      try {
        HAXCMSPluginSystem::after($site, 'file', array_merge($pluginSubject, array('size' => isset($fileRecord['size']) ? (int) $fileRecord['size'] : 0)), $pluginSubject, array(
          'user' => HAXCMSPluginSystem::userRecord($this->getSiteTokenUserName()),
        ));
      } catch (\Throwable $e) {
        error_log('HAXcms plugins: file after hooks failed: ' . $e->getMessage());
      }
    }
    return array(
      'status' => 200,
      'data' => array(
        'operation' => 'replace-content',
        'path' => $pathResult['normalizedPath'],
        'file' => $fileRecord,
      )
    );
  }
  /**
   * DRAFT plugin platform (spec/06): file.before.save / file.after.save around a change to an existing file and
   * file.before.delete / file.after.delete around a delete. A veto refuses the operation before the file is
   * touched. With no active plugin nothing runs; what a hook returns is not applied.
   * @return array|null the subject for the hooks, or null when no plugin listens
   */
  private function pluginFileSubject($site, array $pathResult, $operation) {
    if (getenv('HAXCMS_PLUGINS') === 'off') {
      return null;
    }
    include_once __DIR__ . '/../plugins/HAXCMSPluginSystem.php';
    if (!HAXCMSPluginSystem::listening($site)) {
      return null;
    }
    $record = $this->buildSiteFileRecord($site, $pathResult['resolvedPath'], $pathResult['normalizedPath']);
    return array(
      'id' => isset($record['uuid']) ? $record['uuid'] : null,
      'name' => isset($record['name']) ? (string) $record['name'] : basename($pathResult['normalizedPath']),
      'path' => isset($record['path']) ? (string) $record['path'] : $pathResult['normalizedPath'],
      'mimeType' => isset($record['mimetype']) ? (string) $record['mimetype'] : '',
      'size' => isset($record['size']) ? (int) $record['size'] : 0,
      'operation' => $operation,
    );
  }

  public function fileOperation() {
    // what the after hook needs, set once the before hooks have let the operation through: [site, subject, deleted]
    $event = null;
    $result = $this->runFileOperation($event);
    if (is_array($event) && is_array($result) && !isset($result['__failed'])) {
      // a rename's record is the file under its new name, so the hooks and
      // the log see what it became ("File renamed: old → new")
      $record = $event[1];
      if (
        isset($event[1]['operation']) && $event[1]['operation'] === 'rename' &&
        isset($result['data']['file']) && is_array($result['data']['file'])
      ) {
        $file = $result['data']['file'];
        $record = array_merge($event[1], array(
          'id' => isset($file['uuid']) ? $file['uuid'] : $event[1]['id'],
          'name' => isset($file['name']) ? (string) $file['name'] : $event[1]['name'],
          'path' => isset($file['path']) ? (string) $file['path'] : $event[1]['path'],
        ));
      }
      try {
        HAXCMSPluginSystem::after($event[0], 'file', $record, $event[2] ? null : $event[1], array(
          'delete' => $event[2],
          'user' => HAXCMSPluginSystem::userRecord($this->getSiteTokenUserName()),
        ));
      } catch (\Throwable $e) {
        // the file operation is done; a plugin failing afterwards never undoes it
        error_log('HAXcms plugins: file after hooks failed: ' . $e->getMessage());
      }
    }
    return $result;
  }

  private function runFileOperation(&$pluginEvent) {
    $gate = $this->fileOperationGate();
    if (isset($gate['__failed'])) {
      return $gate;
    }
    $site = $gate['site'];
    $jpegQuality = $gate['jpegQuality'];
    $operation = isset($this->params['operation']) ? trim((string) $this->params['operation']) : '';
    if (!in_array($operation, array('delete', 'rename', 'convert-jpg', 'scale', 'sepia', 'black-and-white', 'rotate-90', 'compress', 'duplicate', 'convert-pptx-deck'), true)) {
      return array(
        '__failed' => array(
          'status' => 400,
          'message' => 'Unsupported file operation',
        )
      );
    }
    $requestedPath = '';
    if (isset($this->params['path'])) {
      $requestedPath = $this->params['path'];
    }
    else if (isset($this->params['filePath'])) {
      $requestedPath = $this->params['filePath'];
    }
    else if (isset($this->params['file'])) {
      $requestedPath = $this->params['file'];
    }
    if (is_array($requestedPath) || is_object($requestedPath)) {
      return array(
        '__failed' => array(
          'status' => 400,
          'message' => 'Only a single file path is allowed per request',
        )
      );
    }
    $pathResult = $this->resolveSiteFileOperationPath($site, $requestedPath);
    if (!$pathResult['valid']) {
      return array(
        '__failed' => array(
          'status' => $pathResult['status'],
          'message' => $pathResult['message'],
        )
      );
    }
    $pluginSubject = $this->pluginFileSubject($site, $pathResult, $operation);
    if ($pluginSubject !== null) {
      $pluginGone = $operation === 'delete';
      $pre = HAXCMSPluginSystem::before($site, 'file', $pluginSubject, $pluginGone ? null : $pluginSubject, array(
        'delete' => $pluginGone,
        'user' => HAXCMSPluginSystem::userRecord($this->getSiteTokenUserName()),
      ));
      if (!empty($pre['veto'])) {
        return HAXCMSPluginSystem::vetoFailure($pre['veto']);
      }
      $pluginEvent = array($site, $pluginSubject, $pluginGone);
    }
    if ($operation == 'convert-pptx-deck') {
      // The .pptx stays where it was uploaded in files/ (no move). The deck
      // folder files/decks/<name>/ gets only deck.json + extracted media.
      // The manifest's pptx field references the original files/ path.
      $sourceExtension = strtolower(pathinfo($pathResult['normalizedPath'], PATHINFO_EXTENSION));
      if ($sourceExtension !== 'pptx') {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'convert-pptx-deck requires a .pptx file',
          )
        );
      }
      $firstBytes = @file_get_contents($pathResult['resolvedPath'], false, null, 0, 4);
      if ($firstBytes === false || strlen($firstBytes) < 4 || substr($firstBytes, 0, 2) !== 'PK') {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'File is not a valid .pptx (missing ZIP signature)',
          )
        );
      }
      try {
        $deckData = haxcmsSystemBuildPptxDeckManifest($pathResult['resolvedPath']);
      } catch (\Exception $e) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'Error processing PPTX: ' . HAXCMSClientErrorMessage::detail($e),
          )
        );
      }
      $manifestSlides = $deckData['slides'];
      $extractedFiles = $deckData['extractedFiles'];
      // Derive the deck folder name from the .pptx filename: strip extension,
      // sanitize to alphanumeric/hyphen/underscore.
      $baseDeckName = preg_replace('/\.pptx$/i', '', basename($pathResult['normalizedPath']));
      $baseDeckName = preg_replace('/[^a-zA-Z0-9\-_]/', '-', $baseDeckName);
      if ($baseDeckName === '' || $baseDeckName === null) {
        $baseDeckName = 'deck';
      }
      // Uniquify the deck folder name (-1, -2, ... matching archiveSite pattern)
      // so a repeated convert never silently overwrites a prior deck's files.
      $deckName = $baseDeckName;
      $deckCounter = 1;
      while (is_dir($pathResult['filesRoot'] . '/decks/' . $deckName)) {
        $deckName = $baseDeckName . '-' . $deckCounter;
        $deckCounter++;
      }
      $deckDirAbsolute = $pathResult['filesRoot'] . '/decks/' . $deckName;
      $deckDirRelative = 'files/decks/' . $deckName;
      // Create the deck directory (Symfony Filesystem::mkdir is recursive)
      if (isset($GLOBALS['fileSystem']) && is_object($GLOBALS['fileSystem'])) {
        $GLOBALS['fileSystem']->mkdir($deckDirAbsolute);
      } else {
        @mkdir($deckDirAbsolute, 0777, true);
      }
      // Write extracted media to the deck folder (basename strips path components)
      foreach ($extractedFiles as $fileReference => $extracted) {
        $destName = basename($fileReference);
        @file_put_contents($deckDirAbsolute . '/' . $destName, base64_decode($extracted['buffer']));
      }
      // Rewrite slide image src from the converter's deck-agnostic default
      // (files/pptx-media/) to where the media actually landed (files/decks/<name>/)
      $deckSlides = array();
      foreach ($manifestSlides as $slide) {
        $slideHtml = is_string($slide['html'])
          ? str_replace('files/pptx-media/', 'files/decks/' . $deckName . '/', $slide['html'])
          : $slide['html'];
        $deckSlides[] = array(
          'number' => $slide['number'],
          'title'  => $slide['title'],
          'html'   => $slideHtml,
          'notes'  => $slide['notes'],
        );
      }
      // The manifest's pptx field references the ORIGINAL files/ path (not
      // files/decks/<name>/original.pptx) since the .pptx was never moved.
      $deckManifest = array(
        'title'  => $deckName,
        'source' => basename($pathResult['normalizedPath']),
        'pptx'   => $pathResult['normalizedPath'],
        'slides' => $deckSlides,
      );
      @file_put_contents(
        $deckDirAbsolute . '/deck.json',
        json_encode($deckManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
      );
      // Register deck.json + extracted media in the per-site files.json index
      // via FilesDataStore so they are immediately discoverable via
      // /x/api/v1/files. The original .pptx record is already there from the
      // upload (unchanged).
      $dataStore = new FilesDataStore($site);
      $deckJsonRecord = $dataStore->buildFileRecordFromDisk($deckDirRelative . '/deck.json');
      if ($deckJsonRecord !== null) {
        $dataStore->upsertRecord($deckJsonRecord);
      }
      foreach ($extractedFiles as $fileReference => $extracted) {
        $destName = basename($fileReference);
        $mediaRecord = $dataStore->buildFileRecordFromDisk($deckDirRelative . '/' . $destName);
        if ($mediaRecord !== null) {
          $dataStore->upsertRecord($mediaRecord);
        }
      }
      $site->gitCommit(
        'PPTX deck converted: ' .
        $pathResult['normalizedPath'] .
        ' -> ' .
        $deckDirRelative . '/deck.json'
      );
      return array(
        'status' => 200,
        'data' => array(
          'operation' => $operation,
          'deckPath'  => $deckDirRelative . '/deck.json',
          'embedHtml' => '<slide-deck source="' . $deckDirRelative . '/deck.json"></slide-deck>',
          'manifest'  => $deckManifest,
        )
      );
    }
    if ($operation == 'delete') {
      if (!@unlink($pathResult['resolvedPath'])) {
        return array(
          '__failed' => array(
            'status' => 500,
            'message' => 'Unable to delete file',
          )
        );
      }
      $site->gitCommit('File deleted: ' . $pathResult['normalizedPath']);
      return array(
        'status' => 200,
        'data' => array(
          'operation' => $operation,
          'path' => $pathResult['normalizedPath'],
          'deleted' => true,
        )
      );
    }
    if ($operation == 'rename') {
      $renameValue = '';
      if (isset($this->params['newName'])) {
        $renameValue = $this->params['newName'];
      }
      else if (isset($this->params['name'])) {
        $renameValue = $this->params['name'];
      }
      else if (isset($this->params['value'])) {
        $renameValue = $this->params['value'];
      }
      $renameResult = $this->buildRenamedFilePath($pathResult, $renameValue);
      if (!$renameResult['valid']) {
        return array(
          '__failed' => array(
            'status' => $renameResult['status'],
            'message' => $renameResult['message'],
          )
        );
      }
      // haxtheweb/issues#3542 A3: a rename is not an edit of the pages that
      // use the file, but a locked page is never written. Like the other bulk
      // content writes (block operations answer 423 for a locked page), the
      // rename is refused before anything moves, naming the locked pages, so
      // no page is left pointing at a file that is gone.
      $plan = $this->planFileReferenceRename($site, $pathResult['normalizedPath'], $renameResult['relativePath']);
      $lockedPages = array();
      foreach ($plan['pages'] as $entry) {
        if ($this->isPageLockedForRename($entry['page'])) {
          $lockedPages[] = array(
            'id' => (string) $entry['page']->id,
            'title' => isset($entry['page']->title) && $entry['page']->title !== '' ? (string) $entry['page']->title : 'Untitled',
          );
        }
      }
      if (count($lockedPages) > 0) {
        $names = array();
        foreach ($lockedPages as $locked) {
          $names[] = $locked['title'];
        }
        // the wording of the shared PAGE_LOCKED message code; lockedPages
        // lists every page for a client that names them
        return array(
          '__failed' => array(
            'status' => 423,
            'message' => 'Page "' . implode('", "', $names) . '" is locked',
            'reason' => 'locked',
            'lockedPages' => $lockedPages,
          )
        );
      }
      // DRAFT plugin platform: each page the rename rewrites is a page save; a
      // veto refuses the rename before the file moves
      $pluginSaves = array();
      if (count($plan['pages']) > 0 && getenv('HAXCMS_PLUGINS') !== 'off') {
        include_once dirname(__FILE__) . '/../plugins/HAXCMSPluginSystem.php';
        if (HAXCMSPluginSystem::listening($site)) {
          foreach ($plan['pages'] as $entry) {
            $pluginPage = json_decode(json_encode($entry['page']), true);
            if (!is_array($pluginPage)) {
              continue;
            }
            $pluginSave = HAXCMSPluginSystem::pageSave(
              $site,
              array_merge($pluginPage, array('content' => $entry['content'], 'metadata' => json_decode(json_encode($entry['metadata']), true))),
              array_merge($pluginPage, array('content' => $entry['previous'])),
              array('user' => HAXCMSPluginSystem::userRecord($this->getSiteTokenUserName()))
            );
            if (!empty($pluginSave['veto'])) {
              return HAXCMSPluginSystem::vetoFailure($pluginSave['veto']);
            }
            $pluginSaves[] = $pluginSave;
          }
        }
      }
      if (!@rename($pathResult['resolvedPath'], $renameResult['outputPath'])) {
        return array(
          '__failed' => array(
            'status' => 500,
            'message' => 'Unable to rename file',
          )
        );
      }
      $fileRecord = $this->buildSiteFileRecord(
        $site,
        $renameResult['outputPath'],
        $renameResult['relativePath']
      );
      // #3043: carry the uuid to the new path in files.json (uuid stable,
      // path/name/fullUrl updated; old path record scrubbed if stale).
      $this->syncResponseUuid($fileRecord, $this->upsertFileRecordInDataStore($site, $renameResult['relativePath'], $pathResult['normalizedPath']));
      $applied = $this->applyFileReferenceRename($site, $plan);
      if ($applied !== true) {
        return $applied;
      }
      foreach ($pluginSaves as $pluginSave) {
        HAXCMSPluginSystem::saved($site, $pluginSave['state']);
      }
      $pagesUpdated = count($plan['pages']);
      $updatedPages = array();
      foreach ($plan['pages'] as $entry) {
        $updatedPages[] = array(
          'id' => (string) $entry['page']->id,
          'title' => isset($entry['page']->title) ? (string) $entry['page']->title : '',
        );
      }
      // one commit: the move, the pages and site.json
      $site->gitCommit(
        'File renamed: ' .
        $pathResult['normalizedPath'] .
        ' -> ' .
        $renameResult['relativePath'] .
        ($pagesUpdated > 0 ? ' (' . $pagesUpdated . ($pagesUpdated === 1 ? ' page' : ' pages') . ' updated)' : '')
      );
      return array(
        'status' => 200,
        'data' => array(
          'operation' => $operation,
          'source' => $pathResult['normalizedPath'],
          'path' => $renameResult['relativePath'],
          'file' => $fileRecord,
          'pagesUpdated' => $pagesUpdated,
          'updatedPages' => $updatedPages,
        )
      );
    }
    if ($operation == 'rotate-90') {
      $rotateResult = $this->rotateImageInPlaceFile(
        $pathResult['resolvedPath'],
        90
      );
      if (!$rotateResult['success']) {
        return array(
          '__failed' => array(
            'status' => $rotateResult['status'],
            'message' => $rotateResult['message'],
          )
        );
      }
      $fileRecord = $this->buildSiteFileRecord(
        $site,
        $pathResult['resolvedPath'],
        $pathResult['normalizedPath']
      );
      $site->gitCommit('File rotated (90deg): ' . $pathResult['normalizedPath']);
      // #3043: update the uuid's metadata in files.json (in-place transform —
      // uuid preserved, size/dimensions/mtime refreshed).
      $this->syncResponseUuid($fileRecord, $this->upsertFileRecordInDataStore($site, $pathResult['normalizedPath']));
      return array(
        'status' => 200,
        'data' => array(
          'operation' => $operation,
          'path' => $pathResult['normalizedPath'],
          'file' => $fileRecord,
        )
      );
    }
    if ($operation == 'convert-jpg') {
      // #3043: write the converted JPG in the SAME directory as the source
      // file (files/<basename>.jpg), not under files/imgops/. The output
      // path is derived from the validated source path so it stays within
      // the files/ directory. If the source is already a .jpg/.jpeg the
      // output path equals the source — an in-place re-encode. If another
      // file already occupies <basename>.jpg (e.g. image.png -> image.jpg
      // while image.jpg exists), pick a collision-safe name instead of
      // overwriting that other file (Node getUniqueJpgOutputPaths parity).
      $jpgPaths = $this->getUniqueJpgOutputPaths($pathResult);
      $outputRelativePath = $jpgPaths['outputRelativePath'];
      $outputAbsolutePath = $jpgPaths['outputAbsolutePath'];
      // Security: verify the output path stays within the files root.
      $resolvedOutput = realpath(dirname($outputAbsolutePath));
      $normalizedFilesRoot = rtrim($this->normalizeFilePathValue($pathResult['filesRoot']), '/');
      if ($resolvedOutput === false || (rtrim($this->normalizeFilePathValue($resolvedOutput), '/') !== $normalizedFilesRoot && strpos(rtrim($this->normalizeFilePathValue($resolvedOutput), '/'), $normalizedFilesRoot . '/') !== 0)) {
        return array(
          '__failed' => array(
            'status' => 403,
            'message' => 'Invalid output file path',
          )
        );
      }
      $conversionResult = $this->convertImageToJpgFile(
        $pathResult['resolvedPath'],
        $outputAbsolutePath,
        'none',
        $jpegQuality
      );
      if (!$conversionResult['success']) {
        return array(
          '__failed' => array(
            'status' => $conversionResult['status'],
            'message' => $conversionResult['message'],
          )
        );
      }
      $fileRecord = $this->buildSiteFileRecord(
        $site,
        $outputAbsolutePath,
        $outputRelativePath
      );
      $site->gitCommit(
        'File converted to JPG: ' .
        $pathResult['normalizedPath'] .
        ' -> ' .
        $outputRelativePath
      );
      // #3043: upsert the new/updated file's record into files.json. For a
      // new path (png -> jpg) this assigns a new uuid; for an in-place
      // re-encode (jpg -> jpg) the existing uuid is preserved.
      $this->syncResponseUuid($fileRecord, $this->upsertFileRecordInDataStore($site, $outputRelativePath));
      return array(
        'status' => 200,
        'data' => array(
          'operation' => $operation,
          'source' => $pathResult['normalizedPath'],
          'file' => $fileRecord,
        )
      );
    }
    if ($operation == 'sepia' || $operation == 'black-and-white') {
      // Apply the transform in place (preserving the original format/filename)
      // so the operation does not create a new file in the site files list.
      $transformResult = $this->transformImageInPlaceFile(
        $pathResult['resolvedPath'],
        $operation,
        $jpegQuality
      );
      if (!$transformResult['success']) {
        return array(
          '__failed' => array(
            'status' => $transformResult['status'],
            'message' => $transformResult['message'],
          )
        );
      }
      $fileRecord = $this->buildSiteFileRecord(
        $site,
        $pathResult['resolvedPath'],
        $pathResult['normalizedPath']
      );
      $site->gitCommit(
        'File transformed (' .
        $operation .
        '): ' .
        $pathResult['normalizedPath']
      );
      // #3043: update the uuid's metadata in files.json (in-place transform —
      // uuid preserved, size/dimensions/mtime refreshed).
      $this->syncResponseUuid($fileRecord, $this->upsertFileRecordInDataStore($site, $pathResult['normalizedPath']));
      return array(
        'status' => 200,
        'data' => array(
          'operation' => $operation,
          'path' => $pathResult['normalizedPath'],
          'file' => $fileRecord,
        )
      );
    }
    if ($operation == 'duplicate') {
      $duplicateResult = $this->getDuplicateFilePath($pathResult);
      if (!$duplicateResult['valid']) {
        return array(
          '__failed' => array(
            'status' => $duplicateResult['status'],
            'message' => $duplicateResult['message'],
          )
        );
      }
      if (!@copy($pathResult['resolvedPath'], $duplicateResult['outputPath'])) {
        return array(
          '__failed' => array(
            'status' => 500,
            'message' => 'Unable to duplicate file',
          )
        );
      }
      $fileRecord = $this->buildSiteFileRecord(
        $site,
        $duplicateResult['outputPath'],
        $duplicateResult['relativePath']
      );
      $site->gitCommit(
        'File duplicated: ' .
        $pathResult['normalizedPath'] .
        ' -> ' .
        $duplicateResult['relativePath']
      );
      // #3043: upsert the new file's record into files.json (new path ->
      // new uuid from path+size).
      $this->syncResponseUuid($fileRecord, $this->upsertFileRecordInDataStore($site, $duplicateResult['relativePath']));
      return array(
        'status' => 200,
        'data' => array(
          'operation' => $operation,
          'source' => $pathResult['normalizedPath'],
          'path' => $duplicateResult['relativePath'],
          'file' => $fileRecord,
        )
      );
    }
    if ($operation == 'compress') {
      $compressLevel = $this->getCompressLevelByKey(
        isset($this->params['level']) ? $this->params['level'] : ''
      );
      $compressResult = $this->compressImageInPlaceFile(
        $pathResult['resolvedPath'],
        $compressLevel['quality']
      );
      if (!$compressResult['success']) {
        return array(
          '__failed' => array(
            'status' => $compressResult['status'],
            'message' => $compressResult['message'],
          )
        );
      }
      $fileRecord = $this->buildSiteFileRecord(
        $site,
        $pathResult['resolvedPath'],
        $pathResult['normalizedPath']
      );
      $site->gitCommit(
        'File compressed (' .
        $compressLevel['key'] .
        '): ' .
        $pathResult['normalizedPath']
      );
      // #3043: update the uuid's metadata in files.json after compression
      // (in-place transform — uuid preserved, new size/dimensions/mtime).
      $this->syncResponseUuid($fileRecord, $this->upsertFileRecordInDataStore($site, $pathResult['normalizedPath']));
      return array(
        'status' => 200,
        'data' => array(
          'operation' => $operation,
          'path' => $pathResult['normalizedPath'],
          'file' => $fileRecord,
        )
      );
    }
    $presetResult = $this->getScalePresetByKey(
      isset($this->params['size']) ? $this->params['size'] : ''
    );
    $scaleResult = $this->scaleImageInPlaceFile(
      $pathResult['resolvedPath'],
      $presetResult['preset']['width'],
      $presetResult['preset']['height'],
      $jpegQuality
    );
    if (!$scaleResult['success']) {
      return array(
        '__failed' => array(
          'status' => $scaleResult['status'],
          'message' => $scaleResult['message'],
        )
      );
    }
    $fileRecord = $this->buildSiteFileRecord(
      $site,
      $pathResult['resolvedPath'],
      $pathResult['normalizedPath']
    );
    // already no larger than the size: nothing changed, nothing to commit.
    // scaled / skipped count the files (one here), skippedReason says why, so
    // the editor can say the file was already smaller (same in haxcms-nodejs)
    if (isset($scaleResult['scaled']) && $scaleResult['scaled'] === false) {
      // the uuid files.json already holds for it (read only: nothing is written)
      $dataStore = new FilesDataStore($site);
      $this->syncResponseUuid($fileRecord, $dataStore->getByPath($pathResult['normalizedPath']));
      return array(
        'status' => 200,
        'data' => array(
          'operation' => $operation,
          'path' => $pathResult['normalizedPath'],
          'file' => $fileRecord,
          'size' => $presetResult['key'],
          'scaled' => 0,
          'skipped' => 1,
          'skippedReason' => 'already-smaller',
        )
      );
    }
    $site->gitCommit(
      'File scaled (' .
      $presetResult['key'] .
      '): ' .
      $pathResult['normalizedPath']
    );
    // #3043: update the uuid's metadata in files.json after scaling
    // (in-place transform — uuid preserved, new size/dimensions/mtime).
    $this->syncResponseUuid($fileRecord, $this->upsertFileRecordInDataStore($site, $pathResult['normalizedPath']));
    return array(
      'status' => 200,
      'data' => array(
        'operation' => $operation,
        'path' => $pathResult['normalizedPath'],
        'file' => $fileRecord,
        'size' => $presetResult['key'],
        'scaled' => 1,
        'skipped' => 0,
      )
    );
  }
}
