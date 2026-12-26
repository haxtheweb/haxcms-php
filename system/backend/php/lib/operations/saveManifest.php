<?php
include_once __DIR__ . '/../HAXCMSSiteSettings.php';
trait OperationsRouteSaveManifest {
  public function saveManifest() {
    if (isset($this->params['site_token']) && $GLOBALS['HAXCMS']->validateRequestToken($this->params['site_token'], $this->getSiteTokenUserName() . ':' . $this->params['site']['name'])) {
      // load the site from name
      $site = $GLOBALS['HAXCMS']->loadSite($this->params['site']['name']);

      // preserve existing platform settings regardless of what the client sends
      // (platform settings are saved via savePlatformSettings)
      $existingPlatform = null;
      if (isset($site->manifest->metadata) && isset($site->manifest->metadata->platform)) {
        $existingPlatform = $site->manifest->metadata->platform;
      }
      
      // Check platform configuration
      if (!$this->platformAllows($site, 'siteManifest')) {
        return array(
          '__failed' => array(
            'status' => 403,
            'message' => 'Manifest editing is disabled for this site',
          )
        );
      }
      // standard form submit
      // @todo 
      // make the form point to a form submission endpoint with appropriate name
      // add a hidden field to the output that always has the haxcms_form_id as well
      // as a dynamically generated Request token relative to the name of the
      // form
      // pull the form schema for the form itself internally
      // ensure ONLY the things that appear in that schema get set
      // if something DID NOT COME ACROSS, don't unset it, only set what shows up
      // if something DID COME ACROSS WE DIDN'T SET, kill the transaction (xss)

      // - snag the form
      // @todo see if we can dynamically save the valus in the same format we loaded
      // the original form in. This would involve removing the vast majority of
      // what's below
      /*if ($GLOBALS['HAXCMS']->validateRequestToken(null, 'form')) {
        $context = array(
          'site' => array(),
          'node' => array(),
        );
        if (isset($this->params['site'])) {
          $context['site'] = $this->params['site'];
        }
        if (isset($this->params['node'])) {
          $context['node'] = $this->params['node'];
        }
        $form = $GLOBALS['HAXCMS']->loadForm($this->params['haxcms_form_id'], $context);
      }*/
      $isScopedDetailsPayload = $this->isScopedDetailsManifestPayload($this->params);
      $formToken = isset($this->params['haxcms_form_token']) ? $this->params['haxcms_form_token'] : null;
      $formId = isset($this->params['haxcms_form_id']) ? $this->params['haxcms_form_id'] : null;
      // The form token comes from haxcms_form_token only, as in haxcms-nodejs
      // (haxtheweb/issues#3542 V6). validateRequestToken() falls back to a
      // `token` in the request body when it is handed no token, so a save
      // without haxcms_form_token never reaches it outside the CLI.
      $hasFormToken = is_string($formToken) && $formToken !== '';
      $isCLI = method_exists($GLOBALS['HAXCMS'], 'isCLI') && $GLOBALS['HAXCMS']->isCLI();
      if ($isScopedDetailsPayload || (($hasFormToken || $isCLI) && $GLOBALS['HAXCMS']->validateRequestToken($formToken, $formId))) {
        if ($isScopedDetailsPayload) {
          try {
            $this->applyScopedDetailsManifestPayload($site, $this->params);
          }
          catch (HAXCMSSiteSettingsException $e) {
            return $e->failure();
          }
        }
        else if (
          !isset($this->params['manifest']) || !is_array($this->params['manifest']) ||
          !isset($this->params['manifest']['site']) || !is_array($this->params['manifest']['site']) ||
          !isset($this->params['manifest']['theme']) || !is_array($this->params['manifest']['theme'])
        ) {
          // the full settings form sends manifest.site and manifest.theme;
          // without them there is nothing to save (same in haxcms-nodejs)
          return array(
            '__failed' => array(
              'status' => 400,
              'message' => 'Invalid manifest payload',
            )
          );
        }
        else {
        // the running HAXcms version is never written to site.json: the file is
        // public and the version must not be shown to unauthenticated users.
        // Scrub values older saves left behind.
        Operations::stripPublicVersion($site->manifest);
        $this->ensureSiteMetadataContainers($site);
        $siteForm = $this->params['manifest']['site'];
        // a settings form the platform turned off keeps its values here too
        $forms = array();
        foreach (array('theme' => 'themeManifest', 'author' => 'authorManifest', 'seo' => 'seoManifest') as $formName => $capability) {
          $forms[$formName] = isset($this->params['manifest'][$formName]) && is_array($this->params['manifest'][$formName]) &&
            $this->platformAllows($site, $capability)
            ? $this->params['manifest'][$formName]
            : array();
        }
        $themeForm = $forms['theme'];
        try {
          HAXCMSSiteSettings::applyForm($site, HAXCMSSiteSettings::submitted(array(
            'title' => 'manifest-title',
            'homePageId' => 'manifest-metadata-site-homePageId',
            'description' => 'manifest-description',
            'domain' => 'manifest-metadata-site-domain',
            'logo' => 'manifest-metadata-site-logo',
          ), $siteForm) + HAXCMSSiteSettings::submitted(array(
            'license' => 'manifest-license',
            'authorImage' => 'manifest-metadata-author-image',
            'authorName' => 'manifest-metadata-author-name',
            'authorEmail' => 'manifest-metadata-author-email',
            'authorPhone' => 'manifest-metadata-author-phone',
            'authorLocation' => 'manifest-metadata-author-location',
            'authorWebsite' => 'manifest-metadata-author-website',
            'authorWebsite2' => 'manifest-metadata-author-website2',
            'authorSocialLink' => 'manifest-metadata-author-socialLink',
            'authorSocialLink2' => 'manifest-metadata-author-socialLink2',
          ), $forms['author']) + HAXCMSSiteSettings::submitted(array(
            'sw' => 'manifest-metadata-site-settings-sw',
            'forceUpgrade' => 'manifest-metadata-site-settings-forceUpgrade',
            'pageCache' => 'manifest-metadata-site-settings-pageCache',
            'private' => 'manifest-metadata-site-settings-private',
            'canonical' => 'manifest-metadata-site-settings-canonical',
            'lang' => 'manifest-metadata-site-settings-lang',
            'pathauto' => 'manifest-metadata-site-settings-pathauto',
            'publishPagesOn' => 'manifest-metadata-site-settings-publishPagesOn',
            'gaID' => 'manifest-metadata-site-settings-gaID',
          ), $forms['seo']));
        }
        catch (HAXCMSSiteSettingsException $e) {
          return $e->failure();
        }
        if (array_key_exists('manifest-metadata-site-tags', $siteForm)) {
          $site->manifest->metadata->site->tags = SanitizeContent::sanitizeSettingText($siteForm['manifest-metadata-site-tags']);
        }
        if (!isset($site->manifest->metadata->site->static)) {
          $site->manifest->metadata->site->static = new stdClass();
        }
        $restorePalette = HAXCMSSiteSettings::keepLockedPalette($site);
        // the design system is the site's choice, not the theme's: keep it
        // when the theme changes
        $keptDesignSystem = (
          isset($site->manifest->metadata->theme->designSystem) &&
          is_string($site->manifest->metadata->theme->designSystem)
        ) ? $site->manifest->metadata->theme->designSystem : '';
        // look for a match so we can set the correct data
        foreach ($GLOBALS['HAXCMS']->getThemes() as $key => $theme) {
          if (
              isset($themeForm['manifest-metadata-theme-element']) &&
              SanitizeContent::sanitizeSettingText($themeForm['manifest-metadata-theme-element']) ==
              $key
          ) {
              // a copy, so the edits below never reach the shared themes list
              $site->manifest->metadata->theme = json_decode(json_encode($theme));
          }
        }
        if (!isset($site->manifest->metadata->theme)) {
          $site->manifest->metadata->theme = new stdClass();
        }
        if ($keptDesignSystem !== '') {
          $site->manifest->metadata->theme->designSystem = $keptDesignSystem;
        }
        if (array_key_exists('manifest-metadata-theme-designSystem', $themeForm)) {
          // same rule as saveAppearanceSettings: '' or 'ddd' is DDD (no
          // value); anything else must be a lowercase name, or it is ignored
          $designSystem = $this->normalizeDesignSystem(
            $themeForm['manifest-metadata-theme-designSystem']
          );
          if ($designSystem === '') {
            unset($site->manifest->metadata->theme->designSystem);
          }
          else if ($designSystem !== false) {
            $site->manifest->metadata->theme->designSystem = $designSystem;
          }
        }
        if (!isset($site->manifest->metadata->theme->variables)) {
          $site->manifest->metadata->theme->variables = new stdClass();
        }
        try {
          HAXCMSSiteSettings::applyForm($site, HAXCMSSiteSettings::submitted(array(
            'image' => 'manifest-metadata-theme-variables-image',
            'imageAlt' => 'manifest-metadata-theme-variables-imageAlt',
            'imageLink' => 'manifest-metadata-theme-variables-imageLink',
            'icon' => 'manifest-metadata-theme-variables-icon',
          ), $themeForm));
        }
        catch (HAXCMSSiteSettingsException $e) {
          return $e->failure();
        }
        // Regions are region records (haxtheweb/issues#3408), written
        // through the entity routes and edited where they show. The old
        // page-per-region map (metadata.theme.regions) is not written from
        // here: an older client that still sends
        // manifest-metadata-theme-regions-* has them ignored, so no new
        // page-based regions appear (they would be moved to records, and
        // their pages hidden, on the next write). A map already in
        // site.json is left as it is until it moves.
        if (isset($themeForm['manifest-metadata-theme-variables-hexCode'])) {
          $site->manifest->metadata->theme->variables->hexCode = SanitizeContent::sanitizeSettingText($themeForm['manifest-metadata-theme-variables-hexCode']);
        }
        // a color that is not one is left out, as the palette below is
        $cssVariable = $this->normalizeAppearanceCssVariable(
          isset($themeForm['manifest-metadata-theme-variables-cssVariable']) ? $themeForm['manifest-metadata-theme-variables-cssVariable'] : null
        );
        if ($cssVariable !== false) {
          $site->manifest->metadata->theme->variables->cssVariable = '--simple-colors-default-theme-' . $cssVariable . '-7';
        }
        if (isset($themeForm['manifest-metadata-theme-variables-palette'])) {
          $palette = SanitizeContent::sanitizeSettingText($themeForm['manifest-metadata-theme-variables-palette']);
          if (is_string($palette)) {
            $palette = strtolower(trim($palette));
            if ($palette === '') {
              if (isset($site->manifest->metadata->theme->variables->palette)) {
                unset($site->manifest->metadata->theme->variables->palette);
              }
            }
            else if (preg_match('/^[a-z0-9-]+$/', $palette)) {
              $site->manifest->metadata->theme->variables->palette = $palette;
            }
          }
        }
        $restorePalette();
        // last: it writes a file, so nothing after it may refuse the save
        if (isset($siteForm['manifest-domain'])) {
            $domain = SanitizeContent::sanitizeURLChars($siteForm['manifest-domain']);
            $domain = SanitizeContent::sanitizeURLValue($domain, '');
            // support updating the domain CNAME value
            if ($site->manifest->metadata->site->domain != $domain) {
                $site->manifest->metadata->site->domain = $domain;
                // the site's own folder, as haxcms-nodejs writes it
                // (<site>/CNAME); this read manifest->site->name, which does
                // not exist, so the file went to the shared sites folder
                @file_put_contents(
                    $site->directory .
                        '/' .
                        $site->manifest->metadata->site->name .
                        '/CNAME',
                    $domain
                );
            }
        }
        }
        // ensure platform exists; do not overwrite existing platform settings
        if (!isset($site->manifest->metadata->platform)) {
          $site->manifest->metadata->platform = new stdClass();
          $site->manifest->metadata->platform->audience = 'expert';
          $site->manifest->metadata->platform->features = new stdClass();
          $site->manifest->metadata->platform->allowedBlocks = array();
        }
        if (!is_null($existingPlatform)) {
          $site->manifest->metadata->platform = $existingPlatform;
        }

        $site->manifest->metadata->site->updated = time();
        // DRAFT plugin platform (haxtheweb/issues#3356, mirrors haxcms-nodejs#138): plugins see the proposed site
        // record (entity.before.update on site, aliased as manifest.before.save) and may veto; the stored record
        // before this request is ctx.previous
        $pluginSiteRecord = null;
        $pluginSitePrevious = null;
        if (getenv('HAXCMS_PLUGINS') !== 'off') {
          include_once __DIR__ . '/../plugins/HAXCMSPluginSystem.php';
          $stored = $GLOBALS['HAXCMS']->loadSite($this->params['site']['name']);
          $pluginSitePrevious = array(
            'id' => $stored->manifest->id,
            'title' => $stored->manifest->title,
            'description' => $stored->manifest->description,
            'metadata' => json_decode(json_encode($stored->manifest->metadata ?: new stdClass()), true),
          );
          $proposed = array(
            'id' => $site->manifest->id,
            'title' => $site->manifest->title,
            'description' => $site->manifest->description,
            'metadata' => json_decode(json_encode($site->manifest->metadata ?: new stdClass()), true),
          );
          $pre = HAXCMSPluginSystem::before($site, 'site', $proposed, $pluginSitePrevious, array('user' => HAXCMSPluginSystem::userRecord($this->getSiteTokenUserName())));
          if (!empty($pre['veto'])) {
            return HAXCMSPluginSystem::vetoFailure($pre['veto']);
          }
          $pluginSiteRecord = $pre['record'];
          if (isset($pluginSiteRecord['metadata']['plugins'])) {
            $site->manifest->metadata->plugins = json_decode(json_encode($pluginSiteRecord['metadata']['plugins'] ?: new stdClass()));
          }
        }
        // don't reorganize the structure
        $site->manifest->save(false);
        $site->gitCommit('Manifest updated');
        if ($pluginSiteRecord) {
          HAXCMSPluginSystem::after($site, 'site', $pluginSiteRecord, $pluginSitePrevious);
        }
        // rebuild the files that twig processes
        $site->rebuildManagedFiles();
        $site->updateAlternateFormats();
        $site->gitCommit('Managed files updated');
        return $site->manifest;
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
