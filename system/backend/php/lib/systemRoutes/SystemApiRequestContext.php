<?php
include_once dirname(__FILE__) . '/../siteRoutes/SiteRouteUtils.php';
class SystemApiRequestContext
{
    public $method;
    public $requestPath;
    public $relativePath;
    public $apiBasePath;
    public $absoluteApiBasePath;
    public $routeSuffix;
    public $params;
    public $body;
    public $rawBody;
    public function __construct()
    {
        $this->method = SiteRouteUtils::getRouteMethod();
        $this->requestPath = SiteRouteUtils::getRequestPath();
        $this->relativePath = SiteRouteUtils::getRelativePathFromScript($this->requestPath);
        $this->apiBasePath = self::getApiBasePathFromRequestPath($this->requestPath);
        $this->absoluteApiBasePath = $this->getAbsoluteApiBasePath($this->apiBasePath);
        $this->routeSuffix = self::getRouteSuffixFromRelativePath($this->relativePath);
        $this->params = array();
        $this->body = array();
        $this->rawBody = array();
        $this->parseBody();
    }
    public static function create()
    {
        return new self();
    }
    public function isSystemApiRequest()
    {
        return self::isSystemApiPath($this->relativePath);
    }
    public function setRouteParams($params = array())
    {
        if (is_array($params)) {
            $this->params = $params;
        }
    }
    public function getParam($name, $fallbackValue = '')
    {
        if (!is_array($this->params) || !array_key_exists($name, $this->params)) {
            return $fallbackValue;
        }
        return $this->params[$name];
    }
    public function getHeader($name)
    {
        $normalizedName = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        if (isset($_SERVER[$normalizedName])) {
            return $_SERVER[$normalizedName];
        }
        $headers = function_exists('getallheaders') ? getallheaders() : array();
        if (is_array($headers)) {
            foreach ($headers as $key => $value) {
                if (strcasecmp($key, $name) === 0) {
                    return $value;
                }
            }
        }
        return null;
    }
    private function parseBody()
    {
        $input = file_get_contents('php://input');
        if (is_string($input) && $input !== '') {
            $decoded = json_decode($input, true);
            if (is_array($decoded)) {
                $this->body = $decoded;
            }
            $this->rawBody = $input;
        }
        // PHP reads a multipart upload itself and leaves php://input empty: the
        // fields sent beside the file (an import's method, parentId, itemId)
        // are in $_POST. haxcms-nodejs has them in req.body the same way
        $contentType = isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : '';
        if ($this->body === array() && stripos($contentType, 'multipart/form-data') === 0 && !empty($_POST)) {
            $this->body = $_POST;
        }
    }
    public static function isSystemApiPath($relativePath = '')
    {
        $path = is_string($relativePath) && $relativePath != ''
            ? $relativePath
            : SiteRouteUtils::getRelativePathFromScript();
        return (bool) preg_match('/^\/(?:system\/)?api(?:\/|$)/', $path);
    }
    public static function getApiBasePathFromRequestPath($requestPath = '')
    {
        $path = is_string($requestPath) && $requestPath != ''
            ? $requestPath
            : SiteRouteUtils::getRequestPath();
        $matched = array();
        if (preg_match('/^(.*\/system\/api\/v1)(?:\/.*)?$/', $path, $matched) === 1 && isset($matched[1])) {
            return $matched[1];
        }
        return '/system/api/v1';
    }
    public static function getRouteSuffixFromRelativePath($relativePath = '')
    {
        $path = is_string($relativePath) && $relativePath != ''
            ? $relativePath
            : SiteRouteUtils::getRelativePathFromScript();
        if (!self::isSystemApiPath($path)) {
            return null;
        }
        $suffix = preg_replace('/^\/(?:system\/)?api\/?/', '', $path);
        if (!is_string($suffix)) {
            return '';
        }
        return trim($suffix, '/');
    }
    private function getAbsoluteApiBasePath($apiBasePath = '/system/api')
    {
        // Security (SEC-HEADERS): derive protocol and host from the
        // HAXCMS bootstrap values, which are trusted-proxy/allowedHosts aware
        // (see HAXCMS::resolveTrustedProtocol / resolveTrustedHost). This
        // removes the previous unchecked trust of X-Forwarded-Proto / -Host
        // here, so an attacker cannot inject a forged Host into response URLs.
        // Direct header reads are only used as a fallback when HAXCMS is not
        // available.
        $protocol = 'http';
        if (
            isset($GLOBALS['HAXCMS']) &&
            is_object($GLOBALS['HAXCMS']) &&
            isset($GLOBALS['HAXCMS']->protocol) &&
            $GLOBALS['HAXCMS']->protocol != ''
        ) {
            $protocol = $GLOBALS['HAXCMS']->protocol;
        }
        else if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] && strtolower((string) $_SERVER['HTTPS']) != 'off') {
            $protocol = 'https';
        }
        else if (isset($_SERVER['REQUEST_SCHEME']) && $_SERVER['REQUEST_SCHEME'] != '') {
            $protocol = (string) $_SERVER['REQUEST_SCHEME'];
        }
        $host = '';
        if (
            isset($GLOBALS['HAXCMS']) &&
            is_object($GLOBALS['HAXCMS']) &&
            method_exists($GLOBALS['HAXCMS'], 'resolveTrustedHost')
        ) {
            $host = $GLOBALS['HAXCMS']->resolveTrustedHost();
        }
        else if (
            isset($GLOBALS['HAXCMS']) &&
            is_object($GLOBALS['HAXCMS']) &&
            isset($GLOBALS['HAXCMS']->domain) &&
            $GLOBALS['HAXCMS']->domain != ''
        ) {
            $host = (string) $GLOBALS['HAXCMS']->domain;
        }
        else if (isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] != '') {
            $host = (string) $_SERVER['HTTP_HOST'];
        }
        if ($host == '') {
            return $apiBasePath;
        }
        return $protocol . '://' . $host . $apiBasePath;
    }
}
