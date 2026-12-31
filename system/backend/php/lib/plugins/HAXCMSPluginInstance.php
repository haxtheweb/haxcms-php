<?php
/**
 * What a HAXiam instance decides about plugins for everyone on it (haxtheweb/issues#3561, haxcms-plugins spec/03):
 * which ones site owners are offered, and settings such as API keys. HAXiam's own config runs right after core starts
 * and sets it once, in _iamConfig/iamConfig.php or /var/IAMCONFIG.php:
 *
 *   $HAXCMS->config->pluginOverrides = array(
 *     'sitePlugins' => array('log', 'nasa', 'youtube'),
 *     'settings' => array('youtube' => array('apiKey' => 'KEY')),
 *   );
 *
 * HAXiam is PHP only, so haxcms-nodejs has no counterpart.
 *
 * Security (SEC-PLUGIN): the rules this file and its callers keep.
 *   - It is read only when config->iam is set. Everywhere else a person's config has no such key.
 *   - It wins over anything in a person's own _config; system settings there are not read at all.
 *   - A value set here is never sent to a browser, written into anyone's _config or a site, or changed by a request.
 *   - A plugin waiting for a setting only the instance can make is not offered, and turning it on is refused.
 */
class HAXCMSPluginInstance
{
    /** what site owners are offered until an instance says otherwise */
    const OFFERED = ['log', 'nasa'];
    const ID = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/D';

    /** Whether this is a HAXiam instance. */
    public static function isInstance()
    {
        $config = $GLOBALS['HAXCMS']->config ?? null;
        return is_object($config) && !empty($config->iam);
    }

    private static function read($key)
    {
        if (!self::isInstance() || !isset($GLOBALS['HAXCMS']->config->pluginOverrides)) {
            return null;
        }
        $given = json_decode((string) json_encode($GLOBALS['HAXCMS']->config->pluginOverrides), true);
        return is_array($given) && is_array($given[$key] ?? null) ? $given[$key] : null;
    }

    /** The instance's sitePlugins list: ids, or a map of id => bool. Null when it has none. */
    public static function sitePlugins()
    {
        $list = self::read('sitePlugins');
        if ($list === null || array_is_list($list)) {
            return $list === null ? null : array_values(array_filter($list, function ($id) {
                return is_string($id) && preg_match(self::ID, $id) === 1;
            }));
        }
        return array_filter($list, 'is_bool');
    }

    /** What the instance set for one plugin. A value left empty is not set. @return array<string, mixed> */
    public static function settingsOf($id)
    {
        $set = (self::read('settings') ?? [])[$id] ?? null;
        return is_array($set) && !($set && array_is_list($set)) ? array_filter($set, function ($v) {
            return $v !== null && $v !== '';
        }) : [];
    }

    /** The settings the instance made, by name only, for the plugins in these folders. Null when this is no instance. */
    public static function settingNames(array $dirs)
    {
        if (!self::isInstance()) {
            return null;
        }
        $out = [];
        foreach ($dirs as $d) {
            $names = array_map('strval', array_keys(self::settingsOf(basename($d['path']))));
            if ($names) {
                $out[basename($d['path'])] = $names;
            }
        }
        return $out;
    }

    /**
     * Whether a plugin waits for a setting that only the instance can make: a required field of a form that is saved
     * for the whole system. Read from the plugin's own form, so no plugin is named here.
     */
    public static function waits($p)
    {
        if (!self::isInstance() || $p->tier === 'site' || ($p->manifest['settingsScope'] ?? 'system') !== 'system') {
            return false;
        }
        foreach ($p->form as $f) {
            $v = $p->settings[$f['property'] ?? ''] ?? null;
            if (!empty($f['required']) && ($v === null || $v === '')) {
                return true;
            }
        }
        return false;
    }

    /** Take the plugins that wait off what an engine offers its site owners. */
    public static function withhold($h)
    {
        foreach (self::isInstance() ? $h->plugins : [] as $p) {
            if ($p->status === 'refused' || !self::waits($p)) {
                continue;
            }
            if (is_array($h->sitePlugins) && array_is_list($h->sitePlugins) && $h->sitePlugins) {
                $h->sitePlugins = array_values(array_diff($h->sitePlugins, [$p->id]));
            } elseif (is_array($h->sitePlugins) && $h->sitePlugins) {
                $h->sitePlugins[$p->id] = false;
            }
        }
    }
}
