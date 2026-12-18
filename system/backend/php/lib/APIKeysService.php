<?php
include_once dirname(__FILE__) . "/SystemConfigStore.php";
class HAXCMSAPIKeysService
{
  // the secret-config key whose document is settings/apiKeys.json
  const API_KEYS_KEY = 'api';

  const SUPPORTED_PROVIDERS = array(
    'youtube',
    'vimeo',
    'giphy',
    'unsplash',
    'flickr',
    'anthropic',
  );

  public static function getSupportedProviders()
  {
    return self::SUPPORTED_PROVIDERS;
  }

  private static function normalizeAPIKeyValue($value)
  {
    if (is_string($value)) {
      return trim($value);
    }
    if (is_null($value)) {
      return '';
    }
    return trim(strval($value));
  }

  public static function normalizeAPIKeys($input = array())
  {
    $source = array();
    if (is_object($input)) {
      $source = (array) $input;
    }
    else if (is_array($input)) {
      $source = $input;
    }
    $normalized = array();
    $providers = self::getSupportedProviders();
    foreach ($providers as $provider) {
      if (array_key_exists($provider, $source)) {
        $normalized[$provider] = self::normalizeAPIKeyValue($source[$provider]);
      }
      else {
        $normalized[$provider] = '';
      }
    }
    return $normalized;
  }

  public static function hasSupportedAPIKeyPayload($input = array())
  {
    $source = array();
    if (is_object($input)) {
      $source = (array) $input;
    }
    else if (is_array($input)) {
      $source = $input;
    }
    $providers = self::getSupportedProviders();
    foreach ($providers as $provider) {
      if (array_key_exists($provider, $source)) {
        return true;
      }
    }
    return false;
  }

  public static function getAPIKeysFilePath($haxcms)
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
    return rtrim($configDirectory, '/') . '/settings/apiKeys.json';
  }

  public static function readAPIKeys($haxcms)
  {
    // the apiKeys secret-config entity (haxtheweb/issues#3467): a missing
    // file reads as null and one that does not parse as an empty array
    try {
      $existing = SystemConfigStore::storage($haxcms, 'secret-config')->read(self::API_KEYS_KEY);
    }
    catch (Exception $e) {
      $existing = null;
    }
    return self::normalizeAPIKeys($existing === null ? array() : $existing);
  }


  public static function readConfigAPIKeys($haxcms)
  {
    if (
      !is_object($haxcms) ||
      !isset($haxcms->config) ||
      !is_object($haxcms->config) ||
      !isset($haxcms->config->appStore) ||
      !is_object($haxcms->config->appStore) ||
      !isset($haxcms->config->appStore->apiKeys)
    ) {
      return self::normalizeAPIKeys(array());
    }
    return self::normalizeAPIKeys($haxcms->config->appStore->apiKeys);
  }

  public static function readEffectiveAPIKeys($haxcms)
  {
    $configAPIKeys = self::readConfigAPIKeys($haxcms);
    $filePath = self::getAPIKeysFilePath($haxcms);
    if (!(file_exists($filePath) && is_file($filePath))) {
      return $configAPIKeys;
    }
    $fileAPIKeys = self::readAPIKeys($haxcms);
    $mergedAPIKeys = $configAPIKeys;
    $providers = self::getSupportedProviders();
    foreach ($providers as $provider) {
      if (!array_key_exists($provider, $fileAPIKeys)) {
        continue;
      }
      $value = self::normalizeAPIKeyValue($fileAPIKeys[$provider]);
      if ($value !== '') {
        $mergedAPIKeys[$provider] = $value;
      }
    }
    return self::normalizeAPIKeys($mergedAPIKeys);
  }

  /**
   * Security (SEC-INSTALL): apiKeys.json holds third-party API secrets. It is
   * a secret-config entity, so ConfigStorage writes it atomically and
   * owner-only (0600) from the temp file's first byte, inside the system
   * write lock, and no entity route serves it.
   */
  public static function writeAPIKeys($haxcms, $keys = array())
  {
    $normalized = self::normalizeAPIKeys($keys);
    SystemConfigStore::storage($haxcms, 'secret-config')->write(self::API_KEYS_KEY, $normalized);
    return $normalized;
  }

}
