<?php
/**
 * The write locks (haxtheweb/issues#2928, #3055 Phase 4). Every entity
 * save, update and delete at site or siteData scope runs inside the site's
 * lock; at system or user scope, inside the system lock. Mirrors
 * haxcms-nodejs src/lib/siteWriteLock.js. Spec:
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#the-write-locks
 *
 * Lock files: <systemConfig>/siteData/<siteUuid>/.haxcms-write.lock for a
 * site (never inside the site folder) and <systemConfig>/.haxcms-write.lock
 * for the system. An exclusive flock is held for the duration of the work;
 * the operating system releases it if the process dies, so a crash never
 * leaves a lock stuck and a lock file left on disk means nothing by itself.
 * A nested transaction for the same lock runs without taking it again.
 * The first writer to take a site's lock records its site folder as the
 * owner of the site's private data (StorageResolver::claimSiteData).
 */
include_once dirname(__FILE__) . '/StorageResolver.php';

class SiteLockedException extends RuntimeException
{
    public $errorCode = 'site-locked';
    public $status = 503;

    public function __construct($message = 'the site is busy with another change; try again', $errorCode = 'site-locked')
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
    }
}

class SiteWriteLock
{
    const LOCK_FILE_NAME = '.haxcms-write.lock';
    const DEFAULT_TIMEOUT_MS = 10000;
    const RETRY_MS = 25;

    // lock paths this request already holds (nesting)
    private static $held = array();

    public static function lockPathFor($site, $options = array())
    {
        $context = $options;
        $context['site'] = $site;
        $resolved = StorageResolver::resolve('siteData', $context);
        return $resolved['directory'] . '/' . self::LOCK_FILE_NAME;
    }

    public static function systemLockPathFor($options = array())
    {
        $context = array();
        if (isset($options['systemDirectory'])) {
            $context['systemDirectory'] = $options['systemDirectory'];
        }
        $resolved = StorageResolver::resolve('system', $context);
        return $resolved['directory'] . '/' . self::LOCK_FILE_NAME;
    }

    /**
     * Run $work inside the system write lock (system and user scope writes).
     *
     * @param callable $work
     * @param array $options array('timeoutMs' => int, 'systemDirectory' => string)
     * @return mixed what $work returns
     */
    public static function systemTransaction($work, $options = array())
    {
        return self::transactionAt(self::systemLockPathFor($options), $work, $options, function () {
            return new SiteLockedException('HAXcms is busy with another change; try again', 'system-locked');
        });
    }

    /**
     * Run $work inside the site's write lock.
     *
     * @param mixed $site HAXCMSSite or array('siteDirectory' => ..., 'id' => ...)
     * @param callable $work
     * @param array $options array('timeoutMs' => int, 'systemDirectory' => string)
     * @return mixed what $work returns
     */
    public static function transaction($site, $work, $options = array())
    {
        // the lock holder records this site folder as the owner of its
        // private data; a second folder with the same id is refused here
        $claim = function () use ($site, $options) {
            $context = isset($options['systemDirectory']) ? array('systemDirectory' => $options['systemDirectory']) : array();
            StorageResolver::claimSiteData($site, $context);
        };
        return self::transactionAt(self::lockPathFor($site, $options), $work, $options, function () {
            return new SiteLockedException();
        }, $claim);
    }

    // run $work inside the lock at $lockPath
    private static function transactionAt($lockPath, $work, $options, $lockedException, $onAcquired = null)
    {
        if (isset(self::$held[$lockPath])) {
            return call_user_func($work);
        }
        $timeoutMs = isset($options['timeoutMs']) && is_numeric($options['timeoutMs'])
            ? (int) $options['timeoutMs']
            : self::DEFAULT_TIMEOUT_MS;
        $directory = dirname($lockPath);
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the site lock folder');
        }
        $handle = @fopen($lockPath, 'c');
        if ($handle === false) {
            throw new RuntimeException('Unable to open the site lock');
        }
        $deadline = microtime(true) + ($timeoutMs / 1000);
        $locked = false;
        while (true) {
            if (@flock($handle, LOCK_EX | LOCK_NB)) {
                $locked = true;
                break;
            }
            if (microtime(true) >= $deadline) {
                break;
            }
            usleep(self::RETRY_MS * 1000);
        }
        if (!$locked) {
            fclose($handle);
            throw $lockedException();
        }
        self::$held[$lockPath] = true;
        try {
            if ($onAcquired !== null) {
                call_user_func($onAcquired);
            }
            return call_user_func($work);
        }
        finally {
            unset(self::$held[$lockPath]);
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
