<?php
/**
 * The plugin platform's first landing: browser first (haxtheweb/issues#3172,
 * spec: https://github.com/haxtheweb/haxcms-plugins spec/10 "Browser first").
 *
 * What it does:
 * - discovers plugins in system core (system/plugins/<id>/, empty: HAXcms
 *   ships no plugins yet) and system contrib (<HAXCMS_ROOT>/_plugins/<id>/);
 * - reads and checks each plugin.yaml (required keys, unknown keys,
 *   specVersion, runtimes, targets, hook names);
 * - applies the registry (<config>/plugins/plugins.yaml: enabled, locked,
 *   blocked) and the deployment target (HAXCMS_TARGET; server when unset);
 * - loads an active plugin's PHP entry on first use (one class,
 *   <StudlyId>Plugin, spec/13 section 3) and fires the hooks this landing
 *   fires, in priority then cascade order.
 *
 * Invariants:
 * - Nothing loads unless a plugin is installed and enabled. With no plugins
 *   on disk (every server today) every hook fires into an empty list and
 *   the subject comes back unchanged.
 * - One bad plugin never breaks a request: a manifest that fails its checks
 *   is refused, an entry that will not load is failed, a hook that throws
 *   is logged and skipped, each with its reason in the registry. PHP runs a
 *   hook to completion: a subscription's timeout is not enforced here.
 * - Core checks what a hook returns ($opts['check']) before the next
 *   subscriber or core sees it.
 * - A plugin using a manifest key this landing does not load (routes,
 *   stores, contracts, ...) is inactive, never half running.
 *
 * Mirrors haxcms-nodejs src/lib/plugins/pluginSystem.js.
 */
if (!class_exists('PluginSystem')) {
    class PluginSystem
    {
        const RUNTIME = 'php';
        const ID = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/';
        const HOOK_NAME = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*(\.[a-z][a-zA-Z]*)+$/';
        const VERSION = '/^\d+\.\d+\.\d+(-[0-9A-Za-z.-]+)?(\+[0-9A-Za-z.-]+)?$/';
        const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

        /** the hooks core fires in this landing (spec/10) */
        const FIRED_HOOKS = array(
            'notifications.before.read',
            'notifications.after.read',
            'announcements.before.read',
            'announcements.after.read',
        );

        /** manifest keys this landing does not load yet: a plugin using one stays inactive */
        const NOT_LOADED_YET = array(
            'openapi', 'entities', 'contracts', 'datastores', 'admin', 'implements',
            'hookDefinitions', 'registries', 'assets', 'schedules', 'legacy',
            'dependencies', 'managedFiles',
        );

        private static $spec = null;
        private static $root = null;
        private static $configDir = null;
        private static $version = '';
        private static $pinned = false;
        private static $scanned = null;
        private static $instances = array();
        private static $running = array();

        private static function spec()
        {
            if (self::$spec === null) {
                self::$spec = json_decode((string) file_get_contents(__DIR__ . '/plugin-spec.json'), true);
            }
            return self::$spec;
        }

        public static function specVersion()
        {
            $spec = self::spec();
            return $spec['specVersion'];
        }

        /** where this backend runs (spec/14) */
        public static function target()
        {
            $t = getenv('HAXCMS_TARGET');
            $spec = self::spec();
            return (is_string($t) && in_array($t, $spec['targets'], true)) ? $t : 'server';
        }

        /**
         * Point the platform at a HAXcms root (and its _config folder).
         * Worked out from HAXCMS on first use; tests may set it, and
         * 'pinned' keeps it through rescan().
         */
        public static function configure($opts)
        {
            self::$pinned = !empty($opts['pinned']);
            self::$root = rtrim((string) $opts['root'], '/');
            self::$configDir = isset($opts['configDir']) ? rtrim((string) $opts['configDir'], '/') : self::$root . '/_config';
            self::$version = isset($opts['version']) ? (string) $opts['version'] : '';
            self::$scanned = null;
        }

        private static function ensureConfigured()
        {
            if (self::$root !== null) {
                return;
            }
            $haxcms = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
            $root = defined('HAXCMS_ROOT') ? HAXCMS_ROOT : getcwd();
            $configDir = ($haxcms && isset($haxcms->configDirectory) && is_string($haxcms->configDirectory) && $haxcms->configDirectory !== '')
                ? $haxcms->configDirectory
                : $root . '/_config';
            $version = ($haxcms && method_exists($haxcms, 'getHAXCMSVersion')) ? $haxcms->getHAXCMSVersion() : '';
            self::configure(array(
                'root' => $root,
                'configDir' => $configDir,
                'version' => is_string($version) ? trim($version) : '',
            ));
        }

        /**
         * Forget what was found, so the next call looks again (spec/03
         * rescan); the HAXcms root is worked out again too, unless pinned
         */
        public static function rescan()
        {
            if (!self::$pinned) {
                self::$root = null;
            }
            self::$scanned = null;
            self::$instances = array();
        }

        private static function readYaml($file)
        {
            if (!is_file($file)) {
                return null;
            }
            try {
                return \Symfony\Component\Yaml\Yaml::parse((string) file_get_contents($file));
            } catch (Throwable $e) {
                return false;
            }
        }

        private static function isMap($v)
        {
            return is_array($v) && ($v === array() || array_keys($v) !== range(0, count($v) - 1));
        }

        private static function isList($v)
        {
            return is_array($v) && ($v === array() || array_keys($v) === range(0, count($v) - 1));
        }

        /** pre-1.0 a newer minor is refused, after that a newer major (spec/02) */
        private static function specSupported($v)
        {
            $p = array_map('intval', explode('.', (string) $v));
            $s = array_map('intval', explode('.', self::specVersion()));
            if ($s[0] === 0) {
                return $p[0] === 0 && (isset($p[1]) ? $p[1] : 0) <= $s[1];
            }
            return $p[0] <= $s[0];
        }

        /** the deployment's registry: what is enabled, locked and blocked */
        private static function readRegistry()
        {
            $doc = self::readYaml(self::$configDir . '/plugins/plugins.yaml');
            $ids = function ($v) {
                if (!is_array($v)) {
                    return array();
                }
                return array_values(array_filter($v, function ($x) {
                    return is_string($x) && preg_match(PluginSystem::ID, $x) === 1;
                }));
            };
            $d = self::isMap($doc) ? $doc : array();
            return array(
                'enabled' => $ids(isset($d['enabled']) ? $d['enabled'] : null),
                'locked' => $ids(isset($d['locked']) ? $d['locked'] : null),
                'blocked' => $ids(isset($d['blocked']) ? $d['blocked'] : null),
            );
        }

        private static function pluginFolders()
        {
            $out = array();
            $tiers = array(
                'system-core' => dirname(__DIR__, 4) . '/plugins',
                'system-contrib' => self::$root . '/_plugins',
            );
            foreach ($tiers as $tier => $dir) {
                if (!is_dir($dir)) {
                    continue;
                }
                $names = scandir($dir);
                sort($names);
                foreach ($names as $name) {
                    if (preg_match(self::ID, $name) === 1 && is_file($dir . '/' . $name . '/plugin.yaml')) {
                        $out[] = array('tier' => $tier, 'id' => $name, 'dir' => $dir . '/' . $name);
                    }
                }
            }
            return $out;
        }

        /** the reasons a manifest is refused; [] when it can load */
        private static function manifestProblems($m, $id)
        {
            if (!self::isMap($m)) {
                return array('plugin.yaml could not be read');
            }
            $spec = self::spec();
            $out = array();
            foreach ($spec['requiredKeys'] as $key) {
                if (!isset($m[$key]) || $m[$key] === '') {
                    $out[] = 'plugin.yaml needs ' . $key;
                }
            }
            foreach (array_keys($m) as $key) {
                if (!in_array($key, $spec['manifestKeys'], true)) {
                    $out[] = 'unknown key ' . $key;
                }
            }
            if (!isset($m['id']) || $m['id'] !== $id) {
                $out[] = 'id ' . (isset($m['id']) ? (string) $m['id'] : '') . ' does not match its folder ' . $id;
            }
            if (isset($m['uuid']) && preg_match(self::UUID, (string) $m['uuid']) !== 1) {
                $out[] = 'uuid is not a uuid';
            }
            if (isset($m['version']) && preg_match(self::VERSION, (string) $m['version']) !== 1) {
                $out[] = 'version is not a version';
            }
            if (isset($m['specVersion']) && !self::specSupported($m['specVersion'])) {
                $out[] = 'needs plugin spec ' . $m['specVersion'] . '; this backend supports ' . self::specVersion();
            }
            $kind = isset($m['kind']) ? $m['kind'] : 'plugin';
            if (!in_array($kind, array('plugin', 'pack'), true)) {
                $out[] = 'kind must be plugin or pack';
            }
            if (array_key_exists('targets', $m)) {
                $bad = !self::isList($m['targets']) || count($m['targets']) === 0;
                if (!$bad) {
                    foreach ($m['targets'] as $t) {
                        if (!in_array($t, $spec['targets'], true)) {
                            $bad = true;
                        }
                    }
                }
                if ($bad) {
                    $out[] = 'targets must list some of ' . implode(', ', $spec['targets']);
                }
            }
            if (array_key_exists('hooks', $m)) {
                if (!self::isList($m['hooks'])) {
                    $out[] = 'hooks must be a list';
                } else {
                    foreach ($m['hooks'] as $h) {
                        if (!self::isMap($h) || !isset($h['name']) || preg_match(self::HOOK_NAME, (string) $h['name']) !== 1) {
                            $out[] = 'a hook subscription needs a well-formed name';
                        }
                    }
                }
            }
            if ($kind === 'plugin' && array_key_exists('entry', $m) && !self::isMap($m['entry'])) {
                $out[] = 'entry must name a file per runtime';
            }
            return $out;
        }

        /**
         * Every installed plugin with its status, worked out once and kept
         * until rescan(): available, active, inactive, refused or failed
         */
        private static function &scan()
        {
            if (self::$scanned !== null) {
                return self::$scanned;
            }
            $spec = self::spec();
            $known = array();
            foreach ($spec['hooks'] as $h) {
                $known[$h['name']] = true;
            }
            $registry = self::readRegistry();
            $target = self::target();
            $byId = array();
            foreach (self::pluginFolders() as $folder) {
                // a higher tier wins a name collision (spec/03)
                $byId[$folder['id']] = $folder;
            }
            $plugins = array();
            foreach ($byId as $folder) {
                $manifest = self::readYaml($folder['dir'] . '/plugin.yaml');
                $p = array(
                    'id' => $folder['id'],
                    'dir' => $folder['dir'],
                    'tier' => $folder['tier'],
                    'manifest' => self::isMap($manifest) ? $manifest : array(),
                    'status' => 'available',
                    'reason' => '',
                    'enabled' => false,
                    'required' => false,
                    'limited' => array(),
                    'unmet' => array(),
                );
                $problems = self::manifestProblems($manifest, $folder['id']);
                if (count($problems) > 0) {
                    $p['status'] = 'refused';
                    $p['reason'] = implode('; ', $problems);
                    $plugins[] = $p;
                    continue;
                }
                $m = $p['manifest'];
                $kind = isset($m['kind']) ? $m['kind'] : 'plugin';
                $runtimes = (isset($m['runtimes']) && is_array($m['runtimes'])) ? $m['runtimes'] : array();
                if ($kind === 'plugin' && isset($m['entry']) && !in_array(self::RUNTIME, $runtimes, true)) {
                    $p['status'] = 'refused';
                    $p['reason'] = 'no ' . self::RUNTIME . ' implementation: this plugin ships ' . (count($runtimes) ? implode(', ', $runtimes) : 'no runtime') . ' only';
                    $plugins[] = $p;
                    continue;
                }
                if (in_array($p['id'], $registry['blocked'], true)) {
                    $p['status'] = 'refused';
                    $p['reason'] = 'blocked by this deployment';
                    $plugins[] = $p;
                    continue;
                }
                $p['required'] = !empty($m['core']) && !empty($m['required']) && $p['tier'] === 'system-core';
                $p['enabled'] = $p['required']
                    || in_array($p['id'], $registry['locked'], true)
                    || in_array($p['id'], $registry['enabled'], true);
                if (!$p['enabled']) {
                    $plugins[] = $p;
                    continue;
                }
                if (isset($m['targets']) && !in_array($target, $m['targets'], true)) {
                    $p['unmet'][] = 'runs on ' . implode(', ', $m['targets']) . ' only; this backend is ' . $target;
                }
                foreach (self::NOT_LOADED_YET as $key) {
                    if (array_key_exists($key, $m)) {
                        $p['unmet'][] = $key . ' is not loaded by this backend yet';
                    }
                }
                if ($kind === 'plugin' && isset($m['entry']) && empty($m['entry'][self::RUNTIME])) {
                    $p['unmet'][] = 'no ' . self::RUNTIME . ' entry';
                }
                foreach ((isset($m['hooks']) ? $m['hooks'] : array()) as $h) {
                    if (!in_array($h['name'], self::FIRED_HOOKS, true)) {
                        $p['limited'][] = isset($known[$h['name']])
                            ? 'hook ' . $h['name'] . ' is not fired by this backend yet'
                            : 'hook ' . $h['name'] . ' is not a core hook this backend knows';
                    }
                }
                $p['status'] = count($p['unmet']) ? 'inactive' : 'active';
                $p['reason'] = implode('; ', $p['unmet']);
                $plugins[] = $p;
            }
            // the loading cascade: tier low to high, then id (spec/06 Ordering)
            $rank = array('system-core' => 0, 'system-contrib' => 1);
            usort($plugins, function ($a, $b) use ($rank) {
                return ($rank[$a['tier']] - $rank[$b['tier']]) ?: strcmp($a['id'], $b['id']);
            });
            self::$scanned = $plugins;
            return self::$scanned;
        }

        /** <StudlyId>Plugin: announcements -> AnnouncementsPlugin (spec/13 section 3) */
        public static function className($id)
        {
            return str_replace(' ', '', ucwords(str_replace('-', ' ', $id))) . 'Plugin';
        }

        /** page.before.save -> pageBeforeSave; fx-definer.after.ping -> fxDefinerAfterPing */
        public static function methodName($hook)
        {
            $parts = preg_split('/[.-]/', $hook);
            $out = array_shift($parts);
            foreach ($parts as $part) {
                $out .= ucfirst($part);
            }
            return $out;
        }

        private static function instance($p)
        {
            if (isset(self::$instances[$p['id']])) {
                return self::$instances[$p['id']];
            }
            $base = realpath($p['dir']);
            $file = realpath($p['dir'] . '/' . (string) $p['manifest']['entry'][self::RUNTIME]);
            if ($file === false || $base === false || strpos($file, $base . DIRECTORY_SEPARATOR) !== 0) {
                throw new RuntimeException('entry is missing or outside the plugin folder');
            }
            $class = self::className($p['id']);
            if (!class_exists($class, false)) {
                require_once $file;
            }
            if (!class_exists($class, false)) {
                throw new RuntimeException('entry does not define ' . $class);
            }
            self::$instances[$p['id']] = new $class();
            return self::$instances[$p['id']];
        }

        /**
         * The plugin's settings: config/settings.defaults.json next to its
         * settings form (spec/07), under what this deployment saved in
         * _config/plugins/config/<id>.json
         */
        private static function settingsFor($p)
        {
            $readJson = function ($file) {
                return is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
            };
            $defaults = (isset($p['manifest']['settings']) && is_string($p['manifest']['settings']))
                ? $readJson($p['dir'] . '/' . dirname($p['manifest']['settings']) . '/settings.defaults.json')
                : null;
            $saved = $readJson(self::$configDir . '/plugins/config/' . $p['id'] . '.json');
            return array_merge(self::isMap($defaults) ? $defaults : array(), self::isMap($saved) ? $saved : array());
        }

        /**
         * ctx->package->read (spec/13 section 4): a file under the plugin's
         * data/ folder, by its path in the plugin ("data/tips.json"), as text;
         * anything outside data/ is refused
         */
        public static function packageRead($p, $rel)
        {
            $base = realpath($p['dir'] . '/data');
            $file = realpath($p['dir'] . '/' . (string) $rel);
            if ($base === false || $file === false || strpos($file, $base . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
                throw new RuntimeException("package.read is limited to the plugin's data/ folder");
            }
            return (string) file_get_contents($file);
        }

        private static function log($level, $pluginId, $hook, $message)
        {
            if ($level === 'warn' || $level === 'error') {
                error_log('plugins: ' . $pluginId . ' ' . $hook . ': ' . $message);
            }
        }

        /**
         * Fire a core hook. Every active plugin subscribed to it runs in
         * order (priority, higher first, then the loading cascade) with
         * $ctx->subject; what it returns goes through $opts['check'] before
         * the next one sees it.
         * @param string $name a hook from FIRED_HOOKS
         * @param array $subject
         * @param array $opts user, now (seconds), check(returned, pluginId, previous)
         * @return array the subject after every subscriber
         */
        public static function fire($name, $subject, $opts = array())
        {
            if (!in_array($name, self::FIRED_HOOKS, true)) {
                throw new InvalidArgumentException($name . ' is not a hook this backend fires');
            }
            self::ensureConfigured();
            $plugins = &self::scan();
            $subs = array();
            foreach ($plugins as $order => $p) {
                if ($p['status'] !== 'active') {
                    continue;
                }
                foreach ((isset($p['manifest']['hooks']) ? $p['manifest']['hooks'] : array()) as $h) {
                    if ($h['name'] === $name) {
                        $subs[] = array('order' => $order, 'h' => $h);
                    }
                }
            }
            if (count($subs) === 0) {
                return $subject;
            }
            usort($subs, function ($a, $b) {
                $pa = isset($a['h']['priority']) ? (int) $a['h']['priority'] : 0;
                $pb = isset($b['h']['priority']) ? (int) $b['h']['priority'] : 0;
                return ($pb - $pa) ?: ($a['order'] - $b['order']);
            });
            $current = $subject;
            $method = self::methodName($name);
            foreach ($subs as $sub) {
                $p = &$plugins[$sub['order']];
                $key = $p['id'] . ' ' . $name;
                // no re-entry (spec/06): a subscriber is not called again for an event its own work caused
                if (isset(self::$running[$key])) {
                    continue;
                }
                self::$running[$key] = true;
                $loaded = isset(self::$instances[$p['id']]);
                try {
                    $instance = self::instance($p);
                    $loaded = true;
                    if (!method_exists($instance, $method)) {
                        self::log('warn', $p['id'], $name, 'subscribed with no handler');
                        continue;
                    }
                    $ctx = new PluginHookContext($p, $current, $opts, self::$version, self::settingsFor($p));
                    $returned = $instance->$method($ctx);
                    // returning nothing leaves the subject as it was (spec/06 Return contract)
                    $next = $returned === null ? $ctx->subject : json_decode((string) json_encode($returned), true);
                    $current = isset($opts['check']) ? call_user_func($opts['check'], $next, $p['id'], $current) : $next;
                } catch (Throwable $e) {
                    if (!$loaded) {
                        // the entry would not load: off, with the error (spec/13 loader step 7)
                        $p['status'] = 'failed';
                        $p['reason'] = 'entry did not load: ' . $e->getMessage();
                    }
                    self::log('error', $p['id'], $name, $e->getMessage());
                } finally {
                    unset(self::$running[$key]);
                    unset($p);
                }
            }
            return $current;
        }

        /** the registry entries GET /system/api/v1/plugins answers (spec/03) */
        public static function registry()
        {
            self::ensureConfigured();
            $out = array();
            foreach (self::scan() as $p) {
                $m = $p['manifest'];
                $out[] = array(
                    'id' => $p['id'],
                    'title' => isset($m['title']) ? (string) $m['title'] : $p['id'],
                    'description' => isset($m['description']) ? (string) $m['description'] : '',
                    'version' => isset($m['version']) ? (string) $m['version'] : '',
                    'tier' => $p['tier'],
                    'kind' => isset($m['kind']) ? (string) $m['kind'] : 'plugin',
                    'status' => $p['status'],
                    'reason' => $p['reason'],
                    'enabled' => $p['enabled'],
                    'required' => $p['required'],
                    'unmet' => $p['unmet'],
                    'limited' => $p['limited'],
                    'targets' => (isset($m['targets']) && is_array($m['targets'])) ? array_values($m['targets']) : array(),
                );
            }
            return $out;
        }

        /** whether another plugin is enabled and active (ctx->pluginEnabled) */
        public static function isActive($id)
        {
            foreach (self::scan() as $p) {
                if ($p['id'] === $id && $p['status'] === 'active') {
                    return true;
                }
            }
            return false;
        }
    }
}

if (!class_exists('PluginHookContext')) {
    /**
     * $ctx for a hook (spec/13 section 4): subject, previous, haxcms,
     * plugin, settings, package, user, now(), log, warn(), pluginEnabled()
     */
    class PluginHookContext
    {
        public $subject;
        public $previous = null;
        public $haxcms;
        public $plugin;
        public $settings;
        public $package;
        public $user;
        public $log;
        private $now;
        private $id;

        public function __construct($p, $subject, $opts, $version, $settings)
        {
            $this->subject = $subject;
            $this->id = $p['id'];
            $this->haxcms = array('version' => $version, 'runtime' => PluginSystem::RUNTIME, 'target' => PluginSystem::target());
            $this->plugin = array('id' => $p['id'], 'version' => (string) $p['manifest']['version'], 'scope' => 'system');
            $this->settings = $settings;
            $this->package = new PluginPackageReader($p);
            $this->user = isset($opts['user']) ? $opts['user'] : null;
            $this->now = isset($opts['now']) ? (int) $opts['now'] : null;
            $this->log = new PluginHookLog($p['id']);
        }

        /** the current time in milliseconds */
        public function now()
        {
            return $this->now !== null ? $this->now * 1000 : (int) round(microtime(true) * 1000);
        }

        public function warn($message)
        {
            error_log('plugins: ' . $this->id . ': ' . $message);
        }

        public function pluginEnabled($id)
        {
            return PluginSystem::isActive($id);
        }
    }

    class PluginPackageReader
    {
        private $p;

        public function __construct($p)
        {
            $this->p = $p;
        }

        public function read($rel)
        {
            return PluginSystem::packageRead($this->p, $rel);
        }
    }

    class PluginHookLog
    {
        private $id;

        public function __construct($id)
        {
            $this->id = $id;
        }

        public function info($message)
        {
        }

        public function warn($message)
        {
            error_log('plugins: ' . $this->id . ': ' . $message);
        }

        public function error($message)
        {
            error_log('plugins: ' . $this->id . ': ' . $message);
        }
    }
}
