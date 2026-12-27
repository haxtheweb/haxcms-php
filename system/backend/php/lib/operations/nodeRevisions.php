<?php
include_once dirname(__FILE__) . '/../CommitContext.php';
include_once dirname(__FILE__) . '/../FileContentScanner.php';
include_once dirname(__FILE__) . '/../PageImageInfo.php';
include_once dirname(__FILE__) . '/../StructureHistory.php';
trait OperationsRouteNodeRevisions {
  private function nodeRevisionFailed($status, $message) {
    return array(
      '__failed' => array(
        'status' => $status,
        'message' => $message,
      )
    );
  }
  private function normalizeNodeRevisionLocation($location) {
    if (!is_string($location)) {
      return false;
    }
    $normalized = str_replace('\\', '/', $location);
    $normalized = preg_replace('/^\/+/', '', $normalized);
    $normalized = preg_replace('/\/+/', '/', $normalized);
    $normalized = trim($normalized);
    if (
      $normalized === '' ||
      strpos($normalized, "\0") !== false ||
      strpos($normalized, '..') !== false
    ) {
      return false;
    }
    $parts = explode('/', $normalized);
    foreach ($parts as $part) {
      if ($part === '' || $part === '.' || $part === '..') {
        return false;
      }
    }
    return $normalized;
  }
  private function resolveNodeRevisionFileContext($site, $location) {
    if (
      !isset($site->directory) ||
      !isset($site->manifest) ||
      !isset($site->manifest->metadata) ||
      !isset($site->manifest->metadata->site) ||
      !isset($site->manifest->metadata->site->name)
    ) {
      return false;
    }
    $siteRoot = realpath(
      $site->directory . '/' . $site->manifest->metadata->site->name
    );
    if ($siteRoot === false || !is_dir($siteRoot)) {
      return false;
    }
    $normalizedLocation = $this->normalizeNodeRevisionLocation($location);
    if ($normalizedLocation === false) {
      return false;
    }
    $candidatePath = $siteRoot . '/' . $normalizedLocation;
    $resolvedPath = realpath($candidatePath);
    if ($resolvedPath === false || !is_file($resolvedPath)) {
      return false;
    }
    $normalizedSiteRoot = rtrim(str_replace('\\', '/', $siteRoot), '/');
    $normalizedResolvedPath = str_replace('\\', '/', $resolvedPath);
    if (
      $normalizedResolvedPath !== $normalizedSiteRoot &&
      strpos($normalizedResolvedPath, $normalizedSiteRoot . '/') !== 0
    ) {
      return false;
    }
    return array(
      'siteRoot' => $normalizedSiteRoot,
      'location' => $normalizedLocation,
      'absolutePath' => $normalizedResolvedPath,
    );
  }
  private function runNodeRevisionGitCommand($siteDirectory, $args, $trim = true) {
    $git = new Git();
    $gitBin = Git::get_bin();
    if (!is_string($gitBin) || $gitBin === '') {
      $gitBin = 'git';
    }
    // Security (SEC-EXEC): argv array, so no shell ever parses the arguments
    $command = array();
    foreach (array_merge(array($gitBin, '--no-pager'), $args) as $part) {
      $command[] = (string) $part;
    }
    $descriptorSpec = array(
      1 => array('pipe', 'w'),
      2 => array('pipe', 'w'),
    );
    $pipes = array();
    $process = @proc_open($command, $descriptorSpec, $pipes, $siteDirectory);
    if (!is_resource($process)) {
      throw new Exception('Unable to execute git command');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    foreach ($pipes as $pipe) {
      fclose($pipe);
    }
    $status = proc_close($process);
    if ($status !== 0) {
      $message = trim((string) $stderr);
      if ($message === '') {
        $message = 'Git command failed';
      }
      throw new Exception($message);
    }
    if ($trim) {
      return trim((string) $stdout);
    }
    return (string) $stdout;
  }
  /** true when the commit (or commit-ish) has a file at $location */
  private function nodeRevisionHasFile($siteRoot, $ref, $location) {
    try {
      $this->runNodeRevisionGitCommand($siteRoot, array('cat-file', '-e', $ref . ':' . $location));
      return true;
    }
    catch (Exception $e) {
      return false;
    }
  }
  /**
   * the page's location in the site.json of a commit, or '' when that
   * commit's outline does not list the page (or has no readable site.json)
   */
  private function nodeRevisionItemLocationAt($siteRoot, $ref, $itemId) {
    try {
      $manifest = json_decode($this->runNodeRevisionGitCommand($siteRoot, array('show', $ref . ':site.json'), false));
    }
    catch (Exception $e) {
      return '';
    }
    if (!is_object($manifest) || !isset($manifest->items) || !is_array($manifest->items)) {
      return '';
    }
    foreach ($manifest->items as $entry) {
      if (is_object($entry) && isset($entry->id) && (string) $entry->id === (string) $itemId && isset($entry->location) && is_string($entry->location)) {
        $safe = $this->normalizeNodeRevisionLocation($entry->location);
        return $safe === false ? '' : $safe;
      }
    }
    return '';
  }
  /**
   * Where a page's content is for one revision row (haxtheweb/issues#3542
   * A11). A page's history can hold commits whose tree has no file at the
   * page's current location: the commit that moved it to the trash, and every
   * commit from before a trash restore that had to put it in a new folder.
   * The page is read, in order, from: the commit at its current location; the
   * commit at the location that commit's site.json gives it; the commit's
   * first parent the same two ways (a delete row shows the page as it was
   * deleted). When none has it, the current location at the commit is
   * returned, so the read fails as a missing revision (404) as before. Same
   * as haxcms-nodejs revisions.js resolveRevisionFile.
   * Security (SEC-PATH, SEC-EXEC): $ref is a validated hash plus at most
   * "^1"; every location is the current one or one from a committed
   * site.json that passed normalizeNodeRevisionLocation (relative, no "..").
   * @return array{ref: string, location: string}
   */
  private function resolveNodeRevisionFile($siteRoot, $itemId, $currentLocation, $hash) {
    foreach (array($hash, $hash . '^1') as $ref) {
      if ($this->nodeRevisionHasFile($siteRoot, $ref, $currentLocation)) {
        return array('ref' => $ref, 'location' => $currentLocation);
      }
      $committed = $this->nodeRevisionItemLocationAt($siteRoot, $ref, $itemId);
      if ($committed !== '' && $committed !== $currentLocation && $this->nodeRevisionHasFile($siteRoot, $ref, $committed)) {
        return array('ref' => $ref, 'location' => $committed);
      }
    }
    return array('ref' => $hash, 'location' => $currentLocation);
  }
  /** the .json variant beside a resolved page location */
  private function nodeRevisionJsonVariantFor($site, $location) {
    if (!method_exists($site, 'getPageAlternateLocation')) {
      return '';
    }
    $variant = $site->getPageAlternateLocation($location, 'json');
    return is_string($variant) ? trim($variant) : '';
  }
  private function splitNodeRevisionLines($raw) {
    $lines = array();
    foreach (explode("\n", (string) $raw) as $line) {
      $line = trim($line, "\r");
      if (trim($line) !== '') {
        $lines[] = $line;
      }
    }
    return $lines;
  }
  private function parseNodeRevisionLimit($value) {
    $limit = filter_var($value, FILTER_VALIDATE_INT);
    if ($limit === false || $limit < 1) {
      $limit = 25;
    }
    if ($limit > 200) {
      $limit = 200;
    }
    return $limit;
  }
  private function parseNodeRevisionOffset($value) {
    $offset = filter_var($value, FILTER_VALIDATE_INT);
    if ($offset === false || $offset < 0) {
      $offset = 0;
    }
    return $offset;
  }
  private function getNodeRevisionJSONVariantLocation($site, $page) {
    if (
      !isset($site) ||
      !isset($page) ||
      !isset($page->location) ||
      !is_string($page->location) ||
      $page->location === '' ||
      !method_exists($site, 'getPageAlternateLocation')
    ) {
      return '';
    }
    $location = $site->getPageAlternateLocation($page->location, 'json');
    if (!is_string($location)) {
      return '';
    }
    return trim($location);
  }
  private function normalizeNodeRevisionItemMetadataPayload($payload) {
    if (!is_array($payload)) {
      return null;
    }
    $itemMetadata = array(
      'metadata' => array(),
    );
    $simpleKeys = array(
      'id',
      'title',
      'description',
      'slug',
      'parent',
      'order',
      'indent',
    );
    foreach ($simpleKeys as $key) {
      if (array_key_exists($key, $payload)) {
        $itemMetadata[$key] = $payload[$key];
      }
    }
    if (array_key_exists('metadata', $payload) && is_array($payload['metadata'])) {
      $itemMetadata['metadata'] = $payload['metadata'];
    }
    return $itemMetadata;
  }
  private function loadNodeRevisionItemMetadata($siteRoot, $hash, $jsonVariantLocation) {
    if (
      !is_string($jsonVariantLocation) ||
      trim($jsonVariantLocation) === '' ||
      !is_string($hash) ||
      trim($hash) === ''
    ) {
      return null;
    }
    try {
      $rawPayload = $this->runNodeRevisionGitCommand(
        $siteRoot,
        array(
          'show',
          trim($hash) . ':' . trim($jsonVariantLocation),
        ),
        false
      );
      if (trim($rawPayload) === '') {
        return null;
      }
      $decoded = json_decode($rawPayload, true);
      if (!is_array($decoded)) {
        return null;
      }
      return $this->normalizeNodeRevisionItemMetadataPayload($decoded);
    }
    catch (Exception $e) {
      return null;
    }
  }
  private function ensureNodeRevisionPageMetadataObject($page) {
    if (!isset($page->metadata) || !is_object($page->metadata)) {
      $page->metadata = new stdClass();
    }
  }
  private function setNodeRevisionBooleanMetadataField($page, $sourceMetadata, $fieldName) {
    if (is_array($sourceMetadata) && array_key_exists($fieldName, $sourceMetadata)) {
      $page->metadata->{$fieldName} = (bool) $sourceMetadata[$fieldName];
    }
    else if (isset($page->metadata->{$fieldName})) {
      unset($page->metadata->{$fieldName});
    }
  }
  private function setNodeRevisionURLMetadataField($page, $sourceMetadata, $fieldName) {
    if (is_array($sourceMetadata) && array_key_exists($fieldName, $sourceMetadata)) {
      $safeValue = SanitizeContent::sanitizeURLValue($sourceMetadata[$fieldName], '');
      if ($safeValue !== '') {
        $page->metadata->{$fieldName} = $safeValue;
      }
      else if (isset($page->metadata->{$fieldName})) {
        unset($page->metadata->{$fieldName});
      }
    }
    else if (isset($page->metadata->{$fieldName})) {
      unset($page->metadata->{$fieldName});
    }
  }
  private function setNodeRevisionURLArrayMetadataField($page, $sourceMetadata, $fieldName) {
    if (
      is_array($sourceMetadata) &&
      array_key_exists($fieldName, $sourceMetadata) &&
      is_array($sourceMetadata[$fieldName])
    ) {
      $values = array();
      foreach ($sourceMetadata[$fieldName] as $value) {
        $safeValue = SanitizeContent::sanitizeURLValue($value, '');
        if ($safeValue !== '') {
          $values[] = $safeValue;
        }
      }
      $page->metadata->{$fieldName} = $values;
    }
    else if (isset($page->metadata->{$fieldName})) {
      unset($page->metadata->{$fieldName});
    }
  }
  private function applyNodeRevisionItemMetadataToPage($page, $itemMetadata) {
    if (!is_array($itemMetadata)) {
      return false;
    }
    if (array_key_exists('title', $itemMetadata)) {
      $page->title = is_null($itemMetadata['title'])
        ? ''
        : strip_tags((string) $itemMetadata['title']);
    }
    if (array_key_exists('description', $itemMetadata)) {
      $page->description = is_null($itemMetadata['description'])
        ? ''
        : strip_tags((string) $itemMetadata['description']);
    }
    $sourceMetadata = array();
    if (array_key_exists('metadata', $itemMetadata) && is_array($itemMetadata['metadata'])) {
      $sourceMetadata = $itemMetadata['metadata'];
    }
    $this->ensureNodeRevisionPageMetadataObject($page);
    $this->setNodeRevisionBooleanMetadataField($page, $sourceMetadata, 'published');
    $this->setNodeRevisionBooleanMetadataField($page, $sourceMetadata, 'locked');
    $this->setNodeRevisionURLMetadataField($page, $sourceMetadata, 'image');
    $this->setNodeRevisionURLArrayMetadataField($page, $sourceMetadata, 'images');
    $this->setNodeRevisionURLArrayMetadataField($page, $sourceMetadata, 'videos');
    return true;
  }
  private function buildNodeRevisionContext($siteName, $nodeId) {
    if (
      !isset($this->params['site_token']) ||
      !$GLOBALS['HAXCMS']->validateRequestToken(
        $this->params['site_token'],
        $GLOBALS['HAXCMS']->getActiveUserName() . ':' . $siteName
      )
    ) {
      return $this->nodeRevisionFailed(403, 'Invalid site token');
    }
    $site = $GLOBALS['HAXCMS']->loadSite($siteName);
    if (!$site) {
      return $this->nodeRevisionFailed(404, 'Site not found');
    }
    $page = $site->loadNode($nodeId);
    if (!$page) {
      return $this->nodeRevisionFailed(404, 'Node not found');
    }
    $fileContext = $this->resolveNodeRevisionFileContext(
      $site,
      isset($page->location) ? $page->location : ''
    );
    if ($fileContext === false) {
      return $this->nodeRevisionFailed(400, 'Invalid node file location');
    }
    return array(
      'site' => $site,
      'page' => $page,
      'fileContext' => $fileContext,
    );
  }
  private function resolveNodeRevisionItemSlug($site, $nodeId) {
    if (!isset($site) || !isset($site->manifest)) {
      return '';
    }
    if (!is_string($nodeId) || $nodeId === '') {
      return '';
    }
    if (method_exists($site->manifest, 'getItemById')) {
      $found = $site->manifest->getItemById($nodeId);
      if ($found && isset($found->slug)) {
        return (string) $found->slug;
      }
    }
    if (isset($site->manifest->items)) {
      $items = $site->manifest->items;
      if (is_array($items)) {
        foreach ($items as $item) {
          if (is_object($item) && isset($item->id) && (string) $item->id === (string) $nodeId) {
            return isset($item->slug) ? (string) $item->slug : '';
          }
        }
      } elseif (is_object($items)) {
        foreach ($items as $item) {
          if (is_object($item) && isset($item->id) && (string) $item->id === (string) $nodeId) {
            return isset($item->slug) ? (string) $item->slug : '';
          }
        }
      }
    }
    return '';
  }
  private function resolveNodeRevisionApiBasePath() {
    if (
      isset($this->params['apiBasePath']) &&
      is_string($this->params['apiBasePath']) &&
      $this->params['apiBasePath'] !== ''
    ) {
      return $this->params['apiBasePath'];
    }
    $requestPath = '';
    if (isset($_SERVER['REQUEST_URI'])) {
      $requestUri = (string) $_SERVER['REQUEST_URI'];
      $questionPos = strpos($requestUri, '?');
      if ($questionPos !== false) {
        $requestPath = substr($requestUri, 0, $questionPos);
      } else {
        $requestPath = $requestUri;
      }
    }
    if ($requestPath !== '') {
      $matched = array();
      if (preg_match('/^(.*\/x\/api)(?:\/.*)?$/', $requestPath, $matched) === 1 && isset($matched[1])) {
        return $matched[1];
      }
    }
    return '/x/api';
  }
  /**
   * haxtheweb/issues#3191: an optional note for a restore commit: one line,
   * no control characters, whitespace collapsed, at most 120 characters
   * (Node: normalizeRestoreNote). The commit line keeps its 200 limit.
   */
  public static function normalizeNodeRevisionRestoreNote($value) {
    if (!is_string($value)) {
      return '';
    }
    $note = preg_replace('/\s+/u', ' ', $value);
    $note = preg_replace('/[\x00-\x1f\x7f]/', '', (string) $note);
    $note = trim((string) $note);
    if (function_exists('mb_substr')) {
      $note = mb_substr($note, 0, 120);
    }
    else {
      $note = substr($note, 0, 120);
    }
    return trim($note);
  }
  /**
   * Page detail fields that differ between two .json variant payloads, as
   * RevisionFieldChange rows (Node: diffRevisionItemMetadata).
   */
  public static function diffNodeRevisionItemMetadata($from, $to) {
    if (!is_array($from) || !is_array($to)) {
      return array();
    }
    $read = function ($m, $field) {
      $meta = isset($m['metadata']) && is_array($m['metadata']) ? $m['metadata'] : array();
      switch ($field) {
        case 'published':
          return (array_key_exists('published', $meta) && $meta['published'] === false) ? 'false' : 'true';
        case 'hideInMenu':
        case 'locked':
          return (array_key_exists($field, $meta) && $meta[$field]) ? 'true' : 'false';
        default:
          return (array_key_exists($field, $m) && !is_null($m[$field])) ? (string) $m[$field] : '';
      }
    };
    $changes = array();
    foreach (array('title', 'description', 'slug', 'published', 'hideInMenu', 'locked') as $field) {
      $a = $read($from, $field);
      $b = $read($to, $field);
      if ($a !== $b) {
        $changes[] = array('field' => $field, 'from' => $a, 'to' => $b);
      }
    }
    return $changes;
  }
  private function loadNodeRevisionSide($site, $itemId, $siteRoot, $location, $hash) {
    $metadataRaw = $this->runNodeRevisionGitCommand(
      $siteRoot,
      array(
        'show',
        '--quiet',
        '--date=iso-strict',
        '--pretty=format:%H%x1f%h%x1f%an%x1f%ae%x1f%at%x1f%ad%x1f%s',
        $hash,
      ),
      false
    );
    if (trim($metadataRaw) === '') {
      return null;
    }
    $parts = explode("\x1f", trim($metadataRaw));
    $revision = array(
      'hash' => isset($parts[0]) && $parts[0] !== '' ? $parts[0] : $hash,
      'shortHash' => isset($parts[1]) && $parts[1] !== '' ? $parts[1] : substr($hash, 0, 7),
      'author' => isset($parts[2]) ? $parts[2] : '',
      'authorEmail' => isset($parts[3]) ? $parts[3] : '',
      'timestamp' => isset($parts[4]) ? intval($parts[4]) : 0,
      'date' => isset($parts[5]) ? $parts[5] : '',
      'message' => isset($parts[6]) ? $parts[6] : '',
    );
    $revision = array_merge($revision, CommitContext::parse($revision['message']));
    $source = $this->resolveNodeRevisionFile($siteRoot, $itemId, $location, $hash);
    $content = $this->runNodeRevisionGitCommand(
      $siteRoot,
      array('show', $source['ref'] . ':' . $source['location']),
      false
    );
    $itemMetadata = $this->loadNodeRevisionItemMetadata(
      $siteRoot,
      $source['ref'],
      $this->nodeRevisionJsonVariantFor($site, $source['location'])
    );
    return array(
      'revision' => $revision,
      'content' => $content,
      'hasItemMetadata' => is_array($itemMetadata),
      'itemMetadata' => $itemMetadata,
    );
  }
  /**
   * haxtheweb/issues#3191: compare two revisions of one page
   * (Node: compareItemRevisions). from = hash, to = compareHash.
   */
  public function compareNodeRevisions() {
    if (
      !isset($this->params['site']) ||
      !is_array($this->params['site']) ||
      !isset($this->params['site']['name']) ||
      !isset($this->params['node']) ||
      !is_array($this->params['node']) ||
      !isset($this->params['node']['id']) ||
      !isset($this->params['hash']) ||
      !isset($this->params['compareHash'])
    ) {
      return $this->nodeRevisionFailed(
        400,
        'Missing required body fields: site.name, node.id, hash and compareHash'
      );
    }
    $siteName = trim((string) $this->params['site']['name']);
    $nodeId = trim((string) $this->params['node']['id']);
    $fromHash = trim((string) $this->params['hash']);
    $toHash = trim((string) $this->params['compareHash']);
    if ($siteName === '' || $nodeId === '') {
      return $this->nodeRevisionFailed(400, 'Missing required body fields: site.name, node.id, hash and compareHash');
    }
    if (
      preg_match('/^[a-fA-F0-9]{7,64}$/', $fromHash) !== 1 ||
      preg_match('/^[a-fA-F0-9]{7,64}$/', $toHash) !== 1
    ) {
      return $this->nodeRevisionFailed(400, 'Invalid revision hash');
    }
    $context = $this->buildNodeRevisionContext($siteName, $nodeId);
    if (isset($context['__failed'])) {
      return $context;
    }
    try {
      $siteRoot = $context['fileContext']['siteRoot'];
      $location = $context['fileContext']['location'];
      $jsonVariantLocation = $this->getNodeRevisionJSONVariantLocation($context['site'], $context['page']);
      $from = $this->loadNodeRevisionSide($context['site'], $context['page']->id, $siteRoot, $location, $fromHash);
      $to = $this->loadNodeRevisionSide($context['site'], $context['page']->id, $siteRoot, $location, $toHash);
      if (!is_array($from) || !is_array($to)) {
        return $this->nodeRevisionFailed(404, 'Revision not found');
      }
      $nodeSlug = $this->resolveNodeRevisionItemSlug($context['site'], $context['page']->id);
      $lookupValue = $nodeSlug !== '' ? $nodeSlug : (string) $context['page']->id;
      $itemBase = $this->resolveNodeRevisionApiBasePath() . '/v1/items/' . rawurlencode($lookupValue);
      return array(
        'status' => 200,
        'data' => array(
          'nodeId' => $context['page']->id,
          'nodeSlug' => $nodeSlug,
          'nodeTitle' => isset($context['page']->title) ? $context['page']->title : '',
          'jsonVariantLocation' => $jsonVariantLocation,
          'from' => $from,
          'to' => $to,
          'contentChanged' => $from['content'] !== $to['content'],
          'itemMetadataChanges' => self::diffNodeRevisionItemMetadata($from['itemMetadata'], $to['itemMetadata']),
          'links' => array(
            'self' => $itemBase . '/revisions/' . rawurlencode($fromHash) . '/compare/' . rawurlencode($toHash),
            'from' => $itemBase . '/revisions/' . rawurlencode($fromHash),
            'to' => $itemBase . '/revisions/' . rawurlencode($toHash),
            'revisions' => $itemBase . '/revisions',
            'item' => $itemBase,
          ),
        ),
      );
    }
    catch (Exception $e) {
      $message = $e->getMessage() ? $e->getMessage() : '';
      if (
        strpos($message, 'does not exist') !== false ||
        strpos($message, 'exists on disk, but not in') !== false ||
        strpos($message, 'bad object') !== false ||
        strpos($message, 'unknown revision') !== false
      ) {
        return $this->nodeRevisionFailed(404, 'Revision content for this page was not found');
      }
      // Security (SEC-ROUTE): git's stderr can name server paths; log it and
      // give the client the generic message
      error_log('HAXcms: compare node revisions failed: ' . $message);
      return $this->nodeRevisionFailed(500, 'Unable to compare node revisions');
    }
  }
  public function getNodeRevisions() {
    if (
      !isset($this->params['site']) ||
      !is_array($this->params['site']) ||
      !isset($this->params['site']['name']) ||
      !isset($this->params['node']) ||
      !is_array($this->params['node']) ||
      !isset($this->params['node']['id'])
    ) {
      return $this->nodeRevisionFailed(
        400,
        'Missing required body fields: site.name and node.id'
      );
    }
    $siteName = trim((string) $this->params['site']['name']);
    $nodeId = trim((string) $this->params['node']['id']);
    if ($siteName === '' || $nodeId === '') {
      return $this->nodeRevisionFailed(
        400,
        'Missing required body fields: site.name and node.id'
      );
    }
    $context = $this->buildNodeRevisionContext($siteName, $nodeId);
    if (isset($context['__failed'])) {
      return $context;
    }
    $limit = $this->parseNodeRevisionLimit(
      isset($this->params['limit']) ? $this->params['limit'] : null
    );
    $offset = $this->parseNodeRevisionOffset(
      isset($this->params['offset']) ? $this->params['offset'] : null
    );
    $logFormat = '%H%x1f%h%x1f%an%x1f%ae%x1f%at%x1f%ad%x1f%s';
    try {
      // haxtheweb/issues#3191: a page's history is the commits that touched
      // its file ("content") plus the commits where its outline entry in
      // site.json changed: moves, renames, publish toggles ("structure").
      // Newest first, in git's own order. Mirrors haxcms-nodejs.
      $siteRoot = $context['fileContext']['siteRoot'];
      $location = $context['fileContext']['location'];
      $unionRaw = $this->runNodeRevisionGitCommand(
        $siteRoot,
        array(
          'log',
          '--date=iso-strict',
          '--pretty=format:' . $logFormat,
          '--',
          $location,
          StructureHistory::SITE_FILE,
        ),
        false
      );
      $pageHashes = array_flip($this->splitNodeRevisionLines(
        $this->runNodeRevisionGitCommand(
          $siteRoot,
          array('log', '--pretty=format:%H', '--', $location),
          false
        )
      ));
      $structureChanges = array();
      try {
        // one more than the limit: the oldest is the baseline it is compared to
        $siteHashes = $this->splitNodeRevisionLines(
          $this->runNodeRevisionGitCommand(
            $siteRoot,
            array(
              'log',
              '--pretty=format:%H',
              '--max-count=' . (StructureHistory::STRUCTURE_SCAN_LIMIT + 1),
              '--',
              StructureHistory::SITE_FILE,
            ),
            false
          )
        );
        $structureChanges = StructureHistory::findStructureChanges(
          $siteRoot,
          $context['page']->id,
          $siteHashes
        );
      }
      catch (Exception $e) {
        // structure history is best effort; content history still lists
        $structureChanges = array();
      }
      $history = array();
      foreach ($this->splitNodeRevisionLines($unionRaw) as $line) {
        $parts = explode("\x1f", $line);
        if (count($parts) < 7) {
          continue;
        }
        $isContent = isset($pageHashes[$parts[0]]);
        $hasChanges = isset($structureChanges[$parts[0]]);
        if (!$isContent && !$hasChanges) {
          continue;
        }
        $timestamp = intval($parts[4]);
        // haxtheweb/issues#3191: add actor / op / txn / summary, kind, changes
        $history[] = array_merge(array(
          'revisionNumber' => 0,
          'hash' => $parts[0],
          'shortHash' => $parts[1],
          'author' => $parts[2],
          'authorEmail' => $parts[3],
          'timestamp' => $timestamp > 0 ? $timestamp : 0,
          'date' => $parts[5],
          'message' => $parts[6],
        ), CommitContext::parse($parts[6]), array(
          'kind' => $isContent ? 'content' : 'structure',
          'changes' => $hasChanges ? $structureChanges[$parts[0]] : array(),
        ));
      }
      $total = count($history);
      $revisions = array_slice($history, $offset, $limit);
      foreach ($revisions as $index => $row) {
        $revisions[$index]['revisionNumber'] = $offset + $index + 1;
      }
      $jsonVariantLocation = $this->getNodeRevisionJSONVariantLocation(
        $context['site'],
        $context['page']
      );
      $nodeSlug = $this->resolveNodeRevisionItemSlug($context['site'], $context['page']->id);
      $lookupValue = $nodeSlug !== '' ? $nodeSlug : (string) $context['page']->id;
      $revisionApiBasePath = $this->resolveNodeRevisionApiBasePath();
      return array(
        'status' => 200,
        'data' => array(
          'nodeId' => $context['page']->id,
          'nodeSlug' => $nodeSlug,
          'nodeTitle' => isset($context['page']->title) ? $context['page']->title : '',
          'jsonVariantLocation' => $jsonVariantLocation,
          'count' => count($revisions),
          'total' => $total,
          'page' => array(
            'limit' => $limit,
            'offset' => $offset,
            'total' => $total,
          ),
          'revisions' => $revisions,
          'structureScanLimit' => StructureHistory::STRUCTURE_SCAN_LIMIT,
          'links' => array(
            'self' => $revisionApiBasePath . '/v1/items/' . rawurlencode($lookupValue) . '/revisions',
            'item' => $revisionApiBasePath . '/v1/items/' . rawurlencode($lookupValue),
          ),
        ),
      );
    }
    catch (Exception $e) {
      // Security (SEC-ROUTE): git's stderr can name server paths; log it and
      // give the client the generic message
      error_log('HAXcms: load node revisions failed: ' . $e->getMessage());
      return $this->nodeRevisionFailed(500, 'Unable to load node revisions');
    }
  }
  public function getNodeRevision() {
    if (
      !isset($this->params['site']) ||
      !is_array($this->params['site']) ||
      !isset($this->params['site']['name']) ||
      !isset($this->params['node']) ||
      !is_array($this->params['node']) ||
      !isset($this->params['node']['id']) ||
      !isset($this->params['hash'])
    ) {
      return $this->nodeRevisionFailed(
        400,
        'Missing required body fields: site.name, node.id and hash'
      );
    }
    $siteName = trim((string) $this->params['site']['name']);
    $nodeId = trim((string) $this->params['node']['id']);
    $hash = trim((string) $this->params['hash']);
    if ($siteName === '' || $nodeId === '' || $hash === '') {
      return $this->nodeRevisionFailed(
        400,
        'Missing required body fields: site.name, node.id and hash'
      );
    }
    if (preg_match('/^[a-fA-F0-9]{7,64}$/', $hash) !== 1) {
      return $this->nodeRevisionFailed(400, 'Invalid revision hash');
    }
    $context = $this->buildNodeRevisionContext($siteName, $nodeId);
    if (isset($context['__failed'])) {
      return $context;
    }
    try {
      $metadataRaw = $this->runNodeRevisionGitCommand(
        $context['fileContext']['siteRoot'],
        array(
          'show',
          '--quiet',
          '--date=iso-strict',
          '--pretty=format:%H%x1f%h%x1f%an%x1f%ae%x1f%at%x1f%ad%x1f%s',
          $hash,
        ),
        false
      );
      if (trim($metadataRaw) === '') {
        return $this->nodeRevisionFailed(404, 'Revision not found');
      }
      $metadataParts = explode("\x1f", trim($metadataRaw));
      $revisionMetadata = array(
        'hash' => isset($metadataParts[0]) && $metadataParts[0] !== '' ? $metadataParts[0] : $hash,
        'shortHash' => isset($metadataParts[1]) && $metadataParts[1] !== '' ? $metadataParts[1] : substr($hash, 0, 7),
        'author' => isset($metadataParts[2]) ? $metadataParts[2] : '',
        'authorEmail' => isset($metadataParts[3]) ? $metadataParts[3] : '',
        'timestamp' => isset($metadataParts[4]) ? intval($metadataParts[4]) : 0,
        'date' => isset($metadataParts[5]) ? $metadataParts[5] : '',
        'message' => isset($metadataParts[6]) ? $metadataParts[6] : '',
      );
      // haxtheweb/issues#3191: add actor / op / txn / summary
      $revisionMetadata = array_merge($revisionMetadata, CommitContext::parse($revisionMetadata['message']));
      $source = $this->resolveNodeRevisionFile(
        $context['fileContext']['siteRoot'],
        $context['page']->id,
        $context['fileContext']['location'],
        $hash
      );
      $fileContent = $this->runNodeRevisionGitCommand(
        $context['fileContext']['siteRoot'],
        array(
          'show',
          $source['ref'] . ':' . $source['location'],
        ),
        false
      );
      $jsonVariantLocation = $this->getNodeRevisionJSONVariantLocation(
        $context['site'],
        $context['page']
      );
      $itemMetadata = $this->loadNodeRevisionItemMetadata(
        $context['fileContext']['siteRoot'],
        $source['ref'],
        $this->nodeRevisionJsonVariantFor($context['site'], $source['location'])
      );
      $nodeSlug = $this->resolveNodeRevisionItemSlug($context['site'], $context['page']->id);
      $lookupValue = $nodeSlug !== '' ? $nodeSlug : (string) $context['page']->id;
      $revisionApiBasePath = $this->resolveNodeRevisionApiBasePath();
      return array(
        'status' => 200,
        'data' => array(
          'nodeId' => $context['page']->id,
          'nodeSlug' => $nodeSlug,
          'nodeTitle' => isset($context['page']->title) ? $context['page']->title : '',
          'revision' => $revisionMetadata,
          'content' => $fileContent,
          'jsonVariantLocation' => $jsonVariantLocation,
          'hasItemMetadata' => is_array($itemMetadata),
          'itemMetadata' => $itemMetadata,
          'links' => array(
            'self' => $revisionApiBasePath . '/v1/items/' . rawurlencode($lookupValue) . '/revisions/' . rawurlencode($hash),
            'revisions' => $revisionApiBasePath . '/v1/items/' . rawurlencode($lookupValue) . '/revisions',
            'restore' => $revisionApiBasePath . '/v1/items/' . rawurlencode($lookupValue) . '/revisions/' . rawurlencode($hash) . '/restore',
            'item' => $revisionApiBasePath . '/v1/items/' . rawurlencode($lookupValue),
          ),
        ),
      );
    }
    catch (Exception $e) {
      $message = $e->getMessage() ? $e->getMessage() : '';
      if (
        strpos($message, 'does not exist') !== false ||
        strpos($message, 'exists on disk, but not in') !== false ||
        strpos($message, 'bad object') !== false ||
        strpos($message, 'unknown revision') !== false
      ) {
        return $this->nodeRevisionFailed(404, 'Revision content for this page was not found');
      }
      // Security (SEC-ROUTE): git's stderr can name server paths; log it and
      // give the client the generic message
      error_log('HAXcms: load node revision failed: ' . $message);
      return $this->nodeRevisionFailed(500, 'Unable to load node revision');
    }
  }
  public function restoreNodeRevision() {
    if (
      !isset($this->params['site']) ||
      !is_array($this->params['site']) ||
      !isset($this->params['site']['name']) ||
      !isset($this->params['node']) ||
      !is_array($this->params['node']) ||
      !isset($this->params['node']['id']) ||
      !isset($this->params['hash'])
    ) {
      return $this->nodeRevisionFailed(
        400,
        'Missing required body fields: site.name, node.id and hash'
      );
    }
    $siteName = trim((string) $this->params['site']['name']);
    $nodeId = trim((string) $this->params['node']['id']);
    $hash = trim((string) $this->params['hash']);
    if ($siteName === '' || $nodeId === '' || $hash === '') {
      return $this->nodeRevisionFailed(
        400,
        'Missing required body fields: site.name, node.id and hash'
      );
    }
    if (preg_match('/^[a-fA-F0-9]{7,64}$/', $hash) !== 1) {
      return $this->nodeRevisionFailed(400, 'Invalid revision hash');
    }
    $context = $this->buildNodeRevisionContext($siteName, $nodeId);
    if (isset($context['__failed'])) {
      return $context;
    }
    try {
      $source = $this->resolveNodeRevisionFile(
        $context['fileContext']['siteRoot'],
        $context['page']->id,
        $context['fileContext']['location'],
        $hash
      );
      $revisionContent = $this->runNodeRevisionGitCommand(
        $context['fileContext']['siteRoot'],
        array(
          'show',
          $source['ref'] . ':' . $source['location'],
        ),
        false
      );
      $siteDirectory = $context['site']->directory . '/' . $context['site']->manifest->metadata->site->name . '/';
      // Security (SEC-SANITIZE): historic revisions may predate sanitizer
      // fixes; re-sanitize before the content becomes live again
      $revisionContent = SanitizeContent::sanitizeHTMLForStorage($revisionContent);
      // DRAFT plugin platform: restoring a revision rewrites the page, so it is a page save with the restored
      // content as the subject; a veto refuses it before anything is written
      include_once __DIR__ . '/../plugins/HAXCMSPluginSystem.php';
      $pluginPage = json_decode(json_encode($context['page']), true);
      $pluginSave = HAXCMSPluginSystem::pageSave(
        $context['site'],
        is_array($pluginPage) ? array_merge($pluginPage, array('content' => $revisionContent)) : $pluginPage,
        $pluginPage,
        array('user' => HAXCMSPluginSystem::userRecord($this->getSiteTokenUserName()))
      );
      if (!empty($pluginSave['veto'])) {
        return $this->nodeRevisionFailed((int) ($pluginSave['veto']['status'] ?: 409), (string) $pluginSave['veto']['message']);
      }
      $bytes = $context['page']->writeLocation($revisionContent, $siteDirectory);
      if ($bytes === false) {
        return $this->nodeRevisionFailed(500, 'Failed writing restored revision');
      }
      $jsonVariantLocation = $this->getNodeRevisionJSONVariantLocation(
        $context['site'],
        $context['page']
      );
      $itemMetadata = $this->loadNodeRevisionItemMetadata(
        $context['fileContext']['siteRoot'],
        $source['ref'],
        $this->nodeRevisionJsonVariantFor($context['site'], $source['location'])
      );
      $itemMetadataRestored = $this->applyNodeRevisionItemMetadataToPage(
        $context['page'],
        $itemMetadata
      );
      $context['site']->writePageAlternateFormats($context['page'], $revisionContent);
      // the restored page image's size and small copy (haxtheweb/issues#3578)
      PageImageInfo::describePage($context['site'], $context['page']);
      if (!isset($context['page']->metadata) || !is_object($context['page']->metadata)) {
        $context['page']->metadata = new stdClass();
      }
      if (!isset($context['site']->manifest->metadata) || !is_object($context['site']->manifest->metadata)) {
        $context['site']->manifest->metadata = new stdClass();
      }
      if (!isset($context['site']->manifest->metadata->site) || !is_object($context['site']->manifest->metadata->site)) {
        $context['site']->manifest->metadata->site = new stdClass();
      }
      // the files the restored content uses, not the ones it replaced
      FileContentScanner::rebuildPageFilesUuids($context['site'], $context['page'], $revisionContent);
      $now = time();
      $context['page']->metadata->updated = $now;
      $context['site']->manifest->metadata->site->updated = $now;
      $context['site']->manifest->save(false);
      HAXCMSPluginSystem::saved($context['site'], $pluginSave['state']);
      $note = self::normalizeNodeRevisionRestoreNote(
        isset($this->params['note']) ? $this->params['note'] : ''
      );
      // the note goes last: when the line is too long for the 200
      // character commit limit, it is the note that gets cut
      $context['site']->gitCommit(
        'Page revision restored: ' .
        (isset($context['page']->title) && $context['page']->title !== '' ? $context['page']->title : 'Untitled') .
        ' (' .
        $context['page']->id .
        ') from ' .
        substr($hash, 0, 12) .
        ($note !== '' ? ': ' . $note : '')
      );
      $nodeSlug = $this->resolveNodeRevisionItemSlug($context['site'], $context['page']->id);
      $lookupValue = $nodeSlug !== '' ? $nodeSlug : (string) $context['page']->id;
      $revisionApiBasePath = $this->resolveNodeRevisionApiBasePath();
      return array(
        'status' => 200,
        'data' => array(
          'nodeId' => $context['page']->id,
          'nodeSlug' => $nodeSlug,
          'nodeTitle' => isset($context['page']->title) ? $context['page']->title : '',
          'restoredFromHash' => $hash,
          'note' => $note,
          'jsonVariantLocation' => $jsonVariantLocation,
          'hasItemMetadata' => is_array($itemMetadata),
          'itemMetadataRestored' => $itemMetadataRestored,
          'links' => array(
            'self' => $revisionApiBasePath . '/v1/items/' . rawurlencode($lookupValue) . '/revisions/' . rawurlencode($hash) . '/restore',
            'revision' => $revisionApiBasePath . '/v1/items/' . rawurlencode($lookupValue) . '/revisions/' . rawurlencode($hash),
            'revisions' => $revisionApiBasePath . '/v1/items/' . rawurlencode($lookupValue) . '/revisions',
            'item' => $revisionApiBasePath . '/v1/items/' . rawurlencode($lookupValue),
          ),
        ),
      );
    }
    catch (Exception $e) {
      $message = $e->getMessage() ? $e->getMessage() : '';
      if (
        strpos($message, 'does not exist') !== false ||
        strpos($message, 'exists on disk, but not in') !== false ||
        strpos($message, 'bad object') !== false ||
        strpos($message, 'unknown revision') !== false
      ) {
        return $this->nodeRevisionFailed(404, 'Revision content for this page was not found');
      }
      return $this->nodeRevisionFailed(
        500,
        $message !== '' ? $message : 'Unable to restore node revision'
      );
    }
  }
}
