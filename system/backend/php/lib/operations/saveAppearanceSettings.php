<?php
trait OperationsRouteSaveAppearanceSettings {
  public function saveAppearanceSettings() {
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
      if (!$site || !isset($site->manifest)) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'invalid site',
          )
        );
      }
      if (!$this->platformAllows($site, 'themeManifest')) {
        return array(
          '__failed' => array(
            'status' => 403,
            'message' => 'Theme settings are disabled for this site',
          )
        );
      }

      $siteParams = isset($this->params['site']) ? $this->params['site'] : null;
      if (is_object($siteParams)) {
        $siteParams = (array) $siteParams;
      }
      if (!$this->hasOnlyAllowedKeys($siteParams, array('name'))) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'invalid site payload',
          )
        );
      }

      $manifestParams = isset($this->params['manifest']) ? $this->params['manifest'] : null;
      if (is_object($manifestParams)) {
        $manifestParams = (array) $manifestParams;
      }
      if (!$this->hasOnlyAllowedKeys($manifestParams, array('theme'))) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'invalid manifest payload',
          )
        );
      }

      $themeParams = isset($manifestParams['theme']) ? $manifestParams['theme'] : null;
      if (is_object($themeParams)) {
        $themeParams = (array) $themeParams;
      }
      // The old page-per-region fields. Regions are region records now
      // (haxtheweb/issues#3408), written through the entity routes and
      // edited where they show; metadata.theme.regions is not written here.
      // An older client still sends these: they are accepted, so the rest of
      // its save goes through, and ignored, so no new page-based regions
      // appear (they would be moved to records, and their pages hidden, on
      // the next write).
      $retiredRegionFields = array(
        'manifest-metadata-theme-regions-header',
        'manifest-metadata-theme-regions-sidebarFirst',
        'manifest-metadata-theme-regions-sidebarSecond',
        'manifest-metadata-theme-regions-contentTop',
        'manifest-metadata-theme-regions-contentBottom',
        'manifest-metadata-theme-regions-footerPrimary',
        'manifest-metadata-theme-regions-footerSecondary',
      );
      $allowedThemeKeys = array_merge(
        array(
          'manifest-metadata-theme-element',
          'manifest-metadata-theme-variables-image',
          'manifest-metadata-theme-variables-imageAlt',
          'manifest-metadata-theme-variables-imageLink',
          'manifest-metadata-theme-variables-cssVariable',
          'manifest-metadata-theme-variables-palette',
          'manifest-metadata-theme-variables-icon',
          'manifest-metadata-theme-designSystem',
        ),
        $retiredRegionFields
      );
      if (!$this->hasOnlyAllowedKeys($themeParams, $allowedThemeKeys)) {
        return array(
          '__failed' => array(
            'status' => 400,
            'message' => 'invalid appearance payload',
          )
        );
      }

      if (!isset($site->manifest->metadata) || !is_object($site->manifest->metadata)) {
        $site->manifest->metadata = new stdClass();
      }
      if (!isset($site->manifest->metadata->site) || !is_object($site->manifest->metadata->site)) {
        $site->manifest->metadata->site = new stdClass();
      }
      if (!isset($site->manifest->metadata->theme) || !is_object($site->manifest->metadata->theme)) {
        $site->manifest->metadata->theme = new stdClass();
      }
      // a Kit can keep its palette (platform feature "palette" off): the save
      // keeps the palette as it is, a theme change included
      $platform = isset($site->manifest->metadata->platform) ? $site->manifest->metadata->platform : null;
      $paletteLocked = is_object($platform) && isset($platform->features) && is_object($platform->features) &&
        property_exists($platform->features, 'palette') && $platform->features->palette === false;
      $lockedPalette = (isset($site->manifest->metadata->theme->variables) &&
        is_object($site->manifest->metadata->theme->variables) &&
        isset($site->manifest->metadata->theme->variables->palette) &&
        is_string($site->manifest->metadata->theme->variables->palette))
        ? $site->manifest->metadata->theme->variables->palette
        : null;

      if (array_key_exists('manifest-metadata-theme-element', $themeParams)) {
        if (!is_string($themeParams['manifest-metadata-theme-element'])) {
          return array(
            '__failed' => array(
              'status' => 400,
              'message' => 'invalid theme element',
            )
          );
        }
        $themeElement = trim(SanitizeContent::sanitizeSettingText($themeParams['manifest-metadata-theme-element']));
        if ($themeElement === '') {
          return array(
            '__failed' => array(
              'status' => 400,
              'message' => 'invalid theme element',
            )
          );
        }
        $themes = $GLOBALS['HAXCMS']->getThemes();
        $themeValue = null;
        if (is_object($themes) && isset($themes->{$themeElement})) {
          $themeValue = $themes->{$themeElement};
        }
        else if (is_array($themes) && isset($themes[$themeElement])) {
          $themeValue = $themes[$themeElement];
        }
        // the site's own theme (custom/, not in the registry) is valid as
        // long as it stays the theme: saving the rest of Appearance keeps it
        // as it is
        $keepsOwnTheme = is_null($themeValue) &&
          isset($site->manifest->metadata->theme->element) &&
          $site->manifest->metadata->theme->element === $themeElement;
        if (!$keepsOwnTheme) {
          if (is_null($themeValue)) {
            return array(
              '__failed' => array(
                'status' => 400,
                'message' => 'invalid theme element',
              )
            );
          }
          // the design system is the site's choice, not the theme's: keep it
          // when the theme changes (haxtheweb/issues#3350)
          $keptDesignSystem = (isset($site->manifest->metadata->theme->designSystem) && is_string($site->manifest->metadata->theme->designSystem))
            ? $site->manifest->metadata->theme->designSystem
            : '';
          // a copy, so edits below never change the shared theme registry entry
          $site->manifest->metadata->theme = json_decode(json_encode($themeValue));
          if ($keptDesignSystem !== '') {
            $site->manifest->metadata->theme->designSystem = $keptDesignSystem;
          }
        }
      }
      // haxtheweb/issues#3350: the design system (color, type, corners,
      // density) chosen separately from the theme (layout). '' / null / 'ddd'
      // mean plain DDD, which is the default, so nothing is stored.
      if (array_key_exists('manifest-metadata-theme-designSystem', $themeParams)) {
        $designSystem = $this->normalizeDesignSystem(
          $themeParams['manifest-metadata-theme-designSystem']
        );
        if ($designSystem === false) {
          return array(
            '__failed' => array(
              'status' => 400,
              'message' => 'invalid design system value',
            )
          );
        }
        if ($designSystem === '') {
          unset($site->manifest->metadata->theme->designSystem);
        }
        else {
          $site->manifest->metadata->theme->designSystem = $designSystem;
        }
      }

      if (!isset($site->manifest->metadata->theme->variables) || !is_object($site->manifest->metadata->theme->variables)) {
        $site->manifest->metadata->theme->variables = new stdClass();
      }

      if (array_key_exists('manifest-metadata-theme-variables-image', $themeParams)) {
        $imageValue = $themeParams['manifest-metadata-theme-variables-image'];
        if (!is_null($imageValue) && !is_string($imageValue)) {
          return array(
            '__failed' => array(
              'status' => 400,
              'message' => 'invalid image value',
            )
          );
        }
        $site->manifest->metadata->theme->variables->image = SanitizeContent::sanitizeURLValue(
          SanitizeContent::sanitizeURLChars($imageValue),
          ''
        );
      }
      if (array_key_exists('manifest-metadata-theme-variables-imageAlt', $themeParams)) {
        $imageAltValue = $themeParams['manifest-metadata-theme-variables-imageAlt'];
        if (!is_null($imageAltValue) && !is_string($imageAltValue)) {
          return array(
            '__failed' => array(
              'status' => 400,
              'message' => 'invalid imageAlt value',
            )
          );
        }
        // plain text, not entity-encoded: themes escape it when they draw it, so an encoded & would be read out as "&amp;"
        $site->manifest->metadata->theme->variables->imageAlt = trim(strip_tags((string) $imageAltValue));
      }
      if (array_key_exists('manifest-metadata-theme-variables-imageLink', $themeParams)) {
        $imageLinkValue = $themeParams['manifest-metadata-theme-variables-imageLink'];
        if (!is_null($imageLinkValue) && !is_string($imageLinkValue)) {
          return array(
            '__failed' => array(
              'status' => 400,
              'message' => 'invalid imageLink value',
            )
          );
        }
        $site->manifest->metadata->theme->variables->imageLink = SanitizeContent::sanitizeURLValue(
          SanitizeContent::sanitizeURLChars($imageLinkValue),
          ''
        );
      }
      if (array_key_exists('manifest-metadata-theme-variables-cssVariable', $themeParams)) {
        $cssVariableValue = $themeParams['manifest-metadata-theme-variables-cssVariable'];
        if (is_null($cssVariableValue) || (is_string($cssVariableValue) && trim($cssVariableValue) === '')) {
          if (isset($site->manifest->metadata->theme->variables->cssVariable)) {
            unset($site->manifest->metadata->theme->variables->cssVariable);
          }
        }
        else {
          $cssVariable = $this->normalizeAppearanceCssVariable($cssVariableValue);
          if ($cssVariable === false) {
            return array(
              '__failed' => array(
                'status' => 400,
                'message' => 'invalid cssVariable value',
              )
            );
          }
          $site->manifest->metadata->theme->variables->cssVariable =
            '--simple-colors-default-theme-' . $cssVariable . '-7';
        }
      }
      if (array_key_exists('manifest-metadata-theme-variables-palette', $themeParams)) {
        $paletteValue = $themeParams['manifest-metadata-theme-variables-palette'];
        if (!is_null($paletteValue) && !is_string($paletteValue)) {
          return array(
            '__failed' => array(
              'status' => 400,
              'message' => 'invalid palette value',
            )
          );
        }
        if (is_null($paletteValue)) {
          if (isset($site->manifest->metadata->theme->variables->palette)) {
            unset($site->manifest->metadata->theme->variables->palette);
          }
        }
        else {
          $palette = SanitizeContent::sanitizeSettingText($paletteValue);
          if (!is_string($palette)) {
            return array(
              '__failed' => array(
                'status' => 400,
                'message' => 'invalid palette value',
              )
            );
          }
          $palette = strtolower(trim($palette));
          if ($palette === '') {
            if (isset($site->manifest->metadata->theme->variables->palette)) {
              unset($site->manifest->metadata->theme->variables->palette);
            }
          }
          else if (preg_match('/^[a-z0-9-]+$/', $palette) === 1) {
            $site->manifest->metadata->theme->variables->palette = $palette;
          }
          else {
            return array(
              '__failed' => array(
                'status' => 400,
                'message' => 'invalid palette value',
              )
            );
          }
        }
      }
      if (array_key_exists('manifest-metadata-theme-variables-icon', $themeParams)) {
        $iconValue = $themeParams['manifest-metadata-theme-variables-icon'];
        if (!is_null($iconValue) && !is_string($iconValue)) {
          return array(
            '__failed' => array(
              'status' => 400,
              'message' => 'invalid icon value',
            )
          );
        }
        $site->manifest->metadata->theme->variables->icon = SanitizeContent::sanitizeSettingText($iconValue);
      }

      if ($paletteLocked) {
        if (!isset($site->manifest->metadata->theme->variables) || !is_object($site->manifest->metadata->theme->variables)) {
          $site->manifest->metadata->theme->variables = new stdClass();
        }
        if ($lockedPalette === null) {
          unset($site->manifest->metadata->theme->variables->palette);
        } else {
          $site->manifest->metadata->theme->variables->palette = $lockedPalette;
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
      $site->gitCommit('Appearance settings updated');
      $site->rebuildManagedFiles();
      $site->updateAlternateFormats();
      $site->gitCommit('Managed files updated');

      return array(
        'status' => 200,
        'data' => array(
          'saved' => true,
          'appearance' => array(
            'theme' => true,
          )
        )
      );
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
