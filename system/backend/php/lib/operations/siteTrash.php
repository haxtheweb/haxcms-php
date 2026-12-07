<?php
include_once dirname(__FILE__) . '/../SiteTrash.php';
/**
 * Site trash operations (haxtheweb/issues#3466): list the pages deleted from
 * a site, restore one, delete one for good, or empty the trash. Every call
 * needs the site token, and the trash is always the one SiteTrash builds from
 * the loaded site, never a path from the request. Mirrors the trash routes
 * in haxcms-nodejs.
 */
trait OperationsRouteSiteTrash {
  private function siteTrashContext() {
    if (!isset($this->params['site_token']) || !isset($this->params['site']['name'])
      || !$GLOBALS['HAXCMS']->validateRequestToken($this->params['site_token'], $this->getSiteTokenUserName() . ':' . $this->params['site']['name'])) {
      return array('__failed' => array('status' => 403, 'message' => 'invalid site token'));
    }
    $site = $GLOBALS['HAXCMS']->loadSite($this->params['site']['name']);
    if (!$site) {
      return array('__failed' => array('status' => 404, 'message' => 'Site not found'));
    }
    if (!$this->platformAllows($site, 'deletePage')) {
      return array('__failed' => array('status' => 403, 'message' => 'Delete is disabled for this site'));
    }
    return $site;
  }

  private function siteTrashEntryId() {
    return isset($this->params['trash']['id']) && is_string($this->params['trash']['id']) ? $this->params['trash']['id'] : '';
  }

  public function listTrash() {
    $site = $this->siteTrashContext();
    if (is_array($site)) {
      return $site;
    }
    return array('status' => 200, 'data' => array('items' => SiteTrash::listEntries($site)));
  }

  public function restoreTrashItem() {
    $site = $this->siteTrashContext();
    if (is_array($site)) {
      return $site;
    }
    $result = SiteTrash::restore($site, $this->siteTrashEntryId());
    if (is_array($result)) {
      return array('__failed' => $result);
    }
    return array('status' => 200, 'data' => $result);
  }

  public function purgeTrashItem() {
    $site = $this->siteTrashContext();
    if (is_array($site)) {
      return $site;
    }
    if (!SiteTrash::purge($site, $this->siteTrashEntryId())) {
      return array('__failed' => array('status' => 404, 'message' => 'Trash entry not found'));
    }
    return array('status' => 200, 'data' => array('id' => $this->siteTrashEntryId()));
  }

  public function emptyTrash() {
    $site = $this->siteTrashContext();
    if (is_array($site)) {
      return $site;
    }
    return array('status' => 200, 'data' => array('purged' => SiteTrash::emptyTrash($site)));
  }
}
