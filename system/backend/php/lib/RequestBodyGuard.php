<?php
include_once dirname(__FILE__) . '/MediaSettingsService.php';
/**
 * JSON request bodies the API cannot use are refused before any route runs,
 * the same way haxcms-nodejs's body parser refuses them (express.json with
 * strict JSON and a 10mb limit, answered by lib/requestErrorHandler.js):
 *
 * - a JSON body that is not an object or an array (`null`, `"text"`, `1`) or
 *   does not parse: 400 "Malformed request body"
 * - a JSON body over 10 MB, or over post_max_size (PHP drops such a body, so
 *   it would read as empty): 413 "Request body too large"
 *
 * Only POST, PUT, PATCH and DELETE with a JSON content type
 * (application/json, application/<x>+json) are checked; an empty body is
 * not an error (it reads as {}), and multipart and form bodies are left to
 * their routes. haxtheweb/issues#3542 V11.
 */
class HAXCMSRequestBodyGuard
{
    /** express.json({ limit: "10mb" }) in haxcms-nodejs */
    const JSON_BODY_LIMIT_BYTES = 10485760;
    const MALFORMED_MESSAGE = 'Malformed request body';
    const TOO_LARGE_MESSAGE = 'Request body too large';

    /**
     * The failure for this request, or null when its body may go on.
     * @return array|null array('status' => int, 'message' => string)
     */
    public static function failureForRequest($method)
    {
        $contentType = isset($_SERVER['CONTENT_TYPE']) ? (string) $_SERVER['CONTENT_TYPE'] : '';
        if ($contentType === '' && isset($_SERVER['HTTP_CONTENT_TYPE'])) {
            $contentType = (string) $_SERVER['HTTP_CONTENT_TYPE'];
        }
        $contentLength = null;
        if (isset($_SERVER['CONTENT_LENGTH']) && ctype_digit((string) $_SERVER['CONTENT_LENGTH'])) {
            $contentLength = (string) $_SERVER['CONTENT_LENGTH'];
        }
        if (!self::isCheckedRequest($method, $contentType)) {
            return null;
        }
        // the size is known before the body is read
        $sizeFailure = self::sizeFailure($contentLength, ini_get('post_max_size'));
        if ($sizeFailure !== null) {
            return $sizeFailure;
        }
        $raw = @file_get_contents('php://input');
        return self::failure($method, $contentType, $contentLength, is_string($raw) ? $raw : '', ini_get('post_max_size'));
    }

    /**
     * Pure form of failureForRequest, for tests.
     * @return array|null
     */
    public static function failure($method, $contentType, $contentLength, $raw, $postMaxSize = '')
    {
        if (!self::isCheckedRequest($method, $contentType)) {
            return null;
        }
        $sizeFailure = self::sizeFailure($contentLength, $postMaxSize);
        if ($sizeFailure !== null) {
            return $sizeFailure;
        }
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        if (strlen($raw) > self::JSON_BODY_LIMIT_BYTES) {
            return array('status' => 413, 'message' => self::TOO_LARGE_MESSAGE);
        }
        if (!self::isStrictJsonDocument($raw)) {
            return array('status' => 400, 'message' => self::MALFORMED_MESSAGE);
        }
        return null;
    }

    /** POST / PUT / PATCH / DELETE with a JSON media type */
    public static function isCheckedRequest($method, $contentType)
    {
        $method = strtoupper((string) $method);
        if (!in_array($method, array('POST', 'PUT', 'PATCH', 'DELETE'), true)) {
            return false;
        }
        $parts = explode(';', strtolower((string) $contentType), 2);
        $mediaType = trim($parts[0]);
        if ($mediaType === 'application/json') {
            return true;
        }
        return preg_match('#^application/[a-z0-9!\#$&^_.-]+\+json$#', $mediaType) === 1;
    }

    private static function sizeFailure($contentLength, $postMaxSize)
    {
        if ($contentLength === null || !ctype_digit((string) $contentLength)) {
            return null;
        }
        $declared = (float) $contentLength;
        if ($declared > self::JSON_BODY_LIMIT_BYTES) {
            return array('status' => 413, 'message' => self::TOO_LARGE_MESSAGE);
        }
        $postLimit = HAXCMSMediaSettingsService::iniSizeToBytes($postMaxSize);
        if (!is_null($postLimit) && $postLimit > 0 && $declared > $postLimit) {
            return array('status' => 413, 'message' => self::TOO_LARGE_MESSAGE);
        }
        return null;
    }

    /**
     * What body-parser's strict mode accepts: after JSON whitespace the
     * document starts with { or [, and the whole of it parses. Nesting depth
     * and invalid UTF-8 are not errors there (JSON.parse has no depth limit
     * and the body is decoded with replacement characters), so they are not
     * errors here either.
     */
    public static function isStrictJsonDocument($raw)
    {
        if (preg_match('/^[\x20\x09\x0a\x0d]*([^\x20\x09\x0a\x0d])/', $raw, $first) !== 1) {
            return false;
        }
        if ($first[1] !== '{' && $first[1] !== '[') {
            return false;
        }
        json_decode($raw, false, 512, JSON_INVALID_UTF8_SUBSTITUTE);
        $error = json_last_error();
        if ($error === JSON_ERROR_DEPTH) {
            json_decode($raw, false, 2147483647, JSON_INVALID_UTF8_SUBSTITUTE);
            $error = json_last_error();
        }
        return $error === JSON_ERROR_NONE;
    }

    /**
     * Answer the failure the way haxcms-nodejs does: {status, message}, with
     * the shared message code when the catalog has one.
     */
    public static function sendFailure($failure, $routeSuffix = '', $apiBasePath = '/x/api')
    {
        SiteRouteUtils::sendFormattedResponse(
            array('status' => $failure['status'], 'message' => $failure['message']),
            array(
                'statusCode' => $failure['status'],
                'allowedFormats' => array('json'),
                'defaultFormat' => 'json',
                'envelope' => false,
            ),
            is_string($routeSuffix) ? $routeSuffix : '',
            $apiBasePath
        );
    }
}
