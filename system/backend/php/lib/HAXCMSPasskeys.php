<?php
/**
 * Passkeys (WebAuthn) for the fresh sign-in check (haxtheweb/issues#3505).
 * Parity with haxcms-nodejs src/lib/passkeys.js.
 *
 * The browser hands over a new passkey's public key in standard form (SPKI),
 * so a signature is checked with the platform's own crypto (openssl) and
 * neither backend carries a WebAuthn library.
 *
 * Security (SEC-ACCOUNT): the rules this file keeps.
 *   - Every challenge is made here, for one user and one purpose, lasts five
 *     minutes and is accepted once (a nonce from HAXCMSReauthentication under
 *     a scope no client can ask for).
 *   - The page's origin must be this server's own host, over https (or on
 *     localhost), and the authenticator must have signed for that same host.
 *   - The person must have been verified by the authenticator (fingerprint,
 *     face or device PIN), not only present.
 *   - A passkey is stored with the host it was made for and only ever answers
 *     there. A signature counter that goes backwards is refused.
 *   - Only public keys are stored, in _config/settings/passkeys.json, private
 *     system config, never in a site's folder.
 */
include_once dirname(__FILE__) . '/HAXCMSReauthentication.php';
include_once dirname(__FILE__) . '/ConfigStorage.php';

class HAXCMSPasskeys
{
    const CHALLENGE_REGISTER = 'webauthn.register';
    const CHALLENGE_VERIFY = 'webauthn.verify.';
    const MAX_PASSKEYS = 20;
    const MAX_NAME_LENGTH = 60;
    const MAX_FIELD_LENGTH = 8192;
    const ES256 = -7;
    const RS256 = -257;
    const FLAG_PRESENT = 0x01;
    const FLAG_VERIFIED = 0x04;
    const FLAG_CREDENTIAL = 0x40;
    const TRANSPORTS = array('ble', 'cable', 'hybrid', 'internal', 'nfc', 'usb');

    private static function toBase64url($bytes)
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** @return string|null the bytes, or null when this is not base64url */
    private static function fromBase64url($value, $maxLength = self::MAX_FIELD_LENGTH)
    {
        if (
            !is_string($value) || $value === '' || strlen($value) > $maxLength ||
            preg_match('/^[A-Za-z0-9_-]+$/D', $value) !== 1
        ) {
            return null;
        }
        $bytes = base64_decode(strtr($value, '-_', '+/'), true);
        return $bytes === false ? null : $bytes;
    }

    private static function field($from, $name)
    {
        return is_array($from) && isset($from[$name]) ? $from[$name] : null;
    }

    private static function nowMs($nowMs = null)
    {
        return (int) ($nowMs === null ? floor(microtime(true) * 1000) : $nowMs);
    }

    public static function getStorePath($haxcms)
    {
        return dirname(HAXCMSReauthentication::getStorePath($haxcms)) . '/passkeys.json';
    }

    /**
     * An unreadable store throws, so nobody is ever treated as having no
     * passkey because the file could not be read.
     */
    private static function load($haxcms)
    {
        $path = self::getStorePath($haxcms);
        if (!file_exists($path)) {
            return array();
        }
        $parsed = json_decode((string) @file_get_contents($path), true);
        if (!is_array($parsed) || !isset($parsed['passkeys']) || !is_array($parsed['passkeys'])) {
            throw new RuntimeException('The passkey store is unreadable');
        }
        return array_values(array_filter($parsed['passkeys'], function ($p) {
            foreach (array('id', 'user', 'rpId', 'publicKey') as $key) {
                if (!is_array($p) || !isset($p[$key]) || !is_string($p[$key])) {
                    return false;
                }
            }
            return true;
        }));
    }

    /** Read, change and write the store as one step. */
    private static function update($haxcms, $fn)
    {
        return HAXCMSReauthentication::withStoreLock($haxcms, function () use ($haxcms, $fn) {
            $outcome = call_user_func($fn, self::load($haxcms));
            if (isset($outcome['passkeys'])) {
                ConfigStorage::writeFileAtomic(
                    self::getStorePath($haxcms),
                    json_encode(
                        array('passkeys' => array_values($outcome['passkeys'])),
                        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
                    ),
                    0600,
                    0700
                );
            }
            return $outcome['result'];
        });
    }

    public static function listFor($haxcms, $user)
    {
        return array_values(array_filter(self::load($haxcms), function ($p) use ($user) {
            return $p['user'] === $user;
        }));
    }

    /** What the account's owner sees of a passkey. */
    public static function describe($passkey, $rpId)
    {
        return array(
            'id' => $passkey['id'],
            'name' => $passkey['name'],
            'createdAt' => $passkey['createdAt'],
            'lastUsedAt' => $passkey['lastUsedAt'],
            'host' => $passkey['rpId'],
            'worksHere' => $passkey['rpId'] === $rpId,
        );
    }

    /**
     * This server's host as WebAuthn names it: array(host, rpId), or null when
     * the address can't have passkeys (an IP address, or no host at all).
     * Security (SEC-ACCOUNT): resolveTrustedHost holds it to
     * config.security.allowedHosts when that is set.
     */
    public static function relyingParty($haxcms)
    {
        if (!function_exists('openssl_verify')) {
            return null;
        }
        $host = strtolower((string) $haxcms->resolveTrustedHost());
        if (preg_match('/^[a-z0-9.-]+(?::[0-9]{1,5})?$/D', $host) !== 1) {
            return null;
        }
        $rpId = preg_replace('/:[0-9]+$/D', '', $host);
        if ($rpId === '' || preg_match('/^[0-9.]+$/D', $rpId) === 1 || trim($rpId, '.') !== $rpId) {
            return null;
        }
        return array('host' => preg_replace('/:(?:80|443)$/D', '', $host), 'rpId' => $rpId);
    }

    private static function isLocal($rpId)
    {
        return $rpId === 'localhost' || substr($rpId, -10) === '.localhost';
    }

    private static function originMatches($origin, $party)
    {
        // an origin is scheme://host[:port] and nothing else
        if (preg_match('/^(https?):\/\/([a-z0-9.-]+(?::[0-9]{1,5})?)$/D', $origin, $m) !== 1) {
            return false;
        }
        if ($m[1] !== 'https' && !self::isLocal($party['rpId'])) {
            return false;
        }
        return $m[2] === $party['host'];
    }

    /** The collected client data when it is ours, else null. */
    private static function readClientData($encoded, $type, $party)
    {
        $raw = self::fromBase64url($encoded);
        $data = $raw === null ? null : json_decode($raw, true);
        if (
            !is_array($data) ||
            self::field($data, 'type') !== $type ||
            self::field($data, 'crossOrigin') === true ||
            !is_string(self::field($data, 'origin')) ||
            !self::originMatches($data['origin'], $party)
        ) {
            return null;
        }
        $challenge = self::fromBase64url(self::field($data, 'challenge'), 512);
        return $challenge === null ? null : array('raw' => $raw, 'challenge' => $challenge);
    }

    /** The authenticator data when it is for this host and verified a person. */
    private static function readAuthenticatorData($encoded, $rpId)
    {
        $raw = self::fromBase64url($encoded);
        if ($raw === null || strlen($raw) < 37) {
            return null;
        }
        if (!hash_equals(hash('sha256', $rpId, true), substr($raw, 0, 32))) {
            return null;
        }
        $flags = ord($raw[32]);
        if (!($flags & self::FLAG_PRESENT) || !($flags & self::FLAG_VERIFIED)) {
            return null;
        }
        $counter = unpack('N', substr($raw, 33, 4));
        return array('raw' => $raw, 'flags' => $flags, 'counter' => $counter[1]);
    }

    /** A public key we accept, or null: P-256 or RSA of 2048 to 4096 bits. */
    private static function readPublicKey($der, $algorithm)
    {
        if (!is_string($der)) {
            return null;
        }
        $key = @openssl_pkey_get_public(
            "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($der), 64, "\n") . "-----END PUBLIC KEY-----\n"
        );
        $details = $key === false ? false : openssl_pkey_get_details($key);
        if ($details === false) {
            return null;
        }
        if (
            $algorithm === self::ES256 &&
            $details['type'] === OPENSSL_KEYTYPE_EC &&
            isset($details['ec']['curve_name']) && $details['ec']['curve_name'] === 'prime256v1'
        ) {
            return array('key' => $key, 'parts' => array($details['ec']['x'], $details['ec']['y']));
        }
        if (
            $algorithm === self::RS256 &&
            $details['type'] === OPENSSL_KEYTYPE_RSA &&
            $details['bits'] >= 2048 && $details['bits'] <= 4096
        ) {
            return array('key' => $key, 'parts' => array($details['rsa']['n']));
        }
        return null;
    }

    public static function cleanName($name)
    {
        if (!is_string($name) || preg_match('//u', $name) !== 1) {
            return '';
        }
        $text = trim(preg_replace('/[\s\x00-\x1f\x7f]+/u', ' ', $name));
        preg_match('/^.{0,' . self::MAX_NAME_LENGTH . '}/us', $text, $m);
        return $m[0];
    }

    private static function challengeFor($haxcms, $user, $scope)
    {
        $made = HAXCMSReauthentication::issue($haxcms, $user, $scope);
        return self::toBase64url($made['nonce']);
    }

    private static function allowed($haxcms, $user, $party)
    {
        $allowed = array();
        foreach (self::listFor($haxcms, $user) as $p) {
            if ($p['rpId'] === $party['rpId']) {
                $allowed[] = array(
                    'type' => 'public-key',
                    'id' => $p['id'],
                    'transports' => isset($p['transports']) && is_array($p['transports']) ? $p['transports'] : array(),
                );
            }
        }
        return $allowed;
    }

    /** What the browser needs to make a new passkey. */
    public static function registrationOptions($haxcms, $user, $party)
    {
        return array(
            'rp' => array('id' => $party['rpId'], 'name' => $party['rpId']),
            'user' => array(
                // stable for this account and says nothing about it
                'id' => self::toBase64url(hash_hmac('sha256', "haxcms-passkey-user\n" . $user, $haxcms->privateKey . $haxcms->salt, true)),
                'name' => $user,
                'displayName' => $user,
            ),
            'challenge' => self::challengeFor($haxcms, $user, self::CHALLENGE_REGISTER),
            'pubKeyCredParams' => array(
                array('type' => 'public-key', 'alg' => self::ES256),
                array('type' => 'public-key', 'alg' => self::RS256),
            ),
            'timeout' => HAXCMSReauthentication::CHALLENGE_TTL_SECONDS * 1000,
            'excludeCredentials' => self::allowed($haxcms, $user, $party),
            'authenticatorSelection' => array(
                'residentKey' => 'preferred',
                'userVerification' => 'required',
            ),
            'attestation' => 'none',
        );
    }

    /** What the browser needs to answer with a passkey for one scope. */
    public static function verificationOptions($haxcms, $user, $party, $scope)
    {
        return array(
            'rpId' => $party['rpId'],
            'challenge' => self::challengeFor($haxcms, $user, self::CHALLENGE_VERIFY . $scope),
            'timeout' => HAXCMSReauthentication::CHALLENGE_TTL_SECONDS * 1000,
            'userVerification' => 'required',
            'allowCredentials' => self::allowed($haxcms, $user, $party),
        );
    }

    /**
     * Keep a new passkey.
     * @return array ok and passkey, or reason: invalid | exists | limit
     */
    public static function register($haxcms, $user, $party, $credential, $name, $nowMs = null)
    {
        $invalid = array('ok' => false, 'reason' => 'invalid');
        $response = self::field($credential, 'response');
        if (!is_array($response)) {
            return $invalid;
        }
        $id = self::fromBase64url(self::field($credential, 'id'), 1400);
        $client = self::readClientData(self::field($response, 'clientDataJSON'), 'webauthn.create', $party);
        $auth = self::readAuthenticatorData(self::field($response, 'authenticatorData'), $party['rpId']);
        $der = self::fromBase64url(self::field($response, 'publicKey'));
        if ($id === null || $client === null || $auth === null || $der === null || !($auth['flags'] & self::FLAG_CREDENTIAL)) {
            return $invalid;
        }
        // after the counter: 16 bytes of model id, the credential id's length,
        // the credential id, then its public key
        if (strlen($auth['raw']) < 55) {
            return $invalid;
        }
        $length = unpack('n', substr($auth['raw'], 53, 2));
        $idEnd = 55 + $length[1];
        if (
            strlen($auth['raw']) <= $idEnd ||
            substr($auth['raw'], 55, $length[1]) !== $id ||
            self::toBase64url($id) !== $credential['id']
        ) {
            return $invalid;
        }
        // the key we keep is the one the authenticator reported
        $algorithm = self::field($response, 'publicKeyAlgorithm');
        $key = self::readPublicKey($der, $algorithm);
        if ($key === null) {
            return $invalid;
        }
        $reported = substr($auth['raw'], $idEnd);
        foreach ($key['parts'] as $part) {
            if ($part === '' || strpos($reported, $part) === false) {
                return $invalid;
            }
        }
        if (!HAXCMSReauthentication::consume($haxcms, $user, self::CHALLENGE_REGISTER, $client['challenge'], $nowMs)) {
            return $invalid;
        }
        return self::update($haxcms, function ($passkeys) use ($haxcms, $user, $party, $credential, $name, $nowMs, $der, $algorithm, $auth, $response) {
            $mine = 0;
            foreach ($passkeys as $p) {
                if ($p['id'] === $credential['id']) {
                    return array('result' => array('ok' => false, 'reason' => 'exists'));
                }
                $mine += $p['user'] === $user ? 1 : 0;
            }
            if ($mine >= self::MAX_PASSKEYS) {
                return array('result' => array('ok' => false, 'reason' => 'limit'));
            }
            $clean = self::cleanName($name);
            $transports = self::field($response, 'transports');
            $passkey = array(
                'id' => $credential['id'],
                'user' => $user,
                'rpId' => $party['rpId'],
                'name' => $clean !== '' ? $clean : 'Passkey ' . ($mine + 1),
                'publicKey' => self::toBase64url($der),
                'algorithm' => $algorithm,
                'counter' => $auth['counter'],
                'transports' => array_values(array_filter(is_array($transports) ? $transports : array(), function ($t) {
                    return in_array($t, self::TRANSPORTS, true);
                })),
                'createdAt' => self::nowMs($nowMs),
                'lastUsedAt' => null,
            );
            $passkeys[] = $passkey;
            return array('passkeys' => $passkeys, 'result' => array('ok' => true, 'passkey' => $passkey));
        });
    }

    /** Whether this answer proves one of the user's passkeys for a scope. */
    public static function verify($haxcms, $user, $party, $scope, $assertion, $nowMs = null)
    {
        $response = self::field($assertion, 'response');
        $id = self::field($assertion, 'id');
        if (!is_array($response) || !is_string($id)) {
            return false;
        }
        $passkey = null;
        foreach (self::listFor($haxcms, $user) as $p) {
            if ($p['id'] === $id && $p['rpId'] === $party['rpId']) {
                $passkey = $p;
            }
        }
        $client = self::readClientData(self::field($response, 'clientDataJSON'), 'webauthn.get', $party);
        $auth = self::readAuthenticatorData(self::field($response, 'authenticatorData'), $party['rpId']);
        $signature = self::fromBase64url(self::field($response, 'signature'));
        if ($passkey === null || $client === null || $auth === null || $signature === null) {
            return false;
        }
        $key = self::readPublicKey(self::fromBase64url($passkey['publicKey']), $passkey['algorithm']);
        if (
            $key === null ||
            @openssl_verify($auth['raw'] . hash('sha256', $client['raw'], true), $signature, $key['key'], OPENSSL_ALGO_SHA256) !== 1 ||
            !HAXCMSReauthentication::consume($haxcms, $user, self::CHALLENGE_VERIFY . $scope, $client['challenge'], $nowMs)
        ) {
            return false;
        }
        return self::update($haxcms, function ($passkeys) use ($id, $user, $auth, $nowMs) {
            foreach ($passkeys as $i => $p) {
                if ($p['id'] === $id && $p['user'] === $user) {
                    // passkeys that sync between devices always report 0; one
                    // that counts must go up, or there are two copies of it
                    if (($auth['counter'] > 0 || $p['counter'] > 0) && $auth['counter'] <= $p['counter']) {
                        return array('result' => false);
                    }
                    $passkeys[$i]['counter'] = $auth['counter'];
                    $passkeys[$i]['lastUsedAt'] = self::nowMs($nowMs);
                    return array('passkeys' => $passkeys, 'result' => true);
                }
            }
            return array('result' => false);
        });
    }

    /** @return array|null the renamed passkey, or null when it isn't theirs */
    public static function rename($haxcms, $user, $id, $name)
    {
        return self::update($haxcms, function ($passkeys) use ($user, $id, $name) {
            foreach ($passkeys as $i => $p) {
                if ($p['id'] === $id && $p['user'] === $user) {
                    $clean = self::cleanName($name);
                    $passkeys[$i]['name'] = $clean !== '' ? $clean : $p['name'];
                    return array('passkeys' => $passkeys, 'result' => $passkeys[$i]);
                }
            }
            return array('result' => null);
        });
    }

    public static function remove($haxcms, $user, $id)
    {
        return self::update($haxcms, function ($passkeys) use ($user, $id) {
            $rest = array_values(array_filter($passkeys, function ($p) use ($user, $id) {
                return !($p['id'] === $id && $p['user'] === $user);
            }));
            return count($rest) === count($passkeys)
                ? array('result' => false)
                : array('passkeys' => $rest, 'result' => true);
        });
    }
}
