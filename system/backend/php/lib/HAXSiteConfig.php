<?php
include_once dirname(__FILE__) . '/siteRoutes/SiteApiRouter.php';
include_once dirname(__FILE__) . '/ConsentFrames.php';
include_once dirname(__FILE__) . '/plugins/HAXCMSPluginRender.php';
// HAXSiteConfig
// this is a bridge between HAXcms, HAXsite and page rendering in index.php
class HAXSiteConfig {

  public $site;     // site object based on current content
  public $page;     // Page object based on current location
  public $color;    // color, leveraged for a primary site color to use in loading / accents
  public $name;     // name of the site
  public $pageNotFound = false; // request resolved to shell but not a known page
  public $pageUnpublished = false; // the shell answers without a page: it is not published, or the front end draws the address itself
  public $scriptNonce = ''; // per-request CSP nonce once startScriptPolicy() ran
  private $frontEndRoute = false; // search, tags: an address the front end draws itself, with no page behind it
  private $pluginRender = null; // the plugins' render stages for this page, when any plugin is on (startPluginRender)
  private $pluginBufferLevel = 0;

  // Security (SEC-HEADERS): the ONE pattern used both to stamp the
  // per-request nonce (injectScriptNonce) and to pre-mark page-content
  // scripts (neutralizeUntrustedScriptNonces), as in haxcms-nodejs
  // INLINE_SCRIPT_OPEN_TAG_PATTERN.
  const INLINE_SCRIPT_OPEN_TAG_PATTERN = '/<script((?:\s[^>]*)?)>/i';
  // Security (SEC-HEADERS): the YouTube IFrame API's own inline script, the
  // same hash haxcms-nodejs allowlists.
  const YOUTUBE_INLINE_SCRIPT_HASH = "'sha256-8eohedfRaQoWnH7igD20HvjedM7lPcYbqukJ7DEpMOk='";
  
  public function __construct($site = null) {
    $this->site = $site;
    if (
      isset($this->site) &&
      class_exists('SiteApiRouter') &&
      SiteApiRouter::dispatch($this->site)
    ) {
      exit;
    }
    if (
      isset($this->site) &&
      method_exists($this->site, 'respondWithRequestedPageVariant') &&
      $this->site->respondWithRequestedPageVariant()
    ) {
      exit;
    }
    self::sendSitePageSecurityHeaders();
    $this->page = $this->site->loadNodeByLocation();
    if (
      isset($this->site) &&
      isset($this->site->lastPathLookupMiss) &&
      $this->site->lastPathLookupMiss &&
      method_exists($this->site, 'isInternalRouteRequest') &&
      $this->site->isInternalRouteRequest()
    ) {
      // search, tags and the other addresses the front end draws itself: the
      // shell with no page, answered 200 and kept out of search results
      $this->pageUnpublished = true;
      $this->frontEndRoute = true;
      $this->page = null;
    } elseif (
      isset($this->site) &&
      isset($this->site->lastPathLookupMiss) &&
      $this->site->lastPathLookupMiss
    ) {
      $this->pageNotFound = true;
      http_response_code(404);
    }
    // Security: the shell is served without a login, so it follows the
    // anonymous rule of the site API: an unpublished page gives nothing about
    // itself here (no body, title, description or alternate formats). The
    // shell still answers 200 so an editor reloading the page gets the app,
    // which loads the page once they are signed in.
    // Mirrors haxcms-nodejs tryServePageVariantRequest.
    if (
      !$this->pageNotFound &&
      !$this->pageUnpublished &&
      isset($this->site) &&
      method_exists($this->site, 'isPagePublished') &&
      !$this->site->isPagePublished($this->page)
    ) {
      $this->pageUnpublished = true;
      $this->page = null;
    }
    if (
      isset($this->site) &&
      method_exists($this->site, 'sendPageAlternateHeaders')
    ) {
      $this->site->sendPageAlternateHeaders($this->page);
    }
    // Security (SEC-SANITIZE): these values come from site.json (possibly imported /
    // cloned without passing save-time filters) and are printed raw by
    // index.php inside <style>, an attribute and <h1>. Encode at output.
    $cssVariable = isset($this->site->manifest->metadata->theme->variables->cssVariable) ? (string) $this->site->manifest->metadata->theme->variables->cssVariable : '';
    $this->color = self::safeCssColor($cssVariable);
    $this->name = htmlspecialchars((string) $this->site->name, ENT_QUOTES, 'UTF-8');
    $this->startPluginRender();
  }
  /**
   * The plugins' render hooks for this page view (https://github.com/haxtheweb/haxcms-plugins spec/06): with no
   * plugin enabled nothing runs and the page is printed exactly as before. Otherwise render.before runs now (a
   * plugin may answer with a finished document), the head, content and body stages run on the page content
   * getPageContent() prints, and once index.php has printed the shell the plugins' head and body additions are put
   * in and render.after runs. A page miss or an unpublished page gets no plugin output. On an address the front end
   * draws itself (search, tags) the hooks run with no page (subject page null), so an announcement or the site's own
   * CSS is there too. Mirrors haxcms-nodejs
   * renderDynamicSiteIndexResponse.
   */
  private function startPluginRender() {
    $drawn = !$this->pageNotFound && (($this->page && !$this->pageUnpublished) || $this->frontEndRoute);
    if (!$drawn || !class_exists('HAXCMSPluginRender')) {
      return;
    }
    // the page is read here only when a plugin is on; otherwise getPageContent() reads it once, as before
    $site = $this->site;
    $page = $this->page;
    $content = function () use ($site, $page) {
      return $page ? ConsentFrames::holdBack($site->getPageContent($page)) : '';
    };
    $started = HAXCMSPluginRender::start($this->site, $this->page, $content, 'dynamic', HAXCMSPluginRender::pageViewUser(), $this->frontEndRoute);
    if (!$started) {
      return;
    }
    if (isset($started['respond'])) {
      // a page standing in for the real one for a while (haxcms-plugins spec/06)
      if (($started['status'] ?? 200) === 503 && !headers_sent()) {
        http_response_code(503);
        header('Retry-After: 3600');
      }
      print $started['respond'];
      exit;
    }
    $this->pluginRender = $started;
    ob_start();
    $this->pluginBufferLevel = ob_get_level();
    register_shutdown_function(array($this, 'finishPluginRender'));
  }
  /**
   * Runs after index.php has printed the shell (a shutdown function, so plugin code never runs inside an output
   * handler): splices what the plugins added, runs render.after, then stamps the script nonce when the script
   * policy is on, so a plugin's inline loader carries it as core's own scripts do.
   */
  public function finishPluginRender() {
    if (!$this->pluginRender || ob_get_level() < $this->pluginBufferLevel) {
      return;
    }
    while (ob_get_level() > $this->pluginBufferLevel) {
      ob_end_flush();
    }
    $html = (string) ob_get_clean();
    $started = $this->pluginRender;
    $this->pluginRender = null;
    $html = HAXCMSPluginRender::finish($started, $html);
    if ($this->scriptNonce !== '') {
      $html = self::injectScriptNonce($html, $this->scriptNonce);
    }
    print $html;
  }
  /**
   * Security: response headers for a rendered site page (index.php shell).
   * HAX sites are built to be embedded: Canvas and other LMS / portal
   * tools iframe published material routinely. So site pages send NO
   * frame-ancestors restriction by default; an operator who needs one sets
   * config->security->frameAncestors (array of CSP sources, e.g.
   * ["'self'", "https://*.instructure.com"]) and exactly that list is sent.
   * The dashboard (root index.php) is the only thing that stays at 'none'.
   * Referrer-Policy keeps full URLs (which can carry page slugs and query
   * state) inside the origin. Both only emit when nothing has been sent
   * yet, and never clobber a header the hosting config already set.
   * Mirrors haxcms-nodejs (same config key, same default).
   */
  public static function sendSitePageSecurityHeaders() {
    if (headers_sent()) {
      return;
    }
    $sent = array();
    foreach (headers_list() as $existing) {
      $sent[] = strtolower(trim((string) strstr($existing, ':', true)));
    }
    $frameAncestors = self::configuredFrameAncestors();
    if (!in_array('content-security-policy', $sent, true) && count($frameAncestors) > 0) {
      header("Content-Security-Policy: frame-ancestors " . implode(' ', $frameAncestors));
    }
    if (!in_array('referrer-policy', $sent, true)) {
      header('Referrer-Policy: strict-origin-when-cross-origin');
    }
  }
  /**
   * Security (SEC-HEADERS): script policy for a rendered site page. Inline
   * scripts run only with this response's nonce, so a javascript: URL, an
   * inline on* handler or an injected <script> in page content never runs.
   * Script files still load from this origin and from any http(s) host:
   * a PHP site loads its build from the configured CDN and elements load
   * their libraries from others, so where scripts come from is not narrowed
   * here (haxcms-nodejs serves its own build and lists 'self'). 'unsafe-eval'
   * and the YouTube hash are the same documented exceptions haxcms-nodejs
   * makes. Only script-src, object-src and base-uri are set: authored http
   * links, images, media and frames keep working.
   */
  public static function scriptPolicy($nonce) {
    return "script-src 'self' 'unsafe-eval' 'wasm-unsafe-eval' https: http: " .
      self::YOUTUBE_INLINE_SCRIPT_HASH . " 'nonce-" . $nonce . "'; " .
      "object-src 'none'; base-uri 'self'";
  }
  /**
   * Security (SEC-HEADERS): send the script policy with a fresh nonce and
   * stamp that nonce on the shell's own inline scripts as the page is
   * printed. Called by the site index.php that carries the matching markup,
   * so a site whose index.php predates it is served as before until its
   * managed files are rebuilt. The policy is added beside any CSP the
   * hosting config or sendSitePageSecurityHeaders() already sent (browsers
   * enforce every policy), never in place of one.
   */
  public function startScriptPolicy() {
    if (headers_sent() || $this->scriptNonce !== '') {
      return;
    }
    $this->scriptNonce = base64_encode(random_bytes(16));
    header('Content-Security-Policy: ' . self::scriptPolicy($this->scriptNonce), false);
    $nonce = $this->scriptNonce;
    // with plugins rendering, finishPluginRender stamps the nonce after the plugins' additions are in
    if ($this->pluginRender) {
      return;
    }
    ob_start(function ($html) use ($nonce) {
      return self::injectScriptNonce($html, $nonce);
    });
  }
  /**
   * Security (SEC-HEADERS): page content gets nonce="" on every script open
   * tag before it is printed into the shell, so injectScriptNonce never
   * stamps a script that came from a page (legacy content, git-synced
   * files). Same rule as haxcms-nodejs neutralizeUntrustedScriptNonces.
   */
  public static function neutralizeUntrustedScriptNonces($html) {
    return preg_replace_callback(self::INLINE_SCRIPT_OPEN_TAG_PATTERN, function ($m) {
      $attrs = $m[1];
      if (preg_match('/\snonce\s*=/i', $attrs)) {
        return $m[0];
      }
      return '<script' . $attrs . ' nonce="">';
    }, (string) $html);
  }
  /**
   * Security (SEC-HEADERS): stamp nonce="<n>" on inline <script> tags that
   * have no nonce and no src, and expose the nonce in
   * <meta name="csp-nonce"> at the top of <head> for scripts the front end
   * creates at runtime. Same behavior as haxcms-nodejs injectNonce.
   */
  public static function injectScriptNonce($html, $nonce) {
    $nonce = trim((string) $nonce);
    $output = (string) $html;
    if ($nonce === '') {
      return $output;
    }
    $output = preg_replace_callback(self::INLINE_SCRIPT_OPEN_TAG_PATTERN, function ($m) use ($nonce) {
      $attrs = $m[1];
      if (preg_match('/\snonce\s*=/i', $attrs) || preg_match('/\ssrc\s*=/i', $attrs)) {
        return $m[0];
      }
      return '<script' . $attrs . ' nonce="' . $nonce . '">';
    }, $output);
    $meta = '<meta name="csp-nonce" content="' . $nonce . '">';
    $headEnd = stripos($output, '</head>');
    $headRegion = $headEnd === false ? $output : substr($output, 0, $headEnd);
    if (strpos($headRegion, 'name="csp-nonce"') === false) {
      if (preg_match('/<head([^>]*)>/i', $output)) {
        $output = preg_replace_callback('/<head([^>]*)>/i', function ($m) use ($meta) {
          return '<head' . $m[1] . '>' . $meta;
        }, $output, 1);
      }
      else {
        $output = $meta . $output;
      }
    }
    return $output;
  }
  /**
   * config->security->frameAncestors as a clean list of CSP source
   * expressions, or an empty array (the default: embeddable anywhere).
   * Only [A-Za-z0-9.:*'/_-] survive so a config value can never inject a
   * second directive or break the header.
   */
  public static function configuredFrameAncestors() {
    $out = array();
    if (
      isset($GLOBALS['HAXCMS']) &&
      isset($GLOBALS['HAXCMS']->config->security->frameAncestors)
    ) {
      $raw = $GLOBALS['HAXCMS']->config->security->frameAncestors;
      if (is_string($raw)) {
        $raw = preg_split('/\s+/', trim($raw));
      }
      if (is_array($raw)) {
        foreach ($raw as $entry) {
          $entry = trim((string) $entry);
          if ($entry !== '' && preg_match("/^[A-Za-z0-9.:*'\/_-]+$/", $entry)) {
            $out[] = $entry;
          }
        }
      }
    }
    return $out;
  }
  /**
   * Security (SEC-SANITIZE): only a bare CSS custom-property name may be wrapped in
   * var(); anything else (e.g. a value that closes the style block) falls
   * back to the default accent color.
   */
  public static function safeCssColor($cssVariable) {
    if (is_string($cssVariable) && preg_match('/^--[A-Za-z0-9_-]+$/', $cssVariable) === 1) {
      return 'var(' . $cssVariable . ', #FF2222)';
    }
    return '#FF2222';
  }
  public function getLanguage() {
    // Security (SEC-SANITIZE): printed into <html lang="...">.
    return htmlspecialchars((string) $this->site->getLanguage(), ENT_QUOTES, 'UTF-8');
  }
  public function getBaseTag() {
    return $this->site->getBaseTag();
  }
  public function getSiteMetadata($page = null) {
    $metadata = $this->site->getSiteMetadata($page);
    // a page miss answers 404 with the site shell, and an unpublished page
    // answers the shell without the page; keep both out of search results. Private sites already send "none"; only the public value
    // changes, and any noai directives after it are kept.
    if ($this->pageNotFound || $this->pageUnpublished) {
      $metadata = str_replace(
        '<meta name="robots" content="index, follow',
        '<meta name="robots" content="noindex, follow',
        $metadata
      );
    }
    return $metadata;
  }
  public function getServiceWorkerScript($basePath = null, $ignoreDevMode = FALSE, $addSW = TRUE) {
    return $this->site->getServiceWorkerScript(null, FALSE, $this->getServiceWorkerStatus());
  }
  public function getServiceWorkerStatus() {
    return $this->site->getServiceWorkerStatus();
  }
  public function getSitePageAttributes() {
    return $this->site->getSitePageAttributes();
  }
  public function cacheBusterHash() {
    return $GLOBALS['HAXCMS']->cacheBusterHash();
  }
  /**
   * The page's HTML for the shell (index.php prints it into
   * haxcms-site-builder). Frames that would load another site wait for the
   * visitor's consent (ConsentFrames); the stored content is unchanged.
   */
  public function getPageContent($page = null) {
    // the page this view renders comes with what the plugins' content stages made of it
    if ($this->pluginRender && $page === $this->page) {
      $content = $this->pluginRender['content'];
    }
    else {
      $content = ConsentFrames::holdBack($this->site->getPageContent($page));
    }
    if ($this->scriptNonce !== '') {
      $content = self::neutralizeUntrustedScriptNonces($content);
    }
    return $content;
  }
  public function isPageNotFound() {
    return $this->pageNotFound;
  }
  public function getPageMissShellMarkup() {
    return '<style>
  .haxcms-page-miss {
    min-height: 60vh;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    gap: 12px;
    padding: 24px;
    font-family: "Press Start 2P", "Courier New", monospace;
  }
  .haxcms-page-miss__fire {
    font-size: 64px;
    line-height: 1;
    margin: 0;
  }
  .haxcms-page-miss__pixel {
    margin: 0;
    white-space: pre;
    line-height: 1.1;
    font-size: 16px;
  }
  .haxcms-page-miss__text {
    margin: 0;
    font-size: 15px;
    line-height: 1.4;
  }
</style>
<section class="haxcms-page-miss" role="alert" aria-live="polite">
  <p class="haxcms-page-miss__fire" aria-hidden="true">🔥</p>
  <pre class="haxcms-page-miss__pixel" aria-hidden="true">  ▗▄▖
 ▐█▀█▌
 ▐█▄█▌
  ▜█▛
  ▐▌▐▌</pre>
  <p class="haxcms-page-miss__text">The page miss, it burns!</p>
</section>';
  }
  public function getCDNForDynamic() {
    return $GLOBALS['HAXCMS']->getCDNForDynamic($this->site);
  }
  public function getGaCode() {
    return $this->site->getGaCode();
  }
  public function getGaID() {
    return $this->site->getGaID();
  }
}