<?php
include_once dirname(__FILE__) . '/../OutlineUpkeep.php';
include_once dirname(__FILE__) . '/../SiteTrash.php';
trait OperationsRouteDeleteNode {
  public function deleteNode() {
    if (isset($this->params['site_token']) && $GLOBALS['HAXCMS']->validateRequestToken($this->params['site_token'], $this->getSiteTokenUserName() . ':' . $this->params['site']['name'])) {
      $site = $GLOBALS['HAXCMS']->loadSite($this->params['site']['name']);

      // Check platform configuration
      if (!$this->platformAllows($site, 'deletePage')) {
        return array(
          '__failed' => array(
            'status' => 403,
            'message' => 'Delete is disabled for this site',
          )
        );
      }
      // update the page's content, using manifest to find it
      // this ensures that writing is always to what the file system
      // determines to be the correct page
      if ($page = $site->loadNode($this->params['node']['id'])) {
          // a locked page is changed by nothing but unlocking it
          if (OutlineUpkeep::isLocked($page)) {
            return array(
              '__failed' => array(
                'status' => 423,
                'message' => 'Page is locked',
                'reason' => 'locked',
              )
            );
          }
          // DRAFT plugin platform (haxtheweb/issues#3356, mirrors haxcms-nodejs#138): page.before.delete /
          // page.after.delete around the delete
          $pluginRecord = json_decode(json_encode($page), true);
          if (getenv('HAXCMS_PLUGINS') !== 'off') {
            include_once __DIR__ . '/../plugins/HAXCMSPluginSystem.php';
            $pre = HAXCMSPluginSystem::before($site, 'page', $pluginRecord, null, array('delete' => true, 'user' => HAXCMSPluginSystem::userRecord($this->getSiteTokenUserName())));
            if (!empty($pre['veto'])) {
              return HAXCMSPluginSystem::vetoFailure($pre['veto']);
            }
          }
          // the page's folder goes to the site's trash first; if the outline
          // then cannot be saved it comes back, so the page is never half
          // deleted (haxtheweb/issues#3466)
          $pageFolder = SiteTrash::pageFolder($site, $page, $site->manifest->items);
          try {
            $trashId = SiteTrash::trashPage($site, $page, 'deleteNode', $site->manifest->items);
          } catch (Throwable $e) {
            return array(
              '__failed' => array(
                'status' => 500,
                'message' => 'failed to delete',
              )
            );
          }
          try {
            $removed = $site->deleteNode($page);
          } catch (Throwable $e) {
            if ($trashId !== null) {
              SiteTrash::undoTrashPage($site, $trashId, $pageFolder);
            }
            throw $e;
          }
          if ($removed === false) {
            if ($trashId !== null) {
              SiteTrash::undoTrashPage($site, $trashId, $pageFolder);
            }
            return array(
              '__failed' => array(
                'status' => 500,
                'message' => 'failed to delete',
              )
            );
          } else {
            $deletedPage = $page;
            $items = $site->manifest->items;
            // the deleted page's children move up one level, into its place
            $moved = OutlineUpkeep::adoptChildren($items, (object) array(
              'id' => $deletedPage->id,
              'parent' => isset($deletedPage->parent) ? $deletedPage->parent : null,
              'order' => isset($deletedPage->order) ? $deletedPage->order : 0,
            ));
            // any other page whose parent is gone (left by an older save)
            // goes to the end of the top level, as before
            foreach ($items as $item) {
              if (is_object($item) && isset($item->parent) && $item->parent !== '' && !$site->loadNode($item->parent)) {
                $item->parent = null;
                $item->order = (int) $item->order + count($items) - 1;
                $moved[] = $item;
              }
            }
            // the moved pages' addresses (and their branches') drop the
            // deleted parent's slug, and indent follows the new depth. The
            // deleted page leaves no gap among its siblings: every group is
            // numbered 0..n-1 again, in the order a reader sees them.
            foreach ($moved as $movedPage) {
              OutlineUpkeep::reslugPageAndBranch($site, $movedPage, $items);
            }
            $renumbered = OutlineUpkeep::compactSiblingOrders($items);
            if (count($moved) > 0 || $renumbered) {
              OutlineUpkeep::syncIndentToDepth($items);
              $site->manifest->save(false);
              $site->updateAlternateFormats();
            }
            $site->gitCommit(
              'Page deleted: ' . $deletedPage->title . ' (' . $deletedPage->id . ')'
            );
            if (getenv('HAXCMS_PLUGINS') !== 'off') {
              HAXCMSPluginSystem::after($site, 'page', $pluginRecord, null, array('delete' => true));
            }
            return array(
              'status' => 200,
              'data' => $deletedPage,
              // the trash entry that can bring the page back (null when the
              // page had no folder of its own to keep)
              'trashId' => $trashId,
            );
          }
          exit();
      } else {
        return array(
          '__failed' => array(
            'status' => 500,
            'message' => 'failed to delete',
          )
        );
      }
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
}
