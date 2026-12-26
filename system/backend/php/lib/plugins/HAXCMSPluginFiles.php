<?php
/**
 * Files a plugin writes into a site's folder ($ctx->files->writeManaged) and declares in its manifest's managedFiles:
 * a calendar feed, a data export. When the plugin is turned off for the site they are taken away, so neither the web
 * server, which sends any file that is there, nor a static copy goes on giving out old ones.
 *
 * Invariant: a manifest cannot reach anything else. Hidden (.x) and private (_x) folders, uploads, page content,
 * pages, code and every file core writes itself are never a plugin's, whatever it declares.
 *
 * Parity: haxcms-nodejs src/lib/plugins/pluginFiles.js, the same rule. It also decides there which files the server
 * sends; here the web server does.
 */
class HAXCMSPluginFiles
{
    /** Written by core. */
    const CORE_FILES = [
        'site.json', 'manifest.json', 'robots.txt', 'llms.txt', 'rss.xml', 'atom.xml', 'sitemap.xml',
        'sitemap-index.xml', 'lunrsearchindex.json', 'service-worker.js', 'browserconfig.xml', 'push-manifest.json',
        'wc-registry.json', 'build.js', 'build-haxcms.js', 'package.json', 'package-lock.json', 'web.config',
    ];
    const CORE_FOLDERS = [
        'files', 'pages', 'theme', 'custom', 'build', 'assets', 'node_modules', 'docker', 'system', 'x',
    ];

    /** Whether a path in the site folder may be a plugin's own file at all. */
    public static function pluginMayOwn($file)
    {
        $segments = explode('/', strtolower($file));
        $name = end($segments);
        foreach ($segments as $part) {
            if ($part === '' || $part[0] === '.' || $part[0] === '_') {
                return false;
            }
        }
        return !preg_match('/[\\\\\x00]/', $file)
            && !(count($segments) > 1 && in_array($segments[0], self::CORE_FOLDERS, true))
            && !in_array($name, self::CORE_FILES, true)
            // a page goes through the page renderer; code is never sent
            && preg_match('/\.[a-z0-9]+$/D', $name)
            && !preg_match('/\.(html?|xhtml|php\d?|phtml|phar)$/D', $name);
    }

    /** The paths and patterns a manifest declares. */
    private static function patternsOf(array $manifest)
    {
        $out = [];
        foreach ((array) ($manifest['managedFiles'] ?? []) as $entry) {
            $pattern = is_array($entry) ? ($entry['path'] ?? null) : $entry;
            if (is_string($pattern) && $pattern !== '') {
                $out[] = $pattern;
            }
        }
        return $out;
    }

    private static function owns($plugin, $file)
    {
        if (!self::pluginMayOwn($file) || !in_array('output:managedFiles', $plugin->manifest['capabilities'] ?? [], true)) {
            return false;
        }
        foreach (self::patternsOf($plugin->manifest) as $pattern) {
            if (preg_match(HAXCMSPluginEngine::globToRegex($pattern), $file)) {
                return true;
            }
        }
        return false;
    }

    /** The files a plugin declares that are in the site folder now, as paths inside it. */
    private static function filesOf($siteDirectory, $plugin)
    {
        $found = [];
        foreach (self::patternsOf($plugin->manifest) as $pattern) {
            $folder = dirname($pattern);
            // a folder that is itself a pattern is not searched
            if (strpos($folder, '*') !== false || strpos($folder, '..') !== false) {
                continue;
            }
            foreach (@scandir($siteDirectory . '/' . $folder) ?: [] as $name) {
                $file = $folder === '.' ? $name : $folder . '/' . $name;
                $full = $siteDirectory . '/' . $file;
                // a link is not a file here: it is never followed out of the site
                if (is_file($full) && !is_link($full) && self::owns($plugin, $file)) {
                    $found[$file] = true;
                }
            }
        }
        $files = array_map('strval', array_keys($found));
        sort($files, SORT_STRING);
        return $files;
    }

    /**
     * Take a plugin's files out of the site folder. One that another active plugin also declares stays.
     * @return string[] what was removed
     */
    public static function remove($siteDirectory, $plugin, array $plugins)
    {
        $removed = [];
        foreach (self::filesOf($siteDirectory, $plugin) as $file) {
            foreach ($plugins as $other) {
                if ($other->status === 'active' && $other->id !== $plugin->id && self::owns($other, $file)) {
                    continue 2;
                }
            }
            if (@unlink($siteDirectory . '/' . $file)) {
                $removed[] = $file;
            } else {
                error_log("HAXcms plugins: {$plugin->id}: $file could not be removed");
            }
        }
        return $removed;
    }
}
