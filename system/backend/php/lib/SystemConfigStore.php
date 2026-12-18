<?php
/**
 * One door for the system config stores (haxtheweb/issues#3467): the
 * settings documents under <systemConfig>/settings/ are config entities,
 * read and written through ConfigStorage, so each one gets the same path
 * from the storage resolver, an atomic write inside the system write lock,
 * and (for secret-config) an owner-only file from its first byte.
 * Kept identical in haxcms-nodejs (src/lib/systemConfigStore.js).
 *
 * Invariants:
 * - the files and their contents stay where and what they were: a store
 *   moved onto this door keeps its file name and document shape;
 * - reads stay lenient: a missing file reads as null, one that does not
 *   parse as an empty array; each service normalizes what it gets as before;
 * - a secret document (apiKeys) is a secret-config entity: written 0600
 *   and never served by an entity route (auth internal, no endpoints).
 */
include_once dirname(__FILE__) . "/EntityRegistry.php";
include_once dirname(__FILE__) . "/ConfigStorage.php";

class SystemConfigStore
{
  /** The system _config folder this HAXcms uses. */
  public static function systemConfigDirectory($haxcms)
  {
    if (
      is_object($haxcms) &&
      isset($haxcms->configDirectory) &&
      is_string($haxcms->configDirectory) &&
      trim($haxcms->configDirectory) !== ''
    ) {
      return rtrim($haxcms->configDirectory, '/');
    }
    return rtrim(getcwd(), '/') . '/_config';
  }

  /**
   * The ConfigStorage for a system config entity type.
   *
   * @param object $haxcms the HAXCMS instance (its configDirectory)
   * @param string $type 'config' or 'secret-config'
   */
  public static function storage($haxcms, $type = 'config')
  {
    $registry = new EntityRegistry();
    return new ConfigStorage($registry->getDefinition($type), array(
      'systemDirectory' => self::systemConfigDirectory($haxcms),
    ));
  }
}
