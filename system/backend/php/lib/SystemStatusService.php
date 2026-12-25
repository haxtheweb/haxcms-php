<?php
include_once dirname(__FILE__) . '/PlatformUpdateService.php';
include_once dirname(__FILE__) . '/MediaSettingsService.php';
include_once dirname(__FILE__) . '/GitHistory.php';

class HAXCMSSystemStatusService
{
    const GITHUB_RELEASES_LATEST_URL = 'https://api.github.com/repos/haxtheweb/haxcms-php/releases/latest';
    const RELEASE_CACHE_TTL_SECONDS = 300;
    const RELEASES_PAGE_URL = 'https://github.com/haxtheweb/haxcms-php/releases';
    const RELEASES_LATEST_URL = 'https://github.com/haxtheweb/haxcms-php/releases/latest';
    const UPLOAD_LIMIT_HELP_URL = 'https://www.php.net/manual/en/ini.core.php#ini.upload-max-filesize';
    const DISCORD_SUPPORT_URL = 'https://discord.gg/aCGxmRHEJP';
    const HAXTHEWEB_URL = 'https://haxtheweb.org';
    const PHP_RELEASES_URL = 'https://www.php.net/releases/';
    const APACHE_URL = 'https://httpd.apache.org/';

    private static function normalizeVersion($value)
    {
        $normalized = trim((string) $value);
        if (strtolower(substr($normalized, 0, 1)) === 'v') {
            $normalized = substr($normalized, 1);
        }
        return $normalized;
    }

    /**
     * The runtime as a person reads it: its name and full version
     * ("PHP 8.4.1"). haxcms-nodejs answers "Node.js 24.21.0" in the same shape.
     */
    private static function getRuntimeVersionLabel()
    {
        return 'PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION;
    }

    private static function getServerVersionLabel()
    {
        if (isset($_SERVER['SERVER_SOFTWARE']) && is_string($_SERVER['SERVER_SOFTWARE']) && trim($_SERVER['SERVER_SOFTWARE']) !== '') {
            return trim($_SERVER['SERVER_SOFTWARE']);
        }
        return 'php-web-server';
    }

    private static function resolveServerVersionLink($serverVersion)
    {
        $normalized = strtolower(trim((string) $serverVersion));
        if ($normalized === '') {
            return '';
        }
        if (strpos($normalized, 'apache') !== false || strpos($normalized, 'httpd') !== false) {
            return self::APACHE_URL;
        }
        return '';
    }

    private static function joinPath($base, $segment)
    {
        $normalizedBase = rtrim((string) $base, '/');
        $normalizedSegment = ltrim((string) $segment, '/');
        if ($normalizedBase === '') {
            return '/' . $normalizedSegment;
        }
        return $normalizedBase . '/' . $normalizedSegment;
    }

    private static function getProcessOwnership()
    {
        $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
        $gid = function_exists('posix_getegid') ? posix_getegid() : null;
        return array(
            'uid' => $uid,
            'gid' => $gid,
        );
    }
    private static function getPHPMemoryLimitLabel()
    {
        $limit = ini_get('memory_limit');
        if (is_string($limit) && trim($limit) !== '') {
            return trim($limit);
        }
        return 'Unknown';
    }
    private static function getUploadLimitLabel()
    {
        $uploadMaxFilesize = ini_get('upload_max_filesize');
        $postMaxSize = ini_get('post_max_size');
        $parts = array();
        if (is_string($uploadMaxFilesize) && trim($uploadMaxFilesize) !== '') {
            $parts[] = 'upload_max_filesize=' . trim($uploadMaxFilesize);
        }
        if (is_string($postMaxSize) && trim($postMaxSize) !== '') {
            $parts[] = 'post_max_size=' . trim($postMaxSize);
        }
        if (count($parts) > 0) {
            return implode(' · ', $parts);
        }
        return 'Unknown';
    }
    // Security (SEC-EXEC): git runs as an argv array through proc_open, never
    // as a shell string, so nothing here is interpreted by a shell.
    private static function detectGitVersion()
    {
        if (!function_exists('proc_open')) {
            return '';
        }
        $gitBin = class_exists('Git') ? Git::get_bin() : '';
        if (!is_string($gitBin) || $gitBin === '') {
            $gitBin = 'git';
        }
        $pipes = array();
        $process = @proc_open(
            array($gitBin, '--version'),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes
        );
        if (!is_resource($process)) {
            return '';
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $statusCode = proc_close($process);
        if ($statusCode === 0 && is_string($output) && trim($output) !== '') {
            return trim($output);
        }
        return '';
    }

    private static function buildDirectoryStatusRow($directory, $processOwnership)
    {
        $key = isset($directory['key']) ? $directory['key'] : 'directory';
        $title = isset($directory['title']) ? $directory['title'] : 'Directory';
        $required = !isset($directory['required']) || $directory['required'] !== false;
        $directoryPath = isset($directory['path']) ? (string) $directory['path'] : '';
        // what the answer calls it (shownFolder); the installer, run by whoever
        // is setting the server up, gives none and shows the full path
        $shownPath = isset($directory['shown']) ? (string) $directory['shown'] : $directoryPath;
        if ($directoryPath === '') {
            return array(
                'key' => $key,
                'tone' => $required ? 'error' : 'warning',
                'title' => $title,
                'value' => 'Unavailable',
                'description' => 'Directory path could not be determined.',
                'required' => $required,
            );
        }
        if (!file_exists($directoryPath)) {
            // archiving a site and downloading one create their folder the first time
            // they run, so a fresh install without them is complete
            if (!empty($directory['createdOnUse'])) {
                return array(
                    'key' => $key,
                    'tone' => 'info',
                    'title' => $title,
                    'value' => 'Not created yet',
                    'description' => 'Created the first time it is needed: ' . $shownPath,
                    'required' => $required,
                );
            }
            return array(
                'key' => $key,
                'tone' => $required ? 'error' : 'warning',
                'title' => $title,
                'value' => 'Missing',
                'description' => 'Expected path: ' . $shownPath,
                'required' => $required,
                'suggestedCommand' => "mkdir -p '" . $shownPath . "'",
            );
        }
        if (!is_dir($directoryPath)) {
            return array(
                'key' => $key,
                'tone' => $required ? 'error' : 'warning',
                'title' => $title,
                'value' => 'Invalid',
                'description' => 'Path exists but is not a directory: ' . $shownPath,
                'required' => $required,
            );
        }
        $writable = is_writable($directoryPath);
        $ownerUid = @fileowner($directoryPath);
        $ownerGid = @filegroup($directoryPath);
        $ownershipComparable = is_numeric($processOwnership['uid']) && is_numeric($processOwnership['gid']);
        $ownerMatchesProcess = !$ownershipComparable || (
            ((int) $ownerUid === (int) $processOwnership['uid']) &&
            ((int) $ownerGid === (int) $processOwnership['gid'])
        );
        $tone = 'ok';
        $value = 'Writable';
        $suggestedCommand = '';
        if (!$writable) {
            $tone = $required ? 'error' : 'warning';
            $value = 'Read-only';
            $suggestedCommand = "chmod 0755 '" . $shownPath . "'";
        }
        else if (!$ownerMatchesProcess) {
            $tone = 'warning';
            $value = 'Writable (owner mismatch)';
            // Issue #2974: propose the command that resolves the permission
            // issue. chown the directory to the web server process owner so
            // HAXcms can write to it. Requires root/sudo when run over SSH.
            if (is_numeric($processOwnership['uid']) && is_numeric($processOwnership['gid'])) {
                $suggestedCommand = 'chown -R ' . (int) $processOwnership['uid'] . ':' . (int) $processOwnership['gid'] . " '" . $shownPath . "'";
            }
        }
        return array(
            'key' => $key,
            'tone' => $tone,
            'title' => $title,
            'value' => $value,
            'description' => 'Path: ' . $shownPath,
            'required' => $required,
            'suggestedCommand' => $suggestedCommand,
        );
    }

    private static function fetchLatestReleaseVersionFromGitHub()
    {
        $release = HAXCMSPlatformUpdateService::fetchLatestRelease();
        if (is_array($release) && isset($release['tag_name']) && is_string($release['tag_name'])) {
            return self::normalizeVersion($release['tag_name']);
        }
        return '';
    }

    /**
     * The haxcms-version status row. $update (HAXCMSPlatformUpdateService)
     * adds the host-managed and checks-off states and flags a missing
     * security fix. Mirrors buildVersionRow in haxcms-nodejs systemStatus.js.
     *
     * @param string $currentVersion
     * @param string $latestVersion
     * @param string $releasePageUrl
     * @param array<string, mixed>|null $update
     * @return array<string, mixed>
     */
    public static function buildVersionRow($currentVersion, $latestVersion, $releasePageUrl, $update = null)
    {
        $managed = is_array($update) && !empty($update['managed']);
        $checksOff = is_array($update) && empty($update['checkEnabled']);
        $advisories = (is_array($update) && !empty($update['security']) && isset($update['advisories']) && is_array($update['advisories']))
            ? $update['advisories']
            : array();
        if ($managed) {
            return array(
                'key' => 'haxcms-version',
                'tone' => 'info',
                'title' => 'HAXcms version',
                'value' => $currentVersion,
                'description' => 'Updates for this install are managed by your host.',
            );
        }
        if ($checksOff) {
            return array(
                'key' => 'haxcms-version',
                'tone' => 'info',
                'title' => 'HAXcms version',
                'value' => $currentVersion,
                'description' => 'Current: ' . $currentVersion . ' · Update checks are turned off (updates.check in config.json).',
                'valueLink' => self::RELEASES_LATEST_URL,
            );
        }
        $versionDescription = 'Current: ' . $currentVersion . ' · Latest: ' . $latestVersion;
        if ($currentVersion !== 'unknown' && $latestVersion !== 'unknown' && $currentVersion !== $latestVersion) {
            $versionDescription .= ' · Update: ' . $releasePageUrl;
        }
        $row = array(
            'key' => 'haxcms-version',
            'tone' => ($currentVersion !== 'unknown' && $latestVersion !== 'unknown' && $currentVersion === $latestVersion) ? 'ok' : 'warning',
            'title' => 'HAXcms version',
            'value' => $currentVersion,
            'description' => $versionDescription,
            'valueLink' => self::RELEASES_LATEST_URL,
        );
        if (count($advisories) > 0) {
            $ids = array();
            $links = array();
            foreach ($advisories as $advisory) {
                $label = $advisory['cve'] !== '' ? $advisory['cve'] : $advisory['id'];
                $ids[] = $label;
                if ($advisory['url'] !== '') {
                    $links[] = array(
                        'url' => $advisory['url'],
                        'label' => $advisory['severity'] !== '' ? $label . ' (' . $advisory['severity'] . ')' : $label,
                    );
                }
            }
            $row['tone'] = 'error';
            $row['description'] .= ' · Security update available: ' . implode(', ', $ids);
            $row['links'] = $links;
        }
        return $row;
    }

    /**
     * Whether Apache's mod_headers is loaded: true/false when PHP runs as an
     * Apache module (apache_get_modules exists), null when it cannot be told
     * (php-fpm, CGI, CLI).
     */
    private static function detectApacheHeadersModule()
    {
        if (!function_exists('apache_get_modules')) {
            return null;
        }
        return in_array('mod_headers', apache_get_modules(), true);
    }

    /**
     * Security (SEC-UPLOAD, SEC-DEPLOY): uploaded markup (html, htm, xhtml,
     * xml, svg) under any files/ directory is served as a download with
     * Content-Security-Policy: sandbox, never rendered inline in the site
     * origin. On PHP that rule lives in web-server config, not in PHP: the
     * shipped .htaccess files cover Apache and LiteSpeed (with mod_headers),
     * scripts/nginx/haxcms-nginx.conf covers nginx, and nothing covers any
     * other server. Returns a status row whenever the rule may not be in
     * force, or null when it is (Apache/LiteSpeed with mod_headers present or
     * not detectable). The key stays nginx-files-html-xss so the admin UI
     * keeps it in its Security group.
     *
     * @param string    $serverVersion       SERVER_SOFTWARE label
     * @param bool|null $headersModuleLoaded mod_headers state, null = unknown
     * @return array|null
     */
    public static function buildUploadMarkupGuardRow($serverVersion, $headersModuleLoaded = null)
    {
        $server = strtolower((string) $serverVersion);
        $rule = 'uploaded .html/.htm/.xhtml/.xml/.svg under /files/ must be sent with Content-Disposition: attachment, X-Content-Type-Options: nosniff and Content-Security-Policy: sandbox';
        if (strpos($server, 'apache') !== false || strpos($server, 'httpd') !== false || strpos($server, 'litespeed') !== false) {
            if ($headersModuleLoaded === false) {
                return array(
                    'key' => 'nginx-files-html-xss',
                    'tone' => 'error',
                    'title' => 'Uploaded HTML protection',
                    'value' => 'mod_headers missing',
                    'description' => 'The HAXcms .htaccess rules need mod_headers: without it, ' . $rule . ' is not enforced and an uploaded .html file renders inline in the site origin. Enable mod_headers (a2enmod headers) and allow .htaccess overrides (AllowOverride FileInfo or All).',
                );
            }
            return null;
        }
        if (strpos($server, 'nginx') !== false) {
            return array(
                'key' => 'nginx-files-html-xss',
                'tone' => 'warning',
                'title' => 'Uploaded HTML protection (nginx)',
                'value' => 'Verify required',
                'description' => 'nginx has no .htaccess; apply the reference location block from scripts/nginx/haxcms-nginx.conf: ' . $rule . '. Place it before any other regex location matching these extensions: `location ~* /files/.*\\.(?:html?|xhtml|xml|svg)$ { add_header Content-Disposition attachment always; add_header X-Content-Type-Options nosniff always; add_header Content-Security-Policy sandbox always; }`.',
            );
        }
        return array(
            'key' => 'nginx-files-html-xss',
            'tone' => 'warning',
            'title' => 'Uploaded HTML protection',
            'value' => 'Not enforced by this server',
            'description' => 'This web server does not read the HAXcms .htaccess files, so ' . $rule . ' is up to its own configuration. Serve HAXcms with Apache, or add that rule to this server (scripts/nginx/haxcms-nginx.conf shows it for nginx).',
        );
    }

    /**
     * haxtheweb/issues#3508: the upload limit row is a warning when the Media
     * setting allows bigger files than PHP accepts (those uploads would pass
     * HAX's check and then fail), info otherwise. $options can pass
     * mediaMaxUploadSizeMb and serverMaxUploadSizeMb (tests); otherwise they
     * are read from the install.
     */
    public static function uploadLimitTone($options = array())
    {
        $info = array(
            'tone' => 'info',
            'description' => 'Increase upload limit via server settings.',
        );
        $server = array_key_exists('serverMaxUploadSizeMb', $options)
            ? $options['serverMaxUploadSizeMb']
            : (class_exists('HAXCMSMediaSettingsService') ? HAXCMSMediaSettingsService::serverUploadLimitMb() : null);
        $media = array_key_exists('mediaMaxUploadSizeMb', $options) ? $options['mediaMaxUploadSizeMb'] : null;
        if (is_null($media) && !array_key_exists('mediaMaxUploadSizeMb', $options)
            && class_exists('HAXCMSMediaSettingsService') && isset($GLOBALS['HAXCMS'])) {
            try {
                $effective = HAXCMSMediaSettingsService::getEffectiveMediaSettings(
                    HAXCMSMediaSettingsService::readMediaSettings($GLOBALS['HAXCMS'])
                );
                $media = isset($effective['maxUploadSizeMb']) ? $effective['maxUploadSizeMb'] : null;
            } catch (Throwable $e) {
                $media = null;
            }
        }
        if (is_numeric($server) && is_numeric($media) && (int) $media > (int) $server) {
            return array(
                'tone' => 'warning',
                'description' => 'Media settings allow uploads up to ' . (int) $media . ' MB, but the server accepts at most ' . (int) $server . ' MB, so larger files fail. Lower the Media setting or raise upload_max_filesize and post_max_size.',
            );
        }
        return $info;
    }

    /**
     * Free space where sites are saved: array(freeBytes, totalBytes), or null
     * when the platform can't say (a disabled function, a missing folder).
     * Free is what this process may use, not what is reserved for root.
     */
    public static function readDiskSpace($directory)
    {
        if (!function_exists('disk_free_space') || !function_exists('disk_total_space')) {
            return null;
        }
        $free = @disk_free_space((string) $directory);
        $total = @disk_total_space((string) $directory);
        if ($free === false || $total === false || $total <= 0) {
            return null;
        }
        return array('freeBytes' => $free, 'totalBytes' => $total);
    }

    /**
     * Security (SEC-ROUTE): how a status answer names a folder: from the
     * HAXcms folder when it is inside it, else by its last part. An API
     * answer never says where HAXcms is installed. Same as haxcms-nodejs
     * systemStatus.js.
     */
    public static function shownFolder($folder, $rootPath)
    {
        $folder = rtrim(str_replace('\\', '/', (string) $folder), '/');
        $root = rtrim(str_replace('\\', '/', (string) $rootPath), '/');
        if ($root !== '' && strpos($folder, $root . '/') === 0) {
            return substr($folder, strlen($root) + 1);
        }
        return basename($folder);
    }

    /**
     * The disk space status row, or null when free space is unknown. An error
     * below 100 MiB free (saves are about to fail), a warning below 1 GiB or
     * 5%. Kept the same as buildDiskSpaceRow in haxcms-nodejs.
     *
     * @param array|null $space readDiskSpace()'s answer
     * @return array|null
     */
    public static function buildDiskSpaceRow($space)
    {
        if (
            !is_array($space) ||
            !isset($space['freeBytes'], $space['totalBytes']) ||
            !is_numeric($space['freeBytes']) ||
            !is_numeric($space['totalBytes']) ||
            $space['freeBytes'] < 0 ||
            $space['totalBytes'] <= 0
        ) {
            return null;
        }
        $free = $space['freeBytes'];
        $total = $space['totalBytes'];
        $mib = 1024 * 1024;
        $gib = 1024 * $mib;
        $size = function ($bytes) use ($mib, $gib) {
            return $bytes >= $gib
                ? number_format($bytes / $gib, 1, '.', '') . ' GiB'
                : (int) floor($bytes / $mib) . ' MiB';
        };
        $tone = 'ok';
        $description = 'Free space on the disk that holds your sites.';
        if ($free < 100 * $mib) {
            $tone = 'error';
            $description = 'The disk that holds your sites is full or nearly full, so saving, uploading and making sites will fail. Free up space on the server.';
        }
        else if ($free < $gib || $free / $total < 0.05) {
            $tone = 'warning';
            $description = 'The disk that holds your sites is running low. Free up space on the server before saves start to fail.';
        }
        return array(
            'key' => 'disk-space',
            'tone' => $tone,
            'title' => 'Disk space',
            'value' => $size($free) . ' free of ' . $size($total) . ' (' . (int) floor($free / $total * 100) . '%)',
            'description' => $description,
        );
    }

    // names the sites whose last change did not reach their history; the first
    // five, so the row stays readable on an install with many sites
    private static function historyFailureDescription($failures)
    {
        $named = array();
        foreach (array_slice($failures, 0, 5) as $failure) {
            $day = substr($failure['since'], 0, 10);
            $named[] = $day !== '' ? $failure['site'] . ' (since ' . $day . ')' : $failure['site'];
        }
        $more = count($failures) - count($named);
        return 'Changes are saved, but these sites are not adding them to their history: ' .
            implode(', ', $named) .
            ($more > 0 ? ' and ' . $more . ' more' : '') .
            '. The server\'s error log has git\'s reason.';
    }

    public static function buildStatusReport($options = array())
    {
        $summary = array(
            'programmingLanguage' => isset($options['programmingLanguage'])
                ? $options['programmingLanguage']
                : self::getRuntimeVersionLabel(),
            'serverVersion' => isset($options['serverVersion'])
                ? $options['serverVersion']
                : self::getServerVersionLabel(),
            'haxcmsVersionCurrent' => isset($options['haxcmsVersionCurrent']) && $options['haxcmsVersionCurrent'] !== ''
                ? self::normalizeVersion($options['haxcmsVersionCurrent'])
                : 'unknown',
            'haxcmsVersionLatest' => isset($options['haxcmsVersionLatest']) && $options['haxcmsVersionLatest'] !== ''
                ? self::normalizeVersion($options['haxcmsVersionLatest'])
                : 'unknown',
            'configDirectory' => isset($options['configDirectory']) && is_string($options['configDirectory']) && $options['configDirectory'] !== ''
                ? $options['configDirectory']
                : 'unknown',
        );
        if ($summary['haxcmsVersionLatest'] === 'unknown' && $summary['haxcmsVersionCurrent'] !== 'unknown') {
            $summary['haxcmsVersionLatest'] = $summary['haxcmsVersionCurrent'];
        }
        $uploadLimitRow = self::uploadLimitTone($options);
        $rows = array(
            array(
                'key' => 'runtime',
                'tone' => 'info',
                'title' => 'Programming language runtime',
                'value' => $summary['programmingLanguage'],
                'description' => 'Detected runtime used by the active backend process.',
                'valueLink' => self::PHP_RELEASES_URL,
            ),
            array(
                'key' => 'server',
                'tone' => 'info',
                'title' => 'Server version',
                'value' => $summary['serverVersion'],
                'description' => 'Detected web server stack serving this request.',
                'valueLink' => self::resolveServerVersionLink($summary['serverVersion']),
            ),
            array(
                'key' => 'config-directory-path',
                'tone' => 'info',
                'title' => 'Detected config directory',
                'value' => $summary['configDirectory'],
                'description' => 'Resolved runtime configuration directory path.',
            ),
            array(
                'key' => 'php-memory-limit',
                'tone' => 'info',
                'title' => 'PHP memory limit',
                'value' => isset($options['phpMemoryLimit']) ? $options['phpMemoryLimit'] : self::getPHPMemoryLimitLabel(),
                'description' => 'memory_limit from active PHP runtime.',
            ),
            array(
                'key' => 'file-upload-limit',
                'tone' => $uploadLimitRow['tone'],
                'title' => 'File upload limit',
                'value' => isset($options['uploadLimit']) ? $options['uploadLimit'] : self::getUploadLimitLabel(),
                'description' => $uploadLimitRow['description'],
                'links' => array(
                    array(
                        'url' => (
                            isset($options['uploadLimitHelpUrl']) && is_string($options['uploadLimitHelpUrl']) && $options['uploadLimitHelpUrl'] !== ''
                                ? $options['uploadLimitHelpUrl']
                                : self::UPLOAD_LIMIT_HELP_URL
                        ),
                        'label' => 'View upload limit documentation',
                    ),
                ),
            ),
        );
        $diskSpaceRow = self::buildDiskSpaceRow(isset($options['diskSpace']) ? $options['diskSpace'] : null);
        if ($diskSpaceRow !== null) {
            $rows[] = $diskSpaceRow;
        }
        $uploadMarkupRow = self::buildUploadMarkupGuardRow(
            $summary['serverVersion'],
            array_key_exists('headersModuleLoaded', $options)
                ? $options['headersModuleLoaded']
                : self::detectApacheHeadersModule()
        );
        if ($uploadMarkupRow !== null) {
            $rows[] = $uploadMarkupRow;
        }
        $gitVersion = isset($options['gitVersion']) && is_string($options['gitVersion'])
            ? trim($options['gitVersion'])
            : self::detectGitVersion();
        $curlLoaded = extension_loaded('curl');
        $rows[] = array(
            'key' => 'php-curl',
            'tone' => $curlLoaded ? 'ok' : 'error',
            'title' => 'PHP curl extension',
            'value' => $curlLoaded ? 'Loaded' : 'Missing',
            'description' => $curlLoaded ? 'Required for HTTP client operations.' : 'Install the PHP curl extension (e.g., php' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '-curl).',
        );
        $historyFailures = isset($options['historyFailures']) && is_array($options['historyFailures'])
            ? $options['historyFailures']
            : array();
        if ($gitVersion !== '' && count($historyFailures) > 0) {
            $rows[] = array(
                'key' => 'git-installed',
                'tone' => 'warning',
                'title' => 'Git availability',
                'value' => 'Page history not recording',
                'description' => self::historyFailureDescription($historyFailures),
            );
        } else {
            $rows[] = array(
                'key' => 'git-installed',
                'tone' => $gitVersion !== '' ? 'ok' : 'warning',
                'title' => 'Git availability',
                'value' => $gitVersion !== '' ? 'Installed' : 'Not detected',
                'description' => $gitVersion !== '' ? 'Detected: ' . $gitVersion : 'Git is not detected on PATH.',
            );
        }
        $directories = isset($options['directories']) && is_array($options['directories'])
            ? $options['directories']
            : array();
        $processOwnership = self::getProcessOwnership();
        $directoryRows = array();
        $requiredDirectoryErrors = 0;
        foreach ($directories as $directory) {
            $row = self::buildDirectoryStatusRow($directory, $processOwnership);
            if (isset($row['required']) && $row['required'] && isset($row['tone']) && $row['tone'] === 'error') {
                $requiredDirectoryErrors++;
            }
            unset($row['required']);
            $directoryRows[] = $row;
        }
        $releasePageUrl = isset($options['releasePageUrl']) && is_string($options['releasePageUrl']) && $options['releasePageUrl'] !== ''
            ? $options['releasePageUrl']
            : self::RELEASES_PAGE_URL;
        $rows[] = array(
            'key' => 'installation-state',
            'tone' => $requiredDirectoryErrors === 0 ? 'ok' : 'error',
            'title' => 'Installation directories',
            'value' => $requiredDirectoryErrors === 0 ? 'Installed' : 'Incomplete',
            'description' => 'Checks required runtime directories for existence, writability, and ownership alignment.',
        );
        foreach ($directoryRows as $directoryRow) {
            $rows[] = $directoryRow;
        }
        if (array_key_exists('securitySecretsLoaded', $options)) {
            $securityLoaded = (bool) $options['securitySecretsLoaded'];
            $securityPending = !empty($options['securitySecretsPending']);
            $rows[] = array(
                'key' => 'security-secrets',
                'tone' => $securityLoaded ? 'ok' : ($securityPending ? 'warning' : 'error'),
                'title' => 'Security secrets',
                'value' => $securityLoaded ? 'Loaded' : ($securityPending ? 'Pending' : 'Missing'),
                'description' => isset($options['securityDescription'])
                    ? $options['securityDescription']
                    : 'Checks runtime secret material availability.',
            );
        }
        if (array_key_exists('jwtChecksEnabled', $options)) {
            $jwtChecksEnabled = (bool) $options['jwtChecksEnabled'];
            $rows[] = array(
                'key' => 'jwt-security',
                'tone' => $jwtChecksEnabled ? 'ok' : 'warning',
                'title' => 'JWT security checks',
                'value' => $jwtChecksEnabled ? 'Enabled' : 'Disabled',
                'description' => isset($options['jwtDescription'])
                    ? $options['jwtDescription']
                    : 'Indicates whether JWT validation is enforced.',
            );
        }
        $update = (isset($options['update']) && is_array($options['update'])) ? $options['update'] : null;
        $rows[] = self::buildVersionRow(
            $summary['haxcmsVersionCurrent'],
            $summary['haxcmsVersionLatest'],
            $releasePageUrl,
            $update
        );
        $supportUrl = isset($options['supportUrl']) && is_string($options['supportUrl']) && $options['supportUrl'] !== ''
            ? $options['supportUrl']
            : self::DISCORD_SUPPORT_URL;
        $rows[] = array(
            'key' => 'community-support',
            'tone' => 'info',
            'title' => 'Community support',
            'value' => 'Discord',
            'description' => 'Join the HAX community for support and discussion.',
            'links' => array(
                array(
                    'url' => $supportUrl,
                    'label' => 'Join Discord',
                ),
                array(
                    'url' => self::HAXTHEWEB_URL,
                    'label' => 'Visit haxtheweb.org',
                ),
            ),
        );
        $report = array(
            'summary' => $summary,
            'rows' => $rows,
        );
        if ($update !== null) {
            $report['update'] = $update;
        }
        return $report;
    }

    public static function buildHAXCMSStatusReport($haxcms)
    {
        $rootPath = defined('HAXCMS_ROOT') ? HAXCMS_ROOT : getcwd();
        $configDirectory = isset($haxcms->configDirectory)
            ? $haxcms->configDirectory
            : self::joinPath($rootPath, '_config');
        $sitesDirectoryName = isset($haxcms->sitesDirectory) ? $haxcms->sitesDirectory : '_sites';
        $publishedDirectoryName = isset($haxcms->publishedDirectory) ? $haxcms->publishedDirectory : '_published';
        $archivedDirectoryName = isset($haxcms->archivedDirectory) ? $haxcms->archivedDirectory : '_archived';
        $currentVersion = (is_object($haxcms) && method_exists($haxcms, 'getHAXCMSVersion'))
            ? self::normalizeVersion($haxcms->getHAXCMSVersion())
            : '';
        $update = HAXCMSPlatformUpdateService::buildPlatformUpdateInfo($haxcms, $currentVersion);
        $latestVersion = $update['latest'] !== 'unknown' ? $update['latest'] : $currentVersion;
        $secretsLoaded = (
            isset($haxcms->salt) &&
            isset($haxcms->privateKey) &&
            isset($haxcms->refreshPrivateKey) &&
            trim((string) $haxcms->salt) !== '' &&
            trim((string) $haxcms->privateKey) !== '' &&
            trim((string) $haxcms->refreshPrivateKey) !== ''
        );
        return self::buildStatusReport(array(
            'programmingLanguage' => self::getRuntimeVersionLabel(),
            'serverVersion' => self::getServerVersionLabel(),
            'haxcmsVersionCurrent' => $currentVersion === '' ? 'unknown' : $currentVersion,
            'haxcmsVersionLatest' => $latestVersion === '' ? 'unknown' : $latestVersion,
            'configDirectory' => self::shownFolder($configDirectory, $rootPath),
            'phpMemoryLimit' => self::getPHPMemoryLimitLabel(),
            'uploadLimit' => self::getUploadLimitLabel(),
            'uploadLimitHelpUrl' => self::UPLOAD_LIMIT_HELP_URL,
            // a host-managed install (HAXiam) shares its disk with other
            // people's sites, so its size is the host's business
            'diskSpace' => !empty($update['managed'])
                ? null
                : self::readDiskSpace(self::joinPath($rootPath, $sitesDirectoryName)),
            'gitVersion' => self::detectGitVersion(),
            'historyFailures' => GitHistory::listFailures($configDirectory, self::joinPath($rootPath, $sitesDirectoryName)),
            'releasePageUrl' => self::RELEASES_PAGE_URL,
            'supportUrl' => self::DISCORD_SUPPORT_URL,
            'directories' => array(
                array(
                    'key' => 'config-directory',
                    'title' => 'Configuration directory',
                    'path' => $configDirectory,
                    'shown' => self::shownFolder($configDirectory, $rootPath),
                    'required' => true,
                ),
                array(
                    'key' => 'sites-directory',
                    'title' => 'Sites directory',
                    'path' => self::joinPath($rootPath, $sitesDirectoryName),
                    'shown' => self::shownFolder(self::joinPath($rootPath, $sitesDirectoryName), $rootPath),
                    'required' => true,
                ),
                array(
                    'key' => 'published-directory',
                    'createdOnUse' => true,
                    'title' => 'Published directory',
                    'path' => self::joinPath($rootPath, $publishedDirectoryName),
                    'shown' => self::shownFolder(self::joinPath($rootPath, $publishedDirectoryName), $rootPath),
                    'required' => true,
                ),
                array(
                    'key' => 'archived-directory',
                    'createdOnUse' => true,
                    'title' => 'Archived directory',
                    'path' => self::joinPath($rootPath, $archivedDirectoryName),
                    'shown' => self::shownFolder(self::joinPath($rootPath, $archivedDirectoryName), $rootPath),
                    'required' => true,
                ),
                array(
                    'key' => 'user-files-directory',
                    'title' => 'User files directory',
                    'path' => self::joinPath($configDirectory, 'user/files'),
                    'shown' => self::shownFolder(self::joinPath($configDirectory, 'user/files'), $rootPath),
                    'required' => true,
                ),
            ),
            'securitySecretsLoaded' => $secretsLoaded,
            'securityDescription' => 'Checks SALT, private key, and refresh key loading in runtime configuration.',
            'jwtChecksEnabled' => true,
            'jwtDescription' => 'JWT validation is required for authenticated API routes.',
            'update' => $update,
        ));
    }

    public static function buildInstallerStatusReport($rootPath)
    {
        $normalizedRootPath = rtrim((string) $rootPath, '/');
        if ($normalizedRootPath === '') {
            $normalizedRootPath = getcwd();
        }
        $versionFiles = array(
            self::joinPath($normalizedRootPath, '.version'),
            self::joinPath($normalizedRootPath, 'VERSION.txt'),
        );
        $currentVersion = 'unknown';
        foreach ($versionFiles as $versionFile) {
            if (file_exists($versionFile)) {
                $currentVersion = self::normalizeVersion(@file_get_contents($versionFile));
                break;
            }
        }
        $latestVersion = self::normalizeVersion(self::fetchLatestReleaseVersionFromGitHub());
        if ($latestVersion === '') {
            $latestVersion = $currentVersion;
        }
        $configFilePath = self::joinPath($normalizedRootPath, '_config/config.php');
        $saltFilePath = self::joinPath($normalizedRootPath, '_config/SALT.txt');
        $configHasKeys = false;
        if (file_exists($configFilePath)) {
            $configContents = @file_get_contents($configFilePath);
            if (is_string($configContents) && trim($configContents) !== '') {
                $configHasKeys = (
                    strpos($configContents, 'HAXTHEWEBPRIVATEKEY') === false &&
                    strpos($configContents, 'HAXTHEWEBREFRESHPRIVATEKEY') === false
                );
            }
        }
        $secretsLoaded = file_exists($saltFilePath) && $configHasKeys;
        $configDirectory = self::joinPath($normalizedRootPath, '_config');
        return self::buildStatusReport(array(
            'programmingLanguage' => self::getRuntimeVersionLabel(),
            'serverVersion' => self::getServerVersionLabel(),
            'haxcmsVersionCurrent' => $currentVersion === '' ? 'unknown' : $currentVersion,
            'haxcmsVersionLatest' => $latestVersion === '' ? 'unknown' : $latestVersion,
            'configDirectory' => $configDirectory,
            'phpMemoryLimit' => self::getPHPMemoryLimitLabel(),
            'uploadLimit' => self::getUploadLimitLabel(),
            'uploadLimitHelpUrl' => self::UPLOAD_LIMIT_HELP_URL,
            'gitVersion' => self::detectGitVersion(),
            'releasePageUrl' => self::RELEASES_PAGE_URL,
            'supportUrl' => self::DISCORD_SUPPORT_URL,
            'directories' => array(
                array(
                    'key' => 'config-directory',
                    'title' => 'Configuration directory',
                    'path' => $configDirectory,
                    'required' => true,
                ),
                array(
                    'key' => 'sites-directory',
                    'title' => 'Sites directory',
                    'path' => self::joinPath($normalizedRootPath, '_sites'),
                    'required' => true,
                ),
                array(
                    'key' => 'published-directory',
                    'createdOnUse' => true,
                    'title' => 'Published directory',
                    'path' => self::joinPath($normalizedRootPath, '_published'),
                    'required' => true,
                ),
                array(
                    'key' => 'archived-directory',
                    'createdOnUse' => true,
                    'title' => 'Archived directory',
                    'path' => self::joinPath($normalizedRootPath, '_archived'),
                    'required' => true,
                ),
                array(
                    'key' => 'user-files-directory',
                    'title' => 'User files directory',
                    'path' => self::joinPath($normalizedRootPath, '_config/user/files'),
                    'required' => true,
                ),
            ),
            'securitySecretsLoaded' => $secretsLoaded,
            // During the install wizard, secrets are always "pending" until
            // step 4 templates config.php with real keys. A warning (not an
            // error) so the user can proceed to step 3 to enter credentials.
            'securitySecretsPending' => true,
            'securityDescription' => 'Checks generated install secrets in _config/config.php and _config/SALT.txt. These are created automatically when you complete the installation.',
            'jwtChecksEnabled' => true,
            'jwtDescription' => 'JWT validation is active once login is configured after installation.',
        ));
    }
}
