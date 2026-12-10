<?php
trait OperationsRouteSystemBlocksList {
  private function normalizeEnabledBoolean($value, $defaultValue = false) {
    if (is_bool($value)) {
      return $value;
    }
    if (is_numeric($value)) {
      return intval($value) !== 0;
    }
    if (is_string($value)) {
      $normalized = strtolower(trim($value));
      if (
        $normalized === 'true' ||
        $normalized === '1' ||
        $normalized === 'yes' ||
        $normalized === 'on'
      ) {
        return true;
      }
      if (
        $normalized === 'false' ||
        $normalized === '0' ||
        $normalized === 'no' ||
        $normalized === 'off'
      ) {
        return false;
      }
    }
    return $defaultValue;
  }

  private function resolveEnabledBlocksFilter() {
    if (is_array($this->params) && array_key_exists('enabled', $this->params)) {
      return $this->normalizeEnabledBoolean($this->params['enabled'], true)
        ? 'enabled'
        : 'disabled';
    }
    return 'all';
  }

  private function filterAutoloaderByEnabledState($autoloader, $enabledFilter, $enabledSet) {
    if ($enabledFilter === 'all') {
      return $autoloader;
    }
    $hasEnabledSet = is_array($enabledSet) && count($enabledSet) > 0;
    if (is_array($autoloader)) {
      if (!$hasEnabledSet) {
        return $enabledFilter === 'enabled' ? array() : $autoloader;
      }
      $filtered = array();
      foreach ($autoloader as $item) {
        if (!is_string($item)) {
          continue;
        }
        $isEnabled = isset($enabledSet[strtolower($item)]);
        if ($enabledFilter === 'enabled' && $isEnabled) {
          $filtered[] = $item;
        }
        else if ($enabledFilter === 'disabled' && !$isEnabled) {
          $filtered[] = $item;
        }
      }
      return $filtered;
    }
    if (is_object($autoloader)) {
      $filtered = new stdClass();
      $keys = array_keys((array) $autoloader);
      foreach ($keys as $key) {
        $isEnabled = $hasEnabledSet && isset($enabledSet[strtolower($key)]);
        if (
          ($enabledFilter === 'enabled' && $isEnabled) ||
          ($enabledFilter === 'disabled' && !$isEnabled)
        ) {
          $filtered->{$key} = $autoloader->{$key};
        }
      }
      return $filtered;
    }
    return $autoloader;
  }

  public function systemBlocksList() {
    if (!isset($this->params['user_token']) || !$GLOBALS['HAXCMS']->validateRequestToken($this->params['user_token'], $GLOBALS['HAXCMS']->getActiveUserName())) {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'invalid request token',
        )
      );
    }
    // haxtheweb/issues#2818: every block that can be chosen (config.json's
    // autoloader plus the blocks HAXcms ships) as { tag: import }, and which
    // are on: the saved choice, or config.json's autoloader
    include_once __DIR__ . '/../HAXCMSBlockSettings.php';
    $autoloader = (object) HAXCMSBlockSettings::availableBlocks($GLOBALS['HAXCMS']);
    $enabledBlocks = HAXCMSBlockSettings::effectiveEnabledBlocks($GLOBALS['HAXCMS']);
    $chosen = HAXCMSBlockSettings::readEnabledBlocks($GLOBALS['HAXCMS']) !== null;
    // D24: apply enabled filter (ported from Node systemBlocksList.js)
    $enabledFilter = $this->resolveEnabledBlocksFilter();
    $enabledSet = array_flip($enabledBlocks);
    $filteredAutoloader = $this->filterAutoloaderByEnabledState(
      $autoloader,
      $enabledFilter,
      $enabledSet
    );
    return array(
      'status' => 200,
      'apps' => array(),
      'stax' => array(),
      'autoloader' => $filteredAutoloader,
      'enabledBlocks' => $enabledBlocks,
      'chosen' => $chosen,
    );
  }
}
