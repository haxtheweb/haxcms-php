<?php

/**
 * Simple Cache class
 * API Documentation: https://github.com/cosenary/Simple-PHP-Cache
 * 
 * @author Christian Metz
 * @since 22.12.2011
 * @copyright Christian Metz - MetzWeb Networks
 * @version 1.6
 * @license BSD http://www.opensource.org/licenses/bsd-license.php
 */

class Cache {

  /**
   * The path to the cache file folder
   *
   * @var string
   */
  private $_cachepath = 'cache/';

  /**
   * The name of the default cache file
   *
   * @var string
   */
  private $_cachename = 'default';

  /**
   * The cache file extension
   *
   * @var string
   */
  private $_extension = '.cache';

  /**
   * Whether the unusable-cache-directory warning was already logged
   *
   * @var boolean
   */
  private $_unavailableLogged = false;

  /**
   * Default constructor
   *
   * @param string|array [optional] $config
   * @return void
   */
  public function __construct($config = null) {
    if (true === isset($config)) {
      if (is_string($config)) {
        $this->setCache($config);
      } else if (is_array($config)) {
        $this->setCache($config['name']);
        $this->setCachePath($config['path']);
        $this->setExtension($config['extension']);
      }
    }
  }

  /**
   * Check whether data accociated with a key
   *
   * @param string $key
   * @return boolean
   */
  public function isCached($key) {
    if (false != $this->_loadCache()) {
      $cachedData = $this->_loadCache();
      return isset($cachedData[$key]['data']);
    }
  }

  /**
   * Store data in the cache
   *
   * @param string $key
   * @param mixed $data
   * @param integer [optional] $expiration
   * @return object
   */
  public function store($key, $data, $expiration = 0) {
    $this->_withLock(function () use ($key, $data, $expiration) {
      $this->_storeEntry($key, $data, $expiration);
    });
    return $this;
  }

  /**
   * Change one entry as a single step: read it, pass its value (null when
   * absent) to $fn and store what $fn returns, all under the cache lock.
   * Returning null removes the entry.
   *
   * Security (SEC-RATELIMIT): counters are changed through this, never by a
   * separate retrieve() and store(); two requests doing that at once both
   * read the same count and one increment is lost.
   *
   * @param string $key
   * @param callable $fn
   * @param integer $expiration optional, seconds
   * @return mixed the value $fn returned
   */
  public function mutate($key, $fn, $expiration = 0) {
    return $this->_withLock(function () use ($key, $fn, $expiration) {
      $dataArray = $this->_loadCache();
      $current = null;
      if (is_array($dataArray) && isset($dataArray[$key]['data'])) {
        $current = json_decode($dataArray[$key]['data'], true);
      }
      $next = call_user_func($fn, $current);
      if ($next === null) {
        if (is_array($dataArray) && isset($dataArray[$key])) {
          unset($dataArray[$key]);
          $this->_writeCache(json_encode($dataArray));
        }
        return null;
      }
      $this->_storeEntry($key, $next, $expiration);
      return $next;
    });
  }

  /**
   * Set one entry in the cache file. The caller holds the cache lock.
   */
  private function _storeEntry($key, $data, $expiration) {
    $storeData = array(
      'time'   => time(),
      'expire' => $expiration,
      // Security (SEC-EXEC): cache values are JSON-encoded (not PHP-serialized)
      // so a tampered cache file cannot trigger unserialize() RCE gadgets.
      'data'   => json_encode($data)
    );
    $dataArray = $this->_loadCache();
    if (true === is_array($dataArray)) {
      $dataArray[$key] = $storeData;
    } else {
      $dataArray = array($key => $storeData);
    }
    $this->_writeCache(json_encode($dataArray));
  }

  /**
   * Run $fn while holding an exclusive lock on this cache file, so a
   * read-modify-write of the file is never interleaved with another one.
   * Every entry lives in the one file, so without the lock a write for one
   * key also drops a concurrent write for any other key. The lock is a
   * sidecar file (the cache file itself is replaced on every write). When the
   * lock cannot be taken $fn still runs: the cache never fails a request.
   *
   * @param callable $fn
   * @return mixed what $fn returned
   */
  private function _withLock($fn) {
    $cacheFile = $this->getCacheDir();
    $handle = is_string($cacheFile) ? @fopen($cacheFile . '.lock', 'c') : false;
    if ($handle === false || !@flock($handle, LOCK_EX)) {
      if ($handle !== false) {
        fclose($handle);
      }
      return call_user_func($fn);
    }
    try {
      return call_user_func($fn);
    }
    finally {
      flock($handle, LOCK_UN);
      fclose($handle);
    }
  }

  /**
   * Retrieve cached data by its key
   * 
   * @param string $key
   * @param boolean [optional] $timestamp
   * @return string
   */
  public function retrieve($key, $timestamp = false) {
    $cachedData = $this->_loadCache();
    (false === $timestamp) ? $type = 'data' : $type = 'time';
    if (!isset($cachedData[$key][$type])) return null; 
    return json_decode($cachedData[$key][$type], true);
  }

  /**
   * Retrieve all cached data
   * 
   * @param boolean [optional] $meta
   * @return array
   */
  public function retrieveAll($meta = false) {
    if ($meta === false) {
      $results = array();
      $cachedData = $this->_loadCache();
      if ($cachedData) {
        foreach ($cachedData as $k => $v) {
          $results[$k] = json_decode($v['data'], true);
        }
      }
      return $results;
    } else {
      return $this->_loadCache();
    }
  }

  /**
   * Erase cached entry by its key
   * 
   * @param string $key
   * @return object
   */
  public function erase($key) {
    $this->_withLock(function () use ($key) {
      $cacheData = $this->_loadCache();
      if (true === is_array($cacheData)) {
        if (true === isset($cacheData[$key])) {
          unset($cacheData[$key]);
          $cacheData = json_encode($cacheData);
          $this->_writeCache($cacheData);
        } else {
          throw new Exception("Error: erase() - Key '{$key}' not found.");
        }
      }
    });
    return $this;
  }

  /**
   * Erase all expired entries
   * 
   * @return integer
   */
  public function eraseExpired() {
    return $this->_withLock(function () {
      $cacheData = $this->_loadCache();
      if (true === is_array($cacheData)) {
        $counter = 0;
        foreach ($cacheData as $key => $entry) {
          // Security (SEC-SESSION): eraseExpired is now called opportunistically
          // from the login throttle; skip malformed entries instead of warning.
          if (!is_array($entry) || !isset($entry['time']) || !isset($entry['expire'])) {
            continue;
          }
          if (true === $this->_checkExpired((int) $entry['time'], (int) $entry['expire'])) {
            unset($cacheData[$key]);
            $counter++;
          }
        }
        if ($counter > 0) {
          $cacheData = json_encode($cacheData);
          $this->_writeCache($cacheData);
        }
        return $counter;
      }
    });
  }

  /**
   * Erase all cached entries
   * 
   * @return object
   */
  public function eraseAll() {
    $cacheDir = $this->getCacheDir();
    if (is_string($cacheDir) && true === file_exists($cacheDir)) {
      $cacheFile = fopen($cacheDir, 'w');
      fclose($cacheFile);
    }
    return $this;
  }

  /**
   * Load appointed cache
   * 
   * @return mixed
   */
  private function _loadCache() {
    $cacheFile = $this->getCacheDir();
    if (is_string($cacheFile) && true === file_exists($cacheFile)) {
      $file = file_get_contents($cacheFile);
      if (false === $file) {
        return false;
      }
      return json_decode($file, true);
    } else {
      return false;
    }
  }

  /**
   * Write the encoded cache data to the cache file.
   *
   * The cache is an optimization, so a cache that cannot be written never
   * fails the request: the write is skipped and the reason is logged.
   *
   * @param string $cacheData
   * @return boolean whether the data was written
   */
  private function _writeCache($cacheData) {
    $cacheFile = $this->getCacheDir();
    if (!is_string($cacheFile)) {
      return false;
    }
    // Security (SEC-RATELIMIT): replace the file in one step (temp file, then
    // rename). Writing in place empties it first, and a reader arriving in
    // that moment sees no entries at all, so a blocked client reads as not
    // blocked. Readers take no lock; they see the old file or the new one.
    $tmpFile = $cacheFile . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if (false !== @file_put_contents($tmpFile, $cacheData, LOCK_EX)) {
      if (@rename($tmpFile, $cacheFile)) {
        return true;
      }
    }
    @unlink($tmpFile);
    // no room for a second file, or it cannot be renamed: write in place
    if (false === @file_put_contents($cacheFile, $cacheData, LOCK_EX)) {
      error_log('HAXcms: unable to write cache file ' . $cacheFile . '; the value was not cached');
      return false;
    }
    return true;
  }

  /**
   * Get the cache file path
   *
   * Returns null when the cache directory cannot be created or is not
   * readable and writable; callers then skip caching instead of failing.
   * The reason is logged once per Cache instance.
   *
   * @return string|null
   */
  public function getCacheDir() {
    try {
      $this->_checkCacheDir();
    }
    catch (Exception $e) {
      if (!$this->_unavailableLogged) {
        $this->_unavailableLogged = true;
        error_log('HAXcms: cache disabled: ' . $e->getMessage());
      }
      return null;
    }
    $filename = $this->getCache();
    $filename = preg_replace('/[^0-9a-z\.\_\-]/i', '', strtolower($filename));
    return $this->getCachePath() . $this->_getHash($filename) . $this->getExtension();
  }

  /**
   * Get the filename hash
   * 
   * @return string
   */
  private function _getHash($filename) {
    return sha1($filename);
  }

  /**
   * Check whether a timestamp is still in the duration 
   * 
   * @param integer $timestamp
   * @param integer $expiration
   * @return boolean
   */
  private function _checkExpired($timestamp, $expiration) {
    $result = false;
    if ($expiration !== 0) {
      $timeDiff = time() - $timestamp;
      ($timeDiff > $expiration) ? $result = true : $result = false;
    }
    return $result;
  }

  /**
   * Check if a writable cache directory exists and if not create a new one
   * 
   * @return boolean
   */
  private function _checkCacheDir() {
    // a concurrent request may create the directory between the two checks
    if (!is_dir($this->getCachePath()) && !@mkdir($this->getCachePath(), 0700, true) && !is_dir($this->getCachePath())) {
      throw new Exception('Unable to create cache directory ' . $this->getCachePath());
    } elseif (!is_readable($this->getCachePath()) || !is_writable($this->getCachePath())) {
      if (!@chmod($this->getCachePath(), 0700)) {
        throw new Exception($this->getCachePath() . ' must be readable and writeable');
      }
    }
    return true;
  }

  /**
   * Cache path Setter
   * 
   * @param string $path
   * @return object
   */
  public function setCachePath($path) {
    $this->_cachepath = $path;
    return $this;
  }

  /**
   * Cache path Getter
   * 
   * @return string
   */
  public function getCachePath() {
    return $this->_cachepath;
  }

  /**
   * Cache name Setter
   * 
   * @param string $name
   * @return object
   */
  public function setCache($name) {
    $this->_cachename = $name;
    return $this;
  }

  /**
   * Cache name Getter
   * 
   * @return void
   */
  public function getCache() {
    return $this->_cachename;
  }

  /**
   * Cache file extension Setter
   * 
   * @param string $ext
   * @return object
   */
  public function setExtension($ext) {
    $this->_extension = $ext;
    return $this;
  }

  /**
   * Cache file extension Getter
   * 
   * @return string
   */
  public function getExtension() {
    return $this->_extension;
  }

}