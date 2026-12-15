<?php
/**
 * Plugin records on the plugin entity (haxtheweb/issues#3465 Phase 1B; the entity is specified in
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#the-plugin-entity).
 * Mirrors haxcms-nodejs src/lib/plugins/pluginRecords.js.
 *
 * $configDir is HAXcms's system config folder ($HAXCMS->configDirectory, <HAXCMS_ROOT>/_config), the systemConfig
 * of ENTITIES.md.
 *
 * Invariants:
 * - a plugin's record is one config document per plugin machine name: { enabled, version, enabledAt, by, settings }.
 *   The system's is at system scope (<systemConfig>/plugins/<id>.json), a site's at siteData scope
 *   (<systemConfig>/siteData/<site uuid>/plugins/<id>.json). Nothing about which plugins a site uses or how they are
 *   set is written in the site folder, so a clone, commit or static build never carries it;
 * - every read and write goes through ConfigStorage: the folder comes from the one storage resolver, a write is
 *   atomic and runs inside the site or system write lock, and a site id claimed by another site folder reaches no
 *   record (it reads as no record and a write is refused);
 * - enabling or setting one plugin never rewrites another plugin's record;
 * - secret settings are never in a record: they stay in their own 0600 files (secretsFile), the site's under the same
 *   resolved siteData folder;
 * - the deployment's policy (locked, blocked) is not a plugin record: it is <systemConfig>/plugins/plugins.yaml,
 *   which core only reads.
 */
include_once dirname(__FILE__) . '/../EntityRegistry.php';
include_once dirname(__FILE__) . '/../ConfigStorage.php';
include_once dirname(__FILE__) . '/../StorageResolver.php';

class HAXCMSPluginRecords
{
    const ID = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/';

    /**
     * A site as the resolver takes it: its folder and its site.json id. Accepts a HAXCMSSite, or an array with
     * siteDirectory and id.
     * @return array|null
     */
    public static function siteRef($site)
    {
        if (!$site) {
            return null;
        }
        $dir = StorageResolver::siteDirectoryOf($site);
        $id = StorageResolver::siteUuidOf($site);
        return ($dir !== '' && $id !== '') ? array('siteDirectory' => $dir, 'id' => $id) : null;
    }

    /** @var EntityDefinition|null the plugin entity's definition, read-only, built once per request */
    private static $pluginDefinition = null;

    private static function storageFor($configDir, $site)
    {
        // Performance: every plugin record read used to build a whole EntityRegistry (every entity type) just for
        // this one definition; a page view reads a record per enabled plugin.
        if (self::$pluginDefinition === null) {
            $registry = new EntityRegistry();
            self::$pluginDefinition = $registry->getDefinition('plugin');
        }
        $context = array('systemDirectory' => $configDir);
        $ref = self::siteRef($site);
        if ($ref) {
            $context['site'] = $ref;
        }
        return new ConfigStorage(self::$pluginDefinition, $context);
    }

    private static function scopeOf($site)
    {
        return $site ? 'siteData' : 'system';
    }

    /** The record for one plugin, or null. A site id claimed by another folder has no records. */
    public static function read($configDir, $site, $id)
    {
        if (!preg_match(self::ID, (string) $id) || ($site && !self::siteRef($site))) {
            return null;
        }
        try {
            return self::storageFor($configDir, $site)->read((string) $id, array('scope' => self::scopeOf($site)));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Every record in a scope: [id => record]. */
    public static function all($configDir, $site)
    {
        if ($site && !self::siteRef($site)) {
            return array();
        }
        $out = array();
        try {
            $storage = self::storageFor($configDir, $site);
            $options = array('scope' => self::scopeOf($site));
            foreach ($storage->storedKeys($options) as $id) {
                $doc = $storage->read($id, $options);
                if (is_array($doc)) {
                    $out[$id] = $doc;
                }
            }
        } catch (\Throwable $e) {
            return array();
        }
        return $out;
    }

    /** The ids enabled in a scope, sorted. */
    public static function enabledIds($configDir, $site)
    {
        $ids = array();
        foreach (self::all($configDir, $site) as $id => $doc) {
            if (($doc['enabled'] ?? null) === true) {
                $ids[] = (string) $id;
            }
        }
        sort($ids, SORT_STRING);
        return $ids;
    }

    /** A plugin's saved (non-secret) settings in a scope. */
    public static function settingsOf($configDir, $site, $id)
    {
        $doc = self::read($configDir, $site, $id);
        return (is_array($doc) && isset($doc['settings']) && is_array($doc['settings'])) ? $doc['settings'] : array();
    }

    private static function change($configDir, $site, $id, callable $next)
    {
        if (!preg_match(self::ID, (string) $id)) {
            throw new InvalidArgumentException('"' . (string) $id . '" is not a plugin machine name');
        }
        if ($site && !self::siteRef($site)) {
            throw new InvalidArgumentException('a site record needs the site folder and its id');
        }
        return self::storageFor($configDir, $site)->update((string) $id, function ($current) use ($next) {
            return call_user_func($next, is_array($current) ? $current : array());
        }, array('scope' => self::scopeOf($site)));
    }

    /** Record that a plugin was enabled in a scope (its settings are kept). */
    public static function markEnabled($configDir, $site, $id, array $opts = array())
    {
        return self::change($configDir, $site, $id, function ($doc) use ($opts) {
            $doc['enabled'] = true;
            $doc['version'] = (string) ($opts['version'] ?? '');
            $doc['enabledAt'] = gmdate('Y-m-d\TH:i:s.v\Z');
            $doc['by'] = (string) ($opts['by'] ?? '');
            // the enable choices it was turned on with (spec/03, Enable choices), so its disable hooks get them back
            $options = $opts['options'] ?? null;
            if (is_array($options) && $options && !array_is_list($options)) {
                $doc['options'] = $options;
            } else {
                unset($doc['options']);
            }
            return $doc;
        });
    }

    /** The enable choices a plugin was turned on with in a scope, or null. */
    public static function optionsOf($configDir, $site, $id)
    {
        $doc = self::read($configDir, $site, $id);
        $options = is_array($doc) ? ($doc['options'] ?? null) : null;
        return is_array($options) && $options && !array_is_list($options) ? $options : null;
    }

    /**
     * Record that a plugin was disabled in a scope. Its settings stay, so enabling it again finds them; its enable
     * choices go (choosing again means turning it off and on, spec/03).
     */
    public static function markDisabled($configDir, $site, $id)
    {
        return self::change($configDir, $site, $id, function ($doc) {
            $next = array('enabled' => false);
            if (isset($doc['settings']) && is_array($doc['settings'])) {
                $next['settings'] = $doc['settings'];
            }
            return $next;
        });
    }

    /** Save a plugin's non-secret settings (an object) in a scope; an empty object removes them from the record. */
    public static function saveSettings($configDir, $site, $id, $values)
    {
        if (is_object($values)) {
            $values = json_decode(json_encode($values), true);
        }
        if (!is_array($values) || ($values !== array() && array_keys($values) === range(0, count($values) - 1))) {
            throw new InvalidArgumentException('plugin settings are an object');
        }
        return self::change($configDir, $site, $id, function ($doc) use ($values) {
            if ($values) {
                // an empty value list stays an object when written
                $doc['settings'] = $values;
            } else {
                unset($doc['settings']);
            }
            return $doc;
        });
    }

    /** The file a plugin's record is kept in, or null when it cannot be resolved (for a write journal). */
    public static function recordFile($configDir, $site, $id)
    {
        if (!preg_match(self::ID, (string) $id) || ($site && !self::siteRef($site))) {
            return null;
        }
        try {
            return self::storageFor($configDir, $site)->pathFor((string) $id, array('scope' => self::scopeOf($site)));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Where a plugin's secret settings are kept: <systemConfig>/plugins/secrets/<id>.json for the system,
     * <siteData folder>/plugins/<id>.secrets.json for a site, that folder from the storage resolver. Null when the
     * site's private folder cannot be resolved (no id, or the id is claimed by another site folder).
     */
    public static function secretsFile($configDir, $site, $id)
    {
        if (!preg_match(self::ID, (string) $id)) {
            return null;
        }
        if (!$site) {
            return rtrim($configDir, '/') . "/plugins/secrets/$id.json";
        }
        $dir = self::siteDataDirectory($configDir, $site);
        return $dir === null ? null : "$dir/plugins/$id.secrets.json";
    }

    /** A site's private folder for plugin stores (spec/04 siteData scope), from the storage resolver; null when it cannot be resolved. */
    public static function siteDataDirectory($configDir, $site)
    {
        $ref = self::siteRef($site);
        if (!$ref) {
            return null;
        }
        try {
            $resolved = StorageResolver::resolve('siteData', array('site' => $ref, 'systemDirectory' => $configDir));
            return $resolved['directory'];
        } catch (\Throwable $e) {
            return null;
        }
    }
}
