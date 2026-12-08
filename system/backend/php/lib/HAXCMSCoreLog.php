<?php
/**
 * Core writes to the log (spec/13 section 7a; haxtheweb/issues#3485).
 *
 * Core hands its own server-side failures to the plugin log, the same way
 * plugins use ctx.log, so a plugin that implements log.sink (the log plugin)
 * sees what went wrong while someone works. Core never names that plugin: an
 * entry goes to HAXCMSPluginSystem::log, which hands it to whichever plugin
 * implements log.sink, or does nothing when none is on. Core keeps writing to
 * error_log as before.
 *
 * Invariants:
 * - logging never changes what a request answers or whether a write fails: an
 *   entry is handed over after the fact, and a failure to log is swallowed;
 * - an entry never holds a request or response body, a header value, a token,
 *   page content, or an absolute path: a file is named by its path inside the
 *   HAXcms root (_sites/<name>/site.json) or the system config folder
 *   (config/...), and a message has those paths replaced the same way;
 * - with plugins off or none active, an entry costs one check.
 *
 * haxcms-nodejs writes the same entries (src/lib/coreLog.js), with the same
 * wording.
 */
class HAXCMSCoreLog
{
    const MESSAGE_MAX = 300;

    /** [absolute root, label], the longest first, so the config folder inside the root is named as config */
    private static function roots()
    {
        $out = array();
        $haxcms = isset($GLOBALS['HAXCMS']) && is_object($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        if ($haxcms && isset($haxcms->configDirectory) && is_string($haxcms->configDirectory) && $haxcms->configDirectory !== '') {
            $real = realpath($haxcms->configDirectory);
            $out[] = array(rtrim($real !== false ? $real : $haxcms->configDirectory, '/'), 'config');
        }
        if (defined('HAXCMS_ROOT')) {
            $real = realpath(HAXCMS_ROOT);
            $out[] = array(rtrim($real !== false ? $real : HAXCMS_ROOT, '/'), '');
        }
        usort($out, function ($a, $b) { return strlen($b[0]) - strlen($a[0]); });
        return $out;
    }

    /** A file's path inside the HAXcms root or the system config folder; never absolute. */
    public static function relativePath($fullPath)
    {
        $full = (string) $fullPath;
        $dir = realpath(dirname($full));
        if ($dir !== false) {
            $full = $dir . '/' . basename($full);
        }
        foreach (self::roots() as $root) {
            list($base, $label) = $root;
            if ($base === '') {
                continue;
            }
            if ($full === $base || strpos($full, $base . '/') === 0) {
                $inside = ltrim(substr($full, strlen($base)), '/');
                return $label !== '' ? ($inside !== '' ? $label . '/' . $inside : $label) : $inside;
            }
        }
        return basename($full);
    }

    /** A message fit for the log: one line, no absolute HAXcms paths, at most 300 characters. */
    public static function cleanMessage($value)
    {
        $text = $value === null ? '' : (string) $value;
        foreach (self::roots() as $root) {
            list($base, $label) = $root;
            if (strlen($base) > 1) {
                $text = str_replace($base . '/', $label !== '' ? $label . '/' : '', $text);
                $text = str_replace($base, $label !== '' ? $label : '.', $text);
            }
        }
        $text = trim(preg_replace('/[\x00-\x1f\x7f]+/', ' ', $text));
        return mb_strlen($text) <= self::MESSAGE_MAX ? $text : mb_substr($text, 0, self::MESSAGE_MAX) . '…';
    }

    private static function errorMessage($error)
    {
        if ($error instanceof Throwable) {
            return self::cleanMessage($error->getMessage());
        }
        return self::cleanMessage($error);
    }

    /**
     * Hand one entry to the log. $site (a HAXCMSSite or null) decides the
     * entry's scope: null is the system. Never throws.
     */
    public static function write($site, $level, $message)
    {
        try {
            include_once __DIR__ . '/plugins/HAXCMSPluginSystem.php';
            return HAXCMSPluginSystem::log($site, $level, self::cleanMessage($message));
        } catch (Throwable $e) {
            return false;
        }
    }

    /** The request being handled, as "METHOD /path", or '' outside a request. */
    public static function currentOperation()
    {
        if (PHP_SAPI === 'cli' && !isset($_SERVER['REQUEST_METHOD'])) {
            return '';
        }
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : '';
        $path = isset($_SERVER['REQUEST_URI']) ? parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH) : '';
        $op = trim($method . ' ' . (is_string($path) ? $path : ''));
        return $op;
    }

    /**
     * A write the fault-injection invariants cover failed (site.json, page
     * content, creating or deleting a page, site settings, an upload): what
     * was being done, the file inside the site, and why. The reason is the
     * error's message, else PHP's last warning.
     */
    public static function writeFailed($action, $fullPath, $error = null)
    {
        $reason = $error !== null ? self::errorMessage($error) : '';
        if ($reason === '') {
            $last = error_get_last();
            $reason = $last && isset($last['message']) ? self::cleanMessage($last['message']) : 'the write did not complete';
        }
        $op = self::currentOperation();
        return self::write(
            null,
            'error',
            ($op !== '' ? $op . ': ' : '') . $action . ' ' . self::relativePath($fullPath) . ' failed: ' . $reason
        );
    }

    /** A site's site.json was refused on load: the site's folder name and why. */
    public static function siteRefused($siteJsonPath, $error)
    {
        $site = basename(dirname((string) $siteJsonPath));
        return self::write(
            null,
            'error',
            'site ' . $site . ': site.json (' . self::relativePath($siteJsonPath) . ') was refused on load: ' . self::errorMessage($error)
        );
    }

    /**
     * An API route answered 5xx: the method, the route, the status and the
     * error's message (the Throwable a handler raised, else the message the
     * envelope sent).
     */
    public static function routeAnswered($status, $route, $message)
    {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : '';
        $reason = self::errorMessage($message);
        return self::write(
            null,
            'error',
            trim($method . ' ' . $route) . ' answered ' . (int) $status . ($reason !== '' ? ': ' . $reason : '')
        );
    }
}
