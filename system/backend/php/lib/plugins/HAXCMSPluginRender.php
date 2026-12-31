<?php
/**
 * The render pipeline (https://github.com/haxtheweb/haxcms-plugins spec/06) over the page output core already builds.
 * Core keeps building its own shell (the site index.php); this runs the plugins' render hooks around it, in the
 * spec's order, and puts what they return into that shell:
 *   render.before                (may answer with a finished document: ctx.respond)
 *   render.before.head, render.after.head            head tags go in before </head>
 *   render.before.content, render.after.content      the page content core places in the shell
 *   render.before.body, render.after.body            body.start right after <body>, body.end before </body>
 *   render.after                 the finished document (stages transform, seal, store)
 * Mirrors haxcms-nodejs src/lib/plugins/pluginRender.js.
 *
 * Invariants:
 * - with plugins off, no engine, or no plugin enabled for the site, nothing runs and core's output is used unchanged;
 *   a page view where no plugin record exists loads no plugin code and reads no page twice; one where records exist
 *   but none is enabled for the site reads those records and nothing else (no manifests, no engine);
 * - a failure in the engine or a plugin never breaks the page: the page is answered as core built it;
 * - core uses a stage's result only while it still has the context's shape (head and body lists of strings, content a
 *   string); otherwise it keeps what it had before that stage;
 * - plugins only add to the shell through these lists; core places them, so a plugin never rewrites core's markup
 *   except through render.after, which sees the whole document.
 */
// the plugin system (and its engine) is loaded only when a plugin record exists: a page view on a HAXcms with no
// plugins turned on loads none of it, as before plugins rendered (mayRun)

class HAXCMSPluginRender
{
    const STAGES = [
        'render.before.head',
        'render.after.head',
        'render.before.content',
        'render.after.content',
        'render.before.body',
        'render.after.body',
    ];

    // the stages that may change a page's content
    const CONTENT_STAGES = ['render.before.content', 'render.after.content'];

    // the meta tag that names where a page's drawn content is, {id} standing for the page's id (spec/07 8.3)
    const PAGE_CONTENT_META = 'hax-plugin-content';
    const PAGE_CONTENT_ADDRESS = 'x/api/v1/plugins/content.html?page={id}';

    // A tag's attributes may hold > inside quotes, so the opening <body> tag is matched by skipping quoted strings
    const BODY_OPEN = '/<body\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/i';

    private static function isStrings($v)
    {
        if (!is_array($v) || ($v !== [] && !array_is_list($v))) {
            return false;
        }
        foreach ($v as $x) {
            if (!is_string($x)) {
                return false;
            }
        }
        return true;
    }

    /** A render context core can use: the shape spec/06 gives it. */
    public static function wellFormed($c)
    {
        return is_array($c)
            && isset($c['head'], $c['content'], $c['body'])
            && self::isStrings($c['head'])
            && is_string($c['content'])
            && is_array($c['body'])
            && isset($c['body']['start'], $c['body']['end'])
            && self::isStrings($c['body']['start'])
            && self::isStrings($c['body']['end']);
    }

    /** The page as the render context carries it. */
    private static function pageRecord($item)
    {
        if (!$item) {
            return null;
        }
        $item = (object) $item;
        return [
            'id' => isset($item->id) ? (string) $item->id : null,
            'title' => isset($item->title) ? (string) $item->title : '',
            'slug' => isset($item->slug) ? (string) $item->slug : '',
            'location' => isset($item->location) ? (string) $item->location : '',
        ];
    }

    /**
     * Who is looking at a page: the user record plugins get as ctx->user, or null for a visitor. A page view carries
     * no bearer token, so this is the session cookie core checks for itself (signature, expiry, the session store).
     * Security: it only lets a plugin show a signed-in person something else (maintenance-mode lets them through). It
     * is never handed to a plugin as a credential, and a page view with a session is never answered from or kept in
     * the page cache (HAXCMSPageCache::carriesCredentials).
     * Mirrors haxcms-nodejs pluginRender.js pageViewUser.
     */
    public static function pageViewUser()
    {
        $haxcms = $GLOBALS['HAXCMS'] ?? null;
        if (!is_object($haxcms) || !method_exists($haxcms, 'getAuthenticatedUserName')) {
            return null;
        }
        try {
            $name = $haxcms->getAuthenticatedUserName(true);
        } catch (\Throwable $e) {
            return null;
        }
        return is_string($name) && $name !== ''
            ? ['id' => $name, 'name' => $name, 'displayName' => $name, 'roles' => ['admin'], 'avatar' => null]
            : null;
    }

    /**
     * Whether a plugin could be on for this site, from the file system alone: a deployment config, a system record or
     * this site's records (spec/03, where HAXCMSPluginRecords keeps them), or development folders. False means no
     * plugin is enabled, so nothing is loaded; true is followed by the real check (HAXCMSPluginSystem::anyOn).
     */
    public static function mayRun($site)
    {
        if (getenv('HAXCMS_PLUGINS') === 'off') {
            return false;
        }
        if (trim((string) getenv('HAXCMS_PLUGIN_DIRS')) !== '') {
            return true;
        }
        if (class_exists('HAXCMSPluginSystem', false)) {
            $config = HAXCMSPluginSystem::configDirOf([]);
        } else {
            $haxcms = $GLOBALS['HAXCMS'] ?? null;
            $config = (is_object($haxcms) && isset($haxcms->configDirectory) && is_string($haxcms->configDirectory) && $haxcms->configDirectory !== '')
                ? rtrim($haxcms->configDirectory, '/')
                : rtrim(defined('HAXCMS_ROOT') ? HAXCMS_ROOT : getcwd(), '/') . '/_config';
        }
        if (is_file("$config/plugins/plugins.yaml") || glob("$config/plugins/*.json")) {
            return true;
        }
        // a single-site deployment also runs what the site's own list names (spec/03, "A site's own plugin list")
        include_once __DIR__ . '/HAXCMSSitePluginList.php';
        if (HAXCMSSitePluginList::hasList($site)) {
            return true;
        }
        $id = (string) ($site->manifest->id ?? '');
        return $id !== '' && strpbrk($id, '/\\*?[') === false && (bool) glob("$config/siteData/$id/plugins/*.json");
    }

    /** A plugin set the render context's cacheable to false (spec/06): the page cache must not keep this page. */
    private static function uncacheable()
    {
        if (class_exists('HAXCMSPageCache', false)) {
            HAXCMSPageCache::skipThisResponse();
        }
    }

    /** Puts what the plugins added into a finished shell: head tags before </head>, body.start and body.end. */
    public static function splice($html, array $c)
    {
        $out = (string) $html;
        if ($c['head']) {
            $tags = implode("\n", $c['head']);
            $at = preg_match('/<\/head\s*>/i', $out, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : -1;
            $out = $at === -1 ? $tags . $out : substr($out, 0, $at) . $tags . "\n" . substr($out, $at);
        }
        if ($c['body']['start']) {
            $markup = implode("\n", $c['body']['start']);
            if (preg_match(self::BODY_OPEN, $out, $m, PREG_OFFSET_CAPTURE)) {
                $end = $m[0][1] + strlen($m[0][0]);
                $out = substr($out, 0, $end) . "\n" . $markup . substr($out, $end);
            } else {
                $out = $markup . $out;
            }
        }
        if ($c['body']['end']) {
            $markup = implode("\n", $c['body']['end']);
            $at = strripos($out, '</body');
            $out = $at === false ? $out . $markup : substr($out, 0, $at) . $markup . "\n" . substr($out, $at);
        }
        return $out;
    }

    /** The render context a page's stages start with (spec/06). */
    private static function contextFor($site, $item, $content, $mode)
    {
        $m = $site->manifest;
        return [
            'site' => [
                'id' => isset($m->id) ? (string) $m->id : null,
                'name' => isset($m->metadata->site->name) ? (string) $m->metadata->site->name : null,
            ],
            'page' => self::pageRecord($item),
            'theme' => isset($m->metadata->theme->element) ? (string) $m->metadata->theme->element : '',
            'mode' => $mode,
            'cacheable' => true,
            'head' => [],
            'content' => is_string($content) ? $content : '',
            'body' => ['start' => [], 'end' => []],
            'html' => null,
        ];
    }

    /** The site's plugins when one that is on may change page content, else null. */
    private static function contentHost($site)
    {
        // a site with no folder of its own is not one plugins can be loaded for (HAXCMSPluginSystem::host)
        if (!$site || !isset($site->manifest, $site->directory, $site->manifest->metadata->site->name) || !self::mayRun($site)) {
            return null;
        }
        try {
            require_once __DIR__ . '/HAXCMSPluginSystem.php';
            if (!HAXCMSPluginSystem::enabled() || !HAXCMSPluginSystem::anyOn($site)) {
                return null;
            }
            $h = HAXCMSPluginSystem::host($site, ['user' => null]);
            if (!$h || !$h->hasActive()) {
                return null;
            }
            foreach (self::CONTENT_STAGES as $stage) {
                if (count($h->subscribers($stage)) > 0) {
                    return $h;
                }
            }
        } catch (\Throwable $e) {
            error_log('HAXcms plugins: render: ' . $e->getMessage());
        }
        return null;
    }

    /**
     * Whether a plugin that is on may change page content on this site. Only then does a page name the address of
     * its drawn content (PAGE_CONTENT_META), so any other site keeps reading its page files directly.
     */
    public static function changesContent($site)
    {
        return self::contentHost($site) !== null;
    }

    /**
     * One page's content as the plugins leave it for a visitor (haxtheweb/issues#3518): the content stages alone,
     * for the front end, which draws a page's content itself on every page change. The page's own content when no
     * plugin runs or one fails. Mirrors haxcms-nodejs pluginRender.js renderContent.
     */
    public static function renderContent($site, $item, $content, $mode)
    {
        $h = $item ? self::contentHost($site) : null;
        if (!$h) {
            return $content;
        }
        try {
            $c = self::contextFor($site, $item, $content, $mode);
            foreach (self::CONTENT_STAGES as $stage) {
                $r = $h->fire($stage, $c);
                if (is_array($r) && isset($r['subject']) && self::wellFormed($r['subject'])) {
                    $c = $r['subject'];
                }
            }
            HAXCMSPluginSystem::settle($h);
            return $c['content'];
        } catch (\Throwable $e) {
            error_log('HAXcms plugins: render: ' . $e->getMessage());
            return $content;
        }
    }

    /**
     * Runs render.before and the head, content and body stages for one page.
     *
     * @param object $site the HAXCMSSite
     * @param object|array|null $item the page
     * @param string|\Closure $content the page content core would place, or a function that reads it: a page view
     *   with no plugin enabled then never reads it here
     * @param string $mode dynamic, preview or publish
     * @return array|null null when no plugin runs (use core's output as it is); ['respond' => html, 'status' => int] when
     *   a plugin answered with a finished document; otherwise ['content' => ..., 'context' => ..., 'host' => ...] for finish().
     */
    public static function start($site, $item, $content, $mode, $user = null, $noPage = false)
    {
        // a site with no folder of its own is not one plugins can be loaded for (HAXCMSPluginSystem::host)
        if (!$site || (!$item && !$noPage) || !isset($site->manifest, $site->directory, $site->manifest->metadata->site->name) || !self::mayRun($site)) {
            return null;
        }
        try {
            require_once __DIR__ . '/HAXCMSPluginSystem.php';
            if (!HAXCMSPluginSystem::enabled() || !HAXCMSPluginSystem::anyOn($site)) {
                return null;
            }
            $h = HAXCMSPluginSystem::host($site, ['user' => $user]);
            if (!$h || !$h->hasActive()) {
                return null;
            }
            if ($content instanceof \Closure) {
                $content = $content();
            }
            $c = self::contextFor($site, $item, $content, $mode);
            $before = $h->fire('render.before', $c);
            if (is_array($before) && array_key_exists('respond', $before) && is_string($before['respond'])) {
                // a plugin answered with its own document: the page cache never keeps it
                self::uncacheable();
                HAXCMSPluginSystem::settle($h);
                return ['respond' => $before['respond'], 'status' => $before['status'] ?? 200];
            }
            if (is_array($before) && isset($before['subject']) && self::wellFormed($before['subject'])) {
                $c = $before['subject'];
            }
            foreach (self::STAGES as $stage) {
                $r = $h->fire($stage, $c);
                if (is_array($r) && isset($r['subject']) && self::wellFormed($r['subject'])) {
                    $c = $r['subject'];
                }
            }
            if (($c['cacheable'] ?? true) === false || $mode !== 'dynamic') {
                self::uncacheable();
            }
            return ['content' => $c['content'], 'context' => $c, 'host' => $h];
        } catch (\Throwable $e) {
            error_log('HAXcms plugins: render: ' . $e->getMessage());
            return null;
        }
    }

    /** Puts the head and body additions into the finished shell and runs render.after; the document to send. */
    public static function finish(array $started, $html)
    {
        $c = $started['context'];
        $spliced = self::splice($html, $c);
        try {
            $c['html'] = $spliced;
            $r = $started['host']->fire('render.after', $c);
            if (is_array($r) && isset($r['subject']) && is_array($r['subject']) && ($r['subject']['cacheable'] ?? true) === false) {
                self::uncacheable();
            }
            HAXCMSPluginSystem::settle($started['host']);
            return (is_array($r) && isset($r['subject']['html']) && is_string($r['subject']['html'])) ? $r['subject']['html'] : $spliced;
        } catch (\Throwable $e) {
            error_log('HAXcms plugins: render.after: ' . $e->getMessage());
            return $spliced;
        }
    }
}
