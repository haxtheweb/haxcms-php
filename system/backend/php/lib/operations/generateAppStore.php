<?php
include_once dirname(__FILE__) . '/../APIKeysService.php';
include_once dirname(__FILE__) . '/../HAXCMSMediaSourcePlugins.php';
trait OperationsRouteGenerateAppStore {
  private function generateAppStoreProviderConnectionMap() {
    return array(
      'www.googleapis.com/youtube/v3|search' => 'youtube',
      'api.vimeo.com|videos' => 'vimeo',
      'api.giphy.com|v1/gifs/search' => 'giphy',
      'api.unsplash.com|search/photos' => 'unsplash',
      'api.flickr.com|services/rest' => 'flickr',
      'images-api.nasa.gov|search' => 'nasa',
      'api.sketchfab.com|v3/search' => 'sketchfab',
      'api.dailymotion.com|videos' => 'dailymotion',
      'en.wikipedia.org|w/api.php' => 'wikipedia',
      'ccmixter.org|api/query' => 'ccmixter',
    );
  }

  private function normalizeAppStoreConnectionSegment($value = '') {
    return strtolower(trim(trim((string) $value, '/')));
  }

  private function resolveProviderForAppStoreItem($app, $providerConnectionMap) {
    if (
      !is_object($app) ||
      !isset($app->connection) ||
      !is_object($app->connection) ||
      !isset($app->connection->operations) ||
      !is_object($app->connection->operations) ||
      !isset($app->connection->operations->browse) ||
      !is_object($app->connection->operations->browse)
    ) {
      return '';
    }
    $connectionUrl = $this->normalizeAppStoreConnectionSegment(
      isset($app->connection->url) ? $app->connection->url : ''
    );
    $browseEndPoint = $this->normalizeAppStoreConnectionSegment(
      isset($app->connection->operations->browse->endPoint)
        ? $app->connection->operations->browse->endPoint
        : ''
    );
    $signature = $connectionUrl . '|' . $browseEndPoint;
    if (isset($providerConnectionMap[$signature])) {
      return $providerConnectionMap[$signature];
    }
    return '';
  }

  /**
   * Sources that are plugins and need no key. Their search still goes through
   * this server, as it did when they were in core. A plugin whose source needs
   * a key has its own way to reach the provider. Same in haxcms-nodejs.
   */
  private static $appStorePluginProviders = array('nasa', 'sketchfab', 'dailymotion', 'ccmixter');

  /**
   * The app with its search sent through this server, when it is a known
   * provider (and one of $only, when given); otherwise the app as it is.
   */
  private function brokerAppStoreItem($app, $providerConnectionMap, $siteName, $only = null) {
    // plugin sources arrive as arrays
    $item = is_array($app) ? json_decode((string) json_encode($app)) : $app;
    $provider = $this->resolveProviderForAppStoreItem($item, $providerConnectionMap);
    if ($provider === '' || (is_array($only) && !in_array($provider, $only, true))) {
      return $app;
    }
    $item = clone $item;
    $item->connection = $this->rewriteConnectionToAppStoreBroker($item->connection, $provider, $siteName);
    return $item;
  }

  private function parseAppStoreConnectionQueryParams($urlString = '') {
    $parseTarget = trim((string) $urlString);
    if ($parseTarget === '') {
      return array();
    }
    if (!preg_match('/^[a-z]+:\/\//i', $parseTarget)) {
      $parseTarget = 'https://' . ltrim($parseTarget, '/');
    }
    $parts = parse_url($parseTarget);
    if (!is_array($parts) || !isset($parts['query'])) {
      return array();
    }
    $params = array();
    parse_str($parts['query'], $params);
    return is_array($params) ? $params : array();
  }

  private function mergeAppStoreConnectionData($base = array(), $extra = array()) {
    $merged = array();
    if (is_object($base)) {
      $base = (array) $base;
    }
    if (is_object($extra)) {
      $extra = (array) $extra;
    }
    if (is_array($base)) {
      foreach ($base as $key => $value) {
        $merged[$key] = $value;
      }
    }
    if (is_array($extra)) {
      foreach ($extra as $key => $value) {
        $merged[$key] = $value;
      }
    }
    return $merged;
  }

  private function sanitizeAppStoreBrokerConnectionData($input = array()) {
    if (is_object($input)) {
      $input = (array) $input;
    }
    if (!is_array($input)) {
      return array();
    }
    $blockedAuthParams = array(
      'key' => true,
      'access_token' => true,
      'api_key' => true,
      'client_id' => true,
      'provider' => true,
      'appstore_token' => true,
      'site_token' => true,
      'siteToken' => true,
      'siteName' => true,
    );
    $sanitized = array();
    foreach ($input as $key => $value) {
      if (isset($blockedAuthParams[$key])) {
        continue;
      }
      $sanitized[$key] = $value;
    }
    return $sanitized;
  }

  private function rewriteConnectionToAppStoreBroker($connection, $provider, $siteName) {
    $queryParams = $this->parseAppStoreConnectionQueryParams(
      isset($connection->url) ? $connection->url : ''
    );
    $existingData = array();
    if (isset($connection->data)) {
      if (is_array($connection->data)) {
        $existingData = $connection->data;
      }
      else if (is_object($connection->data)) {
        $existingData = (array) $connection->data;
      }
    }
    $mergedData = $this->sanitizeAppStoreBrokerConnectionData(
      $this->mergeAppStoreConnectionData($queryParams, $existingData)
    );
    $rewritten = clone $connection;
    $rewritten->protocol = $GLOBALS['HAXCMS']->protocol;
    $normalizedDomain = rtrim((string) $GLOBALS['HAXCMS']->domain, '/');
    $normalizedBasePath = trim((string) $GLOBALS['HAXCMS']->basePath, '/');
    if ($normalizedBasePath !== '') {
      $rewritten->url = $normalizedDomain . '/' . $normalizedBasePath;
    }
    else {
      $rewritten->url = $normalizedDomain;
    }
    $rewrittenHeaders = array();
    if (isset($rewritten->headers)) {
      if (is_object($rewritten->headers)) {
        $rewrittenHeaders = (array) $rewritten->headers;
      }
      else if (is_array($rewritten->headers)) {
        $rewrittenHeaders = $rewritten->headers;
      }
    }
    $siteToken = isset($this->params['site_token'])
      ? trim((string) $this->params['site_token'])
      : '';
    if ($siteToken !== '') {
      if (
        !isset($rewrittenHeaders['X-HAXCMS-Site-Token']) &&
        !isset($rewrittenHeaders['x-haxcms-site-token'])
      ) {
        $rewrittenHeaders['X-HAXCMS-Site-Token'] = $siteToken;
      }
    }
    $rewritten->headers = (object) $rewrittenHeaders;
    $rewritten->data = (object) $mergedData;
    if (!isset($rewritten->operations) || !is_object($rewritten->operations)) {
      $rewritten->operations = new stdClass();
    }
    if (
      !isset($rewritten->operations->browse) ||
      !is_object($rewritten->operations->browse)
    ) {
      $rewritten->operations->browse = new stdClass();
    }
    if (
      !isset($rewritten->operations->browse->method) ||
      trim((string) $rewritten->operations->browse->method) === ''
    ) {
      $rewritten->operations->browse->method = 'GET';
    }
    $rewritten->operations->browse->endPoint =
      $GLOBALS['HAXCMS']->systemRequestBase .
      '/v1/integrations/app-store/providers/' .
      rawurlencode($provider) .
      '/search';
    return $rewritten;
  }

  public function generateAppStore() {
    $siteName = '';
    if (
      isset($this->params['site']) &&
      is_array($this->params['site']) &&
      isset($this->params['site']['name'])
    ) {
      $siteName = $this->params['site']['name'];
    }
    else if (isset($this->params['siteName'])) {
      $siteName = $this->params['siteName'];
    }
    $tokenUser = method_exists($GLOBALS['HAXCMS'], 'getRequestTokenUserName')
      ? $GLOBALS['HAXCMS']->getRequestTokenUserName()
      : $GLOBALS['HAXCMS']->getActiveUserName();
    if (
      isset($this->params['site_token']) &&
      $siteName !== '' &&
      $GLOBALS['HAXCMS']->validateRequestToken(
        $this->params['site_token'],
        $tokenUser . ':' . $siteName
      )
    ) {
      $haxService = new HAXAppStoreService();
      // the sources that need a key are plugins (haxtheweb/issues#3567); core
      // offers one only where its plugin cannot (lib/HAXCMSMediaSourcePlugins.php)
      $coreSources = HAXCMSMediaSourcePlugins::moveSavedKeys($GLOBALS['HAXCMS']);
      $effectiveAPIKeys = HAXCMSAPIKeysService::readEffectiveAPIKeys($GLOBALS['HAXCMS']);
      $baseApps = $haxService->baseSupportedApps();
      $loadKeys = array();
      foreach ($baseApps as $key => $app) {
        if (
          in_array($key, HAXCMSMediaSourcePlugins::SOURCES, true) &&
          !in_array($key, $coreSources, true)
        ) {
          continue;
        }
        if (
          isset($effectiveAPIKeys[$key]) &&
          trim((string) $effectiveAPIKeys[$key]) !== ''
        ) {
          $loadKeys[$key] = trim((string) $effectiveAPIKeys[$key]);
        }
      }
      $appStore = $haxService->loadBaseAppStore($loadKeys);
      $providerConnectionMap = $this->generateAppStoreProviderConnectionMap();
      $rewrittenApps = array();
      foreach ($appStore as $app) {
        $rewrittenApps[] = $this->brokerAppStoreItem($app, $providerConnectionMap, $siteName);
      }
      $appStore = $rewrittenApps;
      $tmp = json_decode(
        $GLOBALS['HAXCMS']->siteConnectionJSON(
          $this->params['site_token'],
          $siteName
        )
      );
      array_push($appStore, $tmp);
      // templates (stax) come from config only; HAX ships none built in
      if (
          isset($GLOBALS['HAXCMS']->config->appStore->stax) &&
          is_array($GLOBALS['HAXCMS']->config->appStore->stax)
      ) {
          $staxList = $GLOBALS['HAXCMS']->config->appStore->stax;
      } else {
          $staxList = array();
      }
      if (isset($GLOBALS['HAXCMS']->config->appStore->autoloader)) {
          $autoloaderList = $GLOBALS['HAXCMS']->config->appStore->autoloader;
      } else {
          $autoloaderList = json_decode('
        [
          "lesson-overview",
          "lesson-highlight",
          "video-player",
          "meme-maker",
          "lrn-aside",
          "grid-plate",
          "magazine-cover",
          "image-compare-slider",
          "license-element",
          "self-check",
          "multiple-choice",
          "oer-schema",
          "hero-banner",
          "task-list",
          "lrn-table",
          "media-image",
          "lrndesign-blockquote",
          "a11y-gif-player",
          "wikipedia-query",
          "lrn-vocab",
          "full-width-image",
          "person-testimonial",
          "citation-element",
          "stop-note",
          "learning-component",
          "mark-the-words",
          "twitter-embed",
          "spotify-embed",
          "place-holder",
          "lrn-math",
          "q-r",
          "lrndesign-gallery",
          "lrndesign-timeline"
        ]
        ');
      }
      // haxtheweb/issues#2818: the blocks chosen under System settings, or
      // config.json's autoloader when nothing was chosen
      // (lib/HAXCMSBlockSettings.php)
      include_once __DIR__ . '/../HAXCMSBlockSettings.php';
      if (HAXCMSBlockSettings::readEnabledBlocks($GLOBALS['HAXCMS']) !== null) {
        $autoloaderList = HAXCMSBlockSettings::editorAutoloader($GLOBALS['HAXCMS']);
      }
      // what the site's enabled plugins add (haxcms-plugins spec/07 8.3): blocks, apps and stax after core's own.
      // A plugin's blocks are on while the plugin is; the block chooser lists core blocks only
      include_once dirname(__FILE__) . '/../plugins/HAXCMSPluginFrontEnd.php';
      $fe = HAXCMSPluginFrontEnd::frontEndFor(
        $GLOBALS['HAXCMS'],
        $GLOBALS['HAXCMS']->loadSite($siteName),
        array('siteToken' => (string) $this->params['site_token'])
      );
      foreach ((array) ($fe['apps'] ?? array()) as $i => $app) {
        $fe['apps'][$i] = $this->brokerAppStoreItem(
          $app,
          $providerConnectionMap,
          $siteName,
          self::$appStorePluginProviders
        );
      }
      return HAXCMSPluginFrontEnd::mergeAppStore(
        array(
          'status' => 200,
          'apps' => $appStore,
          'stax' => $staxList,
          'autoloader' => $autoloaderList
        ),
        $fe
      );
    }
    return array(
      '__failed' => array(
        'status' => 403,
        'message' => array(
          'status' => 403,
          'data' => array('message' => 'invalid request token'),
        ),
      ),
    );
  }
}
