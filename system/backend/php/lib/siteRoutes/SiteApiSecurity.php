<?php
include_once dirname(__FILE__) . '/SiteRouteUtils.php';
class SiteApiSecurity
{
    public static function validateSiteApiAccess($context, $routeSuffix = '', $method = 'GET')
    {
        $policy = self::getRoutePolicy($routeSuffix, $method);
        $result = array(
            'allowed' => false,
            'status' => 401,
            'message' => 'Authentication required',
            'retryAfterSeconds' => 0,
            'userName' => null,
        );
        if ($policy === 'public') {
            $result['allowed'] = true;
            $result['status'] = 200;
            $result['message'] = '';
            // Public routes still resolve an OPTIONAL identity so handlers can
            // tell anonymous callers apart from logged-in editors. Without this
            // the router marked every public request as authenticated, which
            // silently disabled the D41 anonymous-visibility guards
            // (isAnonymousSiteApiRequest) on items/content/search/exports.
            // Mirrors Node validateSiteApiRouteAccess: a valid bearer (or valid
            // Basic credentials) authenticates; anything else stays anonymous.
            $result['authenticated'] = false;
            $optionalUserName = self::resolveOptionalUserName();
            // Security (SEC-ROUTE): on HAXiam a credential from another
            // tenant is not an identity here; the caller stays anonymous
            if (!is_null($optionalUserName) && $optionalUserName !== '' && !self::credentialMatchesTenant(null)) {
                $optionalUserName = null;
            }
            if (!is_null($optionalUserName) && $optionalUserName !== '') {
                $result['authenticated'] = true;
                $result['userName'] = $optionalUserName;
            }
            return $result;
        }
        // Resolve authenticated userName from Bearer (primary) or Basic (fallback).
        // Distinguish "no credentials at all" (401, genuine logged-out state)
        // from "credentials present but invalid/expired" (403, refreshable).
        // Mirrors the NodeJS site API split in app.js validateSiteApiRouteAccess;
        // the Basic fallback shares the login rate-limit counters (429 + Retry-After)
        // and the site-token check below still applies, so basic-auth alone never
        // grants site-scoped access.
        $bearerToken = SiteRouteUtils::getBearerTokenFromRequest();
        $userName = null;
        $basic = null;
        if (!is_null($bearerToken)) {
            $userName = self::resolveBearerUserName();
            if (is_null($userName) || $userName === '') {
                // bearer was present but failed to decode / had no user -> invalid or expired
                $result['status'] = 403;
                $result['message'] = 'Invalid bearer token';
                return $result;
            }
        }
        else {
            $basic = null;
            if (
                isset($GLOBALS['HAXCMS']) &&
                is_object($GLOBALS['HAXCMS']) &&
                method_exists($GLOBALS['HAXCMS'], 'authenticateBasicAuthorization')
            ) {
                $basic = $GLOBALS['HAXCMS']->authenticateBasicAuthorization();
            }
            if (is_array($basic) && !empty($basic['blocked'])) {
                $result['status'] = 429;
                $result['message'] = 'Too many failed login attempts. Please try again later.';
                $result['retryAfterSeconds'] = isset($basic['retryAfterSeconds']) ? (int) $basic['retryAfterSeconds'] : 0;
                return $result;
            }
            if (is_array($basic) && !empty($basic['authenticated']) && !empty($basic['userName'])) {
                $userName = $basic['userName'];
            }
            else {
                $result['status'] = 401;
                $result['message'] = (is_array($basic) && !empty($basic['attempted']))
                    ? 'Invalid basic authorization credentials'
                    : 'Authorization bearer token or basic credentials are required for this endpoint';
                return $result;
            }
        }
        // Security (SEC-ROUTE): on HAXiam a site API credential only works
        // inside its own tenant (exact name match, see
        // HAXCMS::siteRequestUserMatchesTenant); site and user tokens are
        // checked against the same principal below
        if (!self::credentialMatchesTenant($basic)) {
            $result['status'] = 403;
            $result['message'] = 'Access denied';
            return $result;
        }
        $result['userName'] = $userName;
        if ($policy === 'authenticated') {
            $result['allowed'] = true;
            $result['status'] = 200;
            $result['message'] = '';
            return $result;
        }
        if ($policy === 'authenticated-site') {
            $siteName = self::resolveSiteName($context);
            if ($siteName === '') {
                $result['status'] = 400;
                $result['message'] = 'Unable to resolve site name';
                return $result;
            }
            $siteToken = null;
            if (
                isset($context) &&
                is_object($context) &&
                method_exists($context, 'getHeader')
            ) {
                $siteToken = $context->getHeader('X-HAXCMS-Site-Token');
            }
            if (is_null($siteToken) || $siteToken === '') {
                $result['status'] = 403;
                $result['message'] = 'X-HAXCMS-Site-Token header is required for this endpoint';
                return $result;
            }
            $validToken = false;
            if (
                isset($GLOBALS['HAXCMS']) &&
                is_object($GLOBALS['HAXCMS']) &&
                method_exists($GLOBALS['HAXCMS'], 'validateSiteToken')
            ) {
                $validToken = $GLOBALS['HAXCMS']->validateSiteToken($siteName, $siteToken);
            }
            else {
                $validToken = SiteRouteUtils::validateSiteToken($siteName, $siteToken);
            }
            if (!$validToken) {
                $result['status'] = 403;
                $result['message'] = 'Invalid X-HAXCMS-Site-Token header';
                return $result;
            }
            $result['allowed'] = true;
            $result['status'] = 200;
            $result['message'] = '';
            return $result;
        }
        if ($policy === 'authenticated-user') {
            // Security (SEC-ROUTE): spec-driven user-token enforcement for site API routes that
            // declare userTokenHeader. Mirrors Node validateSiteApiRouteAccess
            // authenticated-user branch (app.js:2328-2354).
            $userToken = null;
            if (
                isset($context) &&
                is_object($context) &&
                method_exists($context, 'getHeader')
            ) {
                $userToken = $context->getHeader('X-HAXCMS-User-Token');
            }
            if (is_null($userToken) || $userToken === '') {
                $result['status'] = 403;
                $result['message'] = 'X-HAXCMS-User-Token header is required for this endpoint';
                return $result;
            }
            $validUserToken = false;
            if (
                isset($GLOBALS['HAXCMS']) &&
                is_object($GLOBALS['HAXCMS']) &&
                method_exists($GLOBALS['HAXCMS'], 'validateRequestToken')
            ) {
                $validUserToken = $GLOBALS['HAXCMS']->validateRequestToken($userToken, $userName);
            }
            if (!$validUserToken) {
                $result['status'] = 403;
                $result['message'] = 'Invalid X-HAXCMS-User-Token header';
                return $result;
            }
            $result['allowed'] = true;
            $result['status'] = 200;
            $result['message'] = '';
            return $result;
        }
        return $result;
    }
    /**
     * Security (SEC-ROUTE): true unless this is a HAXiam deployment and the
     * request's credential belongs to a user other than the tenant the
     * request is rooted in. $basic is the authenticateBasicAuthorization()
     * result when Basic credentials were used, else null (bearer).
     */
    private static function credentialMatchesTenant($basic)
    {
        if (
            !isset($GLOBALS['HAXCMS']) ||
            !is_object($GLOBALS['HAXCMS']) ||
            !method_exists($GLOBALS['HAXCMS'], 'siteRequestUserMatchesTenant')
        ) {
            return true;
        }
        $haxcms = $GLOBALS['HAXCMS'];
        if (!(isset($haxcms->config->iam) && $haxcms->config->iam)) {
            return true;
        }
        $rawUser = '';
        if (!is_null(SiteRouteUtils::getBearerTokenFromRequest())) {
            $rawUser = $haxcms->getBearerTokenRawUserName();
        }
        else {
            if (!is_array($basic) && method_exists($haxcms, 'authenticateBasicAuthorization')) {
                $basic = $haxcms->authenticateBasicAuthorization();
            }
            if (is_array($basic) && !empty($basic['authenticated']) && isset($basic['rawUserName'])) {
                $rawUser = (string) $basic['rawUserName'];
            }
        }
        return $haxcms->siteRequestUserMatchesTenant($rawUser);
    }
    private static function getRoutePolicy($routeSuffix, $method)
    {
        $upperMethod = strtoupper((string) $method);
        if ($upperMethod === 'OPTIONS') {
            return 'public';
        }
        // Security (SEC-ROUTE): spec-driven auth policy. Read the security declaration from
        // site-spec.yaml at runtime and fail-closed to 'authenticated' for any
        // route not declared in the spec. Mirrors Node getSiteApiRouteAuthPolicy
        // (app.js:1709). As a result files/reports GETs
        // inherit bearer+siteToken from the spec (authenticated-site) instead of
        // the old regex table which left them as bare 'authenticated'.
        return SiteRouteUtils::getSiteApiRouteAuthPolicy($routeSuffix, $upperMethod);
    }
    /**
     * Resolve the caller's user name on a public route without ever failing
     * the request: invalid / expired / absent credentials simply mean
     * anonymous. Returns null when the caller is anonymous.
     */
    private static function resolveOptionalUserName()
    {
        if (!is_null(SiteRouteUtils::getBearerTokenFromRequest())) {
            $bearerUserName = self::resolveBearerUserName();
            if (!is_null($bearerUserName) && $bearerUserName !== '') {
                return $bearerUserName;
            }
            return null;
        }
        if (
            isset($GLOBALS['HAXCMS']) &&
            is_object($GLOBALS['HAXCMS']) &&
            method_exists($GLOBALS['HAXCMS'], 'authenticateBasicAuthorization')
        ) {
            $basic = $GLOBALS['HAXCMS']->authenticateBasicAuthorization();
            if (is_array($basic) && !empty($basic['authenticated']) && !empty($basic['userName'])) {
                return $basic['userName'];
            }
        }
        return null;
    }
    private static function resolveBearerUserName()
    {
        $token = SiteRouteUtils::getBearerTokenFromRequest();
        if (!$token) {
            return null;
        }
        if (
            isset($GLOBALS['HAXCMS']) &&
            is_object($GLOBALS['HAXCMS']) &&
            method_exists($GLOBALS['HAXCMS'], 'getBearerTokenUserName')
        ) {
            return $GLOBALS['HAXCMS']->getBearerTokenUserName();
        }
        if (!class_exists('JWT')) {
            $jwtPath = dirname(__FILE__) . '/../JWT.php';
            if (file_exists($jwtPath)) {
                include_once $jwtPath;
            }
        }
        if (!class_exists('JWT')) {
            return null;
        }
        try {
            if (
                isset($GLOBALS['HAXCMS']) &&
                is_object($GLOBALS['HAXCMS']) &&
                isset($GLOBALS['HAXCMS']->privateKey) &&
                isset($GLOBALS['HAXCMS']->salt)
            ) {
                $payload = JWT::decode($token, $GLOBALS['HAXCMS']->privateKey . $GLOBALS['HAXCMS']->salt);
                // Security (SEC-SESSION): this fallback decode path must
                // enforce access-token expiry just like the primary
                // HAXCMS::getBearerTokenUserName path; otherwise a stolen token
                // could be replayed indefinitely when this branch is reached.
                // HAXCMS::validateAccessTokenClaims is private, so the same
                // exp/nbf/iat logic (60s skew leeway) is mirrored inline here.
                $now = time();
                $leeway = 60;
                if (!isset($payload->exp) || !is_numeric($payload->exp)) {
                    return null;
                }
                if ($now >= ((int) $payload->exp + $leeway)) {
                    return null;
                }
                if (isset($payload->nbf) && is_numeric($payload->nbf) && ($now + $leeway) < (int) $payload->nbf) {
                    return null;
                }
                if (isset($payload->iat) && is_numeric($payload->iat) && ($now + $leeway) < (int) $payload->iat) {
                    return null;
                }
                if (isset($payload->user) && $payload->user != '') {
                    return $GLOBALS['HAXCMS']->generateMachineName($payload->user);
                }
            }
        }
        catch (Exception $e) {}
        return null;
    }
    private static function resolveSiteName($context)
    {
        if (!isset($context) || !is_object($context) || !isset($context->site)) {
            return '';
        }
        $site = $context->site;
        if (
            isset($site->manifest) &&
            isset($site->manifest->metadata) &&
            isset($site->manifest->metadata->site) &&
            isset($site->manifest->metadata->site->name)
        ) {
            return (string) $site->manifest->metadata->site->name;
        }
        if (isset($site->name)) {
            return (string) $site->name;
        }
        return '';
    }
}
