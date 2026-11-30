<?php
include_once dirname(__FILE__) . '/siteRoutes/SiteApiRouter.php';
include_once dirname(__FILE__) . '/ConsentFrames.php';
// HAXSiteConfig
// this is a bridge between HAXcms, HAXsite and page rendering in index.php
class HAXSiteConfig {

  public $site;     // site object based on current content
  public $page;     // Page object based on current location
  public $color;    // color, leveraged for a primary site color to use in loading / accents
  public $name;     // name of the site
  public $pageNotFound = false; // request resolved to shell but not a known page
  public $pageUnpublished = false; // request resolved to a page that is not published
  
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
    return ConsentFrames::holdBack($this->site->getPageContent($page));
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