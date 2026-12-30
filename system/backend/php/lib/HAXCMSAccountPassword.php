<?php
/**
 * Changing the account's password from My Settings (haxtheweb/issues#3505).
 * Parity with haxcms-nodejs src/lib/accountPassword.js.
 *
 * Security (SEC-ACCOUNT): the rules this file keeps.
 *   - A new password has at least 12 characters; nothing else is asked of it.
 *     Passwords already in use keep working whatever their length.
 *   - Only a hash is written, to private system config: the password lines of
 *     _config/config.php and nothing else in that file.
 *   - A password config.php takes from somewhere else (the environment, code
 *     of its own) is not ours to change.
 */
include_once dirname(__FILE__) . '/ConfigStorage.php';

class HAXCMSAccountPassword
{
    const MIN_LENGTH = 12;
    const MAX_BYTES = 1024;

    private static function configPath($haxcms)
    {
        $dir = isset($haxcms->configDirectory) && is_string($haxcms->configDirectory) ? $haxcms->configDirectory : '';
        $path = $dir === '' ? false : realpath($dir . '/config.php');
        return is_string($path) ? $path : '';
    }

    private static function pattern($account)
    {
        return '/^(\s*\$HAXCMS->' . $account . '->password\s*=\s*)(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\$]|\\\\.)*)")(\s*;[^\r\n]*)$/m';
    }

    /**
     * The accounts (user, superUser) whose password line config.php holds as
     * plain text we can replace; empty when any part of it is not.
     */
    private static function writableAccounts($haxcms, $name, $contents)
    {
        $found = array();
        $inUse = null;
        foreach (array('user', 'superUser') as $account) {
            if (!isset($haxcms->{$account}->name) || $haxcms->{$account}->name !== $name) {
                continue;
            }
            $current = isset($haxcms->{$account}->password) ? $haxcms->{$account}->password : null;
            if (!is_string($current) || $current === '' || ($inUse !== null && $inUse !== $current)) {
                return array();
            }
            $inUse = $current;
            // every assignment counts, also ones we could not rewrite
            $assignments = preg_match_all('/\$HAXCMS->' . $account . '->password\s*=(?!=)/', $contents);
            if ($assignments === 0) {
                continue;
            }
            if ($assignments !== 1 || preg_match(self::pattern($account), $contents, $m) !== 1) {
                return array();
            }
            $written = isset($m[3]) && $m[3] !== '' ? stripcslashes($m[3]) : strtr($m[2], array('\\\\' => '\\', "\\'" => "'"));
            if ($written !== $current) {
                return array();
            }
            $found[] = $account;
        }
        return $found;
    }

    /** Whether this account's password is one HAXcms keeps and can write. */
    public static function isChangeable($haxcms, $name)
    {
        $path = self::configPath($haxcms);
        if ($path === '' || !is_writable($path)) {
            return false;
        }
        $contents = @file_get_contents($path);
        return is_string($contents) && count(self::writableAccounts($haxcms, $name, $contents)) > 0;
    }

    /** Why a new password is refused: '' | invalid | short */
    public static function problemWith($password)
    {
        if (
            !is_string($password) ||
            strpos($password, "\0") !== false ||
            strlen($password) > self::MAX_BYTES ||
            preg_match('//u', $password) !== 1
        ) {
            return 'invalid';
        }
        return preg_match_all('/./us', $password) < self::MIN_LENGTH ? 'short' : '';
    }

    /**
     * bcrypt reads only the first 72 bytes and Argon2 all of them. A longer
     * password uses Argon2 where PHP has it.
     */
    private static function hash($password)
    {
        if (strlen($password) > 72 && defined('PASSWORD_ARGON2ID')) {
            return password_hash($password, PASSWORD_ARGON2ID);
        }
        return password_hash($password, PASSWORD_DEFAULT);
    }

    /** Write the new password's hash, then use it. Throws when it can't be kept. */
    public static function change($haxcms, $name, $password)
    {
        $path = self::configPath($haxcms);
        $contents = $path === '' ? false : @file_get_contents($path);
        $accounts = is_string($contents) ? self::writableAccounts($haxcms, $name, $contents) : array();
        $hash = self::hash($password);
        if (count($accounts) === 0 || !is_string($hash) || $hash === '') {
            throw new RuntimeException('The new password could not be saved');
        }
        foreach ($accounts as $account) {
            // a callback, so the $ signs in the hash are not read as references
            $contents = preg_replace_callback(self::pattern($account), function ($m) use ($hash) {
                return $m[1] . "'" . $hash . "'" . $m[4];
            }, $contents, 1, $count);
            if ($count !== 1 || !is_string($contents)) {
                throw new RuntimeException('The new password could not be saved');
            }
        }
        $mode = @fileperms($path);
        ConfigStorage::writeFileAtomic($path, $contents, $mode === false ? 0640 : $mode & 0777);
        // config.php is code: a server that caches it must read it again
        clearstatcache(true, $path);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
        foreach (array('user', 'superUser') as $account) {
            if (isset($haxcms->{$account}->name) && $haxcms->{$account}->name === $name) {
                $haxcms->{$account}->password = $hash;
            }
        }
    }
}
