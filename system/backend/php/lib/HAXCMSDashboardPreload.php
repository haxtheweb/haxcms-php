<?php
/**
 * The dashboard page (index.php, app-hax) can render nothing until every
 * module app-hax imports has loaded. Unbundled, those imports are found one
 * level at a time: the browser learns about a module only after the one
 * importing it arrives, so a deep import tree costs one round trip per level
 * before the first paint. The server already knows the whole tree from
 * wc-registry-graph.json (the file sites use for their shell preloads), so
 * index.php lists every module up front and the browser fetches them in
 * parallel.
 *
 * haxcms-nodejs does the same in src/lib/dashboardIndex.js; change both
 * together.
 */
class HAXCMSDashboardPreload
{
    /**
     * What the dashboard needs before its first paint: app-hax and everything
     * it imports, the element autoloader the page runs (build.js), and the
     * modules app-hax imports as soon as it renders (firstUpdated).
     */
    const ENTRIES = array(
        '@haxtheweb/app-hax/app-hax.js',
        '@haxtheweb/wc-autoload/wc-autoload.js',
        '@haxtheweb/dynamic-import-registry/dynamic-import-registry.js',
        '@haxtheweb/app-hax/lib/v2/app-hax-toast.js',
        '@haxtheweb/app-hax/lib/v2/app-hax-darkmode-toggle.js',
        '@haxtheweb/haxcms-elements/lib/core/ui/app-hax-user-menu-button.js',
    );

    /**
     * Used when wc-registry-graph.json is missing or does not know app-hax:
     * the list the page has always shipped.
     */
    const FALLBACK = array(
        '@haxtheweb/dynamic-import-registry/dynamic-import-registry.js',
        '@haxtheweb/wc-autoload/wc-autoload.js',
        '@haxtheweb/app-hax/app-hax.js',
        'lit/index.js',
        'mobx/dist/mobx.esm.js',
        '@haxtheweb/app-hax/lib/v2/AppHaxStore.js',
        '@haxtheweb/app-hax/lib/v2/AppHaxBackendAPI.js',
        '@haxtheweb/app-hax/lib/v2/AppHaxRouter.js',
    );

    /**
     * The core's own wc-registry-graph.json. Read from the install, never
     * fetched: the dashboard is served by this install, and under HAXiam
     * HAXCMS_ROOT points at a user folder that has no graph of its own.
     */
    public static function defaultGraphPath()
    {
        return dirname(__DIR__, 4) . '/wc-registry-graph.json';
    }

    /**
     * The decoded graph, or an empty array when it cannot be read.
     */
    public static function loadGraph($graphPath)
    {
        if (!is_string($graphPath) || $graphPath === '' || preg_match('/^[a-z][a-z0-9+.-]*:\/\//i', $graphPath) === 1) {
            return array();
        }
        if (!is_file($graphPath)) {
            return array();
        }
        $raw = @file_get_contents($graphPath);
        if ($raw === false) {
            return array();
        }
        $graph = json_decode($raw, true);
        return is_array($graph) ? $graph : array();
    }

    /**
     * Security: a graph path is written into an href attribute, so only plain
     * registry-relative module paths are used: letters, digits and ._-@/
     * only, no parent-directory segment, no leading slash, ending in .js or
     * .mjs.
     */
    public static function isSafeModulePath($value)
    {
        if (!is_string($value) || $value === '') {
            return false;
        }
        if (preg_match('/^[A-Za-z0-9@._\-\/]+\.m?js$/', $value) !== 1) {
            return false;
        }
        if ($value[0] === '/' || strpos($value, '//') !== false) {
            return false;
        }
        foreach (explode('/', $value) as $segment) {
            if ($segment === '..' || $segment === '.') {
                return false;
            }
        }
        return true;
    }

    /**
     * Every module the dashboard loads before its first paint, in the order a
     * breadth-first walk of the import graph reaches them (entries first,
     * then what they import). Falls back to the fixed list without a usable
     * graph.
     *
     * @return string[] registry-relative paths ("@haxtheweb/.../x.js")
     */
    public static function buildPaths($graph)
    {
        if (
            !is_array($graph) ||
            !isset($graph['paths']) || !is_array($graph['paths']) ||
            !isset($graph['adj']) || !is_array($graph['adj'])
        ) {
            return self::FALLBACK;
        }
        $paths = $graph['paths'];
        $adj = $graph['adj'];
        $pathToIdx = array();
        foreach ($paths as $i => $p) {
            $pathToIdx[(string) $p] = $i;
        }
        // a graph that does not know app-hax is not one to trust for the dashboard
        if (!isset($pathToIdx[self::ENTRIES[0]])) {
            return self::FALLBACK;
        }
        $result = array();
        $seen = array();
        $queue = array();
        foreach (self::ENTRIES as $entry) {
            if (!isset($seen[$entry])) {
                $seen[$entry] = true;
                $result[] = $entry;
                if (isset($pathToIdx[$entry])) {
                    $queue[] = $pathToIdx[$entry];
                }
            }
        }
        for ($q = 0; $q < count($queue); $q++) {
            $key = (string) $queue[$q];
            if (!isset($adj[$key]) || !is_array($adj[$key])) {
                continue;
            }
            foreach ($adj[$key] as $idx) {
                $importPath = isset($paths[$idx]) ? (string) $paths[$idx] : '';
                if ($importPath === '' || isset($seen[$importPath])) {
                    continue;
                }
                $seen[$importPath] = true;
                $result[] = $importPath;
                $queue[] = $idx;
            }
        }
        return array_values(array_filter($result, array(self::class, 'isSafeModulePath')));
    }

    /**
     * The modulepreload links for the given registry-relative paths.
     *
     * @param string[] $paths
     * @param string $base prefix in front of build/ ("./" or a CDN URL)
     */
    public static function render($paths, $base = './')
    {
        $prefix = htmlspecialchars(
            (is_string($base) ? $base : './') . 'build/es6/node_modules/',
            ENT_QUOTES,
            'UTF-8'
        );
        $output = '';
        foreach ($paths as $modulePath) {
            if (!self::isSafeModulePath($modulePath)) {
                continue;
            }
            $output .= '    <link rel="modulepreload" href="' . $prefix . $modulePath . '" crossorigin="anonymous" />' . "\n";
        }
        return $output;
    }
}
