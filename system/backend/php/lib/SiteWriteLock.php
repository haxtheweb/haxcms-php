<?php
/**
 * The site write lock (haxtheweb/issues#2928, #3055 Phase 4). Every entity
 * save and delete at site or siteData scope runs inside it. Mirrors
 * haxcms-nodejs src/lib/siteWriteLock.js. Spec:
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#the-site-write-lock
 *
 * The lock file lives at <systemConfig>/siteData/<siteUuid>/.haxcms-write.lock,
 * never inside the site folder. An exclusive flock is held for the duration
 * of the work; the operating system releases it if the process dies, so a
 * crash never leaves a site stuck. A nested transaction for the same site
 * runs without taking the lock again.
 */
include_once dirname(__FILE__) . '/StorageResolver.php';

class SiteLockedException extends RuntimeException
{
    public $errorCode = 'site-locked';
    public $status = 503;

    public function __construct($message = 'the site is busy with another change; try again')
    {
        parent::__construct($message);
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
        $lockPath = self::lockPathFor($site, $options);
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
            throw new SiteLockedException();
        }
        self::$held[$lockPath] = true;
        try {
            return call_user_func($work);
        }
        finally {
            unset(self::$held[$lockPath]);
            @flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
