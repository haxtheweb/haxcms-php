<?php
/**
 * The email address of a HAXcms account, and the sign-in links sent to it
 * (haxtheweb/issues#3335). Parity with haxcms-nodejs src/lib/accountEmail.js.
 *
 * Security (SEC-ACCOUNT): the rules this file keeps.
 *   - An address counts only once the code sent to it came back: a sign-in
 *     link sent to a mistyped address would hand the account to a stranger.
 *   - A code is six digits, lasts 15 minutes and takes five tries. Only a
 *     keyed hash of it is stored.
 *   - Until a new address is confirmed, the one before it stays in use.
 *   - Asking for a link never says whether there is such an account or
 *     address, and the link is only ever in the message.
 *   - The address given while installing is only suggested: nobody was signed
 *     in yet, so nothing is sent to it until its owner asks for a code.
 *   - Kept in _config/settings/accountEmail.json, private system config.
 */
include_once dirname(__FILE__) . '/HAXCMSMail.php';

class HAXCMSAccountEmail
{
    const CODE_SECONDS = 900;
    const CODE_TRIES = 5;

    public static function getStorePath($haxcms)
    {
        return dirname(HAXCMSReauthentication::getStorePath($haxcms)) . '/accountEmail.json';
    }

    private static function load($haxcms)
    {
        $path = self::getStorePath($haxcms);
        if (!file_exists($path)) {
            return array();
        }
        $parsed = json_decode((string) @file_get_contents($path), true);
        if (!is_array($parsed) || !isset($parsed['accounts']) || !is_array($parsed['accounts'])) {
            throw new RuntimeException('The account email store is unreadable');
        }
        return $parsed['accounts'];
    }

    /** $fn gets the accounts and returns array(accounts, result). */
    private static function update($haxcms, $fn)
    {
        return HAXCMSReauthentication::withStoreLock($haxcms, function () use ($haxcms, $fn) {
            $outcome = call_user_func($fn, self::load($haxcms));
            ConfigStorage::writeFileAtomic(
                self::getStorePath($haxcms),
                json_encode(array('accounts' => (object) $outcome[0]), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                0600,
                0700
            );
            return $outcome[1];
        });
    }

    private static function hashCode($haxcms, $user, $email, $code)
    {
        return hash_hmac('sha256', implode("\n", array('haxcms-email-code', $user, $email, $code)), $haxcms->privateKey . $haxcms->salt);
    }

    /**
     * Keep the address given while installing, to suggest once its owner signs
     * in. HAXcms is not running yet then, so this takes the config folder.
     * @return bool false for what is no address; an account that has one keeps it
     */
    public static function suggest($configDirectory, $user, $email)
    {
        if (!HAXCMSMail::isEmail($email)) {
            return false;
        }
        self::update((object) array('configDirectory' => $configDirectory), function ($accounts) use ($user, $email) {
            $accounts += array($user => array('suggested' => $email));
            return array($accounts, true);
        });
        return true;
    }

    /**
     * @return array email, pending and suggested, '' where there is none.
     *   Suggested is the address given while installing, until one is confirmed.
     */
    public static function describe($haxcms, $user)
    {
        $accounts = self::load($haxcms);
        $mine = isset($accounts[$user]) ? $accounts[$user] : array();
        return array(
            'email' => isset($mine['email']) ? $mine['email'] : '',
            'pending' => isset($mine['pending']) && $mine['pending']['expiresAt'] > time() ? $mine['pending']['email'] : '',
            'suggested' => empty($mine['email']) && isset($mine['suggested']) ? $mine['suggested'] : '',
        );
    }

    /** Send a code to a new address, in the asker's language. @return array HAXCMSMail::send's */
    public static function start($haxcms, $user, $email)
    {
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $sent = HAXCMSMail::send($haxcms, 'verify', $email, array(
            'code' => $code,
            'user' => $user,
            'minutes' => self::CODE_SECONDS / 60,
        ), HAXCMSMail::requestLanguage());
        if ($sent['ok']) {
            self::update($haxcms, function ($accounts) use ($haxcms, $user, $email, $code) {
                $mine = isset($accounts[$user]) ? $accounts[$user] : array();
                $mine['pending'] = array(
                    'email' => $email,
                    'hash' => self::hashCode($haxcms, $user, $email, $code),
                    'expiresAt' => time() + self::CODE_SECONDS,
                    'tries' => 0,
                );
                $accounts[$user] = $mine;
                return array($accounts, true);
            });
        }
        return $sent;
    }

    /** Confirm the waiting address with its code. */
    public static function confirm($haxcms, $user, $code, $now = null)
    {
        if (!is_string($code) || preg_match('/^[0-9]{6}$/D', $code) !== 1) {
            return false;
        }
        $now = $now === null ? time() : $now;
        return self::update($haxcms, function ($accounts) use ($haxcms, $user, $code, $now) {
            $pending = isset($accounts[$user]['pending']) ? $accounts[$user]['pending'] : null;
            if ($pending === null || $pending['expiresAt'] <= $now || $pending['tries'] >= self::CODE_TRIES) {
                return array($accounts, false);
            }
            if (!hash_equals($pending['hash'], self::hashCode($haxcms, $user, $pending['email'], $code))) {
                $accounts[$user]['pending']['tries']++;
                return array($accounts, false);
            }
            $accounts[$user] = array('email' => $pending['email']);
            return array($accounts, true);
        });
    }

    public static function remove($haxcms, $user)
    {
        self::update($haxcms, function ($accounts) use ($user) {
            unset($accounts[$user]);
            return array($accounts, true);
        });
    }

    /** Whether a sign-in link can be asked for on the sign-in screen. */
    public static function canSendLinks($haxcms)
    {
        try {
            if (
                !HAXCMSReauthentication::isAvailable($haxcms) ||
                !MagicLinkService::isEnabled($haxcms) ||
                !file_exists(self::getStorePath($haxcms)) ||
                !HAXCMSMail::isAvailable($haxcms)
            ) {
                return false;
            }
            foreach (self::load($haxcms) as $user => $account) {
                if (!empty($account['email']) && $haxcms->validateUser((string) $user)) {
                    return true;
                }
            }
        }
        catch (Exception $e) {
            return false;
        }
        return false;
    }

    /**
     * Send a sign-in link to the account someone named, by its user name or
     * its confirmed address. Says nothing about how it went.
     */
    public static function sendLink($haxcms, $identifier)
    {
        if (!is_string($identifier) || !self::canSendLinks($haxcms)) {
            return;
        }
        $wanted = trim($identifier);
        foreach (self::load($haxcms) as $user => $account) {
            $user = (string) $user;
            if (
                empty($account['email']) ||
                ($user !== $wanted && strtolower($account['email']) !== strtolower($wanted)) ||
                !$haxcms->validateUser($user)
            ) {
                continue;
            }
            // links already sent keep working: otherwise anyone who can open
            // the sign-in screen could cancel the one its owner is about to use
            HAXCMSMail::send($haxcms, 'signIn', $account['email'], function () use ($haxcms, $user) {
                $link = MagicLinkService::issue($haxcms, array(
                    'user' => $user,
                    'channel' => 'email',
                    'revokeOutstanding' => false,
                ));
                $settings = HAXCMSMail::readSettings($haxcms);
                return array(
                    'user' => $user,
                    'minutes' => (int) round($link['ttlSeconds'] / 60),
                    'link' => $settings['address'] . 'system/api/v1/session/magic-link?token=' . $link['token'],
                );
            }, HAXCMSMail::requestLanguage());
            return;
        }
    }
}
