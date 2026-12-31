<?php
trait OperationsRouteSaveAllowedBlocks {
  public function saveAllowedBlocks() {
    if (isset($this->params['site_token']) && $GLOBALS['HAXCMS']->validateRequestToken($this->params['site_token'], $this->getSiteTokenUserName() . ':' . $this->params['site']['name'])) {
      // load the site from name
      $site = $GLOBALS['HAXCMS']->loadSite($this->params['site']['name']);
      if (!$this->platformAllows($site, 'siteManifest')) {
        return array(
          '__failed' => array(
            'status' => 403,
            'message' => 'Allowed blocks settings are disabled for this site',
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
      // platform can arrive as an array depending on request parsing
      if (is_array($platform)) {
        $platform = json_decode(json_encode($platform));
      }

      if (!property_exists($platform, 'allowedBlocks')) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'invalid allowedBlocks',
          )
        );
      }
      if (!is_null($platform->allowedBlocks) && !is_array($platform->allowedBlocks)) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'invalid allowedBlocks',
          )
        );
      }
      $cleanAllowedBlocks = null;
      if (is_array($platform->allowedBlocks)) {
        $wcMap = $GLOBALS['HAXCMS']->getWCRegistryJson($site);
        // what the site has stored already: the Blocks screen sends it back, also
        // when the plugin a block came from is gone since
        $storedTags = isset($site->manifest->metadata->platform->allowedBlocks) && is_array($site->manifest->metadata->platform->allowedBlocks)
          ? $site->manifest->metadata->platform->allowedBlocks : array();
        // the blocks of the site's plugins, read once and only when a tag is not
        // one of core's
        $pluginTags = null;
        $cleanAllowedBlocks = array();
        foreach ($platform->allowedBlocks as $index => $tag) {
          if (!is_string($tag)) {
            return array(
              '__failed' => array(
                'status' => 400,
                'message' => 'invalid allowedBlocks entry at index ' . $index,
              )
            );
          }

          $cleanTag = trim($tag);
          if ($cleanTag === '') {
            return array(
              '__failed' => array(
                'status' => 400,
                'message' => 'invalid tag name in allowedBlocks at index ' . $index . ' (empty value)',
              )
            );
          }

          // Allow basic HTML primitives (no dash), web components found in
          // wc-registry, blocks the site already has, OR blocks its plugins add
          $isHtmlTag = false;
          if (preg_match('/^[a-z][a-z0-9]*$/', $cleanTag) && strpos($cleanTag, '-') === false) {
            $isHtmlTag = true;
          }

          $isRegisteredWc = false;
          if (!$isHtmlTag && $wcMap && isset($wcMap->{$cleanTag})) {
            $isRegisteredWc = true;
          }
          else if (!$isHtmlTag && in_array($cleanTag, $storedTags, true)) {
            $isRegisteredWc = true;
          }
          else if (!$isHtmlTag) {
            if ($pluginTags === null) {
              include_once __DIR__ . '/../plugins/HAXCMSPluginFrontEnd.php';
              $fe = HAXCMSPluginFrontEnd::frontEndFor($GLOBALS['HAXCMS'], $site);
              $pluginTags = isset($fe['registry']) ? (array) $fe['registry'] : array();
            }
            $isRegisteredWc = isset($pluginTags[$cleanTag]);
          }

          if (!$isHtmlTag && !$isRegisteredWc) {
            return array(
              '__failed' => array(
                'status' => 400,
                'message' => 'invalid tag name in allowedBlocks at index ' . $index . ': ' . $cleanTag,
              )
            );
          }

          $cleanAllowedBlocks[] = $cleanTag;
        }
        $cleanAllowedBlocks = array_values(array_unique($cleanAllowedBlocks));
        sort($cleanAllowedBlocks);
      }

      if (!isset($site->manifest->metadata)) {
        $site->manifest->metadata = new stdClass();
      }
      if (!isset($site->manifest->metadata->site)) {
        $site->manifest->metadata->site = new stdClass();
      }
      if (!isset($site->manifest->metadata->platform) || !is_object($site->manifest->metadata->platform)) {
        $site->manifest->metadata->platform = new stdClass();
        $site->manifest->metadata->platform->audience = 'expert';
        $site->manifest->metadata->platform->features = new stdClass();
        $site->manifest->metadata->platform->allowedBlocks = array();
      }

      $site->manifest->metadata->platform->allowedBlocks = $cleanAllowedBlocks;
      $site->manifest->metadata->site->updated = time();

      // don't reorganize the structure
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
      $site->gitCommit('Allowed blocks updated');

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
