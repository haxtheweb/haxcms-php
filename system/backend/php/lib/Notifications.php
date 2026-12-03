<?php
include_once dirname(__FILE__) . '/PageCheckStatus.php';
/**
 * Notifications for the workbench bell (haxtheweb/issues#3172).
 *
 * One list, many sources. Core registers its own sources here (page check
 * status of your sites, the release welcome, today's tip) and anything
 * else adds to the same list with Notifications::registerSource: the
 * logging plugin ("100 errors in the last 24 hours"), long-running jobs
 * (haxtheweb/issues#3460), and plugins in general once the plugin platform
 * maps its notification contract onto this hook.
 *
 * Invariants:
 * - A source only says what to show. Every item is checked and normalized
 *   here: known kinds and severities, bounded text, an id namespaced by the
 *   source that made it, and an action that is either a same-origin path or
 *   an http(s) URL, or a named front-end program. Anything else is dropped,
 *   never passed through.
 * - A source that throws loses only its own items; the rest of the list
 *   still answers.
 * - Dismissals are not stored here: the front end keeps them in
 *   user-scaffold (haxtheweb/issues#3459), keyed by id and fingerprint, so a
 *   source changes `fingerprint` when an item should come back after being
 *   dismissed (a site that needed review now needs a fix).
 * - What's New and tips are read from app-hax's lib/whats-new in the local
 *   build; those files never carry a version. The release welcome adds the
 *   running version only in this authenticated response.
 *
 * Mirrors haxcms-nodejs src/lib/notifications.js.
 */
if (!class_exists('Notifications')) {
    class Notifications
    {
        const KINDS = array('status', 'announcement', 'tip', 'job');
        const SEVERITIES = array('error', 'warning', 'info');
        const DISMISS = array('snooze', 'forever', 'never');
        const JOB_STATES = array('working', 'done', 'failed');
        const ID = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,199}$/';
        const SOURCE_ID = '/^[a-z0-9][a-z0-9.-]{0,63}$/';
        const ICON = '/^[a-z0-9-]+:[a-z0-9-]+$/';
        const PROGRAM = '/^[A-Za-z][A-Za-z0-9-]{0,63}$/';
        const I18N_KEY = '/^[A-Za-z][A-Za-z0-9.]{0,63}$/';
        const ARG_KEY = '/^[A-Za-z][A-Za-z0-9]{0,31}$/';
        const MAX_TITLE = 120;
        const MAX_DESCRIPTION = 400;
        const MAX_ITEMS_PER_SOURCE = 50;
        const WHATS_NEW_FILE = '@haxtheweb/app-hax/lib/whats-new/whats-new.json';
        const TIPS_FILE = '@haxtheweb/app-hax/lib/whats-new/tips.json';

        /** @var array<string, callable> plugin and other sources */
        private static $sources = array();

        /**
         * Add a source of notifications. $fn($ctx) returns an array of items:
         * { id, kind, severity, title, description, icon, fingerprint,
         * dismiss, counts, toast, action, i18n, job }. i18n is
         * { title?, description?, params }: client string keys shown in
         * place of the English title or description, filled with params.
         * $ctx is
         * array('user' => string, 'now' => int). Registering an id again
         * replaces that source.
         */
        public static function registerSource($id, $fn)
        {
            if (!is_string($id) || preg_match(self::SOURCE_ID, $id) !== 1 || !is_callable($fn)) {
                throw new InvalidArgumentException('registerSource needs an id and a callable');
            }
            if ($id === 'core' || strpos($id, 'core.') === 0) {
                throw new InvalidArgumentException('core.* notification sources are reserved');
            }
            self::$sources[$id] = $fn;
        }

        public static function unregisterSource($id)
        {
            unset(self::$sources[$id]);
        }

        private static function text($value, $max)
        {
            if (!is_string($value) && !(is_int($value) || is_float($value))) {
                return '';
            }
            $s = trim((string) $value);
            return mb_strlen($s) > $max ? mb_substr($s, 0, $max - 1) . '…' : $s;
        }

        /** a same-origin path or an http(s) URL; anything else is refused */
        public static function safeHref($href)
        {
            if (!is_string($href)) {
                return null;
            }
            $h = trim($href);
            if (strpos($h, '/') === 0 && strpos($h, '//') !== 0 && strpos($h, '/\\') !== 0) {
                return $h;
            }
            if (preg_match('/^https?:\/\/[^\s]+$/i', $h) === 1) {
                return $h;
            }
            return null;
        }

        private static function normalizeAction($action)
        {
            if (!is_array($action)) {
                return null;
            }
            $type = isset($action['type']) ? $action['type'] : '';
            if ($type === 'link') {
                $href = self::safeHref(isset($action['href']) ? $action['href'] : null);
                return $href !== null ? array('type' => 'link', 'href' => $href) : null;
            }
            $program = isset($action['program']) ? $action['program'] : null;
            if ($type === 'program' && is_string($program) && preg_match(self::PROGRAM, $program) === 1) {
                $args = array();
                if (isset($action['args']) && is_array($action['args'])) {
                    foreach ($action['args'] as $k => $v) {
                        if (is_string($k) && preg_match(self::ARG_KEY, $k) === 1 && (is_string($v) || is_int($v) || is_float($v) || $v === true)) {
                            $args[$k] = is_string($v) ? self::text($v, 200) : $v;
                        }
                    }
                }
                return array('type' => 'program', 'program' => $program, 'args' => (object) $args);
            }
            return null;
        }

        /** { title?: key, description?: key, params } naming client strings */
        private static function normalizeI18n($i18n)
        {
            if (!is_array($i18n)) {
                return null;
            }
            $out = array();
            foreach (array('title', 'description') as $part) {
                if (isset($i18n[$part]) && is_string($i18n[$part]) && preg_match(self::I18N_KEY, $i18n[$part]) === 1) {
                    $out[$part] = $i18n[$part];
                }
            }
            if (count($out) === 0) {
                return null;
            }
            $params = array();
            if (isset($i18n['params']) && is_array($i18n['params'])) {
                foreach ($i18n['params'] as $k => $v) {
                    if (is_string($k) && preg_match(self::ARG_KEY, $k) === 1) {
                        if ((is_int($v) || is_float($v)) && is_finite($v)) {
                            $params[$k] = $v;
                        } elseif (is_string($v)) {
                            $params[$k] = self::text($v, 200);
                        }
                    }
                }
            }
            $out['params'] = (object) $params;
            return $out;
        }

        /** One item from a source, made safe; null when it can't be shown. */
        public static function normalizeItem($source, $raw)
        {
            if (!is_array($raw) || !isset($raw['id']) || !is_string($raw['id']) || preg_match(self::ID, $raw['id']) !== 1) {
                return null;
            }
            $title = self::text(isset($raw['title']) ? $raw['title'] : null, self::MAX_TITLE);
            if ($title === '') {
                return null;
            }
            $kind = (isset($raw['kind']) && in_array($raw['kind'], self::KINDS, true)) ? $raw['kind'] : 'status';
            $item = array(
                'id' => $source . '/' . $raw['id'],
                'source' => $source,
                'kind' => $kind,
                'severity' => (isset($raw['severity']) && in_array($raw['severity'], self::SEVERITIES, true)) ? $raw['severity'] : 'info',
                'title' => $title,
                'description' => self::text(isset($raw['description']) ? $raw['description'] : null, self::MAX_DESCRIPTION),
                'icon' => (isset($raw['icon']) && is_string($raw['icon']) && preg_match(self::ICON, $raw['icon']) === 1) ? $raw['icon'] : '',
                'fingerprint' => self::text(isset($raw['fingerprint']) ? $raw['fingerprint'] : null, 200),
                'dismiss' => (isset($raw['dismiss']) && in_array($raw['dismiss'], self::DISMISS, true)) ? $raw['dismiss'] : 'snooze',
                'counts' => (isset($raw['counts']) && is_bool($raw['counts'])) ? $raw['counts'] : $kind !== 'tip',
                'toast' => isset($raw['toast']) && $raw['toast'] === true,
                'action' => self::normalizeAction(isset($raw['action']) ? $raw['action'] : null),
            );
            $i18n = self::normalizeI18n(isset($raw['i18n']) ? $raw['i18n'] : null);
            if ($i18n !== null) {
                $item['i18n'] = $i18n;
            }
            if ($kind === 'job' && isset($raw['job']) && is_array($raw['job'])) {
                $job = array(
                    'state' => (isset($raw['job']['state']) && in_array($raw['job']['state'], self::JOB_STATES, true)) ? $raw['job']['state'] : 'working',
                );
                $step = self::text(isset($raw['job']['step']) ? $raw['job']['step'] : null, self::MAX_TITLE);
                if ($step !== '') {
                    $job['step'] = $step;
                }
                if (isset($raw['job']['progress']) && (is_int($raw['job']['progress']) || is_float($raw['job']['progress'])) && is_finite($raw['job']['progress'])) {
                    $job['progress'] = min(1, max(0, $raw['job']['progress']));
                }
                $item['job'] = $job;
            }
            return $item;
        }

        /** core sources first, so a plugin can't take a core id */
        private static function allSources()
        {
            return array_merge(
                array(
                    'core.page-check' => array('Notifications', 'pageCheckSource'),
                    'core.release' => array('Notifications', 'releaseSource'),
                    'core.tips' => array('Notifications', 'tipSource'),
                ),
                self::$sources
            );
        }

        /**
         * Every source's items, normalized; worst first, then in source order.
         * @param array $ctx array('user' => string, 'now' => int)
         */
        public static function collect($ctx)
        {
            $out = array();
            $seen = array();
            foreach (self::allSources() as $source => $fn) {
                try {
                    $raw = call_user_func($fn, $ctx);
                } catch (Throwable $e) {
                    // a broken source costs only its own items
                    error_log('notifications: source ' . $source . ' failed: ' . $e->getMessage());
                    continue;
                }
                if (!is_array($raw)) {
                    continue;
                }
                foreach (array_slice(array_values($raw), 0, self::MAX_ITEMS_PER_SOURCE) as $r) {
                    $item = self::normalizeItem($source, $r);
                    if ($item !== null && !isset($seen[$item['id']])) {
                        $seen[$item['id']] = true;
                        $out[] = $item;
                    }
                }
            }
            $rank = array('error' => 0, 'warning' => 1, 'info' => 2);
            // usort is stable, so equal severities keep source order
            usort($out, function ($a, $b) use ($rank) {
                return $rank[$a['severity']] - $rank[$b['severity']];
            });
            return $out;
        }

        /** A file in the local build, or null. */
        public static function buildFile($rel)
        {
            $buildRel = 'build/es6/node_modules/' . $rel;
            $candidates = array();
            if (defined('HAXCMS_ROOT')) {
                $candidates[] = HAXCMS_ROOT . '/' . $buildRel;
            }
            // the install's own build when HAXCMS_ROOT is a HAXiam user's root
            $candidates[] = dirname(__DIR__, 4) . '/' . $buildRel;
            foreach ($candidates as $candidate) {
                if (is_file($candidate)) {
                    return $candidate;
                }
            }
            return null;
        }

        private static function readBuildJson($rel)
        {
            $file = self::buildFile($rel);
            if ($file === null) {
                return null;
            }
            $data = json_decode((string) @file_get_contents($file), true);
            return is_array($data) ? $data : null;
        }

        /** The newest release's What's New entries, or null. */
        public static function latestRelease()
        {
            $data = self::readBuildJson(self::WHATS_NEW_FILE);
            if (!$data || !isset($data['releases']) || !is_array($data['releases']) || count($data['releases']) === 0) {
                return null;
            }
            $release = $data['releases'][0];
            if (!is_array($release) || !isset($release['items']) || !is_array($release['items']) || count($release['items']) === 0) {
                return null;
            }
            return array(
                'types' => (isset($data['types']) && is_array($data['types'])) ? $data['types'] : array(),
                'release' => array(
                    'uuid' => isset($release['uuid']) ? (string) $release['uuid'] : '',
                    'items' => $release['items'],
                ),
            );
        }

        /** The tip pool, or null. */
        public static function tipPool()
        {
            $data = self::readBuildJson(self::TIPS_FILE);
            if (!$data || !isset($data['items']) || !is_array($data['items']) || count($data['items']) === 0) {
                return null;
            }
            return array(
                'types' => (isset($data['types']) && is_array($data['types'])) ? $data['types'] : array(),
                'items' => $data['items'],
            );
        }

        /**
         * Today's tip: FNV-1a of "<UTC day>:" over the pool, the same for
         * everyone all day (as the announcements plugin picks it).
         */
        public static function tipOfTheDay($items, $now)
        {
            if (!is_array($items) || count($items) === 0) {
                return null;
            }
            $key = gmdate('Y-m-d', $now) . ':';
            $h = 0x811c9dc5;
            $len = strlen($key);
            for ($i = 0; $i < $len; $i++) {
                $h = (($h ^ ord($key[$i])) * 0x01000193) & 0xFFFFFFFF;
            }
            $items = array_values($items);
            return $items[$h % count($items)];
        }

        private static function version()
        {
            $haxcms = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
            $version = ($haxcms && method_exists($haxcms, 'getHAXCMSVersion')) ? $haxcms->getHAXCMSVersion() : null;
            return is_string($version) ? trim($version) : '';
        }

        /** core: page check findings on your sites (the same roll-up as listSites) */
        public static function pageCheckSource($ctx)
        {
            $haxcms = $GLOBALS['HAXCMS'];
            $dir = HAXCMS_ROOT . '/' . $haxcms->sitesDirectory;
            if (!is_dir($dir)) {
                return array();
            }
            $names = scandir($dir);
            sort($names);
            $items = array();
            foreach ($names as $name) {
                if ($name === '' || $name[0] === '.') {
                    continue;
                }
                $file = $dir . '/' . $name . '/site.json';
                if (!is_file($file)) {
                    continue;
                }
                $site = json_decode((string) @file_get_contents($file));
                if (!is_object($site) || !isset($site->id) || !is_string($site->id) || $site->id === '') {
                    continue;
                }
                $summary = PageCheckStatus::summarize(
                    PageCheckStatus::readRecord($haxcms->configDirectory, $site->id),
                    isset($site->items) ? $site->items : array()
                );
                if ($summary === null || ($summary['state'] !== 'fix' && $summary['state'] !== 'check')) {
                    continue;
                }
                $fix = $summary['state'] === 'fix';
                $count = $fix ? $summary['fix'] : $summary['check'];
                $items[] = array(
                    'id' => 'site.' . $site->id,
                    'kind' => 'status',
                    'severity' => $fix ? 'error' : 'warning',
                    'icon' => $fix ? 'icons:error' : 'icons:warning',
                    'title' => (isset($site->title) && is_string($site->title) && $site->title !== '') ? $site->title : $name,
                    'description' => $fix ? 'Page check: ' . $count . ' to fix' : 'Page check: ' . $count . ' to review',
                    'i18n' => array(
                        'description' => $fix ? 'pageCheckFix' : 'pageCheckReview',
                        'params' => array('count' => $count),
                    ),
                    // dismissed reviews come back if they turn into fixes
                    'fingerprint' => $summary['state'],
                    'dismiss' => 'snooze',
                    'action' => array(
                        'type' => 'link',
                        'href' => $haxcms->basePath . $haxcms->sitesDirectory . '/' . $name . '/',
                    ),
                );
            }
            return $items;
        }

        /** core: "Welcome to HAX <version>", until you dismiss it */
        public static function releaseSource($ctx)
        {
            $latest = self::latestRelease();
            if ($latest === null || $latest['release']['uuid'] === '') {
                return array();
            }
            $version = self::version();
            return array(array(
                'id' => 'welcome.' . $latest['release']['uuid'],
                'kind' => 'announcement',
                'severity' => 'info',
                'icon' => 'icons:stars',
                'title' => $version !== '' ? 'Welcome to HAX ' . $version : 'Welcome to HAX',
                'description' => "See what's new in this release",
                'i18n' => array(
                    'title' => $version !== '' ? 'releaseWelcome' : 'releaseWelcomeNoVersion',
                    'description' => 'releaseWelcomeDescription',
                    'params' => $version !== '' ? array('version' => $version) : array(),
                ),
                'dismiss' => 'forever',
                'action' => array('type' => 'program', 'program' => 'whatsNew'),
            ));
        }

        /** core: today's tip, always there and never counted */
        public static function tipSource($ctx)
        {
            $pool = self::tipPool();
            $tip = $pool !== null ? self::tipOfTheDay($pool['items'], isset($ctx['now']) ? $ctx['now'] : time()) : null;
            if (!is_array($tip) || !isset($tip['label']) || !is_string($tip['label']) || $tip['label'] === '') {
                return array();
            }
            return array(array(
                'id' => 'tip-of-the-day',
                'kind' => 'tip',
                'severity' => 'info',
                'icon' => 'icons:lightbulb-outline',
                'title' => 'Tip of the day',
                'description' => $tip['label'],
                'i18n' => array('title' => 'tipOfTheDay'),
                'dismiss' => 'never',
                'counts' => false,
                'action' => array(
                    'type' => 'program',
                    'program' => 'tips',
                    'args' => array('uuid' => isset($tip['uuid']) ? (string) $tip['uuid'] : ''),
                ),
            ));
        }

        /** GET v1/notifications/whats-new */
        public static function whatsNew()
        {
            $latest = self::latestRelease();
            return array(
                'version' => self::version(),
                'types' => $latest !== null ? $latest['types'] : array(),
                'release' => $latest !== null ? $latest['release'] : null,
            );
        }

        /** GET v1/notifications/tips */
        public static function tips($now)
        {
            $pool = self::tipPool();
            $today = $pool !== null ? self::tipOfTheDay($pool['items'], $now) : null;
            return array(
                'types' => $pool !== null ? $pool['types'] : array(),
                'items' => $pool !== null ? $pool['items'] : array(),
                'today' => (is_array($today) && isset($today['uuid'])) ? (string) $today['uuid'] : '',
            );
        }
    }
}
