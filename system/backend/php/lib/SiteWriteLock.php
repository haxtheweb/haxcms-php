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

    /**
     * The request queue: one write at a time per site (haxtheweb/issues#3466).
     * SiteApiRouter holds it for a whole site API write request; entity saves
     * inside that request still take the site's entity lock above (a different
     * file, so the two never wait on each other).
     *
     * Invariant: every site API request that can change a site (any method but
     * GET, HEAD and OPTIONS) holds that site's exclusive lock from before its
     * handler loads site.json until it has answered, so two saves cannot both
     * read the same outline and have the later write erase the earlier one.
     * Reads are never blocked: site.json is replaced atomically
     * (JSONOutlineSchema::writeFileAtomic), so a reader sees the old file or the
     * new one, never half of either.
     *
     * - The lock is flock() on <_config>/tmp/site-locks/<site id>.lock, so it
     *   covers every PHP worker on the host and is released by the OS if a
     *   worker dies.
     * - A request waits up to WAIT_SECONDS for the lock, then is answered 503
     *   with Retry-After instead of queueing without end.
     * - Where the lock file cannot be made or flock() is not supported (a
     *   filesystem without locks), the request goes ahead unlocked, as before
     *   this existed; it is logged, never refused for that reason.
     * Mirrors lib/siteWriteLock.js in haxcms-nodejs.
     */
    const WAIT_SECONDS = 15;
    /**
     * How long this request waited for its site write lock, in ms (null when it holds none): the plugin trace
     * records it (spec/06, Traces; haxtheweb/issues#3485).
     */
    public static $requestWaitedMs = null;
    const RETRY_AFTER_SECONDS = 2;

    /** methods that never take the lock */
    public static function isReadMethod($method) {
        return in_array(strtoupper((string) $method), array('GET', 'HEAD', 'OPTIONS'), true);
    }

    /** the lock file for $site, or null when there is nowhere to keep it */
    public static function lockPath($site) {
        $config = isset($GLOBALS['HAXCMS']->configDirectory) ? $GLOBALS['HAXCMS']->configDirectory : null;
        if (!is_string($config) || $config === '' || !is_dir($config)) {
            return null;
        }
        $key = '';
        if (isset($site->manifest->id) && preg_match('/^[A-Za-z0-9_-]{1,200}$/', (string) $site->manifest->id)) {
            $key = (string) $site->manifest->id;
        } else if (isset($site->manifest->metadata->site->name)) {
            $key = 'name-' . sha1((string) $site->manifest->metadata->site->name);
        }
        if ($key === '') {
            return null;
        }
        $dir = rtrim($config, '/') . '/tmp/site-locks';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return is_dir($dir) ? $dir . '/' . $key . '.lock' : null;
    }

    /**
      * Take $site's lock. Answers the open handle when held, true when the
      * request should go ahead without a lock (nowhere to keep one), or false
      * when another write held it for longer than $waitSeconds.
      */
    public static function acquire($site, $waitSeconds = self::WAIT_SECONDS) {
        $path = self::lockPath($site);
        if ($path === null) {
            return true;
        }
        $handle = @fopen($path, 'c');
        if ($handle === false) {
            @error_log('haxcms: could not open site write lock ' . basename($path) . '; continuing without it');
            return true;
        }
        $deadline = microtime(true) + max(0, (float) $waitSeconds);
        do {
            $wouldBlock = 0;
            if (@flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                return $handle;
            }
            if (!$wouldBlock) {
                // flock is not supported here: go ahead as before
                @fclose($handle);
                @error_log('haxcms: site write lock unsupported for ' . basename($path) . '; continuing without it');
                return true;
            }
            usleep(50000);
        } while (microtime(true) < $deadline);
        @fclose($handle);
        return false;
    }

    /** Release a handle acquire() returned; anything else is ignored. */
    public static function release($handle) {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }
}
