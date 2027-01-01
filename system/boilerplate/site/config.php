<?php
/**
 * This includes a fallback mechanism for deciphering where the root of the site
 * is located. If placed in a HAXcms deployment (assumed multi-site) then
 * it first looks for this location 2 levels below the site.
 * 
 * HAXiam (SaaS HAXcms) also has this structure and will discover where it is
 * and bootstrap appropriately. To pull in all local (HAXcms) and global (HAXiam)
 * configuration so that the user is appropriately delivered the site AND potential
 * authoring experience via wiring required to do so in AppStore specification.
 * 
 * In the event we are on a PHP based host that DOES NOT have HAXcms we are
 * running as a "single site" context. In this mode the HAXsite needs to be able to
 * bootstrap appropriately but with a dramatically trimmed down version of the
 * platform as they cannot log into just a single site for authoring. This
 * dection file accounts for HAXiam, HAXcms, Docker methods as well as the
 * provided single file fall back to operate stand alone.
 * 
 * When not in "single site" context, HAXcms/HAXiam will supply the HAXSiteConfig
 * global variables and classed object. When in Single Site, this classed
 * object can be found below. Modification of this is not recommended however,
 * everything required to get a HAXsite to bootstrap is included in this file
 * and can be modified in "single site" context to do whatever you desire to
 * customize the site's output along with modification of index.php for where
 * things are rendered.
 */
$bootstrapPath = "/../..";
// see if we are in docker, tweak path
if (file_exists("/.dockerenv") && __DIR__ == "/var/www/html") {
  $GLOBALS["HAXcmsInDocker"] = true;
  $bootstrapPath = "";
}
// look for a local / larger copy of HAXcms in multi-site mode
if (file_exists(__DIR__ . $bootstrapPath . '/system/backend/php/bootstrapHAX.php')) {
  include_once __DIR__ . $bootstrapPath . '/system/backend/php/bootstrapHAX.php';
  include_once __DIR__ . $bootstrapPath . '/system/backend/php/lib/HAXSiteConfig.php';
  // guard: under HAXiam an unresolved user leaves configDirectory unset, which
  // would turn this into include_once('/config.php') and emit PHP warnings
  if (
    isset($GLOBALS['HAXCMS']->configDirectory) &&
    is_string($GLOBALS['HAXCMS']->configDirectory) &&
    $GLOBALS['HAXCMS']->configDirectory !== '' &&
    file_exists($GLOBALS['HAXCMS']->configDirectory . '/config.php')
  ) {
    include_once $GLOBALS['HAXCMS']->configDirectory . '/config.php';
  }
  $site = $HAXCMS->loadSite(basename(__DIR__));
  $page = $site->loadNodeByLocation();
  $HAXSiteConfig = new HAXSiteConfig($site);
  // a new site has no color of its own yet; HAXSiteConfig has the fallback
  $color = $HAXSiteConfig->color;
}
// local slim config loader off of site.json
// Without a global HAXcms instance this implies the above did not autoload one
// and that we are operating in HAXsite "single site" context and must supply
// all our configuration below to power the page.
// this only runs if broken off from a larger deploy that hosts a PHP env
if (!isset($GLOBALS['HAXCMS'])) {
  /**
   * A slim version of HAXcms that is just config driven off site.json
   */
  define("HAXCMS_FALLBACK_HEX", "#3f51b5");
  // standalone copy of system/backend/php/lib/Licenses.php (single site mode
  // may not have the system tree available); keep in sync
  /**
   * HAXCMSLicenses - single source of truth for the license list HAXcms offers.
   * Grouped as Creative Commons, Public domain and Software. Mirrors the
   * canonical list shared with the Node.js backend and the web components
   * client; keep all three in sync.
   */
  if (!class_exists('HAXCMSLicenses')) {
      class HAXCMSLicenses
      {
          // BEGIN GENERATED: licenses
          public static function groups()
          {
              return array(
                  'creative-commons' => 'Creative Commons',
                  'public-domain' => 'Public domain',
                  'software' => 'Software',
                  'copyright' => 'Copyright',
              );
          }

          public static function entries()
          {
              return array(
                  array('code' => 'by', 'group' => 'creative-commons', 'name' => 'Attribution', 'link' => 'https://creativecommons.org/licenses/by/4.0/', 'image' => 'https://i.creativecommons.org/l/by/4.0/88x31.png'),
                  array('code' => 'by-sa', 'group' => 'creative-commons', 'name' => 'Attribution-ShareAlike', 'link' => 'https://creativecommons.org/licenses/by-sa/4.0/', 'image' => 'https://i.creativecommons.org/l/by-sa/4.0/88x31.png'),
                  array('code' => 'by-nd', 'group' => 'creative-commons', 'name' => 'Attribution-NoDerivatives', 'link' => 'https://creativecommons.org/licenses/by-nd/4.0/', 'image' => 'https://i.creativecommons.org/l/by-nd/4.0/88x31.png'),
                  array('code' => 'by-nc', 'group' => 'creative-commons', 'name' => 'Attribution-NonCommercial', 'link' => 'https://creativecommons.org/licenses/by-nc/4.0/', 'image' => 'https://i.creativecommons.org/l/by-nc/4.0/88x31.png'),
                  array('code' => 'by-nc-sa', 'group' => 'creative-commons', 'name' => 'Attribution-NonCommercial-ShareAlike', 'link' => 'https://creativecommons.org/licenses/by-nc-sa/4.0/', 'image' => 'https://i.creativecommons.org/l/by-nc-sa/4.0/88x31.png'),
                  array('code' => 'by-nc-nd', 'group' => 'creative-commons', 'name' => 'Attribution-NonCommercial-NoDerivatives', 'link' => 'https://creativecommons.org/licenses/by-nc-nd/4.0/', 'image' => 'https://i.creativecommons.org/l/by-nc-nd/4.0/88x31.png'),
                  array('code' => 'cc0', 'group' => 'public-domain', 'name' => 'CC0 1.0 Universal', 'link' => 'https://creativecommons.org/publicdomain/zero/1.0/', 'image' => 'https://licensebuttons.net/p/zero/1.0/88x31.png'),
                  array('code' => 'pdm', 'group' => 'public-domain', 'name' => 'Public Domain Mark 1.0', 'link' => 'https://creativecommons.org/publicdomain/mark/1.0/', 'image' => 'https://licensebuttons.net/p/mark/1.0/88x31.png'),
                  array('code' => 'mit', 'group' => 'software', 'name' => 'MIT License', 'link' => 'https://opensource.org/license/mit', 'image' => ''),
                  array('code' => 'apache-2.0', 'group' => 'software', 'name' => 'Apache License 2.0', 'link' => 'https://www.apache.org/licenses/LICENSE-2.0', 'image' => ''),
                  array('code' => 'bsd-2-clause', 'group' => 'software', 'name' => 'BSD 2-Clause License', 'link' => 'https://opensource.org/license/bsd-2-clause', 'image' => ''),
                  array('code' => 'bsd-3-clause', 'group' => 'software', 'name' => 'BSD 3-Clause License', 'link' => 'https://opensource.org/license/bsd-3-clause', 'image' => ''),
                  array('code' => 'isc', 'group' => 'software', 'name' => 'ISC License', 'link' => 'https://opensource.org/license/isc-license-txt', 'image' => ''),
                  array('code' => 'mpl-2.0', 'group' => 'software', 'name' => 'Mozilla Public License 2.0', 'link' => 'https://www.mozilla.org/MPL/2.0/', 'image' => ''),
                  array('code' => 'gpl-2.0', 'group' => 'software', 'name' => 'GNU General Public License v2.0', 'link' => 'https://www.gnu.org/licenses/old-licenses/gpl-2.0.html', 'image' => ''),
                  array('code' => 'gpl-3.0', 'group' => 'software', 'name' => 'GNU General Public License v3.0', 'link' => 'https://www.gnu.org/licenses/gpl-3.0.html', 'image' => ''),
                  array('code' => 'lgpl-3.0', 'group' => 'software', 'name' => 'GNU Lesser General Public License v3.0', 'link' => 'https://www.gnu.org/licenses/lgpl-3.0.html', 'image' => ''),
                  array('code' => 'agpl-3.0', 'group' => 'software', 'name' => 'GNU Affero General Public License v3.0', 'link' => 'https://www.gnu.org/licenses/agpl-3.0.html', 'image' => ''),
                  array('code' => 'unlicense', 'group' => 'software', 'name' => 'The Unlicense', 'link' => 'https://unlicense.org/', 'image' => ''),
                  array('code' => 'all-rights-reserved', 'group' => 'copyright', 'name' => 'All rights reserved', 'link' => 'https://en.wikipedia.org/wiki/All_rights_reserved', 'image' => ''),
              );
          }
          // END GENERATED: licenses

          /**
           * code => array(name, link, image, group). The name carries the
           * group label as a prefix, e.g. "Software: MIT License".
           * Key order is spec order.
           */
          public static function all()
          {
              $groups = self::groups();
              $list = array();
              foreach (self::entries() as $entry) {
                  $list[$entry['code']] = array(
                      'name' => $groups[$entry['group']] . ': ' . $entry['name'],
                      'link' => $entry['link'],
                      'image' => $entry['image'],
                      'group' => $entry['group'],
                  );
              }
              return $list;
          }

          /**
           * 'select' => code => display name; anything else => full map.
           */
          public static function getLicenseData($type = 'select')
          {
              $list = self::all();
              if ($type == 'select') {
                  $data = array();
                  foreach ($list as $key => $item) {
                      $data[$key] = $item['name'];
                  }
                  return $data;
              }
              return $list;
          }

          /**
           * Normalize a user / importer supplied license value to a code.
           * @param mixed $rawValue string such as "by-sa", "GPL-3.0-only" or a
           *   creativecommons.org/licenses/... URL
           * @param array|null $supported codes allowed (defaults to all)
           * @return string|null license code or null when not recognized
           */
          public static function normalize($rawValue, $supported = null)
          {
              if (!is_string($rawValue)) {
                  return null;
              }
              if (!is_array($supported)) {
                  $supported = array_keys(self::all());
              }
              $value = strtolower(trim(str_replace('_', '-', $rawValue)));
              if ($value === '') {
                  return null;
              }
              // SPDX style suffixes: GPL-3.0-only, GPL-3.0-or-later
              $value = preg_replace('/-(only|or-later)$/', '', $value);
              if ($value === '') {
                  return null;
              }
              if (in_array($value, $supported, true)) {
                  return $value;
              }
              // longest code first so cc-by-nc-sa-4.0 is not claimed by "by"
              $codes = array_values($supported);
              usort($codes, function ($a, $b) {
                  return strlen($b) - strlen($a);
              });
              foreach ($codes as $code) {
                  if (
                      strpos($value, '/licenses/' . $code) !== false ||
                      strpos($value, 'cc ' . $code) !== false ||
                      strpos($value, 'cc-' . $code) !== false ||
                      strpos($value, 'cc:' . $code) !== false
                  ) {
                      return $code;
                  }
              }
              return null;
          }
      }
  }
  class HAXSiteConfig {
    public function __construct($basePath = NULL, $location = "./site.json") {
      $this->basePath = $basePath;
      if ($this->basePath === NULL) {
        $this->basePath = $this->getSiteBasePath();
      }
      $this->cdn = './';
      $this->developerMode = FALSE;
      $this->developerModeAdminOnly = FALSE;
      $this->sitesDirectory = 'sites';
      $this->color = "blue";
      $this->manifest = new stdClass();
      $this->manifest->items = array();
      // ensure we have site.json to load config from
      if (file_exists($location)) {
        $this->file = $location;
        $fileData = json_decode(file_get_contents($location));
        $vars = get_object_vars($fileData);
        foreach ($vars as $key => $var) {
            if ($key != 'items') {
                $this->manifest->{$key} = $var;
            }
        }
        // also ensures data matches only what is supported
        if (isset($vars['items'])) {
            foreach ($vars['items'] as $key => $item) {
                $newItem = new stdClass();
                $newItem->id = $item->id;
                $newItem->indent = $item->indent;
                $newItem->location = $item->location;
                $newItem->slug = (isset($item->slug) ? $item->slug : str_replace('pages/', '', str_replace('/index.html','', $item->location)));
                $newItem->order = $item->order;
                $newItem->parent = $item->parent;
                $newItem->title = $item->title;
                $newItem->description = $item->description;
                // metadata can be anything so whatever
                $newItem->metadata = $item->metadata;
                $this->manifest->items[$key] = $newItem;
            }
        }
        $this->page = $this->loadNodeByLocation();
        // an unknown slug is a real 404, same as multi-site (lib/HAXSiteConfig.php)
        if ($this->pageNotFound && !headers_sent()) {
          // unless a page used to have this address (haxtheweb/issues#3580)
          $moved = $this->redirectFor($this->getRequestedPagePath());
          if ($moved !== '') {
            header('Cache-Control: no-cache');
            header('Location: ' . $moved, TRUE, 301);
            exit;
          }
          http_response_code(404);
        }
        // Security (SEC-SANITIZE): site.json may come from an untrusted import, so every
        // manifest-derived value printed by index.php is encoded for its
        // context, matching lib/HAXSiteConfig.php in multi-site mode.
        if (isset($this->manifest->metadata->theme->variables->cssVariable)) {
          $this->color = self::safeCssColor((string) $this->manifest->metadata->theme->variables->cssVariable);
        }
        $this->name = htmlspecialchars((string) $this->manifest->metadata->site->name, ENT_QUOTES, 'UTF-8');
      }
    }
    /**
     * Security (SEC-SANITIZE): only a bare CSS custom-property name may be wrapped in
     * var(); anything else (e.g. a value that closes the <style> block) falls
     * back to the default accent color.
     */
    public static function safeCssColor($cssVariable) {
      if (is_string($cssVariable) && preg_match('/^--[A-Za-z0-9_-]+$/', $cssVariable) === 1) {
        return 'var(' . $cssVariable . ', #FF2222)';
      }
      return '#FF2222';
    }
    /**
     * Security (SEC-SANITIZE): HTML-attribute encode a value for output.
     */
    protected function esc($value) {
      return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
    /**
     * Security (SEC-SANITIZE): sanitize a URL that is printed into an attribute. Only
     * http(s) and scheme-less (relative) URLs survive; FILTER_SANITIZE_URL
     * alone permits javascript: and data: schemes. Returns '' when unsafe.
     */
    protected function safeUrl($value) {
      $url = filter_var(trim((string) $value), FILTER_SANITIZE_URL);
      if (!is_string($url) || $url === '') {
        return '';
      }
      if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $url) === 1 && preg_match('/^https?:\/\//i', $url) !== 1) {
        return '';
      }
      return $url;
    }
    /**
     * Security (SEC-PATH): resolve a page location to a real, containment-proven
     * path inside this site directory, or false. Mirrors
     * HAXCMSSite::resolvePageLocationRealPath: null-byte and ..-segment
     * reject plus realpath containment.
     */
    protected function resolvePageLocationRealPath($location) {
      if (!is_string($location) || $location === '' || strpos($location, "\0") !== false) {
        return false;
      }
      $normalized = str_replace('\\', '/', $location);
      if (strpos($normalized, '../') !== false || strpos($normalized, '/..') !== false || $normalized === '..') {
        return false;
      }
      $resolvedBase = realpath(__DIR__);
      if ($resolvedBase === false) {
        return false;
      }
      $candidate = __DIR__ . '/' . ltrim($normalized, '/');
      if (!is_file($candidate)) {
        return false;
      }
      $resolved = realpath($candidate);
      if ($resolved === false) {
        return false;
      }
      $resolvedBase = rtrim(str_replace('\\', '/', $resolvedBase), '/');
      $resolvedNorm = str_replace('\\', '/', $resolved);
      if (strpos($resolvedNorm, $resolvedBase . '/') !== 0) {
        return false;
      }
      return $resolved;
    }
    /**
     * Get an item's position in the manifest by id, to find previous and next
     * items. The single site manifest is a plain stdClass (not a
     * JSONOutlineSchema), so it has no getItemKeyById() of its own.
     * @param string $id id of the item to look for
     * @return int|bool key in the items array or FALSE if not found
     */
    public function getItemKeyById($id) {
      foreach ($this->manifest->items as $key => $item) {
        if ($item->id === $id) {
          return $key;
        }
      }
      return FALSE;
    }
    /**
     * Return the base tag accurately which helps with the PWA / SW side of things
     * @return string HTML blob for hte <base> tag
     */
    /**
     * Published pages in the order a reader meets them: top-level pages by
     * order, each followed by its sub-pages. The order pages are stored in
     * is not this order. The same rule as JSONOutlineSchema::readingOrder in
     * the HAXcms backends (haxtheweb/issues#3593).
     */
    public function readingPages() {
      $list = array();
      if (isset($this->manifest->items) && (is_array($this->manifest->items) || is_object($this->manifest->items))) {
        foreach ($this->manifest->items as $item) {
          if (is_object($item)) {
            $list[] = $item;
          }
        }
      }
      $idOf = function ($item) {
        return (isset($item->id) && is_scalar($item->id)) ? (string) $item->id : '';
      };
      $orderOf = function ($item) {
        return (isset($item->order) && is_numeric($item->order)) ? (float) $item->order : 0;
      };
      $byOrder = function ($pages) use ($orderOf) {
        usort($pages, function ($a, $b) use ($orderOf) {
          return $orderOf($a) <=> $orderOf($b);
        });
        return $pages;
      };
      $known = array();
      foreach ($list as $item) {
        $known[$idOf($item)] = true;
      }
      $roots = array();
      $children = array();
      foreach ($list as $item) {
        $parentId = (isset($item->parent) && is_scalar($item->parent)) ? (string) $item->parent : '';
        if ($parentId === '' || $parentId === $idOf($item) || !isset($known[$parentId])) {
          $roots[] = $item;
        }
        else {
          $children[$parentId][] = $item;
        }
      }
      $sorted = array();
      $placed = array();
      $stack = array_reverse($byOrder($roots));
      while (count($stack) > 0) {
        $item = array_pop($stack);
        $key = spl_object_id($item);
        if (isset($placed[$key])) {
          continue;
        }
        $placed[$key] = true;
        $sorted[] = $item;
        if (isset($children[$idOf($item)])) {
          foreach (array_reverse($byOrder($children[$idOf($item)])) as $child) {
            $stack[] = $child;
          }
        }
      }
      foreach ($list as $item) {
        if (!isset($placed[spl_object_id($item)])) {
          $sorted[] = $item;
        }
      }
      $pages = array();
      foreach ($sorted as $item) {
        if ($this->isPublished($item)) {
          $pages[] = $item;
        }
      }
      return $pages;
    }
    /**
     * Whether visitors may see a page (SiteRouteUtils::isItemPublished in the
     * HAXcms backends).
     */
    public function isPublished($item) {
      $published = isset($item->metadata->published) ? $item->metadata->published : true;
      return !($published === false || $published === 0 || $published === '0' || (is_string($published) && strtolower($published) === 'false'));
    }
    public function getBaseTag() {
      // Security (SEC-SANITIZE): basePath is escaped for the href attribute;
      // it comes from SCRIPT_NAME or HAXSITE_BASE_URL, never the request URL.
      return '<base href="' . htmlspecialchars($this->basePath, ENT_QUOTES, 'UTF-8') . '" />';
    }
    public function cacheBusterHash() {
      return '?';
    }
    /**
     * Return attributes for the site
     * @todo make this mirror the drupal get attributes method
     * @return string eventually, array of data keyed by type of information
     */
    public function getSitePageAttributes() {
      return 'vocab="http://schema.org/" prefix="oer:http://oerschema.org cc:http://creativecommons.org/ns dc:http://purl.org/dc/terms/"';
    }
    /**
     * Language of the site
     */
    public function getLanguage() {
      // Security (SEC-SANITIZE): printed into <html lang="...">, so encode at output.
      if (isset($this->manifest->metadata->site->settings->lang) && $this->manifest->metadata->site->settings->lang != "" && $this->manifest->metadata->site->settings->lang != null) {
        return $this->esc($this->manifest->metadata->site->settings->lang);
      }
      return "en-US";
    }

    /**
     * Return the active URI if it exists
     */
    public function getURI() {
      if (isset($_SERVER['SCRIPT_URI'])) {
        return $_SERVER['SCRIPT_URI'];
      }
    }
    /**
     * Return the active domain if it exists
     */
    public function getDomain() {
      if (isset($_SERVER['SERVER_NAME'])) {
        return 'https://' . $_SERVER['SERVER_NAME'];
      }
    }
    /**
     * Return accurate, rendered site metadata
     * @return string an html chunk of tags for the head section
     * @todo move this to a render function / section / engine
     */
    /**
     * haxtheweb/issues#3431: start the site builder and the active theme
     * loading while the page is still being parsed. Mirrors
     * HAXCMSSite::bootImportsMarkup and haxcms-nodejs src/lib/bootImports.js,
     * and emits the same markup.
     *
     * A modulepreload fetches only the file it names; the builder and the
     * theme each sit on a chain of imports the browser only discovers once
     * something imports them, which used to wait for the autoloader and then
     * for the builder. These are the same module URLs the autoloader and
     * build-haxcms.js resolve, so nothing loads twice, and a failure here is
     * ignored: the normal boot (with its CDN fallback) still runs.
     *
     * Invariants:
     * - Only a registry path (@scope/package/file.js) or a site's own
     *   ./custom/build/ file is imported; anything else from site.json is
     *   dropped. Neither can contain a quote, backslash, "<" or "..".
     * - Registry modules come from globalThis.__appCDN, else from the base
     *   the page's loader uses. A base that is not "./" or a plain http(s)
     *   URL ending in "/" means no script at all: a guess would load a
     *   second copy of every module.
     * - The custom build is skipped when globalThis.__appCustomEnv is set.
     */
    public static function bootImportPaths($themePath = '') {
      $registry = array('@haxtheweb/haxcms-elements/lib/core/haxcms-site-builder.js');
      $custom = '';
      $theme = (string) $themePath;
      if (strpos($theme, '..') === FALSE) {
        if (preg_match('/^@[a-z0-9][a-z0-9._-]*\/[a-z0-9._-]+(?:\/[a-z0-9._-]+)*\.js$/i', $theme) && !in_array($theme, $registry, TRUE)) {
          $registry[] = $theme;
        }
        else if (preg_match('/^\.\/custom\/build\/[a-z0-9._-]+(?:\/[a-z0-9._-]+)*\.js$/i', $theme)) {
          $custom = $theme;
        }
      }
      return array('registry' => $registry, 'custom' => $custom);
    }
    /**
     * haxtheweb/issues#3468: cross-document view transitions between HAX
     * documents. A single-site deploy has no system library, so the markup
     * is carried here; it is the same bytes as HAXCMSSite::viewTransitionsMarkup
     * (system/backend/php/lib/viewTransitions.html, haxcms-nodejs
     * src/lib/viewTransitions.html) and a test keeps them equal.
     */
    public static function viewTransitionsMarkup() {
      return <<<'HAXCMS_VIEW_TRANSITIONS'
  <!-- Cross-document view transitions between HAX documents (haxtheweb/issues#3468). Kept byte-identical in haxcms-nodejs (src/lib/viewTransitions.html) and haxcms-php (system/backend/php/lib/viewTransitions.html). -->
  <style id="haxcms-view-transitions">
    @media (prefers-reduced-motion: no-preference) {
      @view-transition { navigation: auto; }
    }
    ::view-transition-group(haxcms-site) { animation-duration: 420ms; animation-timing-function: cubic-bezier(0.2, 0.8, 0.2, 1); overflow: clip; }
    ::view-transition-old(haxcms-site), ::view-transition-new(haxcms-site) { width: 100%; height: 100%; object-fit: cover; object-position: top center; animation-duration: 420ms; }
    html:active-view-transition-type(to-site)::view-transition-old(root), html:active-view-transition-type(to-workbench)::view-transition-old(root) { animation: 180ms ease-out both haxcms-vt-fade-out; }
    html:active-view-transition-type(to-site)::view-transition-new(root), html:active-view-transition-type(to-workbench)::view-transition-new(root) { animation: 300ms ease-out 80ms both haxcms-vt-fade-in; }
    html:active-view-transition-type(site-to-site)::view-transition-old(root) { animation: 240ms ease-in both haxcms-vt-out-start; }
    html:active-view-transition-type(site-to-site)::view-transition-new(root) { animation: 300ms cubic-bezier(0.2, 0.8, 0.2, 1) both haxcms-vt-in-end; }
    @keyframes haxcms-vt-fade-out { to { opacity: 0; } }
    @keyframes haxcms-vt-fade-in { from { opacity: 0; } }
    @keyframes haxcms-vt-out-start { to { opacity: 0; transform: translateX(-48px); } }
    @keyframes haxcms-vt-in-end { from { opacity: 0; transform: translateX(48px); } }
    html[dir="rtl"]:active-view-transition-type(site-to-site)::view-transition-old(root) { animation-name: haxcms-vt-out-end; }
    html[dir="rtl"]:active-view-transition-type(site-to-site)::view-transition-new(root) { animation-name: haxcms-vt-in-start; }
    @keyframes haxcms-vt-out-end { to { opacity: 0; transform: translateX(48px); } }
    @keyframes haxcms-vt-in-start { from { opacity: 0; transform: translateX(-48px); } }
  </style>
  <script id="haxcms-view-transitions-script">
    // Inline and classic on purpose: pagereveal fires before module scripts
    // run. Names the shared element and sets the transition type; the opt-in
    // itself is the @view-transition rule above, which both documents have.
    (function () {
      var NAME = "haxcms-site";
      var KEY = "haxcms-view-transitions";
      // a site lives at <anything>/sites/<name>/ or /_sites/<name>/; anything else is the workbench
      function siteRootOf(href) {
        try {
          var m = new URL(href, document.baseURI).pathname.match(/^(.*\/_?sites\/[^/]+\/)/);
          return m ? m[1] : null;
        } catch (e) {
          return null;
        }
      }
      function typeFor(fromSite, toSite) {
        if (!fromSite && toSite) return "to-site";
        if (fromSite && !toSite) return "to-workbench";
        if (fromSite && toSite && fromSite !== toSite) return "site-to-site";
        return null;
      }
      // workbench cards (app-hax-site-bar) in shadow roots, page or not
      function eachCard(callback) {
        (function walk(root) {
          var all = root.querySelectorAll("*");
          for (var i = 0; i < all.length; i++) {
            if (all[i].tagName === "APP-HAX-SITE-BAR") callback(all[i]);
            if (all[i].shadowRoot) walk(all[i].shadowRoot);
          }
        })(document);
      }
      function preview(card) {
        return card && typeof card.viewTransitionPreview === "function" ? card.viewTransitionPreview() : null;
      }
      // a view-transition-name inside a shadow root is not captured across
      // documents, so a light DOM copy of the card's preview stands in for it
      var ghostEl = null;
      function ghost(p) {
        ghostEl = document.createElement("div");
        ghostEl.setAttribute("aria-hidden", "true");
        ghostEl.style.cssText = "position:fixed;left:" + (p.rect.left - scrollX) + "px;top:" + (p.rect.top - scrollY) + "px;width:" + p.rect.width + "px;height:" + p.rect.height + "px;border-radius:" + (p.radius || "0") + ";overflow:hidden;pointer-events:none;z-index:2147483647;view-transition-name:" + NAME;
        if (p.src) {
          var img = document.createElement("img");
          img.alt = "";
          img.src = p.src;
          img.style.cssText = "width:100%;height:100%;object-fit:cover;object-position:top left;display:block";
          ghostEl.appendChild(img);
        }
        document.documentElement.appendChild(ghostEl);
      }
      function dropGhost() {
        if (ghostEl) ghostEl.remove();
        ghostEl = null;
      }
      function siteBox() {
        return document.querySelector("haxcms-site-builder");
      }
      // old document: name what is leaving, say where we are going
      addEventListener("pageswap", function (e) {
        if (!e.viewTransition || !e.activation || !e.activation.entry) return;
        var toSite = siteRootOf(e.activation.entry.url);
        var type = typeFor(siteRootOf(location.href), toSite);
        if (!type) return;
        e.viewTransition.types.add(type);
        if (type === "to-site") {
          // every card's place, so coming back from any site has a card to land in
          var places = {};
          eachCard(function (card) {
            var p = preview(card);
            var site = siteRootOf(card.siteUrl || "");
            if (p && site) {
              places[site] = p;
              if (site === toSite) ghost(p);
            }
          });
          try { sessionStorage.setItem(KEY, JSON.stringify(places)); } catch (err) {}
        } else if (type === "to-workbench" && siteBox()) {
          siteBox().style.viewTransitionName = NAME;
        }
      });
      // new document: name what is arriving
      addEventListener("pagereveal", function (e) {
        if (!e.viewTransition) return;
        var act = window.navigation && navigation.activation;
        var from = act && act.from ? act.from.url : null;
        if (!from) return;
        var fromSite = siteRootOf(from);
        var type = typeFor(fromSite, siteRootOf(location.href));
        if (!type) return;
        e.viewTransition.types.add(type);
        if (type === "to-site" && siteBox()) {
          siteBox().style.viewTransitionName = NAME;
          e.viewTransition.finished.finally(function () { siteBox().style.removeProperty("view-transition-name"); });
        } else if (type === "to-workbench") {
          // the live card when the workbench comes back from the back/forward
          // cache, otherwise where the card was when we left
          var p = null;
          eachCard(function (card) { if (!p && siteRootOf(card.siteUrl || "") === fromSite) p = preview(card); });
          if (!p) {
            try {
              var saved = JSON.parse(sessionStorage.getItem(KEY) || "{}");
              if (saved && saved[fromSite]) p = saved[fromSite];
            } catch (err) {}
          }
          if (p) {
            ghost(p);
            e.viewTransition.finished.finally(dropGhost);
          }
        }
      });
      // back/forward cache: a page comes back with its copy still on it
      addEventListener("pageshow", function (e) { if (e.persisted) dropGhost(); });
    })();
  </script>
HAXCMS_VIEW_TRANSITIONS;
    }
    public static function bootImportsMarkup($base = './', $themePath = '') {
      $base = (string) $base;
      if (!preg_match('/^(?:\.\/|https?:\/\/[a-z0-9.-]+(?::[0-9]+)?\/(?:[a-z0-9._~%-]+\/)*)$/i', $base)) {
        return '';
      }
      $paths = self::bootImportPaths($themePath);
      // every value matched an allow-list above, so plain JSON quoting gives
      // the same "..." strings JSON.stringify does in haxcms-nodejs
      $flags = JSON_UNESCAPED_SLASHES;
      $js = '(function(){globalThis.process=globalThis.process||{env:{NODE_ENV:"production"}};var c=(globalThis.__appCDN||' . json_encode($base, $flags) . ')+"build/es6/node_modules/";' .
        json_encode($paths['registry'], $flags) .
        '.forEach(function(p){import(c+p).catch(function(){});});';
      if ($paths['custom'] !== '') {
        $js .= 'if(!globalThis.__appCustomEnv){import(' . json_encode($paths['custom'], $flags) . ').catch(function(){});}';
      }
      $js .= '})();';
      return '  <script data-haxcms-boot>' . $js . '</script>';
    }
    public function getSiteMetadata($page = NULL, $domain = NULL, $cdn = '') {
      // the caller's own $cdn, kept before the global CDN setting is applied
      $requestedCdn = (string) $cdn;
      $preloadTags = array();
      $content = $this->getPageContent($page);
      preg_match_all("/<(?:\"-[^\"]*\"['\"]*|'[^']*'['\"]*|[^'\">])+>/", $content, $matches);
      foreach ($matches[0] as $match) {
        if (strpos($match, '-')) {
          $tag = str_replace('>', '', str_replace('</', '', $match));
          $preloadTags[$tag] = $tag;
        }
      }
      // domain's need to inject their own full path for OG metadata (which is edge case)
      // most of the time this is the actual usecase so use the active path
      if (is_null($domain)) {
        $domain = $this->getURI();
      }
      // support preconnecting CDNs, sets us up for dynamic CDN switching too
      $preconnect = '';
      $base = './';
      if ($cdn == '' && $this->cdn != './') {
        $cdn = $this->cdn;
      }
      if ($cdn != '') {
        // preconnect for faster DNS lookup
        $preconnect = '<link rel="preconnect" crossorigin href="' . $this->esc($cdn) . '">';
        // base is preload for the calls below
        $base = $cdn;
      }
      $contentPreload = '';
      $wcMap = $this->getWCRegistryJson($base);
      // Security (SEC-SANITIZE): $base is only used to build HTML attributes from here on
      $base = $this->esc($base);
      foreach ($preloadTags as $tag) {
        // means the tag is known in our registry
        if (isset($wcMap->{$tag})) {
          $contentPreload .= '
          <link rel="preload" href="' . $base . 'build/es6/node_modules/' . $this->esc($wcMap->{$tag}) . '" as="script" crossorigin="anonymous" />
          <link rel="modulepreload" href="' . $base . 'build/es6/node_modules/' . $this->esc($wcMap->{$tag}) . '" />';
        }
      }
      $title = htmlspecialchars($page->title, ENT_QUOTES, 'UTF-8');
      $siteTitle = htmlspecialchars($this->manifest->title, ENT_QUOTES, 'UTF-8') . ' | ' . htmlspecialchars($page->title, ENT_QUOTES, 'UTF-8');
      $description = htmlspecialchars($page->description, ENT_QUOTES, 'UTF-8');;
      $hexCode = HAXCMS_FALLBACK_HEX;
      $themePreload = '';
      // sanity check, then preload the theme
      if (isset($this->manifest->metadata->theme->path)) {
        $themePath = $this->esc((string) $this->manifest->metadata->theme->path);
        $themePreload = '  <link rel="preload" href="' . $base . 'build/es6/node_modules/' . $themePath . '" as="script" crossorigin="anonymous" />
          <link rel="modulepreload" href="' . $base . 'build/es6/node_modules/' . $themePath . '" />';
      }
      if ($description == '') {
        $description = htmlspecialchars($this->manifest->description, ENT_QUOTES, 'UTF-8');
      }
      if ($title == '' || $title == 'New item') {
        $title = htmlspecialchars($this->manifest->title, ENT_QUOTES, 'UTF-8');
        $siteTitle = $title;
      }
      if (isset($this->manifest->metadata->theme->variables->hexCode)) {
          $hexCode = htmlspecialchars($this->manifest->metadata->theme->variables->hexCode, ENT_QUOTES, 'UTF-8');
      }
      // if we have a privacy flag, then tell robots not to index this were it to be found
      // which in HAXiam this isn't possible
      if (isset($this->manifest->metadata->site->settings->private) && $this->manifest->metadata->site->settings->private) {
        $robots = '<meta name="robots" content="none" />';
      }
      else {
        $robots = '<meta name="robots" content="index, follow" />';
      }
      // canonical flag, if set we use the domain field
      if (isset($this->manifest->metadata->site->settings->canonical) && $this->manifest->metadata->site->settings->canonical) {
        if (isset($this->manifest->metadata->site->domain) && $this->manifest->metadata->site->domain != '') {
          $canonical = '  <link rel="canonical" href="' . $this->esc($this->safeUrl(rtrim($this->manifest->metadata->site->domain, '/') . '/' . $page->slug)) . '" />' . "\n";
        }
        else {
          $canonical = '  <link rel="canonical" href="' . $this->esc($this->safeUrl($domain)) . '" />' . "\n";
        }
      }
      else {
        $canonical = '';
      }
      // Security (SEC-SANITIZE): an unsafe canonical URL is dropped rather than emitted empty
      if (strpos($canonical, 'href=""') !== FALSE) {
        $canonical = '';
      }
      $prevResource = '';
      $nextResource = '';
      // the page before and the page after in the outline's reading order,
      // counting only pages a visitor can open (haxtheweb/issues#3593)
      $readingPages = $this->readingPages();
      foreach ($readingPages as $readingIndex => $readingItem) {
        if (isset($page->id) && $page->id && isset($readingItem->id) && (string) $readingItem->id === (string) $page->id) {
          if (isset($readingPages[$readingIndex - 1]->slug) && $readingPages[$readingIndex - 1]->slug) {
            $prevResource = '  <link rel="prev" href="' . $this->esc($readingPages[$readingIndex - 1]->slug) . '" />' . "\n";
          }
          if (isset($readingPages[$readingIndex + 1]->slug) && $readingPages[$readingIndex + 1]->slug) {
            $nextResource = '  <link rel="next" href="' . $this->esc($readingPages[$readingIndex + 1]->slug) . '" />' . "\n";
          }
          break;
        }
      }
      $metadata = '
          <meta charset="utf-8">' . $preconnect . '
          <link rel="preconnect" crossorigin href="https://cdnjs.cloudflare.com">
          <link rel="preload" href="' . $base . 'build.js" as="script" />
          <link rel="preload" href="' . $base . 'build-haxcms.js" as="script" />
          <link rel="preload" href="' . $base . 'wc-registry.json" as="fetch" crossorigin="anonymous" fetchpriority="high" />
          <link rel="preload" href="' . $base . 'build/es6/node_modules/@haxtheweb/dynamic-import-registry/dynamic-import-registry.js" as="script" crossorigin="anonymous" />
          <link rel="modulepreload" href="' . $base . 'build/es6/node_modules/@haxtheweb/dynamic-import-registry/dynamic-import-registry.js" />
          <link rel="preload" href="' . $base . 'build/es6/node_modules/@haxtheweb/wc-autoload/wc-autoload.js" as="script" crossorigin="anonymous" />
          <link rel="modulepreload" href="' . $base . 'build/es6/node_modules/@haxtheweb/wc-autoload/wc-autoload.js" />
        ' . $themePreload . $contentPreload . '
        ' . self::bootImportsMarkup($requestedCdn == '' ? $this->getCDNForDynamic() : $base, isset($this->manifest->metadata->theme->path) ? (string) $this->manifest->metadata->theme->path : '') . '
' . self::viewTransitionsMarkup() . '
          <link rel="preload" href="' . $base . 'build/es6/node_modules/@haxtheweb/haxcms-elements/lib/base.css" as="style" />
          <meta name="generator" content="HAXcms" />
        ' . $canonical . $prevResource . $nextResource . '  <link rel="manifest" href="manifest.json" />
          <meta name="viewport" content="width=device-width, minimum-scale=1, initial-scale=1, user-scalable=yes" />
          <title>' . $siteTitle . '</title>
          <link rel="icon" href="' . $this->esc($this->getLogoSize('16', '16')) . '" />
          <meta name="theme-color" content="' . $hexCode . '" />
          ' . $robots . '
          <meta name="mobile-web-app-capable" content="yes" />
          <meta name="application-name" content="' . $title . '" />
          <meta name="apple-mobile-web-app-capable" content="yes" />
          <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent" />
          <meta name="apple-mobile-web-app-title" content="' . $title . '" />
          <link rel="apple-touch-icon" sizes="48x48" href="' . $this->esc($this->getLogoSize('48', '48')) . '" />
          <link rel="apple-touch-icon" sizes="72x72" href="' . $this->esc($this->getLogoSize('72', '72')) . '" />
          <link rel="apple-touch-icon" sizes="96x96" href="' . $this->esc($this->getLogoSize('96', '96')) . '" />
          <link rel="apple-touch-icon" sizes="144x144" href="' . $this->esc($this->getLogoSize('144', '144')) . '" />
          <link rel="apple-touch-icon" sizes="192x192" href="' . $this->esc($this->getLogoSize('192', '192')) . '" />
          <meta name="msapplication-TileImage" content="' . $this->esc($this->getLogoSize('144', '144')) . '" />
          <meta name="msapplication-TileColor" content="' . $hexCode . '" />
          <meta name="msapplication-tap-highlight" content="no" />
          <meta name="description" content="' . $description . '" />
          <meta name="og:site_name" property="og:site_name" content="' . htmlspecialchars($this->manifest->title, ENT_QUOTES, 'UTF-8') . '" />
          <meta name="og:title" property="og:title" content="' . $title . '" />
          <meta name="og:type" property="og:type" content="article" />
          <meta name="og:url" property="og:url" content="' . $this->esc($this->safeUrl($domain)) . '" />
          <meta name="og:description" property="og:description" content="' . $description . '" />
' . ($this->getSocialShareImage($page) != '' ? '          <meta name="og:image" property="og:image" content="' . htmlspecialchars($this->getSocialShareImage($page), ENT_QUOTES, 'UTF-8') . '" />
' : '') . '          <meta name="twitter:card" property="twitter:card" content="summary_large_image" />
          <meta name="twitter:site" property="twitter:site" content="' . $this->esc($this->safeUrl($domain)) . '" />
          <meta name="twitter:title" property="twitter:title" content="' . $title . '" />
          <meta name="twitter:description" property="twitter:description" content="' . $description . '" />
' . ($this->getSocialShareImage($page) != '' ? '          <meta name="twitter:image" property="twitter:image" content="' . htmlspecialchars($this->getSocialShareImage($page), ENT_QUOTES, 'UTF-8') . '" />' : '');
      $inLanguage = $this->getLanguage();
      $siteUrlForStructuredData = filter_var($domain, FILTER_SANITIZE_URL);
      if (isset($this->manifest->metadata->site->domain) && $this->manifest->metadata->site->domain != '') {
        $siteUrlForStructuredData = filter_var($this->manifest->metadata->site->domain, FILTER_SANITIZE_URL);
      }
      $pageUrlForStructuredData = filter_var($domain, FILTER_SANITIZE_URL);
      if (
        isset($this->manifest->metadata->site->settings->canonical) &&
        $this->manifest->metadata->site->settings->canonical &&
        isset($this->manifest->metadata->site->domain) &&
        $this->manifest->metadata->site->domain != '' &&
        isset($page->slug) &&
        $page->slug != ''
      ) {
        $pageUrlForStructuredData = filter_var(
          rtrim((string) $this->manifest->metadata->site->domain, '/') . '/' . ltrim((string) $page->slug, '/'),
          FILTER_SANITIZE_URL
        );
      }
      if ($siteUrlForStructuredData == '') {
        $siteUrlForStructuredData = $pageUrlForStructuredData;
      }
      if ($pageUrlForStructuredData == '') {
        $pageUrlForStructuredData = $siteUrlForStructuredData;
      }
      $joinStructuredDataUrl = function ($baseValue = '', $segmentValue = '') {
        $normalizedBase = (string) $baseValue;
        $normalizedSegment = (string) $segmentValue;
        if ($normalizedSegment == '') {
          return $normalizedBase;
        }
        if (preg_match('/^https?:\\/\\//i', $normalizedSegment)) {
          return $normalizedSegment;
        }
        if ($normalizedBase == '') {
          return $normalizedSegment;
        }
        return rtrim($normalizedBase, '/') . '/' . ltrim($normalizedSegment, '/');
      };
      $toAbsoluteStructuredDataUrl = function ($value = '') use ($siteUrlForStructuredData, $joinStructuredDataUrl) {
        $sanitizedValue = filter_var((string) $value, FILTER_SANITIZE_URL);
        if ($sanitizedValue == '') {
          return '';
        }
        if (preg_match('/^https?:\\/\\//i', $sanitizedValue)) {
          return $sanitizedValue;
        }
        if ($siteUrlForStructuredData != '') {
          return filter_var($joinStructuredDataUrl($siteUrlForStructuredData, $sanitizedValue), FILTER_SANITIZE_URL);
        }
        return $sanitizedValue;
      };
      $socialImageForStructuredData = $toAbsoluteStructuredDataUrl($this->getSocialShareImage($page));
      $siteLogoForStructuredData = $toAbsoluteStructuredDataUrl($this->getLogoSize('512', '512'));
      $pageUpdatedISO = '';
      if (isset($page->metadata->updated) && is_numeric($page->metadata->updated)) {
        $updatedTimestamp = intval($page->metadata->updated);
        if ($updatedTimestamp > 0) {
          $pageUpdatedISO = gmdate('c', $updatedTimestamp);
        }
      }
      $pageCreatedISO = '';
      if (isset($page->metadata->created) && is_numeric($page->metadata->created)) {
        $createdTimestamp = intval($page->metadata->created);
        if ($createdTimestamp > 0) {
          $pageCreatedISO = gmdate('c', $createdTimestamp);
        }
      }
      $authorName = '';
      if (isset($this->manifest->metadata->author->name) && trim((string) $this->manifest->metadata->author->name) != '') {
        $authorName = trim((string) $this->manifest->metadata->author->name);
      }
      else if (isset($this->manifest->author) && is_string($this->manifest->author) && trim((string) $this->manifest->author) != '') {
        $authorName = trim((string) $this->manifest->author);
      }
      else if (isset($this->manifest->author) && is_object($this->manifest->author) && isset($this->manifest->author->name) && trim((string) $this->manifest->author->name) != '') {
        $authorName = trim((string) $this->manifest->author->name);
      }
      // author email is deliberately not published in structured data;
      // it only feeds address harvesters
      $authorSocialLink = '';
      if (isset($this->manifest->metadata->author->socialLink) && trim((string) $this->manifest->metadata->author->socialLink) != '') {
        $authorSocialLink = filter_var(trim((string) $this->manifest->metadata->author->socialLink), FILTER_SANITIZE_URL);
      }
      else if (isset($this->manifest->author) && is_object($this->manifest->author) && isset($this->manifest->author->socialLink) && trim((string) $this->manifest->author->socialLink) != '') {
        $authorSocialLink = filter_var(trim((string) $this->manifest->author->socialLink), FILTER_SANITIZE_URL);
      }
      $authorImageForStructuredData = '';
      if (isset($this->manifest->metadata->author->image) && trim((string) $this->manifest->metadata->author->image) != '') {
        $authorImageForStructuredData = $toAbsoluteStructuredDataUrl(trim((string) $this->manifest->metadata->author->image));
      }
      else if (isset($this->manifest->author) && is_object($this->manifest->author) && isset($this->manifest->author->image) && trim((string) $this->manifest->author->image) != '') {
        $authorImageForStructuredData = $toAbsoluteStructuredDataUrl(trim((string) $this->manifest->author->image));
      }
      $itemById = array();
      if (isset($this->manifest->items) && is_array($this->manifest->items)) {
        foreach ($this->manifest->items as $manifestItem) {
          if (isset($manifestItem->id)) {
            $itemById[(string) $manifestItem->id] = $manifestItem;
          }
        }
      }
      $breadcrumbTrail = array();
      if (isset($page->id) && $page->id && isset($itemById[(string) $page->id])) {
        $itemBuilder = $itemById[(string) $page->id];
        $safetyCounter = 0;
        while ($itemBuilder && $safetyCounter < 200) {
          array_unshift($breadcrumbTrail, $itemBuilder);
          if (!isset($itemBuilder->parent) || is_null($itemBuilder->parent) || $itemBuilder->parent === '') {
            break;
          }
          $parentKey = (string) $itemBuilder->parent;
          if (!isset($itemById[$parentKey])) {
            break;
          }
          $itemBuilder = $itemById[$parentKey];
          $safetyCounter++;
        }
      }
      else if (isset($page->title) || isset($page->slug)) {
        $breadcrumbTrail[] = $page;
      }
      $breadcrumbListElements = array();
      $breadcrumbPosition = 1;
      if ($siteUrlForStructuredData != '') {
        $breadcrumbListElements[] = array(
          '@type' => 'ListItem',
          'position' => $breadcrumbPosition,
          'name' => isset($this->manifest->title) ? (string) $this->manifest->title : 'Home',
          'item' => $siteUrlForStructuredData,
        );
        $breadcrumbPosition++;
      }
      foreach ($breadcrumbTrail as $index => $breadcrumbItem) {
        $breadcrumbName = '';
        if (isset($breadcrumbItem->title) && trim((string) $breadcrumbItem->title) != '') {
          $breadcrumbName = trim((string) $breadcrumbItem->title);
        }
        else if (isset($breadcrumbItem->slug) && trim((string) $breadcrumbItem->slug) != '') {
          $breadcrumbName = trim((string) $breadcrumbItem->slug);
        }
        else {
          $breadcrumbName = $title;
        }
        $breadcrumbUrl = '';
        if (isset($breadcrumbItem->slug) && trim((string) $breadcrumbItem->slug) != '') {
          $breadcrumbUrl = $toAbsoluteStructuredDataUrl($breadcrumbItem->slug);
        }
        if ($breadcrumbUrl == '' && $index === (count($breadcrumbTrail) - 1)) {
          $breadcrumbUrl = $pageUrlForStructuredData;
        }
        if ($breadcrumbUrl == '') {
          $breadcrumbUrl = $siteUrlForStructuredData;
        }
        if ($breadcrumbPosition === 2 && $siteUrlForStructuredData != '' && $breadcrumbUrl == $siteUrlForStructuredData) {
          continue;
        }
        if ($breadcrumbUrl == '') {
          continue;
        }
        $breadcrumbListElements[] = array(
          '@type' => 'ListItem',
          'position' => $breadcrumbPosition,
          'name' => $breadcrumbName,
          'item' => $breadcrumbUrl,
        );
        $breadcrumbPosition++;
      }
      $structuredDataBaseUrl = $siteUrlForStructuredData != '' ? $siteUrlForStructuredData : $pageUrlForStructuredData;
      $siteStructuredDataId = rtrim((string) $siteUrlForStructuredData, '/') . '#website';
      $pageStructuredDataId = rtrim((string) $pageUrlForStructuredData, '/') . '#webpage';
      $breadcrumbStructuredDataId = rtrim((string) $pageUrlForStructuredData, '/') . '#breadcrumb';
      $authorStructuredDataId = rtrim((string) $structuredDataBaseUrl, '/') . '#author';
      $publisherStructuredDataId = rtrim((string) $structuredDataBaseUrl, '/') . '#publisher';
      $licenseUrlForStructuredData = '';
      $licenseLookup = $this->getLicenseData('all');
      if (isset($this->manifest->license) && is_string($this->manifest->license) && isset($licenseLookup[$this->manifest->license]['link'])) {
        $licenseUrlForStructuredData = $licenseLookup[$this->manifest->license]['link'];
      }
      $jsonLdGraph = array();
      $authorNode = null;
      $publisherNode = null;
      if ($authorName != '' || $authorSocialLink != '' || $authorImageForStructuredData != '') {
        $authorNode = array(
          '@type' => 'Person',
          '@id' => $authorStructuredDataId,
        );
        if ($authorName != '') {
          $authorNode['name'] = $authorName;
        }
        if ($authorSocialLink != '') {
          $authorNode['sameAs'] = array($authorSocialLink);
        }
        if ($authorImageForStructuredData != '') {
          $authorNode['image'] = array(
            '@type' => 'ImageObject',
            'url' => $authorImageForStructuredData,
          );
        }
        $jsonLdGraph[] = $authorNode;
      }
      if ($siteUrlForStructuredData != '') {
        $publisherNode = array(
          '@type' => 'Organization',
          '@id' => $publisherStructuredDataId,
          'url' => $siteUrlForStructuredData,
          'name' => isset($this->manifest->title) ? (string) $this->manifest->title : $title,
        );
        if ($siteLogoForStructuredData != '') {
          $publisherNode['logo'] = array(
            '@type' => 'ImageObject',
            'url' => $siteLogoForStructuredData,
          );
        }
        if ($authorNode !== null && isset($authorNode['@id'])) {
          $publisherNode['founder'] = array(
            '@id' => $authorNode['@id'],
          );
        }
        $jsonLdGraph[] = $publisherNode;
      }
      if ($siteUrlForStructuredData != '') {
        $webSiteNode = array(
          '@type' => 'WebSite',
          '@id' => $siteStructuredDataId,
          'url' => $siteUrlForStructuredData,
          'name' => isset($this->manifest->title) ? (string) $this->manifest->title : $title,
          'inLanguage' => $inLanguage,
          'potentialAction' => array(
            '@type' => 'SearchAction',
            'target' => array(
              '@type' => 'EntryPoint',
              'urlTemplate' => rtrim((string) $siteUrlForStructuredData, '/') . '/x/displays/search?search={search_term_string}',
            ),
            'query-input' => 'required name=search_term_string',
          ),
        );
        if ($publisherNode !== null && isset($publisherNode['@id'])) {
          $webSiteNode['publisher'] = array(
            '@id' => $publisherNode['@id'],
          );
        }
        if ($authorNode !== null && isset($authorNode['@id'])) {
          $webSiteNode['author'] = array(
            '@id' => $authorNode['@id'],
          );
        }
        if ($siteLogoForStructuredData != '') {
          $webSiteNode['image'] = array(
            '@type' => 'ImageObject',
            'url' => $siteLogoForStructuredData,
          );
        }
        if ($licenseUrlForStructuredData != '') {
          $webSiteNode['license'] = $licenseUrlForStructuredData;
        }
        $jsonLdGraph[] = $webSiteNode;
      }
      if (count($breadcrumbListElements) > 0 && $pageUrlForStructuredData != '') {
        $jsonLdGraph[] = array(
          '@type' => 'BreadcrumbList',
          '@id' => $breadcrumbStructuredDataId,
          'itemListElement' => $breadcrumbListElements,
        );
      }
      if ($pageUrlForStructuredData != '') {
        $webPageNode = array(
          '@type' => 'WebPage',
          '@id' => $pageStructuredDataId,
          'url' => $pageUrlForStructuredData,
          'name' => $title,
          'description' => $description,
          'inLanguage' => $inLanguage,
        );
        if ($siteUrlForStructuredData != '') {
          $webPageNode['isPartOf'] = array(
            '@id' => $siteStructuredDataId,
          );
        }
        if ($socialImageForStructuredData != '') {
          $webPageNode['primaryImageOfPage'] = array(
            '@type' => 'ImageObject',
            'url' => $socialImageForStructuredData,
          );
          $webPageNode['image'] = $socialImageForStructuredData;
        }
        if ($pageCreatedISO != '') {
          $webPageNode['datePublished'] = $pageCreatedISO;
        }
        if ($pageUpdatedISO != '') {
          $webPageNode['dateModified'] = $pageUpdatedISO;
        }
        if ($authorNode !== null && isset($authorNode['@id'])) {
          $webPageNode['author'] = array(
            '@id' => $authorNode['@id'],
          );
        }
        if ($publisherNode !== null && isset($publisherNode['@id'])) {
          $webPageNode['publisher'] = array(
            '@id' => $publisherNode['@id'],
          );
        }
        if (count($breadcrumbListElements) > 0) {
          $webPageNode['breadcrumb'] = array(
            '@id' => $breadcrumbStructuredDataId,
          );
        }
        if ($licenseUrlForStructuredData != '') {
          $webPageNode['license'] = $licenseUrlForStructuredData;
        }
        if (isset($page->id) && $page->id) {
          $webPageNode['identifier'] = (string) $page->id;
        }
        $jsonLdGraph[] = $webPageNode;
      }
      if (count($jsonLdGraph) > 0) {
        $jsonLdData = array(
          '@context' => 'https://schema.org',
          '@graph' => $jsonLdGraph,
        );
        $jsonLdString = json_encode($jsonLdData, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($jsonLdString !== FALSE) {
          $jsonLdString = str_replace('<', '\\u003c', $jsonLdString);
          $metadata .= "\n  <script type=\"application/ld+json\">" . $jsonLdString . "</script>";
        }
      }
      // mix in license metadata if we have it
      $licenseData = $this->getLicenseData('all');
      if (isset($this->manifest->license) && isset($licenseData[$this->manifest->license])) {
          // rel="license" belongs on <link>, not <meta>
          $metadata .= "\n" . '  <link rel="license" href="' . htmlspecialchars($licenseData[$this->manifest->license]['link'], ENT_QUOTES, 'UTF-8') . '" title="' . htmlspecialchars($licenseData[$this->manifest->license]['name'], ENT_QUOTES, 'UTF-8') . '" />' . "\n";
      }
      // add in twitter link if they provided one
      if (isset($this->manifest->metadata->author->socialLink) && strpos($this->manifest->metadata->author->socialLink, 'https://twitter.com/') === 0) {
          $metadata .= '  <meta name="twitter:creator" content="' . $this->esc(str_replace('https://twitter.com/', '@', (string) $this->manifest->metadata->author->socialLink)) . '" />';
      }
      return $metadata;
    }
    /**
     * Generate or load the path to variations on the logo
     * @var string $height height of the icon as a string
     * @var string $width width of the icon as a string
     * @var string $format (optional) png or jpeg format to return image as
     * @return string path to the image (web visible) that was created or pulled together
     */
    public function getLogoSize($height, $width, $format = "png") {
      $fileName = &$this->staticCache(__FUNCTION__ . $height . $width);
      if (!isset($fileName)) {
        // if no logo, just bail with an easy standard one
        if (!isset($this->manifest->metadata->site->logo) || (isset($this->manifest->metadata->site) && ($this->manifest->metadata->site->logo == '' || $this->manifest->metadata->site->logo == null || $this->manifest->metadata->site->logo == "null"))) {
          // the 16 and 32 pixel sizes are the shipped assets/favicon.png
          if ((string) $height === '16' || (string) $height === '32') {
            $fileName = 'assets/favicon.png';
          }
          else {
            $fileName = 'assets/icon-' . $height . 'x' . $width . '.png';
          }
        }
        else {
          // ensure this path exists otherwise let's create it on the fly
          $path = '/';
          $logo = $this->manifest->metadata->site->logo;
          if (!is_string($logo) || strpos($logo, 'files/') !== 0) {
            // same rule as the backends (haxtheweb/issues#3322): only a logo
            // under files/ has sized copies; any other logo (the default
            // assets/future-traveler.png, or an older assets/banner.jpg)
            // uses the icons the boilerplate ships, one per size
            if ((string) $height === '16' || (string) $height === '32') {
              $fileName = 'assets/favicon.png';
            }
            else {
              $fileName = 'assets/icon-' . $height . 'x' . $width . '.png';
            }
          }
          else {
            $fileName = str_replace('files/', 'files/haxcms-managed/' . $height . 'x' . $width . '-', $logo);
            // always replace this terrible name
            $fileName = str_replace('.jpeg', '.jpg', $fileName);
            if ($format == "jpg") {
              $fileName = str_replace('.png', '.jpg', $fileName);
            }
            else {
              $fileName = str_replace('.jpg', '.png', $fileName);
            }
          }
        }
      }
      return $fileName;
    }
    /**
     * License data for common open license
     */
    public function getLicenseData($type = 'select') {
      return HAXCMSLicenses::getLicenseData($type);
    }
    /**
     * Request URI resolution
     */
    public function request_uri() {
      if (isset($_SERVER['REQUEST_URI'])) {
        $uri = $_SERVER['REQUEST_URI'];
      }
      else {
        if (isset($_SERVER['argv'])) {
          $uri = $_SERVER['SCRIPT_NAME'] . '?' . $_SERVER['argv'][0];
        }
        elseif (isset($_SERVER['QUERY_STRING'])) {
          $uri = $_SERVER['SCRIPT_NAME'] . '?' . $_SERVER['QUERY_STRING'];
        }
        else {
          $uri = $_SERVER['SCRIPT_NAME'];
        }
      }
      $uri = '/' . ltrim($uri, '/');
      return $uri;
    }
    /**
     * Where this site is served from, with a trailing slash: the value of the
     * <base> tag. The page shell links its scripts, site.json and files
     * relatively, so this must be the site folder at every page depth
     * (/lesson/intro included), never the requested page. Taken from
     * HAXSITE_BASE_URL when set (a URL or a path, same variable the multi-site
     * renderer reads), else from the folder of SCRIPT_NAME: / at the web root,
     * /site/ in a sub-directory.
     * @return string such as "/" or "/site/"
     */
    public function getSiteBasePath() {
      $envBase = getenv('HAXSITE_BASE_URL');
      if (is_string($envBase) && trim($envBase) !== '') {
        return rtrim(trim($envBase), '/') . '/';
      }
      $scriptName = isset($_SERVER['SCRIPT_NAME']) && is_string($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '';
      $folder = trim(dirname('/' . trim(str_replace('\\', '/', $scriptName), '/')), '/\\');
      return $folder === '' ? '/' : '/' . $folder . '/';
    }
    /**
     * The requested page path, relative to where this site is served from
     * (no leading/trailing slash, query string or fragment). The site folder
     * is taken from SCRIPT_NAME so this works at the web root, in a
     * sub-directory, and as /index.php/<slug>; a proxy path prefix can be
     * named in HAXSITE_BASE_URL. Empty for the home request.
     * @return string slug-style path such as "lesson/intro"
     */
    public function getRequestedPagePath() {
      $requestPath = parse_url($this->request_uri(), PHP_URL_PATH);
      $requestPath = rawurldecode(is_string($requestPath) ? $requestPath : '');
      $requestPath = '/' . trim(str_replace('\\', '/', $requestPath), '/');
      $scriptName = isset($_SERVER['SCRIPT_NAME']) && is_string($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : '';
      $scriptName = '/' . trim(str_replace('\\', '/', $scriptName), '/');
      // strip /index.php (path-info style requests), then the site folder
      foreach (array($scriptName, rtrim(dirname($scriptName), '/')) as $prefix) {
        if ($prefix !== '' && $prefix !== '/' && ($requestPath === $prefix || strpos($requestPath, $prefix . '/') === 0)) {
          $requestPath = substr($requestPath, strlen($prefix));
        }
      }
      // behind a proxy that adds a path prefix, HAXSITE_BASE_URL (a URL or a
      // path, same variable the multi-site renderer reads) names that prefix
      $envBase = getenv('HAXSITE_BASE_URL');
      if (is_string($envBase) && $envBase !== '') {
        $envPath = parse_url($envBase, PHP_URL_PATH);
        $envPath = is_string($envPath) ? '/' . trim($envPath, '/') : '';
        if ($envPath !== '' && $envPath !== '/' && ($requestPath === $envPath || strpos($requestPath, $envPath . '/') === 0)) {
          $requestPath = substr($requestPath, strlen($envPath));
        }
      }
      return trim($requestPath, '/');
    }
    /**
     * TRUE when the last loadNodeByLocation() lookup had a requested path that
     * matched no page (a 404); FALSE for the home request and for a match.
     */
    public $pageNotFound = FALSE;
    /**
     * Load a node based on a path
     * @var $path the path to try loading based on or search for the active from address.
     * Matching is by slug or page location. The home request (empty path)
     * loads metadata.site.homePageId when it names an item, else the first item
     * (as multi-site does). A path that matches nothing sets $pageNotFound and
     * returns a blank item so the shell can render without a real page.
     * Security: the answer goes to visitors, and nobody can sign in here, so a
     * page that is not published is a path that matches nothing.
     */
    public function loadNodeByLocation($path = NULL) {
      $this->pageNotFound = FALSE;
      // load from the active address if we have one
      if (is_null($path)) {
        $path = $this->getRequestedPagePath();
      }
      $path = trim(str_replace('\\', '/', (string) $path), '/');
      if ($path !== '') {
        $location = 'pages/' . $path . '/index.html';
        foreach ($this->manifest->items as $item) {
          if (($item->location == $location || $item->slug == $path) && $this->isPublished($item)) {
            return $item;
          }
        }
        // search, tags and the other addresses under x/ that the front end draws
        // itself are not missing (lib/HAXCMSInternalRoutes.php has the same list)
        $this->pageNotFound = !in_array($path, array('x/displays/search', 'x/displays/tags', 'x/random', 'x/home', 'x/print'), TRUE);
        return $this->blankPage();
      }
      // home request: the configured home page if there is one, else the first item
      // one that is not published gives nothing about itself, as in HAXcms
      $home = isset($this->manifest->items[0]) ? $this->manifest->items[0] : NULL;
      if (isset($this->manifest->metadata->site->homePageId) && is_string($this->manifest->metadata->site->homePageId) && $this->manifest->metadata->site->homePageId !== '') {
        foreach ($this->manifest->items as $item) {
          if (isset($item->id) && $item->id === $this->manifest->metadata->site->homePageId) {
            $home = $item;
            break;
          }
        }
      }
      return $home !== NULL && $this->isPublished($home) ? $home : $this->blankPage();
    }
    /**
     * What the shell renders with when there is no page to show.
     */
    protected function blankPage() {
      $blank = new stdClass();
      $blank->id = '';
      $blank->indent = 0;
      $blank->location = '';
      $blank->slug = '';
      $blank->order = 0;
      $blank->parent = NULL;
      $blank->title = '';
      $blank->description = '';
      $blank->metadata = new stdClass();
      return $blank;
    }
    /**
     * Where a path this site has no page at leads now, or '': the page that
     * used to have the address, or the address someone set by hand
     * (_config/settings/redirects.json, haxtheweb/issues#3580). The same
     * answers as SiteRedirects::locationFor in the HAXcms backends, for page
     * addresses. A page that is unpublished or gone answers ''.
     * @param string $path from getRequestedPagePath()
     * @return string for a Location header; never made from the request
     */
    public function redirectFor($path) {
      $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
      $file = __DIR__ . '/_config/settings/redirects.json';
      if ($path === '' || ($method !== 'GET' && $method !== 'HEAD') || !is_file($file)) {
        return '';
      }
      $doc = json_decode((string) file_get_contents($file), TRUE);
      foreach (is_array($doc) && isset($doc['redirects']) && is_array($doc['redirects']) ? $doc['redirects'] : array() as $entry) {
        if (!is_array($entry) || !isset($entry['from']) || $entry['from'] !== $path) {
          continue;
        }
        if (isset($entry['url'])) {
          return is_string($entry['url']) && preg_match('~^https?://[A-Za-z0-9.-]+(?::[0-9]{1,5})?(?:[/?#][^\x00-\x20\x7f"<>\\\\]*)?$~iD', $entry['url']) === 1 ? $entry['url'] : '';
        }
        foreach ($this->readingPages() as $item) {
          if (isset($entry['item'], $item->id) && (string) $item->id === $entry['item']) {
            $slug = trim((string) $item->slug, '/');
            if ($slug === '') {
              return '';
            }
            $query = isset($_SERVER['QUERY_STRING']) ? (string) $_SERVER['QUERY_STRING'] : '';
            return $this->basePath . implode('/', array_map('rawurlencode', explode('/', $slug))) . ($query === '' ? '' : '?' . $query);
          }
        }
        return '';
      }
      return '';
    }
    /**
     * Was the requested page missing? (index.php swaps in the page miss shell)
     */
    public function isPageNotFound() {
      return $this->pageNotFound;
    }
    /**
     * Markup shown in place of page content for a 404. Deliberately plain: the
     * site's own font and colors apply, and the only way out is the home page.
     */
    public function getPageMissShellMarkup() {
      return '<style>
  .haxcms-page-miss {
    min-height: 40vh;
    display: flex;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    text-align: center;
    gap: 8px;
    padding: 24px;
  }
  .haxcms-page-miss h1,
  .haxcms-page-miss p {
    margin: 0;
  }
</style>
<section class="haxcms-page-miss">
  <h1>Page not found</h1>
  <p>This page does not exist on this site.</p>
  <p><a href="./">Go to the home page</a></p>
</section>';
    }
    /**
     * Load wc-registry.json relative to the site in question
     */
    public function getWCRegistryJson($base = './') {
      $wcMap = &$this->staticCache(__FUNCTION__ . $this->manifest->metadata->site->name . $base);
      if (!isset($wcMap)) {
        // need to make the request relative to site
        if ($base == './') {
          // possible this comes up empty
          if (file_exists('./wc-registry.json')) {
            $wcPath = './wc-registry.json';
          }
        }
        else {
          $wcPath = $base . 'wc-registry.json';
        }
        // support private IP space which will block this ever going through
        if (!defined('IAM_PRIVATE_ADDRESS_SPACE')) {
          $wcMap = json_decode(file_get_contents($wcPath));
        }
      }
      return $wcMap;
    }
    /**
     * Load content of this page
     * @return string HTML / contents of the page object
     */
    public function getPageContent($page) {
      if (isset($page->location) && $page->location != '') {
        $content = &$this->staticCache(__FUNCTION__ . $page->location);
        if (!isset($content)) {
          // Security (SEC-PATH): page.location comes from site.json, which may be
          // untrusted; only read files proven to live inside the site directory
          $resolved = $this->resolvePageLocationRealPath($page->location);
          $content = ($resolved !== false) ? (string) file_get_contents($resolved) : '';
        }
        return $content;
      }
    }
    /**
     * Get a social sharing image based on context of page or site having media
     * @var string $page page to mine the image from or attempt to
     * @return string full URL to an image
     */
    public function getSocialShareImage($page = null) {
      // resolve a JOS Item vs null
      if ($page != null) {
        $id = $page->id;
      }
      else {
        $id = null;
      }
      $fileName = &$this->staticCache(__FUNCTION__ . $id);
      
      if (!isset($fileName)) {
        if (is_null($page)) {
          $page = $this->loadNodeByLocation();
        }
        if (isset($page->metadata->files) && (is_array($page->metadata->files) || is_object($page->metadata->files))) {
          foreach ($page->metadata->files as $file) {
            if (is_object($file) && isset($file->type) && $file->type == 'image/jpeg' && isset($file->fullUrl)) {
              $fileName = $file->fullUrl;
              break;
            }
          }
        }
        // a page's own image wins; otherwise the theme banner
        if ((!isset($fileName) || $fileName === '') && isset($this->manifest->metadata->theme->variables->image) && trim((string) $this->manifest->metadata->theme->variables->image) != '') {
          $fileName = $this->manifest->metadata->theme->variables->image;
        }
        // then the site's own logo (never the generic HAX icon)
        if ((!isset($fileName) || $fileName === '') && isset($this->manifest->metadata->site->logo) && !in_array($this->manifest->metadata->site->logo, array('', null, 'null'), true)) {
          $fileName = $this->getLogoSize('512', '512');
        }
        if (!isset($fileName)) {
          $fileName = '';
        }
      }
      return $fileName;
    }
    /**
     * Static cache a variable that may be called multiple times
     * in one transaction yet has same result
     */
    public function &staticCache($name, $default_value = NULL, $reset = FALSE) {
      static $data = array(), $default = array();
      if (isset($data[$name]) || array_key_exists($name, $data)) {
        if ($reset) {
          $data[$name] = $default[$name];
        }
        return $data[$name];
      }
      if (isset($name)) {
        if ($reset) {
          return $data;
        }
        $default[$name] = $data[$name] = $default_value;
        return $data[$name];
      }
      foreach ($default as $name => $value) {
        $data[$name] = $value;
      }
      return $data;
    }

    /**
     * Return the link to the cdn to use for serving dynamic pages
     * if $site defines a dynamicCDN endpoint then this overrides
     * any global setting. Useful for locally developed custom builds.
     */
    public function getCDNForDynamic() {
      // Security (SEC-SANITIZE): dynamicCDN is printed into a <script src> and a JS
      // string by index.php; accept only http(s) or relative path prefixes.
      if (isset($this->manifest->metadata->site->dynamicCDN)) {
        $cdn = $this->manifest->metadata->site->dynamicCDN;
        if (is_string($cdn) && preg_match('#^(https?://[A-Za-z0-9._~:/?\#\[\]@!$&()*+,;=%-]*|\.{1,2}/[A-Za-z0-9._~/%-]*|\./)$#', $cdn) === 1) {
          return $cdn;
        }
        return $this->cdn;
      }
      return $this->cdn;
    }

    /**
     * Return the gaID which is the (optional) Google Analytics ID
     * @return string gaID the user put in
     */
    public function getGaID() {
      if (isset($this->manifest->metadata->site->settings->gaID) && $this->manifest->metadata->site->settings->gaID) {
        return $this->manifest->metadata->site->settings->gaID;
      }
      return null;
    }
    /**
     * Return the gaIDCode if we have a gaID
     */
    public function getGaCode() {
      $gaID = $this->getGaID();
      // Security (SEC-SANITIZE): validate gaID format and escape for both the HTML
      // attribute and the JS string so a crafted analytics ID cannot cause XSS.
      if (!is_null($gaID) && $gaID !== '' && preg_match('/^(UA-\d+-\d+|G-[A-Za-z0-9_-]+)$/', $gaID)) {
        $attrID = htmlspecialchars($gaID, ENT_QUOTES, 'UTF-8');
        $jsID = addcslashes($gaID, "'\\\n\r");
        // Google Analytics waits for the visitor: nothing is fetched from
        // Google until the one HAX consent store (HaxConsent: localStorage
        // "hax-consent", service "google-analytics") says "allow". No setting
        // skips this; the hax-consent-gate bar asks whenever a gaID is set.
        return "<script data-hax-ga=\"" . $attrID . "\">
          (function () {
            var gaid = '" . $jsID . "';
            var loaded = false;
            window.dataLayer = window.dataLayer || [];
            window.gtag = window.gtag || function () { dataLayer.push(arguments); };
            function consent() {
              try {
                var choices = JSON.parse(localStorage.getItem('hax-consent') || '{}');
                return (choices && choices['google-analytics']) || null;
              } catch (e) {
                return null;
              }
            }
            function load() {
              if (loaded || consent() !== 'allow') {
                return;
              }
              loaded = true;
              window['ga-disable-' + gaid] = false;
              gtag('js', new Date());
              gtag('config', gaid);
              var script = document.createElement('script');
              script.async = true;
              script.src = 'https://www.googletagmanager.com/gtag/js?id=' + gaid;
              document.body.appendChild(script);
            }
            window.addEventListener('hax-consent-changed', function (e) {
              if (!e.detail || e.detail.service !== 'google-analytics') {
                return;
              }
              window['ga-disable-' + gaid] = e.detail.value !== 'allow';
              load();
            });
            load();
          })();
        </script>";
      }
      return '';
    }
    /**
     * Return the sw status
     * @return string status of forced upgrade, string as boolean since it'll get written into a JS file
     */
    public function getServiceWorkerStatus() {
      if (isset($this->manifest->metadata->site->settings->sw) && $this->manifest->metadata->site->settings->sw) {
        return TRUE;
      }
      return FALSE;
    }
    /**
     * Return a standard service worker that takes into account
     * the context of the page it's been placed on.
     * @todo this will need additional vetting based on the context applied
     * @return string <script> tag that will be a rather standard service worker
     */
    public function getServiceWorkerScript($basePath = null, $ignoreDevMode = FALSE, $addSW = TRUE) {
      // because this can screw with caching, let's make sure we
      // can throttle it locally for developers as needed
      if (!$addSW || ($this->developerMode && !$ignoreDevMode)) {
        return "\n  <!-- Service worker disabled via settings -->\n";
      }
      // support dynamic calculation
      // the site's own folder: a single site is not under <sites>/<name>/
      if (is_null($basePath)) {
        $basePath = $this->basePath;
      }
      return "
      <script>
        if ('serviceWorker' in navigator) {
          var sitePath = " . json_encode($basePath) . ";
          // discover this path downstream of the root of the domain
          var swScope = window.location.pathname.substring(0, window.location.pathname.indexOf(sitePath)) + sitePath;
          if (swScope != document.head.getElementsByTagName('base')[0].href) {
            document.head.getElementsByTagName('base')[0].href = swScope;
          }
          window.addEventListener('load', function () {
            navigator.serviceWorker.register('service-worker.js', {
              scope: swScope
            }).then(function (registration) {
              registration.onupdatefound = function () {
                // The updatefound event implies that registration.installing is set; see
                // https://slightlyoff.github.io/ServiceWorker/spec/service_worker/index.html#service-worker-container-updatefound-event
                var installingWorker = registration.installing;
                installingWorker.onstatechange = function () {
                  switch (installingWorker.state) {
                    case 'installed':
                      if (!navigator.serviceWorker.controller) {
                        window.dispatchEvent(new CustomEvent('haxcms-toast-show', {
                          bubbles: true,
                          cancelable: false,
                          detail: {
                            text: 'Pages you view are cached for offline use.',
                            duration: 4000
                          }
                        }));
                      }
                    break;
                    case 'redundant':
                      throw Error('The installing service worker became redundant.');
                    break;
                  }
                };
              };
            }).catch(function (e) {
              console.warn('Service worker registration failed:', e);
            });
            // Check to see if the service worker controlling the page at initial load
            // has become redundant, since this implies there's a new service worker with fresh content.
            if (navigator.serviceWorker.controller) {
              navigator.serviceWorker.controller.onstatechange = function(event) {
                if (event.target.state === 'redundant') {
                  var b = document.createElement('paper-button');
                  b.appendChild(document.createTextNode('Reload'));
                  b.raised = true;
                  b.addEventListener('click', function(e){ window.location.reload(true); });
                  window.dispatchEvent(new CustomEvent('haxcms-toast-show', {
                    bubbles: true,
                    cancelable: false,
                    detail: {
                      text: 'A site update is available. Reload for latest content.',
                      duration: 8000,
                      slot: b,
                      clone: false
                    }
                  }));
                }
              };
            }
          });
        }
      </script>";
    }
  }
  $HAXSiteConfig = new HAXSiteConfig();
}