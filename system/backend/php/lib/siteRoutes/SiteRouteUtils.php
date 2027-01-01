<?php
include_once dirname(__FILE__) . '/../SingleSite.php';
include_once dirname(__FILE__) . '/../UnicodeTables.php';
include_once dirname(__FILE__) . '/../CanonicalFormat.php';
include_once dirname(__FILE__) . '/../HAXCMSApiMessageCodes.php';
include_once dirname(__FILE__) . '/../OpenApiSpecCache.php';
include_once dirname(__FILE__) . '/../HAXCMSCoreLog.php';
include_once dirname(__FILE__) . '/../ClientErrorMessage.php';
class SiteRouteUtils
{
    /**
     * Message for a Throwable raised inside an API route handler. haxcms-nodejs
     * (src/lib/requestErrorHandler.js sendRouteHandlerError) answers the same
     * envelope.
     */
    const ROUTE_HANDLER_ERROR_MESSAGE = 'Server error';

    /** The Throwable the 500 being sent is for, so the plugin log names its message (HAXCMSCoreLog). */
    private static $routeError = null;

    /**
     * Invariant: a Throwable raised inside a system or site API route handler
     * ends the request with the OpenAPI ApiError envelope
     * ({status: 500, data: {message: 'Server error'}}), never with PHP's
     * plain-text fatal-error page. The error is logged, never sent: it can
     * carry server paths. SiteApiRouter and SystemApiRouter call handlers
     * through this.
     */
    public static function invokeRouteHandler($handler, $context)
    {
        if (self::requestBodyWasLost()) {
            self::sendLostRequestBodyError($context);
            return null;
        }
        try {
            return call_user_func($handler, $context);
        } catch (Throwable $e) {
            self::sendRouteHandlerError($e, $context);
            return null;
        }
    }

    /**
     * Invariant: a request whose body PHP could not read in full is answered
     * with the 500 ApiError envelope, never handed to the route as a shorter
     * or empty body. PHP keeps a request body over 16 KiB in a temporary file;
     * when that file cannot be created (full disk, unwritable temp folder) PHP
     * keeps only the first part of the body and raises no error, so routes
     * would answer a 400 such as "Content body is required" that blames the
     * client. multipart/form-data is excluded: PHP moves it into $_POST /
     * $_FILES and php://input is empty by design.
     */
    public static function requestBodyWasLost()
    {
        if (!isset($_SERVER['CONTENT_LENGTH'])) {
            return false;
        }
        $declared = (string) $_SERVER['CONTENT_LENGTH'];
        if (!ctype_digit($declared) || (int) $declared <= 0) {
            return false;
        }
        $contentType = isset($_SERVER['CONTENT_TYPE']) ? strtolower((string) $_SERVER['CONTENT_TYPE']) : '';
        if (strpos($contentType, 'multipart/form-data') === 0) {
            return false;
        }
        $raw = @file_get_contents('php://input');
        return !is_string($raw) || strlen($raw) < (int) $declared;
    }

    /**
     * Whether the JSON text $raw could hold "items" as an object ({...}),
     * which a decode to arrays cannot tell from a list. Never false when it
     * does: a true for some other reason only costs the caller a second
     * decode. A key can be written with \u escapes, so letters escaped that
     * way count as a yes.
     */
    public static function itemsMayBeObject($raw)
    {
        $raw = (string) $raw;
        return stripos($raw, '\\u006') !== false
            || stripos($raw, '\\u007') !== false
            || preg_match('/"items"\s*+:\s*+\{/', $raw) !== 0;
    }

    public static function sendLostRequestBodyError($context = null)
    {
        @error_log(
            'haxcms: the request declared a ' . substr((string) $_SERVER['CONTENT_LENGTH'], 0, 20)
            . ' byte body but PHP could not read all of it; check free disk space and that'
            . ' PHP can write to its temporary folder (upload_tmp_dir / sys_temp_dir)'
        );
        if (PHP_SAPI !== 'cli' && headers_sent()) {
            return;
        }
        self::sendFormattedResponse(
            array('message' => self::ROUTE_HANDLER_ERROR_MESSAGE),
            array(
                'statusCode' => 500,
                'allowedFormats' => array('json'),
                'defaultFormat' => 'json',
            ),
            is_object($context) && isset($context->routeSuffix) && is_string($context->routeSuffix) ? $context->routeSuffix : '',
            is_object($context) && isset($context->apiBasePath) ? $context->apiBasePath : '/x/api'
        );
    }

    public static function sendRouteHandlerError($error, $context = null)
    {
        $label = '';
        if (is_object($context)) {
            $label = (isset($context->method) ? strtoupper((string) $context->method) : '')
                . ' ' . (isset($context->routeSuffix) && is_string($context->routeSuffix) ? $context->routeSuffix : '');
        }
        @error_log('haxcms: error in API route ' . substr(trim($label), 0, 120) . ': ' . get_class($error) . ': ' . $error->getMessage());
        // a response the handler already started cannot be replaced
        if (PHP_SAPI !== 'cli' && headers_sent()) {
            HAXCMSCoreLog::routeAnswered(500, trim($label), $error);
            return;
        }
        self::$routeError = $error;
        self::sendFormattedResponse(
            array('message' => self::ROUTE_HANDLER_ERROR_MESSAGE),
            array(
                'statusCode' => 500,
                'allowedFormats' => array('json'),
                'defaultFormat' => 'json',
            ),
            is_object($context) && isset($context->routeSuffix) && is_string($context->routeSuffix) ? $context->routeSuffix : '',
            is_object($context) && isset($context->apiBasePath) ? $context->apiBasePath : '/x/api'
        );
    }

    /**
     * Whether a site API caller reads as signed in for this site: signed in
     * and sending a valid X-HAXCMS-Site-Token for this site (bearer JWT +
     * site token, bound to user and site), or the CLI. Used by the routes
     * that are open at the gate but give a signed-in caller more: the entity
     * descriptor listing and entity record reads (haxtheweb/issues#3408).
     * Anyone not signed in is array('full' => false, 'status' => 0); a
     * signed-in caller without a valid site token for this site gets the
     * same 403 messages as the authenticated-site routes. Mirrors
     * haxcms-nodejs resolveEntityListingAccess (src/siteRoutes/v1/entities.js).
     *
     * @return array array('full' => bool, 'status' => int, 'message' => string)
     */
    public static function entityReadAccess($context, $site)
    {
        $authenticated = isset($context->auth) &&
            is_array($context->auth) &&
            !empty($context->auth['authenticated']);
        if (!$authenticated) {
            return array('full' => false, 'status' => 0, 'message' => '');
        }
        $haxcms = isset($GLOBALS['HAXCMS']) && is_object($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        $isCli = ($haxcms && method_exists($haxcms, 'isCLI'))
            ? ($haxcms->isCLI() === true)
            : (PHP_SAPI === 'cli');
        if ($isCli) {
            return array('full' => true, 'status' => 0, 'message' => '');
        }
        $siteToken = method_exists($context, 'getHeader') ? $context->getHeader('X-HAXCMS-Site-Token') : null;
        $userName = isset($context->auth['userName']) ? (string) $context->auth['userName'] : '';
        $siteName = '';
        if (
            isset($site->manifest->metadata) &&
            isset($site->manifest->metadata->site) &&
            isset($site->manifest->metadata->site->name)
        ) {
            $siteName = (string) $site->manifest->metadata->site->name;
        } elseif (isset($site->name)) {
            $siteName = (string) $site->name;
        }
        $message = '';
        if (is_null($siteToken) || $siteToken === '') {
            $message = 'X-HAXCMS-Site-Token header is required for this endpoint';
        } elseif ($userName === '' || $siteName === '') {
            $message = 'Unable to resolve site token context';
        } elseif (
            !$haxcms ||
            !method_exists($haxcms, 'validateRequestToken') ||
            !$haxcms->validateRequestToken($siteToken, $userName . ':' . $siteName)
        ) {
            $message = 'Invalid X-HAXCMS-Site-Token header';
        }
        if ($message !== '') {
            return array('full' => false, 'status' => 403, 'message' => $message);
        }
        return array('full' => true, 'status' => 0, 'message' => '');
    }

    public static function getRequestPath()
    {
        if (isset($_SERVER['REQUEST_URI'])) {
            $requestPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
            if (is_string($requestPath) && $requestPath != '') {
                return $requestPath;
            }
        }
        return '/';
    }
    public static function getRelativePathFromScript($requestPath = '')
    {
        $path = is_string($requestPath) && $requestPath != ''
            ? $requestPath
            : self::getRequestPath();
        $scriptDirectory = '';
        if (isset($_SERVER['SCRIPT_NAME']) && is_string($_SERVER['SCRIPT_NAME'])) {
            $scriptDirectory = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
        }
        if ($scriptDirectory == '.' || $scriptDirectory == '/') {
            $scriptDirectory = '';
        }
        $scriptDirectory = SingleSite::withoutLink(rtrim($scriptDirectory, '/'));
        if ($scriptDirectory != '' && strpos($path, $scriptDirectory) === 0) {
            $path = substr($path, strlen($scriptDirectory));
        }
        if (!is_string($path) || $path == '') {
            return '/';
        }
        if (substr($path, 0, 1) != '/') {
            $path = '/' . $path;
        }
        return $path;
    }
    public static function isSiteApiPath($relativePath = '')
    {
        $path = is_string($relativePath) && $relativePath != ''
            ? $relativePath
            : self::getRelativePathFromScript();
        return (bool) preg_match('/^\/x\/api(?:\/|$)/', $path);
    }
    public static function getApiBasePathFromRequestPath($requestPath = '')
    {
        $path = is_string($requestPath) && $requestPath != ''
            ? $requestPath
            : self::getRequestPath();
        $matched = array();
        if (preg_match('/^(.*\/x\/api)(?:\/.*)?$/', $path, $matched) === 1 && isset($matched[1])) {
            return $matched[1];
        }
        return '/x/api';
    }
    public static function getRouteSuffixFromRelativePath($relativePath = '')
    {
        $path = is_string($relativePath) && $relativePath != ''
            ? $relativePath
            : self::getRelativePathFromScript();
        if (!self::isSiteApiPath($path)) {
            return null;
        }
        $suffix = preg_replace('/^\/x\/api\/?/', '', $path);
        if (!is_string($suffix)) {
            return '';
        }
        return trim($suffix, '/');
    }
    public static function getRequestMethod()
    {
        if (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])) {
            return strtoupper($_SERVER['REQUEST_METHOD']);
        }
        return 'GET';
    }
    /**
     * Method used to resolve an API route and its access policy. HEAD is
     * answered by the GET route (RFC 9110 9.3.2), the same as Express does for
     * haxcms-nodejs (registryMethod in src/lib/asyncRoute.js); the web server
     * drops the body for HEAD on the way out.
     */
    public static function getRouteMethod()
    {
        $method = self::getRequestMethod();
        return $method === 'HEAD' ? 'GET' : $method;
    }
    public static function getBearerTokenFromRequest()
    {
        $auth = null;
        if (isset($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION'])) {
            $auth = $_SERVER['HTTP_AUTHORIZATION'];
        }
        if ($auth === null && isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && is_string($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $auth = $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        if ($auth === null) {
            $envAuth = getenv('HTTP_AUTHORIZATION');
            if (is_string($envAuth) && $envAuth !== '') {
                $auth = $envAuth;
            }
        }
        if ($auth === null && function_exists('getallheaders')) {
            $headers = getallheaders();
            if (is_array($headers)) {
                foreach ($headers as $key => $value) {
                    if (strcasecmp($key, 'Authorization') === 0) {
                        $auth = $value;
                        break;
                    }
                }
            }
        }
        if ($auth === null || $auth === '') {
            return null;
        }
        $parts = explode(' ', trim($auth));
        if (count($parts) === 2 && strcasecmp($parts[0], 'Bearer') === 0) {
            $token = trim($parts[1]);
            return $token !== '' ? $token : null;
        }
        return null;
    }
    public static function validateSiteToken($siteName, $token)
    {
        if (
            isset($GLOBALS['HAXCMS']) &&
            is_object($GLOBALS['HAXCMS']) &&
            method_exists($GLOBALS['HAXCMS'], 'validateRequestToken')
        ) {
            $userName = $GLOBALS['HAXCMS']->getRequestTokenUserName();
            $tokenValue = $userName . ':' . (string) $siteName;
            return $GLOBALS['HAXCMS']->validateRequestToken($token, $tokenValue);
        }
        return false;
    }
    public static function getQueryValue($key, $fallbackValue = '')
    {
        if (!isset($_GET) || !is_array($_GET)) {
            return $fallbackValue;
        }
        if (array_key_exists($key, $_GET)) {
            return $_GET[$key];
        }
        // PHP's query-string parser converts '.' to '_' in $_GET keys,
        // so a param like 'page.limit' arrives as 'page_limit'. Fall back
        // to the underscore variant so dotted query params resolve.
        $underscoreKey = str_replace('.', '_', (string) $key);
        if ($underscoreKey !== $key && array_key_exists($underscoreKey, $_GET)) {
            return $_GET[$underscoreKey];
        }
        return $fallbackValue;
    }
    public static function getCsvQuery($key)
    {
        $value = self::getQueryValue($key, '');
        if (is_array($value)) {
            $values = array();
            foreach ($value as $item) {
                $part = trim((string) $item);
                if ($part != '') {
                    $values[] = $part;
                }
            }
            return $values;
        }
        if (!is_string($value) || trim($value) == '') {
            return array();
        }
        $parts = explode(',', $value);
        $output = array();
        foreach ($parts as $part) {
            $cleanPart = trim((string) $part);
            if ($cleanPart != '') {
                $output[] = $cleanPart;
            }
        }
        return $output;
    }
    public static function getNumberQuery($key, $fallbackValue, $min = null, $max = null)
    {
        $value = self::getQueryValue($key, $fallbackValue);
        if (!is_numeric($value)) {
            return $fallbackValue;
        }
        $output = intval($value);
        if (!is_null($min) && $output < $min) {
            $output = $min;
        }
        if (!is_null($max) && $output > $max) {
            $output = $max;
        }
        return $output;
    }
    public static function getBooleanQuery($key, $fallbackValue = null)
    {
        $value = self::getQueryValue($key, null);
        if ($value === null) {
            return $fallbackValue;
        }
        if (is_bool($value)) {
            return $value;
        }
        if (is_numeric($value)) {
            return intval($value) !== 0;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (
                $normalized == '1' ||
                $normalized == 'true' ||
                $normalized == 'yes' ||
                $normalized == 'on'
            ) {
                return true;
            }
            if (
                $normalized == '0' ||
                $normalized == 'false' ||
                $normalized == 'no' ||
                $normalized == 'off'
            ) {
                return false;
            }
        }
        return $fallbackValue;
    }
    public static function normalizeTagList($tags)
    {
        if (is_array($tags)) {
            $output = array();
            foreach ($tags as $tag) {
                $cleanTag = trim((string) $tag);
                if ($cleanTag != '') {
                    $output[] = $cleanTag;
                }
            }
            return $output;
        }
        if (is_string($tags)) {
            $parts = explode(',', $tags);
            $output = array();
            foreach ($parts as $part) {
                $cleanTag = trim($part);
                if ($cleanTag != '') {
                    $output[] = $cleanTag;
                }
            }
            return $output;
        }
        return array();
    }
    public static function toIsoDateFromUnixTime($value)
    {
        if (!is_numeric($value)) {
            return null;
        }
        $seconds = floatval($value);
        if ($seconds <= 0) {
            return null;
        }
        // the format of JavaScript's Date.toISOString(), the same as
        // haxcms-nodejs and site-spec.yaml: 2025-10-09T08:53:20.000Z
        return CanonicalFormat::isoDate($seconds);
    }
    public static function getVersion()
    {
        if (
            isset($GLOBALS['HAXCMS']) &&
            is_object($GLOBALS['HAXCMS']) &&
            method_exists($GLOBALS['HAXCMS'], 'getHAXCMSVersion')
        ) {
            return $GLOBALS['HAXCMS']->getHAXCMSVersion();
        }
        return '0.0.0';
    }
    public static function normalizePathForResponse($value = '')
    {
        return str_replace('\\', '/', (string) $value);
    }
    public static function normalizeBasePath($basePath = '/')
    {
        $output = trim((string) $basePath);
        if ($output == '') {
            $output = '/';
        }
        if (substr($output, 0, 1) != '/') {
            $output = '/' . $output;
        }
        if (substr($output, -1) != '/') {
            $output .= '/';
        }
        return $output;
    }
    /**
     * Generate a UUID (RFC 4122 v4).
     *
     * Security (SEC-EXPORT): uses random_bytes (CSPRNG) instead of
     * mt_rand so generated IDs are not predictable. Consistent with
     * HAXCMS::generateUUID and JSONOutlineSchemaItem::generateUUID. These
     * IDs are non-secret (exposed in URLs/metadata).
     */
    public static function generateUUID()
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
    /**
     * Clean up a title / sanitize the input string for slug usage
     */
    public static function cleanSlug($value)
    {
        if (
            isset($GLOBALS['HAXCMS']) &&
            is_object($GLOBALS['HAXCMS']) &&
            method_exists($GLOBALS['HAXCMS'], 'cleanTitle')
        ) {
            return $GLOBALS['HAXCMS']->cleanTitle($value);
        }
        $clean = trim((string) $value);
        $clean = str_replace(array('./', '../'), '', $clean);
        $clean = strtolower(str_replace(' ', '-', $clean));
        $clean = preg_replace(UnicodeTables::notLetterOrNumberRun('_\-\/'), '-', $clean);
        $clean = UnicodeTables::lowerCase(preg_replace('/--+/u', '-', (string) $clean));
        // strip leading/trailing dots, hyphens and slashes left behind by the
        // single-pass traversal strip above so a slug never starts or ends
        // with separators (e.g. "../etc" -> "etc", not "-etc").
        $clean = trim($clean, '-./');
        return $clean !== '' ? $clean : 'blank';
    }
    public static function getSiteBasePath($site)
    {
        if (
            !isset($site) ||
            !isset($site->manifest) ||
            !isset($site->manifest->metadata) ||
            !isset($site->manifest->metadata->site) ||
            !isset($site->manifest->metadata->site->name)
        ) {
            return '/';
        }
        $siteName = (string) $site->manifest->metadata->site->name;
        $basePath = '/';
        $sitesDirectory = '_sites';
        if (
            isset($GLOBALS['HAXCMS']) &&
            is_object($GLOBALS['HAXCMS']) &&
            isset($GLOBALS['HAXCMS']->basePath)
        ) {
            $basePath = self::normalizeBasePath($GLOBALS['HAXCMS']->basePath);
            if (SingleSite::is($GLOBALS['HAXCMS'], $siteName)) {
                return $basePath;
            }
            if (isset($GLOBALS['HAXCMS']->sitesDirectory) && $GLOBALS['HAXCMS']->sitesDirectory != '') {
                $sitesDirectory = $GLOBALS['HAXCMS']->sitesDirectory;
            }
        }
        if (
            isset($site->basePath) &&
            is_string($site->basePath) &&
            strpos($site->basePath, '/' . $sitesDirectory . '/') !== false
        ) {
            return $basePath . $sitesDirectory . '/' . $siteName . '/';
        }
        return $basePath . $siteName . '/';
    }
    public static function getSiteLanguage($site)
    {
        if (
            isset($site) &&
            isset($site->manifest) &&
            isset($site->manifest->metadata) &&
            isset($site->manifest->metadata->site) &&
            isset($site->manifest->metadata->site->settings) &&
            isset($site->manifest->metadata->site->settings->lang) &&
            $site->manifest->metadata->site->settings->lang != ''
        ) {
            return (string) $site->manifest->metadata->site->settings->lang;
        }
        if (isset($site) && isset($site->language) && $site->language != '') {
            return (string) $site->language;
        }
        return 'en';
    }
    public static function getSiteTheme($site)
    {
        if (
            isset($site) &&
            isset($site->manifest) &&
            isset($site->manifest->metadata) &&
            isset($site->manifest->metadata->theme) &&
            isset($site->manifest->metadata->theme->element) &&
            $site->manifest->metadata->theme->element != ''
        ) {
            return (string) $site->manifest->metadata->theme->element;
        }
        return null;
    }
    public static function getSiteDirectory($site)
    {
        if (isset($site) && isset($site->siteDirectory) && is_string($site->siteDirectory) && $site->siteDirectory != '') {
            return rtrim($site->siteDirectory, '/');
        }
        if (
            isset($site) &&
            isset($site->directory) &&
            isset($site->manifest) &&
            isset($site->manifest->metadata) &&
            isset($site->manifest->metadata->site) &&
            isset($site->manifest->metadata->site->name)
        ) {
            return rtrim((string) $site->directory, '/') . '/' . (string) $site->manifest->metadata->site->name;
        }
        return '';
    }
    public static function normalizeManifestItems($site)
    {
        if (!isset($site) || !isset($site->manifest) || !isset($site->manifest->items)) {
            return array();
        }
        if (is_array($site->manifest->items)) {
            $items = array();
            foreach ($site->manifest->items as $item) {
                if ($item) {
                    $items[] = $item;
                }
            }
            return $items;
        }
        if (is_object($site->manifest->items)) {
            $items = array();
            foreach ($site->manifest->items as $item) {
                if ($item) {
                    $items[] = $item;
                }
            }
            return $items;
        }
        return array();
    }
    public static function getOrderedItems($site)
    {
        $items = self::normalizeManifestItems($site);
        if (
            isset($site) &&
            isset($site->manifest) &&
            method_exists($site->manifest, 'orderTree')
        ) {
            try {
                $ordered = $site->manifest->orderTree($items);
                if (is_array($ordered)) {
                    return $ordered;
                }
            }
            catch (Exception $e) {
            }
        }
        return $items;
    }
    /**
     * JavaScript's decodeURIComponent: %XX sequences are decoded and a + stays
     * a +. A value that is not a valid encoding (a % not followed by two hex
     * digits, bytes that are not UTF-8) is kept as it is, where
     * decodeURIComponent would throw. haxcms-nodejs decodeUriComponentOrKeep
     * follows the same rule.
     */
    public static function decodeUriComponentOrKeep($value)
    {
        $text = (string) $value;
        if (preg_match('/%(?![0-9a-fA-F]{2})/', $text) === 1) {
            return $text;
        }
        $decoded = rawurldecode($text);
        if (!mb_check_encoding($decoded, 'UTF-8')) {
            return $text;
        }
        return $decoded;
    }
    public static function findItemByIdOrSlug($site, $idOrSlug = '')
    {
        $value = self::decodeUriComponentOrKeep(trim((string) $idOrSlug));
        if ($value == '' || !isset($site) || !isset($site->manifest)) {
            return null;
        }
        if (method_exists($site->manifest, 'getItemById')) {
            $byId = $site->manifest->getItemById($value);
            if ($byId) {
                return $byId;
            }
        }
        if (method_exists($site->manifest, 'getItemByProperty')) {
            $bySlug = $site->manifest->getItemByProperty('slug', $value);
            if ($bySlug) {
                return $bySlug;
            }
        }
        foreach (self::normalizeManifestItems($site) as $item) {
            if (
                (isset($item->id) && (string) $item->id === $value) ||
                (isset($item->slug) && (string) $item->slug === $value)
            ) {
                return $item;
            }
        }
        // a slug saved with a leading "/" answers to the value without it
        foreach (self::normalizeManifestItems($site) as $item) {
            if (isset($item->slug) && HAXCMSSite::legacySlugMatches($item->slug, $value)) {
                return $item;
            }
        }
        return null;
    }
    public static function getItemContent($site, $item)
    {
        if (!isset($site) || !isset($item) || !method_exists($site, 'getPageContent')) {
            return '';
        }
        if (method_exists($site, 'loadNode') && isset($item->id)) {
            $page = $site->loadNode($item->id);
            if ($page) {
                $content = $site->getPageContent($page);
                if (is_string($content)) {
                    return $content;
                }
            }
        }
        $content = $site->getPageContent($item);
        if (is_string($content)) {
            return $content;
        }
        return '';
    }
    public static function normalizeSortTokens($sortValue = '', $defaultSort = '')
    {
        $source = trim((string) $sortValue);
        if ($source == '' && $defaultSort != '') {
            $source = trim((string) $defaultSort);
        }
        if ($source == '') {
            return array();
        }
        $parts = explode(',', $source);
        $tokens = array();
        foreach ($parts as $part) {
            $clean = trim((string) $part);
            if ($clean == '') {
                continue;
            }
            $desc = false;
            if (substr($clean, 0, 1) == '-') {
                $desc = true;
                $clean = substr($clean, 1);
            }
            if ($clean != '') {
                $tokens[] = array(
                    'key' => $clean,
                    'desc' => $desc,
                );
            }
        }
        return $tokens;
    }
    public static function getValueByPath($record, $pathExpression = '')
    {
        $parts = explode('.', (string) $pathExpression);
        $parts = array_values(array_filter($parts, function ($part) {
            return $part !== '';
        }));
        if (count($parts) == 0) {
            return null;
        }
        $active = $record;
        foreach ($parts as $part) {
            if (is_array($active) && array_key_exists($part, $active)) {
                $active = $active[$part];
                continue;
            }
            if (is_object($active) && isset($active->{$part})) {
                $active = $active->{$part};
                continue;
            }
            return null;
        }
        return $active;
    }
    public static function comparePrimitiveValues($a, $b, $desc = false)
    {
        $aUndefined = is_null($a);
        $bUndefined = is_null($b);
        if ($aUndefined && $bUndefined) {
            return 0;
        }
        if ($aUndefined) {
            return $desc ? 1 : -1;
        }
        if ($bUndefined) {
            return $desc ? -1 : 1;
        }
        if (is_numeric($a) && is_numeric($b)) {
            $aNum = floatval($a);
            $bNum = floatval($b);
            if ($aNum == $bNum) {
                return 0;
            }
            if ($desc) {
                return $aNum < $bNum ? 1 : -1;
            }
            return $aNum < $bNum ? -1 : 1;
        }
        $aValue = strtolower((string) $a);
        $bValue = strtolower((string) $b);
        if ($aValue == $bValue) {
            return 0;
        }
        if ($desc) {
            return $aValue < $bValue ? 1 : -1;
        }
        return $aValue < $bValue ? -1 : 1;
    }
    public static function sortRecords($records = array(), $sortValue = '', $defaultSort = '')
    {
        $tokens = self::normalizeSortTokens($sortValue, $defaultSort);
        if (count($tokens) == 0) {
            return $records;
        }
        usort($records, function ($a, $b) use ($tokens) {
            foreach ($tokens as $token) {
                $aValue = SiteRouteUtils::getValueByPath($a, $token['key']);
                $bValue = SiteRouteUtils::getValueByPath($b, $token['key']);
                if (is_null($aValue) && strpos($token['key'], '.') === false) {
                    $aValue = SiteRouteUtils::getValueByPath($a, 'metadata.' . $token['key']);
                }
                if (is_null($bValue) && strpos($token['key'], '.') === false) {
                    $bValue = SiteRouteUtils::getValueByPath($b, 'metadata.' . $token['key']);
                }
                $comparison = SiteRouteUtils::comparePrimitiveValues($aValue, $bValue, $token['desc']);
                if ($comparison !== 0) {
                    return $comparison;
                }
            }
            return 0;
        });
        return $records;
    }
    public static function paginateRecords($records = array(), $defaultLimit = 25, $maxLimit = 200)
    {
        $limit = self::getNumberQuery('page.limit', $defaultLimit, 1, $maxLimit);
        $offset = self::getNumberQuery('page.offset', 0, 0);
        return array(
            'page' => array(
                'limit' => $limit,
                'offset' => $offset,
                'total' => count($records),
            ),
            'records' => array_slice($records, $offset, $limit),
        );
    }
    public static function projectRecord($record, $fields = array())
    {
        if (!is_array($fields) || count($fields) == 0) {
            return $record;
        }
        $output = array();
        foreach ($fields as $field) {
            // a field that is there with a null value is kept, a missing one
            // is left out (the same as haxcms-nodejs projectRecord)
            $found = false;
            $value = self::lookupValueByPath($record, $field, $found);
            if ($found) {
                self::setValueByPath($output, $field, $value);
            }
        }
        // a record is a JSON object even when no field matched: {} not []
        if (count($output) === 0) {
            return new stdClass();
        }
        return $output;
    }
    /**
     * getValueByPath, also telling whether the path exists ($found), so a
     * value that is null can be told apart from a missing one.
     */
    public static function lookupValueByPath($record, $pathExpression, &$found)
    {
        $found = false;
        $parts = explode('.', (string) $pathExpression);
        $parts = array_values(array_filter($parts, function ($part) {
            return $part !== '';
        }));
        if (count($parts) == 0) {
            return null;
        }
        $active = $record;
        foreach ($parts as $part) {
            if (is_array($active) && array_key_exists($part, $active)) {
                $active = $active[$part];
                continue;
            }
            if (is_object($active) && property_exists($active, $part)) {
                $active = $active->{$part};
                continue;
            }
            return null;
        }
        $found = true;
        return $active;
    }
    /**
     * Put an item's previous / next / parent / children links on a record.
     * A link the page does not have (no previous page, a top-level page) is
     * left out of links, not sent as null: the same as haxcms-nodejs
     * appendItemNavigationLinks and the ItemRecord example in site-spec.yaml.
     */
    public static function applyItemNavigationLinks(&$record, $navigation)
    {
        if (!isset($record['links']) || !is_array($record['links'])) {
            $record['links'] = array();
        }
        foreach (array('previous', 'next', 'parent', 'children') as $rel) {
            if (isset($navigation[$rel]) && is_string($navigation[$rel]) && $navigation[$rel] !== '') {
                $record['links'][$rel] = $navigation[$rel];
            }
            else {
                unset($record['links'][$rel]);
            }
        }
    }
    public static function projectCollection($records = array(), $fields = array())
    {
        if (!is_array($fields) || count($fields) == 0) {
            return $records;
        }
        $output = array();
        foreach ($records as $record) {
            $output[] = self::projectRecord($record, $fields);
        }
        return $output;
    }
    public static function setValueByPath(&$target, $pathExpression, $value)
    {
        $parts = explode('.', (string) $pathExpression);
        $parts = array_values(array_filter($parts, function ($part) {
            return $part !== '';
        }));
        if (count($parts) == 0) {
            return;
        }
        $active = &$target;
        for ($i = 0; $i < count($parts) - 1; $i++) {
            $part = $parts[$i];
            if (!isset($active[$part]) || !is_array($active[$part])) {
                $active[$part] = array();
            }
            $active = &$active[$part];
        }
        $active[$parts[count($parts) - 1]] = $value;
    }
    public static function detectResponseFormat($allowedFormats = array('json'), $defaultFormat = 'json', $routeSuffix = '')
    {
        $normalizedAllowed = self::normalizeAllowedFormats($allowedFormats);
        $suffix = strtolower((string) $routeSuffix);
        if (preg_match('/\.yaml$/', $suffix)) {
            return 'yaml';
        }
        if (preg_match('/\.json$/', $suffix)) {
            return 'json';
        }
        $queryFormat = self::normalizeFormatValue(self::getQueryValue('format', ''));
        if ($queryFormat != '' && in_array($queryFormat, $normalizedAllowed, true)) {
            return $queryFormat;
        }
        $normalizedDefault = self::normalizeFormatValue($defaultFormat);
        if ($normalizedDefault != '' && in_array($normalizedDefault, $normalizedAllowed, true)) {
            return $normalizedDefault;
        }
        return $normalizedAllowed[0];
    }
    public static function normalizeAllowedFormats($allowedFormats = array('json'))
    {
        $normalized = array();
        foreach ($allowedFormats as $format) {
            $cleanFormat = self::normalizeFormatValue($format);
            if ($cleanFormat != '' && !in_array($cleanFormat, $normalized, true)) {
                $normalized[] = $cleanFormat;
            }
        }
        if (count($normalized) == 0) {
            $normalized[] = 'json';
        }
        return $normalized;
    }
    public static function normalizeFormatValue($value = '')
    {
        $normalized = strtolower(trim((string) $value));
        $aliases = array(
            'json' => 'json',
            'application/json' => 'json',
            'application/vnd.oai.openapi+json' => 'json',
            'application/vnd.oai.openapi+json;version=3.0' => 'json',
            'md' => 'md',
            'markdown' => 'md',
            'text/markdown' => 'md',
            'yaml' => 'yaml',
            'yml' => 'yaml',
            'application/yaml' => 'yaml',
            'application/x-yaml' => 'yaml',
            'text/yaml' => 'yaml',
            'xml' => 'xml',
            'application/xml' => 'xml',
            'text/xml' => 'xml',
            'html' => 'html',
            'text/html' => 'html',
        );
        if (array_key_exists($normalized, $aliases)) {
            return $aliases[$normalized];
        }
        return '';
    }
    public static function getFormatMimeType($format = 'json')
    {
        $map = array(
            'json' => 'application/json; charset=utf-8',
            'md' => 'text/markdown; charset=utf-8',
            'yaml' => 'application/yaml; charset=utf-8',
            'xml' => 'application/xml; charset=utf-8',
            'html' => 'text/html; charset=utf-8',
        );
        if (array_key_exists($format, $map)) {
            return $map[$format];
        }
        return 'text/plain; charset=utf-8';
    }
    public static function sendFormattedResponse(
        $data,
        $options = array(),
        $routeSuffix = '',
        $apiBasePath = '/x/api'
    ) {
        $statusCode = isset($options['statusCode']) ? intval($options['statusCode']) : 200;
        $allowedFormats = isset($options['allowedFormats']) && is_array($options['allowedFormats'])
            ? $options['allowedFormats']
            : array('json');
        $defaultFormat = isset($options['defaultFormat']) ? $options['defaultFormat'] : 'json';
        $envelope = !(isset($options['envelope']) && $options['envelope'] === false);
        $rawByFormat = isset($options['rawByFormat']) && is_array($options['rawByFormat'])
            ? $options['rawByFormat']
            : array();
        $format = self::detectResponseFormat($allowedFormats, $defaultFormat, $routeSuffix);
        // If the data is already an enveloped v1 response, pass it through directly
        if ($envelope && is_array($data) && isset($data['status']) && isset($data['data']) && !isset($data['__failed']) && !isset($data['__noencode'])) {
            $payload = $data;
        }
        else {
            $payload = $envelope ? array('status' => $statusCode, 'data' => $data) : $data;
        }
        // translatable API messages: add a `code` next to response messages (issues#3157)
        $payload = HAXCMSApiMessageCodes::annotate($payload, $statusCode);
        $resourcePath = $routeSuffix == '' ? $apiBasePath : $apiBasePath . '/' . $routeSuffix;
        self::setRepresentationHeaders($resourcePath, $allowedFormats, $format);
        http_response_code($statusCode);
        header('Content-Type: ' . self::getFormatMimeType($format));
        if (array_key_exists($format, $rawByFormat)) {
            $rawValue = $rawByFormat[$format];
            if (is_string($rawValue)) {
                print $rawValue;
            }
            else {
                print self::serializePayload($rawValue, $format);
            }
            self::logServerError($statusCode, $resourcePath, $payload);
            return;
        }
        print self::serializePayload($payload, $format);
        self::logServerError($statusCode, $resourcePath, $payload);
    }

    /**
     * A 5xx answer goes to the plugin log (spec/13 section 7a): the route,
     * the status and the error's message (the Throwable a handler raised,
     * else the message the envelope sent). Only reads what was answered.
     */
    private static function logServerError($statusCode, $resourcePath, $payload)
    {
        $error = self::$routeError;
        self::$routeError = null;
        if ($statusCode < 500) {
            return;
        }
        $said = is_array($payload) && isset($payload['data']) && is_array($payload['data']) && isset($payload['data']['message']) && is_string($payload['data']['message'])
            ? $payload['data']['message']
            : '';
        HAXCMSCoreLog::routeAnswered($statusCode, $resourcePath, $error !== null ? $error : $said);
    }
    public static function setRepresentationHeaders($resourcePath, $allowedFormats, $selectedFormat)
    {
        $normalizedAllowed = self::normalizeAllowedFormats($allowedFormats);
        header('Vary: Accept');
        header('Content-Location: ' . self::getRepresentationPath($resourcePath, $selectedFormat));
        $alternates = array();
        foreach ($normalizedAllowed as $format) {
            $alternates[] =
                '<' . self::getRepresentationPath($resourcePath, $format) . '>; rel="alternate"; type="' .
                str_replace('; charset=utf-8', '', self::getFormatMimeType($format)) . '"';
        }
        if (count($alternates) > 0) {
            header('Link: ' . implode(', ', $alternates));
        }
    }
    public static function getRepresentationPath($resourcePath, $format)
    {
        $cleanPath = preg_replace('/\.(json|md|markdown|yaml|yml|xml|html)$/i', '', (string) $resourcePath);
        $ext = $format == 'yaml' ? 'yaml' : $format;
        return $cleanPath . '.' . $ext;
    }
    public static function serializePayload($payload, $format = 'json')
    {
        // the canonical formats both backends write (lib/CanonicalFormat.php)
        if ($format == 'json') {
            return CanonicalFormat::json($payload);
        }
        if ($format == 'yaml') {
            return self::toYaml($payload);
        }
        if ($format == 'xml') {
            return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n" . self::toXmlNode('response', $payload);
        }
        if ($format == 'md') {
            if (is_string($payload)) {
                return $payload;
            }
            return CanonicalFormat::prettyJson($payload);
        }
        if ($format == 'html') {
            if (is_string($payload)) {
                return $payload;
            }
            return '<pre>' . self::escapeHtmlValue(CanonicalFormat::prettyJson($payload)) . '</pre>';
        }
        return (string) $payload;
    }
    public static function escapeHtmlValue($value = '')
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
    public static function escapeXmlValue($value = '')
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }
    public static function getSafeXmlTag($tag = '')
    {
        $normalized = preg_replace('/[^a-zA-Z0-9_-]/', '-', (string) $tag);
        if ($normalized == '' || preg_match('/^[0-9]/', $normalized)) {
            $normalized = 'item-' . $normalized;
        }
        return $normalized;
    }
    public static function toXmlNode($name, $value)
    {
        $tag = self::getSafeXmlTag($name);
        if (is_null($value)) {
            return '<' . $tag . '></' . $tag . '>';
        }
        if (is_array($value)) {
            $isAssociative = array_keys($value) !== range(0, count($value) - 1);
            $children = '';
            foreach ($value as $key => $item) {
                $childName = $isAssociative ? $key : 'item';
                $children .= self::toXmlNode($childName, $item);
            }
            return '<' . $tag . '>' . $children . '</' . $tag . '>';
        }
        if (is_object($value)) {
            $children = '';
            foreach ($value as $key => $item) {
                $children .= self::toXmlNode($key, $item);
            }
            return '<' . $tag . '>' . $children . '</' . $tag . '>';
        }
        // true / false and JavaScript number text, as haxcms-nodejs writes them
        return '<' . $tag . '>' . self::escapeXmlValue(CanonicalFormat::scalarString($value)) . '</' . $tag . '>';
    }
    public static function toYaml($value)
    {
        // the canonical YAML both backends write (lib/CanonicalFormat.php)
        return CanonicalFormat::yaml($value);
    }
    public static function parseYaml($yamlText = '')
    {
        if (class_exists('\\Symfony\\Component\\Yaml\\Yaml')) {
            return \Symfony\Component\Yaml\Yaml::parse($yamlText);
        }
        return null;
    }
    /**
     * Security (SEC-DOS): maximum size, in bytes,
     * of untrusted YAML accepted for parsing (256 KiB). Parity with the
     * haxcms-nodejs convertYamlToJson limit.
     */
    const YAML_MAX_INPUT_BYTES = 262144;
    /**
     * Security (SEC-DOS): error message returned (HTTP 400) when untrusted
     * YAML uses anchors or aliases. Byte-identical in both backends.
     */
    const YAML_ANCHOR_ALIAS_ERROR = 'YAML anchors and aliases are not supported';
    /**
     * Security (SEC-DOS): true when untrusted
     * YAML text uses an anchor (`&name`) or alias (`*name`) node property.
     *
     * Symfony Yaml has no flag to disable aliases and no parse-time hook, and
     * an alias-heavy "billion laughs" document parses cheaply (copy-on-write
     * arrays) but explodes when json_encode()d. So untrusted YAML is scanned
     * BEFORE parsing with a small conservative tokenizer: it skips comments,
     * single/double-quoted scalars (incl. multi-line) and block scalars
     * (| / >), and flags `&` or `*` followed by a name character wherever a
     * YAML node may start (line start, after `- `, `? `, `: `, a tag, `[`, `{`
     * or a flow `,`). A plain scalar cannot begin with `&` or `*` in valid
     * YAML, so the only false positives are malformed documents or a
     * multi-line plain scalar whose continuation line starts with `*word` —
     * both acceptable for a fail-closed check. Text like `a * b`, `R&D`,
     * `"*quoted*"` or `- * item` is not flagged.
     *
     * @param string $text
     * @return bool
     */
    public static function yamlUsesAnchorsOrAliases($text)
    {
        $text = (string) $text;
        if (strpos($text, '&') === false && strpos($text, '*') === false) {
            return false;
        }
        $lines = preg_split('/\r\n|\r|\n/', $text);
        $inSingle = false;
        $inDouble = false;
        $flowDepth = 0;
        $blockIndent = null;
        $isSpace = function ($ch) {
            return $ch === '' || $ch === ' ' || $ch === "\t";
        };
        foreach ($lines as $line) {
            $len = strlen($line);
            $indent = strspn($line, ' ');
            if ($blockIndent !== null) {
                if (trim($line) === '' || $indent > $blockIndent) {
                    continue; // block scalar content
                }
                $blockIndent = null;
            }
            $i = 0;
            $tokenStart = !$inSingle && !$inDouble;
            // document start marker "--- " may carry node properties
            if (!$inSingle && !$inDouble && substr($line, 0, 3) === '---' && $isSpace(substr($line, 3, 1))) {
                $i = 3;
            }
            while ($i < $len) {
                $c = $line[$i];
                $next = ($i + 1 < $len) ? $line[$i + 1] : '';
                if ($inSingle) {
                    if ($c === "'") {
                        if ($next === "'") {
                            $i += 2;
                            continue;
                        }
                        $inSingle = false;
                        $tokenStart = false;
                    }
                    $i++;
                    continue;
                }
                if ($inDouble) {
                    if ($c === '\\') {
                        $i += 2;
                        continue;
                    }
                    if ($c === '"') {
                        $inDouble = false;
                        $tokenStart = false;
                    }
                    $i++;
                    continue;
                }
                if ($c === ' ' || $c === "\t") {
                    $i++;
                    continue;
                }
                if ($c === '#' && ($i === 0 || $isSpace($line[$i - 1]))) {
                    break; // comment to end of line
                }
                if ($tokenStart) {
                    if ($c === '&' || $c === '*') {
                        if (!$isSpace($next) && strpos(',[]{}', $next) === false) {
                            return true;
                        }
                        $tokenStart = false;
                        $i++;
                        continue;
                    }
                    if (($c === '-' || $c === '?' || $c === ':') && $isSpace($next)) {
                        $i++; // block indicator; a node may follow
                        continue;
                    }
                    if ($c === '!') {
                        // tag: skip it, a node property may follow
                        while ($i < $len && !$isSpace($line[$i])) {
                            $i++;
                        }
                        continue;
                    }
                    if ($c === "'") {
                        $inSingle = true;
                        $i++;
                        continue;
                    }
                    if ($c === '"') {
                        $inDouble = true;
                        $i++;
                        continue;
                    }
                    if (($c === '|' || $c === '>') && $flowDepth === 0) {
                        $rest = substr($line, $i + 1);
                        if (preg_match('/^[0-9+\-]*\s*(#.*)?$/', $rest)) {
                            $blockIndent = $indent;
                            break;
                        }
                    }
                    if ($c === '[' || $c === '{') {
                        $flowDepth++;
                        $i++;
                        continue;
                    }
                    if ($c === ']' || $c === '}') {
                        $flowDepth = max(0, $flowDepth - 1);
                        $tokenStart = false;
                        $i++;
                        continue;
                    }
                    if ($c === ',' && $flowDepth > 0) {
                        $i++;
                        continue;
                    }
                    // start of a plain scalar
                    $tokenStart = false;
                    $i++;
                    continue;
                }
                // inside a plain scalar (or just after a quoted one)
                if ($c === ':' && ($isSpace($next) || ($flowDepth > 0 && strpos(',[]{}', $next) !== false))) {
                    $tokenStart = true;
                }
                else if ($flowDepth > 0 && $c === ',') {
                    $tokenStart = true;
                }
                else if ($flowDepth > 0 && ($c === ']' || $c === '}')) {
                    $flowDepth = max(0, $flowDepth - 1);
                }
                $i++;
            }
        }
        return false;
    }
    /**
     * Normalize an OpenAPI security config array into a policy string.
     * Mirrors Node normalizeSiteApiSecurityPolicy (app.js:1622):
     * - empty array, or a requirement with no keys anywhere in the list => 'public'
     * - requirement with siteTokenHeader + bearerAuth => 'authenticated-site'
     * - requirement with siteTokenHeader alone => 'site-token-only'
     * - requirement with userTokenHeader => 'authenticated-user' (precedence over bearer)
     * - requirement with bearerAuth => 'authenticated'
     * - default => 'public'
     */
    public static function normalizeSecurityPolicy($securityConfig)
    {
        if (!is_array($securityConfig) || count($securityConfig) === 0) {
            return 'public';
        }
        // An empty requirement ({}) anywhere in the list makes auth optional,
        // as in OpenAPI: the route is public at the gate, whatever order the
        // requirements are listed in, and the handler decides what a
        // signed-in caller gets (e.g. listEntityDescriptors with bearer +
        // site token). Mirrors haxcms-nodejs normalizeSiteApiSecurityPolicy.
        foreach ($securityConfig as $requirement) {
            if (is_array($requirement) && count($requirement) === 0) {
                return 'public';
            }
        }
        $requiresBearer = false;
        $requiresUserToken = false;
        foreach ($securityConfig as $requirement) {
            if (!is_array($requirement)) {
                continue;
            }
            if (count($requirement) === 0) {
                return 'public';
            }
            if (array_key_exists('siteTokenHeader', $requirement)) {
                // siteTokenHeader paired with bearerAuth (in the same
                // requirement) is 'authenticated-site' (bearer JWT + site
                // token, e.g. provider-search, site API mutations).
                // siteTokenHeader alone is 'site-token-only' — the site token
                // is validated against the server-side active user by the
                // handler (e.g. generateAppStore), no bearer JWT required.
                // Mirrors Node normalizeSiteApiSecurityPolicy (app.js).
                if (array_key_exists('bearerAuth', $requirement)) {
                    return 'authenticated-site';
                }
                return 'site-token-only';
            }
            if (array_key_exists('userTokenHeader', $requirement)) {
                $requiresUserToken = true;
            }
            if (array_key_exists('bearerAuth', $requirement)) {
                $requiresBearer = true;
            }
        }
        if ($requiresUserToken) {
            return 'authenticated-user';
        }
        if ($requiresBearer) {
            return 'authenticated';
        }
        return 'public';
    }
    /**
     * Convert an OpenAPI path (/x/api/v1/.../{param}) to the PHP site route-key
     * form (v1/.../:param) used by SiteRoutesMap. Mirrors Node
     * convertOpenApiPathToSiteRoute (app.js:1612) but preserves the v1/ prefix
     * to match PHP route map keys.
     */
    public static function convertOpenApiPathToSiteRoute($openApiPath)
    {
        $route = (string) $openApiPath;
        if (strpos($route, '/x/api') !== 0) {
            return '';
        }
        $route = preg_replace('#^/x/api/?#', '', $route);
        $route = preg_replace('#^/#', '', $route);
        $route = preg_replace('/\{([A-Za-z0-9_]+)\}/', ':$1', $route);
        return is_string($route) ? $route : '';
    }
    /**
     * Convert an OpenAPI path (/system/api/v1/.../{param}) to the PHP system
     * route-key form (v1/.../:param) used by SystemRoutesMap. Mirrors Node
     * convertOpenApiPathToSystemRoute (app.js:1724) but preserves the v1/
     * prefix to match PHP route map keys.
     */
    public static function convertOpenApiPathToSystemRoute($openApiPath)
    {
        $route = (string) $openApiPath;
        if (strpos($route, '/system/api/v1') !== 0) {
            return '';
        }
        $route = preg_replace('#^/system/api/?#', '', $route);
        $route = preg_replace('#^/#', '', $route);
        $route = preg_replace('/\{([A-Za-z0-9_]+)\}/', ':$1', $route);
        return is_string($route) ? $route : '';
    }
    private static $siteApiAuthPolicies = null;
    /**
     * Read site-spec.yaml once per request and build a map of
     * 'method:routeKey => policy' mirroring Node
     * readSiteApiAuthPoliciesFromOpenApiSpec (app.js:1658). Cached in a
     * static property so repeated lookups in the same request skip re-parsing.
     */
    public static function readSiteApiAuthPoliciesFromOpenApiSpec()
    {
        if (self::$siteApiAuthPolicies !== null) {
            return self::$siteApiAuthPolicies;
        }
        $policies = array();
        $specPath = dirname(__FILE__) . '/openapi/site-spec.yaml';
        // parsed once and shared across requests (missing/empty file -> null)
        $parsedSpec = OpenApiSpecCache::load($specPath);
        if (!is_array($parsedSpec) || !isset($parsedSpec['paths']) || !is_array($parsedSpec['paths'])) {
            self::$siteApiAuthPolicies = $policies;
            return $policies;
        }
        $methods = array('get', 'post', 'put', 'patch', 'delete', 'options', 'head');
        foreach ($parsedSpec['paths'] as $openApiPath => $pathConfig) {
            if (strpos((string) $openApiPath, '/x/api') !== 0) {
                continue;
            }
            $routeKey = self::convertOpenApiPathToSiteRoute($openApiPath);
            // Security (SEC-ROUTE): '' is the discovery root (/x/api itself).
            // The spec declares it like any other path, so its policy is read
            // from the spec too, as in haxcms-nodejs; skipping it left this
            // one route on a rule the spec does not state.
            if ($routeKey === '' && rtrim((string) $openApiPath, '/') !== '/x/api') {
                continue;
            }
            if (!is_array($pathConfig)) {
                continue;
            }
            $pathLevelPolicy = self::normalizeSecurityPolicy(
                isset($pathConfig['security']) ? $pathConfig['security'] : null
            );
            foreach ($methods as $method) {
                if (!array_key_exists($method, $pathConfig)) {
                    continue;
                }
                $operation = $pathConfig[$method];
                if (!is_array($operation)) {
                    continue;
                }
                $policy = $pathLevelPolicy;
                if (array_key_exists('security', $operation)) {
                    $policy = self::normalizeSecurityPolicy($operation['security']);
                }
                $policies[$method . ':' . $routeKey] = $policy;
            }
        }
        self::$siteApiAuthPolicies = $policies;
        return $policies;
    }
    private static $systemApiAuthPolicies = null;
    /**
     * Read system-spec.yaml once per request and build a map of
     * 'method:routeKey => policy' mirroring Node
     * readSystemApiAuthPoliciesFromOpenApiSpec (app.js:1734).
     */
    public static function readSystemApiAuthPoliciesFromOpenApiSpec()
    {
        if (self::$systemApiAuthPolicies !== null) {
            return self::$systemApiAuthPolicies;
        }
        $policies = array();
        $specPath = dirname(__FILE__) . '/../systemRoutes/openapi/system-spec.yaml';
        // parsed once and shared across requests (missing/empty file -> null)
        $parsedSpec = OpenApiSpecCache::load($specPath);
        if (!is_array($parsedSpec) || !isset($parsedSpec['paths']) || !is_array($parsedSpec['paths'])) {
            self::$systemApiAuthPolicies = $policies;
            return $policies;
        }
        $methods = array('get', 'post', 'put', 'patch', 'delete', 'options', 'head');
        foreach ($parsedSpec['paths'] as $openApiPath => $pathConfig) {
            if (strpos((string) $openApiPath, '/system/api/v1') !== 0) {
                continue;
            }
            $routeKey = self::convertOpenApiPathToSystemRoute($openApiPath);
            if ($routeKey === '') {
                continue;
            }
            if (!is_array($pathConfig)) {
                continue;
            }
            $pathLevelPolicy = self::normalizeSecurityPolicy(
                isset($pathConfig['security']) ? $pathConfig['security'] : null
            );
            foreach ($methods as $method) {
                if (!array_key_exists($method, $pathConfig)) {
                    continue;
                }
                $operation = $pathConfig[$method];
                if (!is_array($operation)) {
                    continue;
                }
                $policy = $pathLevelPolicy;
                if (array_key_exists('security', $operation)) {
                    $policy = self::normalizeSecurityPolicy($operation['security']);
                }
                $policies[$method . ':' . $routeKey] = $policy;
            }
        }
        self::$systemApiAuthPolicies = $policies;
        return $policies;
    }
    /**
     * Look up the spec-driven auth policy for a site API route+method.
     * Fail-closed to 'authenticated' for any route not declared in the spec.
     * Mirrors Node getSiteApiRouteAuthPolicy (app.js:1709).
     */
    public static function getSiteApiRouteAuthPolicy($route, $method)
    {
        $policies = self::readSiteApiAuthPoliciesFromOpenApiSpec();
        $lookupKey = strtolower((string) $method) . ':' . (string) $route;
        if (array_key_exists($lookupKey, $policies)) {
            return $policies[$lookupKey];
        }
        return 'authenticated';
    }
    /**
     * Look up the spec-driven auth policy for a system API route+method.
     * Fail-closed to 'authenticated' for any route not declared in the spec.
     * Mirrors Node getSystemApiRouteAuthPolicy (app.js:1785).
     */
    public static function getSystemApiRouteAuthPolicy($route, $method)
    {
        $policies = self::readSystemApiAuthPoliciesFromOpenApiSpec();
        $lookupKey = strtolower((string) $method) . ':' . (string) $route;
        if (array_key_exists($lookupKey, $policies)) {
            return $policies[$lookupKey];
        }
        return 'authenticated';
    }
    /**
     * Startup mutation-security guard mirroring Node
     * assertSiteApiMutationRoutesAreSecured (app.js:1829). Checks that every
     * non-GET/HEAD/OPTIONS route in the site route map resolves to a non-public
     * auth policy via the spec-driven reader. Logs offending routes via
     * error_log so a misconfigured spec is surfaced without blocking boot.
     */
    public static function assertSiteApiMutationRoutesAreSecured($routesMap = null)
    {
        $registry = is_array($routesMap) ? $routesMap : array();
        $offendingRoutes = array();
        foreach ($registry as $method => $routeMap) {
            $lowerMethod = strtolower((string) $method);
            if ($lowerMethod === 'get' || $lowerMethod === 'head' || $lowerMethod === 'options') {
                continue;
            }
            if (!is_array($routeMap)) {
                continue;
            }
            foreach (array_keys($routeMap) as $route) {
                if (self::getSiteApiRouteAuthPolicy($route, $method) === 'public') {
                    $offendingRoutes[] = strtoupper((string) $method) . ' ' . (string) $route;
                }
            }
        }
        if (count($offendingRoutes) > 0) {
            error_log(
                'SECURITY: site API mutation routes resolve to a public auth policy and must declare security in site-spec.yaml: ' . implode(', ', $offendingRoutes)
            );
        }
        return $offendingRoutes;
    }
    /**
     * Build the previous/next/parent/children navigation link map for an
     * ordered list of outline items. Extracted from items.php's
     * buildItemNavigationMap closure (Phase 3, Area C) so it has a directly
     * testable public seam; no behavior change.
     */
    public static function buildItemNavigationMap($orderedItems, $apiBasePath = '/x/api')
    {
        $itemById = array();
        foreach ($orderedItems as $item) {
            if (isset($item->id)) {
                $itemById[(string) $item->id] = $item;
            }
        }
        $navigationMap = array();
        for ($i = 0; $i < count($orderedItems); $i++) {
            $item = $orderedItems[$i];
            if (!isset($item->id)) {
                continue;
            }
            $previousItem = $i > 0 ? $orderedItems[$i - 1] : null;
            $nextItem = ($i + 1) < count($orderedItems) ? $orderedItems[$i + 1] : null;
            $previousLookupValue = self::getItemLookupValue($previousItem);
            $nextLookupValue = self::getItemLookupValue($nextItem);
            $parentLookupValue = '';
            if (isset($item->parent) && $item->parent != '') {
                $parentId = (string) $item->parent;
                if (array_key_exists($parentId, $itemById)) {
                    $parentLookupValue = self::getItemLookupValue($itemById[$parentId]);
                }
                else {
                    $parentLookupValue = $parentId;
                }
            }
            $navigationMap[(string) $item->id] = array(
                'previous' => $previousLookupValue != '' ? $apiBasePath . '/v1/items/' . rawurlencode($previousLookupValue) : null,
                'next' => $nextLookupValue != '' ? $apiBasePath . '/v1/items/' . rawurlencode($nextLookupValue) : null,
                'parent' => $parentLookupValue != '' ? $apiBasePath . '/v1/items/' . rawurlencode($parentLookupValue) : null,
                'children' => $apiBasePath . '/v1/items?filter.parent=' . rawurlencode((string) $item->id),
            );
        }
        return $navigationMap;
    }
    /**
     * Parse an HTML content fragment into a rich per-element haxElementSchema
     * array (tag + attributes-as-properties + innerHTML-as-content) for each
     * top-level element. Extracted from items.php's
     * buildHaxElementSchemaFromHtml closure (Phase 3, Area C); no behavior
     * change.
     */
    public static function buildHaxElementSchemaFromHtml($html = '')
    {
        $source = trim((string) $html);
        if ($source === '') {
            return array();
        }
        if (!class_exists('DOMDocument')) {
            return array();
        }
        $dom = new DOMDocument();
        $previousLibxmlState = libxml_use_internal_errors(true);
        // Wrap in a root div so we can walk top-level children reliably;
        // prepend the XML encoding declaration so UTF-8 is preserved.
        $wrapped = '<?xml encoding="UTF-8"><div data-hax-element-schema-root>' . $source . '</div>';
        $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($previousLibxmlState);
        $root = null;
        if ($dom->documentElement && strtolower($dom->documentElement->tagName) === 'div') {
            $root = $dom->documentElement;
        }
        if (!$root) {
            return array();
        }
        $schema = array();
        foreach ($root->childNodes as $node) {
            if (!($node instanceof DOMElement)) {
                continue;
            }
            $tagName = strtolower($node->tagName);
            if ($tagName === '') {
                continue;
            }
            $properties = array();
            if ($node->attributes && $node->attributes->length > 0) {
                foreach ($node->attributes as $attr) {
                    $properties[$attr->name] = ($attr->value === null) ? true : $attr->value;
                }
            }
            // innerHTML: concatenate saveHTML of each child node (mirrors
            // Node's node.innerHTML)
            $innerHTML = '';
            foreach ($node->childNodes as $child) {
                $innerHTML .= $dom->saveHTML($child);
            }
            $schema[] = array(
                'tag' => $tagName,
                'properties' => $properties,
                'content' => $innerHTML,
            );
        }
        return $schema;
    }
    /**
     * Build the JSON-LD WebPage descriptor for an item summary record.
     * Extracted from items.php's buildItemJsonLd closure (Phase 3, Area C);
     * no behavior change.
     */
    public static function buildItemJsonLd($record, $siteBasePath, $siteLanguage)
    {
        $itemSlug = isset($record['slug']) ? (string) $record['slug'] : '';
        $itemId = isset($record['id']) ? (string) $record['id'] : '';
        $canonicalPath = self::buildCanonicalPagePath($siteBasePath, $itemSlug != '' ? $itemSlug : $itemId);
        $metadata = isset($record['metadata']) && is_array($record['metadata']) ? $record['metadata'] : array();
        return array(
            '@context' => 'https://schema.org',
            '@type' => 'WebPage',
            '@id' => (isset($record['links']['self']) ? $record['links']['self'] : $canonicalPath) . '#webpage',
            'url' => isset($record['links']['self']) ? $record['links']['self'] : $canonicalPath,
            'mainEntityOfPage' => $canonicalPath,
            'name' => isset($record['title']) ? $record['title'] : $itemSlug,
            'description' => isset($record['description']) ? $record['description'] : '',
            'inLanguage' => $siteLanguage,
            'identifier' => $itemId,
            'keywords' => isset($record['tags']) ? $record['tags'] : array(),
            'datePublished' => array_key_exists('created', $metadata) ? self::toIsoDateFromUnixTime($metadata['created']) : null,
            'dateModified' => array_key_exists('updated', $metadata) ? self::toIsoDateFromUnixTime($metadata['updated']) : null,
        );
    }
    /**
     * Normalize the search.php ?fields= CSV query into the allowed set of
     * search fields, falling back to the documented default set when the
     * input is empty or contains no recognized field names. Extracted from
     * search.php's normalizeSearchFields closure (Phase 3, Area C) so it has
     * a directly testable public seam; no behavior change.
     */
    public static function normalizeSearchFields($fields = array())
    {
        $allowed = array('id', 'title', 'slug', 'description', 'tags', 'content', 'location');
        if (!is_array($fields) || count($fields) == 0) {
            return array('title', 'slug', 'description', 'tags', 'content');
        }
        $normalized = array();
        foreach ($fields as $field) {
            $value = strtolower(trim((string) $field));
            if ($value != '' && in_array($value, $allowed, true) && !in_array($value, $normalized, true)) {
                $normalized[] = $value;
            }
        }
        if (count($normalized) == 0) {
            return array('title', 'slug', 'description', 'tags', 'content');
        }
        return $normalized;
    }
    /**
     * Resolve the searchable string value for a single search field against
     * an outline item (and, for the 'content' field, the pre-fetched page
     * body). Extracted from search.php's getSearchFieldValue closure (Phase
     * 3, Area C); no behavior change.
     */
    public static function getSearchFieldValue($field, $item, $content = '')
    {
        if ($field == 'id') {
            return isset($item->id) ? (string) $item->id : '';
        }
        if ($field == 'title') {
            return isset($item->title) ? (string) $item->title : '';
        }
        if ($field == 'slug') {
            return isset($item->slug) ? (string) $item->slug : '';
        }
        if ($field == 'description') {
            return isset($item->description) ? (string) $item->description : '';
        }
        if ($field == 'location') {
            return isset($item->location) ? (string) $item->location : '';
        }
        if ($field == 'tags') {
            $tags = self::normalizeTagList(
                (isset($item->metadata) && is_object($item->metadata) && isset($item->metadata->tags))
                    ? $item->metadata->tags
                    : array()
            );
            return implode(' ', $tags);
        }
        if ($field == 'content') {
            return is_string($content) ? $content : '';
        }
        return '';
    }
    /**
     * Case-insensitive substring match of $queryLower within $value,
     * returning the match index/length plus a trimmed +/-60 character
     * snippet, or null when there is no match. Extracted from search.php's
     * findMatch closure (Phase 3, Area C); no behavior change.
     */
    public static function findMatch($value, $queryLower)
    {
        $source = (string) $value;
        if ($source == '') {
            return null;
        }
        $sourceLower = strtolower($source);
        $index = strpos($sourceLower, $queryLower);
        if ($index === false) {
            return null;
        }
        $snippetStart = max($index - 60, 0);
        $snippetEnd = min($index + strlen($queryLower) + 60, strlen($source));
        $snippet = preg_replace('/\s+/', ' ', substr($source, $snippetStart, $snippetEnd - $snippetStart));
        return array(
            'index' => intval($index),
            'length' => strlen($queryLower),
            'snippet' => trim((string) $snippet),
        );
    }
    public static function getItemLookupValue($item)
    {
        if (isset($item) && isset($item->slug) && $item->slug != '') {
            return (string) $item->slug;
        }
        if (isset($item) && isset($item->id) && $item->id != '') {
            return (string) $item->id;
        }
        return '';
    }
    public static function itemToSummary($item, $apiBasePath = '/x/api')
    {
        $metadata = isset($item->metadata) && is_object($item->metadata)
            ? (array) $item->metadata
            : array();
        $lookupValue = self::getItemLookupValue($item);
        $parentLookupValue = isset($item->parent) && $item->parent != ''
            ? (string) $item->parent
            : '';
        return array(
            'id' => isset($item->id) ? $item->id : null,
            'title' => isset($item->title) ? $item->title : '',
            'slug' => isset($item->slug) ? $item->slug : '',
            'parent' => isset($item->parent) ? $item->parent : null,
            'indent' => isset($item->indent) ? intval($item->indent) : 0,
            'order' => isset($item->order) ? intval($item->order) : 0,
            'location' => isset($item->location) ? $item->location : '',
            'description' => isset($item->description) ? $item->description : '',
            'metadata' => $metadata,
            'tags' => array_key_exists('tags', $metadata) ? self::normalizeTagList($metadata['tags']) : array(),
            'published' => !array_key_exists('published', $metadata) || $metadata['published'] !== false,
            'links' => array(
                'self' => $apiBasePath . '/v1/items/' . rawurlencode($lookupValue),
                'content' => $apiBasePath . '/v1/content/' . rawurlencode($lookupValue),
                'parent' => $parentLookupValue != ''
                    ? $apiBasePath . '/v1/items/' . rawurlencode($parentLookupValue)
                    : null,
                'children' => isset($item->id)
                    ? $apiBasePath . '/v1/items?filter.parent=' . rawurlencode((string) $item->id)
                    : null,
            ),
            'related' => array(
                array(
                    'rel' => 'entity',
                    'type' => 'item',
                    'href' => $apiBasePath . '/v1/entities#item',
                ),
                array(
                    'rel' => 'schema',
                    'type' => 'jsonOutlineSchema',
                    'href' => $apiBasePath . '/v1/schemas?filter.kind=jsonOutlineSchema',
                ),
                array(
                    'rel' => 'schema',
                    'type' => 'jsonOutlineSchemaItem',
                    'href' => $apiBasePath . '/v1/schemas?filter.kind=jsonOutlineSchemaItem',
                ),
            ),
        );
    }
    public static function contentToRecord($item, $body = '')
    {
        return array(
            'id' => isset($item->id) ? $item->id : null,
            'slug' => isset($item->slug) ? $item->slug : '',
            'title' => isset($item->title) ? $item->title : '',
            'format' => 'html',
            'mode' => 'bundle',
            'body' => is_string($body) ? $body : '',
        );
    }
    public static function isMetadataBooleanTrue($value = null)
    {
        if ($value === true || $value === 1) {
            return true;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (
                $normalized === '1' ||
                $normalized === 'true' ||
                $normalized === 'yes' ||
                $normalized === 'on'
            ) {
                return true;
            }
        }
        return false;
    }
    public static function isMetadataBooleanFalse($value = null)
    {
        if ($value === false || $value === 0) {
            return true;
        }
        if (is_string($value)) {
            $normalized = strtolower(trim($value));
            if (
                $normalized === '0' ||
                $normalized === 'false' ||
                $normalized === 'no' ||
                $normalized === 'off'
            ) {
                return true;
            }
        }
        return false;
    }
    public static function getItemMetadata($item = null)
    {
        if (
            isset($item) &&
            isset($item->metadata) &&
            is_object($item->metadata)
        ) {
            return (array) $item->metadata;
        }
        return array();
    }
    public static function isItemPublished($item = null)
    {
        $metadata = self::getItemMetadata($item);
        if (!array_key_exists('published', $metadata)) {
            return true;
        }
        return !self::isMetadataBooleanFalse($metadata['published']);
    }
    public static function isItemHiddenFromMenu($item = null)
    {
        $metadata = self::getItemMetadata($item);
        if (!array_key_exists('hideInMenu', $metadata)) {
            return false;
        }
        return self::isMetadataBooleanTrue($metadata['hideInMenu']);
    }
    public static function isItemVisibleToAnonymous($item = null)
    {
        return self::isItemPublished($item) && !self::isItemHiddenFromMenu($item);
    }
    /**
     * Security (Route policy): the pages an item's previous/next links may
     * name. A visitor's links skip unpublished and hidden pages, so a
     * neighbour's link never gives away the slug of a page the same request
     * would answer 404 for. Mirrors Node getNavigationItems.
     */
    public static function getNavigationItems($site, $context)
    {
        $orderedItems = self::getOrderedItems($site);
        if (!self::isAnonymousSiteApiRequest($context)) {
            return $orderedItems;
        }
        return array_values(array_filter($orderedItems, function ($item) {
            return self::isItemVisibleToAnonymous($item);
        }));
    }
    public static function isAnonymousSiteApiRequest($context)
    {
        if (
            isset($context) &&
            isset($context->auth) &&
            is_array($context->auth) &&
            array_key_exists('authenticated', $context->auth)
        ) {
            return $context->auth['authenticated'] !== true;
        }
        // Defensive fallback: when the auth context is not populated, treat
        // the absence of a bearer token as an anonymous request.
        return self::getBearerTokenFromRequest() === null;
    }
    /**
     * Whether an operation's security list can be satisfied without logging
     * in: an empty list, or a list holding an empty requirement (login
     * optional, e.g. searchContent per haxtheweb/issues#3211).
     * Mirrors Node isSecurityUsableAnonymously.
     */
    public static function isSecurityUsableAnonymously($security = array())
    {
        if (!is_array($security) || count($security) === 0) {
            return true;
        }
        foreach ($security as $requirement) {
            if ((is_array($requirement) && count($requirement) === 0) || (is_object($requirement) && count(get_object_vars($requirement)) === 0)) {
                return true;
            }
        }
        return false;
    }
    /**
     * The YAML parser reads an empty security requirement ({}) as an empty
     * PHP array, which json_encode prints as []. Restore {} so the served
     * spec matches Node's byte for byte (haxtheweb/issues#3211).
     */
    public static function restoreEmptySecurityRequirements($openapi = array())
    {
        if (!is_array($openapi) || !isset($openapi['paths']) || !is_array($openapi['paths'])) {
            return $openapi;
        }
        $methods = array('get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace');
        foreach ($openapi['paths'] as $pathKey => $pathItem) {
            if (!is_array($pathItem)) {
                continue;
            }
            foreach ($pathItem as $key => $operation) {
                if (!in_array(strtolower((string) $key), $methods, true) || !is_array($operation) || !isset($operation['security']) || !is_array($operation['security'])) {
                    continue;
                }
                foreach ($operation['security'] as $index => $requirement) {
                    if (is_array($requirement) && count($requirement) === 0) {
                        $openapi['paths'][$pathKey][$key]['security'][$index] = new \stdClass();
                    }
                }
            }
        }
        return $openapi;
    }
    /**
     * Reduce an OpenAPI document to the operations an anonymous caller can
     * use: an operation is public when its effective security (its own, else
     * the document's) is an empty list or lists an empty requirement. Paths
     * left with no operations are dropped. Mirrors Node
     * filterOpenApiToPublicOperations.
     */
    public static function filterOpenApiToPublicOperations($openapi = array())
    {
        if (!is_array($openapi) || !isset($openapi['paths']) || !is_array($openapi['paths'])) {
            return $openapi;
        }
        $methods = array('get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace');
        $globalSecurity = (isset($openapi['security']) && is_array($openapi['security'])) ? $openapi['security'] : array();
        $publicPaths = array();
        foreach ($openapi['paths'] as $pathKey => $pathItem) {
            if (!is_array($pathItem)) {
                continue;
            }
            $kept = array();
            $hasOperation = false;
            foreach ($pathItem as $key => $value) {
                if (in_array(strtolower((string) $key), $methods, true)) {
                    $security = (is_array($value) && array_key_exists('security', $value) && is_array($value['security'])) ? $value['security'] : $globalSecurity;
                    if (self::isSecurityUsableAnonymously($security)) {
                        $kept[$key] = $value;
                        $hasOperation = true;
                    }
                }
                else {
                    // path-level parameters, summary, servers, etc.
                    $kept[$key] = $value;
                }
            }
            if ($hasOperation) {
                $publicPaths[$pathKey] = $kept;
            }
        }
        $openapi['paths'] = $publicPaths;
        if (!isset($openapi['info']) || !is_array($openapi['info'])) {
            $openapi['info'] = array();
        }
        $note = 'This is the public profile: only operations that work without logging in. Omit ?profile=public for every operation.';
        $openapi['info']['description'] = isset($openapi['info']['description']) && is_string($openapi['info']['description']) && $openapi['info']['description'] !== ''
            ? $openapi['info']['description'] . "\n\n" . $note
            : $note;
        $openapi['x-haxcms-profile'] = 'public';
        return $openapi;
    }
    public static function encodeSlugPath($slug = '')
    {
        $parts = explode('/', (string) $slug);
        $output = array();
        foreach ($parts as $part) {
            $cleanPart = trim((string) $part);
            if ($cleanPart != '') {
                $output[] = rawurlencode($cleanPart);
            }
        }
        return implode('/', $output);
    }
    public static function buildCanonicalPagePath($basePath = '/', $slug = '')
    {
        $normalizedBasePath = rtrim(self::normalizeBasePath($basePath), '/');
        $encodedSlugPath = self::encodeSlugPath($slug);
        if ($encodedSlugPath == '') {
            return $normalizedBasePath == '' ? '/' : $normalizedBasePath;
        }
        if ($normalizedBasePath == '' || $normalizedBasePath == '/') {
            return '/' . $encodedSlugPath;
        }
        return $normalizedBasePath . '/' . $encodedSlugPath;
    }
    public static function applyItemFilters($items = array(), $site = null, $context = null)
    {
        $output = $items;
        // D41: anonymous-visibility filtering. When a context is supplied and
        // the request is anonymous, remove unpublished / hidden-from-menu items
        // before any other query filters are applied. Mirrors the Node side's
        // filterItemsForAnonymousAccess + enforceAnonymousVisibility option so
        // list/search/content-list endpoints never leak invisible items to
        // unauthenticated callers. Detail endpoints guard separately via
        // isAnonymousSiteApiRequest + isItemVisibleToAnonymous (see items.php).
        if (isset($context) && self::isAnonymousSiteApiRequest($context)) {
            $output = array_values(array_filter($output, function ($item) {
                return self::isItemVisibleToAnonymous($item);
            }));
        }
        $filterParent = (string) self::getQueryValue('filter.parent', '');
        $filterAncestor = (string) self::getQueryValue('filter.ancestor', '');
        $filterDepth = self::getNumberQuery('filter.depth', null, 0);
        $filterTags = array_map('strtolower', self::getCsvQuery('filter.tags'));
        $filterPublished = self::getBooleanQuery('filter.published', null);
        $filterPageType = trim((string) self::getQueryValue('filter.pageType', ''));
        if ($filterAncestor != '' && isset($site) && isset($site->manifest) && method_exists($site->manifest, 'findBranch')) {
            try {
                $branch = $site->manifest->findBranch($filterAncestor);
                if (is_array($branch)) {
                    $branchIds = array();
                    foreach ($branch as $branchItem) {
                        if (isset($branchItem->id)) {
                            $branchIds[(string) $branchItem->id] = true;
                        }
                    }
                    $output = array_values(array_filter($output, function ($item) use ($branchIds) {
                        return isset($item->id) && array_key_exists((string) $item->id, $branchIds);
                    }));
                }
            }
            catch (Exception $e) {
            }
        }
        if ($filterParent != '') {
            $output = array_values(array_filter($output, function ($item) use ($filterParent) {
                $itemParent = isset($item->parent) ? (string) $item->parent : '';
                return $itemParent === (string) $filterParent;
            }));
        }
        if (
            !is_null($filterDepth) &&
            $filterAncestor != '' &&
            isset($site) &&
            isset($site->manifest)
        ) {
            $ancestorItem = self::findItemByIdOrSlug($site, $filterAncestor);
            if ($ancestorItem && isset($ancestorItem->indent)) {
                $baseIndent = intval($ancestorItem->indent);
                $output = array_values(array_filter($output, function ($item) use ($baseIndent, $filterDepth) {
                    $indent = isset($item->indent) ? intval($item->indent) : 0;
                    return $indent <= $baseIndent + intval($filterDepth);
                }));
            }
        }
        if (count($filterTags) > 0) {
            $output = array_values(array_filter($output, function ($item) use ($filterTags) {
                $itemTags = array();
                if (isset($item->metadata) && is_object($item->metadata) && isset($item->metadata->tags)) {
                    $itemTags = array_map('strtolower', SiteRouteUtils::normalizeTagList($item->metadata->tags));
                }
                foreach ($filterTags as $tag) {
                    if (in_array($tag, $itemTags, true)) {
                        return true;
                    }
                }
                return false;
            }));
        }
        if (!is_null($filterPublished)) {
            $output = array_values(array_filter($output, function ($item) use ($filterPublished) {
                $published = true;
                if (
                    isset($item->metadata) &&
                    is_object($item->metadata) &&
                    isset($item->metadata->published) &&
                    $item->metadata->published === false
                ) {
                    $published = false;
                }
                return $published === $filterPublished;
            }));
        }
        if ($filterPageType != '') {
            $output = array_values(array_filter($output, function ($item) use ($filterPageType) {
                if (!isset($item->metadata) || !is_object($item->metadata) || !isset($item->metadata->pageType)) {
                    return false;
                }
                return (string) $item->metadata->pageType === $filterPageType;
            }));
        }
        return $output;
    }
    public static function collectSiteFiles($site, $siteFilePath, $search = '')
    {
        $files = array();
        if (!is_dir($siteFilePath)) {
            return $files;
        }
        $searchValue = strtolower(trim((string) $search));
        $ignoredFiles = array('.', '..', '.gitkeep', '.DS_Store', '._.DS_Store', '.htaccess', '._htaccess');
        $directories = array($siteFilePath);
        while (count($directories) > 0) {
            $activeDirectory = array_pop($directories);
            $entries = @scandir($activeDirectory);
            if (!is_array($entries)) {
                $entries = array();
            }
            foreach ($entries as $entryName) {
                if (in_array($entryName, $ignoredFiles, true)) {
                    continue;
                }
                $absoluteEntryPath = $activeDirectory . '/' . $entryName;
                if (is_link($absoluteEntryPath)) {
                    continue;
                }
                if (is_dir($absoluteEntryPath)) {
                    $relativeDirectoryPath = ltrim(self::normalizePathForResponse(str_replace($siteFilePath, '', $absoluteEntryPath)), '/');
                    if (
                        $relativeDirectoryPath == 'haxcms-managed' ||
                        strpos($relativeDirectoryPath, 'haxcms-managed/') === 0
                    ) {
                        continue;
                    }
                    $directories[] = $absoluteEntryPath;
                    continue;
                }
                if (!is_file($absoluteEntryPath)) {
                    continue;
                }
                $relativePath = ltrim(self::normalizePathForResponse(str_replace($siteFilePath, '', $absoluteEntryPath)), '/');
                if (
                    $relativePath == '' ||
                    $relativePath == 'haxcms-managed' ||
                    strpos($relativePath, 'haxcms-managed/') === 0
                ) {
                    continue;
                }
                if (
                    $searchValue != '' &&
                    strpos(strtolower($relativePath), $searchValue) === false &&
                    strpos(strtolower($entryName), $searchValue) === false
                ) {
                    continue;
                }
                $files[] = array(
                    'relativePath' => $relativePath,
                    'absolutePath' => $absoluteEntryPath,
                    'stats' => @stat($absoluteEntryPath),
                );
            }
        }
        usort($files, function ($a, $b) {
            return strcmp($a['relativePath'], $b['relativePath']);
        });
        return $files;
    }
    public static function extractCustomElementTagsFromHtml($html = '')
    {
        $usage = array();
        $source = (string) $html;
        if ($source == '') {
            return $usage;
        }
        if (preg_match_all('/<([a-z][a-z0-9-]*-[a-z0-9-]*)\b/i', $source, $matches) === false) {
            return $usage;
        }
        if (!isset($matches[1]) || !is_array($matches[1])) {
            return $usage;
        }
        foreach ($matches[1] as $tag) {
            $cleanTag = strtolower((string) $tag);
            if ($cleanTag == '') {
                continue;
            }
            if (!array_key_exists($cleanTag, $usage)) {
                $usage[$cleanTag] = 0;
            }
            $usage[$cleanTag] += 1;
        }
        return $usage;
    }
    public static function collectCustomElementUsage($site, $items = array())
    {
        $usage = array();
        foreach ($items as $item) {
            $html = self::getItemContent($site, $item);
            $matches = self::extractCustomElementTagsFromHtml($html);
            foreach ($matches as $key => $count) {
                if (!array_key_exists($key, $usage)) {
                    $usage[$key] = 0;
                }
                $usage[$key] += intval($count);
            }
        }
        return $usage;
    }
}
