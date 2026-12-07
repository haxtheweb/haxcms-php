<?php
trait OperationsRouteLogin {
  /**
   * Determine the client IP for request-scoped login attempt keys.
   * Security (SEC-HEADERS, SEC-RATELIMIT): never trust X-Forwarded-For unless a
   * trusted-proxy allowlist is configured (config->security->trustedProxies).
   * Delegates to HAXCMS::resolveClientIP() so the proxy trust decision is
   * shared with Host-header validation. Without the allowlist, REMOTE_ADDR
   * is used, preventing a spoofed XFF from rotating the rate-limit key.
   */
  private function getClientIP() {
    if (
      isset($GLOBALS['HAXCMS']) &&
      is_object($GLOBALS['HAXCMS']) &&
      method_exists($GLOBALS['HAXCMS'], 'resolveClientIP')
    ) {
      return $GLOBALS['HAXCMS']->resolveClientIP();
    }
    if (isset($_SERVER['REMOTE_ADDR']) && $_SERVER['REMOTE_ADDR'] != '') {
      return $_SERVER['REMOTE_ADDR'];
    }
    return 'unknown';
  }
  /**
   * Build a stable cache key for login attempts by IP and username.
   */
  private function getLoginAttemptCacheKey($username) {
    return 'login-rate:' . sha1($this->getClientIP() . '::' . strval($username));
  }
  /**
   * Load tracked attempts and normalize window expiration.
   */
  private function getLoginAttemptEntry($key, $nowMs, $settings) {
    $entry = null;
    if (isset($GLOBALS['HAXCMS']->cache) && $GLOBALS['HAXCMS']->cache) {
      $entry = $GLOBALS['HAXCMS']->cache->retrieve($key);
    }
    if (!is_array($entry)) {
      $entry = array(
        'firstAttempt' => $nowMs,
        'failedAttempts' => 0,
        'blockedUntil' => 0,
      );
    }
    if (($nowMs - intval($entry['firstAttempt'])) > intval($settings->windowMs)) {
      $entry['firstAttempt'] = $nowMs;
      $entry['failedAttempts'] = 0;
      if (intval($entry['blockedUntil']) <= $nowMs) {
        $entry['blockedUntil'] = 0;
      }
    }
    return $entry;
  }
  /**
   * Persist tracked login attempt state.
   */
  private function saveLoginAttemptEntry($key, $entry, $settings) {
    if (isset($GLOBALS['HAXCMS']->cache) && $GLOBALS['HAXCMS']->cache) {
      // Cache library does not enforce expiry on retrieval, so store with conservative ttl
      // while still validating timestamps explicitly in code.
      $ttlSeconds = intval(ceil((intval($settings->windowMs) + intval($settings->blockMs)) / 1000)) + 60;
      // Security (SEC-SESSION): Cache::eraseExpired() was never called, so
      // every distinct ip+username pair stayed in the cache file forever
      // (unbounded growth under credential-stuffing). Prune opportunistically
      // before writing. The ttl above outlives window+block, so pruned
      // entries can never still hold an active block.
      $this->maybeEraseExpiredLoginAttempts();
      $GLOBALS['HAXCMS']->cache->store($key, $entry, $ttlSeconds);
    }
  }
  /**
   * Security (SEC-SESSION): prune expired cache entries on a login-throttle
   * write. Always runs once the cache file exceeds 64 KB; otherwise on ~1 in
   * 20 writes so the common path stays a single read/write. Best-effort.
   */
  private function maybeEraseExpiredLoginAttempts() {
    if (!isset($GLOBALS['HAXCMS']->cache) || !$GLOBALS['HAXCMS']->cache || !method_exists($GLOBALS['HAXCMS']->cache, 'eraseExpired')) {
      return;
    }
    try {
      // Security (SEC-EXPORT): random_int, never mt_rand, for any random draw
      $run = (random_int(1, 20) === 1);
      if (!$run && method_exists($GLOBALS['HAXCMS']->cache, 'getCacheDir')) {
        $cacheFile = $GLOBALS['HAXCMS']->cache->getCacheDir();
        clearstatcache(true, $cacheFile);
        if (is_string($cacheFile) && file_exists($cacheFile) && filesize($cacheFile) > 65536) {
          $run = true;
        }
      }
      if ($run) {
        $GLOBALS['HAXCMS']->cache->eraseExpired();
      }
    }
    catch (Exception $e) {}
  }
  /**
   * Clear tracked login state after successful authentication.
   */
  private function clearLoginAttemptEntry($key) {
    if (isset($GLOBALS['HAXCMS']->cache) && $GLOBALS['HAXCMS']->cache) {
      try {
        $GLOBALS['HAXCMS']->cache->erase($key);
      }
      catch (Exception $e) {}
    }
  }
  /**
   * Register a failed attempt and return updated tracker state.
   */
  private function registerFailedLoginAttempt($entry, $nowMs, $settings) {
    $entry['failedAttempts'] = intval($entry['failedAttempts']) + 1;
    if (intval($entry['failedAttempts']) >= intval($settings->maxAttempts)) {
      $entry['blockedUntil'] = $nowMs + intval($settings->blockMs);
      $entry['failedAttempts'] = 0;
      $entry['firstAttempt'] = $nowMs;
    }
    return $entry;
  }
  /**
   * Handle standard username/password login with rate limiting.
   */
  private function processCredentialLogin($u, $p, $legacy = false) {
    $settings = $GLOBALS['HAXCMS']->getLoginRateLimitSettings();
    $nowMs = intval(round(microtime(true) * 1000));
    $attemptKey = $this->getLoginAttemptCacheKey($u);
    // Security: the shared throttle (HAXCMS::loginThrottle*) owns the
    // decision. It keeps the IP::username counter this trait always used
    // plus a per-username counter, falls back to APCu when the file cache
    // is unavailable, and fails CLOSED (fixed delay + per-request cap)
    // when there is no store at all instead of silently never blocking.
    $retryAfterSeconds = 0;
    if ($settings->enabled && method_exists($GLOBALS['HAXCMS'], 'loginThrottleRetryAfter')) {
      $retryAfterSeconds = intval($GLOBALS['HAXCMS']->loginThrottleRetryAfter($u, $nowMs));
    }
    else {
      $entry = $this->getLoginAttemptEntry($attemptKey, $nowMs, $settings);
      if ($settings->enabled && intval($entry['blockedUntil']) > $nowMs) {
        $retryAfterSeconds = intval(ceil((intval($entry['blockedUntil']) - $nowMs) / 1000));
      }
    }
    if ($settings->enabled && $retryAfterSeconds > 0) {
      header('Retry-After: ' . $retryAfterSeconds);
      return array(
        '__failed' => array(
          'status' => 429,
          'message' => 'Too many login attempts. Please retry later.',
        ),
      );
    }
    if (!$GLOBALS['HAXCMS']->testLogin($u, $p, true)) {
      if ($settings->enabled) {
        if (method_exists($GLOBALS['HAXCMS'], 'loginThrottleRecordFailure')) {
          $GLOBALS['HAXCMS']->loginThrottleRecordFailure($u, $nowMs);
        }
        else {
          $entry = $this->getLoginAttemptEntry($attemptKey, $nowMs, $settings);
          $entry = $this->registerFailedLoginAttempt($entry, $nowMs, $settings);
          $this->saveLoginAttemptEntry($attemptKey, $entry, $settings);
        }
      }
      // D2/Q8: login failure returns 401 (not 403) per spec; invalid-bearer
      // on protected routes stays 403, but credential login failure is 401.
      return array(
        '__failed' => array(
          'status' => 401,
          'message' => 'Access denied',
        )
      );
    }
    if (method_exists($GLOBALS['HAXCMS'], 'loginThrottleClear')) {
      $GLOBALS['HAXCMS']->loginThrottleClear($u);
    }
    else {
      $this->clearLoginAttemptEntry($attemptKey);
    }
    // DRAFT plugin platform: user.before.login (spec/06), once the password is verified and before any token
    // is issued. A veto refuses the sign-in.
    $pluginUser = null;
    if (getenv('HAXCMS_PLUGINS') !== 'off') {
      include_once __DIR__ . '/../plugins/HAXCMSPluginSystem.php';
      $pluginUser = HAXCMSPluginSystem::userRecord((string) $u);
      $pluginPre = HAXCMSPluginSystem::event(null, 'user.before.login', $pluginUser, array('user' => null));
      if (!empty($pluginPre['veto'])) {
        return array(
          '__failed' => array(
            'status' => 403,
            'message' => $pluginPre['veto']['message'],
            'data' => array('plugin' => isset($pluginPre['veto']['plugin']) ? $pluginPre['veto']['plugin'] : null),
          )
        );
      }
    }
    // set a refresh_token COOKIE that will ship w/ all calls automatically.
    // Security (SEC-SESSION): Secure flag is protocol-driven and
    // SameSite=Lax is set via the centralized helper so flags are consistent
    // across every call site and non-TLS dev/DDEV still works.
    $GLOBALS['HAXCMS']->setRefreshTokenCookie($GLOBALS['HAXCMS']->getRefreshToken($u));
    if ($pluginUser !== null) {
      HAXCMSPluginSystem::event(null, 'user.after.login', $pluginUser, array('user' => $pluginUser));
    }
    if ($legacy) {
      return $GLOBALS['HAXCMS']->getJWT($u);
    }
    // Security (SEC-SESSION): connection-settings omits request tokens for
    // anonymous callers and the editor loads it once per page, so hand the
    // request tokens back with the JWT for an in-page login (NodeJS parity):
    // userToken always, siteToken when a site context resolves (body, path,
    // Referer, single-site) -- the same shape refresh and connection-test
    // return. Bound to the authenticated principal, which is what
    // getActiveUserName() resolves to on the editor's following Bearer
    // requests.
    return array_merge(
      array(
        "status" => 200,
        "jwt" => $GLOBALS['HAXCMS']->getJWT($u),
      ),
      $GLOBALS['HAXCMS']->getSessionRequestTokens(
        $GLOBALS['HAXCMS']->generateMachineName($u),
        is_array($this->params) ? $this->params : array()
      )
    );
  }
  public function login() {
    // if we don't have a user and the don't answer, bail
    if (isset($this->params['username']) && isset($this->params['password'])) {
      return $this->processCredentialLogin($this->params['username'], $this->params['password'], false);
    }
    // D2/Q7: login end point requested yet a jwt already exists — this is a
    // revalidate case. The body jwt was previously stripped in the session v1
    // handler; it now reaches this branch so JWT-revalidate works in v1.
    // D2/Q8: use validateJWT(false) so an invalid jwt returns a 401 envelope
    // instead of exiting with 403. Set sessionJwt from the body jwt first so
    // validateJWT can decode it (sessionJwt is normally set from the bearer
    // header in the HAXCMS constructor).
    else if (isset($this->params['jwt'])) {
      $bodyJwt = is_string($this->params['jwt']) ? trim($this->params['jwt']) : '';
      if ($bodyJwt !== '') {
        $GLOBALS['HAXCMS']->sessionJwt = $bodyJwt;
      }
      $valid = $GLOBALS['HAXCMS']->validateJWT(false);
      if ($valid) {
        // Security (SEC-SESSION): reissue under the token's own user as
        // written (it passed validateUser); the machine-name form is not a
        // user name and would be refused on the next request
        $tokenUser = method_exists($GLOBALS['HAXCMS'], 'getAuthenticatedUserName')
          ? $GLOBALS['HAXCMS']->getAuthenticatedUserName(TRUE)
          : null;
        if (!is_string($tokenUser) || $tokenUser === '') {
          $tokenUser = $GLOBALS['HAXCMS']->getActiveUserName();
        }
        return array(
          "status" => 200,
          "jwt" => $GLOBALS['HAXCMS']->getJWT($tokenUser),
        );
      }
      return array(
        '__failed' => array(
          'status' => 401,
          'message' => 'Invalid token',
        )
      );
    }
    else {
      // D2/Q8: login required returns 401 (not 403) per spec.
      return array(
        '__failed' => array(
          'status' => 401,
          'message' => 'Login is required',
        )
      );
    }
  }
}
