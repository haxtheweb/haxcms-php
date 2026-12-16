<?php
/**
 * The page a browser gets for a site address that names no site
 * (haxtheweb/issues#3542 A12): /sites/<missing>/ and any page under it.
 * index.php used to answer it with the dashboard shell (the workbench with no
 * message); haxcms-nodejs answered an empty body. Both backends now answer
 * 404 with this same small page, byte for byte the markup of haxcms-nodejs
 * src/lib/missingSitePage.js. It is self-contained: no scripts, no
 * third-party requests, so it renders the same with JavaScript off and never
 * sits on "Loading…".
 *
 * Invariants:
 * - the site name comes from the URL and is HTML-escaped before it is shown,
 *   and shown at most MAX_NAME_LENGTH characters long;
 * - the link back goes to the install's own base path (a path, never a host),
 *   and only a path that starts with one "/" and holds no quote, angle
 *   bracket, backslash or white space is used; anything else links to "/";
 * - a site counts as missing only when no folder of that plain name (no
 *   slash, backslash, NUL, "." or "..") is in the sites directory.
 */
class MissingSitePage
{
    const MAX_NAME_LENGTH = 100;

    private static function safeBasePath($basePath)
    {
        $value = is_string($basePath) ? $basePath : '';
        if (preg_match('/^\/(?!\/)[^"\'<>\\\\\s]*$/', $value) === 1) {
            return substr($value, -1) === '/' ? $value : $value . '/';
        }
        return '/';
    }

    private static function shownName($siteName)
    {
        $name = is_string($siteName) ? $siteName : '';
        $decoded = rawurldecode($name);
        if (mb_check_encoding($decoded, 'UTF-8')) {
            $name = $decoded;
        }
        // control characters are never shown
        $name = trim(preg_replace('/[\x00-\x1f\x7f]/u', '', $name) ?? '');
        if (mb_strlen($name, 'UTF-8') > self::MAX_NAME_LENGTH) {
            $name = mb_substr($name, 0, self::MAX_NAME_LENGTH, 'UTF-8') . '…';
        }
        return $name;
    }

    /**
     * @param string $basePath the install's base path, e.g. "/" or "/hax/"
     * @param string $siteName the site name as it was in the address
     * @return string the HTML page
     */
    public static function render($basePath, $siteName)
    {
        // the same five characters haxcms-nodejs escapes, the same way
        $escape = function ($value) {
            return str_replace(
                array('&', '<', '>', '"', "'"),
                array('&amp;', '&lt;', '&gt;', '&quot;', '&#39;'),
                (string) $value
            );
        };
        $href = $escape(self::safeBasePath($basePath));
        $name = self::shownName($siteName);
        $which = $name === ''
            ? 'There is no site at this address.'
            : 'There is no site named <strong>' . $escape($name) . '</strong> here.';
        return "<!DOCTYPE html>\n" .
            "<html lang=\"en\">\n" .
            "<head>\n" .
            "<meta charset=\"utf-8\">\n" .
            "<meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n" .
            "<meta name=\"robots\" content=\"noindex\">\n" .
            "<title>Site not found</title>\n" .
            "<style>\n" .
            ":root{color-scheme:light dark}\n" .
            "body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;" .
            "font-family:system-ui,-apple-system,'Segoe UI',Roboto,sans-serif;line-height:1.5;" .
            "background:#ffffff;color:#001e44}\n" .
            "main{max-width:36rem;padding:2rem 1.5rem}\n" .
            "h1{font-size:2rem;line-height:1.2;margin:0 0 1rem}\n" .
            "p{font-size:1.125rem;margin:0 0 1.5rem}\n" .
            "a{color:#005fa9;font-weight:700}\n" .
            "a:focus-visible{outline:3px solid currentColor;outline-offset:3px}\n" .
            "@media (prefers-color-scheme:dark){body{background:#001e44;color:#ffffff}a{color:#8fd1ff}}\n" .
            "</style>\n" .
            "</head>\n" .
            "<body>\n" .
            "<main>\n" .
            "<h1>Site not found</h1>\n" .
            "<p>" . $which . " It may have been renamed, archived or deleted.</p>\n" .
            "<p><a href=\"" . $href . "\">Go to your sites</a></p>\n" .
            "</main>\n" .
            "</body>\n" .
            "</html>\n";
    }

    /**
     * Whether an address below a site's folder asks for a page (an HTML
     * response) rather than one of its files: no file extension in its last
     * segment, or .html / .htm.
     */
    public static function isPageAddress($subPath)
    {
        $value = preg_split('/[?#]/', (string) $subPath)[0];
        $slash = strrpos($value, '/');
        $last = $slash === false ? $value : substr($value, $slash + 1);
        $dot = strrpos($last, '.');
        if ($dot === false || $dot === 0) {
            return true;
        }
        return preg_match('/^\.html?$/i', substr($last, $dot)) === 1;
    }

    /**
     * The site name a request asks for when it is a page under a site that
     * does not exist, or null. $sitesDirectory is the folder name sites live
     * in (also reachable as "sites/"); $sitesRoot its path on disk.
     */
    public static function missingSiteName($requestPath, $basePath, $sitesDirectory, $sitesRoot)
    {
        include_once __DIR__ . '/HAXCMSDashboardRoutes.php';
        $relative = HAXCMSDashboardRoutes::relativePath($requestPath, $basePath);
        $parts = explode('/', $relative);
        $prefixes = array('sites');
        if (is_string($sitesDirectory) && $sitesDirectory !== '') {
            $prefixes[] = trim($sitesDirectory, '/');
        }
        if (count($parts) < 2 || !in_array($parts[0], $prefixes, true) || $parts[1] === '') {
            return null;
        }
        $raw = $parts[1];
        $subPath = '/' . implode('/', array_slice($parts, 2));
        if (!self::isPageAddress($subPath)) {
            return null;
        }
        $name = rawurldecode($raw);
        $plain = $name !== '.' && $name !== '..' && preg_match('/[\/\\\\\x00]/', $name) !== 1;
        if ($plain && is_string($sitesRoot) && $sitesRoot !== '' && is_dir(rtrim($sitesRoot, '/') . '/' . $name)) {
            return null;
        }
        return $raw;
    }
}
