<?php
/**
 * DRAFT (plugin platform, haxtheweb/issues#3356; mirrors haxcms-nodejs#138 src/lib/plugins/pluginSystem.js).
 *
 * Finds plugins, keeps one engine (HAXCMSPluginHost) per site for the request, and gives core code three things:
 *   before($site, $type, $record, $previous) / after(...)  fire the entity hooks (and their page.* / manifest.*
 *                                                            aliases) around core's own saves and deletes
 *   rebuild($site, $reason)                                 rebuild.before / rebuild.after after core rewrote
 *                                                            its managed files
 *   host($site, $opts)                                      the engine, for routes and anything else
 *   systemHost($opts)                                       the system engine (no site), for system routes
 * Core never names a plugin here: everything comes from the plugin folders and the deployment's plugin config.
 * HAXCMS_PLUGINS=off turns all of it off (every call is then a no-op).
 *
 *   registry($site, $opts) / enable(...) / disable(...)      what is installed and what is on (spec/03, The plugin
 *                                                            registry)
 *
 * Where plugins come from (spec/03 tiers, spec/13 section 1; the same as haxcms-nodejs):
 *   - optional plugins shipped with HAXcms: the spec package's optional-plugins/ folder (system-optional): installed
 *     without anyone copying files, off until enabled; a <HAXCMS_ROOT>/_plugins/<id>/ copy of the same id outranks it
 *   - core plugins shipped with HAXcms: the spec package's core-plugins/ folder (system-core; required, none today)
 *   - system contrib: <HAXCMS_ROOT>/_plugins/<id>/, plugins an administrator installs
 *   - site:           <site>/_plugins/<id>/
 *   - development and tests: HAXCMS_PLUGIN_DIRS (path list); these are on without being listed
 * What is on: each plugin's record on the plugin entity (HAXCMSPluginRecords): <systemConfig>/plugins/<id>.json for the
 * system, <systemConfig>/siteData/<site uuid>/plugins/<id>.json for one site, never in a site folder; systemConfig is
 * HAXcms's system config folder (configDirOf). The deployment's policy (locked, blocked) is
 * <systemConfig>/plugins/plugins.yaml, which core only reads. A plugin that is installed and not enabled is
 * "available": the engine reads its manifest and loads none of its code.
 */
require_once __DIR__ . '/HAXCMSPluginHost.php';
require_once __DIR__ . '/HAXCMSPluginRecords.php';
require_once __DIR__ . '/HAXCMSPluginInstance.php';
require_once __DIR__ . '/HAXCMSSitePluginList.php';
require_once __DIR__ . '/HAXCMSPluginFiles.php';
require_once __DIR__ . '/HAXCMSPluginLocales.php';
require_once __DIR__ . '/../HAXCMSVisitor.php';

class HAXCMSPluginSystem
{
    /** @var array<string, HAXCMSPluginHost> */
    private static $hosts = [];
    /** @var string|null where HAXcms lives when set by configure(); otherwise HAXCMS_ROOT */
    private static $root = null;
    /** @var string|null the system config folder when set by configure() and it is not <root>/_config */
    private static $configDirectory = null;

    /**
     * Where this backend's HAXcms lives, for a test that sets it up before any request. Cached engines are dropped
     * so the next call reads the new place. Mirrors configure() in haxcms-nodejs lib/plugins/pluginSystem.js.
     */
    public static function configure(array $opts = [])
    {
        self::$root = !empty($opts['root']) ? (string) $opts['root'] : null;
        self::$configDirectory = !empty($opts['configDirectory']) ? (string) $opts['configDirectory'] : null;
        self::reset();
    }

    /** Read plugin folders and registry files again. Mirrors rescan() in haxcms-nodejs. */
    public static function rescan()
    {
        self::reset();
    }

    public static function enabled()
    {
        return getenv('HAXCMS_PLUGINS') !== 'off';
    }

    public static function specRoot()
    {
        $dir = HAXCMSPluginEngine::defaultSpecDir();
        return is_file("$dir/schema/plugin.schema.json") ? $dir : null;
    }

    private static function readJson($file, $fallback)
    {
        if (!is_file($file)) {
            return $fallback;
        }
        $v = json_decode((string) file_get_contents($file), true);
        return is_array($v) ? $v : $fallback;
    }

    private static function listPluginDirs($dir)
    {
        if (!$dir || !is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (scandir($dir) ?: [] as $n) {
            if ($n[0] !== '.' && is_file("$dir/$n/plugin.yaml")) {
                $out[] = "$dir/$n";
            }
        }
        sort($out, SORT_STRING);
        return $out;
    }

    const ID = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/';

    /**
     * HAXcms's system config folder, where plugin records, secrets, system stores and the deployment config live: the
     * folder the rest of HAXcms's config uses ($HAXCMS->configDirectory, <HAXCMS_ROOT>/_config). A root given by the
     * caller or by configure() means <that root>/_config, as tests set it up. Mirrors configDirOf() in haxcms-nodejs.
     */
    public static function configDirOf(array $opts = [])
    {
        if (!empty($opts['root'])) {
            return rtrim((string) $opts['root'], '/') . '/_config';
        }
        if (self::$configDirectory !== null) {
            return self::$configDirectory;
        }
        if (self::$root !== null) {
            return rtrim(self::$root, '/') . '/_config';
        }
        $haxcms = $GLOBALS['HAXCMS'] ?? null;
        if (is_object($haxcms) && isset($haxcms->configDirectory) && is_string($haxcms->configDirectory) && $haxcms->configDirectory !== '') {
            return rtrim($haxcms->configDirectory, '/');
        }
        return rtrim(defined('HAXCMS_ROOT') ? HAXCMS_ROOT : getcwd(), '/') . '/_config';
    }

    // ---- the deployment config (spec/03): locked and blocked, for every site ----
    public static function deploymentFile($configDir)
    {
        return rtrim($configDir, '/') . '/plugins/plugins.yaml';
    }

    private static function idList($v)
    {
        $out = [];
        foreach (is_array($v) ? $v : [] as $x) {
            if (is_string($x) && preg_match(self::ID, $x)) {
                $out[] = $x;
            }
        }
        return $out;
    }

    /** The deployment config, with every list present. A missing or unreadable file locks and blocks nothing. */
    public static function readDeploymentFile($configDir)
    {
        $d = [];
        $file = self::deploymentFile($configDir);
        if (is_file($file)) {
            try {
                $parsed = \Symfony\Component\Yaml\Yaml::parseFile($file);
                $d = is_array($parsed) ? $parsed : [];
            } catch (\Throwable $e) {
                $d = [];
            }
        }
        return [
            'version' => 1,
            'locked' => self::idList($d['locked'] ?? null),
            'blocked' => self::idList($d['blocked'] ?? null),
        ];
    }

    /**
     * The deployment's sitePlugins list (spec/03, Plugins offered to sites): which plugins its site owners are
     * offered, the sitePlugins key of the system config entity, an "enabled list" like enabledThemes. A list is an
     * allow list (ids), a map works like the themes list (id => bool); null offers everything: no file, a file that
     * does not parse or has the wrong shape, an empty map, and any single-site deployment, where the site is the
     * system. Mirrors readSitePlugins in haxcms-nodejs.
     */
    public static function readSitePlugins($configDir)
    {
        if (HAXCMSSitePluginList::readsSiteLists()) {
            return null;
        }
        // a HAXiam instance decides it for everyone, and offers little until it does
        $instance = HAXCMSPluginInstance::sitePlugins();
        if ($instance !== null) {
            return $instance;
        }
        $file = rtrim($configDir, '/') . '/settings/sitePlugins.json';
        if (!is_file($file)) {
            return HAXCMSPluginInstance::isInstance() ? HAXCMSPluginInstance::OFFERED : null;
        }
        // objects stay objects, so an empty map ({}) is told apart from an empty allow list ([])
        $doc = json_decode((string) @file_get_contents($file));
        $list = is_object($doc) && property_exists($doc, 'sitePlugins') ? $doc->sitePlugins : null;
        if (is_array($list)) {
            return self::idList($list);
        }
        if (is_object($list)) {
            $map = [];
            foreach (get_object_vars($list) as $id => $on) {
                if (is_string($id) && preg_match(self::ID, $id) && is_bool($on)) {
                    $map[$id] = $on;
                }
            }
            return count($map) ? $map : null;
        }
        return null;
    }

    /** What the deployment decided for every site: its locks and blocks, and what the system enabled. */
    public static function deploymentConfig(array $opts = [])
    {
        $config = self::configDirOf($opts);
        return self::readDeploymentFile($config) + ['enabled' => HAXCMSPluginRecords::enabledIds($config, null)];
    }

    /**
     * The plugin folders for a site, lowest tier first, and the ids that are on without being listed: plugins from
     * HAXCMS_PLUGIN_DIRS.
     */
    public static function pluginDirsFor($siteDirectory, $root)
    {
        $out = [];
        $dev = [];
        $spec = self::specRoot();
        if ($spec) {
            foreach (self::listPluginDirs("$spec/optional-plugins") as $d) {
                $out[] = ['path' => $d, 'tier' => 'system-optional'];
            }
            foreach (self::listPluginDirs("$spec/core-plugins") as $d) {
                $out[] = ['path' => $d, 'tier' => 'system-core'];
            }
        }
        foreach (self::listPluginDirs(rtrim($root, '/') . '/_plugins') as $d) {
            $out[] = ['path' => $d, 'tier' => 'system-contrib'];
        }
        foreach (array_filter(explode(PATH_SEPARATOR, (string) getenv('HAXCMS_PLUGIN_DIRS'))) as $d) {
            $found = is_file("$d/plugin.yaml") ? [$d] : self::listPluginDirs($d);
            foreach ($found as $x) {
                $out[] = ['path' => $x, 'tier' => 'system-contrib'];
                $dev[] = basename($x);
            }
        }
        if ($siteDirectory) {
            foreach (self::listPluginDirs("$siteDirectory/_plugins") as $d) {
                $out[] = ['path' => $d, 'tier' => 'site'];
            }
        }
        return ['dirs' => $out, 'dev' => $dev];
    }

    /**
     * The ids enabled for a scope: the system's records, that site's own records, locked ones and development folders.
     * $site is a HAXCMSSite or [siteDirectory, id], or null for the system.
     */
    public static function enabledFor($site, $configDir, array $dev)
    {
        $system = self::readDeploymentFile($configDir) + ['enabled' => HAXCMSPluginRecords::enabledIds($configDir, null)];
        $own = $site ? HAXCMSPluginRecords::enabledIds($configDir, $site) : [];
        $ids = array_values(array_unique(array_merge($system['enabled'], $system['locked'], $own, $dev)));
        return [
            'enabled' => array_values(array_diff($ids, $system['blocked'])),
            'locked' => $system['locked'],
            'blocked' => $system['blocked'],
            'system' => $system['enabled'],
            'own' => $own,
        ];
    }

    // ---- core's activity in the log (spec/13 section 7a) ----
    // What core did, at info level, next to the failures it logs: a page, file or site settings saved, created or
    // deleted, an outline or bulk change, a site created, duplicated, archived, restored or exported. Written only where a
    // plugin is listening (the log plugin keeps it when its level is info), named by titles, ids and site names:
    // never page content, user names or absolute paths. haxcms-nodejs writes the same words (pluginSystem.activity).
    const ACTIVITY_PAST = ['create' => 'created', 'update' => 'saved', 'delete' => 'deleted'];
    const ACTIVITY_LABEL_MAX = 80;
    // settings documents, named by the theme or the setting they are for
    const SETTINGS_ACTIVITY = ['theme-settings' => 'Theme settings', 'config' => 'System setting'];

    public static function activityName($value)
    {
        $text = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $value === null ? '' : (is_scalar($value) ? (string) $value : '')));
        if ($text === '') {
            return '(unnamed)';
        }
        return mb_strlen($text) <= self::ACTIVITY_LABEL_MAX ? $text : mb_substr($text, 0, self::ACTIVITY_LABEL_MAX) . '…';
    }

    /** A record as a person knows it: its title and id, or its name. */
    public static function activityLabel($type, $record)
    {
        $r = is_array($record) ? $record : [];
        if ($type === 'site') {
            $meta = isset($r['metadata']['site']) && is_array($r['metadata']['site']) ? $r['metadata']['site'] : [];
            return self::activityName(($meta['name'] ?? null) ?: (($r['title'] ?? null) ?: ($r['id'] ?? null)));
        }
        $title = ($r['title'] ?? null) ?: (($r['name'] ?? null) ?: '');
        $id = isset($r['id']) && is_scalar($r['id']) ? (string) $r['id'] : '';
        if ($title !== '' && $id !== '' && (string) $title !== $id) {
            return self::activityName($title) . ' (' . self::activityName($id) . ')';
        }
        return self::activityName($title !== '' ? $title : $id);
    }

    private static function onSite($site)
    {
        $name = ($site && isset($site->manifest->metadata->site->name)) ? $site->manifest->metadata->site->name : (($site && isset($site->name)) ? $site->name : '');
        return ($name !== '' && is_scalar($name)) ? ' on site ' . self::activityName($name) : '';
    }

    /** The entry a site event writes, or null for an event that writes none. */
    public static function activityEvent($hook, $subject)
    {
        $s = is_array($subject) ? $subject : [];
        switch ($hook) {
            case 'site.after.create':
                return 'Site created: ' . self::activityName($s['name'] ?? null);
            case 'site.after.duplicate':
                return 'Site duplicated: ' . self::activityName($s['source'] ?? null) . ' to ' . self::activityName($s['name'] ?? null);
            case 'site.after.archive':
                return 'Site archived: ' . self::activityName($s['name'] ?? null)
                    . (!empty($s['archivedName']) && $s['archivedName'] !== ($s['name'] ?? null) ? ' (as ' . self::activityName($s['archivedName']) . ')' : '');
            case 'site.after.restore':
                return 'Site restored: ' . self::activityName($s['name'] ?? null);
            case 'site.after.export':
                return 'Site exported: ' . self::activityName($s['name'] ?? null);
        }
        return null;
    }

    // what a bulk change is called in the log, in plain words (never the
    // operation's code name); anything else is a "Bulk change"
    const ACTIVITY_ORIGINS = [
        'saveOutline' => 'Outline saved',
        'createNode' => 'Pages added',
        'normalizeSlugs' => 'Page addresses normalized',
    ];

    /**
     * The entry for one record saved, created or deleted. A file whose path
     * changed was renamed, and says so with both names. Same words as
     * haxcms-nodejs pluginSystem recordActivity.
     */
    public static function recordActivity($type, $op, $record, $previous, $site, $operation = null)
    {
        $r = is_array($record) ? $record : null;
        $p = is_array($previous) ? $previous : null;
        if ($type === 'file' && $op === 'update' && $r !== null && $p !== null) {
            $now = ($r['path'] ?? null) ?: ($r['name'] ?? null);
            $was = ($p['path'] ?? null) ?: ($p['name'] ?? null);
            if ($now && $now !== $was) {
                return 'File renamed: ' . self::activityName($was) . ' → ' . self::activityName($now) . self::onSite($site);
            }
        }
        $label = self::activityLabel($type, $record !== null ? $record : $previous);
        // a site's own settings are about that site: naming it twice says nothing more
        if ($type === 'site') {
            return 'Site settings ' . self::ACTIVITY_PAST[$op] . ': ' . $label;
        }
        $did = self::operationActivity($type, $op, $r, $operation);
        if ($did !== null) {
            return $did . ': ' . $label . self::onSite($site);
        }
        // settings have no create: the first save of one is a save like the next
        if (isset(self::SETTINGS_ACTIVITY[$type])) {
            return self::SETTINGS_ACTIVITY[$type] . ($op === 'delete' ? ' reset: ' : ' saved: ') . $label . self::onSite($site);
        }
        return ucfirst((string) $type) . ' ' . self::ACTIVITY_PAST[$op] . ': ' . $label . self::onSite($site);
    }

    /** What a file operation did, in the log, rather than "File saved". */
    const FILE_OPERATION_ACTIVITY = [
        'rotate-90' => 'File rotated',
        'duplicate' => 'File duplicated',
        'convert-jpg' => 'File converted to JPG',
        'scale' => 'File resized',
        'sepia' => 'File made sepia',
        'black-and-white' => 'File made black and white',
        'compress' => 'File compressed',
        'replace-content' => 'File content replaced',
    ];

    /** The phrase for a page or file operation, or null for a plain save. */
    private static function operationActivity($type, $op, $record, $operation)
    {
        $name = $operation;
        if (!$name && is_array($record) && isset($record['operation']) && is_string($record['operation'])) {
            $name = $record['operation'];
        }
        if (!$name || $op === 'delete') {
            return null;
        }
        if ($type === 'file') {
            return self::FILE_OPERATION_ACTIVITY[$name] ?? null;
        }
        if ($type === 'page') {
            include_once __DIR__ . '/../NodeOperationPhrases.php';
            return NodeOperationPhrases::phrase($name, $record);
        }
        return null;
    }

    /**
     * The entry for a bulk change: what it was, where, and how many of each
     * ("Outline saved on site blog: 2 pages saved, 1 deleted"). $counts is a
     * list of [op, n]. Same words as haxcms-nodejs pluginSystem bulkActivity.
     */
    public static function bulkActivity($type, $origin, array $counts, $site)
    {
        $label = (is_string($origin) && isset(self::ACTIVITY_ORIGINS[$origin])) ? self::ACTIVITY_ORIGINS[$origin] : 'Bulk change';
        $parts = [];
        foreach (array_values($counts) as $i => $entry) {
            list($op, $n) = $entry;
            $parts[] = $i === 0
                ? $n . ' ' . $type . ($n === 1 ? '' : 's') . ' ' . self::ACTIVITY_PAST[$op]
                : $n . ' ' . self::ACTIVITY_PAST[$op];
        }
        return $label . self::onSite($site) . ': ' . ($parts ? implode(', ', $parts) : 'no ' . $type . 's changed');
    }

    private static function activity($h, $text)
    {
        include_once __DIR__ . '/../HAXCMSCoreLog.php';
        $h->log[] = ['level' => 'info', 'plugin' => 'core', 'message' => HAXCMSCoreLog::cleanMessage($text)];
    }

    /**
     * A site that lists a plugin missing or not running here (a site moved between a server and the browser, or a
     * plugin removed since): one warning per plugin in the log (spec/13 section 7a, spec/14), once per engine load.
     * haxcms-nodejs writes the same words (pluginSystem.siteListWarnings). There the engine lives as long as the
     * process; here every request loads one, so $seen, a file, remembers what was written: the same warnings are
     * written again when they change, or on another day.
     */
    public static function siteListWarnings($h, $name, array $own, $seen = null)
    {
        $lines = [];
        $ids = array_values(array_unique(array_map('strval', $own)));
        sort($ids, SORT_STRING);
        foreach ($ids as $id) {
            $p = $h->get($id);
            $state = null;
            if (!$p) {
                $state = 'not installed';
            } elseif ($p->status !== 'active') {
                $state = $p->status ?: 'not active';
            } elseif (is_array($p->limited) && count($p->limited)) {
                $state = 'limited';
            }
            if ($state !== null) {
                $lines[] = 'site ' . $name . ' lists the plugin ' . $id . ', which is ' . $state . ' here';
            }
        }
        if (!$lines) {
            return;
        }
        if ($seen !== null) {
            $now = gmdate('Y-m-d') . ' ' . sha1(implode("\n", $lines));
            if (is_file($seen) && @file_get_contents($seen) === $now) {
                return;
            }
            // not writable: the warnings are written each time, as if nothing remembered them
            @file_put_contents($seen, $now, LOCK_EX);
        }
        foreach ($lines as $line) {
            $h->log[] = ['level' => 'warn', 'plugin' => 'core', 'message' => $line];
        }
    }

    /** Where siteListWarnings remembers what it wrote for the site in $dir; null without a cache directory. */
    private static function siteListSeen($dir)
    {
        $config = isset($GLOBALS['HAXCMS']) ? (string) ($GLOBALS['HAXCMS']->configDirectory ?? '') : '';
        return $config !== '' && is_dir($config . '/cache') ? $config . '/cache/site-list-' . sha1((string) $dir) . '.txt' : null;
    }

    private static function rootOf(array $opts)
    {
        return $opts['root'] ?? (self::$root ?? (defined('HAXCMS_ROOT') ? HAXCMS_ROOT : getcwd()));
    }

    /**
     * Saved settings (spec/13 section 7): the system record's settings, then the site record's (site wins), then the
     * secret fields from their own files (HAXCMSPluginRecords::secretsFile). Records and secrets are all at the system
     * level: nothing is read from a site folder. On HAXiam the system level is the instance's (HAXCMSPluginInstance),
     * not the person's own _config, and wins over the site.
     */
    public static function pluginSettings(array $dirs, $site, $configDir)
    {
        $out = [];
        foreach ($dirs as $d) {
            $id = basename($d['path']);
            if (!preg_match(self::ID, $id)) {
                continue;
            }
            $instance = HAXCMSPluginInstance::isInstance();
            $system = $instance ? [] : HAXCMSPluginRecords::settingsOf($configDir, null, $id);
            $local = $site ? HAXCMSPluginRecords::settingsOf($configDir, $site, $id) : [];
            $secrets = $instance ? [] : self::readJson((string) HAXCMSPluginRecords::secretsFile($configDir, null, $id), []);
            $siteSecretsFile = $site ? HAXCMSPluginRecords::secretsFile($configDir, $site, $id) : null;
            $siteSecrets = $siteSecretsFile ? self::readJson($siteSecretsFile, []) : [];
            $all = array_merge($system, $local, $secrets, $siteSecrets, HAXCMSPluginInstance::settingsOf($id));
            if ($all) {
                $out[$id] = $all;
            }
        }
        return $out;
    }

    /**
     * Whether any plugin is on for a site (or the system), without building the engine: development folders, or an
     * enabled id from the deployment config and the records. The record folders are looked at first, so a HAXcms with
     * no plugin records answers from two directory reads. PHP builds the engine per request, so read paths that only
     * matter when a plugin is on (a page view) ask this before host().
     */
    public static function anyOn($site, array $opts = [])
    {
        if (trim((string) getenv('HAXCMS_PLUGIN_DIRS')) !== '') {
            return true;
        }
        $config = self::configDirOf($opts);
        $id = ($site && isset($site->manifest->id)) ? (string) $site->manifest->id : '';
        // a site's records are in <systemConfig>/siteData/<site uuid>/plugins/ (StorageResolver, siteData scope)
        $siteRecords = $id !== '' && strpbrk($id, '/\\*?[') === false && glob("$config/siteData/$id/plugins/*.json");
        // a single-site deployment also runs what the site's own list names (spec/03); the engine decides which count
        if (HAXCMSSitePluginList::hasList($site)) {
            return true;
        }
        if (!is_file(self::deploymentFile($config)) && !glob("$config/plugins/*.json") && !$siteRecords) {
            return false;
        }
        $siteRef = ($site && isset($site->directory, $site->manifest->metadata->site->name)) ? ['siteDirectory' => self::siteDirectory($site), 'id' => $id] : null;
        return count(self::enabledFor($siteRef, $config, [])['enabled']) > 0;
    }

    /**
     * The engine for a core hook point, or null when no plugin is on for the site (or, with no site, the system):
     * then nothing could listen, so no engine is built and no manifest is read. PHP builds the engine per request and
     * a page view or save passes several hook points, so they ask this instead of host() / systemHost().
     * @return HAXCMSPluginHost|null
     */
    private static function hookHost($site, array $opts = [])
    {
        if (!self::enabled() || !self::anyOn(($site && isset($site->manifest)) ? $site : null, $opts)) {
            return null;
        }
        return ($site && isset($site->manifest)) ? self::host($site, $opts) : self::systemHost($opts);
    }

    public static function siteDirectory($site)
    {
        return rtrim($site->directory, '/') . '/' . $site->manifest->metadata->site->name;
    }

    /** The signed-in user as plugins see it (limited fields; spec/08), or null for a visitor. */
    public static function userRecord($userName)
    {
        if (!is_string($userName) || $userName === '') {
            return null;
        }
        return ['id' => $userName, 'name' => $userName, 'displayName' => $userName, 'roles' => ['admin'], 'avatar' => null];
    }

    /** The signed-in user of this request as plugins see it, or null: for routes that are not Operations methods. */
    public static function activeUser()
    {
        $haxcms = $GLOBALS['HAXCMS'] ?? null;
        if (!is_object($haxcms) || !method_exists($haxcms, 'getActiveUserName')) {
            return null;
        }
        return self::userRecord($haxcms->getActiveUserName());
    }

    /**
     * The plugin engine for a site (cached for this request). $opts: root (HAXCMS_ROOT), user (a user record or null).
     * @return HAXCMSPluginHost|null
     */
    public static function host($site, array $opts = [])
    {
        // a site with no folder of its own is not one plugins can be loaded for
        if (!self::enabled() || !$site || !isset($site->manifest) || !isset($site->directory) || !isset($site->manifest->metadata->site->name) || !self::specRoot()) {
            return null;
        }
        $dir = self::siteDirectory($site);
        $root = $opts['root'] ?? (self::$root ?? (defined('HAXCMS_ROOT') ? HAXCMS_ROOT : getcwd()));
        $config = self::configDirOf($opts);
        $h = self::$hosts[$dir] ?? null;
        if (!$h) {
            $version = '0.0.0';
            if (isset($GLOBALS['HAXCMS']) && method_exists($GLOBALS['HAXCMS'], 'getHAXCMSVersion')) {
                $version = (string) $GLOBALS['HAXCMS']->getHAXCMSVersion();
            }
            $found = self::pluginDirsFor($dir, $root);
            $h = new HAXCMSPluginHost([
                'manifest' => $site->manifest,
                'siteDirectory' => $dir,
                'root' => $root,
                'configDir' => $config,
                'version' => $version,
                'user' => $opts['user'] ?? null,
                'liveNetwork' => true,
                'liveExec' => true,
                'mail' => self::mailService(),
                'instanceSettings' => HAXCMSPluginInstance::settingNames($found['dirs']),
                'hydrate' => false,
            ]);
            $siteRef = ['siteDirectory' => $dir, 'id' => (string) ($site->manifest->id ?? '')];
            $on = self::enabledFor($siteRef, $config, $found['dev']);
            // a single-site deployment also runs what the site's own list names (spec/03, "A site's own plugin
            // list"); a shared one never reads it
            $carried = HAXCMSSitePluginList::carried($site, $found['dirs'], $on['blocked']);
            $h->load($found['dirs'], [
                'enabled' => array_values(array_unique(array_merge($on['enabled'], $carried['enabled']))),
                'blocked' => $on['blocked'],
                'required' => $on['locked'],
                'settings' => self::pluginSettings($found['dirs'], $siteRef, $config),
                // which plugins site owners are offered; the engine refuses a site enable of one it leaves out
                'sitePlugins' => self::readSitePlugins($config),
                // what this deployment does not have though its target does (spec/14): no fresh sign-in check on
                // HAXiam, so a plugin that needs one cannot be turned on here
                'lacks' => self::deploymentLacks(),
            ]);
            HAXCMSPluginInstance::withhold($h);
            self::siteListWarnings($h, (string) $site->manifest->metadata->site->name, $on['own'], self::siteListSeen($dir));
            foreach ($carried['warnings'] as $text) {
                // a log entry, not an API message: it is never sent to a client
                $h->log[] = ['level' => 'warn', 'plugin' => 'core', 'message' => $text];
            }
            self::$hosts[$dir] = $h;
        }
        // core reloads the site during a request; keep the engine's view of site.json and pages current. The
        // records are read only when a plugin is active: with none, nothing listens and nothing is read
        $h->manifest = $site->manifest;
        if ($h->hasActive() || !empty($opts['hydrate'])) {
            $h->hydrate();
        }
        if (array_key_exists('user', $opts)) {
            $h->user = $opts['user'];
        }
        $h->knowsVisitors = HAXCMSVisitor::known($GLOBALS['HAXCMS'] ?? null, $site);
        return $h;
    }

    /**
     * The system engine (cached for this request): HAXcms-wide plugins with no site, for system-scope operations,
     * the plugin list and dashboard contributions (spec/13 section 8b). Site-tier plugins are not part of it.
     * @return HAXCMSPluginHost|null
     */
    public static function systemHost(array $opts = [])
    {
        if (!self::enabled() || !self::specRoot()) {
            return null;
        }
        $root = $opts['root'] ?? (self::$root ?? (defined('HAXCMS_ROOT') ? HAXCMS_ROOT : getcwd()));
        $config = self::configDirOf($opts);
        $key = "\0system:$root";
        $h = self::$hosts[$key] ?? null;
        if (!$h) {
            $version = '0.0.0';
            if (isset($GLOBALS['HAXCMS']) && method_exists($GLOBALS['HAXCMS'], 'getHAXCMSVersion')) {
                $version = (string) $GLOBALS['HAXCMS']->getHAXCMSVersion();
            }
            $found = self::pluginDirsFor(null, $root);
            $on = self::enabledFor(null, $config, $found['dev']);
            $h = new HAXCMSPluginHost([
                'manifest' => null,
                'root' => $root,
                'configDir' => $config,
                'version' => $version,
                'user' => $opts['user'] ?? null,
                'liveNetwork' => true,
                'liveExec' => true,
                'mail' => self::mailService(),
                'instanceSettings' => HAXCMSPluginInstance::settingNames($found['dirs']),
                // ctx->sites (spec/13 section 4a): this HAXcms's sites, as the user can open them
                'sites' => [
                    function ($user, $name) use ($root) {
                        require_once __DIR__ . '/HAXCMSPluginSites.php';
                        $haxcms = $GLOBALS['HAXCMS'] ?? null;
                        return is_object($haxcms) ? HAXCMSPluginSites::openableSites($haxcms, $user, $name, $root) : [];
                    },
                    function ($site, $item) {
                        return HAXCMSPluginSites::siteContent($site, $item);
                    },
                ],
            ]);
            $h->load($found['dirs'], [
                'enabled' => $on['enabled'],
                'blocked' => $on['blocked'],
                'required' => $on['locked'],
                'settings' => self::pluginSettings($found['dirs'], null, $config),
                // the system list says, per plugin, whether sites are offered it (spec/03)
                'sitePlugins' => self::readSitePlugins($config),
                'lacks' => self::deploymentLacks(),
            ]);
            HAXCMSPluginInstance::withhold($h);
            self::$hosts[$key] = $h;
        }
        if (array_key_exists('user', $opts)) {
            $h->user = $opts['user'];
        }
        return $h;
    }

    /** The HAXcms folder plugins are looked for in. */
    public static function haxRoot(array $opts = [])
    {
        return rtrim((string) self::rootOf($opts), '/');
    }

    /**
     * Reads which scheduled jobs are on (spec/06, Scheduled jobs), for the scheduler (HAXCMSScheduler), without
     * building an engine for each site: the enabled ids and those plugins' manifests. What it returns is called with
     * a site ([siteDirectory, id]) for its site-scope jobs, or null for the system-scope ones. A manifest is read once.
     * @return callable
     */
    public static function scheduleReader(array $opts = [])
    {
        if (!self::enabled()) {
            return function () {
                return [];
            };
        }
        $root = self::haxRoot($opts);
        $config = self::configDirOf($opts);
        $manifests = [];
        $schedulesAt = function ($dir) use (&$manifests) {
            if (!isset($manifests[$dir])) {
                try {
                    $m = \Symfony\Component\Yaml\Yaml::parseFile("$dir/plugin.yaml");
                } catch (\Throwable $e) {
                    $m = null;
                }
                $manifests[$dir] = is_array($m) && isset($m['schedules']) && is_array($m['schedules']) ? $m['schedules'] : [];
            }
            return $manifests[$dir];
        };
        $system = self::pluginDirsFor(null, $root);
        return function ($site) use ($root, $config, $system, $schedulesAt) {
            $found = $site ? self::pluginDirsFor($site['siteDirectory'], $root) : $system;
            $on = self::enabledFor($site, $config, $found['dev']);
            $ids = $on['enabled'];
            if ($site) {
                // the site's own list needs its id and folder the way a loaded site has them
                $as = (object) [
                    'directory' => dirname($site['siteDirectory']),
                    'manifest' => (object) ['id' => $site['id'], 'metadata' => (object) ['site' => (object) ['name' => basename($site['siteDirectory'])]]],
                ];
                $ids = array_unique(array_merge($ids, HAXCMSSitePluginList::carried($as, $found['dirs'], $on['blocked'])['enabled']));
            }
            // the last folder is the one that runs: a site's copy wins over the system's
            $dirs = [];
            foreach ($found['dirs'] as $d) {
                $dirs[basename($d['path'])] = $d['path'];
            }
            $out = [];
            foreach ($ids as $id) {
                foreach (isset($dirs[$id]) ? $schedulesAt($dirs[$id]) : [] as $s) {
                    if ((($s['scope'] ?? 'site') === 'system') === !$site) {
                        $out[] = ['plugin' => $id, 'id' => $s['id'], 'cron' => $s['cron'], 'timeout' => $s['timeout'] ?? null, 'dir' => $dirs[$id]];
                    }
                }
            }
            return $out;
        };
    }

    /**
     * What a plugin and its scheduled jobs are called, in a language. A job goes by its title, else by its id.
     * @param string $dir the plugin's folder
     * @return array title, and jobs (id => title)
     */
    public static function scheduleTitles($dir, $lang)
    {
        try {
            $manifest = \Symfony\Component\Yaml\Yaml::parseFile("$dir/plugin.yaml");
        } catch (\Throwable $e) {
            // gone since the jobs were read
            $manifest = null;
        }
        $out = ['title' => '', 'jobs' => []];
        if (!is_array($manifest)) {
            return $out;
        }
        $said = HAXCMSPluginLocales::localize($manifest, 'plugin', HAXCMSPluginLocales::wordsOf($dir, $lang));
        $text = function ($value) {
            return is_string($value) ? $value : '';
        };
        $out['title'] = $text($said['title'] ?? '');
        foreach (is_array($said['schedules'] ?? null) ? $said['schedules'] : [] as $s) {
            $out['jobs'][$s['id']] = $text($s['title'] ?? '');
        }
        return $out;
    }

    /**
     * Run one scheduled job now, in a site or ($site null) the system, with no user (spec/13). $lastRun is what the
     * hooks are told about the time before.
     * @return array|null what the engine answers (status, body), or null when no plugin is on
     */
    public static function runSchedule($site, $pluginId, $jobId, $lastRun = null, array $opts = [])
    {
        $opts['user'] = null;
        $h = $site ? self::host($site, $opts) : self::systemHost($opts);
        if (!$h) {
            return null;
        }
        $h->lastRuns = ["$pluginId:$jobId" => $lastRun];
        try {
            return $h->runSchedule($pluginId, $jobId);
        } finally {
            self::settle($h);
        }
    }

    /** A plugin was turned on or off: the scheduler reads again which jobs there are. */
    private static function schedulesChanged(array $opts)
    {
        include_once __DIR__ . '/../HAXCMSScheduler.php';
        HAXCMSScheduler::changed(self::configDirOf($opts));
    }

    /** Forget cached engines (after plugins are installed, enabled or disabled; between tests). */
    public static function reset()
    {
        self::$hosts = [];
    }

    /**
     * Fire the before hooks for a save core is about to make. Returns ['record', 'veto', 'warnings']: when veto is
     * set core must not write; otherwise it writes record (plugins may have changed it). $opts: delete, user.
     */
    public static function before($site, $type, $record, $previous, array $opts = [])
    {
        $h = self::hookHost($site, $opts);
        if (!$h || !$h->hasActive()) {
            return ['record' => $record, 'veto' => null, 'warnings' => []];
        }
        $delete = !empty($opts['delete']);
        $op = $delete ? 'delete' : ($previous ? 'update' : 'create');
        $r = $h->fire("entity.before.$op", HAXCMSPluginEngine::json($record), ['entity' => $type, 'previous' => HAXCMSPluginEngine::json($previous)]);
        $subject = $r['subject'];
        $warnings = $r['warnings'];
        // fields under metadata.plugins.<id> must be declared by that plugin (spec/04); others are dropped
        if (empty($r['veto']) && !$delete) {
            $warnings = array_merge($warnings, $h->checkPluginMetadata($type, $subject));
        }
        self::settle($h);
        return ['record' => $delete ? $record : $subject, 'veto' => $r['veto'] ?? null, 'warnings' => $warnings];
    }

    /**
     * After core has fired hooks or run an operation: hand what was logged since last time to the plugins that
     * implement log.sink (spec/13). Never fails the operation.
     */
    public static function settle($h)
    {
        if (!$h) {
            return;
        }
        try {
            $h->flushLog();
        } catch (\Throwable $e) {
            error_log('HAXcms plugins: a log sink failed: ' . $e->getMessage());
        }
    }

    /**
     * Write an entry to the log from core: a failure path, a sign-in, anything worth keeping. It reaches whichever
     * plugin implements log.sink, when one is on; with none, nothing happens and nothing is kept. $site null
     * writes to the system log. Returns whether a plugin was there to receive it.
     */
    public static function log($site, $level, $message, array $extra = [])
    {
        if (!self::enabled()) {
            return false;
        }
        try {
            $h = self::hookHost($site, $extra);
            if (!$h || !$h->hasActive()) {
                return false;
            }
            $entry = ['level' => (string) ($level ?: 'info'), 'plugin' => 'core', 'message' => (string) $message];
            if (!empty($extra['scope'])) {
                $entry['scope'] = $extra['scope'];
            }
            $h->log[] = $entry;
            self::settle($h);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Fire the after hooks once core has written (or deleted) the record. */
    public static function after($site, $type, $record, $previous, array $opts = [])
    {
        $h = self::hookHost($site, $opts);
        if (!$h || !$h->hasActive()) {
            return ['warnings' => []];
        }
        $op = !empty($opts['delete']) ? 'delete' : ($previous ? 'update' : 'create');
        $r = $h->fire("entity.after.$op", HAXCMSPluginEngine::json($record), ['entity' => $type, 'previous' => HAXCMSPluginEngine::json($previous)]);
        self::activity($h, self::recordActivity($type, $op, HAXCMSPluginEngine::json($record), HAXCMSPluginEngine::json($previous), $site, $opts['operation'] ?? null));
        self::settle($h);
        return ['warnings' => $r['warnings']];
    }

    /**
     * The before hooks for an operation that changes many records at once (an outline save, a bulk create), as one
     * bulk transaction whose origin names the operation. $changes is a list of ['op', 'record', 'previous']. The
     * first veto stops the rest, and core must then write nothing. What the hooks return is not applied: these
     * operations change structure, and a plugin that changes a page does it on that page's own save.
     */
    public static function beforeMany($site, $type, array $changes, array $opts = [])
    {
        $h = $changes ? self::hookHost($site, $opts) : null;
        if (!$h || !$h->hasActive()) {
            return ['veto' => null, 'warnings' => []];
        }
        $veto = null;
        $warnings = [];
        $h->transaction(function () use ($h, $type, $changes, &$veto, &$warnings) {
            foreach ($changes as $c) {
                $r = $h->fire("entity.before.{$c['op']}", $c['record'], ['entity' => $type, 'previous' => $c['previous'] ?? null]);
                $warnings = array_merge($warnings, $r['warnings'] ?? []);
                if (!empty($r['veto'])) {
                    $veto = $r['veto'];
                    return null;
                }
            }
            return null;
        }, ['bulk' => true, 'origin' => $opts['origin'] ?? 'core']);
        self::settle($h);
        return ['veto' => $veto, 'warnings' => $warnings];
    }

    /**
     * The after hooks for the same changes, once core has written all of them. Inside operation() they join the
     * operation's transaction (one for the whole request); called alone, they open a bulk transaction of their own.
     */
    /**
     * Whether a page's outline fields (title, slug, parent, order and the
     * published / hideInMenu / locked flags) differ between two records.
     * Same as haxcms-nodejs pluginSystem outlineFieldsChanged.
     */
    private static function outlineFieldsChanged($previous, $record)
    {
        $value = function ($v) {
            if ($v === null) {
                return '';
            }
            if (is_bool($v)) {
                return $v ? 'true' : 'false';
            }
            return is_scalar($v) ? (string) $v : json_encode($v);
        };
        $previous = json_decode(json_encode($previous), true);
        $record = json_decode(json_encode($record), true);
        if (!is_array($previous)) {
            return true;
        }
        if (!is_array($record)) {
            $record = [];
        }
        foreach (['title', 'slug', 'parent', 'order'] as $f) {
            if ($value($previous[$f] ?? null) !== $value($record[$f] ?? null)) {
                return true;
            }
        }
        $pm = isset($previous['metadata']) && is_array($previous['metadata']) ? $previous['metadata'] : [];
        $rm = isset($record['metadata']) && is_array($record['metadata']) ? $record['metadata'] : [];
        // no published flag is published (StructureHistory reads it the same)
        $flag = function ($m, $f) {
            $v = array_key_exists($f, $m) ? $m[$f] : null;
            if ($f === 'published') {
                return ($v === false || $v === 'false') ? 'false' : 'true';
            }
            return ($v === true || $v === 'true') ? 'true' : 'false';
        };
        foreach (['published', 'hideInMenu', 'locked'] as $f) {
            if ($flag($pm, $f) !== $flag($rm, $f)) {
                return true;
            }
        }
        return false;
    }

    public static function afterMany($site, $type, array $changes, array $opts = [])
    {
        $h = $changes ? self::hookHost($site, $opts) : null;
        if (!$h || !$h->hasActive()) {
            return ['warnings' => []];
        }
        $warnings = [];
        $h->transaction(function () use ($h, $type, $changes, &$warnings) {
            foreach ($changes as $c) {
                $r = $h->fire("entity.after.{$c['op']}", $c['record'], ['entity' => $type, 'previous' => $c['previous'] ?? null]);
                $warnings = array_merge($warnings, $r['warnings'] ?? []);
            }
            return null;
        }, ['bulk' => true, 'origin' => $opts['origin'] ?? 'core']);
        // an outline save sends every page; only those whose outline fields
        // changed count as saved, so the log matches the save's own "N pages
        // will be updated" (haxtheweb/issues#3508). The hooks above still see
        // them all. Same as haxcms-nodejs pluginSystem.afterMany.
        $counted = array_filter($changes, function ($c) {
            return ($c['op'] ?? null) !== 'update' || self::outlineFieldsChanged($c['previous'] ?? null, $c['record'] ?? null);
        });
        $counts = [];
        foreach (['create', 'update', 'delete'] as $op) {
            $n = count(array_filter($counted, function ($c) use ($op) { return ($c['op'] ?? null) === $op; }));
            if ($n > 0) {
                $counts[] = [$op, $n];
            }
        }
        self::activity($h, self::bulkActivity($type, $opts['origin'] ?? null, $counts, $site));
        self::settle($h);
        return ['warnings' => $warnings];
    }

    /**
     * An event that is not a record save (spec/06): a site about to be created, duplicated, archived, restored or exported,
     * a sign-in or sign-out, a git commit. With $site the site's engine answers (system plugins and that site's
     * own); with null the system engine does. Returns ['veto', 'warnings']: when veto is set on a before hook,
     * core must not go on. What a hook returns is not applied. With no active plugin nothing runs, and a failure
     * in the engine never fails the operation.
     */
    public static function event($site, $hook, $subject, array $opts = [])
    {
        $none = ['veto' => null, 'warnings' => []];
        if (!self::enabled()) {
            return $none;
        }
        try {
            $h = self::hookHost($site, $opts);
            if (!$h || !$h->hasActive()) {
                return $none;
            }
            $r = $h->fire($hook, HAXCMSPluginEngine::json($subject), $opts['extra'] ?? []);
            $said = self::activityEvent($hook, HAXCMSPluginEngine::json($subject));
            if ($said !== null) {
                self::activity($h, $said);
            }
            self::settle($h);
            return ['veto' => $r['veto'] ?? null, 'warnings' => $r['warnings'] ?? []];
        } catch (\Throwable $e) {
            error_log('HAXcms plugins: ' . $hook . ' failed: ' . $e->getMessage());
            return $none;
        }
    }

    /**
     * A site hook whose subscribers may change what core hands them, and core uses what they leave
     * (describe.before, spec/06). With plugins off, no spec, or no active plugin the subject comes back as it went
     * in, and a failure in the engine never fails the caller. Core still checks the result before using it.
     * Mirrors alter() in haxcms-nodejs lib/plugins/pluginSystem.js.
     */
    public static function alter($site, $hook, $subject, array $opts = [])
    {
        // a page view calls this (describe.before): with no plugin on, no engine is built for it
        if (!self::enabled() || !self::anyOn($site, $opts)) {
            return $subject;
        }
        try {
            $h = self::host($site, $opts);
            if (!$h || !$h->hasActive()) {
                return $subject;
            }
            $r = $h->fire($hook, HAXCMSPluginEngine::json($subject), $opts['extra'] ?? []);
            self::settle($h);
            return array_key_exists('subject', $r) ? $r['subject'] : $subject;
        } catch (\Throwable $e) {
            error_log('HAXcms plugins: ' . $hook . ' failed: ' . $e->getMessage());
            return $subject;
        }
    }

    /**
     * Fire a system-scope hook core defines (the bell, What's New) and answer the subject the subscribers leave.
     * With plugins off, no spec, or no plugin active, the subject comes back as it went in. $opts['check'] is
     * core's own check of each subscriber's return: (value, pluginId, subjectSoFar) => value to keep or null
     * (spec/13 section 6). Mirrors fire() in haxcms-nodejs lib/plugins/pluginSystem.js.
     */
    public static function fire($name, $subject, array $opts = [])
    {
        if (!self::enabled()) {
            return $subject;
        }
        try {
            $hostOpts = [];
            if (isset($opts['root'])) {
                $hostOpts['root'] = $opts['root'];
            }
            if (array_key_exists('user', $opts)) {
                $hostOpts['user'] = $opts['user'];
            }
            $h = self::hookHost(null, $hostOpts);
            if (!$h || !$h->hasActive()) {
                return $subject;
            }
            $fireOpts = [];
            if (isset($opts['check']) && is_callable($opts['check'])) {
                $fireOpts['check'] = $opts['check'];
            }
            $r = $h->fire($name, HAXCMSPluginEngine::json($subject), $fireOpts);
            self::settle($h);
            return array_key_exists('subject', $r) ? $r['subject'] : $subject;
        } catch (\Throwable $e) {
            error_log('HAXcms plugins: ' . $name . ' failed: ' . $e->getMessage());
            return $subject;
        }
    }

    /** The site summary the site lifecycle hooks carry: id, name, title, path, theme, owner. */
    public static function siteSummary($site, array $extra = [])
    {
        $m = ($site && isset($site->manifest)) ? $site->manifest : null;
        $meta = ($m && isset($m->metadata)) ? $m->metadata : null;
        return array_merge([
            'id' => $m->id ?? null,
            'name' => $meta->site->name ?? ($site->name ?? null),
            'title' => $m->title ?? null,
            'path' => ($site && $meta && isset($meta->site->name) && isset($site->directory)) ? self::siteDirectory($site) : null,
            'theme' => $meta->theme->element ?? null,
            'owner' => $meta->author->name ?? (isset($m->author) && is_string($m->author) ? $m->author : null),
        ], $extra);
    }

    /** The site record the manifest hooks carry: what site.json says about the site itself, without its pages. */
    public static function siteRecord($site)
    {
        $m = ($site && isset($site->manifest)) ? $site->manifest : new \stdClass();
        return [
            'id' => $m->id ?? null,
            'title' => $m->title ?? null,
            'description' => $m->description ?? null,
            'metadata' => json_decode(json_encode(isset($m->metadata) && $m->metadata ? $m->metadata : new \stdClass()), true),
        ];
    }

    /**
     * For a core operation that has changed $site->manifest in memory and is about to write site.json (a settings
     * screen, a slug clean-up): the manifest before hooks, with the stored site as ctx.previous, so a theme change
     * made anywhere fires theme.before.change. $opts['stored'] is a callable that loads the site as it is on
     * disk; it is called only when a plugin is listening. Returns ['veto', 'state']: on a veto core must not
     * write; otherwise it writes and then calls siteSaved($site, $state). As in saveManifest, the only thing taken
     * from what the hooks return is the plugins' own metadata.plugins fields.
     */
    public static function siteSave($site, array $opts = [])
    {
        $idle = ['veto' => null, 'state' => null];
        if (!self::enabled() || !self::listening($site, $opts)) {
            return $idle;
        }
        $stored = isset($opts['stored']) && is_callable($opts['stored']) ? call_user_func($opts['stored']) : null;
        $previous = ($stored && isset($stored->manifest)) ? self::siteRecord($stored) : null;
        $pre = self::before($site, 'site', self::siteRecord($site), $previous, $opts);
        if (!empty($pre['veto'])) {
            return ['veto' => $pre['veto'], 'state' => null];
        }
        if (isset($pre['record']['metadata']['plugins'])) {
            $site->manifest->metadata->plugins = json_decode(json_encode($pre['record']['metadata']['plugins'] ?: new \stdClass()));
        }
        return ['veto' => null, 'state' => ['type' => 'site', 'record' => $pre['record'], 'previous' => $previous, 'opts' => $opts]];
    }

    /**
     * For a core operation other than the page save that is about to write one page (a block edit, a restored
     * revision, a change to a page's details): the page before hooks. Returns ['veto', 'state'] like siteSave.
     * What the hooks return is not applied.
     */
    public static function pageSave($site, $record, $previous, array $opts = [])
    {
        $save = self::recordSave($site, 'page', $record, $previous, $opts);
        return ['veto' => $save['veto'], 'state' => $save['state']];
    }

    /**
     * The before hooks for one record a route is about to write or delete ($opts['delete']), with $site null for a
     * record of the system. Returns ['veto', 'record', 'state']: on a veto core must not write; otherwise it
     * writes, taking from record (what the hooks left) only what spec/06 says core takes for that type, and then
     * calls saved($site, $state, $stored).
     *
     * Only a route a person's save goes through calls this. What core writes on its own (detected themes added to
     * the list, the move of page-based regions, a new site's records from a Kit or an import) fires nothing.
     */
    public static function recordSave($site, $type, $record, $previous, array $opts = [])
    {
        if (!self::enabled() || !self::listening($site, $opts)) {
            return ['veto' => null, 'record' => $record, 'state' => null];
        }
        $record = HAXCMSPluginEngine::json($record);
        $previous = HAXCMSPluginEngine::json($previous);
        $pre = self::before($site, $type, $record, $previous, $opts);
        if (!empty($pre['veto'])) {
            return ['veto' => $pre['veto'], 'record' => $record, 'state' => null];
        }
        return ['veto' => null, 'record' => $pre['record'], 'state' => ['type' => $type, 'record' => $record, 'previous' => $previous, 'opts' => $opts]];
    }

    /** The after hooks for what siteSave, pageSave or recordSave let through, once core has written. Never fails the operation. */
    public static function saved($site, $state, $stored = null)
    {
        if (!$state) {
            return;
        }
        try {
            self::after($site, $state['type'], $stored !== null ? HAXCMSPluginEngine::json($stored) : $state['record'], $state['previous'], $state['opts']);
        } catch (\Throwable $e) {
            error_log('HAXcms plugins: after hooks failed: ' . $e->getMessage());
        }
    }

    /** True when a plugin is active for this site, so an operation can skip building what only hooks would read. */
    /**
     * One core operation that changes many records (the outline save, a bulk site edit, creating pages) as one
     * plugin transaction for the whole request (spec/06): its before hooks, core's writes, then its after hooks, so
     * transaction.after.end fires once, after the files are written. beforeMany, afterMany, before and after called
     * inside $fn join it (host() answers the same engine for the site). $opts: origin, op (the name a trace gives
     * it), user, statusOf (the status the request is answered with, from what $fn returns), caller (the request's
     * X-HAX-Client; read from the request when not given). The site write lock's
     * wait comes from the request layer (SiteWriteLock::$requestWaitedMs). With no plugin active, or plugins off,
     * $fn runs as it always did and nothing else happens. Mirrors pluginSystem.operation in haxcms-nodejs.
     */
    public static function operation($site, array $opts, callable $fn)
    {
        $h = self::enabled() ? self::host($site, $opts) : null;
        if (!$h || !$h->hasActive() || $h->currentTx !== null) {
            return $fn();
        }
        $waited = class_exists('SiteWriteLock', false) ? SiteWriteLock::$requestWaitedMs : null;
        try {
            return $h->transaction(function () use ($fn) {
                return $fn();
            }, [
                'bulk' => true,
                'origin' => $opts['origin'] ?? 'core',
                'op' => $opts['op'] ?? null,
                'lock' => is_int($waited) ? ['waitedMs' => max(0, $waited)] : null,
                'statusOf' => $opts['statusOf'] ?? null,
                // the client the request declared, for a trace only (spec/06, Traces); never read for anything else
                'caller' => array_key_exists('caller', $opts) ? $opts['caller'] : ($_SERVER['HTTP_X_HAX_CLIENT'] ?? null),
                // who the request said drove it (X-HAX-Actor, agent or human); like caller, only ever recorded on a trace
                'actor' => array_key_exists('actor', $opts) ? $opts['actor'] : ($_SERVER['HTTP_X_HAX_ACTOR'] ?? null),
            ]);
        } finally {
            self::settle($h);
        }
    }

    /** The status a core operation answered with: a __failed result's status, else 200 (for operation's statusOf). */
    public static function statusOfResult($result)
    {
        return is_array($result) && isset($result['__failed']['status']) ? (int) $result['__failed']['status'] : 200;
    }

    public static function listening($site, array $opts = [])
    {
        $h = self::hookHost($site, $opts);
        return $h && $h->hasActive();
    }

    /**
     * What an outline save is about to do to each page, from the stored items and the submitted ones: a submitted
     * item marked delete whose page exists is a delete, one whose id is stored is an update, any other is a create.
     */
    public static function outlineChanges($stored, $submitted)
    {
        $byId = [];
        foreach (($stored ?: []) as $it) {
            $it = HAXCMSPluginEngine::json($it);
            if (is_array($it) && isset($it['id'])) {
                $byId[(string) $it['id']] = $it;
            }
        }
        $out = [];
        foreach (($submitted ?: []) as $raw) {
            $raw = HAXCMSPluginEngine::json($raw);
            if (!is_array($raw) || ($raw !== [] && array_is_list($raw))) {
                continue;
            }
            $id = isset($raw['id']) && is_scalar($raw['id']) ? (string) $raw['id'] : null;
            $before = $id !== null && isset($byId[$id]) ? $byId[$id] : null;
            $gone = isset($raw['delete']) && ($raw['delete'] === true || $raw['delete'] === 'true');
            if ($gone) {
                if ($before) {
                    $out[] = ['op' => 'delete', 'record' => $before, 'previous' => null];
                }
                continue;
            }
            unset($raw['delete'], $raw['content'], $raw['contents']);
            $out[] = $before
                ? ['op' => 'update', 'record' => array_merge($before, $raw), 'previous' => $before]
                : ['op' => 'create', 'record' => $raw, 'previous' => null];
        }
        return $out;
    }

    /** rebuild.before / rebuild.after around core's managed-file rewrite. A plugin failure never fails the save. */
    public static function rebuild($site, $reason = 'save', array $opts = [])
    {
        static $running = false;
        if ($running) {
            return null;
        }
        $running = true;
        try {
            $h = self::hookHost($site, $opts);
            if (!$h || !$h->hasActive()) {
                return null;
            }
            $result = $h->rebuild($reason);
            self::settle($h);
            return $result;
        } catch (\Throwable $e) {
            error_log('HAXcms plugins: rebuild failed: ' . $e->getMessage());
            return null;
        } finally {
            $running = false;
        }
    }

    // ---- the registry (spec/03) ----
    /** Sites that enabled a plugin themselves: [pluginId => [site folder names]], from each site's plugin records. */
    public static function sitesUsing($root, $configDir, $sitesDirectory = '_sites')
    {
        $out = [];
        $base = rtrim($root, '/') . '/' . $sitesDirectory;
        if (!is_dir($base)) {
            return $out;
        }
        $names = scandir($base) ?: [];
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            if ($name[0] === '.') {
                continue;
            }
            $manifest = self::readJson("$base/$name/site.json", []);
            if (!isset($manifest['id']) || !is_scalar($manifest['id'])) {
                continue;
            }
            foreach (HAXCMSPluginRecords::enabledIds($configDir, ['siteDirectory' => "$base/$name", 'id' => (string) $manifest['id']]) as $id) {
                $out[$id][] = $name;
            }
        }
        return $out;
    }

    /**
     * The registry for the system ($site null) or for one site: one entry per installed plugin with its status, what
     * it needs from a backend, how it fits each target and what is limited here (spec/03, spec/14).
     */
    public static function registry($site, array $opts = [])
    {
        $root = self::rootOf($opts);
        $h = $site ? self::host($site, $opts) : self::systemHost($opts);
        if (!$h) {
            return [];
        }
        $config = self::configDirOf($opts);
        $system = self::deploymentConfig($opts);
        $own = $site ? HAXCMSPluginRecords::enabledIds($config, $site) : [];
        $using = $site ? [] : self::sitesUsing($root, $config, $opts['sitesDirectory'] ?? '_sites');
        $out = [];
        foreach ($h->registry() as $e) {
            // one that waits for the instance's setting is not shown to someone who can't make it, on or off; its
            // record stays, so it works again when the setting is back
            if ($site && HAXCMSPluginInstance::waits($h->get($e['id']))) {
                continue;
            }
            $e['locked'] = in_array($e['id'], $system['locked'], true);
            $e['blocked'] = in_array($e['id'], $system['blocked'], true);
            $e['scope'] = in_array($e['id'], $system['enabled'], true) ? 'system' : (in_array($e['id'], $own, true) ? 'site' : null);
            // whether this scope saves its settings form, so a screen only offers one it can save (spec/03)
            $p = $h->get($e['id']);
            $e['settingsEditable'] = $e['settingsForm'] === true && self::savesSettingsIn($site, $p ? $p->manifest : [], $opts);
            if (!$site) {
                $e['sites'] = $using[$e['id']] ?? [];
            }
            // what the plugin says about itself, in $opts['lang'] where it has it
            $out[] = HAXCMSPluginLocales::localizeEntry($e, $p ? $p->dir : '', $opts['lang'] ?? '');
        }
        return $out;
    }

    private static function entryOf($site, $id, array $opts)
    {
        foreach (self::registry($site, $opts) as $e) {
            if ($e['id'] === $id) {
                return $e;
            }
        }
        return null;
    }

    /**
     * Enable a plugin for the system ($site null) or for one site. Runs the engine's enable (install hooks on a first
     * enable, plugin.before.enable, requirements) and records it on the plugin entity only when that succeeded.
     * @return array{status: int, body: mixed}
     */
    /**
     * Turn a plugin with everySite on for every site, site by site (spec/03, Every site), the same as
     * `hax plugin enable <id> --all-sites`: each site runs its own lifecycle hooks with its own choices and can turn it
     * off again. Answers with the system registry entry (its sites: where it is on) and siteResults, each site's result. Mirrors haxcms-nodejs enableEverySite.
     */
    private static function enableEverySite($id, $p, array $opts)
    {
        if (($p->manifest['everySite'] ?? null) !== true) {
            return ['status' => 409, 'body' => ['error' => 'this plugin is not turned on site by site']];
        }
        $base = rtrim(self::rootOf($opts), '/') . '/' . ($opts['sitesDirectory'] ?? '_sites');
        $names = is_dir($base) ? (scandir($base) ?: []) : [];
        sort($names, SORT_STRING);
        $siteResults = [];
        foreach ($names as $name) {
            if ($name[0] === '.' || !self::readJson("$base/$name/site.json", null)) {
                continue;
            }
            $site = isset($opts['loadSite']) && is_callable($opts['loadSite'])
                ? call_user_func($opts['loadSite'], $name)
                : (isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS']->loadSite($name) : null);
            if (!$site || !isset($site->manifest)) {
                continue;
            }
            $r = self::enable($site, $id, ['everySite' => false] + $opts);
            $row = ['site' => $name, 'status' => $r['status']];
            if ($r['status'] !== 200 && isset($r['body']['error'])) {
                $row['error'] = $r['body']['error'];
            }
            $siteResults[] = $row;
        }
        $entry = self::entryOf(null, $id, $opts);
        // the entry's sites lists where it is on now; siteResults says how each site's enable went
        return ['status' => 200, 'body' => (is_array($entry) ? $entry : []) + ['siteResults' => $siteResults]];
    }

    /**
     * $opts['options'] are its enable choices (spec/03): checked by the engine (400 when refused), kept on its record
     * and answered back. $opts['everySite'] on a system enable turns it on site by site instead (enableEverySite).
     */
    /** What this deployment does not have though its target provides it (spec/14). */
    public static function deploymentLacks()
    {
        include_once dirname(__FILE__) . '/../HAXCMSReauthentication.php';
        $haxcms = $GLOBALS['HAXCMS'] ?? null;
        // a web request on HAXiam has no fresh sign-in check; the command line is its own target, which has none
        return is_object($haxcms) && \MagicLinkService::isHaxiamDeployment($haxcms) ? ['reauthentication'] : [];
    }

    /**
     * The scope of the fresh sign-in check that turning this plugin on asks for (spec/03, haxtheweb/issues#3505):
     * `<id>.enable` when its manifest says `reauthentication.enable`, otherwise null. The route checks the caller's
     * nonce for it and passes it to enable() as $opts['reauth']; a caller with none (a Kit, an import) leaves the
     * plugin off.
     */
    public static function enableReauthScope($site, $id, array $opts = [])
    {
        if (!is_string($id) || !preg_match(self::ID, $id)) {
            return null;
        }
        $h = $site ? self::host($site, $opts) : self::systemHost($opts);
        $p = $h ? $h->get($id) : null;
        return $p ? HAXCMSPluginEngine::enableReauthOf($p->manifest) : null;
    }

    public static function enable($site, $id, array $opts = [])
    {
        if (!is_string($id) || !preg_match(self::ID, $id)) {
            return ['status' => 404, 'body' => ['error' => 'not installed']];
        }
        $system = self::deploymentConfig($opts);
        if (in_array($id, $system['blocked'], true)) {
            return ['status' => 409, 'body' => ['error' => 'blocked by deployment config']];
        }
        // install and enable hooks may read the site's records, which are not read while nothing is active
        $h = $site ? self::host($site, $opts + ['hydrate' => true]) : self::systemHost($opts);
        $p = $h ? $h->get($id) : null;
        if (!$p) {
            return ['status' => 404, 'body' => ['error' => 'not installed']];
        }
        if (!$site && ($opts['everySite'] ?? false) === true) {
            return self::enableEverySite($id, $p, $opts);
        }
        if ($site && $p->tier !== 'site' && in_array($id, $system['enabled'], true)) {
            // already on for every site: nothing to record for this one
            return ['status' => 200, 'body' => self::entryOf($site, $id, $opts)];
        }
        // already on: nothing runs again, and the choices it was turned on with stay (choosing again is off and on)
        $already = $p->status === 'active' || $p->status === 'inactive';
        $given = $opts['options'] ?? null;
        $r = $already ? ['status' => 200] : $h->enable($id, [
            'options' => is_array($given) && !($given && array_is_list($given)) ? $given : null,
            // the fresh sign-in check the caller proved, when the plugin asks for one (spec/03)
            'reauth' => is_string($opts['reauth'] ?? null) ? $opts['reauth'] : null,
        ]);
        if ($r['status'] !== 200) {
            return $r;
        }
        $options = $already ? HAXCMSPluginRecords::optionsOf(self::configDirOf($opts), $site, $id) : ($r['body']['options'] ?? null);
        HAXCMSPluginRecords::markEnabled(self::configDirOf($opts), $site, $id, [
            'version' => (string) ($p->manifest['version'] ?? ''),
            'by' => (string) ($opts['user']['name'] ?? ''),
            'options' => $options,
        ]);
        if ($site) {
            // a static-capable plugin goes on the site's own list, so the site runs it when it is built from its
            // folder alone (spec/03)
            HAXCMSSitePluginList::record($site, $p->manifest, true);
            // a plugin that writes managed files writes them now, not at the next page save; rebuild() never throws
            if (!$already && in_array('output:managedFiles', $p->manifest['capabilities'] ?? [], true)) {
                self::rebuild($site, 'save', $opts);
            }
        }
        if (!$site) {
            // every site's engine has to see the new system list
            self::reset();
        }
        self::schedulesChanged($opts);
        $entry = self::entryOf($site, $id, $opts);
        return ['status' => 200, 'body' => $options && is_array($entry) ? $entry + ['options' => $options] : $entry];
    }

    /** Disable a plugin for the system or for one site. Refusals come from the engine (required, dependents). */
    public static function disable($site, $id, array $opts = [])
    {
        if (!is_string($id) || !preg_match(self::ID, $id)) {
            return ['status' => 404, 'body' => ['error' => 'not installed']];
        }
        $system = self::deploymentConfig($opts);
        $h = $site ? self::host($site, $opts + ['hydrate' => true]) : self::systemHost($opts);
        $p = $h ? $h->get($id) : null;
        if (!$p) {
            return ['status' => 404, 'body' => ['error' => 'not installed']];
        }
        if (in_array($id, $system['locked'], true)) {
            return ['status' => 409, 'body' => ['error' => 'locked by deployment config']];
        }
        if ($site && in_array($id, $system['enabled'], true)) {
            return ['status' => 409, 'body' => ['error' => 'enabled for the whole system; a site cannot turn it off']];
        }
        // its disable hooks get back the choices it was turned on with, so they can undo what those set up
        $r = $h->disable($id, ['options' => HAXCMSPluginRecords::optionsOf(self::configDirOf($opts), $site, $id)]);
        if ($r['status'] !== 200) {
            return $r;
        }
        HAXCMSPluginRecords::markDisabled(self::configDirOf($opts), $site, $id);
        if ($site) {
            HAXCMSSitePluginList::record($site, $p->manifest, false);
            // what it generated goes with it; its settings and records stay (spec/03)
            HAXCMSPluginFiles::remove(self::siteDirectory($site), $p, $h->plugins);
        }
        self::reset();
        self::schedulesChanged($opts);
        $entry = self::entryOf($site, $id, $opts);
        if (!empty($r['body']['inUse']) && is_array($entry)) {
            $entry['inUse'] = $r['body']['inUse'];
        }
        return ['status' => 200, 'body' => $entry];
    }

    // ---- settings (spec/13 section 7) ----
    /**
     * Whether this site is the whole HAXcms (spec/03, Single-site settings): one site served on its own, with no
     * system screen to keep system settings in, so Site Settings saves them. The config has to say single-site: a
     * config with no profile is an older install, which may serve many sites. Never on HAXiam, where a site owner is
     * not the administrator.
     *
     * Security (haxtheweb/issues#3447): never when the system config folder is inside the site's own folder. That
     * folder is committed and published, and system settings include API keys.
     */
    private static function siteIsSystem($site, array $opts = [])
    {
        $config = $GLOBALS['HAXCMS']->config ?? null;
        if (!$site || !isset($site->directory, $site->manifest->metadata->site->name) || !is_object($config) || !empty($config->iam)) {
            return false;
        }
        if (strtolower((string) ($config->deploymentProfile ?? '')) !== 'single-site') {
            return false;
        }
        $real = function ($p) {
            $r = realpath($p);
            return rtrim(str_replace('\\', '/', $r === false ? $p : $r), '/') . '/';
        };
        return strpos($real(self::configDirOf($opts)), $real(self::siteDirectory($site))) !== 0;
    }

    /**
     * Whether a scope saves a plugin's settings: the system saves system settings, a site its own (settingsScope site
     * or both), and a site that is the whole HAXcms saves both kinds.
     */
    private static function savesSettingsIn($site, $manifest, array $opts = [])
    {
        $scope = $manifest['settingsScope'] ?? 'system';
        if (!$site) {
            return $scope !== 'site';
        }
        return $scope !== 'system' || self::siteIsSystem($site, $opts);
    }

    /**
     * What ctx->mail sends through (spec/13 section 4b): the install's mail settings and this site's address on the
     * install (HAXCMSMail). It is read when a plugin asks, so mail set up later works at once.
     */
    /**
     * The plugins on for the whole HAXcms that implement a core contract, from their manifests: no engine is built.
     * For a contract an administrator picks one for (mail.transport, spec/13 section 4c).
     * @return array [id, title] each
     */
    public static function systemImplementers($contract, array $opts = [])
    {
        if (!self::enabled()) {
            return [];
        }
        $found = self::pluginDirsFor(null, self::haxRoot($opts));
        $dirs = [];
        foreach ($found['dirs'] as $d) {
            $dirs[basename($d['path'])] = $d['path'];
        }
        $out = [];
        foreach (self::enabledFor(null, self::configDirOf($opts), $found['dev'])['enabled'] as $id) {
            if (!isset($dirs[$id])) {
                continue;
            }
            try {
                $m = \Symfony\Component\Yaml\Yaml::parseFile($dirs[$id] . '/plugin.yaml');
            } catch (\Throwable $e) {
                continue;
            }
            foreach (is_array($m) && is_array($m['implements'] ?? null) ? $m['implements'] : [] as $e) {
                if ((is_array($e) ? ($e['name'] ?? null) : $e) === $contract) {
                    $out[] = ['id' => (string) $id, 'title' => (string) ($m['title'] ?? $id)];
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * Send one message through the plugin an administrator picked. Answers what the plugin did, or null when it is not
     * active or failed.
     */
    public static function sendMailThrough($id, array $message)
    {
        $h = self::systemHost();
        if (!$h) {
            return null;
        }
        try {
            $answers = $h->callContract('mail.transport', 'send', $message, ['only' => $id]);
            return $answers ? $answers[0]['result'] : null;
        } finally {
            self::settle($h);
        }
    }

    /**
     * Let plugins hear about a plugin's message (spec/13 section 4c). Answers the subject they leave, or null when one
     * vetoed it.
     * @param string $name mail.before.send | mail.after.send
     */
    public static function fireMail($name, array $subject)
    {
        $h = self::hookHost(null);
        if (!$h) {
            return $subject;
        }
        $r = $h->fire($name, $subject);
        self::settle($h);
        return !empty($r['veto']) ? null : (is_array($r['subject'] ?? null) ? $r['subject'] : $subject);
    }

    private static function mailService()
    {
        // loaded by the first call, before the line that names the class: PHP looks a class up before its arguments
        $haxcms = function () {
            require_once __DIR__ . '/../HAXCMSMail.php';
            return $GLOBALS['HAXCMS'] ?? null;
        };
        return [
            'ready' => function () use ($haxcms) {
                $h = $haxcms();
                return HAXCMSMail::isAvailableToPlugins($h);
            },
            'base' => function ($name) use ($haxcms) {
                $h = $haxcms();
                return HAXCMSMail::siteAddress($h, $name);
            },
            'send' => function ($message) use ($haxcms) {
                $h = $haxcms();
                HAXCMSMail::sendLater($h, $message);
            },
        ];
    }

    /** A plugin's settings form and values for the system ($site null) or one site; secrets come back as set or not. */
    public static function settings($site, $id, array $opts = [])
    {
        $h = $site ? self::host($site, $opts) : self::systemHost($opts);
        $view = $h && is_string($id) && preg_match(self::ID, $id) ? $h->settingsView($id) : null;
        return $view ? ['status' => 200, 'body' => HAXCMSPluginLocales::localizeSettings($view, $h->get($id)->dir, $opts['lang'] ?? '')] : ['status' => 404, 'body' => ['error' => 'not installed']];
    }

    /**
     * Save a plugin's settings. The system saves system-scope settings; a site saves its own only for a plugin whose
     * settingsScope is site or both, unless the site is the whole HAXcms (siteIsSystem). System settings go to the
     * system config folder either way. A secret left out or sent empty keeps its stored value.
     */
    public static function saveSettings($site, $id, $values, array $opts = [])
    {
        $h = $site ? self::host($site, $opts + ['hydrate' => true]) : self::systemHost($opts);
        $p = $h && is_string($id) && preg_match(self::ID, $id) ? $h->get($id) : null;
        if (!$p || $p->status === 'available' || $p->status === 'refused') {
            return ['status' => 404, 'body' => ['error' => 'not installed']];
        }
        if (!self::savesSettingsIn($site, $p->manifest, $opts)) {
            return ['status' => 409, 'body' => ['error' => 'these settings are not saved in this scope']];
        }
        $secret = $h->secretFields($p);
        $clean = [];
        foreach (is_array($values) ? $values : [] as $k => $v) {
            if (isset($secret[$k]) && ($v === '' || $v === null)) {
                continue;
            }
            // Security (SEC-PLUGIN): what the instance set is not anyone's to change here
            if ($h->setByInstance($p, $k)) {
                continue;
            }
            $clean[$k] = $v;
        }
        $r = $h->saveConfig($id, $clean);
        if ($r['status'] !== 200) {
            return $r;
        }
        // a site plugin that writes managed files (the feeds plugin's rss.xml) writes them again when its settings
        // change, not at the next page save; rebuild() never throws, so the stored settings stand
        if ($site && in_array('output:managedFiles', $p->manifest['capabilities'] ?? [], true)) {
            self::rebuild($site, 'save', $opts);
        }
        return ['status' => 200, 'body' => HAXCMSPluginLocales::localizeSettings($h->settingsView($id), $p->dir, $opts['lang'] ?? '')];
    }

    /** A veto as the site API answers it (the shape saveNode, deleteNode and saveManifest return). */
    public static function vetoFailure(array $veto)
    {
        return ['__failed' => ['status' => $veto['status'] ?: 409, 'message' => $veto['message'], 'data' => ['plugin' => $veto['plugin'] ?? null]]];
    }
}
