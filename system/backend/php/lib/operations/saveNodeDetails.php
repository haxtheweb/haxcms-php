<?php
include_once dirname(__FILE__) . '/../FileContentScanner.php';
include_once dirname(__FILE__) . '/../PageImageInfo.php';
include_once dirname(__FILE__) . '/../OutlineUpkeep.php';
include_once dirname(__FILE__) . '/../NodeOperationPhrases.php';
include_once dirname(__FILE__) . '/../ItemSave.php';
trait OperationsRouteSaveNodeDetails {
  /**
   * The commit message for a page details change, in words a person reads
   * in Page history ("Page locked: Syllabus"), not the operation's code
   * name. haxcms-nodejs nodeDetailOperations writes the same messages.
   */
  public static function nodeOperationMessage($operation, $page) {
    $phrase = NodeOperationPhrases::phrase($operation, $page);
    if ($phrase === null) {
      $phrase = 'Page details updated';
    }
    return $phrase . ': ' . (isset($page->title) ? $page->title : '');
  }

  public function saveNodeDetails() {
    if (isset($this->params['site_token']) && $GLOBALS['HAXCMS']->validateRequestToken($this->params['site_token'], $this->getSiteTokenUserName() . ':' . $this->params['site']['name'])) {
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
      if (!isset($this->params['node']['id'])) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'Missing node id',
          )
        );
      }
      $operation = isset($this->params['node']['details']['operation']) ? $this->params['node']['details']['operation'] : null;
      if (in_array($operation, self::pageDetailOperations(), true) && !$this->platformAllows($site, 'pageBreak')) {
        return array(
          '__failed' => array(
            'status' => 403,
            'message' => 'Page details editing is disabled for this site',
          )
        );
      }
      $page = $site->loadNode($this->params['node']['id']);
      if (!$page) {
        return array(
          '__failed' => array(
            'status' => 404,
            'message' => 'Node not found',
          )
        );
      }
      // Store original count for safety check
      // a lock keeps a page's title and content; it can still move, the same
      // as an outline save moves it. Anything else waits for it to be unlocked.
      if (
        OutlineUpkeep::isLocked($page) &&
        $operation !== 'setLocked' &&
        !in_array($operation, array('moveUp', 'moveDown', 'indent', 'outdent', 'setParent'), true)
      ) {
        return array(
          '__failed' => array(
            'status' => 423,
            'message' => 'Page is locked',
            'reason' => 'locked',
          )
        );
      }
      // the same refusals as a page save by its values (ItemSave.php), before
      // anything changes: no parent that loses the page, no address used twice
      $details = $this->params['node']['details'] ?? array();
      try {
        if ($operation === 'setParent') {
          ItemSave::checkParent($site->manifest->items, $page, !empty($details['parent']) ? $details['parent'] : null);
        }
        if ($operation === 'setSlug' && !empty($details['slug'])) {
          ItemSave::checkSlug(
            $site->manifest->items,
            $page,
            HAXCMSSite::reserveSlugRoutes($GLOBALS['HAXCMS']->generateSlugName($details['slug']))
          );
        }
      }
      catch (ItemSaveException $e) {
        return $e->failure();
      }
      // DRAFT plugin platform: a change to a page's details is a page save; a veto refuses it before it is applied
      include_once __DIR__ . '/../plugins/HAXCMSPluginSystem.php';
      $pluginRecord = json_decode(json_encode($page), true);
      $pluginSave = HAXCMSPluginSystem::pageSave(
        $site,
        is_array($pluginRecord) ? array_merge($pluginRecord, array('operation' => $operation)) : $pluginRecord,
        $pluginRecord,
        // the log says what the operation did ("Page locked")
        array('user' => HAXCMSPluginSystem::userRecord($this->getSiteTokenUserName()), 'operation' => $operation)
      );
      if (!empty($pluginSave['veto'])) {
        return HAXCMSPluginSystem::vetoFailure($pluginSave['veto']);
      }
      $failed = $this->mutatePage($site, $page, $this->params['node']['details'] ?? array(), $operation);
      if ($failed) {
        return $failed;
      }
      self::writePage($site, $page, self::nodeOperationMessage($operation, $page));
      HAXCMSPluginSystem::saved($site, $pluginSave['state'], $site->loadNode($page->id) ?: null);

      $updated = $site->loadNode($page->id);
      return array(
        'status' => 200,
        'data' => $updated,
      );
    }
    else {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'invalid site token',
        )
      );
    }
  }

  // the operations that change what a page says about itself, rather than
  // where it sits
  private static function pageDetailOperations() {
    return array(
      'setTitle',
      'setDescription',
      'setTags',
      'setIcon',
      'setMedia',
      'setImage',
      'setRelatedItems',
      'setLocked',
      'setPublished',
      'setHideInMenu',
    );
  }

  /** Re-slug the page from its title under its current parent, then its branch. */
  private function reslugPageAndBranch($site, $page, $items) {
    if (!$site->isPathautoEnabled() || (isset($page->metadata->overridePathauto) && $page->metadata->overridePathauto === true)) {
      return;
    }
    $page->slug = $site->getUniqueSlugName($GLOBALS['HAXCMS']->cleanTitle($page->title), $page, true);
    // so getUniqueSlugName can see parent changes
    $site->manifest->items = $items;
    $changedIds = array($page->id);
    $keepGoing = true;
    while ($keepGoing) {
      $keepGoing = false;
      foreach ($items as $item) {
        if (in_array($item->parent, $changedIds) && !in_array($item->id, $changedIds)) {
          $childOverride = isset($item->metadata->overridePathauto) && $item->metadata->overridePathauto === true;
          if (!$childOverride) {
            $item->slug = $site->getUniqueSlugName($GLOBALS['HAXCMS']->cleanTitle($item->title), $item, true);
            $changedIds[] = $item->id;
            $keepGoing = true;
          }
        }
      }
    }
  }

  // change the page in memory; nothing is written. Answers a failure or null
  private function mutatePage($site, $page, $details, $operation) {
    $originalItemCount = count($site->manifest->items);
    $items = $site->manifest->items;
    $outlineOperations = array('moveUp', 'moveDown', 'indent', 'outdent', 'setParent');
    $isOutlineOperation = in_array($operation, $outlineOperations, true);
    $siblings = array();
    $position = false;
    if ($isOutlineOperation) {
      // number every group 0..n-1 first: siblings that share an order have
      // no defined neighbour, and an order the client sends counts positions
      OutlineUpkeep::compactSiblingOrders($items);
      $siblings = OutlineUpkeep::sortedSiblings($items, OutlineUpkeep::parentOf($page));
      $position = array_search($page, $siblings, true);
    }
    switch ($operation) {
      case 'moveUp':
        if ($position !== false && $position > 0) {
          $other = $siblings[$position - 1];
          $otherOrder = OutlineUpkeep::orderOf($other);
          $other->order = OutlineUpkeep::orderOf($page);
          $page->order = $otherOrder;
        }
        break;
      case 'moveDown':
        if ($position !== false && $position < count($siblings) - 1) {
          $other = $siblings[$position + 1];
          $otherOrder = OutlineUpkeep::orderOf($other);
          $other->order = OutlineUpkeep::orderOf($page);
          $page->order = $otherOrder;
        }
        break;
      case 'indent':
        if ($position !== false && $position > 0) {
          $prev = $siblings[$position - 1];
          if ($prev && OutlineUpkeep::moveTooDeep($items, $page, $prev->id)) {
            return self::tooDeepFailure();
          }
          if ($prev) {
            $page->parent = $prev->id;
            $page->indent = isset($prev->indent) ? ((int)$prev->indent + 1) : 1;
            // the page is now one of $prev's children: leave it out, or
            // its own old order counts as the last child's
            $page->order = OutlineUpkeep::lastSiblingOrder($items, $prev->id, $page) + 1;
          }
        }
        $this->reslugPageAndBranch($site, $page, $items);
        break;
      case 'outdent':
        if (isset($page->parent) && $page->parent !== null) {
          $parentNode = $site->loadNode($page->parent);
          $newParent = $parentNode ? $parentNode->parent : null;
          $insertAfterOrder = $parentNode && isset($parentNode->order) ? ((int)$parentNode->order + 1) : 0;
          // shift siblings in new parent group to make space
          foreach ($items as $it) {
            $p = isset($it->parent) ? $it->parent : null;
            if ($p === $newParent && isset($it->order) && (int)$it->order >= $insertAfterOrder) {
              $it->order = (int)$it->order + 1;
            }
          }
          $page->parent = $newParent;
          $page->indent = isset($page->indent) ? max(((int)$page->indent) - 1, 0) : 0;
          $page->order = $insertAfterOrder;
        }
        $this->reslugPageAndBranch($site, $page, $items);
        break;
      case 'setParent':
        // Move page under a specific parent
        // Use array_key_exists to properly handle null values
        $newParent = array_key_exists('parent', $details) ? $details['parent'] : null;
        $requestedOrder = array_key_exists('order', $details) ? $details['order'] : null;
        // account for this being set to empty string which means null
        if (!$newParent || $newParent === '') {
          $newParent = null;
        }
        if (OutlineUpkeep::moveTooDeep($items, $page, $newParent)) {
          return self::tooDeepFailure();
        }
        // Update the page's parent and order
        $page->parent = $newParent;
        if (is_int($requestedOrder) || is_float($requestedOrder) || (is_string($requestedOrder) && preg_match('/^\s*-?\d+/', $requestedOrder))) {
          // the page takes the spot it asked for; whoever held it moves down
          $page->order = (int) $requestedOrder;
          OutlineUpkeep::makeRoomFor($items, $page);
        } else {
          // no order given: the page goes to the end of its new siblings
          $page->order = OutlineUpkeep::lastSiblingOrder($items, $newParent, $page) + 1;
        }
        // Calculate indent based on new parent depth
        if ($newParent === null) {
          $page->indent = 0;
        } else {
          $parentNode = $site->loadNode($newParent);
          $page->indent = $parentNode && isset($parentNode->indent) ? ((int)$parentNode->indent + 1) : 1;
        }
        // If pathauto is on and overridePathauto is not set, regenerate the slug and cascade
        $this->reslugPageAndBranch($site, $page, $items);
        break;
      // Singular field modification operations
      case 'setTitle':
        if (array_key_exists('title', $details) && $details['title'] !== '') {
          // stored without leading or trailing white space, like every
          // other write path and the CLI
          $page->title = SanitizeContent::trimTitle(strip_tags($details['title']));
          // white space or the text "null" is no title
          if (SanitizeContent::isBlankPageTitle($page->title)) {
            $page->title = SanitizeContent::DEFAULT_PAGE_TITLE;
          }
          // If pathauto is on and overridePathauto is not set, regenerate the slug and cascade
          $this->reslugPageAndBranch($site, $page, $items);
        }
        break;
      case 'setDescription':
        if (array_key_exists('description', $details)) {
          if ($details['description'] !== '') {
            $page->description = strip_tags($details['description']);
          } else {
            $page->description = '';
          }
        }
        break;
      case 'setTags':
        if (!isset($page->metadata)) {
          $page->metadata = new stdClass();
        }
        if (array_key_exists('tags', $details)) {
          if ($details['tags'] !== '' && $details['tags'] !== null) {
            $tagsValue = $details['tags'];
            // a list of tags means the same as the comma separated text the
            // editor sends; join it (as haxcms-nodejs does) instead of
            // casting the array to the word "Array"
            if (is_array($tagsValue)) {
              $tagsValue = implode(',', array_map(function ($tag) {
                if (is_bool($tag)) {
                  return $tag ? 'true' : 'false';
                }
                return is_scalar($tag) ? (string) $tag : '';
              }, $tagsValue));
            }
            $page->metadata->tags = SanitizeContent::plainText(
              $tagsValue
            );
          } else {
            unset($page->metadata->tags);
          }
        }
        break;
      case 'setIcon':
        if (!isset($page->metadata)) {
          $page->metadata = new stdClass();
        }
        if (array_key_exists('icon', $details)) {
          if ($details['icon'] !== '' && $details['icon'] !== null) {
            $page->metadata->icon = SanitizeContent::sanitizeMetadataValue(
              $details['icon'],
              false
            );
          } else {
            unset($page->metadata->icon);
          }
        }
        break;
      case 'setMedia':
      case 'setImage':
        if (!isset($page->metadata)) {
          $page->metadata = new stdClass();
        }
        if (array_key_exists('image', $details)) {
          // a value that is blank once cleaned removes the image instead
          // of saving '' (haxcms-nodejs does the same, haxtheweb/issues#3394)
          $cleanImage = '';
          // a string, or it counts as blank ((string) of a list was
          // saved as "Array")
          if (is_string($details['image']) && $details['image'] !== '') {
            $cleanImage = SanitizeContent::sanitizeURLValue(
              $details['image'],
              ''
            );
          }
          $before = isset($page->metadata->image) ? $page->metadata->image : null;
          if (is_string($cleanImage) && trim($cleanImage) !== '') {
            $page->metadata->image = $cleanImage;
          } else {
            unset($page->metadata->image);
          }
          // a framing belongs to the image it framed (haxtheweb/issues#2976)
          $after = isset($page->metadata->image) ? $page->metadata->image : null;
          if ($after !== $before && property_exists($page->metadata, 'imageFraming')) {
            unset($page->metadata->imageFraming);
          }
        }
        break;
      case 'setRelatedItems':
        if (!isset($page->metadata)) {
          $page->metadata = new stdClass();
        }
        if (array_key_exists('relatedItems', $details)) {
          if ($details['relatedItems'] !== '' && $details['relatedItems'] !== null) {
            $page->metadata->relatedItems = SanitizeContent::sanitizeMetadataValue(
              $details['relatedItems']
            );
          } else {
            unset($page->metadata->relatedItems);
          }
        }
        break;
      case 'setLocked':
        if (!isset($page->metadata)) {
          $page->metadata = new stdClass();
        }
        if (array_key_exists('locked', $details)) {
          $page->metadata->locked = filter_var($details['locked'], FILTER_VALIDATE_BOOLEAN);
        }
        break;
      case 'setPublished':
        if (!isset($page->metadata)) {
          $page->metadata = new stdClass();
        }
        if (array_key_exists('published', $details)) {
          $page->metadata->published = filter_var($details['published'], FILTER_VALIDATE_BOOLEAN);
        }
        break;
      case 'setHideInMenu':
        if (!isset($page->metadata)) {
          $page->metadata = new stdClass();
        }
        if (array_key_exists('hideInMenu', $details)) {
          $page->metadata->hideInMenu = filter_var($details['hideInMenu'], FILTER_VALIDATE_BOOLEAN);
        }
        break;
      case 'setSlug':
        // Limited case - allow modifying slug but validate it's unique
        if (array_key_exists('slug', $details) && $details['slug'] !== '') {
          $newSlug = $details['slug'];
          // no segment may be the reserved "x" route
          $page->slug = HAXCMSSite::reserveSlugRoutes(
            $GLOBALS['HAXCMS']->generateSlugName($newSlug)
          );
          // When user manually sets a slug, mark it as overridden so pathauto won't overwrite it
          if (!isset($page->metadata)) {
            $page->metadata = new stdClass();
          }
          $page->metadata->overridePathauto = true;
        }
        break;
      case 'setOverridePathauto':
        if (!isset($page->metadata)) {
          $page->metadata = new stdClass();
        }
        if (array_key_exists('overridePathauto', $details)) {
          $page->metadata->overridePathauto = filter_var($details['overridePathauto'], FILTER_VALIDATE_BOOLEAN);
        }
        break;
      default:
        break;
    }

    // a page details change is a change to the page: its updated time
    // moves, the same as a content save (a move in the outline is not)
    if (in_array($operation, self::pageDetailOperations(), true)) {
      if (!isset($page->metadata)) {
        $page->metadata = new stdClass();
      }
      $page->metadata->updated = time();
    }
    // no gaps or repeats left behind in the old or the new group, and
    // indent is the page's depth, for the moved page and the branch under it
    if ($isOutlineOperation) {
      OutlineUpkeep::compactSiblingOrders($items);
      OutlineUpkeep::syncIndentToDepth($items);
    }
    // Since loadNode returns a reference, $page modifications already update the manifest
    // Only reassign items if we made a copy that needs to go back
    $site->manifest->items = $items;
    
    // Safety check: ensure item count hasn't changed
    if (count($site->manifest->items) !== $originalItemCount) {
      return array(
        '__failed' => array(
          'status' => 500,
          'message' => 'Item count mismatch: expected ' . $originalItemCount . ' but got ' . count($site->manifest->items) . '. Operation aborted to prevent data loss.',
        )
      );
    }
    return null;
  }

  private static function writePage($site, $page, $message) {
    // #3043: rebuild page.metadata.files from a content path-scan so the
    // uuid set stays in sync (and legacy object-shape entries self-heal to
    // uuids on the next details save). Reads the current on-disk content.
    $pageContentForScan = '';
    if (method_exists($site, 'getPageContent')) {
      $pageContentForScan = (string) $site->getPageContent($page);
    }
    FileContentScanner::rebuildPageFilesUuids($site, $page, $pageContentForScan);
    // the page image's size and small copy (haxtheweb/issues#3578)
    PageImageInfo::describePage($site, $page);
    $site->manifest->metadata->site->updated = time();
    $site->manifest->save(false);
    $site->updateAlternateFormats();
    $site->gitCommit($message);
  }

  /**
   * Save one page by its values (ItemSave.php works out the operations).
   * They run in memory and the page is written once, as one commit and one
   * page save for plugins. params: site, site_token, node.id and item, the
   * values by name.
   */
  public function saveItemValues() {
    if (!isset($this->params['site_token']) || !$GLOBALS['HAXCMS']->validateRequestToken($this->params['site_token'], $this->getSiteTokenUserName() . ':' . $this->params['site']['name'])) {
      return array('__failed' => array('status' => 403, 'message' => 'invalid site token'));
    }
    $site = $GLOBALS['HAXCMS']->loadSite($this->params['site']['name']);
    $page = $site->loadNode($this->params['node']['id']);
    if (!$page) {
      return array('__failed' => array('status' => 404, 'message' => 'Node not found'));
    }
    try {
      $plan = ItemSave::plan($site->manifest->items, $page, $this->params['item'], function ($slug) {
        return HAXCMSSite::reserveSlugRoutes($GLOBALS['HAXCMS']->generateSlugName($slug));
      });
    }
    catch (ItemSaveException $e) {
      return $e->failure();
    }
    if (!$this->platformAllows($site, 'outlineDesigner')) {
      return array('__failed' => array('status' => 403, 'message' => 'Outline operations are disabled for this site'));
    }
    if (count($plan) === 0) {
      return array('status' => 200, 'data' => $page);
    }
    foreach ($plan as $step) {
      if (in_array($step['operation'], self::pageDetailOperations(), true) && !$this->platformAllows($site, 'pageBreak')) {
        return array('__failed' => array('status' => 403, 'message' => 'Page details editing is disabled for this site'));
      }
    }
    $previous = json_decode(json_encode($page), true);
    foreach ($plan as $step) {
      $failed = $this->mutatePage($site, $page, $step, $step['operation']);
      if ($failed) {
        return $failed;
      }
    }
    // one change is named in Page history as that change
    $operation = count($plan) === 1 ? $plan[0]['operation'] : null;
    include_once __DIR__ . '/../plugins/HAXCMSPluginSystem.php';
    $record = json_decode(json_encode($page), true);
    $opts = array('user' => HAXCMSPluginSystem::userRecord($this->getSiteTokenUserName()));
    if ($operation !== null) {
      $record['operation'] = $operation;
      $opts['operation'] = $operation;
    }
    $pluginSave = HAXCMSPluginSystem::pageSave($site, $record, $previous, $opts);
    if (!empty($pluginSave['veto'])) {
      return HAXCMSPluginSystem::vetoFailure($pluginSave['veto']);
    }
    self::writePage($site, $page, self::nodeOperationMessage($operation, $page));
    $saved = $site->loadNode($page->id);
    HAXCMSPluginSystem::saved($site, $pluginSave['state'], $saved ?: null);
    return array('status' => 200, 'data' => $saved);
  }

  /**
   * The answer to a move that would nest a page deeper than the outline
   * allows; nothing is written.
   */
  private static function tooDeepFailure() {
    return array(
      '__failed' => array(
        'status' => 400,
        // the number is OutlineUpkeep::MAX_MENU_DEPTH
        'message' => 'Pages can be nested at most 10 levels deep',
        'reason' => 'tooDeep',
      )
    );
  }
}
