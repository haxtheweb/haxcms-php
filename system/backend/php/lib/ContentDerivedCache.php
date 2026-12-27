<?php
/**
 * Text derived from a page file's content (the words the search index keeps,
 * the plain text an llms.txt summary is cut from), kept so a rebuild does not
 * derive it again for every page on every save (haxtheweb/issues#3293).
 *
 * Invariants:
 * - a value is reused only for the same input, from the same file, by the
 *   same code: the key is the kind of value, the file it came from ($scope),
 *   the content's xxh128 and the SHA-1s of the files that compute it, so
 *   what a rebuild writes is the same as computing it fresh, and an upgrade
 *   never reads a value old code made;
 * - Security: xxh128 is fast, not collision-resistant. Because the key
 *   includes the file, content made to collide can only reach the text
 *   derived from that same file, which whoever writes it already decides;
 *   no other page or site is affected;
 * - values are kept in APCu when it is on (see the trust boundary noted on
 *   OpenApiSpecCache::apcuOn), and for the request otherwise; nothing goes to
 *   disk;
 * - keeping values never takes the memory the save itself needs: one APCu
 *   answers is not also copied into the request, and the request keeps no
 *   more once it uses half of memory_limit (haxtheweb/issues#3261). Text
 *   that is not kept is derived again, so only the time differs;
 * - only strings are kept; anything else is computed every time.
 * Mirrors src/lib/contentDerivedCache.js in haxcms-nodejs, which keeps the
 * same values for the life of its process.
 */
class ContentDerivedCache
{
    /** characters kept per request before the memo is emptied */
    const MEMO_BUDGET_CHARS = 33554432;
    /** seconds an APCu entry lives; the key changes with the content */
    const APCU_TTL = 86400;

    /** @var array<string, string> */
    private static $memo = array();
    private static $memoChars = 0;
    /** @var array<string, string> SHA-1 of each code file, once per request */
    private static $codeHashes = array();
    /** @var bool|null null: use APCu when it is loaded and enabled */
    private static $apcuOverride = null;

    /**
     * The value $compute($content) gives, from the cache when this kind of
     * value was already derived from the same content by the same code.
     *
     * @param string $kind what the value is ("search", "llms-md", ...)
     * @param string $content the file's content
     * @param callable $compute function (string $content): mixed
     * @param string[] $dependsOn absolute paths of the code and data that compute it
     * @param string $scope the file the content came from (its path)
     * @return mixed
     */
    public static function derive($kind, $content, callable $compute, array $dependsOn = array(), $scope = '')
    {
        $content = (string) $content;
        $code = '';
        foreach ($dependsOn as $file) {
            $hash = self::codeHash((string) $file);
            if ($hash === null) {
                return call_user_func($compute, $content);
            }
            $code .= ':' . $hash;
        }
        // haxtheweb/issues#3293: xxh128 hashes a 1,500-page site's content in
        // about 1 ms; SHA-256 took about 13 ms for each kind of value
        $key = 'haxcms:content:' . (string) $kind . ':' . hash('xxh128', $content) . ':' . sha1($code . "\0" . (string) $scope);
        if (array_key_exists($key, self::$memo)) {
            return self::$memo[$key];
        }
        if (self::apcuOn()) {
            $ok = false;
            $hit = apcu_fetch($key, $ok);
            if ($ok && is_string($hit)) {
                return $hit;
            }
        }
        $value = call_user_func($compute, $content);
        if (is_string($value)) {
            self::remember($key, $value);
            if (self::apcuOn()) {
                @apcu_store($key, $value, self::APCU_TTL);
            }
        }
        return $value;
    }

    /** Forget the in-request memo (tests). */
    public static function reset()
    {
        self::$memo = array();
        self::$memoChars = 0;
        self::$codeHashes = array();
    }

    /** Tests only: false keeps APCu out, null uses it when available. */
    public static function setApcuEnabled($on)
    {
        self::$apcuOverride = $on === null ? null : (bool) $on;
    }

    /** How many values and characters the request memo holds (tests). */
    public static function stats()
    {
        return array('entries' => count(self::$memo), 'chars' => self::$memoChars);
    }

    private static function remember($key, $value)
    {
        if (!self::roomToRemember(memory_get_usage(), self::memoryLimit())) {
            return;
        }
        if (self::$memoChars + strlen($value) > self::MEMO_BUDGET_CHARS) {
            self::$memo = array();
            self::$memoChars = 0;
        }
        self::$memo[$key] = $value;
        self::$memoChars += strlen($value);
    }

    /** Whether a request using $used bytes may keep more ($limit <= 0: no limit) */
    public static function roomToRemember($used, $limit)
    {
        return $limit <= 0 || $used < $limit / 2;
    }

    private static function memoryLimit()
    {
        return ini_parse_quantity((string) ini_get('memory_limit'));
    }

    private static function codeHash($file)
    {
        if (!array_key_exists($file, self::$codeHashes)) {
            $hash = is_file($file) ? @sha1_file($file) : false;
            if (!is_string($hash)) {
                return null;
            }
            self::$codeHashes[$file] = $hash;
        }
        return self::$codeHashes[$file];
    }

    private static function apcuOn()
    {
        static $available = null;
        if ($available === null) {
            $available = function_exists('apcu_enabled') && apcu_enabled();
        }
        return self::$apcuOverride === null ? $available : (self::$apcuOverride && $available);
    }
}
