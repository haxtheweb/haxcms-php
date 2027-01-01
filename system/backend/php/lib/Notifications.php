<?php
include_once dirname(__FILE__) . '/PageCheckStatus.php';
include_once dirname(__FILE__) . '/InsightsStore.php';
include_once dirname(__FILE__) . '/LinkRecord.php';
include_once dirname(__FILE__) . '/plugins/HAXCMSPluginSystem.php';
/**
 * Notifications for the workbench bell (haxtheweb/issues#3172).
 *
 * One list, many sources. Core has its own sources (your long-running
 * jobs, page check status of your sites, the release welcome, today's tip);
 * plugins add to the same list through the plugin platform's hooks
 * (lib/plugins/HAXCMSPluginSystem.php): notifications.before.read may drop a
 * core source and notifications.after.read may add or remove items (the
 * logging plugin's "100 errors in the last 24 hours").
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
 * - What's New and tips merge from layers of plain JSON, later layers
 *   replacing earlier ones by uuid: core (app-hax's lib/whats-new in the
 *   local build), this backend's own (system/coreConfig/entities/
 *   notifications), this install's (_config/entities/notifications), then
 *   plugins through announcements.before.read (which layers) and
 *   announcements.after.read (drop or add entries where a runtime
 *   differs). Entries from every layer, and from every plugin, get the same
 *   checks. None of
 *   these carry a version; the release welcome adds the running version
 *   only in this authenticated response.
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
        const ICON = '/^[a-z0-9-]+:[a-z0-9-]+$/';
        const PROGRAM = '/^[A-Za-z][A-Za-z0-9-]{0,63}$/';
        const I18N_KEY = '/^[A-Za-z][A-Za-z0-9.]{0,63}$/';
        const ARG_KEY = '/^[A-Za-z][A-Za-z0-9]{0,31}$/';
        const MAX_TITLE = 120;
        const MAX_DESCRIPTION = 400;
        const MAX_ITEMS_PER_SOURCE = 50;
        const WHATS_NEW_FILE = '@haxtheweb/app-hax/lib/whats-new/whats-new.json';
        const TIPS_FILE = '@haxtheweb/app-hax/lib/whats-new/tips.json';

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

        /** core's own sources, in the order the bell lists them */
        private static function coreSources()
        {
            return array(
                'core.jobs' => array('Notifications', 'jobsSource'),
                'core.account-email' => array('Notifications', 'accountEmailSource'),
                'core.page-check' => array('Notifications', 'pageCheckSource'),
                'core.stale-pages' => array('Notifications', 'stalePagesSource'),
                'core.broken-links' => array('Notifications', 'brokenLinksSource'),
                'core.release' => array('Notifications', 'releaseSource'),
                'core.tips' => array('Notifications', 'tipSource'),
            );
        }

        /** what a plugin sees as the user: the limited record (spec/06) */
        private static function hookUser($ctx)
        {
            return (is_array($ctx) && !empty($ctx['user'])) ? array('name' => (string) $ctx['user']) : null;
        }

        /**
         * What a notifications.after.read subscriber returned, made safe:
         * items core already had stay exactly as they were (matched by id),
         * anything new is normalized as the plugin's own (id
         * "<plugin>/<id>"), at most MAX_ITEMS_PER_SOURCE of them; anything
         * else keeps the previous list
         */
        public static function checkPluginItems($next, $pluginId, $previous)
        {
            if (!is_array($next) || !isset($next['items']) || !is_array($next['items'])) {
                return $previous;
            }
            $had = array();
            foreach ($previous['items'] as $i) {
                $had[$i['id']] = $i;
            }
            $items = array();
            $seen = array();
            $added = 0;
            foreach ($next['items'] as $raw) {
                $item = (is_array($raw) && isset($raw['id']) && is_string($raw['id']) && isset($had[$raw['id']])) ? $had[$raw['id']] : null;
                if ($item === null) {
                    if ($added >= self::MAX_ITEMS_PER_SOURCE) {
                        continue;
                    }
                    $item = self::normalizeItem($pluginId, $raw);
                    $added++;
                }
                if ($item !== null && !isset($seen[$item['id']])) {
                    $seen[$item['id']] = true;
                    $items[] = $item;
                }
            }
            return array('items' => $items);
        }

        /**
         * Every source's items, normalized; worst first, then in source order.
         * @param array $ctx array('user' => string, 'now' => int)
         */
        public static function collect($ctx)
        {
            $core = self::coreSources();
            $hookOpts = array(
                'user' => self::hookUser($ctx),
                'now' => (is_array($ctx) && isset($ctx['now'])) ? $ctx['now'] : null,
            );
            // a plugin may leave out a core source (notifications.before.read)
            $asked = HAXCMSPluginSystem::fire('notifications.before.read', array('sources' => array_keys($core)), $hookOpts + array(
                'check' => function ($next, $pluginId, $previous) {
                    if (!is_array($next) || !isset($next['sources']) || !is_array($next['sources'])) {
                        return $previous;
                    }
                    return array('sources' => array_values(array_filter($previous['sources'], function ($id) use ($next) {
                        return in_array($id, $next['sources'], true);
                    })));
                },
            ));
            $out = array();
            $seen = array();
            foreach ($asked['sources'] as $source) {
                $fn = $core[$source];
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
            // plugins add or remove items (notifications.after.read); what they
            // add is checked like any source's and namespaced by the plugin's id
            $after = HAXCMSPluginSystem::fire('notifications.after.read', array('items' => $out), $hookOpts + array(
                'check' => array('Notifications', 'checkPluginItems'),
            ));
            $out = $after['items'];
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

        private static function readJsonFile($file)
        {
            if (!is_string($file) || !is_file($file)) {
                return null;
            }
            $data = json_decode((string) @file_get_contents($file), true);
            return is_array($data) ? $data : null;
        }

        private static function readBuildJson($rel)
        {
            return self::readJsonFile(self::buildFile($rel));
        }

        /** every *.json in a folder, by file name; array() when there is none */
        private static function readLayerDir($dir)
        {
            if (!is_string($dir) || !is_dir($dir)) {
                return array();
            }
            $names = array();
            foreach (scandir($dir) as $name) {
                if (preg_match('/^[A-Za-z0-9._-]+\.json$/', $name) === 1) {
                    $names[] = $name;
                }
            }
            sort($names);
            $out = array();
            foreach ($names as $name) {
                $data = self::readJsonFile($dir . '/' . $name);
                if ($data !== null) {
                    $out[] = $data;
                }
            }
            return $out;
        }

        /** A What's New or tip entry another layer may add: checked, never trusted. */
        private static function normalizeEntry($e, $core)
        {
            if (!is_array($e) || !isset($e['uuid']) || !is_string($e['uuid']) || preg_match(self::ID, $e['uuid']) !== 1
                || !isset($e['type']) || !is_string($e['type'])) {
                return null;
            }
            $label = self::text(isset($e['label']) ? $e['label'] : null, self::MAX_TITLE);
            if ($label === '') {
                return null;
            }
            $out = array(
                'uuid' => $e['uuid'],
                'slug' => (isset($e['slug']) && is_string($e['slug'])) ? self::text($e['slug'], 100) : $e['uuid'],
                'kind' => (isset($e['kind']) && $e['kind'] === 'tip') ? 'tip' : 'update',
                'type' => $e['type'],
                'label' => $label,
                'description' => self::text(isset($e['description']) ? $e['description'] : null, self::MAX_DESCRIPTION),
            );
            $v = isset($e['visual']) ? $e['visual'] : null;
            if (is_array($v) && isset($v['mode']) && $v['mode'] === 'screenshot') {
                $visual = array('mode' => 'screenshot', 'alt' => self::text(isset($v['alt']) ? $v['alt'] : null, 300));
                // a file in app-hax's lib/whats-new/visuals, or (outside core) a URL
                if (isset($v['file']) && is_string($v['file']) && preg_match('/^[a-z0-9][a-z0-9-]*\.(webp|png|jpg|svg)$/', $v['file']) === 1) {
                    $visual['file'] = $v['file'];
                }
                $src = $core ? null : self::safeHref(isset($v['src']) ? $v['src'] : null);
                if ($src !== null) {
                    $visual['src'] = $src;
                }
                if (isset($visual['file']) || isset($visual['src'])) {
                    $out['visual'] = $visual;
                }
            } elseif (is_array($v) && isset($v['mode']) && $v['mode'] === 'element') {
                if (isset($v['tag']) && is_string($v['tag']) && preg_match('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)+$/', $v['tag']) === 1) {
                    $out['visual'] = array('mode' => 'element', 'tag' => $v['tag']);
                }
            }
            if (isset($e['links']) && is_array($e['links'])) {
                $links = array();
                foreach ($e['links'] as $l) {
                    if (is_array($l) && isset($l['url']) && is_string($l['url']) && preg_match('/^https:\/\/\S+$/', $l['url']) === 1) {
                        $title = self::text(isset($l['title']) ? $l['title'] : null, self::MAX_TITLE);
                        if ($title !== '') {
                            $links[] = array('title' => $title, 'url' => $l['url']);
                        }
                    }
                }
                if (count($links) > 0) {
                    $out['links'] = $links;
                }
            }
            return $out;
        }

        private static function putByUuid(&$list, $item)
        {
            foreach ($list as $i => $existing) {
                if ($existing['uuid'] === $item['uuid']) {
                    $list[$i] = $item;
                    return;
                }
            }
            $list[] = $item;
        }

        /** Merge one layer into the content: later layers replace by uuid. */
        private static function mergeLayer(&$content, $layer, $core)
        {
            if (isset($layer['types']) && is_array($layer['types'])) {
                foreach ($layer['types'] as $t) {
                    if (is_array($t) && isset($t['uuid']) && is_string($t['uuid']) && preg_match(self::ID, $t['uuid']) === 1) {
                        self::putByUuid($content['types'], array(
                            'uuid' => $t['uuid'],
                            'key' => self::text(isset($t['key']) ? $t['key'] : null, 64),
                            'label' => self::text(isset($t['label']) ? $t['label'] : null, 64),
                            'description' => self::text(isset($t['description']) ? $t['description'] : null, self::MAX_DESCRIPTION),
                            'icon' => (isset($t['icon']) && is_string($t['icon']) && preg_match(self::ICON, $t['icon']) === 1) ? $t['icon'] : '',
                            'color' => (isset($t['color']) && is_string($t['color']) && preg_match('/^--ddd-primary-\d+$/', $t['color']) === 1) ? $t['color'] : '--ddd-primary-8',
                            'ink' => (isset($t['ink']) && $t['ink'] === 'white') ? 'white' : 'black',
                        ));
                    }
                }
            }
            if (isset($layer['releases']) && is_array($layer['releases'])) {
                foreach ($layer['releases'] as $r) {
                    if (!is_array($r) || !isset($r['uuid']) || !is_string($r['uuid']) || preg_match(self::ID, $r['uuid']) !== 1) {
                        continue;
                    }
                    $at = null;
                    foreach ($content['releases'] as $i => $existing) {
                        if ($existing['uuid'] === $r['uuid']) {
                            $at = $i;
                            break;
                        }
                    }
                    if ($at === null) {
                        $content['releases'][] = array('uuid' => $r['uuid'], 'items' => array());
                        $at = count($content['releases']) - 1;
                    }
                    foreach ((isset($r['items']) && is_array($r['items'])) ? $r['items'] : array() as $e) {
                        $entry = self::normalizeEntry($e, $core);
                        if ($entry !== null && $entry['kind'] === 'update') {
                            self::putByUuid($content['releases'][$at]['items'], $entry);
                        }
                    }
                }
            }
            // core's tips.json names them items; other layers say tips
            $tips = array();
            if (isset($layer['tips']) && is_array($layer['tips'])) {
                $tips = $layer['tips'];
            } elseif ($core && isset($layer['items']) && is_array($layer['items'])) {
                $tips = $layer['items'];
            }
            foreach ($tips as $e) {
                $entry = self::normalizeEntry($e, $core);
                if ($entry !== null && $entry['kind'] === 'tip') {
                    self::putByUuid($content['tips'], $entry);
                }
            }
        }

        /** where this backend's own entries live (in the repo, next to coreConfig) */
        public static function platformDir()
        {
            return dirname(__DIR__, 3) . '/coreConfig/entities/notifications';
        }

        /**
         * What's New and tips from every layer, in order: core (app-hax's
         * lib/whats-new in the local build), this backend's own
         * (system/coreConfig/entities/notifications/*.json), this install's
         * (_config/entities/notifications/*.json), then plugins
         * (announcements.before.read picks the layers,
         * announcements.after.read changes the result).
         * $ctx['platformDir'] lets tests point at their own folder.
         */
        public static function loadContent($ctx)
        {
            $hookOpts = array('now' => (is_array($ctx) && isset($ctx['now'])) ? $ctx['now'] : null);
            $asked = HAXCMSPluginSystem::fire('announcements.before.read', array('layers' => array('core', 'platform', 'install')), $hookOpts + array(
                'check' => function ($next, $pluginId, $previous) {
                    if (!is_array($next) || !isset($next['layers']) || !is_array($next['layers'])) {
                        return $previous;
                    }
                    return array('layers' => array_values(array_filter($previous['layers'], function ($l) use ($next) {
                        return in_array($l, $next['layers'], true);
                    })));
                },
            ));
            $layers = $asked['layers'];
            $content = array('types' => array(), 'releases' => array(), 'tips' => array());
            if (in_array('core', $layers, true)) {
                foreach (array(self::WHATS_NEW_FILE, self::TIPS_FILE) as $rel) {
                    $layer = self::readBuildJson($rel);
                    if ($layer !== null) {
                        self::mergeLayer($content, $layer, true);
                    }
                }
            }
            if (in_array('platform', $layers, true)) {
                $platformDir = (is_array($ctx) && isset($ctx['platformDir'])) ? $ctx['platformDir'] : self::platformDir();
                foreach (self::readLayerDir($platformDir) as $layer) {
                    self::mergeLayer($content, $layer, false);
                }
            }
            $haxcms = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
            if (in_array('install', $layers, true) && $haxcms && isset($haxcms->configDirectory) && is_string($haxcms->configDirectory) && $haxcms->configDirectory !== '') {
                foreach (self::readLayerDir($haxcms->configDirectory . '/entities/notifications') as $layer) {
                    self::mergeLayer($content, $layer, false);
                }
            }
            $out = HAXCMSPluginSystem::fire('announcements.after.read', $content, $hookOpts + array(
                'check' => function ($next, $pluginId, $previous) {
                    return is_array($next) ? $next : $previous;
                },
            ));
            // a plugin's additions get the same checks as any layer's
            $checked = array('types' => array(), 'releases' => array(), 'tips' => array());
            self::mergeLayer($checked, array(
                'types' => (isset($out['types']) && is_array($out['types'])) ? $out['types'] : array(),
                'releases' => (isset($out['releases']) && is_array($out['releases'])) ? $out['releases'] : array(),
                'tips' => (isset($out['tips']) && is_array($out['tips'])) ? $out['tips'] : array(),
            ), false);
            $known = array();
            foreach ($checked['types'] as $t) {
                $known[$t['uuid']] = true;
            }
            $keep = function ($e) use ($known) {
                return isset($known[$e['type']]);
            };
            $releases = array();
            foreach ($checked['releases'] as $r) {
                $items = array_values(array_filter($r['items'], $keep));
                if (count($items) > 0) {
                    $releases[] = array('uuid' => $r['uuid'], 'items' => $items);
                }
            }
            $checked['releases'] = $releases;
            $checked['tips'] = array_values(array_filter($checked['tips'], $keep));
            return $checked;
        }

        /** The newest release's What's New entries, or null. */
        public static function latestRelease($ctx = array())
        {
            $content = self::loadContent($ctx);
            if (count($content['releases']) === 0) {
                return null;
            }
            return array('types' => $content['types'], 'release' => $content['releases'][0]);
        }

        /** The tip pool, or null. */
        public static function tipPool($ctx = array())
        {
            $content = self::loadContent($ctx);
            if (count($content['tips']) === 0) {
                return null;
            }
            return array('types' => $content['types'], 'items' => $content['tips']);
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
        /**
         * What the bell says for each kind of job (haxtheweb/issues#3460); a
         * kind that is not listed here is not shown.
         */
        private static function jobText()
        {
            return array(
                'site-download' => array(
                    'icon' => 'icons:file-download',
                    'working' => array('title' => 'Downloading a site', 'key' => 'jobSiteDownload'),
                    'steps' => array(
                        'collect' => array('text' => 'Getting the site ready', 'key' => 'jobStepCollect'),
                        'zip' => array('text' => 'Zipping the site', 'key' => 'jobStepZip'),
                    ),
                    'done' => array('title' => '{name} is ready', 'key' => 'jobSiteDownloadReady'),
                    'doneDescription' => array('text' => 'Download it', 'key' => 'jobDownloadIt'),
                    'failed' => array('title' => 'The site download stopped', 'key' => 'jobSiteDownloadFailed'),
                ),
            );
        }

        /** One job (as the client sees it) as a bell item, or null when the bell has nothing to say. */
        public static function jobItem($job)
        {
            $all = self::jobText();
            $kind = is_array($job) && isset($job['kind']) ? (string) $job['kind'] : '';
            $state = is_array($job) && isset($job['state']) ? (string) $job['state'] : '';
            if (!isset($all[$kind]) || $state === 'cancelled') {
                return null;
            }
            $words = $all[$kind];
            $base = array(
                'id' => (string) $job['id'],
                'kind' => 'job',
                'icon' => $words['icon'],
                // comes back (as ready or stopped) once a running job finishes
                'fingerprint' => $state === 'queued' ? 'working' : $state,
            );
            if ($state === 'queued' || $state === 'working') {
                $stepName = isset($job['step']) && is_string($job['step']) ? $job['step'] : '';
                $step = $stepName !== '' && isset($words['steps'][$stepName]) ? $words['steps'][$stepName] : null;
                $i18n = array('title' => $words['working']['key']);
                if ($step) {
                    $i18n['description'] = $step['key'];
                }
                $jobPart = array('state' => 'working', 'step' => $step ? $step['text'] : '');
                if (isset($job['progress']['total']) && $job['progress']['total']) {
                    $jobPart['progress'] = $job['progress']['done'] / $job['progress']['total'];
                }
                return array_merge($base, array(
                    'severity' => 'info',
                    'title' => $words['working']['title'],
                    'description' => $step ? $step['text'] : '',
                    'i18n' => $i18n,
                    'dismiss' => 'never',
                    'counts' => false,
                    'job' => $jobPart,
                ));
            }
            if ($state === 'done') {
                $result = isset($job['result']) && is_array($job['result']) ? $job['result'] : array();
                // the site by its title, as every other message names it (an
                // older job has only the file's name)
                $name = !empty($result['title']) ? (string) $result['title'] : (isset($result['name']) ? (string) $result['name'] : '');
                $href = isset($result['link']) ? (string) $result['link'] : '';
                return array_merge($base, array(
                    'severity' => 'info',
                    'title' => str_replace('{name}', $name, $words['done']['title']),
                    'description' => $words['doneDescription']['text'],
                    'i18n' => array(
                        'title' => $words['done']['key'],
                        'description' => $words['doneDescription']['key'],
                        'params' => array('name' => $name),
                    ),
                    'dismiss' => 'forever',
                    'toast' => true,
                    'job' => array('state' => 'done'),
                    'action' => $href !== '' ? array('type' => 'link', 'href' => $href) : null,
                ));
            }
            return array_merge($base, array(
                'severity' => 'error',
                'icon' => 'icons:error',
                'title' => $words['failed']['title'],
                'description' => isset($job['error']) ? (string) $job['error'] : '',
                'i18n' => array('title' => $words['failed']['key']),
                'dismiss' => 'forever',
                'toast' => true,
                'job' => array('state' => 'failed'),
            ));
        }

        /**
         * core: the person's own long-running jobs (haxtheweb/issues#3460).
         * Reading them settles them the way GET /jobs does (a stalled job is
         * failed), and starts any queued job that has a free slot.
         */
        public static function jobsSource($ctx)
        {
            $user = is_array($ctx) && !empty($ctx['user']) ? (string) $ctx['user'] : '';
            if ($user === '') {
                return array();
            }
            include_once dirname(__FILE__) . '/HAXCMSJobKinds.php';
            $jobs = HAXCMSJobs::forHAXCMS($GLOBALS['HAXCMS']);
            $listed = $jobs->listJobs($user);
            HAXCMSJobs::runLater($jobs, $listed['next']);
            $items = array();
            foreach ($listed['jobs'] as $job) {
                $item = self::jobItem($job);
                if ($item !== null) {
                    $items[] = $item;
                }
            }
            return $items;
        }

        /** your sites, by folder name: name => its site.json */
        private static function readSites()
        {
            $haxcms = $GLOBALS['HAXCMS'];
            $dir = HAXCMS_ROOT . '/' . $haxcms->sitesDirectory;
            if (!is_dir($dir)) {
                return array();
            }
            $names = scandir($dir);
            sort($names);
            $sites = array();
            foreach ($names as $name) {
                if ($name === '' || $name[0] === '.') {
                    continue;
                }
                $file = $dir . '/' . $name . '/site.json';
                if (!is_file($file)) {
                    continue;
                }
                $site = json_decode((string) @file_get_contents($file));
                if (is_object($site) && isset($site->id) && is_string($site->id) && $site->id !== '') {
                    $sites[$name] = $site;
                }
            }
            return $sites;
        }

        /** core: page check findings on your sites (the same roll-up as listSites) */
        public static function pageCheckSource($ctx)
        {
            $haxcms = $GLOBALS['HAXCMS'];
            $items = array();
            foreach (self::readSites() as $name => $site) {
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
                    'title' => (isset($site->title) && is_string($site->title) && $site->title !== '') ? $site->title : (string) $name,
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

        /**
         * core: pages nobody has saved in a while, on sites where someone
         * asked to be reminded (Reports > Freshness, haxtheweb/issues#3574).
         * Worked out from the dates in site.json when the bell is read, so it
         * needs no scheduled job.
         */
        public static function stalePagesSource($ctx)
        {
            $haxcms = $GLOBALS['HAXCMS'];
            $now = (is_array($ctx) && isset($ctx['now']) && is_int($ctx['now'])) ? $ctx['now'] : time();
            $items = array();
            foreach (self::readSites() as $name => $site) {
                $record = InsightsStore::readRecord($haxcms->configDirectory, $site->id);
                $days = isset($record['settings']['reminderDays']) ? $record['settings']['reminderDays'] : 0;
                $count = $days ? InsightsStore::stalePages(isset($site->items) ? $site->items : array(), $days, $now) : 0;
                if ($count === 0) {
                    continue;
                }
                $items[] = array(
                    'id' => 'site.' . $site->id,
                    'kind' => 'status',
                    'severity' => 'info',
                    'icon' => 'icons:update',
                    'title' => (isset($site->title) && is_string($site->title) && $site->title !== '') ? $site->title : (string) $name,
                    'description' => $count === 1 ? '1 page not saved in ' . $days . ' days' : $count . ' pages not saved in ' . $days . ' days',
                    'i18n' => array(
                        'description' => $count === 1 ? 'stalePagesOne' : 'stalePages',
                        'params' => array('count' => $count, 'days' => $days),
                    ),
                    // a new interval is a new question; another page aging in is not
                    'fingerprint' => 'days-' . $days,
                    'dismiss' => 'snooze',
                    'action' => array(
                        'type' => 'link',
                        'href' => $haxcms->basePath . $haxcms->sitesDirectory . '/' . $name . '/?admin=reports-freshness',
                    ),
                );
            }
            return $items;
        }

        /**
         * core: an account with no confirmed email address, which a forgotten
         * password would lock out (haxtheweb/issues#3335). Says so once mail
         * works; before that, only to someone who gave an address while
         * installing. Never on HAXiam, where people sign in somewhere else.
         */
        public static function accountEmailSource($ctx)
        {
            include_once dirname(__FILE__) . '/HAXCMSAccountEmail.php';
            $haxcms = $GLOBALS['HAXCMS'];
            // the name as signed in with: $ctx['user'] is its machine name, and
            // the address is kept under "Jo.Owner", not "jo-owner"
            $user = method_exists($haxcms, 'getAuthenticatedUserName') ? (string) $haxcms->getAuthenticatedUserName(true) : '';
            if ($user === '') {
                $user = is_array($ctx) && !empty($ctx['user']) ? (string) $ctx['user'] : '';
            }
            if ($user === '' || !HAXCMSReauthentication::isAvailable($haxcms) || !MagicLinkService::isEnabled($haxcms)) {
                return array();
            }
            $account = HAXCMSAccountEmail::describe($haxcms, $user);
            $asked = $account['suggested'] !== '' || $account['pending'] !== '';
            $ready = HAXCMSMail::isAvailable($haxcms);
            if ($account['email'] !== '' || (!$ready && !$asked)) {
                return array();
            }
            $item = array(
                'id' => 'address',
                'kind' => 'status',
                'severity' => 'info',
                'icon' => 'communication:email',
                // set up, confirm and add are three different questions
                'fingerprint' => !$ready ? 'set-up' : ($asked ? 'confirm' : 'add'),
                'dismiss' => $asked ? 'snooze' : 'forever',
            );
            if (!$ready) {
                return array($item + array(
                    'title' => 'Set up email',
                    'description' => 'HAX can then send you a sign-in link if you forget your password.',
                    'i18n' => array('title' => 'setUpEmail', 'description' => 'yourEmailDescription'),
                    'action' => array('type' => 'program', 'program' => 'systemSettings', 'args' => array('panel' => 'mail')),
                ));
            }
            return array($item + array(
                'title' => $asked ? 'Confirm your email address' : 'Add your email address',
                'description' => 'HAX can then send you a sign-in link if you forget your password.',
                'i18n' => array('title' => $asked ? 'confirmYourEmail' : 'addYourEmail', 'description' => 'yourEmailDescription'),
                'action' => array('type' => 'program', 'program' => 'mySettings', 'args' => array('view' => 'signin')),
            ));
        }

        /**
         * core: outside links that worked and stopped, on sites where someone
         * asked for them to be checked again (Reports > Links,
         * haxtheweb/issues#3574). Goes by the answers already stored: reading
         * the bell checks nothing.
         */
        public static function brokenLinksSource($ctx)
        {
            $haxcms = $GLOBALS['HAXCMS'];
            $items = array();
            foreach (self::readSites() as $name => $site) {
                $record = InsightsStore::readRecord($haxcms->configDirectory, $site->id);
                if (empty($record['settings']['linkRecheckDays'])) {
                    continue;
                }
                $stopped = LinkRecord::stoppedWorking(LinkRecord::readLinks($haxcms->configDirectory, $site->id));
                $count = $stopped['count'];
                if ($count === 0) {
                    continue;
                }
                $items[] = array(
                    'id' => 'site.' . $site->id,
                    'kind' => 'status',
                    'severity' => 'warning',
                    'icon' => 'icons:warning',
                    'title' => (isset($site->title) && is_string($site->title) && $site->title !== '') ? $site->title : (string) $name,
                    'description' => $count === 1 ? '1 outside link stopped working' : $count . ' outside links stopped working',
                    'i18n' => array(
                        'description' => $count === 1 ? 'brokenLinksOne' : 'brokenLinks',
                        'params' => array('count' => $count),
                    ),
                    // comes back when another link stops, not when one is fixed
                    'fingerprint' => 'broke-' . $stopped['newest'],
                    'dismiss' => 'snooze',
                    'action' => array(
                        'type' => 'link',
                        'href' => $haxcms->basePath . $haxcms->sitesDirectory . '/' . $name . '/?admin=reports-links',
                    ),
                );
            }
            return $items;
        }

        /** core: "Welcome to HAX <version>", until you dismiss it */
        public static function releaseSource($ctx)
        {
            $latest = self::latestRelease($ctx);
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
            $pool = self::tipPool($ctx);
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
        public static function whatsNew($ctx = array())
        {
            $latest = self::latestRelease($ctx);
            return array(
                'version' => self::version(),
                'types' => $latest !== null ? $latest['types'] : array(),
                'release' => $latest !== null ? $latest['release'] : null,
            );
        }

        /** GET v1/notifications/tips */
        public static function tips($now, $ctx = array())
        {
            $pool = self::tipPool($ctx);
            $today = $pool !== null ? self::tipOfTheDay($pool['items'], $now) : null;
            return array(
                'types' => $pool !== null ? $pool['types'] : array(),
                'items' => $pool !== null ? $pool['items'] : array(),
                'today' => (is_array($today) && isset($today['uuid'])) ? (string) $today['uuid'] : '',
            );
        }
    }
}
