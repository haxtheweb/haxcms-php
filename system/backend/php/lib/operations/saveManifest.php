<?php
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
          $this->applyScopedDetailsManifestPayload($site, $this->params);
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
        $site->manifest->title = strip_tags(
            $this->params['manifest']['site']['manifest-title']
        );
        $site->manifest->description = strip_tags(
            $this->params['manifest']['site']['manifest-description']
        );
        // the running HAXcms version is never written to site.json: the file is
        // public and the version must not be shown to unauthenticated users.
        // Scrub values older saves left behind.
        Operations::stripPublicVersion($site->manifest);
        $site->manifest->metadata->site->domain = SanitizeContent::sanitizeURLChars($this->params['manifest']['site']['manifest-metadata-site-domain']);
        $site->manifest->metadata->site->domain = SanitizeContent::sanitizeURLValue(
          $site->manifest->metadata->site->domain,
          ''
        );
        // only update the logo when it came across; if it did not come across
        // don't unset the existing value (matches the form-save contract above)
        if (isset($this->params['manifest']['site']['manifest-metadata-site-logo'])) {
          $site->manifest->metadata->site->logo = SanitizeContent::sanitizeURLChars($this->params['manifest']['site']['manifest-metadata-site-logo']);
          $site->manifest->metadata->site->logo = SanitizeContent::sanitizeURLValue(
            $site->manifest->metadata->site->logo,
            ''
          );
          // the logo is read from disk to size the site's icons: refuse a
          // path that leaves the site (same rule as haxcms-nodejs)
          if (
            $site->manifest->metadata->site->logo !== '' &&
            SanitizeContent::isUnsafeRelativePath($site->manifest->metadata->site->logo)
          ) {
            return array(
              '__failed' => array(
                'status' => 400,
                'message' => 'Invalid logo path',
              )
            );
          }
        }
        $site->manifest->metadata->site->tags = SanitizeContent::sanitizeSettingText($this->params['manifest']['site']['manifest-metadata-site-tags']);
        if (!isset($site->manifest->metadata->site->static)) {
          $site->manifest->metadata->site->static = new stdClass();
        }
        if (!isset($site->manifest->metadata->site->settings)) {
          $site->manifest->metadata->site->settings = new stdClass();
        }
        if (isset($this->params['manifest']['site']['manifest-domain'])) {
            $domain = SanitizeContent::sanitizeURLChars($this->params['manifest']['site']['manifest-domain']);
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
        // the design system is the site's choice, not the theme's: keep it
        // when the theme changes
        $keptDesignSystem = (
          isset($site->manifest->metadata->theme->designSystem) &&
          is_string($site->manifest->metadata->theme->designSystem)
        ) ? $site->manifest->metadata->theme->designSystem : '';
        // look for a match so we can set the correct data
        foreach ($GLOBALS['HAXCMS']->getThemes() as $key => $theme) {
          if (
              SanitizeContent::sanitizeSettingText($this->params['manifest']['theme']['manifest-metadata-theme-element']) ==
              $key
          ) {
              // a copy, so the edits below never reach the shared themes list
              $site->manifest->metadata->theme = json_decode(json_encode($theme));
          }
        }
        if ($keptDesignSystem !== '') {
          $site->manifest->metadata->theme->designSystem = $keptDesignSystem;
        }
        if (array_key_exists('manifest-metadata-theme-designSystem', $this->params['manifest']['theme'])) {
          // same rule as saveAppearanceSettings: '' or 'ddd' is DDD (no
          // value); anything else must be a lowercase name, or it is ignored
          $designSystem = $this->normalizeDesignSystem(
            $this->params['manifest']['theme']['manifest-metadata-theme-designSystem']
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
        if (isset($this->params['manifest']['theme']['manifest-metadata-theme-variables-image'])) {
          $site->manifest->metadata->theme->variables->image = SanitizeContent::sanitizeURLChars($this->params['manifest']['theme']['manifest-metadata-theme-variables-image']);
          $site->manifest->metadata->theme->variables->image = SanitizeContent::sanitizeURLValue(
            $site->manifest->metadata->theme->variables->image,
            ''
          );
        }
        if (isset($this->params['manifest']['theme']['manifest-metadata-theme-variables-imageAlt'])) {
          // plain text, not entity-encoded: themes escape it when they draw it, so an encoded & would be read out as "&amp;"
          $site->manifest->metadata->theme->variables->imageAlt = trim(strip_tags((string) $this->params['manifest']['theme']['manifest-metadata-theme-variables-imageAlt']));
        }
        if (isset($this->params['manifest']['theme']['manifest-metadata-theme-variables-imageLink'])) {
          $site->manifest->metadata->theme->variables->imageLink = SanitizeContent::sanitizeURLChars($this->params['manifest']['theme']['manifest-metadata-theme-variables-imageLink']);
          $site->manifest->metadata->theme->variables->imageLink = SanitizeContent::sanitizeURLValue(
            $site->manifest->metadata->theme->variables->imageLink,
            ''
          );
        }
        // Regions are region records (haxtheweb/issues#3408), written
        // through the entity routes and edited where they show. The old
        // page-per-region map (metadata.theme.regions) is not written from
        // here: an older client that still sends
        // manifest-metadata-theme-regions-* has them ignored, so no new
        // page-based regions appear (they would be moved to records, and
        // their pages hidden, on the next write). A map already in
        // site.json is left as it is until it moves.
        if (isset($this->params['manifest']['theme']['manifest-metadata-theme-variables-hexCode'])) {
          $site->manifest->metadata->theme->variables->hexCode = SanitizeContent::sanitizeSettingText($this->params['manifest']['theme']['manifest-metadata-theme-variables-hexCode']);
        }
        $site->manifest->metadata->theme->variables->cssVariable = "--simple-colors-default-theme-" . SanitizeContent::sanitizeSettingText($this->params['manifest']['theme']['manifest-metadata-theme-variables-cssVariable']). "-7";
        if (isset($this->params['manifest']['theme']['manifest-metadata-theme-variables-palette'])) {
          $palette = SanitizeContent::sanitizeSettingText($this->params['manifest']['theme']['manifest-metadata-theme-variables-palette']);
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
        $site->manifest->metadata->theme->variables->icon = SanitizeContent::sanitizeSettingText($this->params['manifest']['theme']['manifest-metadata-theme-variables-icon']);
        if (isset($this->params['manifest']['author']['manifest-license'])) {
            $site->manifest->license = SanitizeContent::sanitizeSettingText($this->params['manifest']['author']['manifest-license']);
            if (!isset($site->manifest->metadata->author)) {
              $site->manifest->metadata->author = new stdClass();
            }
            $site->manifest->metadata->author->image = SanitizeContent::sanitizeURLChars($this->params['manifest']['author']['manifest-metadata-author-image']);
            $site->manifest->metadata->author->image = SanitizeContent::sanitizeURLValue(
              $site->manifest->metadata->author->image,
              ''
            );
            $site->manifest->metadata->author->name = SanitizeContent::plainText($this->params['manifest']['author']['manifest-metadata-author-name']);
            $site->manifest->metadata->author->email = SanitizeContent::sanitizeEmailChars($this->params['manifest']['author']['manifest-metadata-author-email']);
            $site->manifest->metadata->author->socialLink = SanitizeContent::sanitizeURLChars($this->params['manifest']['author']['manifest-metadata-author-socialLink']);
            $site->manifest->metadata->author->socialLink = SanitizeContent::sanitizeURLValue(
              $site->manifest->metadata->author->socialLink,
              ''
            );
            if (isset($this->params['manifest']['author']['manifest-metadata-author-socialLink2'])) {
              $site->manifest->metadata->author->socialLink2 = SanitizeContent::sanitizeURLChars($this->params['manifest']['author']['manifest-metadata-author-socialLink2']);
              $site->manifest->metadata->author->socialLink2 = SanitizeContent::sanitizeURLValue(
                $site->manifest->metadata->author->socialLink2,
                ''
              );
            }
            if (isset($this->params['manifest']['author']['manifest-metadata-author-phone'])) {
              $site->manifest->metadata->author->phone = SanitizeContent::plainText($this->params['manifest']['author']['manifest-metadata-author-phone']);
            }
            if (isset($this->params['manifest']['author']['manifest-metadata-author-location'])) {
              $site->manifest->metadata->author->location = SanitizeContent::plainText($this->params['manifest']['author']['manifest-metadata-author-location']);
            }
            if (isset($this->params['manifest']['author']['manifest-metadata-author-website'])) {
              $site->manifest->metadata->author->website = SanitizeContent::sanitizeURLChars($this->params['manifest']['author']['manifest-metadata-author-website']);
              $site->manifest->metadata->author->website = SanitizeContent::sanitizeURLValue(
                $site->manifest->metadata->author->website,
                ''
              );
            }
            if (isset($this->params['manifest']['author']['manifest-metadata-author-website2'])) {
              $site->manifest->metadata->author->website2 = SanitizeContent::sanitizeURLChars($this->params['manifest']['author']['manifest-metadata-author-website2']);
              $site->manifest->metadata->author->website2 = SanitizeContent::sanitizeURLValue(
                $site->manifest->metadata->author->website2,
                ''
              );
            }
        }
        if (isset($this->params['manifest']['seo']['manifest-metadata-site-settings-private'])) {
          $site->manifest->metadata->site->settings->private = SanitizeContent::settingBoolean($this->params['manifest']['seo']['manifest-metadata-site-settings-private']);
        }
        if (isset($this->params['manifest']['seo']['manifest-metadata-site-settings-canonical'])) {
          $site->manifest->metadata->site->settings->canonical = SanitizeContent::settingBoolean($this->params['manifest']['seo']['manifest-metadata-site-settings-canonical']);
        }
        if (isset($this->params['manifest']['seo']['manifest-metadata-site-settings-lang'])) {
          $site->manifest->metadata->site->settings->lang = SanitizeContent::sanitizeSettingText($this->params['manifest']['seo']['manifest-metadata-site-settings-lang']);
        }
        if (isset($this->params['manifest']['seo']['manifest-metadata-site-settings-pathauto'])) {
          $site->manifest->metadata->site->settings->pathauto = SanitizeContent::settingBoolean($this->params['manifest']['seo']['manifest-metadata-site-settings-pathauto']);
        }
        if (isset($this->params['manifest']['seo']['manifest-metadata-site-settings-publishPagesOn'])) {
          $site->manifest->metadata->site->settings->publishPagesOn = SanitizeContent::settingBoolean($this->params['manifest']['seo']['manifest-metadata-site-settings-publishPagesOn']);
        }
        if (isset($this->params['manifest']['seo']['manifest-metadata-site-settings-sw'])) {
          $site->manifest->metadata->site->settings->sw = SanitizeContent::settingBoolean($this->params['manifest']['seo']['manifest-metadata-site-settings-sw']);
        }
        if (isset($this->params['manifest']['seo']['manifest-metadata-site-settings-forceUpgrade'])) {
          $site->manifest->metadata->site->settings->forceUpgrade = SanitizeContent::settingBoolean($this->params['manifest']['seo']['manifest-metadata-site-settings-forceUpgrade']);
        }
        if (isset($this->params['manifest']['seo']['manifest-metadata-site-settings-pageCache'])) {
          $site->manifest->metadata->site->settings->pageCache = SanitizeContent::settingBoolean($this->params['manifest']['seo']['manifest-metadata-site-settings-pageCache']);
        }
        if (isset($this->params['manifest']['seo']['manifest-metadata-site-settings-gaID'])) {
          $site->manifest->metadata->site->settings->gaID = SanitizeContent::sanitizeSettingText($this->params['manifest']['seo']['manifest-metadata-site-settings-gaID']);
        }
        // Handle homepage setting - validate it exists in the site outline
        if (isset($this->params['manifest']['site']['manifest-metadata-site-homePageId'])) {
          $homePageId = SanitizeContent::sanitizeSettingText($this->params['manifest']['site']['manifest-metadata-site-homePageId']);
          // Validate that the page exists in the site manifest
          $validPage = false;
          if ($homePageId && $homePageId !== '' && $site->manifest->items) {
            foreach ($site->manifest->items as $item) {
              if ($item->id === $homePageId) {
                $validPage = true;
                break;
              }
            }
          }
          // Only set if valid, otherwise leave as null/unset
          if ($validPage) {
            $site->manifest->metadata->site->homePageId = $homePageId;
          } else {
            // Remove the setting if it was previously set but is now invalid
            if (isset($site->manifest->metadata->site->homePageId)) {
              unset($site->manifest->metadata->site->homePageId);
            }
            // Also remove from settings path in case it was previously saved there
            if (isset($site->manifest->metadata->site->settings->homePageId)) {
              unset($site->manifest->metadata->site->settings->homePageId);
            }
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
