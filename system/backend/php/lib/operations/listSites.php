<?php
include_once dirname(__FILE__) . '/../PageCheckStatus.php';
trait OperationsRouteListSites {
  /**
   * One site's record as listSites answers it (site.json with location,
   * slug, page count and page-check status, without items), or null when the
   * folder holds no readable site. Shared with the read-only `site` entity
   * adapter (haxtheweb/issues#3055).
   */
  public function siteEntityRecord($item) {
    $sitesRoot = HAXCMS_ROOT . '/' . $GLOBALS['HAXCMS']->sitesDirectory;
    if ($item === '.' || $item === '..' || !is_dir($sitesRoot . '/' . $item) || !file_exists($sitesRoot . '/' . $item . '/site.json')) {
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
      if ($pageCheck !== null) {
        if (!isset($site->metadata->site) || !is_object($site->metadata->site)) {
          $site->metadata->site = new stdClass();
        }
        $site->metadata->site->status = (object) array('pageCheck' => (object) $pageCheck);
      }
    }
    // we don't need all items stored here
    unset($site->items);
    return $site;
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
