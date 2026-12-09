<?php
/**
 * Parsed OpenAPI spec (site-spec.yaml / system-spec.yaml) shared across
 * requests. EntityRegistry reads entities.yaml through it as well.
 *
 * The specs are ~120KB of YAML and Symfony Yaml takes ~40ms to parse one.
 * They are read on every request (route auth policies, the mutation guard,
 * userToken policies, commit operationIds), and PHP statics only last one
 * request, so every page view, GET and save paid for one to four parses.
 *
 * load() returns the same array Yaml::parse() would, from:
 *   1. an in-request memo, then
 *   2. APCu, when the extension is loaded and enabled (shared by every PHP-FPM
 *      worker, so no file read or JSON decode), keyed by path and SHA-1, then
 *   3. a JSON copy in <_config>/cache/, used only while the SHA-1 stored in
 *      it matches the spec file's current SHA-1 (a changed spec is parsed
 *      again, whatever its mtime), then
 *   4. a fresh parse, which refreshes the APCu entry and the JSON copy.
 *
 * derived() keeps a value computed from a file (a validation result, say)
 * the same way, under the file's SHA-1 plus a variant naming what else the
 * value depends on. Every key carries the SHA-1, so a stale entry can never
 * be served; APCu entries simply age out.
 *
 * The copy is JSON (never PHP code or serialize()), written
 * atomically, and any cache read or write problem falls back to parsing.
 * No cache file is written when there is no _config directory.
 */
class OpenApiSpecCache
{
    private static $memo = array();

    /**
     * @param string $specPath absolute path to an OpenAPI YAML file
     * @return mixed the parsed spec (normally an array); null when the file
     *   is missing, empty, unreadable or no YAML parser is installed.
     *   Invalid YAML throws exactly as Yaml::parse() does.
     */
    public static function load($specPath)
    {
        $specPath = (string) $specPath;
        if (!is_file($specPath)) {
            return null;
        }
        $hash = @sha1_file($specPath);
        if (!is_string($hash)) {
            return null;
        }
        $memoKey = $specPath . "\0" . $hash;
        if (array_key_exists($memoKey, self::$memo)) {
            return self::$memo[$memoKey];
        }
        $apcuKey = 'haxcms:yaml:' . sha1($memoKey);
        $hit = self::apcuFetch($apcuKey);
        if ($hit !== null) {
            self::$memo[$memoKey] = $hit[0];
            return $hit[0];
        }
        $cacheFile = self::getCacheFilePath($specPath);
        if ($cacheFile !== null) {
            $cached = self::readCacheFile($cacheFile, $hash);
            if ($cached !== null) {
                self::$memo[$memoKey] = $cached['spec'];
                self::apcuStore($apcuKey, $cached['spec']);
                return $cached['spec'];
            }
        }
        $contents = @file_get_contents($specPath);
        if (!is_string($contents) || $contents === '') {
            return null;
        }
        if (!class_exists('\\Symfony\\Component\\Yaml\\Yaml')) {
            return null;
        }
        $spec = \Symfony\Component\Yaml\Yaml::parse($contents);
        self::$memo[$memoKey] = $spec;
        self::apcuStore($apcuKey, $spec);
        if ($cacheFile !== null) {
            self::writeCacheFile($cacheFile, $hash, $spec);
        }
        return $spec;
    }

    /**
     * A value computed from one file, kept like load() keeps a parse: memo,
     * APCu, a JSON copy, then $compute($path). $variant names everything else
     * the value depends on (a schema's SHA-1, a format version); a different
     * variant is a different entry. The value must survive a JSON round trip
     * (arrays, strings, numbers, booleans, null), or it is only memoized.
     * A missing file is computed every time and never kept.
     *
     * $dependsOn lists the other files the value depends on, above all the
     * code that computes it: their SHA-1s are part of the key, so an upgrade
     * that changes that code never reads a value the old code computed (the
     * JSON copies outlive upgrades). A missing dependency is never kept.
     *
     * @param string $path absolute path of the file the value comes from
     * @param string $variant what else the value depends on
     * @param callable $compute function (string $path): mixed
     * @param string[] $dependsOn absolute paths of the code (and data) the value depends on
     * @return mixed
     */
    public static function derived($path, $variant, callable $compute, array $dependsOn = array())
    {
        $path = (string) $path;
        $hash = is_file($path) ? @sha1_file($path) : false;
        if (!is_string($hash)) {
            return call_user_func($compute, $path);
        }
        foreach ($dependsOn as $dependency) {
            $dependencyHash = self::fileHash((string) $dependency);
            if ($dependencyHash === null) {
                return call_user_func($compute, $path);
            }
            $hash .= ':' . $dependencyHash;
        }
        $memoKey = $path . "\0" . $hash . "\0" . (string) $variant;
        if (array_key_exists($memoKey, self::$memo)) {
            return self::$memo[$memoKey];
        }
        $apcuKey = 'haxcms:derived:' . sha1($memoKey);
        $hit = self::apcuFetch($apcuKey);
        if ($hit !== null) {
            self::$memo[$memoKey] = $hit[0];
            return $hit[0];
        }
        $keyHash = sha1($hash . "\0" . (string) $variant);
        $cacheFile = self::getCacheFilePath($path . "\0derived\0" . (string) $variant);
        if ($cacheFile !== null) {
            $cached = self::readCacheFile($cacheFile, $keyHash);
            if ($cached !== null) {
                self::$memo[$memoKey] = $cached['spec'];
                self::apcuStore($apcuKey, $cached['spec']);
                return $cached['spec'];
            }
        }
        $value = call_user_func($compute, $path);
        self::$memo[$memoKey] = $value;
        self::apcuStore($apcuKey, $value);
        if ($cacheFile !== null) {
            self::writeCacheFile($cacheFile, $keyHash, $value);
        }
        return $value;
    }

    /** @var array<string, string> SHA-1 of each dependency file, once per request */
    private static $fileHashes = array();

    private static function fileHash($file)
    {
        if (!array_key_exists($file, self::$fileHashes)) {
            $hash = is_file($file) ? @sha1_file($file) : false;
            if (!is_string($hash)) {
                return null;
            }
            self::$fileHashes[$file] = $hash;
        }
        return self::$fileHashes[$file];
    }

    /** @var bool|null null: use APCu when it is loaded and enabled for this SAPI */
    private static $apcuOverride = null;

    /**
     * Tests only: false keeps APCu out (to look at the JSON copy alone), null
     * goes back to using it when available.
     */
    public static function setApcuEnabled($on)
    {
        self::$apcuOverride = $on === null ? null : (bool) $on;
    }

    /**
     * APCu is used only when the extension is loaded and enabled for this SAPI.
     * Security (trust boundary): one APCu segment is shared by every PHP app
     * under the same PHP-FPM master, every pool included, and these entries
     * include the parsed API specs that route auth reads. HAXcms trusts that
     * segment as it trusts its own files, so PHP code HAXcms does not trust
     * runs under its own PHP-FPM master (or with apc.enabled=0 for HAXcms).
     */
    private static function apcuOn()
    {
        static $available = null;
        if ($available === null) {
            $available = function_exists('apcu_enabled') && apcu_enabled();
        }
        return self::$apcuOverride === null ? $available : (self::$apcuOverride && $available);
    }

    /** [value] on a hit (so a cached null or false is still a hit), null on a miss. */
    private static function apcuFetch($key)
    {
        if (!self::apcuOn()) {
            return null;
        }
        $ok = false;
        $value = apcu_fetch($key, $ok);
        return $ok ? array($value) : null;
    }

    private static function apcuStore($key, $value)
    {
        if (self::apcuOn()) {
            // one hour; the key carries the file's SHA-1, so this only frees memory
            @apcu_store($key, $value, 3600);
        }
    }

    /**
     * Forget the in-request memo (tests, or a long-running worker that
     * rewrites a spec). The JSON copies revalidate by hash on their own.
     */
    public static function reset()
    {
        self::$memo = array();
        self::$fileHashes = array();
    }

    /**
     * <_config>/cache/openapi-<sha1 of spec path>.json, or null when there is
     * no _config directory to keep it in.
     */
    public static function getCacheFilePath($specPath)
    {
        $configDirectory = null;
        if (
            isset($GLOBALS['HAXCMS']) && is_object($GLOBALS['HAXCMS']) &&
            isset($GLOBALS['HAXCMS']->configDirectory) &&
            is_string($GLOBALS['HAXCMS']->configDirectory) &&
            $GLOBALS['HAXCMS']->configDirectory !== ''
        ) {
            $configDirectory = $GLOBALS['HAXCMS']->configDirectory;
        } elseif (defined('HAXCMS_ROOT') && is_dir(HAXCMS_ROOT . '/_config')) {
            $configDirectory = HAXCMS_ROOT . '/_config';
        }
        if ($configDirectory === null || !is_dir($configDirectory)) {
            return null;
        }
        return $configDirectory . '/cache/openapi-' . sha1((string) $specPath) . '.json';
    }

    private static function readCacheFile($cacheFile, $hash)
    {
        if (!is_file($cacheFile)) {
            return null;
        }
        $raw = @file_get_contents($cacheFile);
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        $decoded = json_decode($raw, true);
        if (
            !is_array($decoded) ||
            !isset($decoded['sha1']) ||
            !is_string($decoded['sha1']) ||
            !hash_equals($decoded['sha1'], $hash) ||
            !array_key_exists('spec', $decoded)
        ) {
            return null;
        }
        return $decoded;
    }

    private static function writeCacheFile($cacheFile, $hash, $spec)
    {
        $encoded = json_encode(
            array('sha1' => $hash, 'spec' => $spec),
            JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION
        );
        if (!is_string($encoded)) {
            return;
        }
        // only keep a copy that decodes back to exactly what was parsed
        $roundTrip = json_decode($encoded, true);
        if (!is_array($roundTrip) || $roundTrip['spec'] !== $spec) {
            return;
        }
        $dir = dirname($cacheFile);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return;
        }
        $tmpFile = $cacheFile . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmpFile, $encoded, LOCK_EX) === false) {
            @unlink($tmpFile);
            return;
        }
        if (!@rename($tmpFile, $cacheFile)) {
            @unlink($tmpFile);
        }
    }
}
