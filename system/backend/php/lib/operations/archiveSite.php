<?php
include_once __DIR__ . '/../MoveFolder.php';
trait OperationsRouteArchiveSite {
  public function archiveSite() {
    if (isset($this->params['user_token']) && $GLOBALS['HAXCMS']->validateRequestToken($this->params['user_token'], $GLOBALS['HAXCMS']->getActiveUserName())) {
      // Security (SEC-ROUTE): object-level authorization before filesystem access
      if (!isset($this->params['site']['name']) || !$GLOBALS['HAXCMS']->userCanAccessSite($this->params['site']['name'])) {
        return array(
          '__failed' => array(
            'status' => 403,
            'message' => 'Access denied to site',
          )
        );
      }
      $site = $GLOBALS['HAXCMS']->loadSite($this->params['site']['name']);
      // a site that is gone answers the same 500 as haxcms-nodejs, without
      // reading properties off the false the lookup returns
      if ($site && isset($site->manifest->metadata->site->name) && $site->manifest->metadata->site->name) {
        $siteName = $site->manifest->metadata->site->name;
        // DRAFT plugin platform: site.before.archive / site.after.archive (spec/06)
        include_once __DIR__ . '/../plugins/HAXCMSPluginSystem.php';
        $pluginOpts = array('user' => HAXCMSPluginSystem::userRecord($GLOBALS['HAXCMS']->getActiveUserName()));
        $pluginSubject = HAXCMSPluginSystem::siteSummary($site);
        $pre = HAXCMSPluginSystem::event($site, 'site.before.archive', $pluginSubject, $pluginOpts);
        if (!empty($pre['veto'])) {
          return HAXCMSPluginSystem::vetoFailure($pre['veto']);
        }
        $archivedRoot = HAXCMS_ROOT . '/' . $GLOBALS['HAXCMS']->archivedDirectory;
        // ensure archived directory exists
        if (!file_exists($archivedRoot)) {
          mkdir($archivedRoot, 0755, true);
        }
        // Security (SEC-DEPLOY): archived sites are offline; deny HTTP access to
        // the archive directory (self-heals installs that predate this).
        if (!file_exists($archivedRoot . '/.htaccess')) {
          @copy(HAXCMS_ROOT . '/system/boilerplate/systemsetup/.archived-htaccess', $archivedRoot . '/.htaccess');
        }
        $sourcePath = HAXCMS_ROOT . '/' . $GLOBALS['HAXCMS']->sitesDirectory . '/' . $siteName;
        $destinationPath = $archivedRoot . '/' . $siteName;
        // collision handling: find next available path if destination exists
        if (file_exists($destinationPath)) {
          $index = 1;
          $candidatePath = $archivedRoot . '/' . $siteName . '-' . $index;
          while (file_exists($candidatePath)) {
            $index += 1;
            $candidatePath = $archivedRoot . '/' . $siteName . '-' . $index;
          }
          $destinationPath = $candidatePath;
        }
        if (!MoveFolder::move($sourcePath, $destinationPath)) {
          return array(
            '__failed' => array(
              'status' => 500,
              'message' => 'Unable to archive site',
            )
          );
        }
        $archivedName = basename($destinationPath);
        $detail = ($archivedName === $siteName)
          ? 'Site archived'
          : 'Site archived as ' . $archivedName . ' because an archived copy already existed';
        // the site's folder has moved: the system engine hears that it is archived
        HAXCMSPluginSystem::event(null, 'site.after.archive', array_merge($pluginSubject, array('archivedName' => $archivedName)), $pluginOpts);
        return array(
          'status' => 200,
          'data' => array(
            'name' => $siteName,
            'detail' => $detail,
            'archivedName' => $archivedName,
          )
        );
      }
      else {
        return array(
          '__failed' => array(
            'status' => 500,
            'message' => 'Site does not exist',
          )
        );
      }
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
