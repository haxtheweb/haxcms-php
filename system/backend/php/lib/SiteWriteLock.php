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
        $locked = self::waitInTurn($handle, $lockPath, $deadline) === true;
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
     * - A request waits up to WAIT_SECONDS for the lock, in the order requests
     *   arrived (waitInTurn), then is answered 503 with Retry-After instead of
     *   queueing without end.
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

    /**
     * Requests that are not reads but write nothing in the site folder and
     * can take many seconds, because they wait on other sites. Holding the
     * lock for them would hold up, and time out, a page save. A route here
     * must not touch site.json or the pages, and takes transaction() for any
     * private record it writes.
     */
    const LOCK_FREE_ROUTES = array('POST v1/site/check-links');

    /** Whether a site API request waits its turn to write. */
    public static function takesWriteLock($method, $route) {
        return !self::isReadMethod($method)
            && !in_array(strtoupper((string) $method) . ' ' . $route, self::LOCK_FREE_ROUTES, true);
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
        $got = self::waitInTurn($handle, $path, $deadline);
        if ($got === true) {
            return $handle;
        }
        @fclose($handle);
        if ($got === null) {
            // flock is not supported here: go ahead as before
            @error_log('haxcms: site write lock unsupported for ' . basename($path) . '; continuing without it');
            return true;
        }
        return false;
    }

    /**
     * Take the exclusive flock on $handle (the lock file at $lockPath), waiting
     * until $deadline, in the order writers arrived. Answers true when held,
     * false when the deadline passed, null when flock is not supported there.
     *
     * Invariants:
     * - Only flock() on the lock file decides who may write. The queue below
     *   only decides who tries next, so nothing about it (a ticket lost, a
     *   folder that cannot be made, a filesystem without locks) can ever let
     *   two writers in together; at worst the wait falls back to plain retrying.
     * - Writers take the lock in arrival order. A writer that finds the lock
     *   busy, or others already waiting, leaves a ticket named for its arrival
     *   time in <lock file>.queue/ and tries the lock only while its ticket is
     *   the first one. Retrying without an order let a waiting save keep
     *   missing the moment the lock was free and time out behind later saves
     *   (haxcms-nodejs queues its writers in order too).
     * - A waiter that dies never holds the queue up: it keeps an flock on its
     *   own ticket, which the operating system drops with the process, and the
     *   others remove a first ticket whose flock they can take.
     * - A writer leaves no ticket behind: it removes its own on taking the
     *   lock and on giving up. An uncontended write makes no ticket at all.
     */
    private static function waitInTurn($handle, $lockPath, $deadline)
    {
        $queueDir = $lockPath . '.queue';
        $ticket = null;
        $ticketHandle = null;
        // false once there is nowhere to queue: plain retrying, as before
        $ordered = true;
        $ticketsLost = 0;
        try {
            while (true) {
                $pause = self::RETRY_MS;
                $try = false;
                if (!$ordered) {
                    $try = true;
                } else {
                    $waiting = self::tickets($queueDir);
                    if ($ticket === null) {
                        // just arrived: straight in when nobody is waiting
                        if (count($waiting) === 0) {
                            $wouldBlock = 0;
                            if (@flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                                return true;
                            }
                            if (!$wouldBlock) {
                                return null;
                            }
                        }
                        list($ticket, $ticketHandle) = self::takeTicket($queueDir);
                        $ordered = $ticket !== null;
                        continue;
                    }
                    if (!in_array($ticket, $waiting, true)) {
                        // our ticket was removed from under us: queue again, a
                        // few times at most (a filesystem that cannot hold a
                        // ticket's flock would lose it every time)
                        self::dropTicket($queueDir, $ticket, $ticketHandle);
                        $ticket = null;
                        $ticketHandle = null;
                        if (++$ticketsLost >= 3) {
                            $ordered = false;
                        }
                        continue;
                    }
                    if ($waiting[0] === $ticket) {
                        $try = true;
                        $pause = self::TURN_RETRY_MS;
                    } else if (self::removeIfAbandoned($queueDir, $waiting[0])) {
                        continue;
                    }
                }
                if ($try) {
                    $wouldBlock = 0;
                    if (@flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
                        return true;
                    }
                    if (!$wouldBlock) {
                        return null;
                    }
                }
                if (microtime(true) >= $deadline) {
                    return false;
                }
                usleep($pause * 1000);
            }
        }
        finally {
            self::dropTicket($queueDir, $ticket, $ticketHandle);
        }
    }

    /** the first writer in line retries this often, so a freed lock is taken at once */
    const TURN_RETRY_MS = 5;

    /** ticket names in arrival order (the name starts with the arrival time) */
    private static function tickets($queueDir)
    {
        if (!is_dir($queueDir)) {
            return array();
        }
        $names = @scandir($queueDir);
        if (!is_array($names)) {
            return array();
        }
        $tickets = array();
        foreach ($names as $name) {
            // a ticket still being made starts with a dot and is not in line yet
            if ($name !== '' && $name[0] !== '.') {
                $tickets[] = $name;
            }
        }
        sort($tickets, SORT_STRING);
        return $tickets;
    }

    /** array(name, handle) of a new ticket this process holds an flock on, or array(null, null) */
    private static function takeTicket($queueDir)
    {
        if (!is_dir($queueDir) && !@mkdir($queueDir, 0775, true) && !is_dir($queueDir)) {
            return array(null, null);
        }
        try {
            $suffix = bin2hex(random_bytes(6));
        } catch (Throwable $e) {
            return array(null, null);
        }
        // 20 digits of microseconds sort as text in arrival order
        $name = sprintf('%020d-%s', (int) round(microtime(true) * 1000000), $suffix);
        // made under a dot name and flocked before it is in line, so nobody
        // can mistake it for a ticket whose writer died
        $making = $queueDir . '/.' . $name;
        $handle = @fopen($making, 'c');
        if ($handle === false) {
            return array(null, null);
        }
        if (!@flock($handle, LOCK_EX | LOCK_NB) || !@rename($making, $queueDir . '/' . $name)) {
            @fclose($handle);
            @unlink($making);
            return array(null, null);
        }
        return array($name, $handle);
    }

    private static function dropTicket($queueDir, $ticket, $ticketHandle)
    {
        if ($ticket !== null) {
            @unlink($queueDir . '/' . $ticket);
        }
        if (is_resource($ticketHandle)) {
            @flock($ticketHandle, LOCK_UN);
            @fclose($ticketHandle);
        }
    }

    /** remove $ticket when the writer that made it is gone (its flock can be taken); true when removed */
    private static function removeIfAbandoned($queueDir, $ticket)
    {
        $path = $queueDir . '/' . $ticket;
        $handle = @fopen($path, 'r');
        if ($handle === false) {
            // already gone
            return !file_exists($path);
        }
        $abandoned = @flock($handle, LOCK_EX | LOCK_NB);
        if ($abandoned) {
            @unlink($path);
            @flock($handle, LOCK_UN);
        }
        @fclose($handle);
        return $abandoned;
    }

    /** Release a handle acquire() returned; anything else is ignored. */
    public static function release($handle) {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /**
     * @var callable[]|null work queued to run once this request's site write
     * lock is released (afterRelease); null when no request holds it
     */
    private static $afterward = null;

    /**
     * The request layer calls this once it holds the site's lock, so
     * afterRelease() queues instead of running at once.
     */
    public static function beginHold() {
        self::$afterward = array();
    }

    /**
     * The request layer calls this after release(): runs what was queued, in
     * order. A queued callable that fails is logged and never fails the
     * request, which has already been answered.
     */
    public static function endHold() {
        $work = is_array(self::$afterward) ? self::$afterward : array();
        self::$afterward = null;
        foreach ($work as $fn) {
            try {
                call_user_func($fn);
            } catch (Throwable $e) {
                @error_log('haxcms: work after the site write lock failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * Run $fn once this request's site write lock is released: work that does
     * not change the site and may take long (a git push to a remote), so the
     * next writer to the site does not wait on it (haxtheweb/issues#3293).
     * Outside a locked request (the CLI, a job) $fn runs now.
     *
     * Invariant: only work that writes nothing other writers read or write
     * goes here; a writer that comes next may already be changing the site
     * while it runs. Mirrors afterRelease in haxcms-nodejs siteWriteLock.js.
     */
    public static function afterRelease(callable $fn) {
        if (is_array(self::$afterward)) {
            self::$afterward[] = $fn;
            return;
        }
        call_user_func($fn);
    }
}
