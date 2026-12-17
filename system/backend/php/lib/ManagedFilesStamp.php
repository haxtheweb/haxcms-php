<?php
include_once dirname(__FILE__) . '/JSONOutlineSchema.php';
/**
 * Managed-files version stamp (haxtheweb/issues#3549): a site refreshes its
 * own managed files on load when the HAXcms that serves it renders them
 * differently from the one that last rebuilt them.
 *
 * Before this, a site's managed files (index.html, build.js, service-worker.js,
 * .htaccess and the rest of getManagedTemplateFiles()) were only rebuilt as a
 * side effect of saving settings, so an upgraded server kept serving the old
 * ones until someone saved.
 *
 * Invariants:
 * - The fingerprint names what decides the rendered output: the HAXcms
 *   version, a hash of the managed-file policy code, and the bytes of every
 *   boilerplate template rebuildManagedFiles() renders. The same install
 *   always gives the same fingerprint; any change to one of those gives a new
 *   one.
 * - The stamp lives in the private config cascade, outside the site folder:
 *   <config>/siteData/<siteUuid>/managed-files.json. A clone, commit or static
 *   build of the site never carries it. The site UUID is the only part of the
 *   path that comes from data and must match SITE_UUID_PATTERN.
 * - A site is refreshed at most once per fingerprint. The stamp is written
 *   with state "started" before the rebuild and "done" after it, and a stamp
 *   naming the current fingerprint in either state means no rebuild. A
 *   rebuild that fails is not retried until the fingerprint changes, so a
 *   broken template can never put a site into a rebuild loop.
 * - No stamp, no rebuild: when the stamp cannot be written (no config
 *   directory, unwritable folder, unusable UUID) the site is left as it is,
 *   because without the stamp every load would rebuild again.
 * - A write is atomic (JSONOutlineSchema::writeFileAtomic).
 * - The fingerprint is hashed once per change on disk: it is kept (APCu when
 *   present, otherwise for the request) under a signature of the inputs'
 *   sizes and modified times, so a request only stats the templates.
 * Mirrors haxcms-nodejs src/lib/managedFilesStamp.js. Keep both in step.
 */
class ManagedFilesStamp
{
    const SITE_UUID_PATTERN = '/^[A-Za-z0-9_-]{1,128}$/';
    const FILE_NAME = 'managed-files.json';
    // part of every fingerprint; bump by hand only when the rebuild changes in
    // a way neither the version, the templates nor ManagedFiles.php shows
    const STAMP_REVISION = 1;
    private static $states = array('started', 'done');
    private static $memo = array();

    /** Where a site's stamp lives, or null when the UUID cannot be used. */
    public static function recordPath($configDirectory, $siteUuid)
    {
        $uuid = is_scalar($siteUuid) ? (string) $siteUuid : '';
        if (!is_string($configDirectory) || $configDirectory === '' || !preg_match(self::SITE_UUID_PATTERN, $uuid)) {
            return null;
        }
        return rtrim($configDirectory, '/') . '/siteData/' . $uuid . '/' . self::FILE_NAME;
    }

    /** The stored stamp, or null when there is none or it cannot be read. */
    public static function readRecord($configDirectory, $siteUuid)
    {
        $file = self::recordPath($configDirectory, $siteUuid);
        if ($file === null || !is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (
            is_array($data) &&
            isset($data['fingerprint']) && is_string($data['fingerprint']) &&
            isset($data['state']) && in_array($data['state'], self::$states, true)
        ) {
            return array(
                'version' => 1,
                'fingerprint' => $data['fingerprint'],
                'state' => $data['state'],
                'at' => (isset($data['at']) && is_string($data['at'])) ? $data['at'] : '',
            );
        }
        return null;
    }

    /**
     * Write the stamp. Answers true when it is on disk, false when it could
     * not be written (the caller must then not rebuild).
     */
    public static function writeRecord($configDirectory, $siteUuid, $fingerprint, $state, $now = null)
    {
        $file = self::recordPath($configDirectory, $siteUuid);
        if ($file === null || !is_string($fingerprint) || !in_array($state, self::$states, true)) {
            return false;
        }
        $time = is_int($now) ? $now : time();
        try {
            $directory = dirname($file);
            if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
                return false;
            }
            $out = array(
                'version' => 1,
                'fingerprint' => $fingerprint,
                'state' => $state,
                'at' => gmdate('Y-m-d\TH:i:s.000\Z', $time),
            );
            JSONOutlineSchema::writeFileAtomic($file, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Whether a stamp means the site is current for this fingerprint. A
     * "started" stamp counts: that refresh either finished without stamping
     * "done" or failed, and neither is retried for the same fingerprint.
     */
    public static function isCurrent($record, $fingerprint)
    {
        return is_array($record) && is_string($fingerprint) && $fingerprint !== ''
            && $record['fingerprint'] === $fingerprint;
    }

    /** The fingerprint of what decides a rebuild's output. */
    public static function computeFingerprint($boilerplateSiteDir, $templates, $version, $codeFiles = array())
    {
        $ctx = hash_init('sha256');
        hash_update($ctx, 'stamp-revision:' . self::STAMP_REVISION . "\n");
        hash_update($ctx, 'version:' . (string) $version . "\n");
        foreach (self::sortedUnique($templates) as $rel) {
            hash_update($ctx, 'template:' . $rel . ':' . self::fileHash(rtrim($boilerplateSiteDir, '/') . '/' . $rel) . "\n");
        }
        foreach ((array) $codeFiles as $file) {
            hash_update($ctx, 'code:' . basename($file) . ':' . self::fileHash($file) . "\n");
        }
        return hash_final($ctx);
    }

    /**
     * The fingerprint, hashed again only when one of its inputs changed on
     * disk (signature of sizes and modified times).
     */
    public static function fingerprint($boilerplateSiteDir, $templates, $version, $codeFiles = array())
    {
        $parts = array((string) $version);
        foreach (self::sortedUnique($templates) as $rel) {
            $parts[] = self::statPart(rtrim($boilerplateSiteDir, '/') . '/' . $rel);
        }
        foreach ((array) $codeFiles as $file) {
            $parts[] = self::statPart($file);
        }
        $signature = hash('sha256', implode('|', $parts));
        if (isset(self::$memo[$signature])) {
            return self::$memo[$signature];
        }
        $apcu = function_exists('apcu_enabled') && apcu_enabled();
        $key = 'haxcms:managed-files-fingerprint:' . $signature;
        if ($apcu) {
            $ok = false;
            $cached = apcu_fetch($key, $ok);
            if ($ok && is_string($cached)) {
                self::$memo[$signature] = $cached;
                return $cached;
            }
        }
        $fingerprint = self::computeFingerprint($boilerplateSiteDir, $templates, $version, $codeFiles);
        self::$memo[$signature] = $fingerprint;
        if ($apcu) {
            apcu_store($key, $fingerprint, 3600);
        }
        return $fingerprint;
    }

    private static function sortedUnique($templates)
    {
        $files = array_values(array_unique(array_map('strval', (array) $templates)));
        sort($files, SORT_STRING);
        return $files;
    }

    private static function fileHash($file)
    {
        if (!is_file($file)) {
            return 'missing';
        }
        $hash = @hash_file('sha256', $file);
        return $hash === false ? 'missing' : $hash;
    }

    private static function statPart($file)
    {
        clearstatcache(true, $file);
        if (!is_file($file)) {
            return $file . ':missing';
        }
        return $file . ':' . filesize($file) . ':' . filemtime($file);
    }
}
