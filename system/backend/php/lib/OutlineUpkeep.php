<?php
/**
 * Outline upkeep shared by the single-page operations (create, move, indent,
 * outdent, set parent, delete). saveOutline writes the whole outline as the
 * outline designer sent it; it uses adoptChildren, for the pages a deleted
 * page leaves behind, and compactSiblingOrders once at the end.
 *
 * The rules kept here, the same in haxcms-nodejs (src/lib/outlineUpkeep.js):
 *  - after a single-page operation the pages under each parent are numbered
 *    0..n-1 with no gaps and no repeats, in the sequence a reader sees them.
 *    The front end numbers siblings by position when it loads the outline,
 *    so an order it sends ("after this page") means the same spot here.
 *  - `indent` is the page's depth: 0 at the top level, parent's indent + 1 below
 *  - a locked page is changed by nothing but unlocking it
 *  - a deleted page's children move up one level, into its place
 */
class OutlineUpkeep {
  /**
   * The deepest a page may sit: a page at the top level is level 1, so its
   * children are level 2 and so on (haxtheweb/issues#3466). Same cap in
   * haxcms-nodejs (outlineUpkeep.js) and outline-designer.
   */
  const MAX_MENU_DEPTH = 10;

  /**
   * The level a page with this parent id sits at: 1 at the top level, the
   * parent's level + 1 below it. A chain that loops or reaches a parent not
   * in $items stops there, so this always ends.
   */
  public static function levelUnder($items, $parentId) {
    $byId = array();
    foreach ($items as $item) {
      if (is_object($item) && isset($item->id)) {
        $byId[(string) $item->id] = $item;
      }
    }
    $level = 1;
    $seen = array();
    while ($parentId !== null && $parentId !== '' && isset($byId[(string) $parentId]) && !isset($seen[(string) $parentId])) {
      $seen[(string) $parentId] = true;
      $level++;
      $parentId = self::parentOf($byId[(string) $parentId]);
    }
    return $level;
  }

  /**
   * True when putting $page under $newParentId would leave a page of its
   * branch deeper than MAX_MENU_DEPTH and deeper than that branch sits now,
   * so a branch already past the cap (made before it) can still move up or
   * sideways. $items is the outline before the move.
   */
  public static function moveTooDeep($items, $page, $newParentId) {
    $height = self::branchHeight($items, $page);
    $after = self::levelUnder($items, $newParentId) + $height - 1;
    $now = self::levelUnder($items, self::parentOf($page)) + $height - 1;
    return $after > self::MAX_MENU_DEPTH && $after > $now;
  }

  /**
   * How many levels $page's branch spans: 1 for a page with no children.
   */
  public static function branchHeight($items, $page) {
    $children = array();
    foreach ($items as $item) {
      $parentId = self::parentOf($item);
      if ($parentId !== null) {
        $children[(string) $parentId][] = $item;
      }
    }
    $height = 0;
    $level = array($page);
    $seen = array((string) $page->id => true);
    while (count($level) > 0) {
      $height++;
      $next = array();
      foreach ($level as $node) {
        $key = (string) $node->id;
        if (isset($children[$key])) {
          foreach ($children[$key] as $child) {
            if (!isset($seen[(string) $child->id])) {
              $seen[(string) $child->id] = true;
              $next[] = $child;
            }
          }
        }
      }
      $level = $next;
    }
    return $height;
  }

  /**
   * True when a bulk create would put one of its new pages deeper than
   * MAX_MENU_DEPTH. Pages earlier in the list count as parents of later ones;
   * entries marked delete are skipped (createNode does not add them). Same as
   * haxcms-nodejs outlineUpkeep.bulkTooDeep.
   */
  public static function bulkTooDeep($items, $entries) {
    $sim = is_array($items) ? array_values($items) : array();
    $n = 0;
    foreach ((is_array($entries) ? $entries : array()) as $entry) {
      if (!is_array($entry) || (isset($entry['delete']) && $entry['delete'] == TRUE)) {
        continue;
      }
      $parent = (isset($entry['parent']) && is_string($entry['parent']) && $entry['parent'] !== '') ? $entry['parent'] : null;
      if ($parent !== null && self::levelUnder($sim, $parent) > self::MAX_MENU_DEPTH) {
        return true;
      }
      $id = (isset($entry['id']) && (is_string($entry['id']) || is_int($entry['id'])) && (string) $entry['id'] !== '')
        ? (string) $entry['id']
        : "\0new-" . $n++;
      $sim[] = (object) array('id' => $id, 'parent' => $parent);
    }
    return false;
  }

  public static function parentOf($item) {
    if (!is_object($item) || !isset($item->parent) || $item->parent === '') {
      return null;
    }
    return $item->parent;
  }

  public static function orderOf($item) {
    if (!is_object($item) || !isset($item->order) || !is_numeric($item->order)) {
      return 0;
    }
    return (int) $item->order;
  }

  /**
   * The pages under one parent, in the sequence a reader sees them: by order,
   * and where two share an order, by their position in the items array.
   */
  public static function sortedSiblings($items, $parentId = null) {
    $siblings = array();
    $index = 0;
    foreach ($items as $item) {
      if (is_object($item) && self::parentOf($item) === $parentId) {
        $siblings[] = array('item' => $item, 'index' => $index);
      }
      $index++;
    }
    usort($siblings, function ($a, $b) {
      $byOrder = OutlineUpkeep::orderOf($a['item']) - OutlineUpkeep::orderOf($b['item']);
      return $byOrder !== 0 ? $byOrder : ($a['index'] - $b['index']);
    });
    $sorted = array();
    foreach ($siblings as $entry) {
      $sorted[] = $entry['item'];
    }
    return $sorted;
  }

  /**
   * When pages under one parent share an order value (or hold one that is not
   * a whole number), renumber that group 0..n-1 in the sequence they are
   * already shown in. A group whose orders are distinct is left as it is.
   * @return bool whether anything was renumbered
   */
  public static function healSiblingOrder($items, $parentId = null) {
    $siblings = self::sortedSiblings($items, $parentId);
    $seen = array();
    $broken = false;
    foreach ($siblings as $sibling) {
      $raw = isset($sibling->order) ? $sibling->order : null;
      if (!(is_int($raw) || (is_string($raw) && preg_match('/^-?\d+$/', $raw))) || isset($seen[(int) $raw])) {
        $broken = true;
        break;
      }
      $seen[(int) $raw] = true;
    }
    if (!$broken) {
      return false;
    }
    foreach ($siblings as $position => $sibling) {
      $sibling->order = $position;
    }
    return true;
  }

  /**
   * Number the pages under every parent 0..n-1 in the sequence they are shown
   * in (by order, then position in the items array), so orders have no gaps
   * and no repeats. $except is left out and keeps its order: a page that is
   * about to be placed by an order the client counted without it.
   * @return bool whether any order changed
   */
  public static function compactSiblingOrders($items, $except = null) {
    $parents = array();
    foreach ($items as $item) {
      if (is_object($item) && $item !== $except && !in_array(self::parentOf($item), $parents, true)) {
        $parents[] = self::parentOf($item);
      }
    }
    $changed = false;
    foreach ($parents as $parentId) {
      $position = 0;
      foreach (self::sortedSiblings($items, $parentId) as $sibling) {
        if ($sibling === $except) {
          continue;
        }
        if (!isset($sibling->order) || $sibling->order !== $position) {
          $sibling->order = $position;
          $changed = true;
        }
        $position++;
      }
    }
    return $changed;
  }

  /**
   * A page was just placed at $page->order under its parent. When a sibling
   * already holds that order, move it and every sibling after it down one so
   * the page takes the spot it asked for.
   */
  public static function makeRoomFor($items, $page) {
    if (!is_object($page)) {
      return;
    }
    $parentId = self::parentOf($page);
    $wanted = self::orderOf($page);
    $taken = false;
    foreach ($items as $item) {
      if (is_object($item) && $item !== $page && self::parentOf($item) === $parentId && self::orderOf($item) === $wanted) {
        $taken = true;
        break;
      }
    }
    if (!$taken) {
      return;
    }
    foreach ($items as $item) {
      if (is_object($item) && $item !== $page && self::parentOf($item) === $parentId && self::orderOf($item) >= $wanted) {
        $item->order = self::orderOf($item) + 1;
      }
    }
  }

  /** Highest order among the pages under a parent, -1 when it has none. */
  public static function lastSiblingOrder($items, $parentId = null, $except = null) {
    $max = -1;
    foreach ($items as $item) {
      if (is_object($item) && $item !== $except && self::parentOf($item) === $parentId && self::orderOf($item) > $max) {
        $max = self::orderOf($item);
      }
    }
    return $max;
  }

  /**
   * Set every page's indent to its depth. A parent that is not in the outline
   * counts as one level; a parent chain that loops counts as the top level,
   * so this always ends.
   */
  public static function syncIndentToDepth($items) {
    $byId = array();
    foreach ($items as $item) {
      if (is_object($item) && isset($item->id)) {
        $byId[(string) $item->id] = $item;
      }
    }
    foreach ($items as $item) {
      if (!is_object($item)) {
        continue;
      }
      $depth = 0;
      $cursor = $item;
      $visited = array();
      while ($cursor) {
        $parentId = self::parentOf($cursor);
        if ($parentId === null) {
          break;
        }
        $key = (string) $parentId;
        if (isset($visited[$key])) {
          $depth = 0;
          break;
        }
        if (!isset($byId[$key])) {
          // a parent that is not in the outline still counts as one level
          $depth++;
          break;
        }
        $visited[$key] = true;
        $depth++;
        $cursor = $byId[$key];
      }
      $item->indent = $depth;
    }
  }

  /**
   * A page was deleted: its children (the pages in $items whose parent is its
   * id) move up one level into the deleted page's place. They go under its
   * parent, starting at its order and keeping their own order among
   * themselves; the siblings after that slot move down to make room.
   * $deleted is (object) array('id', 'parent', 'order') as the page was
   * before it was removed. Returns the pages that moved, so the caller can
   * re-slug them and their branches and set indents.
   */
  public static function adoptChildren($items, $deleted) {
    if (!is_object($deleted) || !isset($deleted->id)) {
      return array();
    }
    $id = (string) $deleted->id;
    $children = array();
    foreach ($items as $item) {
      if (is_object($item) && self::parentOf($item) !== null && (string) self::parentOf($item) === $id) {
        $children[] = $item;
      }
    }
    if (count($children) === 0) {
      return array();
    }
    // stable by order, so equal orders keep the sequence they are listed in
    $indexed = array();
    foreach ($children as $i => $child) {
      $indexed[] = array('item' => $child, 'index' => $i);
    }
    usort($indexed, function ($a, $b) {
      $byOrder = OutlineUpkeep::orderOf($a['item']) - OutlineUpkeep::orderOf($b['item']);
      return $byOrder !== 0 ? $byOrder : ($a['index'] - $b['index']);
    });
    $children = array();
    foreach ($indexed as $entry) {
      $children[] = $entry['item'];
    }
    $newParent = self::parentOf($deleted);
    $slot = self::orderOf($deleted);
    foreach ($items as $item) {
      if (
        is_object($item) &&
        !in_array($item, $children, true) &&
        self::parentOf($item) === $newParent &&
        self::orderOf($item) > $slot
      ) {
        $item->order = self::orderOf($item) + count($children) - 1;
      }
    }
    foreach ($children as $i => $child) {
      $child->parent = $newParent;
      $child->order = $slot + $i;
    }
    return $children;
  }

  /**
   * The page a site's home address (/) shows, by the rule the front end's
   * router uses: the site's homePageId when that page exists and is
   * published, otherwise the first page a reader sees in the outline (the
   * top-level page with the lowest order). site.json lists pages in any order
   * (an import writes children before parents), so its first entry is not
   * the home page. With no top-level page at all, the first entry, as before.
   * Mirrors haxcms-nodejs outlineUpkeep.homePageItem.
   */
  public static function homePageItem($manifest) {
    if (!is_object($manifest) || !isset($manifest->items) || !is_array($manifest->items) || count($manifest->items) === 0) {
      return null;
    }
    $items = $manifest->items;
    $homePageId = '';
    if (isset($manifest->metadata) && is_object($manifest->metadata) && isset($manifest->metadata->site) && is_object($manifest->metadata->site) && isset($manifest->metadata->site->homePageId)) {
      $homePageId = (string) $manifest->metadata->site->homePageId;
    }
    if ($homePageId !== '') {
      foreach ($items as $item) {
        if (is_object($item) && isset($item->id) && (string) $item->id === $homePageId) {
          $unpublished = isset($item->metadata) && is_object($item->metadata) && isset($item->metadata->published) && $item->metadata->published === false;
          if (!$unpublished) {
            return $item;
          }
          break;
        }
      }
    }
    foreach (self::sortedSiblings($items, null) as $item) {
      if (isset($item->id)) {
        return $item;
      }
    }
    return $items[0];
  }

  public static function isLocked($page) {
    return is_object($page)
      && isset($page->metadata)
      && is_object($page->metadata)
      && isset($page->metadata->locked)
      && ($page->metadata->locked === true || $page->metadata->locked === 'true');
  }

  /**
   * Re-slug a page from its title under its current parent, then every page
   * in the branch under it. A page with overridePathauto keeps its slug, and
   * so does its own branch. Nothing happens when the site has pathauto off.
   */
  public static function reslugPageAndBranch($site, $page, $items) {
    $overridePathauto = isset($page->metadata->overridePathauto) && $page->metadata->overridePathauto === true;
    if (!$site->isPathautoEnabled() || $overridePathauto) {
      return;
    }
    $cleanTitle = $GLOBALS['HAXCMS']->cleanTitle($page->title);
    $page->slug = $site->getUniqueSlugName($cleanTitle, $page, true);
    $site->manifest->items = $items;
    $changedIds = array($page->id);
    $keepGoing = true;
    while ($keepGoing) {
      $keepGoing = false;
      foreach ($items as $item) {
        if (in_array($item->parent, $changedIds) && !in_array($item->id, $changedIds)) {
          $childOverride = isset($item->metadata->overridePathauto) && $item->metadata->overridePathauto === true;
          if (!$childOverride) {
            $childCleanTitle = $GLOBALS['HAXCMS']->cleanTitle($item->title);
            $item->slug = $site->getUniqueSlugName($childCleanTitle, $item, true);
            $changedIds[] = $item->id;
            $keepGoing = true;
          }
        }
      }
    }
  }

  /**
   * What a page says about itself, for telling whether a save changed it:
   * everything site.json holds for the page except the dates and the file list
   * a save rebuilds on its own. An absent value and an empty one (false, "",
   * null, an empty list or object) read the same, so a save that only writes a
   * default out in full is not a change. Its order and its depth (which follows
   * from its parent) are left out: a page added above it moves it down without
   * changing it. A page that itself changed place is found by movedAmongSiblings.
   * Same in haxcms-nodejs
   * outlineUpkeep.pageState.
   * @return string
   */
  public static function pageState($page) {
    $metadata = isset($page->metadata) ? (array) $page->metadata : array();
    unset($metadata['updated'], $metadata['created'], $metadata['files']);
    return (string) json_encode(self::tidyState(array(
      'title' => $page->title ?? null,
      'slug' => $page->slug ?? null,
      'description' => $page->description ?? null,
      'parent' => $page->parent ?? null,
      'location' => $page->location ?? null,
      'metadata' => $metadata,
    )), JSON_INVALID_UTF8_SUBSTITUTE);
  }

  private static function tidyState($value) {
    if ($value === null || $value === false || $value === '') {
      return null;
    }
    if (is_object($value)) {
      $value = get_object_vars($value);
    }
    if (is_array($value)) {
      if (count($value) === 0) {
        return null;
      }
      if (array_is_list($value)) {
        return array_map(array(self::class, 'tidyState'), $value);
      }
      ksort($value, SORT_STRING);
      $out = array();
      foreach ($value as $key => $entry) {
        $kept = self::tidyState($entry);
        if ($kept !== null) {
          $out[$key] = $kept;
        }
      }
      return count($out) > 0 ? $out : null;
    }
    return $value === true ? 'true' : (string) $value;
  }

  // the pages in the sequence a reader sees them: by order, then by position in
  // the items array (usort is stable)
  private static function inReadingOrder($items) {
    $sorted = array_values((array) $items);
    usort($sorted, function ($a, $b) {
      return OutlineUpkeep::orderOf($a) - OutlineUpkeep::orderOf($b);
    });
    return $sorted;
  }

  // for each entry, the length of the longest rising run (gaps allowed) that
  // ends with it
  private static function risingLengths($values) {
    $tails = array();
    $lengths = array();
    foreach ($values as $value) {
      $low = 0;
      $high = count($tails);
      while ($low < $high) {
        $middle = ($low + $high) >> 1;
        if ($tails[$middle] < $value) {
          $low = $middle + 1;
        } else {
          $high = $middle;
        }
      }
      $tails[$low] = $value;
      $lengths[] = $low + 1;
    }
    return $lengths;
  }

  /**
   * The pages that changed place among their siblings, not counting the ones
   * that only made room: of the pages that were under the same parent before,
   * those outside the longest run still in its old sequence. When that run can
   * be chosen in more than one way (two neighbors traded places), nothing says
   * which one was moved, so each page in doubt counts as moved. Same in
   * haxcms-nodejs outlineUpkeep.movedAmongSiblings.
   * @param array $items outline items after the save
   * @param array $known rememberPages() from before it
   * @return array page id => true
   */
  public static function movedAmongSiblings($items, $known) {
    $groups = array();
    foreach (self::inReadingOrder($items) as $item) {
      $id = (string) $item->id;
      $parent = self::parentOf($item);
      if (isset($known[$id]) && $known[$id]['parent'] === $parent) {
        $groups[(string) $parent][] = array('id' => $id, 'place' => $known[$id]['place']);
      }
    }
    $moved = array();
    foreach ($groups as $pages) {
      $places = array_column($pages, 'place');
      $upTo = self::risingLengths($places);
      $from = array_reverse(self::risingLengths(array_map(function ($place) {
        return -$place;
      }, array_reverse($places))));
      $longest = max($upTo);
      $choices = array();
      foreach ($pages as $i => $page) {
        if ($upTo[$i] + $from[$i] - 1 === $longest) {
          $choices[$upTo[$i]] = ($choices[$upTo[$i]] ?? 0) + 1;
        }
      }
      foreach ($pages as $i => $page) {
        if ($upTo[$i] + $from[$i] - 1 !== $longest || $choices[$upTo[$i]] !== 1) {
          $moved[$page['id']] = true;
        }
      }
    }
    return $moved;
  }

  /**
   * The pages as they are before a bulk save. "place" is a page's position in
   * reading order.
   * @return array id => array('state' => string (a digest), 'parent' => mixed, 'place' => int, 'updated' => mixed)
   */
  public static function rememberPages($items) {
    $known = array();
    foreach (self::inReadingOrder($items) as $place => $item) {
      $known[(string) $item->id] = array(
        // a digest: the full text for every page is another copy of the outline
        'state' => hash('sha256', self::pageState($item), true),
        'parent' => self::parentOf($item),
        'place' => $place,
        'updated' => $item->metadata->updated ?? null,
      );
    }
    return $known;
  }

  /**
   * A bulk save sends every page, but "updated" says when a page last changed:
   * a page that comes out of the save as it went in, in the same place among its
   * siblings, gets its date back (haxtheweb/issues#3559). Same in haxcms-nodejs
   * outlineUpkeep.keepUnchangedDates.
   * @param array $items outline items after the save
   * @param array $known rememberPages() from before it
   * @param array $rewritten page id => true for pages whose content this save wrote
   */
  public static function keepUnchangedDates($items, $known, $rewritten) {
    $moved = self::movedAmongSiblings($items, $known);
    foreach ($items as $item) {
      $id = (string) $item->id;
      if (
        isset($known[$id]['updated'], $item->metadata) &&
        !isset($rewritten[$id]) &&
        !isset($moved[$id]) &&
        $known[$id]['state'] === hash('sha256', self::pageState($item), true)
      ) {
        $item->metadata->updated = $known[$id]['updated'];
      }
    }
  }
}
