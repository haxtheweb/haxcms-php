<?php
include_once dirname(__FILE__) . "/SystemConfigStore.php";
class HAXCMSSkeletonSettingsService
{
  /**
   * The picture a skeleton (template, Kit) shows on its card: its own
   * meta.useCaseImage when it supplies one, otherwise the screenshot of the
   * theme it builds the site with (the theme's thumbnail from the registry,
   * or the conventional theme-screenshots path). Same rule in haxcms-nodejs
   * (skeletonImage in src/lib/skeletonSettings.js).
   */
  public static function skeletonImage($themes, $skeleton, $meta)
  {
    if (is_object($meta) && isset($meta->useCaseImage) && is_string($meta->useCaseImage) && trim($meta->useCaseImage) !== '') {
      return trim($meta->useCaseImage);
    }
    $site = (is_object($skeleton) && isset($skeleton->site) && is_object($skeleton->site)) ? $skeleton->site : new stdClass();
    $element = '';
    if (isset($site->theme) && is_string($site->theme)) {
      $element = $site->theme;
    }
    else if (isset($site->theme) && is_object($site->theme) && isset($site->theme->element) && is_string($site->theme->element)) {
      $element = $site->theme->element;
    }
    $element = trim($element);
    // a theme name is a custom element name; anything else is not a path
    if (!preg_match('/^[a-z][a-z0-9-]*$/', $element)) {
      return '';
    }
    $theme = null;
    if (is_array($themes) && isset($themes[$element])) {
      $theme = $themes[$element];
    }
    else if (is_object($themes) && isset($themes->{$element})) {
      $theme = $themes->{$element};
    }
    $thumbnail = '';
    if (is_array($theme) && isset($theme['thumbnail']) && is_string($theme['thumbnail'])) {
      $thumbnail = trim($theme['thumbnail']);
    }
    else if (is_object($theme) && isset($theme->thumbnail) && is_string($theme->thumbnail)) {
      $thumbnail = trim($theme->thumbnail);
    }
    if ($thumbnail !== '') {
      return $thumbnail;
    }
    return '@haxtheweb/haxcms-elements/lib/theme-screenshots/theme-' . $element . '-thumb.jpg';
  }
  public static function normalizeBoolean($value, $defaultValue = true)
  {
    if (is_bool($value)) {
      return $value;
    }
    if (is_int($value) || is_float($value)) {
      return ((float) $value) !== 0.0;
    }
    if (is_string($value)) {
      $normalized = strtolower(trim($value));
      if (
        $normalized === 'false' ||
        $normalized === '0' ||
        $normalized === 'off' ||
        $normalized === 'no' ||
        $normalized === 'disabled'
      ) {
        return false;
      }
      if (
        $normalized === 'true' ||
        $normalized === '1' ||
        $normalized === 'on' ||
        $normalized === 'yes' ||
        $normalized === 'enabled'
      ) {
        return true;
      }
    }
    return $defaultValue ? true : false;
  }

  public static function normalizeMachineName($haxcms, $value = '')
  {
    if (!is_object($haxcms) || !method_exists($haxcms, 'generateMachineName')) {
      return '';
    }
    return $haxcms->generateMachineName((string) $value);
  }

  public static function normalizeMachineNameList($haxcms, $input = array())
  {
    $source = array();
    if (is_array($input)) {
      $source = $input;
    }
    else if (is_object($input)) {
      $source = (array) $input;
    }
    $list = array();
    foreach ($source as $value) {
      $machineName = self::normalizeMachineName($haxcms, $value);
      if ($machineName === '') {
        continue;
      }
      if (!in_array($machineName, $list, true)) {
        $list[] = $machineName;
      }
    }
    return $list;
  }

  public static function normalizeEnabledSkeletonMap($haxcms, $input = array())
  {
    $source = $input;
    if (
      is_object($source) &&
      isset($source->enabledSkeletons)
    ) {
      $source = $source->enabledSkeletons;
    }
    else if (
      is_array($source) &&
      array_key_exists('enabledSkeletons', $source)
    ) {
      $source = $source['enabledSkeletons'];
    }
    $normalized = array();
    if (is_array($source) && array_keys($source) === range(0, count($source) - 1)) {
      $list = self::normalizeMachineNameList($haxcms, $source);
      foreach ($list as $machineName) {
        $normalized[$machineName] = true;
      }
      return $normalized;
    }
    if (is_object($source)) {
      $source = (array) $source;
    }
    if (!is_array($source)) {
      return $normalized;
    }
    foreach ($source as $key => $value) {
      $machineName = self::normalizeMachineName($haxcms, $key);
      if ($machineName === '') {
        continue;
      }
      $normalized[$machineName] = self::normalizeBoolean($value, true);
    }
    return $normalized;
  }

  public static function isSkeletonEnabled($haxcms, $machineName = '', $enabledSkeletons = array())
  {
    $normalizedMachineName = self::normalizeMachineName($haxcms, $machineName);
    if ($normalizedMachineName === '') {
      return true;
    }
    $map = self::normalizeEnabledSkeletonMap($haxcms, $enabledSkeletons);
    if (!array_key_exists($normalizedMachineName, $map)) {
      return true;
    }
    return $map[$normalizedMachineName] !== false;
  }

  public static function applyDetectedSkeletonDefaults($haxcms, $enabledSkeletons = array(), $detectedNames = array())
  {
    $map = self::normalizeEnabledSkeletonMap($haxcms, $enabledSkeletons);
    $names = self::normalizeMachineNameList($haxcms, $detectedNames);
    $changed = false;
    foreach ($names as $machineName) {
      if (!array_key_exists($machineName, $map)) {
        $map[$machineName] = true;
        $changed = true;
      }
    }
    return array(
      'enabledSkeletons' => $map,
      'changed' => $changed,
    );
  }

  public static function getEnabledSkeletonsFilePath($haxcms)
  {
    $defaultConfigDirectory = rtrim(getcwd(), '/') . '/_config';
    $configDirectory = $defaultConfigDirectory;
    if (
      is_object($haxcms) &&
      isset($haxcms->configDirectory) &&
      is_string($haxcms->configDirectory) &&
      trim($haxcms->configDirectory) !== ''
    ) {
      $configDirectory = $haxcms->configDirectory;
    }
    return rtrim($configDirectory, '/') . '/settings/enabledSkeletons.json';
  }

  public static function readEnabledSkeletonMap($haxcms)
  {
    // the enabledSkeletons config entity (haxtheweb/issues#3467); a missing file
    // reads as null and one that does not parse as an empty array, both an
    // empty map
    try {
      $stored = SystemConfigStore::storage($haxcms)->read('enabledSkeletons');
    }
    catch (Exception $e) {
      return array();
    }
    if ($stored === null) {
      return array();
    }
    return self::normalizeEnabledSkeletonMap($haxcms, $stored);
  }


  /**
   * Listing skeletons fills newly detected skeletons into the enabled map and
   * saves it. That save is housekeeping: when the settings folder cannot be
   * written (full disk, read-only or wrongly owned config folder) the list is
   * still answered from the map in memory and the failure is logged, never a
   * 500. The saveEnabledSkeletons route still reports a failed write.
   * Mirrors haxcms-nodejs persistDetectedSkeletonDefaults.
   */
  public static function persistDetectedSkeletonDefaults($haxcms, $enabledSkeletons = array())
  {
    try {
      self::writeEnabledSkeletonMap($haxcms, $enabledSkeletons);
      return true;
    }
    catch (Exception $e) {
      @error_log('HAXcms: could not save ' . self::getEnabledSkeletonsFilePath($haxcms) . ' (' . $e->getMessage() . '); listing skeletons from memory');
      return false;
    }
  }

  public static function writeEnabledSkeletonMap($haxcms, $enabledSkeletons = array(), $hooks = null)
  {
    $normalized = self::normalizeEnabledSkeletonMap($haxcms, $enabledSkeletons);
    ksort($normalized);
    $sorted = array();
    foreach ($normalized as $name => $on) {
      $sorted[$name] = $on !== false;
    }
    // the same file and shape as before, now an atomic write inside the
    // system write lock (haxtheweb/issues#3467); an empty map stays a JSON
    // object
    $next = array('enabledSkeletons' => count($sorted) === 0 ? new stdClass() : $sorted);
    SystemConfigStore::storage($haxcms)->update('enabledSkeletons', function ($existing) use ($next, $hooks) {
      if ($hooks !== null) {
        $hooks->ask($next, $existing);
      }
      return $next;
    });
    if ($hooks !== null) {
      $hooks->saved($next);
    }
    return $sorted;
  }

}
