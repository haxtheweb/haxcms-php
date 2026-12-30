<?php
include_once dirname(__FILE__) . '/SsrfGuard.php';
include_once dirname(__FILE__) . '/MediaSettingsService.php';

// Bulk-import staging shared by the site importers and createSite (#3060).
// HAXCMSFile::isValidBulkImportTmpPath only accepts real files under
// <configDirectory>/tmp/imports, so a remote file is downloaded here first
// and the staged path then takes the same bulk-import save as any other file.
// Mirrors haxcms-nodejs src/lib/stageRemoteFile.js.
if (!function_exists('haxcms_import_get_staging_root')) {
    function haxcms_import_get_staging_root() {
        global $HAXCMS;
        if (!isset($HAXCMS) || !isset($HAXCMS->configDirectory)) {
            return false;
        }
        $root = $HAXCMS->configDirectory . '/tmp/imports';
        if (!is_dir($root)) {
            @mkdir($root, 0755, true);
        }
        if (!is_dir($root)) {
            return false;
        }
        return $root;
    }
}

// Security (SEC-SSRF): staged files are normally consumed (and removed) by
// createSite in a later request; an abandoned import would otherwise leave
// them in the staging root forever. Sweep haxbi_* files older than this.
if (!defined('HAXCMS_IMPORT_STAGED_MAX_AGE')) {
    define('HAXCMS_IMPORT_STAGED_MAX_AGE', 86400);
}

// Security (SEC-SSRF): a staged file only keeps an extension from the one
// upload allowlist (HAXCMSMediaSettingsService::SAFE_UPLOAD_FORMATS).
// Anything else is staged with no extension.
if (!function_exists('haxcms_import_staged_extension')) {
    function haxcms_import_staged_extension($relPath) {
        $ext = strtolower((string) pathinfo((string) $relPath, PATHINFO_EXTENSION));
        if ($ext === '' || !in_array($ext, HAXCMSMediaSettingsService::SAFE_UPLOAD_FORMATS, true)) {
            return '';
        }
        return $ext;
    }
}

// Security (SEC-SSRF): delete staged haxbi_* files older than $maxAge
// seconds. Best-effort; only touches files this module names.
if (!function_exists('haxcms_import_sweep_staging_root')) {
    function haxcms_import_sweep_staging_root($root, $maxAge = HAXCMS_IMPORT_STAGED_MAX_AGE) {
        if (!is_string($root) || $root === '' || !is_dir($root)) {
            return 0;
        }
        $removed = 0;
        $cutoff = time() - (int) $maxAge;
        $entries = @glob($root . '/haxbi_*');
        if (!is_array($entries)) {
            return 0;
        }
        foreach ($entries as $path) {
            if (is_link($path) || !is_file($path)) {
                continue;
            }
            $mtime = @filemtime($path);
            if ($mtime !== false && $mtime < $cutoff && @unlink($path)) {
                $removed++;
            }
        }
        return $removed;
    }
}

// Remove staged files (e.g. on an importer error path). Only paths inside the
// staging root are unlinked.
if (!function_exists('haxcms_import_unlink_staged_files')) {
    function haxcms_import_unlink_staged_files($paths) {
        $root = haxcms_import_get_staging_root();
        if ($root === false || !is_array($paths)) {
            return;
        }
        $realRoot = realpath($root);
        foreach ($paths as $path) {
            if (!is_string($path) || $path === '' || is_link($path)) {
                continue;
            }
            $real = realpath($path);
            if ($real !== false && $realRoot !== false && strpos($real, $realRoot . '/') === 0 && is_file($real)) {
                @unlink($real);
            }
        }
    }
}

// Which hosts have stopped answering during one import. Any answer, a 404 too,
// says a host is there and starts its count again; a refusal of our own (an
// address the SSRF guard blocks, a file over the size limit) says nothing
// about it. Kept the same in haxcms-nodejs (createOfflineHosts).
if (!class_exists('HAXCMSOfflineHosts', false)) {
    class HAXCMSOfflineHosts
    {
        // how many files in a row a host may leave unanswered before the rest are skipped
        const OFFLINE_AFTER = 3;
        private $misses = array();

        private static function hostOf($url)
        {
            $parts = parse_url((string) $url);
            return is_array($parts) && isset($parts['host']) ? strtolower($parts['host']) . (isset($parts['port']) ? ':' . $parts['port'] : '') : '';
        }

        public function gaveUpOn($url)
        {
            $host = self::hostOf($url);
            return isset($this->misses[$host]) && $this->misses[$host] >= self::OFFLINE_AFTER;
        }

        public function answered($url)
        {
            unset($this->misses[self::hostOf($url)]);
        }

        public function failed($url, $error)
        {
            if ($error instanceof \GuzzleHttp\Exception\RequestException && $error->getResponse() !== null) {
                $this->answered($url);
                return;
            }
            if ($error instanceof SsrfGuardException && $error->ssrfCode !== 'SSRF_DNS') {
                return;
            }
            $host = self::hostOf($url);
            $this->misses[$host] = (isset($this->misses[$host]) ? $this->misses[$host] : 0) + 1;
        }
    }
}

// Fetch a remote file via SsrfGuard::safeGuzzleRequest (SSRF-guarded,
// redirects re-validated per hop, IP pinned, byte-capped) and stage it under
// the bulk-import root. Reuses the caller's Guzzle $client. Returns the
// absolute staged path, or false on any fetch/write failure, an over-cap
// body, or an empty body (the file is simply skipped).
// $offline (HAXCMSOfflineHosts) is shared by the files of one import: once its
// host has not answered several times in a row, the rest of that host's files
// are skipped at once, so a website that is gone does not hold the import for
// a timeout per image (haxtheweb/issues#3585).
if (!function_exists('haxcms_import_stage_remote_file')) {
    function haxcms_import_stage_remote_file($client, $url, $relPath, $offline = null) {
        if ($offline !== null && $offline->gaveUpOn($url)) {
            return false;
        }
        $root = haxcms_import_get_staging_root();
        if ($root === false) {
            return false;
        }
        haxcms_import_sweep_staging_root($root);
        // Security (SEC-SSRF): byte cap. The SsrfGuard default (20 MiB) unless
        // the site media settings allow larger uploads, so the import never
        // rejects a file HAXCMSFile::save would have accepted.
        $maxBytes = SsrfGuard::DEFAULT_MAX_RESPONSE_BYTES;
        global $HAXCMS;
        if (class_exists('HAXCMSMediaSettingsService') && isset($HAXCMS)) {
            try {
                $settings = HAXCMSMediaSettingsService::readMediaSettings($HAXCMS);
                if (is_array($settings) && isset($settings['maxUploadSizeMb']) && is_numeric($settings['maxUploadSizeMb'])) {
                    $configured = (int) $settings['maxUploadSizeMb'] * 1024 * 1024;
                    if ($configured > $maxBytes) {
                        $maxBytes = $configured;
                    }
                }
            } catch (\Throwable $e) {
                // keep the default cap
            }
        }
        try {
            $resp  = SsrfGuard::safeGuzzleRequest($client, 'GET', $url, array('max_bytes' => $maxBytes));
            $body  = (string) $resp->getBody();
        } catch (\Exception $e) {
            if ($offline !== null) {
                $offline->failed($url, $e);
            }
            return false;
        }
        if ($offline !== null) {
            $offline->answered($url);
        }
        return haxcms_import_stage_bytes($body, $relPath);
    }
}

// Stage bytes that are already in hand (a file read out of an uploaded site
// zip) the same way: same root, same naming, same exclusive 0600 create.
// Returns the absolute staged path, or false for an empty body or a failed
// write. Mirrors haxcms-nodejs stageFileBuffer.
if (!function_exists('haxcms_import_stage_bytes')) {
    function haxcms_import_stage_bytes($body, $relPath) {
        $root = haxcms_import_get_staging_root();
        if ($root === false || !is_string($body) || $body === '') {
            return false;
        }
        // Security (SEC-SSRF): the extension comes from a caller-supplied
        // path, so only an allowlisted extension is kept.
        $ext      = haxcms_import_staged_extension($relPath);
        $extPart  = ($ext !== '') ? '.' . $ext : '';
        // Security (SEC-UPLOAD, SEC-EXPORT): an unguessable name from a CSPRNG,
        // created exclusively ('x' never follows or reuses an existing path)
        // and readable by the server user only, like haxcms-nodejs
        // stageRemoteFile.js (crypto.randomUUID, flag 'wx', mode 0600)
        $staged   = $root . '/haxbi_' . bin2hex(random_bytes(16)) . $extPart;
        $handle   = @fopen($staged, 'xb');
        if ($handle === false) {
            return false;
        }
        @chmod($staged, 0600);
        $written = @fwrite($handle, $body);
        $closed  = @fclose($handle);
        if ($written !== strlen($body) || !$closed) {
            @unlink($staged);
            return false;
        }
        return $staged;
    }
}
