<?php
include_once "JSONOutlineSchemaItem.php";
include_once "SanitizeContent.php";
include_once dirname(__FILE__) . "/MediaSettingsService.php";
include_once dirname(__FILE__) . '/operations/OperationsMethodMap.php';
foreach (OperationsMethodMap::getMethodsMap() as $operationsRouteFile) {
  include_once $operationsRouteFile;
}
include_once dirname(__FILE__) . '/operations/fileOpsRateLimit.php';
include_once dirname(__FILE__) . '/operations/OperationsMethods.php';
/**
 * Operations is the shared business-logic library invoked by v1 API route
 * handlers in siteRoutes/v1/ and systemRoutes/v1/. Each method in this class
 * is called directly by a v1 handler via $operations->method(); this class
 * is NOT a router and is not dispatched by HTTP requests directly.
 *
 * The authoritative API contract is the OpenAPI 3.0 specification:
 *   - site API:    siteRoutes/openapi/site-spec.yaml
 *   - system API:  systemRoutes/openapi/system-spec.yaml
 * Those YAML files are the single source of truth for endpoints, parameters,
 * request bodies, and security declarations. The legacy @OA\* docblock
 * annotations that used to live here described the removed v0 operation
 * endpoints and have been deleted; do not re-add PHP-annotation style OpenAPI
 * metadata - update the YAML specs instead.
 */
class Operations {
  use OperationsMethods;

  public $params;
  public $rawParams;

  // the one upload allowlist (HAXCMSMediaSettingsService::SAFE_UPLOAD_FORMATS),
  // set in the constructor because a property default can't call a method
  private $safeBulkImportFilePattern;

  public function __construct()
  {
    $this->safeBulkImportFilePattern = HAXCMSMediaSettingsService::safeUploadExtensionPattern();
  }
  // Security (SEC-UPLOAD): build.siteFiles only writes a site's custom/ build
  // assets (imported from another HAXcms instance), and only extensions on
  // this allowlist, so nothing executable (php/phtml/phar/cgi/...) and no
  // browser-renderable markup (html/htm/xhtml/xml/svg) is ever fetched from a
  // remote URL into the web-served site tree. theme/ is not a siteFiles
  // target: it left the site boilerplate (haxtheweb/issues#3337). Same list
  // and path rule as the Node.js SAFE_SITE_FILE_EXTENSION_REGEX.
  /**
   * Security: the identity a site_token is bound to. Prefers the
   * authenticated principal (Bearer / refresh cookie) and only falls back to
   * the active-user resolution, so a request token can never be validated
   * against a fallback identity when a real one is present. Same resolver
   * the system router uses for X-HAXCMS-*-Token checks.
   */
  protected function getSiteTokenUserName() {
    if (method_exists($GLOBALS['HAXCMS'], 'getRequestTokenUserName')) {
      $user = $GLOBALS['HAXCMS']->getRequestTokenUserName();
      if (is_string($user) && $user !== '') {
        return $user;
      }
    }
    return $GLOBALS['HAXCMS']->getActiveUserName();
  }
  private $safeSiteFileExtensionPattern = '/\.(css|js|json|md|txt|png|jpe?g|gif|webp|webm|mp4|mp3|mov|vtt|woff2?|ttf|eot|csv|pdf)$/i';
  private $imageScalePresets = array(
    'xs' => array('width' => 150, 'height' => 150),
    'sm' => array('width' => 480, 'height' => 480),
    'md' => array('width' => 800, 'height' => 800),
    'lg' => array('width' => 1200, 'height' => 1200),
    'xl' => array('width' => 1920, 'height' => 1920),
  );
  private $defaultJpegQuality = 90;
  private $compressQualityByLevel = array(
    'light' => 90,
    'medium' => 70,
    'heavy' => 50,
    'maximum' => 30,
  );
  private $defaultCompressLevel = 'medium';
  private $allowedFileRenameExtensions = array(
    'jpg',
    'jpeg',
    'png',
    'gif',
    'webm',
    'webp',
    'mp4',
    'mp3',
    'mov',
    'csv',
    'ppt',
    'pptx',
    'xlsx',
    'doc',
    'xls',
    'docx',
    'pdf',
    'rtf',
    'txt',
    'vtt',
    'html',
    'md',
    'xml',
    'h5p',
    'kmz',
  );
  
  /**
   * Check if a platform capability is allowed
   * @param object $site The site object
   * @param string $capability The capability to check (e.g., 'delete', 'addPage', 'outlineDesigner', 'manifest')
   * @return bool Whether the capability is allowed
   */
  public function platformAllows($site, $capability) {
    if (
      !isset($site->manifest->metadata->platform) ||
      (!is_object($site->manifest->metadata->platform) && !is_array($site->manifest->metadata->platform))
    ) {
      return true;
    }
    $platform = $site->manifest->metadata->platform;
    $keyAliases = array(
      'uploadMedia' => array('uploadMedia', 'upload'),
      'onlineMedia' => array('onlineMedia', 'onlineSearch'),
      'deletePage' => array('deletePage', 'delete'),
      'delete' => array('deletePage', 'delete'),
      'siteManifest' => array('siteManifest', 'manifest'),
      'manifest' => array('siteManifest', 'manifest'),
    );
    $keys = isset($keyAliases[$capability]) ? $keyAliases[$capability] : array($capability);
    $sources = array();
    if (isset($platform->features) && (is_object($platform->features) || is_array($platform->features))) {
      $sources[] = (array) $platform->features;
    }
    $sources[] = (array) $platform;
    foreach ($sources as $source) {
      foreach ($keys as $key) {
        if (array_key_exists($key, $source) && is_bool($source[$key])) {
          return $source[$key] !== false;
        }
      }
    }
    return true;
  }
  /**
   * Detect scoped Details payloads that omit legacy form token fields.
   */
  private function isScopedDetailsManifestPayload($params) {
    if (!is_array($params)) {
      return false;
    }
    if (!isset($params['manifest']) || !is_array($params['manifest'])) {
      return false;
    }
    $manifestSite = array();
    if (isset($params['manifest']['site']) && is_array($params['manifest']['site'])) {
      $manifestSite = $params['manifest']['site'];
    }
    $manifestSeo = array();
    if (isset($params['manifest']['seo']) && is_array($params['manifest']['seo'])) {
      $manifestSeo = $params['manifest']['seo'];
    }
    $hasDetailsFields =
      array_key_exists('title', $params) ||
      array_key_exists('homePageId', $params) ||
      array_key_exists('sw', $params) ||
      array_key_exists('forceUpgrade', $params) ||
      array_key_exists('pageCache', $params) ||
      array_key_exists('networkBar', $params) ||
      array_key_exists('manifest-title', $manifestSite) ||
      array_key_exists('manifest-metadata-site-homePageId', $manifestSite) ||
      array_key_exists('manifest-metadata-site-settings-sw', $manifestSeo) ||
      array_key_exists('manifest-metadata-site-settings-forceUpgrade', $manifestSeo) ||
      array_key_exists('manifest-metadata-site-settings-pageCache', $manifestSeo) ||
      array_key_exists('manifest-metadata-site-settings-networkBar', $manifestSeo);
    if (!$hasDetailsFields) {
      return false;
    }
    return !isset($params['haxcms_form_id']) && !isset($params['haxcms_form_token']);
  }
  /**
   * Ensure metadata containers required for scoped manifest writes exist.
   */
  private function ensureSiteMetadataContainers($site) {
    if (!isset($site->manifest->metadata) || !is_object($site->manifest->metadata)) {
      $site->manifest->metadata = new stdClass();
    }
    if (!isset($site->manifest->metadata->site) || !is_object($site->manifest->metadata->site)) {
      $site->manifest->metadata->site = new stdClass();
    }
    if (!isset($site->manifest->metadata->site->settings) || !is_object($site->manifest->metadata->site->settings)) {
      $site->manifest->metadata->site->settings = new stdClass();
    }
  }
  /**
   * Apply scoped Details payload values to the site manifest.
   */
  private function applyScopedDetailsManifestPayload($site, $params) {
    $this->ensureSiteMetadataContainers($site);
    $manifestSite = array();
    if (isset($params['manifest']) && is_array($params['manifest']) && isset($params['manifest']['site']) && is_array($params['manifest']['site'])) {
      $manifestSite = $params['manifest']['site'];
    }
    $manifestSeo = array();
    if (isset($params['manifest']) && is_array($params['manifest']) && isset($params['manifest']['seo']) && is_array($params['manifest']['seo'])) {
      $manifestSeo = $params['manifest']['seo'];
    }

    $titleValue = null;
    $hasTitleValue = false;
    if (array_key_exists('manifest-title', $manifestSite)) {
      $titleValue = $manifestSite['manifest-title'];
      $hasTitleValue = true;
    }
    else if (array_key_exists('title', $params)) {
      $titleValue = $params['title'];
      $hasTitleValue = true;
    }
    if ($hasTitleValue) {
      $site->manifest->title = strip_tags(strval($titleValue));
    }

    $homePageIdValue = null;
    $hasHomePageIdValue = false;
    if (array_key_exists('manifest-metadata-site-homePageId', $manifestSite)) {
      $homePageIdValue = $manifestSite['manifest-metadata-site-homePageId'];
      $hasHomePageIdValue = true;
    }
    else if (array_key_exists('homePageId', $params)) {
      $homePageIdValue = $params['homePageId'];
      $hasHomePageIdValue = true;
    }
    if ($hasHomePageIdValue) {
      $homePageId = SanitizeContent::sanitizeSettingText($homePageIdValue);
      $validPage = false;
      if ($homePageId !== '' && isset($site->manifest->items) && $site->manifest->items) {
        foreach ($site->manifest->items as $item) {
          if (isset($item->id) && $item->id === $homePageId) {
            $validPage = true;
            break;
          }
        }
      }
      if ($validPage) {
        $site->manifest->metadata->site->homePageId = $homePageId;
      }
      else {
        if (isset($site->manifest->metadata->site->homePageId)) {
          unset($site->manifest->metadata->site->homePageId);
        }
        if (isset($site->manifest->metadata->site->settings->homePageId)) {
          unset($site->manifest->metadata->site->settings->homePageId);
        }
      }
    }

    $swValue = null;
    $hasSwValue = false;
    if (array_key_exists('manifest-metadata-site-settings-sw', $manifestSeo)) {
      $swValue = $manifestSeo['manifest-metadata-site-settings-sw'];
      $hasSwValue = true;
    }
    else if (array_key_exists('sw', $params)) {
      $swValue = $params['sw'];
      $hasSwValue = true;
    }
    if ($hasSwValue) {
      $site->manifest->metadata->site->settings->sw = SanitizeContent::settingBoolean($swValue);
    }

    $forceUpgradeValue = null;
    $hasForceUpgradeValue = false;
    if (array_key_exists('manifest-metadata-site-settings-forceUpgrade', $manifestSeo)) {
      $forceUpgradeValue = $manifestSeo['manifest-metadata-site-settings-forceUpgrade'];
      $hasForceUpgradeValue = true;
    }
    else if (array_key_exists('forceUpgrade', $params)) {
      $forceUpgradeValue = $params['forceUpgrade'];
      $hasForceUpgradeValue = true;
    }
    if ($hasForceUpgradeValue) {
      $site->manifest->metadata->site->settings->forceUpgrade = SanitizeContent::settingBoolean($forceUpgradeValue);
    }

    // whether visitors' page loads may come from the page cache (lib/PageCache.php)
    $pageCacheValue = null;
    $hasPageCacheValue = false;
    if (array_key_exists('manifest-metadata-site-settings-pageCache', $manifestSeo)) {
      $pageCacheValue = $manifestSeo['manifest-metadata-site-settings-pageCache'];
      $hasPageCacheValue = true;
    }
    else if (array_key_exists('pageCache', $params)) {
      $pageCacheValue = $params['pageCache'];
      $hasPageCacheValue = true;
    }
    if ($hasPageCacheValue) {
      $site->manifest->metadata->site->settings->pageCache = SanitizeContent::settingBoolean($pageCacheValue);
    }

    // the HAX network bar (haxtheweb/issues#3535), one site setting for
    // every theme; saveManifest checked the deployment allows it first
    if ($this->hasScopedNetworkBarValue($params)) {
      self::applyNetworkBarSetting(
        $site->manifest,
        SanitizeContent::settingBoolean($this->scopedNetworkBarValue($params))
      );
    }

    self::stripPublicVersion($site->manifest);
  }
  /**
   * Whether a scoped details payload carries the network bar setting.
   */
  private function hasScopedNetworkBarValue($params) {
    if (!is_array($params)) {
      return false;
    }
    if (
      isset($params['manifest']) && is_array($params['manifest']) &&
      isset($params['manifest']['seo']) && is_array($params['manifest']['seo']) &&
      array_key_exists('manifest-metadata-site-settings-networkBar', $params['manifest']['seo'])
    ) {
      return true;
    }
    return array_key_exists('networkBar', $params);
  }
  /**
   * The network bar value a scoped details payload carries.
   */
  private function scopedNetworkBarValue($params) {
    if (
      isset($params['manifest']) && is_array($params['manifest']) &&
      isset($params['manifest']['seo']) && is_array($params['manifest']['seo']) &&
      array_key_exists('manifest-metadata-site-settings-networkBar', $params['manifest']['seo'])
    ) {
      return $params['manifest']['seo']['manifest-metadata-site-settings-networkBar'];
    }
    return isset($params['networkBar']) ? $params['networkBar'] : null;
  }
  /**
   * Store the HAX network bar setting as metadata.site.settings.networkBar.
   * Older sites asked for the bar with the theme variable network: "hax"; it
   * is still read when the setting is unset, so turning the bar off also
   * removes that variable, and the bar is off whichever theme the site uses.
   * Same as haxcms-nodejs saveManifest applyNetworkBarSetting.
   */
  public static function applyNetworkBarSetting($manifest, $enabled) {
    $manifest->metadata->site->settings->networkBar = ($enabled === true);
    if (
      $enabled !== true &&
      isset($manifest->metadata->theme) &&
      is_object($manifest->metadata->theme) &&
      isset($manifest->metadata->theme->variables) &&
      is_object($manifest->metadata->theme->variables) &&
      isset($manifest->metadata->theme->variables->network) &&
      $manifest->metadata->theme->variables->network === 'hax'
    ) {
      unset($manifest->metadata->theme->variables->network);
    }
  }
  /**
   * Remove the running HAXcms version from a manifest. site.json is served
   * publicly and the version must never reach unauthenticated users; older
   * releases wrote it to metadata.site.version and metadata.build.version.
   * Mirrors NodeJS saveManifest.stripPublicVersion.
   */
  public static function stripPublicVersion($manifest) {
    if (!is_object($manifest) || !isset($manifest->metadata) || !is_object($manifest->metadata)) {
      return;
    }
    if (isset($manifest->metadata->site) && is_object($manifest->metadata->site) && property_exists($manifest->metadata->site, 'version')) {
      unset($manifest->metadata->site->version);
    }
    if (isset($manifest->metadata->build) && is_object($manifest->metadata->build) && property_exists($manifest->metadata->build, 'version')) {
      unset($manifest->metadata->build->version);
    }
  }
  /**
   * Validate that an associative array/object only contains approved keys.
   */
  private function hasOnlyAllowedKeys($value, $allowedKeys) {
    if (is_object($value)) {
      $value = (array) $value;
    }
    if (!is_array($value)) {
      return false;
    }
    foreach ($value as $key => $unused) {
      if (!in_array($key, $allowedKeys, true)) {
        return false;
      }
    }
    return true;
  }
  /**
   * Normalize css variable submitted by appearance settings.
   */
  private function normalizeAppearanceCssVariable($value) {
    if (!is_string($value)) {
      return false;
    }
    $value = SanitizeContent::sanitizeSettingText($value);
    if (!is_string($value)) {
      return false;
    }
    $value = str_replace('--simple-colors-default-theme-', '', $value);
    $value = preg_replace('/-7$/', '', $value);
    $value = strtolower(trim($value));
    if ($value === '' || preg_match('/^[a-z0-9-]+$/', $value) !== 1) {
      return false;
    }
    return $value;
  }
  /**
   * The site's design system (metadata.theme.designSystem): a lowercase name
   * such as "carbon". '' and 'ddd' mean DDD, which is stored as no value.
   * The front end only ever imports a system its own registry lists, so the
   * name is stored as given once it passes this shape check.
   * Returns '' for DDD, the name, or false when invalid.
   */
  public function normalizeDesignSystem($value) {
    if (is_null($value)) {
      return '';
    }
    if (!is_string($value)) {
      return false;
    }
    $name = strtolower(trim($value));
    if ($name === '' || $name === 'ddd') {
      return '';
    }
    if (strlen($name) > 64 || preg_match('/^[a-z0-9-]+$/', $name) !== 1) {
      return false;
    }
    return $name;
  }
  /**
   * Validate and normalize a bulk import file name.
   */
  private function normalizeBulkImportName($locationName) {
    if (!is_string($locationName)) {
      return false;
    }
    $normalized = trim(str_replace('\\', '/', preg_replace('/^files\//', '', $locationName)));
    if (
      $normalized === '' ||
      strpos($normalized, "\0") !== false ||
      strpos($normalized, '..') !== false ||
      substr($normalized, 0, 1) === '/'
    ) {
      return false;
    }
    $parts = explode('/', $normalized);
    foreach ($parts as $part) {
      if ($part === '' || $part === '.' || $part === '..') {
        return false;
      }
    }
    return $normalized;
  }
  /**
   * Validate and normalize a build.siteFiles path (custom/ only).
   */
  private function normalizeSiteFilePath($relativePath) {
    if (!is_string($relativePath)) {
      return false;
    }
    $normalized = trim(str_replace('\\', '/', $relativePath));
    if (
      $normalized === '' ||
      strpos($normalized, "\0") !== false ||
      strpos($normalized, '..') !== false ||
      substr($normalized, 0, 1) === '/' ||
      strpos($normalized, 'custom/') !== 0
    ) {
      return false;
    }
    $parts = explode('/', $normalized);
    foreach ($parts as $part) {
      if ($part === '' || $part === '.' || $part === '..') {
        return false;
      }
    }
    // gate the file extension before any remote fetch / write so executable
    // extensions can never reach the web-served site directory (CWE-434)
    if (preg_match($this->safeSiteFileExtensionPattern, $normalized) !== 1) {
      return false;
    }
    return $normalized;
  }
  /**
   * A site's own theme lives in its custom build. A theme the registry does
   * not have is accepted only when the request carries that build in
   * build.siteFiles, and it stays selected only if the build is written; it
   * is stored the way `hax site --theme <custom-theme>` stores it. Same rule
   * as createSite in haxcms-nodejs.
   *
   * The build.siteFiles key that carries the site's custom build, or null.
   */
  private function findCustomThemeBuildKey($siteFiles) {
    if (!is_array($siteFiles)) {
      return null;
    }
    foreach ($siteFiles as $relativePath => $source) {
      if (
        $this->normalizeSiteFilePath($relativePath) === 'custom/build/custom.es6.js' &&
        is_string($source) &&
        $source !== ''
      ) {
        return $relativePath;
      }
    }
    return null;
  }
  /**
   * The theme entry for a custom theme (element in the site's custom build),
   * or null when the element is not a valid custom element name.
   */
  private function customThemeEntry($element) {
    if (
      !is_string($element) ||
      strlen($element) > 100 ||
      preg_match('/^[a-z][a-z0-9_.]*-[a-z0-9_.-]*$/', $element) !== 1
    ) {
      return null;
    }
    // name: the CLI's dashToCamel (custom-geo-theme -> CustomGeoTheme)
    $camel = preg_replace_callback('/-([a-z0-9])/', function ($m) {
      return strtoupper($m[1]);
    }, $element);
    $entry = new stdClass();
    $entry->element = $element;
    $entry->path = './custom/build/custom.es6.js';
    $entry->name = ucfirst($camel);
    return $entry;
  }
  /**
   * Verify fetched siteFile content has a MIME consistent with its target
   * extension (CWE-434). Mirrors the Node.js siteFileContentTypeAcceptable.
   * Absent finfo returns true (the SSRF IP validation in safeFileGetContents
   * already confirmed a public target); text/plain is accepted for text-type
   * extensions since misconfigured servers commonly serve css/js/json
   * as text/plain.
   */
  private function siteFileContentMimeAcceptable($content, $normalizedPath) {
    $ext = strtolower(pathinfo($normalizedPath, PATHINFO_EXTENSION));
    $allowedMimes = HAXCMSFile::getAllowedMimeByExtension($ext);
    if (!is_array($allowedMimes) || count($allowedMimes) === 0) {
      return true;
    }
    $detected = false;
    if (function_exists('finfo_open')) {
      $finfo = finfo_open(FILEINFO_MIME_TYPE);
      if ($finfo !== false) {
        $detected = finfo_buffer($finfo, $content);
      }
    }
    if (($detected === false || $detected === null || $detected === '') && function_exists('mime_content_type')) {
      // mime_content_type needs a file; write a temp blob to sniff
      $tmp = tempnam(sys_get_temp_dir(), 'haxcmssf');
      if ($tmp !== false) {
        @file_put_contents($tmp, $content);
        $detected = @mime_content_type($tmp);
        @unlink($tmp);
      }
    }
    if (!is_string($detected) || $detected === '') {
      return true;
    }
    $detected = strtolower(trim(explode(';', $detected)[0]));
    foreach ($allowedMimes as $allowed) {
      if (strtolower($allowed) === $detected) {
        return true;
      }
      if (substr(strtolower($allowed), -2) === '/*') {
        if (strpos($detected, substr(strtolower($allowed), 0, -1)) === 0) {
          return true;
        }
      }
    }
    $textExts = array('css', 'js', 'json', 'md', 'txt', 'vtt', 'csv');
    if ($detected === 'text/plain' && in_array($ext, $textExts, true)) {
      return true;
    }
    return false;
  }
  /**
   * Clone mixed data through JSON encoding into an associative array.
   */
  private function cloneTemplateArray($value, $fallback = array()) {
    $encoded = json_encode($value);
    if ($encoded === false) {
      return $fallback;
    }
    $decoded = json_decode($encoded, true);
    if (is_array($decoded)) {
      return $decoded;
    }
    return $fallback;
  }
  /**
   * Normalize a template machine name.
   */
  private function normalizeTemplateMachineName($value) {
    if (!is_string($value)) {
      return 'site-template';
    }
    $machineName = $GLOBALS['HAXCMS']->generateMachineName($value);
    if (!is_string($machineName) || trim($machineName) === '') {
      return 'site-template';
    }
    $machineName = strtolower(trim(preg_replace('/\\.json$/i', '', $machineName)));
    if ($machineName === '') {
      return 'site-template';
    }
    return $machineName;
  }
  /**
   * Normalize a value into a string array for tags/category fields.
   */
  private function normalizeTemplateArrayValue($value) {
    if (is_array($value)) {
      return $this->cloneTemplateArray($value, array());
    }
    if (is_string($value) && trim($value) !== '') {
      return array(trim($value));
    }
    return array();
  }
  /**
   * Normalize a page location for safe on-disk reads.
   */
  private function normalizeTemplateLocation($location) {
    if (!is_string($location)) {
      return '';
    }
    $normalized = str_replace('\\', '/', $location);
    $normalized = ltrim(trim($normalized), '/');
    if (
      $normalized === '' ||
      strpos($normalized, "\0") !== false ||
      strpos($normalized, '..') !== false
    ) {
      return '';
    }
    return $normalized;
  }
  /**
   * Read page content from disk for template generation.
   */
  private function readTemplateItemContent($siteDirectory, $item) {
    $location = '';
    if (is_array($item) && isset($item['location'])) {
      $location = $item['location'];
    }
    $safeLocation = $this->normalizeTemplateLocation($location);
    if ($safeLocation === '') {
      return '';
    }
    $targetPath = $siteDirectory . '/' . $safeLocation;
    if (!file_exists($targetPath) || !is_file($targetPath)) {
      return '';
    }
    $content = @file_get_contents($targetPath);
    if ($content === false) {
      return '';
    }
    return $content;
  }
  /**
   * Normalize item metadata defaults for template export.
   */
  private function normalizeTemplateItemMetadata($metadata) {
    $result = is_array($metadata)
      ? $this->cloneTemplateArray($metadata, array())
      : array();
    if (!isset($result['tags']) || !is_array($result['tags'])) {
      $result['tags'] = array();
    }
    if (!array_key_exists('published', $result)) {
      $result['published'] = true;
    }
    if (!array_key_exists('hideInMenu', $result)) {
      $result['hideInMenu'] = false;
    }
    return $result;
  }
  /**
   * Resolve theme information for template export.
   */
  private function resolveTemplateThemeData($manifestMetadata = array()) {
    $themeMetadata =
      isset($manifestMetadata['theme']) && is_array($manifestMetadata['theme'])
        ? $manifestMetadata['theme']
        : array();
    $defaultTheme = defined('HAXCMS_DEFAULT_THEME')
      ? HAXCMS_DEFAULT_THEME
      : 'clean-two';
    $themeElement =
      isset($themeMetadata['element']) &&
      is_string($themeMetadata['element']) &&
      trim($themeMetadata['element']) !== ''
        ? trim($themeMetadata['element'])
        : $defaultTheme;
    $themeVariables =
      isset($themeMetadata['variables']) && is_array($themeMetadata['variables'])
        ? $this->cloneTemplateArray($themeMetadata['variables'], array())
        : array();
    $themeSettings = array();
    $themes = $this->cloneTemplateArray($GLOBALS['HAXCMS']->getThemes(), array());
    if (isset($themes[$themeElement]) && is_array($themes[$themeElement])) {
      $themeSettings = $this->cloneTemplateArray($themes[$themeElement], array());
    }
    foreach ($themeMetadata as $key => $value) {
      if ($key !== 'element' && $key !== 'variables') {
        $themeSettings[$key] = $value;
      }
    }
    $useCaseImage =
      isset($themeSettings['thumbnail']) &&
      is_string($themeSettings['thumbnail']) &&
      trim($themeSettings['thumbnail']) !== ''
        ? $themeSettings['thumbnail']
        : '@haxtheweb/haxcms-elements/lib/theme-screenshots/theme-' . $themeElement . '-thumb.jpg';
    return array(
      'themeElement' => $themeElement,
      'themeVariables' => $themeVariables,
      'themeSettings' => $themeSettings,
      'useCaseImage' => $useCaseImage,
    );
  }
  private function sanitizeFileRenameBaseName($value) {
    if (!is_string($value)) {
      return '';
    }
    $decodedValue = trim(urldecode($value));
    $decodedValue = strtolower($decodedValue);
    $decodedValue = preg_replace('/[^a-z0-9-]/', '-', $decodedValue);
    $decodedValue = preg_replace('/-+/', '-', $decodedValue);
    return trim($decodedValue, '-');
  }
  private function getAllowedRenameExtension($value) {
    $extension = strtolower(trim(ltrim(strval($value), '.')));
    if ($extension === '') {
      return '';
    }
    if (!preg_match('/^[a-z0-9]+$/', $extension)) {
      return '';
    }
    if (!in_array($extension, $this->allowedFileRenameExtensions, true)) {
      return '';
    }
    return $extension;
  }
  private function buildRenamedFilePath($pathResult, $requestedName) {
    if (!is_string($requestedName)) {
      return array(
        'valid' => false,
        'status' => 400,
        'message' => 'New file name is required',
      );
    }
    $sourceFileName = basename($pathResult['normalizedPath']);
    $sourceExtension = $this->getAllowedRenameExtension(
      pathinfo($sourceFileName, PATHINFO_EXTENSION)
    );
    if ($sourceExtension === '') {
      return array(
        'valid' => false,
        'status' => 400,
        'message' => 'Current file extension is not allowed for rename',
      );
    }
    $normalizedInput = trim(urldecode($requestedName));
    if ($normalizedInput === '') {
      return array(
        'valid' => false,
        'status' => 400,
        'message' => 'New file name is required',
      );
    }
    $segments = explode('.', $normalizedInput);
    if (count($segments) > 2) {
      return array(
        'valid' => false,
        'status' => 400,
        'message' => 'File name can only include one extension',
      );
    }
    $baseInput = $normalizedInput;
    $extensionInput = '';
    if (count($segments) === 2) {
      $baseInput = $segments[0];
      $extensionInput = $segments[1];
    }
    $safeBaseName = $this->sanitizeFileRenameBaseName($baseInput);
    if ($safeBaseName === '') {
      return array(
        'valid' => false,
        'status' => 400,
        'message' => 'New file name must include at least one alphanumeric character',
      );
    }
    if ($extensionInput !== '') {
      $allowedInputExtension = $this->getAllowedRenameExtension($extensionInput);
      if ($allowedInputExtension === '') {
        return array(
          'valid' => false,
          'status' => 400,
          'message' => 'Requested extension is not allowed',
        );
      }
      if ($allowedInputExtension !== $sourceExtension) {
        return array(
          'valid' => false,
          'status' => 400,
          'message' => 'Extension cannot be changed during rename and must remain .' . $sourceExtension,
        );
      }
    }
    $sourceDirectory = dirname($pathResult['normalizedPath']);
    $outputFileName = $safeBaseName . '.' . $sourceExtension;
    $relativeOutputPath = ($sourceDirectory === '.' || $sourceDirectory === '')
      ? $outputFileName
      : $sourceDirectory . '/' . $outputFileName;
    $relativeOutputPath = ltrim($this->normalizeFilePathValue($relativeOutputPath), '/');
    $outputPath = dirname($pathResult['resolvedPath']) . '/' . $outputFileName;
    $normalizedOutputPath = rtrim($this->normalizeFilePathValue($outputPath), '/');
    if (
      $normalizedOutputPath !== $pathResult['filesRoot'] &&
      strpos($normalizedOutputPath, $pathResult['filesRoot'] . '/') !== 0
    ) {
      return array(
        'valid' => false,
        'status' => 403,
        'message' => 'Renamed file path is outside of allowed files directory',
      );
    }
    if ($relativeOutputPath === $pathResult['normalizedPath']) {
      return array(
        'valid' => false,
        'status' => 400,
        'message' => 'New file name must be different from current name',
      );
    }
    if (file_exists($outputPath)) {
      return array(
        'valid' => false,
        'status' => 400,
        'message' => 'A file with this name already exists',
      );
    }
    return array(
      'valid' => true,
      'outputPath' => $outputPath,
      'relativePath' => $relativeOutputPath,
    );
  }
  private function getDuplicateFilePath($pathResult) {
    $sourceFileName = basename($pathResult['normalizedPath']);
    $sourceExtension = pathinfo($sourceFileName, PATHINFO_EXTENSION);
    $sourceExtensionSuffix = $sourceExtension === '' ? '' : '.' . $sourceExtension;
    $sourceBaseName = pathinfo($sourceFileName, PATHINFO_FILENAME);
    $sourceDirectory = dirname($pathResult['normalizedPath']);
    $attempt = 0;
    do {
      $attempt++;
      $suffix = $attempt === 1 ? '-copy' : '-copy-' . $attempt;
      $outputFileName = $sourceBaseName . $suffix . $sourceExtensionSuffix;
      $relativeOutputPath = ($sourceDirectory === '.' || $sourceDirectory === '')
        ? $outputFileName
        : $sourceDirectory . '/' . $outputFileName;
      $relativeOutputPath = ltrim($this->normalizeFilePathValue($relativeOutputPath), '/');
      $outputPath = dirname($pathResult['resolvedPath']) . '/' . $outputFileName;
    } while (file_exists($outputPath) && $attempt < 1000);
    if (file_exists($outputPath)) {
      return array(
        'valid' => false,
        'status' => 400,
        'message' => 'Unable to generate a unique duplicate file name',
      );
    }
    $normalizedOutputPath = rtrim($this->normalizeFilePathValue($outputPath), '/');
    if (
      $normalizedOutputPath !== $pathResult['filesRoot'] &&
      strpos($normalizedOutputPath, $pathResult['filesRoot'] . '/') !== 0
    ) {
      return array(
        'valid' => false,
        'status' => 403,
        'message' => 'Duplicated file path is outside of allowed files directory',
      );
    }
    return array(
      'valid' => true,
      'outputPath' => $outputPath,
      'relativePath' => $relativeOutputPath,
    );
  }
  /**
   * Build source URL for a site template payload.
   */
  private function getTemplateSourceUrl($siteName) {
    $basePath = $GLOBALS['HAXCMS']->basePath;
    if (!is_string($basePath) || $basePath === '') {
      $basePath = '/';
    }
    if (substr($basePath, -1) !== '/') {
      $basePath .= '/';
    }
    $sitesDirectory = trim((string) $GLOBALS['HAXCMS']->sitesDirectory, '/');
    return $basePath . $sitesDirectory . '/' . $siteName . '/';
  }
  /**
   * Generate a complete template skeleton payload from a site.
   */
  private function buildSiteTemplateSkeleton($site) {
    if (!$site || !isset($site->manifest)) {
      throw new Exception('Invalid site requested');
    }
    $manifest = $site->manifest;
    $manifestMetadata = isset($manifest->metadata)
      ? $this->cloneTemplateArray($manifest->metadata, array())
      : array();
    $siteMetadata =
      isset($manifestMetadata['site']) && is_array($manifestMetadata['site'])
        ? $manifestMetadata['site']
        : array();
    $siteNameSource =
      isset($siteMetadata['name']) &&
      is_string($siteMetadata['name']) &&
      trim($siteMetadata['name']) !== ''
        ? $siteMetadata['name']
        : (isset($site->name) ? (string) $site->name : 'site-template');
    $siteName = $this->normalizeTemplateMachineName($siteNameSource);
    $siteTitle =
      isset($manifest->title) && is_string($manifest->title) && trim($manifest->title) !== ''
        ? $manifest->title
        : $siteName;
    $siteDescription =
      isset($manifest->description) &&
      is_string($manifest->description) &&
      trim($manifest->description) !== ''
        ? 'Template based on ' . $manifest->description
        : 'Template based on ' . $siteTitle;
    $siteSettings =
      isset($siteMetadata['settings']) && is_array($siteMetadata['settings'])
        ? $this->cloneTemplateArray($siteMetadata['settings'], array())
        : array();
    if (!isset($siteSettings['lang']) || $siteSettings['lang'] === '') {
      $siteSettings['lang'] = 'en-US';
    }
    if (!array_key_exists('publishPagesOn', $siteSettings)) {
      $siteSettings['publishPagesOn'] = true;
    }
    // Reset instance-specific settings to sane defaults so skeletons never
    // carry over the source site's live values.
    $siteSettings['canonical'] = true;
    $siteSettings['gaID'] = '';
    $platformSettings =
      isset($manifestMetadata['platform']) && is_array($manifestMetadata['platform'])
        ? $this->cloneTemplateArray($manifestMetadata['platform'], array())
        : array();
    $category = $this->normalizeTemplateArrayValue(
      isset($siteMetadata['category']) ? $siteMetadata['category'] : array()
    );
    $tags = $this->normalizeTemplateArrayValue(
      isset($siteMetadata['tags']) ? $siteMetadata['tags'] : array()
    );
    $themeData = $this->resolveTemplateThemeData($manifestMetadata);
    $siteDirectory = $site->directory . '/' . $siteName;
    $sourceUrl = $this->getTemplateSourceUrl($siteName);
    $rawItems = isset($manifest->items) && is_array($manifest->items)
      ? $manifest->items
      : array();
    usort($rawItems, function ($a, $b) {
      $aOrder = (is_object($a) && isset($a->order) && is_numeric($a->order))
        ? (int) $a->order
        : PHP_INT_MAX;
      $bOrder = (is_object($b) && isset($b->order) && is_numeric($b->order))
        ? (int) $b->order
        : PHP_INT_MAX;
      if ($aOrder === $bOrder) {
        return 0;
      }
      return ($aOrder < $bOrder) ? -1 : 1;
    });
    $structure = array();
    foreach ($rawItems as $index => $item) {
      $itemData = $this->cloneTemplateArray($item, array());
      $id =
        isset($itemData['id']) &&
        is_string($itemData['id']) &&
        trim($itemData['id']) !== ''
          ? $itemData['id']
          : $GLOBALS['HAXCMS']->generateUUID();
      $title =
        isset($itemData['title']) &&
        is_string($itemData['title']) &&
        trim($itemData['title']) !== ''
          ? $itemData['title']
          : 'Page ' . ($index + 1);
      $slug =
        isset($itemData['slug']) &&
        is_string($itemData['slug']) &&
        trim($itemData['slug']) !== ''
          ? $itemData['slug']
          : 'page-' . ($index + 1);
      $parent =
        isset($itemData['parent']) && $itemData['parent'] !== ''
          ? $itemData['parent']
          : null;
      $order =
        isset($itemData['order']) && is_numeric($itemData['order'])
          ? (int) $itemData['order']
          : (int) $index;
      $indent =
        isset($itemData['indent']) && is_numeric($itemData['indent'])
          ? (int) $itemData['indent']
          : 0;
      $metadata = $this->normalizeTemplateItemMetadata(
        isset($itemData['metadata']) ? $itemData['metadata'] : array()
      );
      $content = $this->readTemplateItemContent($siteDirectory, $itemData);
      $structure[] = array(
        'id' => $id,
        'title' => $title,
        'slug' => $slug,
        'order' => $order,
        'parent' => $parent,
        'indent' => $indent,
        'content' => $content,
        'metadata' => $metadata,
      );
    }
    $skeleton = array(
      'meta' => array(
        'name' => $siteName,
        'machineName' => $siteName,
        'priority' => 0,
        'description' => $siteDescription,
        'version' => '1.0.0',
        'created' => gmdate('c'),
        'type' => 'skeleton',
        'sourceUrl' => $sourceUrl,
        'useCaseTitle' => $siteTitle,
        'useCaseDescription' => $siteDescription,
        'useCaseImage' => $themeData['useCaseImage'],
        'category' => $category,
        'tags' => $tags,
        'attributes' => array(),
      ),
      'site' => array(
        'name' => $siteName,
        'description' => $siteDescription,
        'theme' => $themeData['themeElement'],
        'settings' => $siteSettings,
        'platform' => $platformSettings,
      ),
      'build' => array(
        'type' => 'skeleton',
        'structure' => 'from-skeleton',
        'items' => $structure,
        'files' => array(),
      ),
      'theme' => $themeData['themeSettings'],
      '_skeleton' => array(
        'fullThemeConfig' => array(
          'element' => $themeData['themeElement'],
          'variables' => $themeData['themeVariables'],
        ),
      ),
    );
    // the site's regions, templates and theme settings travel with the Kit
    // (json-outline-schema ENTITIES.md, Kits carry site config)
    include_once dirname(__FILE__) . '/KitConfig.php';
    $kitConfig = KitConfig::collect($site);
    if ($kitConfig !== null) {
      $skeleton['build']['config'] = $kitConfig;
    }
    return $skeleton;
  }
  /**
   * Normalize and validate an outline page location.
   */
  private function normalizeOutlineLocation($location) {
    if (!is_string($location)) {
      return false;
    }
    $normalized = str_replace('\\', '/', $location);
    $normalized = trim($normalized);
    if (
      $normalized === '' ||
      strpos($normalized, "\0") !== false ||
      substr($normalized, 0, 1) === '/'
    ) {
      return false;
    }
    $parts = explode('/', $normalized);
    foreach ($parts as $part) {
      if ($part === '' || $part === '.' || $part === '..') {
        return false;
      }
    }
    if (!isset($parts[0]) || ($parts[0] !== 'pages' && $parts[0] !== 'content')) {
      return false;
    }
    return implode('/', $parts);
  }
  /**
   * Ensure a write target resolves to an existing file within the site root.
   */
  private function getValidatedOutlineWriteTarget($siteDirectory, $location) {
    $normalizedLocation = $this->normalizeOutlineLocation($location);
    if ($normalizedLocation === false) {
      return false;
    }
    $siteRoot = realpath($siteDirectory);
    if ($siteRoot === false || !is_dir($siteRoot)) {
      return false;
    }
    $targetPath = $siteRoot . '/' . $normalizedLocation;
    // an existing regular file, not a symlink (the same rule as the NodeJS
    // backend's getValidatedWritePath(), so both answer "invalid write
    // target" for the same site on disk; writing through a symlinked page
    // file would overwrite whatever it points at)
    if (is_link($targetPath) || !file_exists($targetPath) || !is_file($targetPath)) {
      return false;
    }
    $targetRealPath = realpath($targetPath);
    if ($targetRealPath === false) {
      return false;
    }
    if (
      $targetRealPath !== $siteRoot &&
      strpos($targetRealPath, $siteRoot . DIRECTORY_SEPARATOR) !== 0
    ) {
      return false;
    }
    return $targetRealPath;
  }
  /**
   * Validate that saved content appears to be HTML.
   */
  private function isLikelyHtmlContent($content) {
    if (!is_string($content)) {
      return false;
    }
    $trimmed = trim($content);
    if ($trimmed === '') {
      return false;
    }
    return preg_match('/<([a-zA-Z][a-zA-Z0-9-]*)([[:space:]][^>]*)?>/', $trimmed) === 1;
  }









  /**
   * 
   * HAX EDITOR CALLBACKS
   * 
   */

  private function normalizeFilePathValue($value) {
    return str_replace('\\', '/', (string) $value);
  }

  /**
   * Collision-safe JPG output paths for convert-jpg (Node getUniqueJpgOutputPaths).
   * In-place when source is already jpg/jpeg; otherwise basename.jpg, basename_1.jpg, …
   *
   * @param array $pathResult From resolveSiteFileOperationPath
   * @return array{outputRelativePath:string,outputAbsolutePath:string}
   */
  private function getUniqueJpgOutputPaths($pathResult) {
    $normalizedPath = isset($pathResult['normalizedPath']) ? (string) $pathResult['normalizedPath'] : '';
    $resolvedPath = isset($pathResult['resolvedPath']) ? (string) $pathResult['resolvedPath'] : '';
    $sourceExt = strtolower(pathinfo($normalizedPath, PATHINFO_EXTENSION));
    $sourceBasename = pathinfo($normalizedPath, PATHINFO_FILENAME);
    $sourceDir = dirname($normalizedPath);
    $absoluteDir = dirname($resolvedPath);
    if ($sourceExt === 'jpg' || $sourceExt === 'jpeg') {
      return array(
        'outputRelativePath' => $normalizedPath,
        'outputAbsolutePath' => $resolvedPath,
      );
    }
    $counter = 0;
    $outputFileName = $sourceBasename . '.jpg';
    $outputAbsolutePath = $absoluteDir . '/' . $outputFileName;
    $resolvedSource = realpath($resolvedPath);
    while (file_exists($outputAbsolutePath) && $counter < 1000) {
      $resolvedOut = realpath($outputAbsolutePath);
      if (
        $resolvedSource !== false &&
        $resolvedOut !== false &&
        $resolvedOut === $resolvedSource
      ) {
        break;
      }
      $counter++;
      $outputFileName = $sourceBasename . '_' . $counter . '.jpg';
      $outputAbsolutePath = $absoluteDir . '/' . $outputFileName;
    }
    $outputRelativePath = $this->normalizeFilePathValue($sourceDir . '/' . $outputFileName);
    if (strpos($outputRelativePath, '/') === 0) {
      $outputRelativePath = ltrim($outputRelativePath, '/');
    }
    if (strpos($outputRelativePath, './') === 0) {
      $outputRelativePath = substr($outputRelativePath, 2);
    }
    return array(
      'outputRelativePath' => $outputRelativePath,
      'outputAbsolutePath' => $outputAbsolutePath,
    );
  }

  private function isSiteInMultisiteContext($site) {
    if (
      isset($GLOBALS['HAXCMS']->operatingContext) &&
      $GLOBALS['HAXCMS']->operatingContext == 'multisite'
    ) {
      return true;
    }
    $siteRoot = realpath($site->directory . '/' . $site->manifest->metadata->site->name);
    if ($siteRoot !== false) {
      $siteRoot = rtrim($this->normalizeFilePathValue($siteRoot), '/');
      $multisiteBootstrap = $siteRoot . '/../../system/backend/php/bootstrapHAX.php';
      if (file_exists($siteRoot . '/config.php') && !file_exists($multisiteBootstrap)) {
        return false;
      }
    }
    if (method_exists($GLOBALS['HAXCMS'], 'getDeploymentProfile')) {
      return $GLOBALS['HAXCMS']->getDeploymentProfile() != 'single-site';
    }
    return false;
  }
  private function buildSiteFileUrl($site, $relativeFilePath) {
    $normalizedRelativePath = ltrim($this->normalizeFilePathValue($relativeFilePath), '/');
    $fullUrl = '/' . $normalizedRelativePath;
    if ($this->isSiteInMultisiteContext($site)) {
      $fullUrl = $GLOBALS['HAXCMS']->basePath .
        $GLOBALS['HAXCMS']->sitesDirectory .
        '/' .
        $site->manifest->metadata->site->name .
        '/' .
        $normalizedRelativePath;
    }
    return $fullUrl;
  }
  private function buildSiteFileRecord($site, $absolutePath, $siteRelativePath = '') {
    $safeRelativePath = ltrim($this->normalizeFilePathValue($siteRelativePath), '/');
    $mimetype = @mime_content_type($absolutePath);
    if (!$mimetype) {
      $mimetype = '';
    }
    $size = @filesize($absolutePath);
    if ($size === false) {
      $size = 0;
    }
    $dateCreated = 0;
    $createdTimestamp = @filemtime($absolutePath);
    if ($createdTimestamp === false || $createdTimestamp <= 0) {
      $createdTimestamp = @filectime($absolutePath);
    }
    if ($createdTimestamp !== false && $createdTimestamp > 0) {
      $dateCreated = ((int) $createdTimestamp) * 1000;
    }
    $fullUrl = $this->buildSiteFileUrl($site, $safeRelativePath);
    if ($dateCreated > 0) {
      $fullUrl .= (strpos($fullUrl, '?') === false ? '?t=' : '&t=') . $dateCreated;
    }
    return array(
      'path' => $safeRelativePath,
      'url' => $safeRelativePath,
      'fullUrl' => $fullUrl,
      'mimetype' => $mimetype,
      'name' => basename($safeRelativePath),
      'size' => $size,
      'dateCreated' => $dateCreated,
    );
  }
  private function isManagedDerivativePath($relativePath = '') {
    $normalizedRelativePath = ltrim(
      $this->normalizeFilePathValue($relativePath),
      '/'
    );
    return (
      $normalizedRelativePath === 'haxcms-managed' ||
      strpos($normalizedRelativePath, 'haxcms-managed/') === 0
    );
  }
  private function collectSiteFiles($site, $fileDir, $search = '') {
    $files = array();
    if (!is_dir($fileDir)) {
      return $files;
    }
    $searchValue = strtolower(trim((string) $search));
    $ignoredFiles = array('.', '..', '.gitkeep', '.DS_Store', '._.DS_Store', '.htaccess', '._htaccess');
    $rootPath = rtrim($this->normalizeFilePathValue($fileDir), '/');
    try {
      $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($fileDir, FilesystemIterator::SKIP_DOTS)
      );
      foreach ($iterator as $entry) {
        if (!$entry->isFile() || $entry->isLink()) {
          continue;
        }
        $entryName = $entry->getFilename();
        if (in_array($entryName, $ignoredFiles, true)) {
          continue;
        }
        $absolutePath = $entry->getPathname();
        $normalizedAbsolutePath = $this->normalizeFilePathValue($absolutePath);
        if (
          $normalizedAbsolutePath !== $rootPath &&
          strpos($normalizedAbsolutePath, $rootPath . '/') !== 0
        ) {
          continue;
        }
        $relativePath = substr($normalizedAbsolutePath, strlen($rootPath) + 1);
        if ($relativePath === false || $relativePath === '') {
          continue;
        }
        $relativePath = ltrim($relativePath, '/');
        if ($this->isManagedDerivativePath($relativePath)) {
          continue;
        }
        if (
          $searchValue !== '' &&
          strpos(strtolower($relativePath), $searchValue) === false &&
          strpos(strtolower($entryName), $searchValue) === false
        ) {
          continue;
        }
        $siteRelativePath = 'files/' . $relativePath;
        $files[] = $this->buildSiteFileRecord($site, $absolutePath, $siteRelativePath);
      }
    }
    catch (Exception $e) {}
    usort($files, function($a, $b) {
      return strcmp($a['path'], $b['path']);
    });
    return $files;
  }
  private function resolveSiteFileOperationPath($site, $requestedPath) {
    if (!is_string($requestedPath)) {
      return array(
        'valid' => false,
        'status' => 400,
        'message' => 'Invalid file path',
      );
    }
    $normalizedPath = trim(urldecode($requestedPath));
    $normalizedPath = $this->normalizeFilePathValue($normalizedPath);
    $normalizedPath = ltrim($normalizedPath, '/');
    while (strpos($normalizedPath, './') === 0) {
      $normalizedPath = substr($normalizedPath, 2);
    }
    if (
      $normalizedPath === '' ||
      strpos($normalizedPath, "\0") !== false ||
      strpos($normalizedPath, '..') !== false
    ) {
      return array(
        'valid' => false,
        'status' => 400,
        'message' => 'Invalid file path',
      );
    }
    if (strpos($normalizedPath, 'files/') !== 0) {
      return array(
        'valid' => false,
        'status' => 400,
        'message' => 'File path must start with files/',
      );
    }
    $siteRoot = realpath($site->directory . '/' . $site->manifest->metadata->site->name);
    if ($siteRoot === false) {
      return array(
        'valid' => false,
        'status' => 500,
        'message' => 'Unable to resolve site path',
      );
    }
    $siteRoot = rtrim($this->normalizeFilePathValue($siteRoot), '/');
    $filesRoot = $siteRoot . '/files';
    if (!is_dir($filesRoot)) {
      return array(
        'valid' => false,
        'status' => 404,
        'message' => 'Files directory was not found',
      );
    }
    $candidatePath = $siteRoot . '/' . $normalizedPath;
    $resolvedPath = realpath($candidatePath);
    if ($resolvedPath === false || !is_file($resolvedPath)) {
      return array(
        'valid' => false,
        'status' => 404,
        'message' => 'Requested file was not found',
      );
    }
    $resolvedPath = rtrim($this->normalizeFilePathValue($resolvedPath), '/');
    if (
      $resolvedPath !== $filesRoot &&
      strpos($resolvedPath, $filesRoot . '/') !== 0
    ) {
      return array(
        'valid' => false,
        'status' => 403,
        'message' => 'File path is outside of allowed files directory',
      );
    }
    if (is_link($resolvedPath)) {
      return array(
        'valid' => false,
        'status' => 404,
        'message' => 'Requested file path is not a valid file',
      );
    }
    return array(
      'valid' => true,
      'normalizedPath' => $normalizedPath,
      'resolvedPath' => $resolvedPath,
      'siteRoot' => $siteRoot,
      'filesRoot' => $filesRoot,
    );
  }
  private function getScalePresetByKey($sizeKey) {
    $key = strtolower(trim((string) $sizeKey));
    if ($key == '' || !isset($this->imageScalePresets[$key])) {
      $key = 'md';
    }
    return array(
      'key' => $key,
      'preset' => $this->imageScalePresets[$key],
      'presets' => $this->imageScalePresets,
    );
  }
  private function getCompressLevelByKey($levelKey) {
    $key = strtolower(trim((string) $levelKey));
    if ($key == '' || !isset($this->compressQualityByLevel[$key])) {
      $key = $this->defaultCompressLevel;
    }
    return array(
      'key' => $key,
      'quality' => $this->compressQualityByLevel[$key],
    );
  }
  private function isImageProcessingAvailable() {
    return
      function_exists('imagecreatefromstring') &&
      function_exists('imagecreatetruecolor') &&
      function_exists('imagejpeg') &&
      function_exists('imagecopy') &&
      function_exists('imagecopyresampled') &&
      function_exists('imagecolorallocate') &&
      function_exists('imagefill');
  }
  private function createImageResourceFromPath($sourcePath) {
    $contents = @file_get_contents($sourcePath);
    if ($contents === false) {
      return false;
    }
    return @imagecreatefromstring($contents);
  }
  private function normalizeJpegQualityValue($value) {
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
  private function resolveJpegQualityValue($value) {
    $configured = $this->normalizeJpegQualityValue($value);
    if (!is_null($configured)) {
      return $configured;
    }
    return $this->defaultJpegQuality;
  }
  private function convertImageToJpgFile($sourcePath, $outputPath, $transformMode = 'none', $jpgQuality = null) {
    if (!$this->isImageProcessingAvailable()) {
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Image conversion support is unavailable on this server',
      );
    }
    $mode = strtolower(trim((string) $transformMode));
    if ($mode == '') {
      $mode = 'none';
    }
    if (!in_array($mode, array('none', 'sepia', 'black-and-white'), true)) {
      return array(
        'success' => false,
        'status' => 400,
        'message' => 'Unsupported transform operation',
      );
    }
    if (
      $mode != 'none' &&
      (
        !function_exists('imagefilter') ||
        !defined('IMG_FILTER_GRAYSCALE') ||
        !defined('IMG_FILTER_COLORIZE')
      )
    ) {
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Image transform support is unavailable on this server',
      );
    }
    $sourceImage = $this->createImageResourceFromPath($sourcePath);
    if (!$sourceImage) {
      return array(
        'success' => false,
        'status' => 400,
        'message' => 'Only raster images can be converted to JPG',
      );
    }
    $width = imagesx($sourceImage);
    $height = imagesy($sourceImage);
    if ($width <= 0 || $height <= 0) {
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Unable to determine source image size',
      );
    }
    $targetImage = imagecreatetruecolor($width, $height);
    if (!$targetImage) {
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Unable to prepare image conversion',
      );
    }
    $background = imagecolorallocate($targetImage, 255, 255, 255);
    imagefill($targetImage, 0, 0, $background);
    imagecopy($targetImage, $sourceImage, 0, 0, 0, 0, $width, $height);
    if ($mode == 'black-and-white') {
      @imagefilter($targetImage, IMG_FILTER_GRAYSCALE);
    }
    else if ($mode == 'sepia') {
      @imagefilter($targetImage, IMG_FILTER_GRAYSCALE);
      @imagefilter($targetImage, IMG_FILTER_COLORIZE, 90, 55, 30);
    }
    $jpgQuality = $this->resolveJpegQualityValue($jpgQuality);
    $saved = @imagejpeg($targetImage, $outputPath, $jpgQuality);
    if (!$saved) {
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Unable to save converted image',
      );
    }
    return array(
      'success' => true,
      'width' => $width,
      'height' => $height,
    );
  }
  private function scaleImageInPlaceFile($sourcePath, $targetWidth, $targetHeight, $jpgQuality = null) {
    if (!$this->isImageProcessingAvailable()) {
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Image scaling support is unavailable on this server',
      );
    }
    $sourceImage = $this->createImageResourceFromPath($sourcePath);
    if (!$sourceImage) {
      return array(
        'success' => false,
        'status' => 400,
        'message' => 'Only raster images can be scaled',
      );
    }
    $sourceWidth = imagesx($sourceImage);
    $sourceHeight = imagesy($sourceImage);
    if ($sourceWidth <= 0 || $sourceHeight <= 0) {
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Unable to determine source image size',
      );
    }
    $extension = $this->getImageExtensionForRotation($sourcePath);
    if (!in_array($extension, array('jpg', 'png', 'gif', 'webp'), true)) {
      return array(
        'success' => false,
        'status' => 400,
        'message' => 'Image format does not support in-place scaling',
      );
    }
    $targetWidth = max((int) $targetWidth, 1);
    $targetHeight = max((int) $targetHeight, 1);
    $ratio = min(
      $targetWidth / $sourceWidth,
      $targetHeight / $sourceHeight,
      1
    );
    $outputWidth = max((int) floor($sourceWidth * $ratio), 1);
    $outputHeight = max((int) floor($sourceHeight * $ratio), 1);
    $targetImage = imagecreatetruecolor($outputWidth, $outputHeight);
    if (!$targetImage) {
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Unable to prepare image scaling',
      );
    }
    if ($extension == 'jpg') {
      $background = imagecolorallocate($targetImage, 255, 255, 255);
      imagefill($targetImage, 0, 0, $background);
    }
    else {
      imagealphablending($targetImage, false);
      $transparent = imagecolorallocatealpha($targetImage, 0, 0, 0, 127);
      imagefill($targetImage, 0, 0, $transparent);
      imagesavealpha($targetImage, true);
    }
    imagecopyresampled(
      $targetImage,
      $sourceImage,
      0,
      0,
      0,
      0,
      $outputWidth,
      $outputHeight,
      $sourceWidth,
      $sourceHeight
    );
    // Security (SEC-UPLOAD): temp file names come from a CSPRNG, never uniqid()
    $temporaryPath = $sourcePath . '.scale-' . bin2hex(random_bytes(8));
    $resolvedQuality = $this->resolveJpegQualityValue($jpgQuality);
    if ($extension == 'jpg') {
      $saved = @imagejpeg($targetImage, $temporaryPath, $resolvedQuality);
    }
    else if ($extension == 'png') {
      $saved = @imagepng($targetImage, $temporaryPath, 6);
    }
    else if ($extension == 'gif') {
      $saved = @imagegif($targetImage, $temporaryPath);
    }
    else if ($extension == 'webp') {
      $saved = @imagewebp($targetImage, $temporaryPath, $resolvedQuality);
    }
    else {
      $saved = false;
    }
    if (!$saved) {
      if (file_exists($temporaryPath)) {
        @unlink($temporaryPath);
      }
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Unable to save scaled image',
      );
    }
    if (!@rename($temporaryPath, $sourcePath)) {
      if (@copy($temporaryPath, $sourcePath)) {
        @unlink($temporaryPath);
      }
      else {
        @unlink($temporaryPath);
        return array(
          'success' => false,
          'status' => 500,
          'message' => 'Unable to replace original image after scaling',
        );
      }
    }
    @touch($sourcePath);
    return array(
      'success' => true,
      'width' => $outputWidth,
      'height' => $outputHeight,
    );
  }
  private function getImageExtensionForRotation($sourcePath) {
    $extension = strtolower((string) pathinfo($sourcePath, PATHINFO_EXTENSION));
    if ($extension == 'jpeg') {
      $extension = 'jpg';
    }
    return $extension;
  }
  private function compressImageInPlaceFile($sourcePath, $jpgQuality = null) {
    if (!$this->isImageProcessingAvailable()) {
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Image compression support is unavailable on this server',
      );
    }
    $sourceImage = $this->createImageResourceFromPath($sourcePath);
    if (!$sourceImage) {
      return array(
        'success' => false,
        'status' => 400,
        'message' => 'Only raster images can be compressed',
      );
    }
    $width = imagesx($sourceImage);
    $height = imagesy($sourceImage);
    if ($width <= 0 || $height <= 0) {
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Unable to determine source image size',
      );
    }
    $extension = $this->getImageExtensionForRotation($sourcePath);
    if (!in_array($extension, array('jpg', 'png', 'gif', 'webp'), true)) {
      return array(
        'success' => false,
        'status' => 400,
        'message' => 'Image format does not support in-place compression',
      );
    }
    if (in_array($extension, array('png', 'gif', 'webp'), true)) {
      @imagealphablending($sourceImage, false);
      @imagesavealpha($sourceImage, true);
    }
    // Security (SEC-UPLOAD): temp file names come from a CSPRNG, never uniqid()
    $temporaryPath = $sourcePath . '.compress-' . bin2hex(random_bytes(8));
    $resolvedQuality = $this->resolveJpegQualityValue($jpgQuality);
    if ($extension == 'jpg') {
      $saved = @imagejpeg($sourceImage, $temporaryPath, $resolvedQuality);
    }
    else if ($extension == 'png') {
      $saved = @imagepng($sourceImage, $temporaryPath, 6);
    }
    else if ($extension == 'gif') {
      $saved = @imagegif($sourceImage, $temporaryPath);
    }
    else if ($extension == 'webp') {
      $saved = @imagewebp($sourceImage, $temporaryPath, $resolvedQuality);
    }
    else {
      $saved = false;
    }
    if (!$saved) {
      if (file_exists($temporaryPath)) {
        @unlink($temporaryPath);
      }
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Unable to save compressed image',
      );
    }
    if (!@rename($temporaryPath, $sourcePath)) {
      if (@copy($temporaryPath, $sourcePath)) {
        @unlink($temporaryPath);
      }
      else {
        @unlink($temporaryPath);
        return array(
          'success' => false,
          'status' => 500,
          'message' => 'Unable to replace original image after compression',
        );
      }
    }
    @touch($sourcePath);
    return array(
      'success' => true,
    );
  }
  private function transformImageInPlaceFile($sourcePath, $transformMode = 'none', $jpgQuality = null) {
    $mode = strtolower(trim((string) $transformMode));
    if (!in_array($mode, array('sepia', 'black-and-white'), true)) {
      return array(
        'success' => false,
        'status' => 400,
        'message' => 'Unsupported in-place transform operation',
      );
    }
    if (
      !$this->isImageProcessingAvailable() ||
      !function_exists('imagefilter') ||
      !defined('IMG_FILTER_GRAYSCALE') ||
      !defined('IMG_FILTER_COLORIZE')
    ) {
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Image transform support is unavailable on this server',
      );
    }
    $sourceImage = $this->createImageResourceFromPath($sourcePath);
    if (!$sourceImage) {
      return array(
        'success' => false,
        'status' => 400,
        'message' => 'Only raster images can be transformed',
      );
    }
    $width = imagesx($sourceImage);
    $height = imagesy($sourceImage);
    if ($width <= 0 || $height <= 0) {
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Unable to determine source image size',
      );
    }
    $extension = $this->getImageExtensionForRotation($sourcePath);
    if (!in_array($extension, array('jpg', 'png', 'gif', 'webp'), true)) {
      return array(
        'success' => false,
        'status' => 400,
        'message' => 'Image format does not support in-place transform',
      );
    }
    if ($mode == 'black-and-white') {
      @imagefilter($sourceImage, IMG_FILTER_GRAYSCALE);
    }
    else if ($mode == 'sepia') {
      @imagefilter($sourceImage, IMG_FILTER_GRAYSCALE);
      @imagefilter($sourceImage, IMG_FILTER_COLORIZE, 90, 55, 30);
    }
    if (in_array($extension, array('png', 'gif', 'webp'), true)) {
      @imagealphablending($sourceImage, false);
      @imagesavealpha($sourceImage, true);
    }
    // Security (SEC-UPLOAD): temp file names come from a CSPRNG, never uniqid()
    $temporaryPath = $sourcePath . '.transform-' . bin2hex(random_bytes(8));
    $resolvedQuality = $this->resolveJpegQualityValue($jpgQuality);
    if ($extension == 'jpg') {
      $saved = @imagejpeg($sourceImage, $temporaryPath, $resolvedQuality);
    }
    else if ($extension == 'png') {
      $saved = @imagepng($sourceImage, $temporaryPath, 6);
    }
    else if ($extension == 'gif') {
      $saved = @imagegif($sourceImage, $temporaryPath);
    }
    else if ($extension == 'webp') {
      $saved = @imagewebp($sourceImage, $temporaryPath, $resolvedQuality);
    }
    else {
      $saved = false;
    }
    if (!$saved) {
      if (file_exists($temporaryPath)) {
        @unlink($temporaryPath);
      }
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Unable to save transformed image',
      );
    }
    if (!@rename($temporaryPath, $sourcePath)) {
      if (@copy($temporaryPath, $sourcePath)) {
        @unlink($temporaryPath);
      }
      else {
        @unlink($temporaryPath);
        return array(
          'success' => false,
          'status' => 500,
          'message' => 'Unable to replace original image after transform',
        );
      }
    }
    @touch($sourcePath);
    return array(
      'success' => true,
    );
  }
  private function saveImageResourceByExtension($imageResource, $outputPath, $extension) {
    if ($extension == 'jpg') {
      if (!function_exists('imagejpeg')) {
        return false;
      }
      return @imagejpeg($imageResource, $outputPath, 90);
    }
    if ($extension == 'png') {
      if (!function_exists('imagepng')) {
        return false;
      }
      return @imagepng($imageResource, $outputPath, 6);
    }
    if ($extension == 'gif') {
      if (!function_exists('imagegif')) {
        return false;
      }
      return @imagegif($imageResource, $outputPath);
    }
    if ($extension == 'webp') {
      if (!function_exists('imagewebp')) {
        return false;
      }
      return @imagewebp($imageResource, $outputPath, 90);
    }
    return false;
  }
  /**
   * Replace a JPG, PNG or WebP image's pixels with an uploaded JPG, PNG or
   * WebP image, re-encoded into the existing file's format (replaceFileContent,
   * haxtheweb/issues#1149). Mirrors replaceImageContentInPlace in haxcms-nodejs.
   */
  private function replaceImageContentInPlaceFile($sourcePath, $uploadPath, $jpgQuality = null) {
    if (!$this->isImageProcessingAvailable()) {
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Image processing support is unavailable on this server',
      );
    }
    $replaceable = array(
      IMAGETYPE_JPEG => 'jpg',
      IMAGETYPE_PNG => 'png',
      IMAGETYPE_WEBP => 'webp',
    );
    $sourceInfo = @getimagesize($sourcePath);
    $sourceType = is_array($sourceInfo) ? $sourceInfo[2] : 0;
    if (!isset($replaceable[$sourceType])) {
      return array(
        'success' => false,
        'status' => 400,
        'message' => 'Only JPG, PNG and WebP images can be replaced',
      );
    }
    $uploadInfo = @getimagesize($uploadPath);
    $uploadType = is_array($uploadInfo) ? $uploadInfo[2] : 0;
    $uploadImage = isset($replaceable[$uploadType]) ? $this->createImageResourceFromPath($uploadPath) : false;
    if (!$uploadImage) {
      return array(
        'success' => false,
        'status' => 400,
        'message' => 'The uploaded file must be a JPG, PNG or WebP image',
      );
    }
    $extension = $replaceable[$sourceType];
    if ($extension !== 'jpg') {
      @imagealphablending($uploadImage, false);
      @imagesavealpha($uploadImage, true);
    }
    // Security (SEC-UPLOAD): temp file names come from a CSPRNG, never uniqid()
    $temporaryPath = $sourcePath . '.replace-' . bin2hex(random_bytes(8));
    $resolvedQuality = $this->resolveJpegQualityValue($jpgQuality);
    if ($extension === 'jpg') {
      $saved = @imagejpeg($uploadImage, $temporaryPath, $resolvedQuality);
    }
    else if ($extension === 'png') {
      $saved = function_exists('imagepng') ? @imagepng($uploadImage, $temporaryPath, 6) : false;
    }
    else {
      $saved = function_exists('imagewebp') ? @imagewebp($uploadImage, $temporaryPath, $resolvedQuality) : false;
    }
    if (!$saved) {
      if (file_exists($temporaryPath)) {
        @unlink($temporaryPath);
      }
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Unable to replace image',
      );
    }
    if (!@rename($temporaryPath, $sourcePath)) {
      if (@copy($temporaryPath, $sourcePath)) {
        @unlink($temporaryPath);
      }
      else {
        @unlink($temporaryPath);
        return array(
          'success' => false,
          'status' => 500,
          'message' => 'Unable to replace image',
        );
      }
    }
    @touch($sourcePath);
    return array('success' => true);
  }
  private function rotateImageInPlaceFile($sourcePath, $degrees = 90) {
    if (
      !$this->isImageProcessingAvailable() ||
      !function_exists('imagerotate')
    ) {
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Image rotation support is unavailable on this server',
      );
    }
    $sourceImage = $this->createImageResourceFromPath($sourcePath);
    if (!$sourceImage) {
      return array(
        'success' => false,
        'status' => 400,
        'message' => 'Only raster images can be rotated',
      );
    }
    $extension = $this->getImageExtensionForRotation($sourcePath);
    if (!in_array($extension, array('jpg', 'png', 'gif', 'webp'), true)) {
      return array(
        'success' => false,
        'status' => 400,
        'message' => 'Image format does not support in-place rotation',
      );
    }
    $rotationDegrees = (int) $degrees;
    if ($rotationDegrees <= 0) {
      $rotationDegrees = 90;
    }
    $rotationDegrees = 360 - ($rotationDegrees % 360);
    if ($rotationDegrees == 360) {
      $rotationDegrees = 0;
    }
    $backgroundColor = imagecolorallocatealpha($sourceImage, 0, 0, 0, 127);
    $rotatedImage = @imagerotate($sourceImage, $rotationDegrees, $backgroundColor);
    if (!$rotatedImage) {
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Unable to rotate image',
      );
    }
    if (in_array($extension, array('png', 'gif', 'webp'), true)) {
      @imagealphablending($rotatedImage, false);
      @imagesavealpha($rotatedImage, true);
    }
    // Security (SEC-UPLOAD): temp file names come from a CSPRNG, never uniqid()
    $temporaryPath = $sourcePath . '.rotate-' . bin2hex(random_bytes(8));
    $saved = $this->saveImageResourceByExtension(
      $rotatedImage,
      $temporaryPath,
      $extension
    );
    if (!$saved) {
      if (file_exists($temporaryPath)) {
        @unlink($temporaryPath);
      }
      return array(
        'success' => false,
        'status' => 500,
        'message' => 'Unable to save rotated image',
      );
    }
    if (!@rename($temporaryPath, $sourcePath)) {
      if (@copy($temporaryPath, $sourcePath)) {
        @unlink($temporaryPath);
      }
      else {
        @unlink($temporaryPath);
        return array(
          'success' => false,
          'status' => 500,
          'message' => 'Unable to replace original image after rotation',
        );
      }
    }
    @touch($sourcePath);
    return array(
      'success' => true,
    );
  }
  private function getSiteSearchSiteName() {
    if (isset($this->params['site']) && isset($this->params['site']['name'])) {
      return (string) $this->params['site']['name'];
    }
    if (isset($this->params['siteName'])) {
      return (string) $this->params['siteName'];
    }
    return '';
  }
  private function parseSiteSearchBoolean($value) {
    if (is_bool($value)) {
      return $value;
    }
    if (is_numeric($value)) {
      return intval($value) === 1;
    }
    if (is_string($value)) {
      $normalized = strtolower(trim($value));
      return in_array($normalized, array('1', 'true', 'yes', 'on'));
    }
    return false;
  }
  private function parseSiteSearchLimit($value, $fallback = 25) {
    if (is_null($value) || $value === '') {
      return $fallback;
    }
    if (!is_numeric($value)) {
      return $fallback;
    }
    $limit = intval($value);
    if ($limit < 0) {
      return 0;
    }
    if ($limit > 200) {
      return 200;
    }
    return $limit;
  }
  private function normalizeSiteSearchFields($searchFieldValue = null) {
    $defaultFields = array('title', 'slug', 'description', 'tags', 'content');
    $allowedFields = array('id', 'title', 'slug', 'description', 'tags', 'content', 'location', 'parent');
    if (is_null($searchFieldValue) || $searchFieldValue === '') {
      return $defaultFields;
    }
    $values = is_array($searchFieldValue) ? $searchFieldValue : explode(',', (string) $searchFieldValue);
    $normalized = array();
    foreach ($values as $value) {
      $field = strtolower(trim((string) $value));
      if ($field == '') {
        continue;
      }
      if ($field == 'all') {
        return $defaultFields;
      }
      if (in_array($field, $allowedFields) && !in_array($field, $normalized)) {
        $normalized[] = $field;
      }
    }
    if (count($normalized) === 0) {
      return $defaultFields;
    }
    return $normalized;
  }
  private function normalizeSiteSearchOperation($value = null) {
    if (!is_string($value)) {
      return 'search';
    }
    $operation = strtolower(trim($value));
    if ($operation == 'replace') {
      return 'replace';
    }
    return 'search';
  }
  private function siteSearchTextReplace($value, $searchTerm, $replacement = '', $caseSensitive = false) {
    if (!is_string($value) || $value === '') {
      return array(
        'content' => '',
        'total' => 0,
      );
    }
    if (!is_string($searchTerm) || $searchTerm === '') {
      return array(
        'content' => $value,
        'total' => 0,
      );
    }
    if ($caseSensitive) {
      $total = substr_count($value, $searchTerm);
      return array(
        'content' => str_replace($searchTerm, $replacement, $value),
        'total' => $total,
      );
    }
    $source = (string) $value;
    $sourceLower = strtolower($source);
    $searchLower = strtolower((string) $searchTerm);
    $searchLength = strlen((string) $searchTerm);
    if ($searchLength < 1) {
      return array(
        'content' => $value,
        'total' => 0,
      );
    }
    $cursor = 0;
    $total = 0;
    $output = '';
    $foundAt = strpos($sourceLower, $searchLower, $cursor);
    while ($foundAt !== false) {
      $output .= substr($source, $cursor, $foundAt - $cursor);
      $output .= $replacement;
      $cursor = $foundAt + $searchLength;
      $total++;
      $foundAt = strpos($sourceLower, $searchLower, $cursor);
    }
    $output .= substr($source, $cursor);
    return array(
      'content' => $output,
      'total' => $total,
    );
  }
  private function parseSimpleSiteSearchSelector($selectorValue) {
    $selector = trim((string) $selectorValue);
    if ($selector == '') {
      return array('valid' => false, 'reason' => 'Selector query is required');
    }
    if (
      strpos($selector, ',') !== false ||
      strpos($selector, ' ') !== false ||
      strpos($selector, '>') !== false ||
      strpos($selector, '+') !== false ||
      strpos($selector, '~') !== false ||
      strpos($selector, ':') !== false
    ) {
      return array('valid' => false, 'reason' => 'Only simple selectors are supported (tag, tag[attr], tag[attr="value"], [attr])');
    }
    $pattern = '/^([a-zA-Z][a-zA-Z0-9-]*)?(?:\[\s*([a-zA-Z_:][a-zA-Z0-9:._-]*)\s*(?:=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\]\s"\']+)))?\s*\])?$/';
    // PREG_UNMATCHED_AS_NULL: a skipped alternative (e.g. the double-quoted
    // group when the value is single-quoted) is null instead of '', so the
    // isset() chain below picks the group that actually matched
    if (!preg_match($pattern, $selector, $matches, PREG_UNMATCHED_AS_NULL)) {
      return array('valid' => false, 'reason' => 'Invalid selector syntax');
    }
    $tag = isset($matches[1]) && $matches[1] != '' ? strtolower($matches[1]) : null;
    $attr = isset($matches[2]) && $matches[2] != '' ? strtolower($matches[2]) : null;
    $attrValue = null;
    if (isset($matches[3])) {
      $attrValue = $matches[3];
    }
    else if (isset($matches[4])) {
      $attrValue = $matches[4];
    }
    else if (isset($matches[5])) {
      $attrValue = $matches[5];
    }
    if (is_null($tag) && is_null($attr)) {
      return array('valid' => false, 'reason' => 'Selector must include at least a tag or attribute');
    }
    $selectorOut = '';
    if (!is_null($tag)) {
      $selectorOut .= $tag;
    }
    if (!is_null($attr)) {
      $selectorOut .= '[' . $attr;
      if (!is_null($attrValue)) {
        $selectorOut .= '="' . $attrValue . '"]';
      }
      else {
        $selectorOut .= ']';
      }
    }
    $xpath = !is_null($tag) ? '//' . $tag : '//*';
    if (!is_null($attr)) {
      if (!is_null($attrValue)) {
        $xpath .= '[@' . $attr . '=' . $this->siteSearchXPathLiteral($attrValue) . ']';
      }
      else {
        $xpath .= '[@' . $attr . ']';
      }
    }
    return array(
      'valid' => true,
      'selector' => $selectorOut,
      'xpath' => $xpath,
    );
  }
  private function siteSearchXPathLiteral($value) {
    if (strpos($value, "'") === false) {
      return "'" . $value . "'";
    }
    if (strpos($value, '"') === false) {
      return '"' . $value . '"';
    }
    $parts = explode("'", $value);
    $expression = 'concat(';
    for ($i = 0; $i < count($parts); $i++) {
      if ($i > 0) {
        $expression .= ", \"'\", ";
      }
      $expression .= "'" . $parts[$i] . "'";
    }
    $expression .= ')';
    return $expression;
  }
  private function siteSearchTagsValue($item) {
    if (!isset($item->metadata) || !isset($item->metadata->tags) || is_null($item->metadata->tags)) {
      return '';
    }
    if (is_array($item->metadata->tags)) {
      return implode(', ', $item->metadata->tags);
    }
    if (is_string($item->metadata->tags)) {
      return $item->metadata->tags;
    }
    return json_encode($item->metadata->tags);
  }
  private function getSiteSearchFieldValue($field, $item, $content = '') {
    switch ($field) {
      case 'id':
      case 'title':
      case 'slug':
      case 'description':
      case 'location':
      case 'parent':
        return isset($item->{$field}) ? (string) $item->{$field} : '';
      case 'tags':
        return $this->siteSearchTagsValue($item);
      case 'content':
        return is_string($content) ? $content : '';
    }
    return '';
  }
  private function siteSearchTextMatch($value, $searchTerm, $caseSensitive = false) {
    if (!is_string($value) || $value === '') {
      return null;
    }
    $needle = (string) $searchTerm;
    $haystack = $value;
    if (!$caseSensitive) {
      $needle = strtolower($needle);
      $haystack = strtolower($haystack);
    }
    $index = strpos($haystack, $needle);
    if ($index === false) {
      return null;
    }
    $length = strlen((string) $searchTerm);
    $start = max($index - 60, 0);
    $end = min($index + $length + 60, strlen($value));
    $snippet = preg_replace('/\s+/', ' ', trim(substr($value, $start, $end - $start)));
    return array(
      'index' => $index,
      'length' => $length,
      'snippet' => $snippet,
    );
  }
  private function siteSearchSelectorMatch($content, $selectorData) {
    if (!is_string($content) || trim($content) == '') {
      return null;
    }
    if (!isset($selectorData['xpath']) || $selectorData['xpath'] == '') {
      return null;
    }
    $previousState = libxml_use_internal_errors(true);
    $document = new DOMDocument();
    $loaded = $document->loadHTML(
      '<!doctype html><html><body><div id="hax-search-wrapper">' . $content . '</div></body></html>',
      LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
    );
    if (!$loaded) {
      libxml_clear_errors();
      libxml_use_internal_errors($previousState);
      return null;
    }
    $xpath = new DOMXPath($document);
    $nodes = $xpath->query($selectorData['xpath']);
    libxml_clear_errors();
    libxml_use_internal_errors($previousState);
    if (!$nodes || $nodes->length === 0) {
      return null;
    }
    $snippets = array();
    for ($i = 0; $i < $nodes->length && $i < 3; $i++) {
      $snippet = $document->saveHTML($nodes->item($i));
      $snippet = preg_replace('/\s+/', ' ', trim((string) $snippet));
      if (strlen($snippet) > 180) {
        $snippet = substr($snippet, 0, 177) . '...';
      }
      $snippets[] = $snippet;
    }
    return array(
      'count' => $nodes->length,
      'snippets' => $snippets,
    );
  }
  /**
   * Return default skeleton directories in precedence order.
   */
  private function getDefaultSkeletonDirectories() {
    return array(
      'user' => $GLOBALS['HAXCMS']->configDirectory . '/user/skeletons',
      'config' => $GLOBALS['HAXCMS']->configDirectory . '/skeletons',
      'core' => $GLOBALS['HAXCMS']->coreConfigPath . 'skeletons',
    );
  }
  /**
   * Discover skeleton directories, allowing integrations (like HAXiam) to alter search locations.
   * Precedence defaults to user -> config -> core and can be extended via hook.
   */
  private function getSkeletonDirectories() {
    $defaultDirs = $this->getDefaultSkeletonDirectories();
    $dirs = array();
    foreach ($defaultDirs as $dir) {
      if (is_dir($dir)) {
        $dirs[] = rtrim($dir, '/');
      }
    }
    $context = new stdClass();
    $context->directories = $dirs;
    $context->defaultDirectories = $defaultDirs;
    $GLOBALS['HAXCMS']->dispatchEvent('haxcms-skeleton-dirs', $context);
    if (!is_object($context) || !isset($context->directories) || !is_array($context->directories)) {
      return $dirs;
    }
    $finalDirs = array();
    foreach ($context->directories as $dir) {
      if (!is_string($dir)) {
        continue;
      }
      $normalizedDir = rtrim(trim($dir), '/');
      if ($normalizedDir === '' || !is_dir($normalizedDir)) {
        continue;
      }
      if (!in_array($normalizedDir, $finalDirs, true)) {
        $finalDirs[] = $normalizedDir;
      }
    }
    return $finalDirs;
  }
  /**
   * Normalize skeleton machine name for matching (filename or meta name).
   */
  private function normalizeSkeletonMachineName($value) {
    if (!is_string($value)) {
      return '';
    }
    return strtolower(trim(preg_replace('/\.json$/i', '', $value)));
  }
  /**
   * Resolve skeleton build payload by machine name from user/config/core skeleton folders.
   */
  private function resolveSkeletonBuildByMachineName($machineName) {
    $normalizedTarget = $this->normalizeSkeletonMachineName($machineName);
    if ($normalizedTarget === '') {
      return null;
    }
    $dirs = $this->getSkeletonDirectories();
    foreach ($dirs as $dir) {
      if (!($handle = opendir($dir))) { continue; }
      while (false !== ($file = readdir($handle))) {
        if ($file === '.' || $file === '..') { continue; }
        $filePath = $dir . '/' . $file;
        if (!is_file($filePath) || strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) !== 'json') {
          continue;
        }
        $json = @file_get_contents($filePath);
        $skeleton = json_decode($json, true);
        if (!is_array($skeleton)) {
          continue;
        }
        $normalizedFileName = $this->normalizeSkeletonMachineName(pathinfo($file, PATHINFO_FILENAME));
        $meta = isset($skeleton['meta']) && is_array($skeleton['meta']) ? $skeleton['meta'] : array();
        $normalizedMetaMachineName = $this->normalizeSkeletonMachineName(isset($meta['machineName']) ? $meta['machineName'] : '');
        $normalizedMetaName = $this->normalizeSkeletonMachineName(isset($meta['name']) ? $meta['name'] : '');
        if (
          $normalizedTarget === $normalizedFileName ||
          $normalizedTarget === $normalizedMetaMachineName ||
          $normalizedTarget === $normalizedMetaName
        ) {
          closedir($handle);
          return array(
            'filePath' => $filePath,
            'skeleton' => $skeleton,
            'build' => isset($skeleton['build']) && is_array($skeleton['build']) ? $skeleton['build'] : null,
          );
        }
      }
      closedir($handle);
    }
    return null;
  }
  /**
   * Resolve a trusted skeleton payload by matching machineName against theme keys/elements.
   * This allows from-skeleton requests to pass either skeleton machine name or theme machine name.
   */
  private function resolveSkeletonBuildByThemeMachineName($machineName) {
    $normalizedTarget = $this->normalizeSkeletonMachineName($machineName);
    if ($normalizedTarget === '') {
      return null;
    }
    $themes = $GLOBALS['HAXCMS']->getThemes();
    if (is_object($themes)) {
      $themes = (array)$themes;
    }
    if (!is_array($themes)) {
      return null;
    }
    $matchedThemeKey = null;
    foreach ($themes as $themeKey => $themeObj) {
      $normalizedKey = $this->normalizeSkeletonMachineName($themeKey);
      $themeElement = '';
      if (is_array($themeObj) && isset($themeObj['element']) && is_string($themeObj['element'])) {
        $themeElement = $themeObj['element'];
      }
      else if (is_object($themeObj) && isset($themeObj->element) && is_string($themeObj->element)) {
        $themeElement = $themeObj->element;
      }
      $normalizedElement = $this->normalizeSkeletonMachineName($themeElement);
      if (
        $normalizedTarget === $normalizedKey ||
        ($normalizedElement !== '' && $normalizedTarget === $normalizedElement)
      ) {
        $matchedThemeKey = $themeKey;
        break;
      }
    }
    if (is_null($matchedThemeKey)) {
      return null;
    }
    $fallbackSkeleton = $this->resolveSkeletonBuildByMachineName('default-starter');
    $trustedSkeleton = null;
    $trustedSkeletonFilePath = null;
    if (
      is_array($fallbackSkeleton) &&
      isset($fallbackSkeleton['skeleton']) &&
      is_array($fallbackSkeleton['skeleton'])
    ) {
      $trustedSkeleton = $fallbackSkeleton['skeleton'];
      $trustedSkeletonFilePath = isset($fallbackSkeleton['filePath'])
        ? $fallbackSkeleton['filePath']
        : null;
    }
    if (!is_array($trustedSkeleton)) {
      $trustedSkeleton = array(
        'meta' => array(),
        'site' => array(),
        'build' => array(
          'type' => 'skeleton',
          'structure' => 'from-skeleton',
          'items' => array(),
          'files' => array(),
        ),
      );
      $trustedSkeletonFilePath = 'generated:theme-fallback';
    }
    if (!isset($trustedSkeleton['meta']) || !is_array($trustedSkeleton['meta'])) {
      $trustedSkeleton['meta'] = array();
    }
    $trustedSkeleton['meta']['machineName'] = $matchedThemeKey;
    $trustedSkeleton['meta']['name'] = $matchedThemeKey;
    if (!isset($trustedSkeleton['site']) || !is_array($trustedSkeleton['site'])) {
      $trustedSkeleton['site'] = array();
    }
    $trustedSkeleton['site']['theme'] = $matchedThemeKey;
    if (
      isset($trustedSkeleton['_skeleton']) &&
      is_array($trustedSkeleton['_skeleton']) &&
      isset($trustedSkeleton['_skeleton']['fullThemeConfig'])
    ) {
      unset($trustedSkeleton['_skeleton']['fullThemeConfig']);
    }
    return array(
      'filePath' => $trustedSkeletonFilePath,
      'skeleton' => $trustedSkeleton,
      'build' => isset($trustedSkeleton['build']) && is_array($trustedSkeleton['build'])
        ? $trustedSkeleton['build']
        : null,
    );
  }
  /**
   * Build a compact signature from build items for fallback skeleton matching.
   */
  private function buildItemsSignature($items) {
    if (!is_array($items) || count($items) === 0) {
      return null;
    }
    $ids = array();
    foreach ($items as $item) {
      if (is_array($item) && isset($item['id']) && is_string($item['id'])) {
        $ids[] = $item['id'];
      }
      if (count($ids) >= 5) {
        break;
      }
    }
    if (count($ids) === 0) {
      return null;
    }
    return count($items) . ':' . implode('|', $ids);
  }
  /**
   * Resolve skeleton by comparing build item signatures when machineName is unavailable.
   */
  private function resolveSkeletonByBuildItems($items) {
    $targetSignature = $this->buildItemsSignature($items);
    if (is_null($targetSignature)) {
      return null;
    }
    $dirs = $this->getSkeletonDirectories();
    foreach ($dirs as $dir) {
      if (!($handle = opendir($dir))) { continue; }
      while (false !== ($file = readdir($handle))) {
        if ($file === '.' || $file === '..') { continue; }
        $filePath = $dir . '/' . $file;
        if (!is_file($filePath) || strtolower(pathinfo($filePath, PATHINFO_EXTENSION)) !== 'json') {
          continue;
        }
        $json = @file_get_contents($filePath);
        $skeleton = json_decode($json, true);
        if (!is_array($skeleton) || !isset($skeleton['build']) || !is_array($skeleton['build'])) {
          continue;
        }
        $skeletonBuildItems = isset($skeleton['build']['items']) && is_array($skeleton['build']['items'])
          ? $skeleton['build']['items']
          : array();
        $skeletonSignature = $this->buildItemsSignature($skeletonBuildItems);
        if (!is_null($skeletonSignature) && $skeletonSignature === $targetSignature) {
          closedir($handle);
          return array(
            'filePath' => $filePath,
            'skeleton' => $skeleton,
            'build' => $skeleton['build'],
          );
        }
      }
      closedir($handle);
    }
    return null;
  }
  /**
   * Convert arrays into stdClass objects recursively for metadata assignment.
   */
  private function toObject($value) {
    if (is_array($value)) {
      return json_decode(json_encode($value));
    }
    return $value;
  }
  /**
   * Get trusted settings from skeleton payload with fallbacks.
   */
  private function getTrustedSkeletonSettings($skeleton) {
    if (!is_array($skeleton)) {
      return null;
    }
    if (isset($skeleton['site']) && is_array($skeleton['site']) && isset($skeleton['site']['settings']) && is_array($skeleton['site']['settings'])) {
      return $skeleton['site']['settings'];
    }
    if (
      isset($skeleton['_skeleton']) &&
      is_array($skeleton['_skeleton']) &&
      isset($skeleton['_skeleton']['originalSettings']) &&
      is_array($skeleton['_skeleton']['originalSettings'])
    ) {
      return $skeleton['_skeleton']['originalSettings'];
    }
    if (
      isset($skeleton['_skeleton']) &&
      is_array($skeleton['_skeleton']) &&
      isset($skeleton['_skeleton']['originalMetadata']) &&
      is_array($skeleton['_skeleton']['originalMetadata']) &&
      isset($skeleton['_skeleton']['originalMetadata']['site']) &&
      is_array($skeleton['_skeleton']['originalMetadata']['site']) &&
      isset($skeleton['_skeleton']['originalMetadata']['site']['settings']) &&
      is_array($skeleton['_skeleton']['originalMetadata']['site']['settings'])
    ) {
      return $skeleton['_skeleton']['originalMetadata']['site']['settings'];
    }
    return null;
  }
  /**
   * Get trusted platform settings from skeleton payload with fallbacks.
   */
  private function getTrustedSkeletonPlatform($skeleton) {
    if (!is_array($skeleton)) {
      return null;
    }
    if (isset($skeleton['site']) && is_array($skeleton['site']) && isset($skeleton['site']['platform']) && is_array($skeleton['site']['platform'])) {
      return $skeleton['site']['platform'];
    }
    if (
      isset($skeleton['_skeleton']) &&
      is_array($skeleton['_skeleton']) &&
      isset($skeleton['_skeleton']['originalMetadata']) &&
      is_array($skeleton['_skeleton']['originalMetadata']) &&
      isset($skeleton['_skeleton']['originalMetadata']['platform']) &&
      is_array($skeleton['_skeleton']['originalMetadata']['platform'])
    ) {
      return $skeleton['_skeleton']['originalMetadata']['platform'];
    }
    return null;
  }
  /**
   * Build theme metadata from trusted skeleton payload.
   */
  private function getTrustedSkeletonTheme($skeleton) {
    if (!is_array($skeleton)) {
      return null;
    }
    $theme = null;
    if (
      isset($skeleton['_skeleton']) &&
      is_array($skeleton['_skeleton']) &&
      isset($skeleton['_skeleton']['fullThemeConfig']) &&
      is_array($skeleton['_skeleton']['fullThemeConfig'])
    ) {
      $fullThemeConfig = $skeleton['_skeleton']['fullThemeConfig'];
      $themeBase = array();
      if (isset($fullThemeConfig['settings']) && is_array($fullThemeConfig['settings'])) {
        $themeBase = $fullThemeConfig['settings'];
      }
      elseif (isset($skeleton['theme']) && is_array($skeleton['theme'])) {
        // Trimmed skeletons drop fullThemeConfig.settings; fall back to the
        // top-level theme object (registry defaults) so we keep path, name,
        // thumbnail, regions, etc.
        $themeBase = $skeleton['theme'];
      }
      if (isset($fullThemeConfig['element']) && is_string($fullThemeConfig['element']) && $fullThemeConfig['element'] !== '') {
        $themeBase['element'] = $fullThemeConfig['element'];
      }
      if (isset($fullThemeConfig['variables']) && is_array($fullThemeConfig['variables'])) {
        $themeBase['variables'] = $fullThemeConfig['variables'];
      }
      if (count($themeBase) > 0) {
        $theme = $themeBase;
      }
    }
    $skeletonThemeElement = '';
    if (
      isset($skeleton['site']) &&
      is_array($skeleton['site']) &&
      isset($skeleton['site']['theme']) &&
      is_string($skeleton['site']['theme']) &&
      $skeleton['site']['theme'] !== ''
    ) {
      $skeletonThemeElement = $skeleton['site']['theme'];
    }
    if ((!is_array($theme) || count($theme) === 0) && $skeletonThemeElement !== '') {
      $themes = $GLOBALS['HAXCMS']->getThemes();
      if (is_object($themes)) {
        $themes = json_decode(json_encode($themes), true);
      }
      if (!is_array($themes)) {
        $themes = array();
      }
      if (isset($themes[$skeletonThemeElement])) {
        $theme = json_decode(json_encode($themes[$skeletonThemeElement]), true);
      }
    }
    if (
      (!is_array($theme) || count($theme) === 0) &&
      isset($skeleton['theme']) &&
      (is_array($skeleton['theme']) || is_object($skeleton['theme']))
    ) {
      $theme = is_object($skeleton['theme'])
        ? json_decode(json_encode($skeleton['theme']), true)
        : $skeleton['theme'];
    }
    if (!is_array($theme) || count($theme) === 0) {
      return null;
    }
    if (!isset($theme['element']) && $skeletonThemeElement !== '') {
      $theme['element'] = $skeletonThemeElement;
    }
    if (
      !isset($theme['element']) &&
      isset($theme['path']) &&
      is_string($theme['path']) &&
      $theme['path'] !== ''
    ) {
      $pathParts = explode('/', $theme['path']);
      $inferred = array_pop($pathParts);
      $inferred = preg_replace('/\\.js$/', '', $inferred);
      if ($inferred !== '') {
        $theme['element'] = $inferred;
      }
    }
    if (!isset($theme['variables']) || !is_array($theme['variables'])) {
      $theme['variables'] = array();
    }
    return $theme;
  }

  /**
   * 
   * SITE LISTING CALLBACKS
   * 
   */



  /**
   * Directory that holds every HAXiam user's sites folder
   * (<root>/<userName>/sites/<siteName>). Resolution order:
   *   1. config->iamSitesRoot, for operators with a non-standard layout
   *   2. IAM_ROOT/users_sites, which HAXiam defines whenever it is active
   *   3. /var/www/sites, the location this code assumed before
   */
  protected function _haxiamSitesRoot() {
    $config = isset($GLOBALS['HAXCMS']->config) ? $GLOBALS['HAXCMS']->config : null;
    if ($config && isset($config->iamSitesRoot) && is_string($config->iamSitesRoot) && $config->iamSitesRoot !== '') {
      return rtrim($config->iamSitesRoot, '/');
    }
    if (defined('IAM_ROOT')) {
      return rtrim(IAM_ROOT, '/') . '/users_sites';
    }
    return '/var/www/sites';
  }

  /**
   * Helper method to validate if a user exists in HAXIAM and has set up their environment
   */
  private function _validateHAXIAMUser($userName) {
    // In HAXIAM, users have directories under <sites root>/{userName}
    $userPath = $this->_haxiamSitesRoot() . '/' . $userName;
    $sitesPath = $userPath . '/sites';
    
    // User must exist AND have a sites directory (indicating they've logged in and set up HAXIAM)
    return is_dir($userPath) && is_dir($sitesPath);
  }

  /**
   * Who really owns a site the user can see in their sites folder.
   *
   * A real directory at <root>/<user>/sites/<site> belongs to <user>. A
   * symlink there is a site someone shared with <user>; it is followed to
   * the real directory, which must sit at <root>/<owner>/_sites/<site> (or
   * <root>/<owner>/sites/<site>) inside the sites root, and <owner> is
   * returned. Anything else (missing, broken link, a link pointing outside
   * the sites root or at a differently named folder) returns null.
   *
   * @return string|null owner user name, or null when there is no such site
   */
  protected function _haxiamSiteOwner($userName, $siteName) {
    $root = $this->_haxiamSitesRoot();
    $sitePath = $root . '/' . $userName . '/sites/' . $siteName;
    if (!is_dir($sitePath)) {
      return null;
    }
    if (!is_link($sitePath)) {
      return $userName;
    }
    $realRoot = realpath($root);
    $realSite = realpath($sitePath);
    if ($realRoot === false || $realSite === false) {
      return null;
    }
    $prefix = rtrim($realRoot, '/') . '/';
    if (strpos($realSite, $prefix) !== 0) {
      return null;
    }
    // <owner>/<_sites|sites>/<site> and nothing deeper
    $parts = explode('/', substr($realSite, strlen($prefix)));
    if (
      count($parts) !== 3 ||
      $parts[0] === '' ||
      ($parts[1] !== '_sites' && $parts[1] !== 'sites') ||
      $parts[2] !== $siteName
    ) {
      return null;
    }
    return $parts[0];
  }

  /**
   * Helper method to validate that the user can share the specified site:
   * they own it, or it was shared with them (see _haxiamSiteOwner).
   */
  private function _validateUserOwnsSite($userName, $siteName) {
    return $this->_haxiamSiteOwner($userName, $siteName) !== null;
  }

  /**
   * Helper method to create a symlink in the target user's sites directory.
   * The link always points at the real owner's site, even when the person
   * sharing it only has it because it was shared with them, so access never
   * depends on a chain of links through other users.
   */
  private function _createUserSiteSymlink($sourceUser, $targetUser, $siteName) {
    $owner = $this->_haxiamSiteOwner($sourceUser, $siteName);
    if ($owner === null) {
      return array('success' => false, 'error' => 'Source site does not exist or is not owned by you');
    }

    // Target: where the symlink should be created in target user's directory
    $targetUserSitesDir = $this->_haxiamSitesRoot() . '/' . $targetUser . '/sites';
    $targetSitePath = $targetUserSitesDir . '/' . $siteName;

    // Check if target already has access (symlink or directory already
    // exists). This also covers sharing a site back with its owner.
    if (file_exists($targetSitePath) || is_link($targetSitePath)) {
      return array('success' => false, 'status' => 409, 'error' => 'User already has access to this site');
    }

    // Ensure target user's sites directory exists - DO NOT create it, fail if it doesn't exist
    if (!is_dir($targetUserSitesDir)) {
      return array('success' => false, 'status' => 400, 'error' => 'Target user has not set up HAXIAM yet - they must log in first');
    }

    // Create the symlink using relative path: ../../owner/sites/sitename
    $relativePath = '../../' . $owner . '/sites/' . $siteName;

    if (@symlink($relativePath, $targetSitePath)) {
      return array('success' => true, 'owner' => $owner);
    } else {
      return array('success' => false, 'error' => 'Failed to create symlink - check permissions');
    }
  }
}
