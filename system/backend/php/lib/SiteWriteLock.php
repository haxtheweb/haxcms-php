<?php
/**
 * One write at a time per site (haxtheweb/issues#3466).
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
class SiteWriteLock {
  const WAIT_SECONDS = 15;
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
