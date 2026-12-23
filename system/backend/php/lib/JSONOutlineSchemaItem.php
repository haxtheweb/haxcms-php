<?php
include_once dirname(__FILE__) . '/HAXCMSCoreLog.php';
/**
 * JSONOutlineSchemaItem - a single item without an outline of items.
 */

// Guard against double-loading the helper when this class is included in
// isolation (e.g. tests). It mirrors HAXCMSFile::isPathWithinRoot without a
// hard dependency on the full HAXCMS bootstrap.
if (!function_exists('haxcmsPathWithinBase')) {
    function haxcmsPathWithinBase($resolvedPath, $resolvedBase)
    {
        $normalizedPath = rtrim(str_replace('\\', '/', (string) $resolvedPath), '/');
        $normalizedBase = rtrim(str_replace('\\', '/', (string) $resolvedBase), '/');
        if ($normalizedPath === '' || $normalizedBase === '') {
            return false;
        }
        if ($normalizedPath === $normalizedBase) {
            return true;
        }
        return strpos($normalizedPath, $normalizedBase . '/') === 0;
    }
}

class JSONOutlineSchemaItem
{
    public $id;
    public $indent;
    public $location;
    public $slug;
    public $order;
    public $parent;
    public $title;
    public $description;
    public $metadata;
    /**
     * Establish defaults for a new item
     */
    /**
     * @param string|null $id the item's id when the caller already has one
     *   (loading site.json overwrites it right away), so no random id is made
     *   for it: 500 pages were 500 random_bytes() calls per request.
     */
    public function __construct($id = null)
    {
        $this->id = $id !== null ? $id : 'item-' . $this->generateUUID();
        $this->indent = 0;
        $this->location = '';
        $this->slug = '';
        $this->order = 0;
        // top-level items have a null parent (JSON Outline Schema canonical form)
        $this->parent = null;
        $this->title = 'New item';
        $this->description = '';
        $this->metadata = new stdClass();
    }
    /**
     * Load data from the location specified
     */
    public function readLocation($basePath = '')
    {
        // Security (SEC-PATH): reject any location that resolves
        // outside the supplied base directory. The previous single-pass
        // str_replace('../','') is bypassable (e.g. `....//` collapses to
        // `../` after one replacement) and only worked by luck on existing
        // files. realpath() canonicalizes and lets us prove containment.
        if (!is_string($this->location) || $this->location === '') {
            return false;
        }
        if (strpos($this->location, "\0") !== false) {
            return false;
        }
        $candidate = $basePath . $this->location;
        // If the file does not yet exist realpath returns false; fall back to a
        // normalized lexical check so reads of not-yet-created pages still
        // validate, but still reject traversal segments.
        $normalized = str_replace('\\', '/', $candidate);
        if (strpos($normalized, '../') !== false || strpos($normalized, '/..') !== false) {
            return false;
        }
        $resolvedBase = realpath($basePath);
        $resolved = realpath($candidate);
        if ($resolved !== false && $resolvedBase !== false) {
            if (!haxcmsPathWithinBase($resolved, $resolvedBase)) {
                return false;
            }
            return @file_get_contents($resolved);
        }
        // file doesn't exist yet; the normalized lexical check above already
        // rejected traversal, so a safe non-existent read returns false.
        if (file_exists($candidate)) {
            return @file_get_contents($candidate);
        }
        return false;
    }
    /**
     * Load data from the location specified
     */
    public function writeLocation($body, $basePath = '')
    {
        // ensure we have a blank set
        if ($body == '') {
            $body = '<p></p>';
        }
        // Security (SEC-PATH): the destination must stay inside the
        // supplied base directory: no NUL byte or `..` segment, and the real
        // path of the file (or, for a file not created yet, of its folder)
        // is inside the real base path. A symlink is only written through
        // when its real target is inside the base.
        if (!is_string($this->location) || $this->location === '') {
            return false;
        }
        if (strpos($this->location, "\0") !== false) {
            return false;
        }
        $candidate = $basePath . $this->location;
        $normalized = str_replace('\\', '/', $candidate);
        if (strpos($normalized, '../') !== false || strpos($normalized, '/..') !== false) {
            return false;
        }
        // a page location names a file, never a folder
        if (substr($normalized, -1) === '/') {
            return false;
        }
        $resolvedBase = realpath($basePath);
        if ($resolvedBase === false) {
            return false;
        }
        // a page is a regular file: an existing one is overwritten, a missing
        // one is created when its folder exists (no folders are made here).
        // Anything else at the location (a directory, a dangling symlink) is
        // not written and answers false.
        if (file_exists($candidate)) {
            $resolved = realpath($candidate);
            if ($resolved === false || !haxcmsPathWithinBase($resolved, $resolvedBase) || !is_file($resolved)) {
                return false;
            }
            return self::writeBody($resolved, $body);
        }
        if (is_link($candidate)) {
            return false;
        }
        $resolvedFolder = realpath(dirname($candidate));
        if ($resolvedFolder === false || !is_dir($resolvedFolder) || !haxcmsPathWithinBase($resolvedFolder, $resolvedBase)) {
            return false;
        }
        return self::writeBody($resolvedFolder . '/' . basename($candidate), $body);
    }
    /**
     * Invariant: a page file write is atomic, like site.json's
     * (JSONOutlineSchema::writeFileAtomic). A write that fails (a full disk, a
     * quota) answers false and leaves the page visitors see exactly as it was,
     * never empty or cut short. A page file made read-only stays refused: the
     * rename alone would replace it. Mirrors writeLocation in haxcms-nodejs.
     *
     * @return int|false bytes written
     */
    private static function writeBody($file, $body)
    {
        if (file_exists($file) && !is_writable($file)) {
            HAXCMSCoreLog::writeFailed('writing', $file);
            return false;
        }
        include_once dirname(__FILE__) . '/JSONOutlineSchema.php';
        try {
            return JSONOutlineSchema::writeFileAtomic($file, (string) $body);
        } catch (RuntimeException $e) {
            // writeFileAtomic logged it
            return false;
        }
    }
    /**
     * Generate a UUID (RFC 4122 v4).
     *
     * Security (SEC-EXPORT): uses random_bytes (CSPRNG) instead of
     * mt_rand so item/node IDs are not predictable. These IDs are non-secret
     * (exposed in URLs/metadata) but CSPRNG is a strict improvement at no
     * cost, consistent with HAXCMS::generateUUID and
     * SiteRouteUtils::generateUUID.
     */
    private function generateUUID()
    {
        $bytes = random_bytes(16);
        // version 4 (random) in the high nibble of byte 6
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        // variant RFC 4122 (10xx) in the high bits of byte 8
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf(
            '%s%s-%s-%s-%s-%s%s%s',
            str_split(bin2hex($bytes), 4)
        );
    }
}
