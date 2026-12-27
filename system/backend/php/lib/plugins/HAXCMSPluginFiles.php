<?php
/**
 * Files a plugin writes into a site's folder ($ctx->files->writeManaged) and declares in its manifest's managedFiles:
 * a calendar feed, a data export. When the plugin is turned off for the site they are taken away, so neither the web
 * server, which sends any file that is there, nor a static copy goes on giving out old ones.
 *
 * Also a file of a package a plugin unpacked into its folder of files/haxcms-managed/packages/ (a SCORM course):
 * packageFile.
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

    // Security (SEC-UPLOAD): a package is somebody else's HTML and JavaScript. It runs in an origin of its own: no
    // allow-same-origin, ever, so it cannot reach the site's sessions, storage or API, inside a frame or opened on its
    // own. Core decides this header; a plugin cannot loosen it.
    const PACKAGE_CSP = 'sandbox allow-scripts allow-forms allow-modals allow-popups allow-downloads';

    /**
     * Content types packages are made of. No charset: a page says its own, and a script or style follows the page.
     * Anything else is sent as plain bytes.
     */
    const PACKAGE_TYPES = [
        'html' => 'text/html', 'htm' => 'text/html', 'xhtml' => 'application/xhtml+xml', 'css' => 'text/css',
        'js' => 'text/javascript', 'mjs' => 'text/javascript', 'json' => 'application/json', 'xml' => 'application/xml',
        'txt' => 'text/plain', 'vtt' => 'text/vtt', 'svg' => 'image/svg+xml', 'png' => 'image/png',
        'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'avif' => 'image/avif', 'ico' => 'image/x-icon', 'mp3' => 'audio/mpeg', 'm4a' => 'audio/mp4',
        'ogg' => 'audio/ogg', 'wav' => 'audio/wav', 'mp4' => 'video/mp4', 'webm' => 'video/webm',
        'ogv' => 'video/ogg', 'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
        'otf' => 'font/otf', 'wasm' => 'application/wasm', 'pdf' => 'application/pdf',
    ];

    /**
     * Each plugin's packages are in a folder of its own, named by its id. It is below haxcms-managed/, so the media
     * library never lists what is in them.
     */
    const PACKAGES_DIR = 'files/haxcms-managed/packages';

    /**
     * A file of a package the plugin unpacked into the site, by its path below the plugin's own package folder; null
     * when there is none, the plugin is off or its manifest does not say unpacksPackages. A link is never followed out.
     * @return null|array{file: string, type: string}
     */
    public static function packageFile($siteDirectory, $plugin, $path)
    {
        $rel = (string) $path;
        if (!$siteDirectory || !$plugin || $plugin->status !== 'active' || ($plugin->manifest['unpacksPackages'] ?? null) !== true
            || !preg_match('/^[a-z][a-z0-9-]*$/D', (string) ($plugin->manifest['id'] ?? '')) || !preg_match('#^[A-Za-z0-9._/-]+$#D', $rel)) {
            return null;
        }
        foreach (explode('/', $rel) as $part) {
            if ($part === '' || $part[0] === '.') {
                return null;
            }
        }
        $root = realpath($siteDirectory . '/' . self::PACKAGES_DIR . '/' . $plugin->manifest['id']);
        $file = $root === false ? false : realpath("$root/$rel");
        if ($root === false || $file === false || !is_file($file) || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0) {
            return null;
        }
        return ['file' => $file, 'type' => self::PACKAGE_TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream'];
    }

    /**
     * The headers every package file is sent with. The page runs in an opaque origin, so its own scripts, fonts and
     * data are cross-origin requests to it: CORS and CORP let those through. They are public files either way.
     * @return array<string, string>
     */
    public static function packageHeaders($type)
    {
        return [
            'Content-Type' => $type,
            'Content-Security-Policy' => self::PACKAGE_CSP,
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex',
            'Access-Control-Allow-Origin' => '*',
            'Cross-Origin-Resource-Policy' => 'cross-origin',
            'Cache-Control' => 'public, max-age=300',
            'Accept-Ranges' => 'bytes',
        ];
    }

    /**
     * The part of a file one Range header asks for: [first, last], null for the whole file (no range, several, or one
     * this does not read), false when it starts past the end (416). A browser asks for a video in parts.
     * @return array{0: int, 1: int}|null|false
     */
    public static function byteRange($header, $size)
    {
        if (!is_string($header) || !preg_match('/^bytes=(\d{0,15})-(\d{0,15})$/D', trim($header), $m) || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        if ($m[1] === '') {
            $first = max(0, $size - (int) $m[2]);
            return (int) $m[2] === 0 || $size === 0 ? false : [$first, $size - 1];
        }
        $first = (int) $m[1];
        $last = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        if ($first >= $size) {
            return false;
        }
        return $last < $first ? null : [$first, $last];
    }
}
