<?php
include_once dirname(__FILE__) . '/OutlineUpkeep.php';
include_once dirname(__FILE__) . '/HAXCMSCoreLog.php';
/**
 * A site's trash: pages deleted from a site, kept outside the served tree so
 * they can be restored (haxtheweb/issues#3466). Mirrors lib/siteTrash.js in
 * haxcms-nodejs; both backends keep the same layout and answers.
 *
 * Invariants:
 *  - Trash lives at <_config>/trash/<site id>/, never inside a site folder,
 *    so no web server, static build, export or publish can reach it.
 *  - The trash path is always built here from a loaded site's id, never from
 *    a path a client sends; an entry id is a plain token checked against
 *    TRASH_ENTRY_PATTERN before it touches the filesystem.
 *  - An entry is <page id>-<time>-<random>/ holding the page's folder as
 *    page/ and entry.json: the site.json item as it was, when, by whom and how.
 *  - A page folder is moved, not copied then forgotten: a single rename() on
 *    one filesystem, or copy, verify, then delete across filesystems, so a
 *    failure part way leaves the page where it was.
 *  - Restoring is a forward change (a new git commit), never a revert; the
 *    entry is removed only once the page is back in site.json.
 *  - Entries older than RETENTION_DAYS are purged when the trash is read or
 *    written.
 */
class SiteTrash {
  const RETENTION_DAYS = 30;
  const TRASH_ENTRY_PATTERN = '/^[A-Za-z0-9_-]{1,200}$/';

  /**
   * The trash folder for $site, or null when there is no _config folder or
   * the site has no usable id. Created on demand when $create is true.
   */
  public static function siteTrashDirectory($site, $create = false) {
    $config = isset($GLOBALS['HAXCMS']->configDirectory) ? $GLOBALS['HAXCMS']->configDirectory : null;
    if (!is_string($config) || $config === '' || !is_dir($config)) {
      return null;
    }
    $siteId = isset($site->manifest->id) ? (string) $site->manifest->id : '';
    if (!preg_match(self::TRASH_ENTRY_PATTERN, $siteId)) {
      return null;
    }
    $dir = rtrim($config, '/') . '/trash/' . $siteId;
    if ($create && !is_dir($dir)) {
      @mkdir($dir, 0775, true);
    }
    return is_dir($dir) ? $dir : ($create ? null : $dir);
  }

  /**
   * The folder holding $page's files, when it is a folder of its own strictly
   * inside this site's pages/ directory that no other page listed in $items
   * shares; null otherwise (then there is nothing to move).
   */
  public static function pageFolder($site, $page, $items) {
    if (!isset($page->location) || !is_string($page->location) || $page->location === '') {
      return null;
    }
    $siteDirectory = $site->directory . '/' . $site->manifest->metadata->site->name;
    $pagesDirectory = realpath($siteDirectory . '/pages');
    $folder = dirname($siteDirectory . '/' . $page->location);
    $resolved = realpath($folder);
    if ($pagesDirectory === false || $resolved === false || is_link($folder)
      || strpos(str_replace('\\', '/', $resolved), str_replace('\\', '/', $pagesDirectory) . '/') !== 0) {
      return null;
    }
    foreach ($items as $other) {
      if (is_object($other) && isset($other->id) && (string) $other->id !== (string) $page->id
        && isset($other->location) && is_string($other->location)
        && realpath(dirname($siteDirectory . '/' . $other->location)) === $resolved) {
        return null;
      }
    }
    return $resolved;
  }

  /**
   * Move $page's folder into the trash with a record of the page as it is
   * now. $via is 'deleteNode' or 'saveOutline'. $items is the outline the
   * page is still part of. Returns the entry id, or null when the page has
   * no folder of its own to keep (the delete still goes ahead). Throws when a
   * folder exists but cannot be moved, so the caller leaves the page alone.
   */
  public static function trashPage($site, $page, $via, $items) {
    $folder = self::pageFolder($site, $page, $items);
    if ($folder === null) {
      return null;
    }
    $trash = self::siteTrashDirectory($site, true);
    if ($trash === null) {
      throw new RuntimeException('Trash is not available for this site');
    }
    self::purgeExpired($site);
    $pageId = preg_replace('/[^A-Za-z0-9_-]/', '', (string) $page->id);
    $entryId = substr($pageId, 0, 100) . '-' . time() . '-' . bin2hex(random_bytes(4));
    $entryDirectory = $trash . '/' . $entryId;
    if (!@mkdir($entryDirectory, 0775, true)) {
      throw new RuntimeException('Could not create a trash entry');
    }
    $record = array(
      'id' => $entryId,
      'item' => json_decode(json_encode($page)),
      'deletedAt' => time(),
      'deletedBy' => (string) $GLOBALS['HAXCMS']->getActiveUserName(),
      'via' => $via === 'saveOutline' ? 'saveOutline' : 'deleteNode',
    );
    if (@file_put_contents($entryDirectory . '/entry.json', json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
      HAXCMSCoreLog::writeFailed('deleting the page, writing', $entryDirectory . '/entry.json');
      self::removeTree($entryDirectory);
      throw new RuntimeException('Could not move the page into the trash');
    }
    if (!self::moveFolder($folder, $entryDirectory . '/page')) {
      HAXCMSCoreLog::writeFailed('deleting the page, moving', $folder, 'the folder could not be moved into the trash');
      self::removeTree($entryDirectory);
      throw new RuntimeException('Could not move the page into the trash');
    }
    // spec/06 traces: the trash entry is written and the page leaves the site folder
    if (class_exists('HAXCMSPluginTrace', false)) {
      HAXCMSPluginTrace::file('write', $entryDirectory . '/entry.json');
      if (isset($page->location) && is_string($page->location) && $page->location !== '') {
        HAXCMSPluginTrace::file('delete', $site->directory . '/' . $site->manifest->metadata->site->name . '/' . $page->location);
      }
    }
    return $entryId;
  }

  /**
   * Put a trashed page folder back where it came from, used when the delete
   * that trashed it did not go through. The entry is removed.
   */
  public static function undoTrashPage($site, $entryId, $folder) {
    $entry = self::entryDirectory($site, $entryId);
    if ($entry === null) {
      return false;
    }
    if (is_dir($entry . '/page') && !file_exists($folder) && !self::moveFolder($entry . '/page', $folder)) {
      return false;
    }
    self::removeTree($entry);
    return true;
  }

  /**
   * The entries in $site's trash, newest first: id, the page's id, title,
   * slug and parent, when and by whom it was deleted, and how.
   */
  public static function listEntries($site) {
    self::purgeExpired($site);
    $trash = self::siteTrashDirectory($site, false);
    $entries = array();
    if ($trash === null || !is_dir($trash)) {
      return $entries;
    }
    foreach (scandir($trash) as $name) {
      if (!preg_match(self::TRASH_ENTRY_PATTERN, $name)) {
        continue;
      }
      $record = self::readEntry($trash . '/' . $name);
      if ($record === null) {
        continue;
      }
      $item = isset($record->item) && is_object($record->item) ? $record->item : new stdClass();
      $entries[] = array(
        'id' => $name,
        'itemId' => isset($item->id) ? (string) $item->id : '',
        'title' => isset($item->title) ? (string) $item->title : '',
        'slug' => isset($item->slug) ? (string) $item->slug : '',
        'parent' => isset($item->parent) && $item->parent !== '' ? (string) $item->parent : null,
        'deletedAt' => isset($record->deletedAt) ? (int) $record->deletedAt : 0,
        'deletedBy' => isset($record->deletedBy) ? (string) $record->deletedBy : '',
        'via' => isset($record->via) ? (string) $record->via : 'deleteNode',
      );
    }
    usort($entries, function ($a, $b) {
      if ($a['deletedAt'] === $b['deletedAt']) {
        return strcmp($a['id'], $b['id']);
      }
      return $b['deletedAt'] - $a['deletedAt'];
    });
    return $entries;
  }

  /**
   * Restore one entry: its folder goes back into pages/ and its item back
   * into site.json in its previous place: under its old parent at the order
   * it had, with the page now there and those after it moved down one. When
   * that parent is gone (or too deep) it goes to the top level, after its
   * siblings; so does a page whose old order is past the end. It gets a slug
   * no other page uses.
   * Returns the restored page, or an array('status', 'message') failure.
   */
  public static function restore($site, $entryId) {
    $entry = self::entryDirectory($site, $entryId);
    if ($entry === null) {
      return array('status' => 404, 'message' => 'Trash entry not found');
    }
    $record = self::readEntry($entry);
    if ($record === null || !isset($record->item) || !is_object($record->item) || !isset($record->item->id)) {
      return array('status' => 404, 'message' => 'Trash entry not found');
    }
    $page = $record->item;
    if ($site->loadNode($page->id)) {
      return array('status' => 409, 'message' => 'A page with this id is already in the site');
    }
    $items = $site->manifest->items;
    $parent = isset($page->parent) && $page->parent !== '' && $site->loadNode($page->parent) ? $page->parent : null;
    if ($parent !== null && OutlineUpkeep::levelUnder($items, $parent) > OutlineUpkeep::MAX_MENU_DEPTH) {
      $parent = null;
    }
    $oldParent = OutlineUpkeep::parentOf($page);
    $was = isset($page->order) && is_numeric($page->order) ? (int) $page->order : null;
    $page->parent = $parent;
    $end = OutlineUpkeep::lastSiblingOrder($items, $parent) + 1;
    $backInPlace = ($oldParent === null ? null : (string) $oldParent) === ($parent === null ? null : (string) $parent)
      && $was !== null && $was >= 0 && $was < $end;
    $page->order = $backInPlace ? $was : $end;
    // sibling orders as they are, to put back if the outline cannot be saved
    $ordersBefore = array();
    foreach ($items as $item) {
      if (is_object($item)) {
        $ordersBefore[] = array($item, isset($item->order) ? $item->order : null);
      }
    }
    if ($backInPlace) {
      OutlineUpkeep::makeRoomFor($items, $page);
    }
    $siteDirectory = $site->directory . '/' . $site->manifest->metadata->site->name;
    $location = isset($page->location) && is_string($page->location) ? $page->location : '';
    $target = dirname($siteDirectory . '/' . $location);
    if ($location === '' || strpos($location, '..') !== false || strpos($location, 'pages/') !== 0 || file_exists($target)) {
      $location = 'pages/' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $page->id) . '-restored-' . bin2hex(random_bytes(3)) . '/index.html';
      $target = dirname($siteDirectory . '/' . $location);
    }
    $page->location = $location;
    $slug = isset($page->slug) && is_string($page->slug) && $page->slug !== '' ? $page->slug : $GLOBALS['HAXCMS']->cleanTitle($page->title);
    $page->slug = $site->getUniqueSlugName($slug, $page, false);
    if (is_dir($entry . '/page') && !self::moveFolder($entry . '/page', $target)) {
      return array('status' => 500, 'message' => 'Could not move the page out of the trash');
    }
    $site->manifest->items[] = $page;
    OutlineUpkeep::syncIndentToDepth($site->manifest->items);
    try {
      $site->manifest->save(false);
    } catch (Throwable $e) {
      array_pop($site->manifest->items);
      foreach ($ordersBefore as $before) {
        $before[0]->order = $before[1];
      }
      self::moveFolder($target, $entry . '/page');
      return array('status' => 500, 'message' => 'Could not save the site outline');
    }
    self::removeTree($entry);
    $site->updateAlternateFormats();
    $site->gitCommit('Page restored from trash: ' . $page->title . ' (' . $page->id . ')');
    return $page;
  }

  /**
   * Delete one entry for good. Returns false when there is no such entry.
   */
  public static function purge($site, $entryId) {
    $entry = self::entryDirectory($site, $entryId);
    if ($entry === null) {
      return false;
    }
    self::removeTree($entry);
    return !file_exists($entry);
  }

  /**
   * Delete every entry in $site's trash for good; returns how many.
   */
  public static function emptyTrash($site) {
    $count = 0;
    foreach (self::listEntries($site) as $entry) {
      if (self::purge($site, $entry['id'])) {
        $count++;
      }
    }
    return $count;
  }

  /**
   * Remove entries older than RETENTION_DAYS.
   */
  public static function purgeExpired($site) {
    $trash = self::siteTrashDirectory($site, false);
    if ($trash === null || !is_dir($trash)) {
      return;
    }
    $cutoff = time() - (self::RETENTION_DAYS * 86400);
    foreach (scandir($trash) as $name) {
      if (!preg_match(self::TRASH_ENTRY_PATTERN, $name)) {
        continue;
      }
      $record = self::readEntry($trash . '/' . $name);
      if ($record !== null && isset($record->deletedAt) && (int) $record->deletedAt < $cutoff) {
        self::removeTree($trash . '/' . $name);
      }
    }
  }

  private static function entryDirectory($site, $entryId) {
    if (!is_string($entryId) || !preg_match(self::TRASH_ENTRY_PATTERN, $entryId)) {
      return null;
    }
    $trash = self::siteTrashDirectory($site, false);
    if ($trash === null) {
      return null;
    }
    $entry = $trash . '/' . $entryId;
    return is_dir($entry) && !is_link($entry) ? $entry : null;
  }

  private static function readEntry($entry) {
    $file = $entry . '/entry.json';
    if (!is_file($file)) {
      return null;
    }
    $record = json_decode((string) @file_get_contents($file));
    return is_object($record) ? $record : null;
  }

  /**
   * Move a folder: rename() where it can (one step on one filesystem), else
   * copy, check every file arrived, then delete the source.
   */
  public static function moveFolder($from, $to) {
    if (!is_dir($from) || file_exists($to)) {
      return false;
    }
    $parent = dirname($to);
    if (!is_dir($parent)) {
      @mkdir($parent, 0775, true);
    }
    if (@rename($from, $to)) {
      return true;
    }
    if (!self::copyTree($from, $to) || !self::sameTree($from, $to)) {
      self::removeTree($to);
      return false;
    }
    self::removeTree($from);
    return !file_exists($from);
  }

  private static function copyTree($from, $to) {
    if (!@mkdir($to, 0775, true) && !is_dir($to)) {
      return false;
    }
    foreach (scandir($from) as $name) {
      if ($name === '.' || $name === '..') {
        continue;
      }
      $source = $from . '/' . $name;
      if (is_link($source)) {
        continue;
      }
      if (is_dir($source)) {
        if (!self::copyTree($source, $to . '/' . $name)) {
          return false;
        }
      }
      else if (!@copy($source, $to . '/' . $name)) {
        return false;
      }
    }
    return true;
  }

  private static function sameTree($a, $b) {
    foreach (scandir($a) as $name) {
      if ($name === '.' || $name === '..' || is_link($a . '/' . $name)) {
        continue;
      }
      if (is_dir($a . '/' . $name)) {
        if (!is_dir($b . '/' . $name) || !self::sameTree($a . '/' . $name, $b . '/' . $name)) {
          return false;
        }
      }
      else if (!is_file($b . '/' . $name) || filesize($a . '/' . $name) !== filesize($b . '/' . $name)) {
        return false;
      }
    }
    return true;
  }

  private static function removeTree($dir) {
    if (is_link($dir) || is_file($dir)) {
      @unlink($dir);
      return;
    }
    if (!is_dir($dir)) {
      return;
    }
    foreach (scandir($dir) as $name) {
      if ($name === '.' || $name === '..') {
        continue;
      }
      self::removeTree($dir . '/' . $name);
    }
    @rmdir($dir);
  }
}
