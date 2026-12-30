<?php
include_once dirname(__FILE__) . "/EntityRegistry.php";
include_once dirname(__FILE__) . "/ConfigStorage.php";
class HAXCMSMediaSettingsService
{
  const MIN_JPEG_QUALITY = 1;
  const MAX_JPEG_QUALITY = 100;
  const MIN_UPLOAD_SIZE_MB = 1;
  const MAX_UPLOAD_SIZE_MB = 10240;
  const DEFAULT_JPEG_QUALITY = 80;
  const DEFAULT_MAX_UPLOAD_SIZE_MB = 256;
  // haxtheweb/issues#3054: every format HAXcms can safely store (the
  // HAXCMSFile upload allowlist). acceptedFormats narrows uploads within this
  // list; a format outside it is never accepted, whatever the setting says.
  const SAFE_UPLOAD_FORMATS = array(
    'jpg', 'jpeg', 'png', 'gif', 'webm', 'webp', 'mp4', 'mp3', 'mov', 'csv',
    'ppt', 'pptx', 'xlsx', 'doc', 'xls', 'docx', 'pdf', 'rtf', 'txt', 'vtt',
    'html', 'md', 'xml', 'ics', 'vcf', 'h5p', 'kmz', 'zip',
  );
  // Earlier releases stored or showed an images-only list while the setting
  // was not yet applied to uploads, so a saved list made only of these
  // formats that was never confirmed as a choice (acceptedFormatsChosen)
  // means "not chosen" and reads as the default, instead of suddenly
  // blocking documents and media. A list saved from now on is marked chosen
  // and kept as given. Parity with Node LEGACY_IMAGE_FORMATS.
  const LEGACY_IMAGE_FORMATS = array('jpg', 'jpeg', 'png', 'gif', 'webp', 'svg');

  /**
   * The one upload allowlist as a file-name pattern. Every route that writes
   * into files/ (direct upload, build.files bulk import, importers, remote
   * staging) uses this, so the list lives in one place. Built only from the
   * fixed [a-z0-9] tokens of SAFE_UPLOAD_FORMATS, never from input.
   * Parity with Node SAFE_UPLOAD_EXTENSION_REGEX.
   */
  public static function safeUploadExtensionPattern()
  {
    return '/\.(' . implode('|', self::SAFE_UPLOAD_FORMATS) . ')$/i';
  }

  /**
   * Formats in a submitted acceptedFormats value that HAXcms can never store
   * (outside SAFE_UPLOAD_FORMATS). saveMediaSettings refuses a list that names
   * any (haxtheweb/issues#3054). Parity with Node unsupportedAcceptedFormats.
   */
  public static function unsupportedAcceptedFormats($value)
  {
    $normalized = self::normalizeAcceptedFormatsValue($value);
    if (is_null($normalized)) {
      return array();
    }
    $unsupported = array();
    foreach (explode(',', $normalized) as $format) {
      if (!in_array($format, self::SAFE_UPLOAD_FORMATS, true)) {
        $unsupported[] = $format;
      }
    }
    return $unsupported;
  }

  public static function getDefaultAcceptedFormats()
  {
    return implode(',', self::SAFE_UPLOAD_FORMATS);
  }

  /**
   * Saved settings with the documented defaults filled in (parity with Node
   * getEffectiveMediaSettings).
   */
  /** tests: an MB value, or false for "no limit"; null reads PHP's ini */
  public static $serverUploadLimitOverride = null;

  /**
   * haxtheweb/issues#3508: the largest upload PHP itself accepts, in MB: the
   * lower of upload_max_filesize and post_max_size (a value of 0 or less
   * means no limit). null when PHP sets no limit. A Media setting above this
   * can never be met, so saving caps it here and Status warns about it.
   */
  public static function serverUploadLimitMb()
  {
    if (!is_null(self::$serverUploadLimitOverride)) {
      return self::$serverUploadLimitOverride === false ? null : self::$serverUploadLimitOverride;
    }
    // uploads only ever come through the web server; the command line's own
    // ini (2M by default) says nothing about them
    if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
      return null;
    }
    $limits = array();
    foreach (array('upload_max_filesize', 'post_max_size') as $key) {
      $bytes = self::iniSizeToBytes(ini_get($key));
      if (!is_null($bytes) && $bytes > 0) {
        $limits[] = $bytes;
      }
    }
    if (count($limits) === 0) {
      return null;
    }
    return max(self::MIN_UPLOAD_SIZE_MB, (int) floor(min($limits) / (1024 * 1024)));
  }

  /**
   * php.ini shorthand ("100M", "2G", "512K", "1048576") to bytes; null when
   * it can't be read.
   */
  public static function iniSizeToBytes($value)
  {
    if (!is_string($value) && !is_numeric($value)) {
      return null;
    }
    $value = trim((string) $value);
    if (!preg_match('/^(-?\d+)\s*([KMG]?)B?$/i', $value, $m)) {
      return null;
    }
    $n = (int) $m[1];
    switch (strtoupper($m[2])) {
      case 'G':
        $n *= 1024;
        // no break
      case 'M':
        $n *= 1024;
        // no break
      case 'K':
        $n *= 1024;
    }
    return $n;
  }

  /**
   * A maxUploadSizeMb value lowered to what the server accepts; unchanged
   * when the server sets no limit or the value is already within it.
   */
  public static function capToServerLimit($value)
  {
    $server = self::serverUploadLimitMb();
    if (is_null($value) || is_null($server) || !is_numeric($value)) {
      return $value;
    }
    return min((int) $value, $server);
  }

  /**
   * The largest upload accepted, in MB: the Media setting (its default when
   * unset), never above what the server accepts. HAXCMSFile::save refuses a
   * larger file with this number, saveFile names it when PHP itself dropped
   * the file, and the files list reports it, so they can never disagree
   * (haxtheweb/issues#3542 A13). Same as haxcms-nodejs
   * mediaSettings.effectiveUploadLimitMb.
   */
  public static function effectiveUploadLimitMb($settings = array())
  {
    $configured = self::getEffectiveMediaSettings($settings)['maxUploadSizeMb'];
    $value = is_numeric($configured) ? (int) $configured : self::DEFAULT_MAX_UPLOAD_SIZE_MB;
    $value = max($value, self::MIN_UPLOAD_SIZE_MB);
    $server = self::serverUploadLimitMb();
    return is_null($server) ? $value : min($value, $server);
  }

  /**
   * The upload limits a client can check before sending a file: the size
   * limit in MB and the lower-case extensions (no dot) an upload is accepted
   * with, from the same checks the upload runs. Same as haxcms-nodejs
   * mediaSettings.uploadLimits.
   * @return array{maxUploadSizeMb: int, acceptedExtensions: string[]}
   */
  public static function uploadLimits($settings = array())
  {
    $accepted = array();
    foreach (self::SAFE_UPLOAD_FORMATS as $format) {
      if (self::isUploadFormatAccepted($settings, $format)) {
        $accepted[] = $format;
      }
    }
    return array(
      'maxUploadSizeMb' => self::effectiveUploadLimitMb($settings),
      'acceptedExtensions' => $accepted,
    );
  }

  /**
   * The message for a file over the upload limit, the same words
   * HAXCMSFile::save and haxcms-nodejs use (code UPLOAD_TOO_LARGE).
   */
  public static function uploadTooLargeMessage($limitMb)
  {
    return 'File exceeds the maximum upload size of ' . (int) $limitMb . 'MB';
  }

  public static function getEffectiveMediaSettings($settings = array())
  {
    $source = is_array($settings) ? $settings : array();
    $acceptedFormats = (isset($source['acceptedFormats']) && !is_null($source['acceptedFormats']))
      ? $source['acceptedFormats']
      : null;
    if (is_null($acceptedFormats) || self::isUnchosenImagesOnlyList($source)) {
      $acceptedFormats = self::getDefaultAcceptedFormats();
    }
    return array(
      'jpegQuality' => (isset($source['jpegQuality']) && !is_null($source['jpegQuality']))
        ? $source['jpegQuality']
        : self::DEFAULT_JPEG_QUALITY,
      'maxUploadSizeMb' => (isset($source['maxUploadSizeMb']) && !is_null($source['maxUploadSizeMb']))
        ? $source['maxUploadSizeMb']
        : self::DEFAULT_MAX_UPLOAD_SIZE_MB,
      'acceptedFormats' => $acceptedFormats,
    );
  }

  /**
   * Whether a saved acceptedFormats value is a list left over from before
   * the setting applied to uploads: only image formats, never confirmed as
   * a choice. Such a list reads as the default (haxtheweb/issues#3488).
   * Parity with Node isUnchosenImagesOnlyList.
   */
  public static function isUnchosenImagesOnlyList($source)
  {
    if (!is_array($source)) {
      return false;
    }
    if (array_key_exists('acceptedFormatsChosen', $source) && $source['acceptedFormatsChosen'] === true) {
      return false;
    }
    $normalized = self::normalizeAcceptedFormatsValue(
      array_key_exists('acceptedFormats', $source) ? $source['acceptedFormats'] : null
    );
    if (is_null($normalized)) {
      return false;
    }
    foreach (explode(',', $normalized) as $format) {
      if (!in_array($format, self::LEGACY_IMAGE_FORMATS, true)) {
        return false;
      }
    }
    return true;
  }

  /**
   * Whether an upload with this extension is accepted: it must be a safe
   * format, and one the media settings accept (haxtheweb/issues#3054).
   * Parity with Node isUploadFormatAccepted.
   */
  public static function isUploadFormatAccepted($settings, $extension)
  {
    $format = ltrim(strtolower(trim((string) $extension)), '.');
    if (!in_array($format, self::SAFE_UPLOAD_FORMATS, true)) {
      return false;
    }
    $effective = self::getEffectiveMediaSettings($settings);
    return in_array($format, explode(',', (string) $effective['acceptedFormats']), true);
  }

  private static function normalizeJpegQualityValue($value)
  {
    if (is_null($value) || $value === '') {
      return null;
    }
    $quality = filter_var($value, FILTER_VALIDATE_INT);
    if ($quality === false) {
      return null;
    }
    if ($quality < self::MIN_JPEG_QUALITY) {
      $quality = self::MIN_JPEG_QUALITY;
    }
    if ($quality > self::MAX_JPEG_QUALITY) {
      $quality = self::MAX_JPEG_QUALITY;
    }
    return $quality;
  }

  private static function normalizeMaxUploadSizeMbValue($value)
  {
    if (is_null($value) || $value === '') {
      return null;
    }
    $size = filter_var($value, FILTER_VALIDATE_INT);
    if ($size === false) {
      return null;
    }
    if ($size < self::MIN_UPLOAD_SIZE_MB) {
      $size = self::MIN_UPLOAD_SIZE_MB;
    }
    if ($size > self::MAX_UPLOAD_SIZE_MB) {
      $size = self::MAX_UPLOAD_SIZE_MB;
    }
    return $size;
  }

  private static function normalizeAcceptedFormatsValue($value)
  {
    if (is_null($value)) {
      return null;
    }
    $candidates = array();
    if (is_array($value)) {
      $candidates = $value;
    }
    else if (is_string($value)) {
      $candidates = explode(',', $value);
    }
    else {
      return null;
    }
    $seen = array();
    $normalized = array();
    foreach ($candidates as $candidate) {
      $format = strtolower(trim((string) $candidate));
      $format = ltrim($format, '.');
      if (
        $format === '' ||
        preg_match('/^[a-z0-9]+$/', $format) !== 1 ||
        array_key_exists($format, $seen)
      ) {
        continue;
      }
      $seen[$format] = true;
      $normalized[] = $format;
    }
    if (count($normalized) === 0) {
      return null;
    }
    return implode(',', $normalized);
  }

  public static function getMediaSettingsFilePath($haxcms)
  {
    $defaultConfigDirectory = rtrim(getcwd(), '/') . '/_config';
    $configDirectory = $defaultConfigDirectory;
    if (
      is_object($haxcms) &&
      isset($haxcms->configDirectory) &&
      is_string($haxcms->configDirectory) &&
      trim($haxcms->configDirectory) !== ''
    ) {
      $configDirectory = $haxcms->configDirectory;
    }
    return rtrim($configDirectory, '/') . '/settings/media.json';
  }

  public static function normalizeMediaSettings($input = array())
  {
    $source = array();
    if (is_object($input)) {
      $source = (array) $input;
    }
    else if (is_array($input)) {
      $source = $input;
    }
    $normalized = array(
      'jpegQuality' => self::normalizeJpegQualityValue(
        array_key_exists('jpegQuality', $source) ? $source['jpegQuality'] : null
      ),
      'maxUploadSizeMb' => self::normalizeMaxUploadSizeMbValue(
        array_key_exists('maxUploadSizeMb', $source) ? $source['maxUploadSizeMb'] : null
      ),
      'acceptedFormats' => self::normalizeAcceptedFormatsValue(
        array_key_exists('acceptedFormats', $source) ? $source['acceptedFormats'] : null
      ),
    );
    // kept only alongside a list, and only when true
    if (
      !is_null($normalized['acceptedFormats']) &&
      array_key_exists('acceptedFormatsChosen', $source) &&
      $source['acceptedFormatsChosen'] === true
    ) {
      $normalized['acceptedFormatsChosen'] = true;
    }
    return $normalized;
  }

  public static function hasSupportedMediaSettingsPayload($input = array())
  {
    $source = array();
    if (is_object($input)) {
      $source = (array) $input;
    }
    else if (is_array($input)) {
      $source = $input;
    }
    return (
      array_key_exists('jpegQuality', $source) ||
      array_key_exists('maxUploadSizeMb', $source) ||
      array_key_exists('acceptedFormats', $source)
    );
  }

  public static function isValidJpegQualityPayloadValue($value)
  {
    if (is_null($value) || $value === '') {
      return true;
    }
    return !is_null(self::normalizeJpegQualityValue($value));
  }

  public static function isValidMaxUploadSizeMbPayloadValue($value)
  {
    if (is_null($value) || $value === '') {
      return true;
    }
    return !is_null(self::normalizeMaxUploadSizeMbValue($value));
  }

  public static function isValidAcceptedFormatsPayloadValue($value)
  {
    if (is_null($value) || $value === '') {
      return true;
    }
    return !is_null(self::normalizeAcceptedFormatsValue($value));
  }

  /**
   * media.json is the first config entity (haxtheweb/issues#3467): the same
   * file as before, read and written through ConfigStorage, so the write is
   * now atomic and the path comes from the one storage resolver.
   */
  private static function mediaConfigStorage($haxcms)
  {
    $registry = new EntityRegistry();
    return new ConfigStorage($registry->getDefinition('config'), array(
      'systemDirectory' => dirname(dirname(self::getMediaSettingsFilePath($haxcms))),
    ));
  }

  public static function readMediaSettings($haxcms)
  {
    $existing = self::mediaConfigStorage($haxcms)->read('media');
    return self::normalizeMediaSettings($existing === null ? array() : $existing);
  }

  public static function writeMediaSettings($haxcms, $settings = array(), $hooks = null)
  {
    $source = array();
    if (is_object($settings)) {
      $source = (array) $settings;
    }
    else if (is_array($settings)) {
      $source = $settings;
    }
    // load, change and save in one step, so two saves never lose each
    // other's fields
    try {
      $stored = self::mediaConfigStorage($haxcms)->update('media', function ($existing) use ($source, $hooks) {
        $normalized = self::normalizeMediaSettings($existing === null ? array() : $existing);
        if (array_key_exists('jpegQuality', $source)) {
          $normalized['jpegQuality'] = self::normalizeJpegQualityValue(
            $source['jpegQuality']
          );
        }
        if (array_key_exists('maxUploadSizeMb', $source)) {
          // never above what PHP itself accepts (haxtheweb/issues#3508)
          $normalized['maxUploadSizeMb'] = self::capToServerLimit(
            self::normalizeMaxUploadSizeMbValue($source['maxUploadSizeMb'])
          );
        }
        if (array_key_exists('acceptedFormats', $source)) {
          $normalized['acceptedFormats'] = self::normalizeAcceptedFormatsValue(
            $source['acceptedFormats']
          );
          // a list saved now is a choice, even an images-only one; clearing
          // the list goes back to the default
          if (is_null($normalized['acceptedFormats'])) {
            unset($normalized['acceptedFormatsChosen']);
          }
          else {
            $normalized['acceptedFormatsChosen'] = true;
          }
        }
        if ($hooks !== null) {
          $hooks->ask($normalized, $existing);
        }
        return $normalized;
      });
      if ($hooks !== null) {
        $hooks->saved($stored);
      }
      return $stored;
    }
    catch (RuntimeException $e) {
      throw new Exception('Unable to write media settings');
    }
  }
}
