<?php
include_once dirname(__FILE__) . '/../FileContentScanner.php';
include_once dirname(__FILE__) . '/../OutlineUpkeep.php';
include_once dirname(__FILE__) . '/../SiteTrash.php';
include_once dirname(__FILE__) . '/../SanitizeContent.php';
include_once dirname(__FILE__) . '/../OutlineIndex.php';
trait OperationsRouteSaveOutline {
  /**
   * Checks a normalized saveOutline payload before anything is written.
   * Returns the 400 message for the first problem found, or null when the
   * outline can be saved. Mirrors validateOutlineItems() in haxcms-nodejs
   * (src/siteRoutes/v1/routes/saveOutline.js), with the same messages:
   *   - a new page (an id the site does not have) is sent once: idMap can
   *     only map a client id to one server id. An existing id sent twice is
   *     one page, the last entry wins.
   *   - no page is its own ancestor in the outline the save would produce
   *     (the site's parents with the sent ones applied): a parent cycle would
   *     loop forever in every parent walk (slugs, breadcrumbs, menus)
   * Items that are not objects are rejected while normalizing, with the same
   * message as haxcms-nodejs. A parent that does not exist is allowed; the
   * save rescues that page to the top level.
   */
  /**
   * Whether an existing page is still locked once this save's metadata for it
   * is applied: the metadata it sends wins, otherwise what site.json has.
   */
  private function lockedAfterSave($page, $item) {
    if (isset($item->metadata) && is_object($item->metadata) && property_exists($item->metadata, 'locked')) {
      return OutlineUpkeep::isLocked((object) array(
        'metadata' => (object) array('locked' => $item->metadata->locked),
      ));
    }
    return OutlineUpkeep::isLocked($page);
  }

  /**
   * Whether this save changed the address of the page or of one of its
   * ancestors (haxtheweb/issues#3466).
   */
  private function inChangedBranch($site, $page, $changed) {
    $seen = array();
    $up = $page;
    while ($up && !isset($seen[(string) $up->id])) {
      if (isset($changed[(string) $up->id])) {
        return true;
      }
      $seen[(string) $up->id] = true;
      if (!isset($up->parent) || $up->parent === '') {
        return false;
      }
      $up = $site->loadNode($up->parent);
    }
    return false;
  }

  /**
   * Whether the ancestor part of a page's address no longer matches its
   * ancestors: every segment before the last is an ancestor's last segment,
   * nearest last (how getUniqueSlugName builds a pathauto address).
   */
  private function hasStaleAncestorSlug($site, $page) {
    if (!isset($page->parent) || $page->parent === '') {
      return false;
    }
    if (isset($page->metadata->overridePathauto) && $page->metadata->overridePathauto === true) {
      return false;
    }
    if (!isset($page->slug) || !is_string($page->slug) || $page->slug === '') {
      return false;
    }
    $expected = array();
    $seen = array((string) $page->id => true);
    $up = $page;
    while ($up = $site->loadNode($up->parent)) {
      if (isset($seen[(string) $up->id])) {
        break;
      }
      $seen[(string) $up->id] = true;
      $segments = explode('/', isset($up->slug) ? (string) $up->slug : '');
      $segment = array_pop($segments);
      if ($segment !== '') {
        array_unshift($expected, $segment);
      }
      if (!isset($up->parent) || $up->parent === '') {
        break;
      }
    }
    $actual = explode('/', $page->slug);
    array_pop($actual);
    return implode('/', $actual) !== implode('/', $expected);
  }

  private function validateOutlineItems($site, $items) {
    $parents = array();
    foreach ($site->manifest->items as $existing) {
      $parents[(string) $existing->id] = $existing->parent;
    }
    $newIds = array();
    foreach ($items as $item) {
      $id = (string) $item->id;
      if (!$site->loadNode($item->id)) {
        if (isset($newIds[$id])) {
          return 'Each new outline item requires its own id';
        }
        $newIds[$id] = true;
      }
    }
    foreach ($items as $item) {
      $parents[(string) $item->id] = $item->parent;
    }
    foreach ($items as $item) {
      $seen = array();
      $current = (string) $item->id;
      while (array_key_exists($current, $parents)) {
        if (isset($seen[$current])) {
          return 'Outline item parents cannot form a cycle';
        }
        $seen[$current] = true;
        $parent = $parents[$current];
        // top level, or not an id at all
        if ((!is_string($parent) && !is_int($parent) && !is_float($parent)) || $parent === '') {
          break;
        }
        $current = (string) $parent;
      }
    }
    // Invariant: a save never makes the outline deeper than
    // OutlineUpkeep::MAX_MENU_DEPTH levels. An outline already deeper than
    // that (made before the cap) can still be saved as long as the save does
    // not make it deeper still, so no existing site is locked out.
    $before = array();
    foreach ($site->manifest->items as $existing) {
      $before[(string) $existing->id] = $existing->parent;
    }
    // pages this save deletes leave; their children move up into their place
    $after = $parents;
    foreach ($items as $item) {
      if (isset($item->delete) && $item->delete === true) {
        $id = (string) $item->id;
        $up = array_key_exists($id, $after) ? $after[$id] : null;
        unset($after[$id]);
        foreach ($after as $childId => $childParent) {
          if ($childParent !== null && $childParent !== '' && (string) $childParent === $id) {
            $after[$childId] = $up;
          }
        }
      }
    }
    $deepestAfter = self::deepestLevel($after);
    if ($deepestAfter > OutlineUpkeep::MAX_MENU_DEPTH && $deepestAfter > self::deepestLevel($before)) {
      // the number is OutlineUpkeep::MAX_MENU_DEPTH
      return 'Pages can be nested at most 10 levels deep';
    }
    // Invariant: a save never changes where an existing page's file is. A page the save sends whose stored
    // location is not one the outline can write (a path under pages/ or content/ with no empty, "." or ".." part)
    // is refused here, before anything is written: carrying on gave the page a new location with no file, so
    // site.json stopped pointing at its content. A page with no stored location has no file to lose and is
    // given one by the save, as before. Same rule and message in haxcms-nodejs.
    foreach ($items as $item) {
      $existing = $site->loadNode($item->id);
      if ($existing && isset($existing->location) && is_string($existing->location)
        && trim($existing->location) !== '' && !$this->normalizeOutlineLocation($existing->location)) {
        return 'invalid page location';
      }
    }
    return null;
  }

  /**
   * The level of the deepest page in a map of page id => parent id (1 for a
   * flat outline). A parent that is not in the map ends the chain there.
   * Cycles are rejected before this runs.
   */
  private static function deepestLevel($parents) {
    $deepest = 0;
    foreach ($parents as $id => $parent) {
      $level = 1;
      $seen = array((string) $id => true);
      while ((is_string($parent) || is_int($parent) || is_float($parent)) && $parent !== '' && array_key_exists((string) $parent, $parents) && !isset($seen[(string) $parent])) {
        $seen[(string) $parent] = true;
        $level++;
        $parent = $parents[(string) $parent];
      }
      if ($level > $deepest) {
        $deepest = $level;
      }
    }
    return $deepest;
  }

  /**
   * True when an outline id is empty or only whitespace. Blank is the
   * whitespace JavaScript's String.prototype.trim removes, so this answers
   * the same as hasOutlineItemId() in haxcms-nodejs (PHP's trim() has a
   * different set: it strips NUL but not a no-break space).
   */
  private static function isBlankOutlineId($id) {
    return preg_match('/^[\x{0009}-\x{000D}\x{0020}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]*$/u', $id) === 1;
  }

  /**
   * Remove the page folders this request created ($createdFolders, page id
   * => folder) that site.json does not list ($listedItems), so a failed
   * save leaves no page folder without its outline entry. Mirrors
   * removeUnlistedPageFolders() in haxcms-nodejs saveOutline.js.
   */
  /**
   * id => the items of $original whose id is the same outline id, in order:
   * what scanning $original for that id finds, from a map while every id is
   * a distinct string (haxtheweb/issues#3293)
   */
  private function originalItemsById($original) {
    $scan = function ($id) use ($original) {
      $found = array();
      foreach ($original as $item) {
        if (JSONOutlineSchema::sameOutlineId($item->id, $id)) {
          $found[] = $item;
        }
      }
      return $found;
    };
    if (!OutlineIndex::enabled()) {
      return $scan;
    }
    $byId = array();
    foreach ($original as $item) {
      if (!is_object($item) || !isset($item->id) || !is_string($item->id) || isset($byId[$item->id])) {
        return $scan;
      }
      $byId[$item->id] = array($item);
    }
    $check = OutlineIndex::checking();
    return function ($id) use ($byId, $scan, $check) {
      if (!is_string($id)) {
        return $scan($id);
      }
      $found = isset($byId[$id]) ? $byId[$id] : array();
      if ($check && $scan($id) !== $found) {
        throw new RuntimeException('OutlineIndex mismatch: original ' . $id);
      }
      return $found;
    };
  }

  private function removeUnlistedPageFolders($site, $createdFolders, $listedItems) {
    $listed = array();
    foreach ($listedItems as $listedItem) {
      $listed[(string) $listedItem->id] = true;
    }
    foreach ($createdFolders as $pageId => $folder) {
      if (!isset($listed[(string) $pageId])) {
        $site->removeCreatedPageFolder($folder);
      }
    }
  }

  public function saveOutline() {
    // haxtheweb/issues#3293: page lookups by id and slug answer from the
    // request's OutlineIndex while the save runs; it is detached however the
    // save ends
    $this->outlineIndexSite = null;
    try {
      return $this->saveOutlineRun();
    } finally {
      if ($this->outlineIndexSite !== null) {
        $this->outlineIndexSite->outlineIndex = null;
        $this->outlineIndexSite = null;
      }
    }
  }
  // the site the API router loaded for this request, when there is one
  public $routedSite = null;
  // the site whose outlineIndex saveOutline attached (#3293)
  private $outlineIndexSite = null;

  private function saveOutlineRun() {
    if (isset($this->params['site_token']) && $GLOBALS['HAXCMS']->validateRequestToken($this->params['site_token'], $GLOBALS['HAXCMS']->getActiveUserName() . ':' . $this->params['site']['name'])) {
      $site = $GLOBALS['HAXCMS']->loadSite($this->params['site']['name']);
      
      // Check platform configuration
      if (!$this->platformAllows($site, 'outlineDesigner')) {
        return array(
          '__failed' => array(
            'status' => 403,
            'message' => 'Outline operations are disabled for this site',
          )
        );
      }
      // The save works on the outline it just loaded, so the pages of the copy
      // the router loaded are let go (haxtheweb/issues#3261). Invariant: only
      // ever from another object; the outline being saved is never emptied.
      if (
        isset($this->routedSite->manifest->items) &&
        $this->routedSite !== $site &&
        $this->routedSite->manifest !== $site->manifest
      ) {
        $this->routedSite->manifest->items = array();
      }
      $this->routedSite = null;
      $siteDirectory = $site->directory . '/' . $site->manifest->metadata->site->name;
      if (OutlineIndex::enabled() && is_object($site)) {
        $site->outlineIndex = new OutlineIndex($site);
        $this->outlineIndexSite = $site;
      }
      $original = $site->manifest->items;
      $originalLocationMap = array();
      foreach ($original as $originalItem) {
        $originalLocationMap[$originalItem->id] = $this->normalizeOutlineLocation($originalItem->location);
      }
      $safeLocationMap = array();
      if (!isset($this->rawParams['items']) || !is_array($this->rawParams['items'])) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'Outline payload requires an items array',
          )
        );
      }
      $normalizedItems = array();
      // each sent page is let go as it is normalized, so the request never
      // holds the whole outline in both shapes (haxtheweb/issues#3261)
      $rawItems = $this->rawParams['items'];
      $this->rawParams['items'] = array();
      foreach (array_keys($rawItems) as $itemIndex) {
        $rawItem = $rawItems[$itemIndex];
        $rawItems[$itemIndex] = null;
        // JSON objects arrive as associative arrays; a list is not an item
        if (is_array($rawItem) && $rawItem !== array() && array_is_list($rawItem)) {
          $rawItem = null;
        }
        if (is_array($rawItem)) {
          $rawItem = json_decode(json_encode($rawItem));
        }
        if (!is_object($rawItem)) {
          return array(
            '__failed' => array(
              'status' => 400,
              'message' => 'Each outline item must be an object',
            )
          );
        }
        // every item has an id: missing, null, blank or not a string (a
        // number included) is a 400, the same as haxcms-nodejs. Checked for
        // every item before validateOutlineItems. Ids are opaque: one with
        // surrounding whitespace is kept exactly as sent (trimming it could
        // turn an existing page's id into a new page).
        if (!isset($rawItem->id) || !is_string($rawItem->id) || self::isBlankOutlineId($rawItem->id)) {
          return array(
            '__failed' => array(
              'status' => 400,
              'message' => 'Each outline item requires an id',
            )
          );
        }
        if (!isset($rawItem->title) || !is_string($rawItem->title)) {
          $rawItem->title = '';
        }
        if (!isset($rawItem->parent)) {
          $rawItem->parent = null;
        }
        if (!isset($rawItem->indent) || !is_numeric($rawItem->indent)) {
          $rawItem->indent = 0;
        }
        if (!isset($rawItem->order) || !is_numeric($rawItem->order)) {
          $rawItem->order = (int) $itemIndex;
        }
        if (!isset($rawItem->slug) || !is_string($rawItem->slug)) {
          $rawItem->slug = '';
        }
        if (!isset($rawItem->metadata) || is_null($rawItem->metadata)) {
          $rawItem->metadata = new stdClass();
        }
        else if (is_array($rawItem->metadata)) {
          $rawItem->metadata = json_decode(json_encode($rawItem->metadata));
        }
        else if (!is_object($rawItem->metadata)) {
          $rawItem->metadata = new stdClass();
        }
        if (isset($rawItem->contents) && !is_string($rawItem->contents)) {
          $rawItem->contents = '';
        }
        if (isset($rawItem->duplicate) && !is_string($rawItem->duplicate)) {
          $rawItem->duplicate = '';
        }
        if (isset($rawItem->delete)) {
          $rawItem->delete = ($rawItem->delete === true);
        }
        $normalizedItems[] = $rawItem;
      }
      unset($rawItems, $rawItem);
      // Invariant: an invalid outline is rejected with a 400 before anything
      // is written (no page folder, no site.json change)
      $invalid = $this->validateOutlineItems($site, $normalizedItems);
      if ($invalid !== null) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => $invalid,
          )
        );
      }
      // DRAFT plugin platform. An outline save is page events: each page it
      // will add, change or remove goes to the page before hooks, in one bulk
      // transaction whose origin is "saveOutline". A veto refuses the whole
      // save here, before anything is written, like an invalid outline. With
      // no active plugin none of this runs, and what the hooks return is
      // never applied, so the save itself is unchanged.
      $pluginOpts = array('origin' => 'saveOutline');
      $pluginChanges = array();
      if (getenv('HAXCMS_PLUGINS') !== 'off') {
        include_once __DIR__ . '/../plugins/HAXCMSPluginSystem.php';
        $pluginOpts['user'] = HAXCMSPluginSystem::userRecord($this->getSiteTokenUserName());
        if (HAXCMSPluginSystem::listening($site, $pluginOpts)) {
          $pluginChanges = HAXCMSPluginSystem::outlineChanges($original, $normalizedItems);
        }
      }
      // spec/06: the whole save is one plugin transaction (before hooks, the
      // writes, after hooks), so transaction.after.end fires once, after the
      // files are written. With no active plugin this is just the save.
      $run = function () use (&$site, &$siteDirectory, &$original, &$originalLocationMap, &$safeLocationMap, &$normalizedItems, &$pluginOpts, &$pluginChanges) {
        if (count($pluginChanges) > 0) {
          $pre = HAXCMSPluginSystem::beforeMany($site, 'page', $pluginChanges, $pluginOpts);
          if (!empty($pre['veto'])) {
            return HAXCMSPluginSystem::vetoFailure($pre['veto']);
          }
        }
        $this->rawParams['items'] = $normalizedItems;
        $items = $this->rawParams['items'];
        $itemMap = array();
        // the pages as they are now, and the ids of the ones whose content this
        // save writes: a page the save does not change keeps its "updated" date
        $pagesBefore = OutlineUpkeep::rememberPages($original);
        $rewritten = array();
        // pages this save deletes, as they were: (object) id, parent, order
        $deleted = array();
        // page id => the trash entry its folder went to
        $trashed = array();
        // ids of the pages that were locked and stay locked through this save
        $keptLocked = array();
        // ids of the pages whose address this save changes: new pages, pages
        // given a new slug or a new parent. Only those, and the pages under
        // them, have their ancestor part re-checked below, so a page whose
        // branch this save leaves alone keeps its address even when it does
        // not follow the canonical slug rule (a Kit's starter pages)
        $addressChanged = array();
        $pageAlternateContentMap = array();
        $normalizeOutlineSlug = function ($slug, $page = null, $pathAuto = false) use ($site) {
          // no segment may be the reserved "x" route (getUniqueSlugName
          // applies the same rule); an empty slug becomes "blank"
          $normalizedSlug = HAXCMSSite::reserveSlugRoutes(
            $GLOBALS['HAXCMS']->generateSlugName($slug)
          );
          if ($normalizedSlug == '') {
            $normalizedSlug = 'blank';
          }
          return $site->getUniqueSlugName($normalizedSlug, $page, $pathAuto);
        };
        $pathautoEnabled = $site->isPathautoEnabled();
        // #3114: the manifest is updated in memory per item and written, along
        // with the RSS / Atom / sitemap / llms.txt / search index rebuild, once
        // per request instead of once per item. $pendingPersist tracks whether
        // an early error return must still flush so the persisted site.json and
        // generated files match what per-item saving used to leave behind.
        //
        // Same result as the NodeJS backend for the same request: site.json
        // holds every page handled so far, new pages included (so a failure
        // never leaves a new page's folder on disk without its outline entry),
        // and the feeds are rebuilt from the items as of the last EXISTING
        // page. $savedItems and $feedItems are those arrays; flushing writes
        // them, not whatever is in memory, so the checkpoint and every failure
        // leave the same site.json and feeds on both backends.
        $pendingPersist = false;
        $feedsPending = false;
        $savedItems = null;
        $feedItems = null;
        // Invariant: a page folder exists only for a page site.json lists.
        // $createdFolders holds the folders this request created (page id =>
        // folder); $listedItems is what site.json lists (what it was loaded
        // with, then what each successful write of it held). A failure
        // removes every created folder site.json does not list
        // (removeUnlistedPageFolders below).
        $createdFolders = array();
        $listedItems = $original;
        $flushPending = function () use ($site, &$pendingPersist, &$feedsPending, &$savedItems, &$feedItems, &$listedItems) {
          // attempted once: the error handler does not retry a failed write,
          // nor rebuild the feeds over it
          // while another array stands in for the items, page lookups scan
          // (#3293); the index is back once the live items are
          $index = $site->outlineIndex;
          if ($pendingPersist) {
            $pendingPersist = false;
            $live = $site->manifest->items;
            $site->manifest->items = $savedItems;
            $site->outlineIndex = null;
            try {
              $site->manifest->save(false);
              $listedItems = $savedItems;
            } catch (Throwable $e) {
              $feedsPending = false;
              throw $e;
            } finally {
              $site->manifest->items = $live;
              $site->outlineIndex = $index;
            }
          }
          if ($feedsPending) {
            $feedsPending = false;
            $live = $site->manifest->items;
            $site->manifest->items = $feedItems;
            $site->outlineIndex = null;
            try {
              $site->updateAlternateFormats();
            } finally {
              $site->manifest->items = $live;
              $site->outlineIndex = $index;
            }
          }
        };
        // a failure part-way through must not lose what per-item saving would
        // already have written: persist what is in memory, then fail as before
        // the pages of $original with a given id, in order (#3293)
        $originalWithId = $this->originalItemsById($original);
        try {
          // slugs answer from the index while pages are saved one by one
          if ($site->outlineIndex !== null) {
            $site->outlineIndex->enableSlugs();
          }
          // items from the POST
          foreach ($items as $key => $item) {
            // a page that was locked and stays locked keeps its title and
            // content; it can still move (and get a new slug) like any page.
            // A save that locks or unlocks a page applies the rest of its
            // changes to it, as the outline designer showed them.
            $keepTitle = false;
            // an existing page keeps the slug it has unless this save changes
            // its title or its parent (haxtheweb/issues#3466): outline-designer
            // sends every page, and regenerating untouched pages' slugs from
            // their titles changed addresses nobody asked to change
            $previousState = null;
            // get a fake item of the existing
            if (!($page = $site->loadNode($item->id))) {
              $page = $GLOBALS['HAXCMS']->outlineSchema->newItem();
              // we don't trust the front end UUID if it wasn't existing already
              $itemMap[$item->id] = $page->id;
            }
            else {
              $previousState = (object) array(
                'title' => isset($page->title) ? (string) $page->title : '',
                'parent' => (string) OutlineUpkeep::parentOf($page),
                'slug' => isset($page->slug) && is_string($page->slug) ? $page->slug : '',
              );
              if (OutlineUpkeep::isLocked($page) && $this->lockedAfterSave($page, $item)) {
                $keepTitle = true;
                $keptLocked[(string) $page->id] = true;
              }
            }
            // set a title if we have one
            if ($item->title != '' && $item->title && !$keepTitle) {
              // Security (SEC-SANITIZE): titles are plain text, same as saveNode;
              // a title that is nothing but markup keeps the existing title
              $plainTitle = SanitizeContent::plainText($item->title);
              if ($plainTitle !== '') {
                // the text "null" or only white space is no title
                // stored without leading or trailing white space
                $page->title = SanitizeContent::isBlankPageTitle($plainTitle) ? SanitizeContent::DEFAULT_PAGE_TITLE : SanitizeContent::trimTitle($plainTitle);
              }
            }
            // description belongs to the JSON Outline Schema item; same handling
            // as the setDescription node operation
            // (mirrors the NodeJS saveOutline fix, haxcms-nodejs PR #46)
            if (isset($item->description) && is_string($item->description)) {
              $page->description = ($item->description === '') ? '' : strip_tags($item->description);
            }
            $cleanTitle = $GLOBALS['HAXCMS']->cleanTitle($page->title);
            if ($item->parent == null) {
              $page->parent = null;
              $page->indent = 0;
            } else {
              // check the item map as backend dictates unique ID
              if (isset($itemMap[$item->parent])) {
                $page->parent = $itemMap[$item->parent];
              } else {
                // set to the parent id
                $page->parent = $item->parent;
              }
              // move it one indentation below the parent; this can be changed later if desired
              $page->indent = $item->indent;
            }
            if (isset($item->order)) {
              // an order that is not a whole number JSON can hold is 0, as in haxcms-nodejs
              $sentOrder = is_scalar($item->order) ? (int)$item->order : 0;
              $page->order = abs($sentOrder) > 9007199254740991 ? 0 : $sentOrder;
            } else {
              $page->order = (int)$key;
            }
            // location is backend-controlled to prevent arbitrary writes
            if (isset($originalLocationMap[$page->id]) && $originalLocationMap[$page->id]) {
              $page->location = $originalLocationMap[$page->id];
            } else {
              // generate a logical page slug
              $page->location = 'pages/' . $page->id . '/index.html';
            }
            // Check for per-page overridePathauto flag
            $overridePathauto = false;
            if (isset($item->metadata) && is_object($item->metadata) && isset($item->metadata->overridePathauto) && $item->metadata->overridePathauto === true) {
              $overridePathauto = true;
            }
            $slugUnchanged = $previousState !== null &&
              $previousState->slug !== '' &&
              $previousState->title === (string) $page->title &&
              $previousState->parent === (string) OutlineUpkeep::parentOf($page);
            // Determine slug based on pathauto and overridePathauto
            if ($slugUnchanged && $pathautoEnabled && !$overridePathauto) {
              // nothing that builds the address changed: keep it
              $page->slug = $previousState->slug;
            }
            else if ($pathautoEnabled && !$overridePathauto) {
              // Pathauto is on and user has not overridden: auto-generate from title
              $page->slug = $normalizeOutlineSlug($cleanTitle, $page, true);
            } else {
              // Pathauto is off, or user has overridden: use client-provided slug or generate from title
              if (isset($item->slug) && $item->slug != '') {
                $page->slug = $normalizeOutlineSlug($item->slug, $page, false);
              } else {
                $page->slug = $normalizeOutlineSlug($cleanTitle, $page, true);
              }
            }
            // verify this exists, front end could have set what they wanted
            // or it could have just been renamed
            // if it doesn't exist currently make sure the name is unique
            if (!$site->loadNode($page->id)) {
              $pageFolder = $siteDirectory . '/' . str_replace('/index.html', '', $page->location);
              $folderExisted = file_exists($pageFolder);
              $site->recurseCopy(
                  HAXCMS_ROOT . '/system/boilerplate/page/default',
                  $pageFolder
              );
              if (!$folderExisted && is_dir($pageFolder)) {
                $createdFolders[$page->id] = $pageFolder;
              }
              $pageAlternateContentMap[$page->id] = '';
            }
            // this would imply existing item, lets see if it moved or needs moved
            else {
                $moved = false;
                foreach ($originalWithId($page->id) as $tmpItem) {
                    // see if this is something moving as opposed to brand new
                    if (
                        JSONOutlineSchema::sameOutlineId($tmpItem->id, $page->id) &&
                        $tmpItem->slug != ''
                    ) {
                        // core support for automatically managing paths to make them nice
                        if ($slugUnchanged && $pathautoEnabled && !$overridePathauto) {
                            $moved = true;
                        }
                        else if ($pathautoEnabled && !$overridePathauto) {
                            $moved = true;
                            $page->slug = $normalizeOutlineSlug(
                              $GLOBALS['HAXCMS']->cleanTitle($page->title),
                              $page,
                              true
                            );
                        }
                        else if ($tmpItem->slug != $page->slug) {
                            $moved = true;
                            $page->slug = $normalizeOutlineSlug($page->slug, $page, false);
                        }
                    }
                }
                // it wasn't moved and it doesn't exist... let's fix that
                // this is beyond an edge case
                if (
                    !$moved &&
                    !file_exists($siteDirectory . '/' . $page->location)
                ) {
                    $pAuto = false;
                    if ($pathautoEnabled && !$overridePathauto) {
                      $pAuto = true;
                    }
                    $tmpTitle = $normalizeOutlineSlug($cleanTitle, $page, $pAuto);
                    $page->location = 'pages/' . $page->id . '/index.html';
                    $page->slug = $tmpTitle;
                    $pageFolder = $siteDirectory . '/' . str_replace('/index.html', '', $page->location);
                    $folderExisted = file_exists($pageFolder);
                    $site->recurseCopy(
                        HAXCMS_ROOT . '/system/boilerplate/page/default',
                        $pageFolder
                    );
                    if (!$folderExisted && is_dir($pageFolder)) {
                      $createdFolders[$page->id] = $pageFolder;
                    }
                    $pageAlternateContentMap[$page->id] = '';
                }
            }
            if (!isset($page->slug) || !is_string($page->slug) || $page->slug == '') {
                $page->slug = $normalizeOutlineSlug($cleanTitle, $page, true);
            }
            if (
              $previousState === null ||
              $previousState->slug !== $page->slug ||
              $previousState->parent !== (string) OutlineUpkeep::parentOf($page)
            ) {
              $addressChanged[(string) $page->id] = true;
            }
            $safeLocationMap[$page->id] = $page->location;
            // check for any metadata keys that did come over
            if (isset($item->metadata) && (is_object($item->metadata) || is_array($item->metadata))) {
              // Security (SEC-SANITIZE): route client metadata through the same
              // per-field sanitisation saveNode applies instead of mass-assigning
              SanitizeContent::applyPageMetadata(
                $page,
                $item->metadata,
                $GLOBALS['HAXCMS']->getThemes()
              );
            }
            // safety check for new things
            if (!isset($page->metadata->created)) {
                $page->metadata->created = time();
                $page->metadata->images = array();
                $page->metadata->videos = array();
            }
            // always update at this time
            $page->metadata->updated = time();
            $existing = (bool) $site->loadNode($page->id);
            if ($existing) {
                $site->updateNode($page, false);
            } else {
                // a new page: published, locked and hideInMenu are written
                // explicitly, as createNode and a Kit write them
                SanitizeContent::applyNewPageFlags($page);
                $site->manifest->addItem($page);
            }
            // site.json as of this page, and the feeds as of the last
            // existing one (as the NodeJS backend writes them)
            $pendingPersist = true;
            $savedItems = $site->manifest->items;
            if ($existing) {
                $feedsPending = true;
                $feedItems = $savedItems;
            }
          }
          if ($site->outlineIndex !== null) {
            $site->outlineIndex->disableSlugs();
          }
          // a page's address is built from its ancestors' as they were when
          // the page was processed. A save that lists a page before an
          // ancestor it renames or moves leaves that page under the ancestor's
          // old address: re-slug those, top-down. outline-designer sends
          // parents first, so its saves have nothing stale here and are
          // written as before.
          if ($site->isPathautoEnabled()) {
            $sentIds = array();
            foreach ($items as $sentItem) {
              $sentId = isset($itemMap[$sentItem->id]) ? $itemMap[$sentItem->id] : $sentItem->id;
              $sentIds[(string) $sentId] = true;
            }
            $live = $site->manifest->items;
            $entries = array();
            $position = 0;
            foreach ($live as $liveItem) {
              if (!is_object($liveItem) || !isset($sentIds[(string) $liveItem->id])) {
                continue;
              }
              $depth = 0;
              $seen = array((string) $liveItem->id => true);
              $up = $liveItem;
              while (isset($up->parent) && $up->parent !== '' && ($up = $site->loadNode($up->parent)) && !isset($seen[(string) $up->id])) {
                $seen[(string) $up->id] = true;
                $depth++;
              }
              $entries[] = array('item' => $liveItem, 'position' => $position++, 'depth' => $depth);
            }
            usort($entries, function ($x, $y) {
              if ($x['depth'] !== $y['depth']) {
                return $x['depth'] - $y['depth'];
              }
              return $x['position'] - $y['position'];
            });
            foreach ($entries as $entry) {
              if (
                $this->inChangedBranch($site, $entry['item'], $addressChanged) &&
                $this->hasStaleAncestorSlug($site, $entry['item'])
              ) {
                OutlineUpkeep::reslugPageAndBranch($site, $entry['item'], $live);
              }
            }
          }
          // siblings that share an order are told apart by their position in
          // the manifest; keep the order the request sent them in (the order
          // the outline showed), so a tie never depends on how the save ran.
          // Only sent siblings that share a parent and an order move, and only
          // between the slots they already hold, so saves without ties write
          // exactly what they always did
          $requested = array();
          foreach ($items as $position => $sent) {
            $sentId = isset($itemMap[$sent->id]) ? $itemMap[$sent->id] : $sent->id;
            if (!isset($requested[$sentId])) {
              $requested[$sentId] = $position;
            }
          }
          $tied = array();
          foreach ($site->manifest->items as $slot => $manifestItem) {
            if (!isset($requested[$manifestItem->id])) {
              continue;
            }
            $tieKey = (string) $manifestItem->parent . "\0" . (string) $manifestItem->order;
            $tied[$tieKey][] = $slot;
          }
          foreach ($tied as $slots) {
            if (count($slots) < 2) {
              continue;
            }
            $group = array();
            foreach ($slots as $slot) {
              $group[] = $site->manifest->items[$slot];
            }
            usort($group, function ($a, $b) use ($requested) {
              return $requested[$a->id] <=> $requested[$b->id];
            });
            foreach ($slots as $k => $slot) {
              $site->manifest->items[$slot] = $group[$k];
            }
          }
          // checkpoint: write the structure once here, as per-item saving had
          // it by this point, so a failure in the content or delete phase
          // below leaves the same site.json and feeds behind
          $flushPending();
          // process any duplicate / contents requests we had now that structure is sane
          // including potentially duplication of material from something
          // we are about to act on and now that we have the map
          $items = $this->rawParams['items'];
          foreach ($items as $key => $item) {
            // load the item, or the item as built out of the itemMap
            // since we reset the UUID on creation
            if (!($page = $site->loadNode($item->id))) {
              if (isset($itemMap[$item->id])) {
                $page = $site->loadNode($itemMap[$item->id]);
              }
            }
            if (!$page) {
              $flushPending();
              return array(
                '__failed' => array(
                  'status' => 400,
                  'message' => 'invalid page reference',
                )
              );
            }
            $expectedLocation = null;
            if (isset($safeLocationMap[$page->id]) && $safeLocationMap[$page->id]) {
              $expectedLocation = $safeLocationMap[$page->id];
            } else {
              $expectedLocation = $this->normalizeOutlineLocation($page->location);
            }
            if (!$expectedLocation) {
              $flushPending();
              return array(
                '__failed' => array(
                  'status' => 400,
                  'message' => 'invalid page location',
                )
              );
            }
            // location is backend-controlled based on page id, ignore client input
            if (!$this->getValidatedOutlineWriteTarget($siteDirectory, $expectedLocation)) {
              $flushPending();
              return array(
                '__failed' => array(
                  'status' => 400,
                  'message' => 'invalid write target',
                )
              );
            }
            $page->location = $expectedLocation;
            // a page that was locked before this save and is still locked
            // after it keeps its content
            $keepContent = isset($keptLocked[(string) $page->id]);
            $alternateContent = '';
            $shouldWriteAlternate = false;
            if (isset($pageAlternateContentMap[$page->id])) {
              $shouldWriteAlternate = true;
            }
            if (isset($item->duplicate) && !$keepContent) {
              // load the node we are duplicating with support for the same map needed for page loading
              if (!$nodeToDuplicate = $site->loadNode($item->duplicate)) {
                if (isset($itemMap[$item->duplicate])) {
                  $nodeToDuplicate = $site->loadNode($itemMap[$item->duplicate]);
                }
              }
              if (!$nodeToDuplicate) {
                $flushPending();
                return array(
                  '__failed' => array(
                    'status' => 400,
                    'message' => 'invalid duplicate source',
                  )
                );
              }
              $content = $site->getPageContent($nodeToDuplicate);
              if (!$this->isLikelyHtmlContent($content)) {
                $flushPending();
                return array(
                  '__failed' => array(
                    'status' => 400,
                    'message' => 'invalid duplicate content',
                  )
                );
              }
              // write it to the file system
              $alternateContent = SanitizeContent::sanitizeHTMLForStorage($content);
              $bytes = $page->writeLocation(
                $alternateContent,
                HAXCMS_ROOT .
                '/' .
                $GLOBALS['HAXCMS']->sitesDirectory .
                '/' .
                $site->manifest->metadata->site->name .
                '/'
              );
              if ($bytes === false) {
                $flushPending();
                return array(
                  '__failed' => array(
                    'status' => 500,
                    'message' => 'failed to write',
                  )
                );
              }
              $shouldWriteAlternate = true;
            }
            // contents that were shipped across, and not null, take priority over a dup request
            if (!$keepContent && isset($item->contents) && $item->contents && $item->contents != '') {
              if (!$this->isLikelyHtmlContent($item->contents)) {
                $flushPending();
                return array(
                  '__failed' => array(
                    'status' => 400,
                    'message' => 'invalid page contents',
                  )
                );
              }
              // write it to the file system
              $alternateContent = SanitizeContent::sanitizeHTMLForStorage($item->contents);
              $bytes = $page->writeLocation(
                $alternateContent,
                HAXCMS_ROOT .
                '/' .
                $GLOBALS['HAXCMS']->sitesDirectory .
                '/' .
                $site->manifest->metadata->site->name .
                '/'
              );
              if ($bytes === false) {
                $flushPending();
                return array(
                  '__failed' => array(
                    'status' => 500,
                    'message' => 'failed to write',
                  )
                );
              }
              $shouldWriteAlternate = true;
            }
            if ($shouldWriteAlternate) {
              $rewritten[(string) $page->id] = true;
              $site->writePageAlternateFormats($page, $alternateContent);
            }
            // #3043: rebuild page.metadata.files from a content path-scan so
            // the uuid set stays in sync. If content was just written, scan that;
            // otherwise read the current on-disk content so moved pages keep
            // their uuid refs and legacy object-shape entries self-heal.
            $scanContent = $shouldWriteAlternate ? $alternateContent : '';
            if ($scanContent === '' && method_exists($site, 'readPageContent')) {
              $scanContent = (string) $site->readPageContent($page);
            }
            FileContentScanner::rebuildPageFilesUuids($site, $page, $scanContent);
          }
          $items = $this->rawParams['items'];
          // now, we can finally delete as content operations have finished
          foreach ($items as $key => $item) {
            // verify if we were told to delete this item via flag not in the real spec
            if (isset($item->delete) && $item->delete == TRUE) {
              // load the item, or the item as built out of the itemMap
              // since we reset the UUID on creation
              if (!($page = $site->loadNode($item->id))) {
                if (isset($itemMap[$item->id])) {
                  $page = $site->loadNode($itemMap[$item->id]);
                }
              }
              if (!$page) {
                continue;
              }
              $deleted[] = (object) array(
                'id' => $page->id,
                'parent' => isset($page->parent) ? $page->parent : null,
                'order' => isset($page->order) ? $page->order : 0,
              );
              // its folder goes to the site's trash first and comes back if the
              // outline cannot be saved (haxtheweb/issues#3466). A folder that
              // cannot be moved leaves the page where it was, as before.
              $pageFolder = SiteTrash::pageFolder($site, $page, $site->manifest->items);
              $trashId = null;
              try {
                $trashId = SiteTrash::trashPage($site, $page, 'saveOutline', $site->manifest->items);
              } catch (Throwable $trashError) {
                $trashId = null;
              }
              try {
                // haxtheweb/issues#3293: site.json is written per deleted
                // page as before; the generated files are rebuilt once,
                // after the last one ($flushPending below), instead of once
                // per page. A failure part-way rebuilds them from the last
                // site.json written, as per-page rebuilding left them.
                $site->deleteNode($page, false);
              } catch (Throwable $deleteError) {
                if ($trashId !== null) {
                  SiteTrash::undoTrashPage($site, $trashId, $pageFolder);
                }
                throw $deleteError;
              }
              $feedsPending = true;
              $feedItems = $site->manifest->items;
              if ($trashId !== null) {
                $trashed[(string) $page->id] = $trashId;
              }
              $site->gitCommit(
                'Page deleted: ' . $page->title . ' (' . $page->id . ')'
              );
            }
          }
          // the generated files the deletes above put off, once
          $flushPending();
          // everything sent is applied: what is left works from the outline
          // itself (haxtheweb/issues#3261)
          $this->rawParams['items'] = array();
          $normalizedItems = array();
          unset($items, $item);
        } catch (Throwable $e) {
          try {
            $flushPending();
          } catch (Throwable $flushError) {
            // the original failure is the one to report
          }
          $this->removeUnlistedPageFolders($site, $createdFolders, $listedItems);
          throw $e;
        }
        $site->manifest->save();
        // a deleted page's children that this save keeps move up one level,
        // into its place, with addresses and depths to match. outline-designer
        // deletes a page's whole branch, so its saves leave no such children
        // and are written exactly as before. A deleted page inside another
        // deleted page hands its children on, so they end up under the nearest
        // page that is kept: innermost first, so each deleted page hands all
        // of its children on once.
        $deletedById = array();
        foreach ($deleted as $d) {
          $deletedById[(string) $d->id] = $d;
        }
        $nesting = array();
        foreach ($deleted as $position => $d) {
          $depth = 0;
          $seen = array((string) $d->id => true);
          $p = $d->parent;
          while ($p !== null && $p !== '' && isset($deletedById[(string) $p]) && !isset($seen[(string) $p])) {
            $seen[(string) $p] = true;
            $depth++;
            $p = $deletedById[(string) $p]->parent;
          }
          $nesting[] = array('d' => $d, 'position' => $position, 'depth' => $depth);
        }
        // Among deleted pages at the same depth, the one furthest down goes
        // first: taking a page's place moves the siblings after it down, and
        // a deleted page is no longer in the outline to move with them, so
        // handling the first one first left the next one's children in a
        // place that was already taken (haxtheweb/issues#3542). Same in
        // haxcms-nodejs.
        usort($nesting, function ($x, $y) {
          if ($x['depth'] !== $y['depth']) {
            return $y['depth'] - $x['depth'];
          }
          $byOrder = OutlineUpkeep::orderOf($y['d']) <=> OutlineUpkeep::orderOf($x['d']);
          if ($byOrder !== 0) {
            return $byOrder;
          }
          return $x['position'] - $y['position'];
        });
        $adopted = array();
        foreach ($nesting as $entry) {
          foreach (OutlineUpkeep::adoptChildren($site->manifest->items, $entry['d']) as $movedPage) {
            $adopted[] = $movedPage;
          }
        }
        if (count($adopted) > 0) {
          $live = $site->manifest->items;
          $seenAdopted = array();
          foreach ($adopted as $movedPage) {
            if (isset($seenAdopted[(string) $movedPage->id])) {
              continue;
            }
            $seenAdopted[(string) $movedPage->id] = true;
            OutlineUpkeep::reslugPageAndBranch($site, $movedPage, $live);
          }
          OutlineUpkeep::syncIndentToDepth($live);
          $site->manifest->save();
          // the feeds follow, as the orphan rescue below does, so a failure in
          // the managed files rebuild leaves feeds that match site.json
          $site->updateAlternateFormats();
        }
        // now, we need to look for orphans if we deleted anything
        $orphanCheck = $site->manifest->items;
        $orphansRescued = false;
        foreach ($orphanCheck as $key => $item) {
          // just to be safe..
          if ($page = $site->loadNode($item->id)) {
            // ensure that parent is valid to rescue orphan items
            if ($page->parent != null && !($parentPage = $site->loadNode($page->parent))) {
              $page->parent = null;
              // force to bottom of things while still being in old order if lots of things got axed
              $page->order = (int)$page->order + count($site->manifest->items) - 1;
              // in memory only: the save and rebuild below cover every orphan
              $site->updateNode($page, false);
              $orphansRescued = true;
            }
          }
        }
        // per-item saving wrote site.json and rebuilt the feeds after every
        // rescued orphan; doing that once leaves the same feeds (and service
        // worker, which hashes site.json) if rebuildManagedFiles() below fails
        if ($orphansRescued) {
          $site->manifest->save(false);
          $site->updateAlternateFormats();
        }
        // the pages under each parent are numbered 0..n-1, in the sequence a
        // reader sees them (by order, then position in site.json): an
        // indent, outdent, delete or rescued orphan leaves no gap or repeat
        // behind. Only order values change. Same in haxcms-nodejs saveOutline.
        OutlineUpkeep::compactSiblingOrders($site->manifest->items);
        OutlineUpkeep::keepUnchangedDates($site->manifest->items, $pagesBefore, $rewritten);
        $site->manifest->metadata->site->updated = time();
        $site->manifest->save();
        // rebuild managed files after manifest changes that may affect generated output
        $site->rebuildManagedFiles();
        // update alt formats like rss as we did massive changes
        $site->updateAlternateFormats();
        // one commit for the whole save: the outline changes (moves,
        // renames) belong to it, not to a separate "Managed files updated"
        // commit, so Page history names them as the outline save that made
        // them (haxtheweb/issues#3540). Same in haxcms-nodejs saveOutline.
        $site->gitCommit('Outline updated in bulk');
        // DRAFT plugin platform: the page after hooks, with each page as it was
        // stored (a new page under its server id)
        if (count($pluginChanges) > 0) {
          try {
            foreach ($pluginChanges as $pluginIndex => $pluginChange) {
              if ($pluginChange['op'] === 'delete') {
                continue;
              }
              $pluginId = $pluginChange['record']['id'];
              $storedPage = $site->loadNode(isset($itemMap[$pluginId]) ? $itemMap[$pluginId] : $pluginId);
              if ($storedPage) {
                $pluginChanges[$pluginIndex]['record'] = HAXCMSPluginEngine::json($storedPage);
              }
            }
            HAXCMSPluginSystem::afterMany($site, 'page', $pluginChanges, $pluginOpts);
          } catch (Throwable $e) {
            // the outline is saved; a plugin failing afterwards never turns
            // that into an error
            error_log('HAXcms plugins: outline after hooks failed: ' . $e->getMessage());
          }
        }
        // D49: return items wrapped in an object with 'items' key so the
        // siteMutation.php wrapper produces {status:200, data:{items:[...]}}
        // matching the Node canonical outline success shape.
        // idMap (client id -> server id for new items) lets clients update
        // their own references to the pages they created
        // (mirrors the NodeJS saveOutline fix, haxcms-nodejs PR #46).
        // Cast to object so an empty map serializes as {} (site-spec declares
        // idMap as type: object) and numeric client ids stay object keys.
        return array(
          'items' => $site->manifest->items,
          'idMap' => (object) $itemMap,
          // page id => trash entry id for each page this save deleted
          'trashed' => (object) $trashed,
        );
      };
      if (getenv('HAXCMS_PLUGINS') === 'off') {
        return $run();
      }
      return HAXCMSPluginSystem::operation($site, $pluginOpts + array(
        'op' => 'saveOutline',
        'statusOf' => array('HAXCMSPluginSystem', 'statusOfResult'),
      ), $run);
    } else {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'invalid site token',
        )
      );
    }
  }
}
