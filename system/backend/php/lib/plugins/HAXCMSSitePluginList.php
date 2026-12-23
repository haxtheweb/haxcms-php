<?php
/**
 * A site's own plugin list (haxcms-plugins spec/03, "A site's own plugin list";
 * https://github.com/haxtheweb/issues/issues/3535): the ids of the static-capable plugins a site has turned on, in
 * its public _config/plugins/enabled.json (the site-plugins config entity), so a site built from its folder alone
 * runs the plugins its owner turned on. Kept identical in haxcms-nodejs (lib/plugins/sitePluginList.js).
 *
 * Invariants:
 * - only core writes it, through ConfigStorage at site scope (atomic, in the site write lock), and only the ids of
 *   plugins whose manifest says staticCapable: true; nothing about who or when, and no settings;
 * - only a single-site deployment reads it; a shared deployment (self-hosted-multi-site, haxiam-managed) never
 *   does, so importing or cloning a site never turns a plugin on there;
 * - a listed id counts only when it is installed, static-capable and not blocked; anything else, and a list that
 *   can't be read, is skipped with a warning, so a site always builds.
 */
class HAXCMSSitePluginList
{
    const KEY = 'enabled';
    const ID = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/';

    private static function storageFor($site)
    {
        // loaded only when a list is read or written: a page view only asks hasList()
        include_once __DIR__ . '/../EntityRegistry.php';
        include_once __DIR__ . '/../ConfigStorage.php';
        $registry = new EntityRegistry($site);
        return new ConfigStorage($registry->getDefinition('site-plugins'), array(
            'site' => array(
                'siteDirectory' => StorageResolver::siteDirectoryOf($site),
                'id' => StorageResolver::siteUuidOf($site),
            ),
        ));
    }

    /**
     * The deployment reads site lists: a single-site deployment only.
     *
     * Security (SEC-PLUGIN): a site's own list turns plugins on with no record the system keeps, so it is read only
     * where the site is the whole deployment. A server under IAM never reads it, and neither does one whose
     * configured profile is blank or not one this HAXcms knows: getDeploymentProfile() reads those as single-site,
     * and a shared server with a mistyped profile must not start honoring every site's list.
     */
    public static function readsSiteLists()
    {
        $haxcms = $GLOBALS['HAXCMS'] ?? null;
        if (!is_object($haxcms) || !method_exists($haxcms, 'getDeploymentProfile') || $haxcms->getDeploymentProfile() !== 'single-site') {
            return false;
        }
        $config = isset($haxcms->config) && is_object($haxcms->config) ? $haxcms->config : null;
        if ($config === null) {
            return true;
        }
        if (!empty($config->iam)) {
            return false;
        }
        return !isset($config->deploymentProfile) || strtolower((string) $config->deploymentProfile) === 'single-site';
    }

    /**
     * Whether the site has a list a deployment would read here: a single-site deployment and the file is there.
     * A cheap check for the shortcuts that decide whether any plugin could be on (anyOn, HAXCMSPluginRender::mayRun);
     * the engine still decides which listed plugins count.
     */
    public static function hasList($site)
    {
        if (!$site || !isset($site->directory, $site->manifest->metadata->site->name) || !self::readsSiteLists()) {
            return false;
        }
        $dir = rtrim((string) $site->directory, '/') . '/' . $site->manifest->metadata->site->name;
        return is_file($dir . '/_config/plugins/' . self::KEY . '.json');
    }

    /**
     * The ids the site's list names: ['ids' => [...], 'problem' => null|string]. problem says why the list couldn't
     * be used (then ids is empty); a site with no list has neither.
     */
    public static function read($site)
    {
        if (!$site) {
            return ['ids' => [], 'problem' => null];
        }
        try {
            $doc = self::storageFor($site)->read(self::KEY);
        } catch (Throwable $e) {
            return ['ids' => [], 'problem' => 'it could not be read'];
        }
        if ($doc === null) {
            return ['ids' => [], 'problem' => null];
        }
        if ($doc instanceof stdClass) {
            $doc = get_object_vars($doc);
        }
        $enabled = is_array($doc) && isset($doc['enabled']) && is_array($doc['enabled']) ? $doc['enabled'] : null;
        $valid = $enabled !== null && array_is_list($enabled);
        if ($valid) {
            foreach ($enabled as $x) {
                if (!is_string($x) || !preg_match(self::ID, $x)) {
                    $valid = false;
                    break;
                }
            }
        }
        if (!$valid) {
            return ['ids' => [], 'problem' => 'enabled is not a list of plugin ids'];
        }
        $ids = array_values(array_unique($enabled));
        sort($ids, SORT_STRING);
        return ['ids' => $ids, 'problem' => null];
    }

    /** Each installed plugin's manifest by id, the highest tier winning (dirs are lowest tier first). */
    private static function manifestsOf(array $dirs)
    {
        $out = [];
        foreach ($dirs as $d) {
            try {
                $m = \Symfony\Component\Yaml\Yaml::parseFile($d['path'] . '/plugin.yaml');
                if (is_array($m) && isset($m['id']) && is_string($m['id'])) {
                    $out[$m['id']] = $m;
                }
            } catch (Throwable $e) {
                // an unreadable manifest is the engine's to report
            }
        }
        return $out;
    }

    /**
     * What a site's list turns on here: ['enabled' => [...], 'warnings' => [...]]. Nothing unless the deployment
     * is single-site and the site has a list.
     */
    public static function carried($site, array $dirs, array $blocked)
    {
        if (!$site || !self::readsSiteLists()) {
            return ['enabled' => [], 'warnings' => []];
        }
        $list = self::read($site);
        $warnings = [];
        if ($list['problem'] !== null) {
            $warnings[] = "the site's own plugin list was skipped: " . $list['problem'];
            return ['enabled' => [], 'warnings' => $warnings];
        }
        if (!$list['ids']) {
            return ['enabled' => [], 'warnings' => $warnings];
        }
        $manifests = self::manifestsOf($dirs);
        $enabled = [];
        foreach ($list['ids'] as $id) {
            $m = $manifests[$id] ?? null;
            $why = null;
            if (!$m) {
                $why = 'not installed';
            } elseif (($m['staticCapable'] ?? null) !== true) {
                $why = 'not static-capable';
            } elseif (in_array($id, $blocked, true)) {
                $why = 'blocked by deployment config';
            }
            if ($why !== null) {
                $warnings[] = "the site's own plugin list names $id, which is $why";
            } else {
                $enabled[] = $id;
            }
        }
        return ['enabled' => $enabled, 'warnings' => $warnings];
    }

    /**
     * Keep the site's list in step after a plugin is turned on or off for the site. Only static-capable plugins are
     * ever written; turning one off removes it.
     */
    public static function record($site, $manifest, $on)
    {
        if (!$site || !is_array($manifest) || !isset($manifest['id']) || !is_string($manifest['id'])
            || !preg_match(self::ID, $manifest['id'])) {
            return;
        }
        $id = $manifest['id'];
        $listed = $on && ($manifest['staticCapable'] ?? null) === true;
        $current = self::read($site);
        // nothing to change: no list and nothing to add, or already as it should be
        if (!$listed && !in_array($id, $current['ids'], true) && $current['problem'] === null) {
            return;
        }
        self::storageFor($site)->update(self::KEY, function ($doc) use ($id, $listed) {
            if ($doc instanceof stdClass) {
                $doc = get_object_vars($doc);
            }
            $was = is_array($doc) && isset($doc['enabled']) && is_array($doc['enabled']) ? $doc['enabled'] : [];
            $next = [];
            foreach ($was as $x) {
                if (is_string($x) && preg_match(self::ID, $x) && $x !== $id) {
                    $next[$x] = true;
                }
            }
            if ($listed) {
                $next[$id] = true;
            }
            $ids = array_keys($next);
            sort($ids, SORT_STRING);
            return ['enabled' => $ids];
        });
    }
}
