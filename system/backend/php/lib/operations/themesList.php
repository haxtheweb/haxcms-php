<?php
include_once dirname(__FILE__) . '/../ThemeSettingsService.php';

trait OperationsRouteThemesList
{
  private function includeDisabledThemesRequest()
  {
    $queryFlag = false;
    if (isset($this->params['includeDisabled'])) {
      $queryFlag = HAXCMSThemeSettingsService::normalizeBoolean(
        $this->params['includeDisabled'],
        false
      );
    }
    $bodyFlag = false;
    if (
      isset($this->rawParams) &&
      (is_array($this->rawParams) || is_object($this->rawParams))
    ) {
      $raw = is_object($this->rawParams) ? (array) $this->rawParams : $this->rawParams;
      if (array_key_exists('includeDisabled', $raw)) {
        $bodyFlag = HAXCMSThemeSettingsService::normalizeBoolean(
          $raw['includeDisabled'],
          false
        );
      }
    }
    return ($queryFlag || $bodyFlag) ? true : false;
  }

  private function discoverThemesListItems()
  {
    return HAXCMSThemeSettingsService::discoverThemes($GLOBALS['HAXCMS']);
  }

  /**
   * The theme entity's records (haxtheweb/issues#3055): every visible theme
   * with its enabled flag. Defaults for newly detected themes apply in memory
   * only; this never writes the enabled map.
   */
  public function themeEntityRecords()
  {
    $discovered = $this->discoverThemesListItems();
    $detectedNames = array();
    $visibleNames = array();
    foreach ($discovered as $item) {
      if (isset($item['machineName'])) {
        $detectedNames[] = $item['machineName'];
        if (
          !HAXCMSThemeSettingsService::isThemeHidden($item) &&
          !HAXCMSThemeSettingsService::isThemeTerrible($item, $item['machineName'])
        ) {
          $visibleNames[] = $item['machineName'];
        }
      }
    }
    $withDefaults = HAXCMSThemeSettingsService::reconcileDetectedThemeMap(
      $GLOBALS['HAXCMS'],
      HAXCMSThemeSettingsService::readEnabledThemeMap($GLOBALS['HAXCMS']),
      $detectedNames,
      $visibleNames
    );
    $enabledThemes = isset($withDefaults['enabledThemes']) ? $withDefaults['enabledThemes'] : array();
    $items = array();
    foreach ($discovered as $item) {
      $machineName = isset($item['machineName']) ? $item['machineName'] : '';
      if (
        HAXCMSThemeSettingsService::isThemeHidden($item) ||
        HAXCMSThemeSettingsService::isThemeTerrible($item, $machineName)
      ) {
        continue;
      }
      $enabled = HAXCMSThemeSettingsService::isThemeEnabled($GLOBALS['HAXCMS'], $machineName, $enabledThemes);
      $item['enabled'] = $enabled;
      $item['hidden'] = !$enabled;
      $items[] = $item;
    }
    return $items;
  }

  public function themesList()
  {
    if (
      !isset($this->params['user_token']) ||
      !$GLOBALS['HAXCMS']->validateRequestToken(
        $this->params['user_token'],
        $GLOBALS['HAXCMS']->getActiveUserName()
      )
    ) {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'invalid request token',
        )
      );
    }

    try {
      $includeDisabled = $this->includeDisabledThemesRequest();
      $discovered = $this->discoverThemesListItems();
      $detectedNames = array();
      $visibleNames = array();
      foreach ($discovered as $item) {
        if (isset($item['machineName'])) {
          $machineName = $item['machineName'];
          $detectedNames[] = $machineName;
          if (
            !HAXCMSThemeSettingsService::isThemeHidden($item) &&
            !HAXCMSThemeSettingsService::isThemeTerrible($item, $machineName)
          ) {
            $visibleNames[] = $machineName;
          }
        }
      }
      $enabledThemes = HAXCMSThemeSettingsService::readEnabledThemeMap($GLOBALS['HAXCMS']);
      $withDefaults = HAXCMSThemeSettingsService::reconcileDetectedThemeMap(
        $GLOBALS['HAXCMS'],
        $enabledThemes,
        $detectedNames,
        $visibleNames
      );
      $enabledThemes = isset($withDefaults['enabledThemes'])
        ? $withDefaults['enabledThemes']
        : array();
      if (isset($withDefaults['changed']) && $withDefaults['changed']) {
        HAXCMSThemeSettingsService::persistDetectedThemeDefaults(
          $GLOBALS['HAXCMS'],
          $enabledThemes
        );
      }

      $items = array();
      foreach ($discovered as $item) {
        $machineName = isset($item['machineName']) ? $item['machineName'] : '';
        if (
          HAXCMSThemeSettingsService::isThemeHidden($item) ||
          HAXCMSThemeSettingsService::isThemeTerrible($item, $machineName)
        ) {
          continue;
        }
        $enabled = HAXCMSThemeSettingsService::isThemeEnabled(
          $GLOBALS['HAXCMS'],
          $machineName,
          $enabledThemes
        );
        if (!$includeDisabled && !$enabled) {
          continue;
        }
        $item['enabled'] = $enabled;
        $item['hidden'] = !$enabled;
        $items[] = $item;
      }

      return array(
        'status' => 200,
        'data' => $items,
      );
    }
    catch (Exception $e) {
      return array(
        '__failed' => array(
          'status' => 500,
          'message' => 'Unable to load theme settings',
        )
      );
    }
  }
}
