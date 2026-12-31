<?php
include_once dirname(__FILE__) . '/../PageCheckStatus.php';
include_once dirname(__FILE__) . '/../HAXCMSLineage.php';
trait OperationsRouteListSites {
  /**
   * One site's record as listSites answers it (site.json with location,
   * slug, page count and status: page check, the site it was remixed from;
   * without items), or null when the
   * folder holds no readable site. Shared with the read-only `site` entity
   * adapter (haxtheweb/issues#3055).
   */
  public function siteEntityRecord($item) {
    $sitesRoot = HAXCMS_ROOT . '/' . $GLOBALS['HAXCMS']->sitesDirectory;
    // hidden folders are not sites: one can be a site on its way in or out (MoveFolder.php)
    if ($item === '' || $item[0] === '.' || !is_dir($sitesRoot . '/' . $item) || !file_exists($sitesRoot . '/' . $item . '/site.json')) {
      return null;
    }
    $json = file_get_contents($sitesRoot . '/' . $item . '/site.json');
    $site = json_decode($json);
    // F6: don't filter by title (Node listSites.js includes all valid
    // sites). Just verify the json_decode produced a valid site object.
    if (!$site || !is_object($site)) {
      return null;
    }
    $site->location = $GLOBALS['HAXCMS']->basePath . $GLOBALS['HAXCMS']->sitesDirectory . '/' . $item . '/';
    $site->slug = $GLOBALS['HAXCMS']->basePath . $GLOBALS['HAXCMS']->sitesDirectory . '/' . $item . '/';
    if (isset($site->metadata) && is_object($site->metadata)) {
      $site->metadata->pageCount = isset($site->items) && is_array($site->items) ? count($site->items) : 0;
      // what needs attention, for the workbench (haxtheweb/issues#3455)
      $pageCheck = PageCheckStatus::summarize(
        PageCheckStatus::readRecord($GLOBALS['HAXCMS']->configDirectory, isset($site->id) ? $site->id : ''),
        isset($site->items) ? $site->items : array()
      );
      $status = array();
      if ($pageCheck !== null) {
        $status['pageCheck'] = (object) $pageCheck;
      }
      $remix = self::remixedFrom($site, $sitesRoot . '/' . $item);
      if ($remix !== null) {
        $status['remixedFrom'] = (object) $remix;
      }
      if (count($status) > 0) {
        if (!isset($site->metadata->site) || !is_object($site->metadata->site)) {
          $site->metadata->site = new stdClass();
        }
        $site->metadata->site->status = (object) $status;
      }
    }
    // we don't need all items stored here
    unset($site->items);
    return $site;
  }

  /**
   * The site it was remixed from (haxtheweb/issues#2743), for the
   * Workbench's site card: the last lineage entry's title, source, author
   * and license. Only a site with attribution on is read, so other sites
   * cost nothing. Parity: haxcms-nodejs lib/siteRecords.js remixedFrom.
   */
  public static function remixedFrom($manifest, $siteFolder) {
    $record = new stdClass();
    $record->siteDirectory = $siteFolder;
    $record->manifest = $manifest;
    if (!HAXCMSLineage::attributionOn($record)) {
      return null;
    }
    $entries = HAXCMSLineage::entriesOf($record);
    if (count($entries) === 0) {
      return null;
    }
    $last = $entries[count($entries) - 1];
    return array(
      'title' => isset($last['title']) ? (string) $last['title'] : '',
      'source' => isset($last['source']) ? (string) $last['source'] : '',
      'author' => isset($last['author']['name']) ? (string) $last['author']['name'] : '',
      'license' => isset($last['license']['id']) ? (string) $last['license']['id'] : '',
    );
  }

  public function siteEntityRecords() {
    $records = array();
    if ($handle = opendir(HAXCMS_ROOT . '/' . $GLOBALS['HAXCMS']->sitesDirectory)) {
      while (false !== ($item = readdir($handle))) {
        $site = $this->siteEntityRecord($item);
        if ($site !== null) {
          $records[] = $site;
        }
      }
      closedir($handle);
    }
    return $records;
  }

  public function listSites() {
    if (isset($this->params['user_token']) && $GLOBALS['HAXCMS']->validateRequestToken($this->params['user_token'], $GLOBALS['HAXCMS']->getActiveUserName())) {
      // top level fake JOS
      $return = array(
        "id" => "123-123-123-123",
        "title" => "My sites",
        "author" => "me",
        "description" => "All of my micro sites I know and love",
        "license" => "by-sa",
        "metadata" => array(
          "pageCount" => 0
        ),
        "items" => array()
      );
      $return['items'] = $this->siteEntityRecords();
      return array(
        "status" => 200,
        "data" => $return
      );
    }
    else {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'invalid request token',
        )
      );
    }
  }
}
