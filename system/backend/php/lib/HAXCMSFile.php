<?php
include_once dirname(__FILE__) . "/../vendor/autoload.php";
include_once dirname(__FILE__) . "/MediaSettingsService.php";
include_once dirname(__FILE__) . "/FilesDataStore.php";
include_once dirname(__FILE__) . "/HAXCMSCoreLog.php";
include_once dirname(__FILE__) . "/HAXCMSImageResize.php";
include_once dirname(__FILE__) . "/ImageOrientation.php";

// a site object
class HAXCMSFile
{
    // the one upload allowlist (HAXCMSMediaSettingsService::SAFE_UPLOAD_FORMATS),
    // set in the constructor because a property default can't call a method
    private $allowedUploadPattern;

    public function __construct()
    {
        $this->allowedUploadPattern = HAXCMSMediaSettingsService::safeUploadExtensionPattern();
    }
    private $allowedMimeByExtension = array(
        'jpg' => array('image/jpeg'),
        'jpeg' => array('image/jpeg'),
        'png' => array('image/png'),
        'gif' => array('image/gif'),
        'webp' => array('image/webp'),
        'webm' => array('video/webm', 'audio/webm'),
        // .mp4 and .mov are the same ISO media container: phones, screen
        // recorders and editors routinely write a QuickTime brand into a .mp4
        // (and an mp4 brand into a .mov), and audio-only files carry an M4A
        // brand. Browsers play all of them, so each accepts the whole family
        'mp4' => array('video/mp4', 'video/quicktime', 'audio/mp4', 'audio/x-m4a'),
        'mp3' => array('audio/mpeg', 'audio/mp3'),
        'mov' => array('video/quicktime', 'video/mp4'),
        'csv' => array('text/csv', 'text/plain', 'application/vnd.ms-excel'),
        'ppt' => array('application/vnd.ms-powerpoint', 'application/x-ole-storage', 'application/octet-stream'),
        'pptx' => array('application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip'),
        'xlsx' => array('application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'),
        'doc' => array('application/msword', 'application/x-ole-storage', 'application/octet-stream'),
        'xls' => array('application/vnd.ms-excel', 'application/x-ole-storage', 'application/octet-stream'),
        'docx' => array('application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'),
        'pdf' => array('application/pdf'),
        'rtf' => array('application/rtf', 'text/rtf', 'text/plain'),
        'txt' => array('text/plain'),
        'vtt' => array('text/vtt', 'text/plain'),
        // an .html file is stored and only ever served as a download
        // (attachment, sandboxed: files/.htaccess), so a fragment that reads
        // as plain text is accepted too, as in haxcms-nodejs
        'html' => array('text/html', 'application/xhtml+xml', 'text/plain'),
        'md' => array('text/markdown', 'text/x-markdown', 'text/plain'),
        'xml' => array('application/xml', 'text/xml'),
        // calendars and contact cards are plain text, so libmagic
        // reports the registered types here while the node content
        // sniffer reports text/plain; both backends accept the same
        // set. text/html is deliberately absent: a file carrying
        // markup is detected as text/html and rejected rather than
        // stored and served
        'ics' => array('text/calendar', 'text/x-vcalendar', 'text/plain'),
        'vcf' => array('text/vcard', 'text/x-vcard', 'text/directory', 'text/plain'),
        // an H5P package is a zip archive (h5p.json plus libraries and content);
        // it is stored as-is and unpacked in the browser by h5p-element, never on
        // the server, so the same archive types the office formats use are accepted
        'h5p' => array('application/zip', 'application/x-zip-compressed'),
        // a KMZ (Google Earth) is a zip archive holding a doc.kml and its assets;
        // it is stored as-is and only ever served as a download, so the same
        // archive types are accepted, plus the registered KMZ type
        'kmz' => array('application/vnd.google-earth.kmz', 'application/zip', 'application/x-zip-compressed'),
        // any other archive: stored as-is and only ever served as a download, or unpacked by a plugin under the
        // engine's own limits (a SCORM package)
        'zip' => array('application/zip', 'application/x-zip-compressed'),
        'css' => array('text/css'),
        'js' => array('text/javascript', 'application/javascript', 'application/x-javascript', 'text/ecmascript'),
        'svg' => array('image/svg+xml'),
        'woff' => array('font/woff', 'application/font-woff'),
        'woff2' => array('font/woff2', 'application/font-woff2'),
        'ttf' => array('font/ttf', 'application/font-sfnt', 'application/x-font-ttf'),
        'eot' => array('application/vnd.ms-fontobject', 'application/octet-stream')
    );
    /**
     * Static accessor for the extension -> allowed-MIME map, so the createSite
     * siteFiles content-type check can reuse the same table without exposing
     * the private property. Returns the MIME array for an extension or null.
     */
    /**
     * The folder under files/ an upload asks for (the optional `subfolder`
     * field), as the path save() takes, or false when it can't be used.
     * Mirrors haxcms-nodejs files.js normalizeUploadSubfolder.
     *
     * Invariants: an empty or missing value is files/ itself; a leading
     * "files/" is dropped, as are slashes at either end; every folder name
     * starts with a letter or digit and holds only letters, digits, ".", "_"
     * and "-" (so no "..", no absolute path, no backslash); at most 8 levels
     * of at most 64 characters each; nothing under haxcms-managed/, which
     * holds the files HAXcms generates.
     */
    public static function uploadSubfolder($value)
    {
        if ($value === null) {
            return '';
        }
        // PHP's trim() would drop a NUL that haxcms-nodejs refuses
        if (!is_string($value) || strpos($value, "\0") !== false) {
            return false;
        }
        $folder = trim(trim($value), '/');
        if (strtolower($folder) === 'files') {
            return '';
        }
        if (stripos($folder, 'files/') === 0) {
            $folder = ltrim(substr($folder, strlen('files/')), '/');
        }
        if ($folder === '') {
            return '';
        }
        $parts = explode('/', $folder);
        if (count($parts) > 8) {
            return false;
        }
        foreach ($parts as $part) {
            if (strlen($part) > 64 || preg_match('/^[a-z0-9][a-z0-9._-]*$/i', $part) !== 1) {
                return false;
            }
        }
        if (strtolower($parts[0]) === 'haxcms-managed') {
            return false;
        }
        return implode('/', $parts);
    }
    /**
     * The message for a safe file type that Media settings turned off, e.g.
     * ".mp4 uploads are turned off in Media settings". Only called after the
     * name passed the safe allowlist, so the extension is [a-z0-9]. Mirrors
     * haxcms-nodejs HAXCMSFile.formatTurnedOffMessage.
     */
    public static function formatTurnedOffMessage($name)
    {
        $extension = preg_replace(
            '/[^a-z0-9]/',
            '',
            strtolower((string) pathinfo((string) $name, PATHINFO_EXTENSION))
        );
        return '.' . $extension . ' uploads are turned off in Media settings';
    }

    /**
     * The refusal for a file whose type this site does not accept. The
     * message names the file's extension and says the site's accepted file
     * types decide it; the data carries the extension and the accepted
     * extensions (from the same checks the upload runs), so the editor can
     * list them. A type outside the safe list keeps the
     * UPLOAD_TYPE_NOT_ALLOWED message code, with the extension and the
     * accepted list as its params; a safe type the Media settings turned off
     * keeps its own message, which names the setting. Same answer as
     * haxcms-nodejs HAXCMSFile.typeRefusalData.
     */
    public static function typeRefusalData($name, $settings, $message = '')
    {
        // the text after the name's last dot ('' for a name with none, or
        // one that only starts with a dot), lower case, letters and digits only
        $parts = preg_split('#[/\\\\]#', (string) $name);
        $base = (string) end($parts);
        $dot = strrpos($base, '.');
        $extension = ($dot !== false && $dot > 0) ? substr($base, $dot + 1) : '';
        $extension = preg_replace('/[^a-z0-9]/', '', strtolower($extension));
        $limits = HAXCMSMediaSettingsService::uploadLimits(is_array($settings) ? $settings : array());
        $accepted = $limits['acceptedExtensions'];
        if ($message !== '') {
            return array('message' => $message, 'extension' => $extension, 'acceptedExtensions' => $accepted);
        }
        // matched by the UPLOAD_TYPE_NOT_ALLOWED patterns in haxcms-api-codes.json
        $refusal = 'File type not allowed: '
            . ($extension !== '' ? '.' . $extension . ' files are' : 'files with no extension are')
            . " not among this site's accepted file types";
        return array(
            'message' => $refusal,
            'code' => 'UPLOAD_TYPE_NOT_ALLOWED',
            'params' => array(
                'extension' => $extension !== '' ? '.' . $extension : '',
                'accepted' => implode(', ', array_map(function ($format) {
                    return '.' . $format;
                }, $accepted)),
            ),
            'extension' => $extension,
            'acceptedExtensions' => $accepted,
        );
    }

    /**
     * The HTTP status for a save() failure, from its message. A file the
     * caller sent that is refused for what it is (its type, its content,
     * where it was asked to go) is the caller's to fix: 400; one refused for
     * its size is 413 (Content Too Large). Anything else (a write that
     * failed, a source that could not be checked) stays a 500. Mirrors
     * haxcms-nodejs HAXCMSFile.uploadRejectionStatus.
     */
    public static function uploadRejectionStatus($message)
    {
        $text = is_string($message) ? $message : '';
        if (preg_match('/^File exceeds the maximum upload size of .+$/', $text) === 1) {
            return 413;
        }
        $patterns = array(
            '/^File type not allowed(?:: .+)?$/',
            '/^\\.[a-z0-9]+ uploads are turned off in Media settings$/',
            '/^Detected MIME type .+ does not match allowed type for \\..+$/',
            '/^Unable to determine uploaded file MIME type$/',
            '/^Invalid image file content$/',
            '/^Invalid subfolder$/',
            '/^Invalid upload source$/',
            '/^File exceeds the maximum upload size of .+$/',
        );
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return 400;
            }
        }
        return 500;
    }

    public static function getAllowedMimeByExtension($ext) {
        static $map = null;
        if ($map === null) {
            // build once from a shared instance (the map is constant)
            $inst = new self();
            $ref = new ReflectionProperty(self::class, 'allowedMimeByExtension');
            $map = $ref->getValue($inst);
        }
        $ext = strtolower((string) $ext);
        if ($ext === 'htm') { $ext = 'html'; }
        return isset($map[$ext]) ? $map[$ext] : null;
    }

    /**
     * Image extensions accepted for inline materialize / upload image filters.
     * Public so MaterializeInlineImages can build a MIME→ext map that cannot
     * drift from what HAXCMSFile::save actually accepts.
     *
     * @return array
     */
    public static function imageExtensions()
    {
        static $exts = null;
        if ($exts === null) {
            $inst = new self();
            $ref = new ReflectionProperty(self::class, 'imageExtensions');
            $exts = $ref->getValue($inst);
            if (!is_array($exts)) {
                $exts = array('jpg', 'jpeg', 'png', 'gif', 'webp');
            }
        }
        return $exts;
    }

    private $imageExtensions = array(
        'jpg',
        'jpeg',
        'png',
        'gif',
        'webp'
    );
    private $dangerousExecutableExtensions = array(
        'php',
        'php3',
        'php4',
        'php5',
        'php7',
        'php8',
        'phtml',
        'phar',
        'phpt',
        'cgi',
        'pl',
        'py',
        'rb',
        'sh',
        'bash',
        'zsh',
        'ksh',
        'csh',
        'tcsh',
        'asp',
        'aspx',
        'jsp',
        'exe',
        'dll',
        'com',
        'bat',
        'cmd',
        'msi'
    );

    private function normalizeExtensionPart($part)
    {
        return strtolower(preg_replace('/[^a-z0-9]/i', '', $part));
    }

    private function normalizeFilenameExtensionCasing($name)
    {
        if (!is_string($name) || $name === '') {
            return '';
        }
        $directory = pathinfo($name, PATHINFO_DIRNAME);
        $basename = pathinfo($name, PATHINFO_BASENAME);
        $extension = pathinfo($basename, PATHINFO_EXTENSION);
        if ($extension === '') {
            return $name;
        }
        $filename = pathinfo($basename, PATHINFO_FILENAME);
        $normalizedName = $filename . '.' . strtolower($extension);
        if ($directory !== '' && $directory !== '.') {
            return $directory . '/' . $normalizedName;
        }
        return $normalizedName;
    }

    private function stripExecutableExtensionPatterns($name)
    {
        $directory = pathinfo($name, PATHINFO_DIRNAME);
        $basename = pathinfo($name, PATHINFO_BASENAME);
        $parts = explode('.', $basename);
        if (count($parts) <= 1) {
            return $name;
        }
        $safeParts = array();
        foreach ($parts as $index => $part) {
            if ($part === '') {
                continue;
            }
            if (
                $index > 0 &&
                in_array($this->normalizeExtensionPart($part), $this->dangerousExecutableExtensions, true)
            ) {
                continue;
            }
            $safeParts[] = $part;
        }
        if (count($safeParts) === 0) {
            return '';
        }
        $safeName = implode('.', $safeParts);
        if ($directory !== '' && $directory !== '.') {
            return $directory . '/' . $safeName;
        }
        return $safeName;
    }

    private function detectMimeType($tmpPath)
    {
        if (!is_string($tmpPath) || $tmpPath == '' || !file_exists($tmpPath)) {
            return false;
        }
        $mimeType = false;
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo !== false) {
                $mimeType = finfo_file($finfo, $tmpPath);
            }
        }
        if (($mimeType === false || $mimeType === null || $mimeType === '') && function_exists('mime_content_type')) {
            $mimeType = mime_content_type($tmpPath);
        }
        if (!is_string($mimeType) || $mimeType === '') {
            return false;
        }
        if (strpos($mimeType, ';') !== false) {
            $mimeParts = explode(';', $mimeType);
            $mimeType = $mimeParts[0];
        }
        return strtolower(trim($mimeType));
    }

    /**
     * Byte-level media read, the same rules as detectIsoMediaType and
     * startsWithMpegAudioFrame in haxcms-nodejs lib/HAXCMSFile.js.
     * Returns a MIME type or false.
     */
    public static function sniffMediaType($tmpPath)
    {
        $sample = @file_get_contents($tmpPath, false, null, 0, 8192);
        if (!is_string($sample) || $sample === '') {
            return false;
        }
        $length = strlen($sample);
        // ISO base media: walk the leading boxes (4 byte size, 4 byte type)
        $leading = array('free', 'wide', 'skip', 'pnot', 'junk');
        $offset = 0;
        for ($i = 0; $i < 8 && $offset + 8 <= $length; $i++) {
            $parts = unpack('N', substr($sample, $offset, 4));
            $size = $parts[1];
            $type = substr($sample, $offset + 4, 4);
            if ($type === 'ftyp') {
                $brand = $offset + 12 <= $length ? substr($sample, $offset + 8, 4) : '';
                if ($brand === 'qt  ') {
                    return 'video/quicktime';
                }
                if ($brand === 'M4A ' || $brand === 'M4B ') {
                    return 'audio/mp4';
                }
                return 'video/mp4';
            }
            if ($offset === 0 && ($type === 'moov' || $type === 'mdat')) {
                return 'video/quicktime';
            }
            if (!in_array($type, $leading, true) || $size < 8) {
                break;
            }
            $offset += $size;
        }
        if (substr($sample, 0, 3) === 'ID3') {
            return 'audio/mpeg';
        }
        // MPEG audio frame header, after an optional run of zero bytes
        $offset = 0;
        while ($offset < $length && $offset < 4096 && $sample[$offset] === "\0") {
            $offset++;
        }
        if ($offset + 1 < $length) {
            $b0 = ord($sample[$offset]);
            $b1 = ord($sample[$offset + 1]);
            if ($b0 === 0xff && ($b1 & 0xe0) === 0xe0) {
                return 'audio/mpeg';
            }
        }
        return false;
    }

    private function mimeMatchesAllowed($actualMime, $allowedMimes)
    {
        foreach ($allowedMimes as $allowedMime) {
            $allowedMime = strtolower($allowedMime);
            if (substr($allowedMime, -2) === '/*') {
                $prefix = substr($allowedMime, 0, -1);
                if (strpos($actualMime, $prefix) === 0) {
                    return true;
                }
            }
            else if ($actualMime === $allowedMime) {
                return true;
            }
        }
        return false;
    }
    /**
     * Deterministic UUID for a site file: sha256(siteName:canonicalPath:size)
     * formatted as a UUID. Mirrors haxcmsSiteDeterministicFileUuid in
     * siteRoutes/v1/files.php so the upload-response UUID matches the v1
     * list/get file record UUID and the file can be operated on immediately
     * via @site/updateFileByUuid (#3028 / #1541).
     */
    private function deterministicFileUuid($site, $relativePath, $fileSize)
    {
        $siteName = 'site';
        if (
            isset($site) && is_object($site) &&
            isset($site->manifest) && isset($site->manifest->metadata) &&
            isset($site->manifest->metadata->site) &&
            isset($site->manifest->metadata->site->name) &&
            is_string($site->manifest->metadata->site->name) &&
            $site->manifest->metadata->site->name != ''
        ) {
            $siteName = $site->manifest->metadata->site->name;
        }
        else if (
            isset($site) && is_object($site) &&
            isset($site->name) && is_string($site->name) && $site->name != ''
        ) {
            $siteName = $site->name;
        }
        $canonicalPath = ltrim(str_replace('\\', '/', (string) $relativePath), '/');
        if ($canonicalPath === '') {
            $canonicalPath = 'files';
        }
        else if (strpos($canonicalPath, 'files/') !== 0) {
            $canonicalPath = 'files/' . $canonicalPath;
        }
        $canonicalSize = (is_numeric($fileSize) && intval($fileSize) > 0) ? intval($fileSize) : 0;
        $identityString = $siteName . ':' . $canonicalPath . ':' . $canonicalSize;
        $hash = strtolower(hash('sha256', $identityString));
        if (strlen($hash) < 32) {
            return '';
        }
        return
            substr($hash, 0, 8) . '-' .
            substr($hash, 8, 4) . '-' .
            substr($hash, 12, 4) . '-' .
            substr($hash, 16, 4) . '-' .
            substr($hash, 20, 12);
    }
    /**
     * Best-effort image dimension read for the upload response (#3028 / #1541).
     * Returns array(width, height) for raster images, array(0, 0) otherwise.
     */
    private function readImageDimensions($fullpath)
    {
        if (!is_string($fullpath) || $fullpath == '' || !@is_file($fullpath)) {
            return array('width' => 0, 'height' => 0);
        }
        $info = @getimagesize($fullpath);
        if (
            is_array($info) && isset($info[0]) && isset($info[1]) &&
            (int) $info[0] > 0 && (int) $info[1] > 0
        ) {
            return array('width' => (int) $info[0], 'height' => (int) $info[1]);
        }
        return array('width' => 0, 'height' => 0);
    }

    private function validateUploadMimeAndContent(
        $name,
        $tmpPath,
        &$errorMessage,
        &$detectedMimeOutput = null
    )
    {
        $detectedMimeOutput = null;
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($extension === '' || !isset($this->allowedMimeByExtension[$extension])) {
            $errorMessage = 'File type not allowed';
            return false;
        }
        $detectedMime = $this->detectMimeType($tmpPath);
        if ($detectedMime === false) {
            $errorMessage = 'Unable to determine uploaded file MIME type';
            return false;
        }
        if (!$this->mimeMatchesAllowed($detectedMime, $this->allowedMimeByExtension[$extension])) {
            // libmagic misses some valid media layouts the node sniffer
            // reads (a free box ahead of ftyp, zero padding ahead of the
            // first MPEG audio frame), so media extensions get the same
            // byte-level read before the upload is refused
            $mediaMime = in_array($extension, array('mp4', 'mov', 'mp3'), true)
                ? self::sniffMediaType($tmpPath)
                : false;
            if ($mediaMime === false || !$this->mimeMatchesAllowed($mediaMime, $this->allowedMimeByExtension[$extension])) {
                $errorMessage = 'Detected MIME type ' . $detectedMime . ' does not match allowed type for .' . $extension;
                return false;
            }
            $detectedMime = $mediaMime;
        }
        if (in_array($extension, $this->imageExtensions, true) && @getimagesize($tmpPath) === false) {
            $errorMessage = 'Invalid image file content';
            return false;
        }
        if (!$this->passesMarkupSniffParity($extension, $tmpPath)) {
            $errorMessage = 'Detected HTML markup inside .' . $extension . ' upload';
            return false;
        }
        $detectedMimeOutput = $detectedMime;
        return true;
    }
    /**
     * Keep the two backends refusing the same uploads (praw
     * a8bf4a47-3d4f-4f8e-a356-a04db66ce1ab).
     *
     * The node backend sniffs type from the bytes itself and reports text/html
     * for any text upload carrying an HTML document marker, so such a file is
     * refused there. libmagic instead recognises the vCalendar / vCard envelope
     * and reports text/calendar or text/vcard whatever the fields contain, so
     * without this the same file would be accepted here and refused there.
     *
     * Scoped to the two extensions added with haxtheweb/issues#2941. A file
     * that is only markup is already refused on both sides, because libmagic
     * reports text/html for it once the envelope is missing.
     */
    private function passesMarkupSniffParity($extension, $tmpPath)
    {
        if ($extension !== 'ics' && $extension !== 'vcf') {
            return true;
        }
        $sample = @file_get_contents($tmpPath, false, null, 0, 8192);
        if ($sample === false || $sample === '') {
            return true;
        }
        $lowered = strtolower($sample);
        foreach (array('<!doctype html', '<html', '<body') as $marker) {
            if (strpos($lowered, $marker) !== false) {
                return false;
            }
        }
        return true;
    }
    private function normalizeJpegQualityValue($value)
    {
        if (is_null($value) || $value === '') {
            return null;
        }
        $quality = filter_var($value, FILTER_VALIDATE_INT);
        if ($quality === false) {
            return null;
        }
        if ($quality < 1) {
            $quality = 1;
        }
        if ($quality > 100) {
            $quality = 100;
        }
        return $quality;
    }
    private function applyConfiguredJpegUploadQuality($fullpath)
    {
        global $HAXCMS;
        if (
            !is_string($fullpath) ||
            $fullpath === '' ||
            !file_exists($fullpath) ||
            !function_exists('imagecreatefromjpeg') ||
            !function_exists('imagejpeg')
        ) {
            return false;
        }
        $mediaSettings = array();
        try {
            $mediaSettings = HAXCMSMediaSettingsService::readMediaSettings(
                $HAXCMS
            );
        }
        catch (Exception $e) {
            return false;
        }
        if (
            !is_array($mediaSettings) ||
            !array_key_exists('jpegQuality', $mediaSettings)
        ) {
            return false;
        }
        $jpegQuality = $this->normalizeJpegQualityValue(
            $mediaSettings['jpegQuality']
        );
        if (is_null($jpegQuality)) {
            return false;
        }
        $sourceImage = @imagecreatefromjpeg($fullpath);
        if (!$sourceImage) {
            return false;
        }
        $orientation = ImageOrientation::ofFile($fullpath);
        // saving drops the EXIF data that says which way up a phone photo is
        $sourceImage = ImageOrientation::upright($sourceImage, $orientation);
        // Security (SEC-UPLOAD): temp file names come from a CSPRNG, never uniqid()
        $temporaryPath = $fullpath . '.jpeg-quality-' . bin2hex(random_bytes(8));
        $saved = @imagejpeg($sourceImage, $temporaryPath, $jpegQuality);
        clearstatcache(true, $fullpath);
        // a photo already saved harder than the setting would only grow; one
        // with metadata is still rewritten, so its location isn't published
        if (
            $saved !== true ||
            ($orientation === 1 &&
                !ImageOrientation::hasMetadata($fullpath) &&
                filesize($temporaryPath) >= filesize($fullpath)) ||
            !@rename($temporaryPath, $fullpath)
        ) {
            @unlink($temporaryPath);
            return false;
        }
        clearstatcache(true, $fullpath);
        return true;
    }
    public static function getBulkImportStagingRootPath()
    {
        global $HAXCMS;
        if (!isset($HAXCMS) || !isset($HAXCMS->configDirectory)) {
            return false;
        }
        $stagingRoot = $HAXCMS->configDirectory . '/tmp/imports';
        $resolvedRoot = realpath($stagingRoot);
        if ($resolvedRoot === false || !is_dir($resolvedRoot)) {
            return false;
        }
        return rtrim(str_replace('\\', '/', $resolvedRoot), '/');
    }
    public static function isPathWithinRoot($resolvedPath, $resolvedRoot)
    {
        $normalizedPath = rtrim(str_replace('\\', '/', $resolvedPath), '/');
        $normalizedRoot = rtrim(str_replace('\\', '/', $resolvedRoot), '/');
        if ($normalizedPath === $normalizedRoot) {
            return true;
        }
        return strpos($normalizedPath, $normalizedRoot . '/') === 0;
    }
    public static function isValidBulkImportTmpPath($tmpPath)
    {
        if (!is_string($tmpPath)) {
            return false;
        }
        // Security (SEC-PATH): check the RAW input for null bytes
        // BEFORE trim(), because trim() strips leading/trailing \0 by default
        // and would otherwise eat an edge-placed null before this guard runs,
        // letting the path resolve and be accepted.
        if (strpos($tmpPath, "\0") !== false) {
            return false;
        }
        $normalized = trim($tmpPath);
        if ($normalized === '') {
            return false;
        }
        if (preg_match('/^[A-Za-z][A-Za-z0-9+\.\-]*:/', $normalized)) {
            if (!preg_match('/^[A-Za-z]:[\\\\\/]/', $normalized)) {
                return false;
            }
        }
        if (
            substr($normalized, 0, 1) !== '/' &&
            !preg_match('/^[A-Za-z]:[\\\\\/]/', $normalized)
        ) {
            return false;
        }
        // reject symlinks to prevent TOCTOU attacks
        if (is_link($normalized)) {
            return false;
        }
        $resolvedSource = realpath($normalized);
        if ($resolvedSource === false || !is_file($resolvedSource)) {
            return false;
        }
        $stagingRoot = self::getBulkImportStagingRootPath();
        if ($stagingRoot === false) {
            return false;
        }
        return self::isPathWithinRoot($resolvedSource, $stagingRoot);
    }
    /**
     * Save file into this site, optionally updating reference inside the page
     */
    public function save($upload, $site, $page = null, $imageOps = null, $subfolder = '')
    {
        global $HAXCMS;
        global $fileSystem;
        $size = false;
        $status = 0;
        $return = array();
        $name = $this->normalizeFilenameExtensionCasing(
            $this->stripExecutableExtensionPatterns($upload['name'])
        );
        $validationError = '';
        // a refused file type: its extension and the accepted ones
        $refusal = null;
        $detectedMimeType = null;
        $isBulkImport = isset($upload['bulk-import']);
        $isUploadSourceValid = false;
        if (isset($upload['tmp_name'])) {
            if ($isBulkImport) {
                $isUploadSourceValid = self::isValidBulkImportTmpPath($upload['tmp_name']);
            }
            else {
                $isUploadSourceValid = is_uploaded_file($upload['tmp_name']);
            }
        }
        // Security (SEC-UPLOAD, SEC-DOS): enforce the site-configured
        // maxUploadSizeMb as an app-layer cap, mirroring the NodeJS backend
        // (HAXCMSFile.js:771-787). upload_max_filesize/post_max_size remain
        // the transport hard cap; this enforces the per-site policy (which
        // may be smaller). A settings-read failure never blocks an otherwise
        // valid upload.
        // The limit is effectiveUploadLimitMb: the setting, or its default
        // when unset, never above the server's own cap; the files list reports
        // the same number (haxtheweb/issues#3542 A13).
        try {
            $sizeSettings = HAXCMSMediaSettingsService::readMediaSettings($HAXCMS);
            $maxMb = HAXCMSMediaSettingsService::effectiveUploadLimitMb(is_array($sizeSettings) ? $sizeSettings : array());
            $maxBytes = $maxMb * 1024 * 1024;
            $actualSize = 0;
            if (isset($upload['size']) && is_numeric($upload['size']) && (int) $upload['size'] > 0) {
                $actualSize = (int) $upload['size'];
            }
            else if (isset($upload['tmp_name']) && is_string($upload['tmp_name']) && @is_file($upload['tmp_name'])) {
                $fsSize = @filesize($upload['tmp_name']);
                if ($fsSize !== false) {
                    $actualSize = (int) $fsSize;
                }
            }
            if ($actualSize > 0 && $actualSize > $maxBytes) {
                return array(
                    'status' => 413,
                    'data' => HAXCMSMediaSettingsService::uploadTooLargeMessage($maxMb),
                );
            }
        }
        catch (Exception $e) {}
        $isAllowedExtension = preg_match($this->allowedUploadPattern, $name);
        // haxtheweb/issues#3054: the media settings' accepted formats narrow
        // the safe list above (an operator can turn off, say, csv uploads);
        // say so, so a refused upload is not mistaken for an unsafe file
        $isTurnedOffInSettings = false;
        if ($isAllowedExtension) {
            $isAllowedExtension = HAXCMSMediaSettingsService::isUploadFormatAccepted(
                HAXCMSMediaSettingsService::readMediaSettings($HAXCMS),
                pathinfo((string) $name, PATHINFO_EXTENSION)
            );
            $isTurnedOffInSettings = !$isAllowedExtension;
        }
        $passesMimeValidation = false;
        if ($isUploadSourceValid && $isAllowedExtension) {
            $passesMimeValidation = $this->validateUploadMimeAndContent(
                $name,
                $upload['tmp_name'],
                $validationError,
                $detectedMimeType
            );
        }
        else if ($isUploadSourceValid && $isTurnedOffInSettings) {
            $refusal = self::typeRefusalData(
                $name,
                HAXCMSMediaSettingsService::readMediaSettings($HAXCMS),
                self::formatTurnedOffMessage($name)
            );
            $validationError = $refusal['message'];
        }
        else if ($isUploadSourceValid && !$isAllowedExtension) {
            // named by the name it was sent with: the extension the person
            // chose, before executable parts are taken off
            $refusal = self::typeRefusalData($upload['name'], HAXCMSMediaSettingsService::readMediaSettings($HAXCMS));
            $validationError = $refusal['message'];
        }
        else if (!$isUploadSourceValid) {
            if ($isBulkImport) {
                $validationError = 'Invalid bulk import source';
            }
            else {
                $validationError = 'Invalid upload source';
            }
        }
        // ensure file is an image, video, docx, pdf, etc. of safe file types to allow uploading
        if (
            $isUploadSourceValid &&
            $isAllowedExtension &&
            $passesMimeValidation
        ) {
            // TOCTOU defense: verify source is not a symlink right before reading
            if ($isBulkImport && is_link($upload['tmp_name'])) {
                return array(
                    'status' => 500,
                    'data' => 'Bulk import source replaced with symlink'
                );
            }
            // get contents of the file if it was uploaded into a variable
            $filedata = @file_get_contents($upload['tmp_name']);
            // attempt to save the file either to site or system level
            if ($site == 'system/user/files') {
              $pathPart = str_replace(HAXCMS_ROOT . '/', '', $HAXCMS->configDirectory) . '/user/files/';
            }
            else if ($site == 'system/tmp') {
              $pathPart = str_replace(HAXCMS_ROOT . '/', '', $HAXCMS->configDirectory) . '/tmp/';
            }
            else {
              $pathPart = $HAXCMS->sitesDirectory . '/' . $site->manifest->metadata->site->name . '/files/';
              $urlPart = substr(SingleSite::sitePath($HAXCMS, $site->manifest->metadata->site->name), strlen($HAXCMS->basePath)) . 'files/';
            }
            // optional subfolder under files/ (e.g. 'decks/mydeck') so callers
            // like importPptxDeck can target a nested collection while still
            // getting extension/MIME validation, sanitization, and
            // collision-safe renaming. Only applied to real site uploads;
            // Symfony Filesystem::mkdir is recursive so nested dirs are created.
            $subfolderPart = '';
            if ($subfolder !== '' && is_string($subfolder) && is_object($site) && isset($site->manifest)) {
                // Security: the subfolder stays under files/ (no ".." segment,
                // NUL, backslash or absolute path), as haxcms-nodejs
                // HAXCMSFile.save checks with isUnsafeRelativePath
                if (
                    strpos($subfolder, "\0") !== false ||
                    strpos($subfolder, '\\') !== false ||
                    preg_match('/^([\/]|[a-z]:)/i', $subfolder) === 1 ||
                    in_array('..', explode('/', $subfolder), true)
                ) {
                    return array(
                        'status' => 500,
                        'data' => 'Invalid subfolder'
                    );
                }
                $subfolderPart = trim((string) $subfolder, '/');
                if ($subfolderPart !== '') {
                    $subfolderPart = $subfolderPart . '/';
                }
            }
            $pathPart = $pathPart . $subfolderPart;
            $path = HAXCMS_ROOT . '/' . $pathPart;
            // ensure this path exists
            $fileSystem->mkdir($path);
            $actual_name = pathinfo($name, PATHINFO_FILENAME);
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            // sanitization for the file name, the same rule as haxcms-nodejs:
            // path and shell characters (/ \ ? % * : | " < >) and runs of white
            // space become "-", so a file URL never needs escaping. Then keep
            // the characters mbregex's Unicode \w \d kept (Alphabetic, marks,
            // decimal digits, connector punctuation) plus - _ ~ , ; [ ] ( ) . ;
            // mb_ereg_replace is deprecated in PHP 8.6.
            $actual_name = (string) preg_replace('/[\/\\\\?%*:|"<>]/u', '-', (string) $actual_name);
            $actual_name = (string) preg_replace('/\s+/u', '-', $actual_name);
            $actual_name = (string) preg_replace('/[^\p{Alphabetic}\p{M}\p{Nd}\p{Pc}\-_~,;\[\]\(\).]/u', '', $actual_name);
            // Remove any runs of periods (thanks falstro!)
            $actual_name = (string) preg_replace('/\.{2,}/', '', $actual_name);
            // account for the sanitized name matching a file already there
            // (checked after sanitizing, so two names that clean up the same
            // never overwrite each other); the suffix matches haxcms-nodejs
            $original_name = $actual_name;
            $i = 1;
            while (file_exists($path . $actual_name . "." . $extension)) {
                $actual_name = (string) $original_name . '_' . $i;
                $i++;
            }
            $name = $actual_name . "." . $extension;
            // on bulk import we keep directory tree and apply changes to the name itself
            if (isset($upload['bulk-import'])) {
                // make path relative to the file
                $namePathTest = pathinfo(str_replace('files/', '', $upload['name']));
                $importDirname = isset($namePathTest['dirname']) ? (string) $namePathTest['dirname'] : '.';
                // Security (SEC-UPLOAD, SEC-PATH): reject traversal/null-byte/absolute dirnames so
                // a crafted upload name cannot write outside the site files dir.
                $importDirnameNorm = str_replace('\\', '/', $importDirname);
                if (
                    strpos($importDirname, chr(0)) !== false ||
                    strpos($importDirnameNorm, '..') !== false ||
                    ($importDirname !== '.' && $importDirname !== '' && substr($importDirnameNorm, 0, 1) === '/')
                ) {
                    return array('status' => 500, 'data' => 'Invalid bulk import path');
                }
                $importDirnamePart = ($importDirname === '.' || $importDirname === '') ? '' : $importDirname . '/';
                $fileSystem->mkdir($path . $importDirnamePart, 0755, true);
                // full path needs to include the cleaned up file name + the actual directory
                $fullpath = $path . $importDirnamePart . $name;
            }
            else {
                $fullpath = $path . $name;
            }            
            $size = @file_put_contents($fullpath, $filedata, LOCK_EX);
            if ($size === false) {
                HAXCMSCoreLog::writeFailed('saving the upload to', $fullpath);
            }
            if ($size) {
                $storedMimeType = $detectedMimeType;
                if ($storedMimeType === 'image/jpeg') {
                    $this->applyConfiguredJpegUploadQuality($fullpath);
                    $compressedSize = @filesize($fullpath);
                    if ($compressedSize !== false) {
                        $size = $compressedSize;
                    }
                }
                //@todo make a way of defining these as returns as well as number to take
                // specialized support for images to do scale and crop stuff automatically
                if (
                    in_array($storedMimeType, array(
                        'image/png',
                        'image/jpeg',
                        'image/gif'
                    ))
                ) {
                    // ensure folders exist
                    // @todo comment this all in once we have a better way of doing it
                    // front end should dictate stuff like this happening and probably
                    // can actually accomplish much of it on its own
                    /*try {
                        $fileSystem->mkdir($path . 'scale-50');
                        $fileSystem->mkdir($path . 'crop-sm');
                    } catch (IOExceptionInterface $exception) {
                        echo "An error occurred while creating your directory at " .
                            $exception->getPath();
                    }
                    $image = new HAXCMSImageResize($fullpath);
                    $image
                        ->scale(50)
                        ->save($path . 'scale-50/' . $name)
                        ->crop(100, 100)
                        ->save($path . 'crop-sm/' . $name);*/
                    // fake the file object creation stuff from CMS land
                    $return = array(
                        'file' => array(
                            'path' => 'files/' . $subfolderPart . $name,
                            'fullUrl' =>
                                $HAXCMS->basePath .
                                (isset($urlPart) ? $urlPart . $subfolderPart : $pathPart) .
                                $name,
                            'url' => 'files/' . $subfolderPart . $name,
                            'type' => $storedMimeType,
                            'name' => $name,
                            'size' => $size
                        )
                    );
                } else {
                    // fake the file object creation stuff from CMS land
                    $return = array(
                        'file' => array(
                            'path' => 'files/' . $subfolderPart . $name,
                            'fullUrl' =>
                                $HAXCMS->basePath .
                                (isset($urlPart) ? $urlPart . $subfolderPart : $pathPart) .
                                $name,
                            'url' => 'files/' . $subfolderPart . $name,
                            'type' => $storedMimeType,
                            'name' => $name,
                            'size' => $size
                        )
                    );
                }
                // #3043: page.metadata.files is now rebuilt by page save from a
                // content path-scan, so upload NO LONGER appends to it. The file
                // record is upserted into files.json below so the uuid is stable
                // and O(1)-lookupable.
                // perform scale / crop operations if requested
                if ($imageOps != null) {
                  $image = new HAXCMSImageResize($fullpath);
                  switch ($imageOps) {
                    case 'thumbnail':
                    $image
                      ->scale(75)
                      ->crop(250, 250)
                      ->save($fullpath);
                    break;
                  }
                }
                // Enrich the file record with a deterministic uuid (matches
                // the v1 list/get records so the file can be operated on
                // immediately via @site/updateFileByUuid) and, for images,
                // pixel dimensions used by the inline post-upload
                // recommendation UI (#3028 / #1541). Re-read the on-disk
                // size after any in-place imageOps transform so the uuid
                // agrees with listFiles' stat-based uuid.
                $relativeName = isset($upload['bulk-import'])
                    ? ((string) $importDirnamePart . $name)
                    : ($subfolderPart . $name);
                $onDiskSize = $size;
                $freshSize = @filesize($fullpath);
                if ($freshSize !== false && (int) $freshSize > 0) {
                    $onDiskSize = (int) $freshSize;
                }
                $return['file']['uuid'] = $this->deterministicFileUuid(
                    $site,
                    'files/' . $relativeName,
                    $onDiskSize
                );
                $imageDims = $this->readImageDimensions($fullpath);
                $return['file']['width'] = $imageDims['width'];
                $return['file']['height'] = $imageDims['height'];
                // #3043: upsert the file record into the per-site files.json
                // datastore so the uuid is stable across size changes (the fix
                // for the sepia 'File not found for fileUuid' bug). Only for
                // real site uploads, not system/user/tmp uploads.
                if (is_object($site) && isset($site->manifest)) {
                    $fileApiPath = 'files/' . $relativeName;
                    $dataStore = new FilesDataStore($site);
                    $storeRecord = $dataStore->buildFileRecordFromDisk($fileApiPath);
                    if ($storeRecord !== null) {
                        $dataStore->upsertRecord($storeRecord);
                        // the one the index keeps: another file can hold the
                        // first choice
                        $return['file']['uuid'] = $storeRecord['uuid'];
                    }
                }
                $status = 200;
            }
        }
        if ($size === false) {
            $status = 500;
            if ($validationError !== '') {
                $return = $validationError;
            }
            else {
                // same message as haxcms-nodejs (HAXCMSFile.js) for an upload
                // that could not be written into files/
                $return = 'Unable to save file to target location';
            }
        }
        $result = array(
            'status' => $status,
            'data' => $return
        );
        if ($size === false && $refusal !== null) {
            $result['refusal'] = $refusal;
        }
        return $result;
    }
}
