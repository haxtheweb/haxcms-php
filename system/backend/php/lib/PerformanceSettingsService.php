<?php
/**
 * The performance block of _config/config.json: today the page cache
 * (lib/PageCache.php), which reads the same block before HAXcms loads.
 *
 *   "performance": { "pageCache": { "enabled": true, "storage": "auto" } }
 *
 * enabled: on unless set to false. storage: auto (disk on HAXiam, memory
 * where APCu is loaded, disk otherwise), memory (APCu) or disk.
 * HAXCMS_PAGE_CACHE=off in the environment turns the cache off whatever this
 * says; the read reports that as environmentOff.
 * Mirrors haxcms-nodejs src/lib/performanceSettings.js.
 */
include_once dirname(__FILE__) . '/PageCache.php';
include_once dirname(__FILE__) . '/ConfigStorage.php';

class HAXCMSPerformanceSettingsService
{
  const STORAGE_VALUES = array('auto', 'memory', 'disk');

  public static function getFilePath($haxcms)
  {
    $configDirectory = rtrim(getcwd(), '/') . '/_config';
    if (is_object($haxcms) && isset($haxcms->configDirectory) && is_string($haxcms->configDirectory) && trim($haxcms->configDirectory) !== '') {
      $configDirectory = $haxcms->configDirectory;
    }
    return rtrim($configDirectory, '/') . '/config.json';
  }

  /** The stored block with defaults filled in: array('pageCache' => array('enabled' => bool, 'storage' => string)). */
  public static function normalize($input = array())
  {
    $source = is_object($input) ? json_decode(json_encode($input), true) : $input;
    $pageCache = (is_array($source) && isset($source['pageCache']) && is_array($source['pageCache'])) ? $source['pageCache'] : array();
    return array(
      'pageCache' => array(
        'enabled' => !(array_key_exists('enabled', $pageCache) && $pageCache['enabled'] === false),
        'storage' => (isset($pageCache['storage']) && in_array($pageCache['storage'], self::STORAGE_VALUES, true)) ? $pageCache['storage'] : 'auto',
      ),
    );
  }

  /**
   * Null when the payload is valid, else the reason. A payload carries
   * pageCache with enabled (boolean) and/or storage (auto, memory, disk).
   */
  public static function validationError($payload)
  {
    if (!is_array($payload) || !isset($payload['pageCache']) || !is_array($payload['pageCache'])) {
      return 'Missing performance settings payload';
    }
    $pageCache = $payload['pageCache'];
    if (!array_key_exists('enabled', $pageCache) && !array_key_exists('storage', $pageCache)) {
      return 'Missing performance settings payload';
    }
    if (array_key_exists('enabled', $pageCache) && !is_bool($pageCache['enabled'])) {
      return 'Invalid pageCache.enabled value';
    }
    if (array_key_exists('storage', $pageCache) && !in_array($pageCache['storage'], self::STORAGE_VALUES, true)) {
      return 'Invalid pageCache.storage value';
    }
    return null;
  }

  public static function read($haxcms)
  {
    $file = self::getFilePath($haxcms);
    $config = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    return self::normalize(is_array($config) && isset($config['performance']) ? $config['performance'] : array());
  }

  /** What this server does with the settings: the stored values plus what is in effect. */
  public static function effective($haxcms)
  {
    $stored = self::read($haxcms);
    // the install whose _config holds this config.json (HAXCMS_ROOT on a live server)
    $root = dirname(dirname(self::getFilePath($haxcms)));
    $codeRoot = dirname(__DIR__, 4);
    $env = getenv('HAXCMS_PAGE_CACHE');
    $active = HAXCMSPageCache::settings($root, $codeRoot, $env);
    $stored['pageCache']['active'] = $active['enabled'];
    $stored['pageCache']['activeStorage'] = $active['enabled'] ? $active['storage'] : null;
    $stored['pageCache']['environmentOff'] = is_string($env) && in_array(strtolower(trim($env)), array('off', '0', 'false'), true);
    return $stored;
  }

  /** Writes the block into config.json, keeping every other key. Returns the stored block. */
  public static function write($haxcms, array $payload, $hooks = null)
  {
    $file = self::getFilePath($haxcms);
    if (!is_file($file)) {
      throw new Exception('Unable to locate config.json for performance settings');
    }
    $config = json_decode((string) @file_get_contents($file), true);
    if (!is_array($config)) {
      throw new Exception('Unable to parse config.json for performance settings');
    }
    $current = self::normalize(isset($config['performance']) ? $config['performance'] : array());
    if (array_key_exists('enabled', $payload['pageCache'])) {
      $current['pageCache']['enabled'] = $payload['pageCache']['enabled'];
    }
    if (array_key_exists('storage', $payload['pageCache'])) {
      $current['pageCache']['storage'] = $payload['pageCache']['storage'];
    }
    if ($hooks !== null) {
      $hooks->ask($current, isset($config['performance']) && is_array($config['performance']) ? self::normalize($config['performance']) : null);
    }
    if (!isset($config['performance']) || !is_array($config['performance'])) {
      $config['performance'] = array();
    }
    $config['performance']['pageCache'] = $current['pageCache'];
    $json = json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) {
      throw new Exception('Unable to encode performance settings');
    }
    // atomic: the page cache reads this file on every visitor's request
    ConfigStorage::writeFileAtomic($file, $json . PHP_EOL);
    HAXCMSPageCache::changed(dirname(dirname($file)));
    if ($hooks !== null) {
      $hooks->saved($current);
    }
    return $current;
  }
}
