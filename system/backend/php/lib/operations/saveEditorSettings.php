<?php
trait OperationsRouteSaveEditorSettings {
  /**
   * The hidden text toolbar buttons sent, sorted and once each, or null when
   * not valid. The ids are webcomponents hax-toolbar-tools.js; the editor
   * owns the list and skips an id it does not know, so a new button needs no
   * change here; only the shape is checked.
   */
  private function hiddenButtonsFrom($value) {
    if (!is_array($value) || count($value) > 100) {
      return null;
    }
    foreach ($value as $id) {
      if (!is_string($id) || !preg_match('/^[a-z][A-Za-z0-9]{0,39}$/D', $id)) {
        return null;
      }
    }
    $ids = array_values(array_unique($value));
    sort($ids, SORT_STRING);
    return $ids;
  }

  public function saveEditorSettings() {
    if (!isset($this->params['site']) || !isset($this->params['site']['name'])) {
      return array(
        '__failed' => array(
          'status' => 400,
          'message' => 'missing site name',
        )
      );
    }
    if (isset($this->params['site_token']) && $GLOBALS['HAXCMS']->validateRequestToken($this->params['site_token'], $this->getSiteTokenUserName() . ':' . $this->params['site']['name'])) {
      $site = $GLOBALS['HAXCMS']->loadSite($this->params['site']['name']);
      if (!$this->platformAllows($site, 'siteManifest')) {
        return array(
          '__failed' => array(
            'status' => 403,
            'message' => 'Editor settings are disabled for this site',
          )
        );
      }
      if (!isset($this->rawParams['platform'])) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'missing platform settings',
          )
        );
      }

      $platform = $this->rawParams['platform'];
      if (is_array($platform)) {
        $platform = json_decode(json_encode($platform));
      }

      if (!isset($platform->audience) || !is_string($platform->audience)) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'invalid audience',
          )
        );
      }
      $audience = strtolower(trim($platform->audience));
      $allowedAudiences = array('novice', 'expert');
      if (!in_array($audience, $allowedAudiences)) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'invalid audience',
          )
        );
      }

      // not sent: left as it is
      $sendsButtons = property_exists($platform, 'hiddenButtons');
      $hiddenButtons = $sendsButtons ? $this->hiddenButtonsFrom($platform->hiddenButtons) : null;
      if ($sendsButtons && $hiddenButtons === null) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'invalid hiddenButtons',
          )
        );
      }

      if (!isset($site->manifest->metadata) || !is_object($site->manifest->metadata)) {
        $site->manifest->metadata = new stdClass();
      }
      if (!isset($site->manifest->metadata->site) || !is_object($site->manifest->metadata->site)) {
        $site->manifest->metadata->site = new stdClass();
      }
      if (!isset($site->manifest->metadata->platform) || !is_object($site->manifest->metadata->platform)) {
        $site->manifest->metadata->platform = new stdClass();
      }

      $site->manifest->metadata->platform->audience = $audience;
      if ($sendsButtons) {
        if (count($hiddenButtons) > 0) {
          $site->manifest->metadata->platform->hiddenButtons = $hiddenButtons;
        } else {
          unset($site->manifest->metadata->platform->hiddenButtons);
        }
      }
      $site->manifest->metadata->site->updated = time();

      // DRAFT plugin platform: this screen writes site.json, so it is a manifest save (manifest.before.save, and
      // theme.before.change when the theme changed). A veto refuses it before anything is written.
      include_once __DIR__ . '/../plugins/HAXCMSPluginSystem.php';
      $pluginSiteName = $site->manifest->metadata->site->name;
      $pluginSave = HAXCMSPluginSystem::siteSave($site, array(
        'stored' => function () use ($pluginSiteName) {
          return $GLOBALS['HAXCMS']->loadSite($pluginSiteName);
        },
        'user' => HAXCMSPluginSystem::userRecord($this->getSiteTokenUserName()),
      ));
      if (!empty($pluginSave['veto'])) {
        return HAXCMSPluginSystem::vetoFailure($pluginSave['veto']);
      }
      $site->manifest->save(false);
      HAXCMSPluginSystem::saved($site, $pluginSave['state']);
      $site->gitCommit('Editor settings updated');

      return $site->manifest;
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
