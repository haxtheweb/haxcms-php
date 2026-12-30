<?php
/**
 * A fresh sign-in check for sensitive actions (haxtheweb/issues#3505).
 * Parity with haxcms-nodejs src/lib/reauthentication.js.
 *
 * Someone already signed in proves again that it is them (today: their
 * password) and gets a nonce for ONE named action, a scope such as
 * `custom-code.save`. The protected route asks for that nonce in the
 * X-HAXCMS-Reauthentication header and refuses without it.
 *
 * Security (SEC-REAUTH): the rules this file keeps.
 *   - Proof is checked here, on the server. The browser only collects it.
 *   - A nonce names one scope, belongs to one user, lasts 60 seconds and is
 *     accepted once: its id is recorded until it would have expired anyway.
 *   - The nonce is a MAC, not a container: user and scope are never read from
 *     it, they come from the request being checked, so a nonce cannot be moved
 *     to another user or another action.
 *   - Its key is derived from the server's private key for this purpose only
 *     (the same derivation request tokens use), so it lives in private system
 *     config and changing that key ends every outstanding nonce.
 *   - Used ids are kept in _config/settings/reauthentication.json, private
 *     system config, never in a site's folder.
 *   - The caller is identified by a real access token.
 *   - Wrong passwords count against the same limit as sign-in.
 *   - HAXiam deployments have no such check: identity is handled upstream.
 *
 * Based on customCodeAuthorization.js from haxtheweb/haxcms-nodejs#404.
 */
include_once dirname(__FILE__) . '/MagicLinkService.php';
include_once dirname(__FILE__) . '/ConfigStorage.php';

class HAXCMSReauthentication
{
    const NONCE_TTL_SECONDS = 60;
    const HEADER = 'X-HAXCMS-Reauthentication';
    const PURPOSE = 'haxcms-reauthentication-v1';
    const MAX_PASSWORD_BYTES = 1024;
    // <owner>.<action>, lower case: user.password, custom-code.save
    const SCOPE_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*(?:\.[a-z0-9]+(?:-[a-z0-9]+)*)+$/D';
    const MAX_SCOPE_LENGTH = 96;
    const ID_PATTERN = '/^[A-Za-z0-9_-]{22}$/D';
    const MAC_PATTERN = '/^[A-Za-z0-9_-]{43}$/D';

    public static function isScope($scope)
    {
        return is_string($scope) &&
            strlen($scope) <= self::MAX_SCOPE_LENGTH &&
            preg_match(self::SCOPE_PATTERN, $scope) === 1;
    }

    public static function getStorePath($haxcms)
    {
        $dir = (is_object($haxcms) && isset($haxcms->configDirectory) && is_string($haxcms->configDirectory) && $haxcms->configDirectory !== '')
            ? $haxcms->configDirectory
            : HAXCMS_ROOT . '/_config';
        return rtrim($dir, '/') . '/settings/reauthentication.json';
    }

    /**
     * Whether this deployment offers the check at all. Not on HAXiam, where
     * people sign in somewhere else, and not from the command line, where
     * nobody signed in.
     */
    public static function isAvailable($haxcms)
    {
        if (!is_object($haxcms) || MagicLinkService::isHaxiamDeployment($haxcms)) {
            return false;
        }
        return !(method_exists($haxcms, 'isCLI') && $haxcms->isCLI());
    }

    /**
     * The user a request's access token names, as request tokens name them,
     * or '' when it has none that verifies.
     * Security (SEC-REAUTH): the token is decoded and checked here.
     */
    public static function bearerUser($haxcms, $bearer = null)
    {
        if ($bearer === null) {
            $bearer = $haxcms->getBearerTokenFromRequest();
        }
        if (!is_string($bearer) || $bearer === '' || strlen($bearer) > 8192) {
            return '';
        }
        $claims = $haxcms->decodeJWT($bearer);
        if (
            !is_object($claims) ||
            !isset($claims->user) || !is_string($claims->user) || $claims->user === '' ||
            !isset($claims->id) || !is_string($claims->id) ||
            !$haxcms->safeStringCompare($haxcms->getRequestToken('user'), $claims->id) ||
            !$haxcms->validateUser($claims->user)
        ) {
            return '';
        }
        return $haxcms->generateMachineName($claims->user);
    }

    private static function base64url($bytes)
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function nonceKey($haxcms)
    {
        return hash_hmac('sha256', 'haxcms-reauthentication', $haxcms->privateKey . $haxcms->salt);
    }

    private static function macFor($haxcms, $id, $issuedAt, $scope, $user)
    {
        // every part is free of line breaks: ids and tokens are base64url,
        // the time is digits, the scope matched SCOPE_PATTERN, and a user
        // name with a line break is refused by the callers
        $message = implode("\n", array(
            self::PURPOSE,
            $id,
            (string) $issuedAt,
            $scope,
            $user,
            $haxcms->getRequestToken($user),
        ));
        return self::base64url(hash_hmac('sha256', $message, self::nonceKey($haxcms), true));
    }

    private static function nowSeconds($nowMs = null)
    {
        return (int) floor(($nowMs === null ? microtime(true) * 1000 : $nowMs) / 1000);
    }

    private static function isUser($user)
    {
        return is_string($user) && $user !== '' && preg_match('/[\r\n]/', $user) !== 1;
    }

    /**
     * A nonce for one user and one scope: v1.<id>.<issued, seconds>.<mac>
     * @return array nonce, scope, expiresAt (ms), expiresInSeconds
     */
    public static function issue($haxcms, $user, $scope, $nowMs = null)
    {
        if (!self::isScope($scope) || !self::isUser($user)) {
            throw new InvalidArgumentException('A nonce needs a user and a scope');
        }
        $issuedAt = self::nowSeconds($nowMs);
        $id = self::base64url(random_bytes(16));
        return array(
            'nonce' => implode('.', array('v1', $id, $issuedAt, self::macFor($haxcms, $id, $issuedAt, $scope, $user))),
            'scope' => $scope,
            'expiresAt' => ($issuedAt + self::NONCE_TTL_SECONDS) * 1000,
            'expiresInSeconds' => self::NONCE_TTL_SECONDS,
        );
    }

    /**
     * Security (SEC-REAUTH): run $fn($used) while holding an exclusive lock on
     * the store, so two requests carrying the same nonce cannot both find it
     * unused. $fn returns array('used' => ..., 'result' => ...).
     */
    private static function withLockedStore($haxcms, $fn)
    {
        $path = self::getStorePath($haxcms);
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        // fail closed: never touch the store without the lock
        $lock = @fopen($path . '.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) {
            if ($lock) {
                fclose($lock);
            }
            throw new RuntimeException('Unable to lock the reauthentication store.');
        }
        @chmod($path . '.lock', 0600);
        try {
            $used = array();
            if (file_exists($path)) {
                // an unreadable store throws: the caller refuses the nonce
                $parsed = json_decode((string) @file_get_contents($path), true);
                if (!is_array($parsed) || !isset($parsed['used']) || !is_array($parsed['used'])) {
                    throw new RuntimeException('The reauthentication store is unreadable');
                }
                $used = $parsed['used'];
            }
            $outcome = call_user_func($fn, $used);
            if (isset($outcome['used']) && is_array($outcome['used'])) {
                $payload = '{"used":' . (empty($outcome['used']) ? '{}' : json_encode($outcome['used'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) . '}';
                ConfigStorage::writeFileAtomic($path, $payload, 0600, 0700);
            }
            return isset($outcome['result']) ? $outcome['result'] : null;
        }
        finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Accept a nonce for this user and scope, once. True only when it was
     * made for exactly this user and scope, has not expired and has not been
     * accepted before; from then on it is used up.
     */
    public static function consume($haxcms, $user, $scope, $nonce, $nowMs = null)
    {
        if (
            !self::isAvailable($haxcms) ||
            !self::isScope($scope) ||
            !self::isUser($user) ||
            !is_string($nonce) ||
            strlen($nonce) > 128
        ) {
            return false;
        }
        $parts = explode('.', $nonce);
        if (
            count($parts) !== 4 ||
            $parts[0] !== 'v1' ||
            preg_match(self::ID_PATTERN, $parts[1]) !== 1 ||
            preg_match('/^[0-9]{1,12}$/D', $parts[2]) !== 1 ||
            preg_match(self::MAC_PATTERN, $parts[3]) !== 1
        ) {
            return false;
        }
        $id = $parts[1];
        $issuedAt = (int) $parts[2];
        $seconds = self::nowSeconds($nowMs);
        $age = $seconds - $issuedAt;
        if ($age < 0 || $age >= self::NONCE_TTL_SECONDS) {
            return false;
        }
        if (!$haxcms->safeStringCompare(self::macFor($haxcms, $id, $issuedAt, $scope, $user), $parts[3])) {
            return false;
        }
        try {
            return self::withLockedStore($haxcms, function ($used) use ($id, $issuedAt, $seconds) {
                $kept = array();
                foreach ($used as $key => $expires) {
                    if (is_int($expires) && $expires > $seconds) {
                        $kept[(string) $key] = $expires;
                    }
                }
                if (array_key_exists($id, $kept)) {
                    return array('result' => false);
                }
                $kept[$id] = $issuedAt + HAXCMSReauthentication::NONCE_TTL_SECONDS;
                return array('used' => $kept, 'result' => true);
            }) === true;
        }
        catch (Exception $e) {
            // a store that cannot be read, written or locked accepts nothing
            return false;
        }
    }

    /** The nonce this request presents, or ''. */
    public static function presented()
    {
        $value = isset($_SERVER['HTTP_X_HAXCMS_REAUTHENTICATION']) ? $_SERVER['HTTP_X_HAXCMS_REAUTHENTICATION'] : '';
        return is_string($value) ? trim($value) : '';
    }

    /**
     * Check a protected request: its access token names a user and it carries
     * an unused nonce for $scope made for that user. The nonce is used up.
     */
    public static function check($haxcms, $scope, $nowMs = null)
    {
        $user = self::bearerUser($haxcms);
        if ($user === '') {
            return false;
        }
        return self::consume($haxcms, $user, $scope, self::presented(), $nowMs);
    }

    /** The body a protected route answers with when check() is false. */
    public static function requiredResponse($scope)
    {
        return array(
            'status' => 403,
            'data' => array(
                'message' => 'A fresh sign-in check is required',
                'code' => 'REAUTH_REQUIRED',
                'scope' => $scope,
            ),
        );
    }
}
