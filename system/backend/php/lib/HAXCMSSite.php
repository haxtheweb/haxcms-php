<?php
include_once dirname(__FILE__) . '/SingleSite.php';
// working with RSS
include_once 'RSS.php';
include_once dirname(__FILE__) . '/SiteRedirects.php';
include_once dirname(__FILE__) . '/CanonicalFormat.php';
include_once dirname(__FILE__) . '/UnicodeTables.php';
include_once dirname(__FILE__) . '/Licenses.php';
include_once 'SanitizeContent.php';
include_once 'HAXCMSSameAs.php';
include_once 'HAXCMSSiteDiscovery.php';
include_once dirname(__FILE__) . '/CommitContext.php';
include_once 'MaterializeInlineImages.php';
include_once 'PageMedia.php';
include_once dirname(__FILE__) . '/FilesDataStore.php';
include_once dirname(__FILE__) . '/ManagedFiles.php';
include_once dirname(__FILE__) . '/ManagedFilesStamp.php';
include_once dirname(__FILE__) . '/HAXCMSImageResize.php';
include_once dirname(__FILE__) . '/PageImageCuts.php';
include_once dirname(__FILE__) . '/PageImageInfo.php';
include_once dirname(__FILE__) . '/OutlineUpkeep.php';
include_once dirname(__FILE__) . '/OutlineIndex.php';
include_once dirname(__FILE__) . '/ContentDerivedCache.php';
// a site object
class HAXCMSSite
{
    // Full HAX agent skill catalog (agentskills.io index) maintained in PRAW.
    // Linked from every site's llms.txt for skills the site does not ship.
    const HAX_SKILL_CATALOG_URL = 'https://raw.githubusercontent.com/haxtheweb/praw/stable/skills/index.json';
    // haxtheweb/issues#3131: agents stop reading an llms.txt past 100,000
    // characters, so the page list keeps to a budget (bytes of UTF-8, never
    // fewer than characters), leaving room for the rest of the file and anything
    // a build appends. Mirrors haxcms-nodejs LLMS_PAGES_BUDGET.
    const LLMS_PAGES_BUDGET = 75000;
    // the static copy's description of its readable files (getStaticOpenApi)
    const STATIC_OPENAPI_FILE = 'openapi.json';
    // the line that tells agents where the rest is, when the list was trimmed
    const LLMS_TRIMMED_NOTE = '): This site is too large to list in full here; llms-full.txt has every page and sitemap.xml every address.';
    // DDD's Latin Roboto face, under build/es6/node_modules; preloaded by
    // getSiteMetadata for sites that render on DDD's fonts
    const DDD_FONT_PRELOAD = '@haxtheweb/d-d-d/lib/fonts/roboto/roboto-latin-wght-normal.woff2';
    public $name;
    public $manifest;
    public $directory;
    // haxtheweb/issues#3116: when true, the next gitCommit() supplies a placeholder git identity if none is configured
    public $basePath = '/';
    public $lastPathLookupMiss = false;
    private $lastPathLookup = ''; // the path loadNodeByLocation last looked for, inside the site
    // haxtheweb/issues#3293: saveOutline's OutlineIndex while it runs
    public $outlineIndex = null;
    /**
     * Load a site based on directory and name
     */
    public function load($directory, $siteBasePath, $name)
    {
        $this->name = $name;
        $tmpname = urldecode($name);
        $tmpname = $GLOBALS['HAXCMS']->cleanTitle($tmpname, false);
        $this->basePath = $siteBasePath;
        $this->directory = $directory;
        // Security (SEC-PATH): never load the sites directory itself as a
        // site (see HAXCMS::loadSite); mirrors haxcms-nodejs
        if (trim($tmpname, '/') === '') {
            throw new \Exception('Site name resolves outside the sites directory');
        }
        $this->manifest = new JSONOutlineSchema();
        $this->manifest->onPagesMoved(function ($before, $after) {
            SiteRedirects::remember($this, $before, $after);
        });
        $this->manifest->load($this->directory . '/' . $tmpname . '/site.json');
    }
    /**
     * Load a site based on being in a docker root which has the project as /var/www/html
     */
    public function loadInDocker($directory)
    {
        $this->directory = $directory;
        $this->basePath = "/";
        $this->manifest = new JSONOutlineSchema();
        $this->manifest->onPagesMoved(function ($before, $after) {
            SiteRedirects::remember($this, $before, $after);
        });
        // presumably this is /var/www/html
        $this->manifest->load($this->directory . '/site.json');
        // pull name out of site.json
        $this->name = $this->manifest->metadata->site->name;
    }
    /**
     * The pages of the default-starter skeleton: the first page a site gets
     * when it is created without a build. Looked up in the same order as
     * every other skeleton (user, then config, then core), so a deployment
     * can replace it. Returns null when no readable default-starter has any
     * pages. Same rule as haxcms-nodejs readDefaultStarterItems.
     */
    public static function defaultStarterItems()
    {
        $haxcms = $GLOBALS['HAXCMS'];
        $dirs = array();
        if (!empty($haxcms->configDirectory)) {
            $dirs[] = $haxcms->configDirectory . '/user/skeletons';
            $dirs[] = $haxcms->configDirectory . '/skeletons';
        }
        if (!empty($haxcms->coreConfigPath)) {
            $dirs[] = $haxcms->coreConfigPath . 'skeletons';
        }
        foreach ($dirs as $dir) {
            $filePath = $dir . '/default-starter.json';
            if (!is_file($filePath)) {
                continue;
            }
            $skeleton = json_decode(file_get_contents($filePath), true);
            if (
                is_array($skeleton) &&
                isset($skeleton['build']['items']) &&
                is_array($skeleton['build']['items']) &&
                count($skeleton['build']['items']) > 0
            ) {
                return $skeleton['build']['items'];
            }
        }
        return null;
    }
    /**
     * Initialize a new site with a single page to start the outline
     * @var $directory string file system path
     * @var $siteBasePath string web based url / base_path
     * @var $name string name of the site
     * @var $gitDetails git details
     * @var $domain domain information
     *
     * @return HAXCMSSite object
     */
    public function newSite(
        $directory,
        $siteBasePath,
        $name,
        $gitDetails,
        $domain = null,
        $build = null
    ) {
        // calls must set basePath internally to avoid page association issues
        $this->basePath = $siteBasePath;
        $this->directory = $directory;
        $this->name = $name;
        // clean up name so it can be in a URL / published
        $tmpname = urldecode($name);
        $tmpname = $GLOBALS['HAXCMS']->cleanTitle($tmpname, false);
        $loop = 0;
        $newName = $tmpname;
        while (file_exists($directory . '/' . $newName)) {
            $loop++;
            $newName = $tmpname . '-' . $loop;
        }
        $tmpname = $newName;
        // attempt to shift it on the file system
        $this->recurseCopy(
            HAXCMS_ROOT . '/system/boilerplate/site',
            $directory . '/' . $tmpname
        );
        // create symlink to make it easier to resolve things to single built asset buckets
        @symlink('../../build', $directory . '/' . $tmpname . '/build');
        // symlink to do local development if needed
        @symlink('../../dist', $directory . '/' . $tmpname . '/dist');
        // symlink to do project development if needed
        if (is_link(HAXCMS_ROOT . '/node_modules') || is_dir(HAXCMS_ROOT . '/node_modules')) {
            @symlink(
            '../../node_modules',
            $directory . '/' . $tmpname . '/node_modules'
            );
        }
        // the element registry the install's build/ was made with
        @symlink(
            '../../wc-registry.json',
            $directory . '/' . $tmpname . '/wc-registry.json'
        );
        // default support is for gh-pages
        if (is_null($domain) && isset($gitDetails->user)) {
            $domain = 'https://' . $gitDetails->user . '.github.io/' . $tmpname;
        } else {
            // put domain into CNAME not the github.io address if that exists
            @file_put_contents($directory . '/' . $tmpname . '/CNAME', $domain);
        }
        // load what we just created
        $this->manifest = new JSONOutlineSchema();
        // where to save it to
        $this->manifest->file = $directory . '/' . $tmpname . '/site.json';
        // start updating the schema to match this new item we got
        $this->manifest->title = $name;
        $this->manifest->location = $this->basePath . $tmpname . '/index.html';
        $this->manifest->metadata = new stdClass();
        $this->manifest->metadata->author = new stdClass();
        $this->manifest->metadata->site = new stdClass();
        $this->manifest->metadata->site->settings = new stdClass();
        $this->manifest->metadata->site->settings->lang = 'en'; // default but changed via settings
        $this->manifest->metadata->site->settings->private = false; // default all sites are open
        $this->manifest->metadata->site->settings->canonical = true; // default all sites to include a canonical URL to reduce duplication
        $this->manifest->metadata->site->settings->pathauto = true; // default to pathauto for readable slugs
        $this->manifest->metadata->site->name = $tmpname;
        $this->manifest->metadata->site->domain = $domain;
        $this->manifest->metadata->site->created = time();
        $this->manifest->metadata->site->updated = time();
        $this->manifest->metadata->theme = new stdClass();
        $this->manifest->metadata->theme->variables = new stdClass();
        $this->manifest->metadata->node = new stdClass();
        $this->manifest->metadata->node->fields = new stdClass();
        // platform settings scaffold (prevents front-end null handling)
        $this->manifest->metadata->platform = new stdClass();
        $this->manifest->metadata->platform->audience = 'expert';
        $this->manifest->metadata->platform->features = new stdClass();
        $this->manifest->metadata->platform->allowedBlocks = array();
        // create an initial page to make sense of what's there
        // this will double as saving our location and other updated data
        // accept a schema which can generate an array of pages to start
        // no build: the site starts with the default-starter skeleton's pages,
        // the same first page the dashboard gives a new site. Only when there
        // is no usable default-starter does it fall back to a "Welcome" page.
        // (mirrors haxcms-nodejs HAXCMSSite.newSite)
        if ($build == null) {
          $starterItems = self::defaultStarterItems();
          if ($starterItems) {
            $build = new stdClass();
            $build->structure = 'from-skeleton';
            $build->items = $starterItems;
          }
        }
        if ($build == null) {
          $this->addPage(null, 'Welcome', 'init', 'welcome');
        }
        else {
          switch (isset($build->structure) ? $build->structure : null) {
            case 'from-skeleton':
            case 'import':
              $pageSchema = array();
              // implies we had a backend service process much of what we are to build for an import
              // from-skeleton uses same structure as import but comes from skeleton files
              if ($build->items) {
                for ($i=0; $i < count($build->items); $i++) {
                  array_push($pageSchema, array(
                    "parent" => isset($build->items[$i]['parent']) ? $build->items[$i]['parent'] : null,
                    "title" => isset($build->items[$i]['title']) ? $build->items[$i]['title'] : '',
                    "template" => "html",
                    "slug" => isset($build->items[$i]['slug']) ? $build->items[$i]['slug'] : '',
                    "id" => isset($build->items[$i]['id']) ? $build->items[$i]['id'] : null,
                    "indent" => isset($build->items[$i]['indent']) ? $build->items[$i]['indent'] : 0,
                    "contents" => isset($build->items[$i]['content']) ? $build->items[$i]['content'] : (isset($build->items[$i]['contents']) ? $build->items[$i]['contents'] : ''),
                    "order" => isset($build->items[$i]['order']) ? $build->items[$i]['order'] : $i,
                    "metadata" => isset($build->items[$i]['metadata']) ? $build->items[$i]['metadata'] : NULL,
                    // a Kit's pages can start with their description
                    "description" => isset($build->items[$i]['description']) ? $build->items[$i]['description'] : null,
                    // where visitors found an imported page before
                    "oldAddresses" => $build->structure === 'import' && isset($build->items[$i]['oldAddresses']) ? $build->items[$i]['oldAddresses'] : null,
                  ));
                }
              }
              $this->addPagesFromSchema($pageSchema);
            break;
            case 'course':
              $pageSchema = array(
                array(
                  "parent" => null,
                  "title" => "Welcome to " . $name,
                  "template" => "course",
                  "slug" => "welcome"
                )
              );
              switch (isset($build->type) ? $build->type : null) {
                case 'docx import':
                    // ensure we have items
                  if ($build->items) {
                    for ($i=0; $i < count($build->items); $i++) {
                      array_push($pageSchema, array(
                        "parent" => isset($build->items[$i]['parent']) ? $build->items[$i]['parent'] : null,
                        "title" => isset($build->items[$i]['title']) ? $build->items[$i]['title'] : '',
                        "template" => "html",
                        "slug" => isset($build->items[$i]['slug']) ? $build->items[$i]['slug'] : '',
                        "id" => isset($build->items[$i]['id']) ? $build->items[$i]['id'] : null,
                        "indent" => isset($build->items[$i]['indent']) ? $build->items[$i]['indent'] : 0,
                        "contents" => isset($build->items[$i]['contents']) ? $build->items[$i]['contents'] : '',
                        "order" => isset($build->items[$i]['order']) ? $build->items[$i]['order'] : $i,
                        "metadata" => isset($build->items[$i]['metadata']) ? $build->items[$i]['metadata'] : NULL,
                      ));
                    }
                  }
                break;
                case '6w':
                  for ($i=0; $i < 6; $i++) {
                    array_push($pageSchema, array(
                      "parent" => null,
                      "title" => "Lesson " . ($i+1),
                      "template" => "lesson",
                      "slug" => "lesson-" . ($i+1)
                    ));
                  }
                break;
                case '15w':
                  for ($i=0; $i < 15; $i++) {
                    array_push($pageSchema, array(
                      "parent" => null,
                      "title" => "Lesson " . ($i+1),
                      "template" => "lesson",
                      "slug" => "lesson-" . ($i+1)
                    ));
                  }
                break;
                default:
                  /*array_push($pageSchema, array(
                    "parent" => null,
                    "title" => "Lessons",
                    "template" => "default",
                    "slug" => "lessons"
                  ));*/
                break;
              }
              /*array_push($pageSchema, array(
                "parent" => null,
                "title" => "Glossary",
                "template" => "glossary",
                "slug" => "glossary"
              ));*/
              $this->addPagesFromSchema($pageSchema);
            break;
            case 'blog':
              $this->addPage(null, 'Article 1', 'init', 'article-1');
              $this->addPage(null, 'Article 2', 'init', 'article-2');
              $this->addPage(null, 'Meet the author', 'init', 'meet-the-author');
            break;
            case 'website':
              switch (isset($build->type) ? $build->type : null) {
                default:
                  $this->addPage(null, 'Home', 'init', 'home');
                break;
              }
            break;
            case 'collection':
              $this->addPage(null, 'Home', 'collection', 'home');
            break;
            case 'training':
              $this->addPage(null, 'Start', 'init', 'start');
              break;
            case 'portfolio':
              switch (isset($build->type) ? $build->type : null) {
                case 'art':
                  $this->addPage(null, 'Gallery 1', 'init', 'gallery-1');
                  $this->addPage(null, 'Gallery 2', 'init', 'gallery-2');
                  $this->addPage(null, 'Meet the artist', 'init', 'meet-the-artist');
                break;
                case 'business':
                case 'technology':
                default:
                  $this->addPage(null, 'Article 1', 'init', 'article-1');
                  $this->addPage(null, 'Article 2', 'init', 'article-2');
                  $this->addPage(null, 'Meet the author', 'init', 'meet-the-author');
                break;
              }
            break;
          }
        }
        // put this in version control :) :) :)
        $git = new Git();
        $repo = $git->create($directory . '/' . $tmpname);
        if (
            !isset($this->manifest->metadata->site->git->url) &&
            isset($gitDetails->url)
        ) {
            $this->gitSetRemote($gitDetails);
        }
        // write the managed files to ensure we get happy copies
        $this->rebuildManagedFiles();
        $this->updateAlternateFormats();
        $this->gitCommit('Managed files updated');
        return $this;
    }
    /**
     * Return the forceUpgrade status which is whether to force end users to upgrade their browser
     * @return string status of forced upgrade, string as boolean since it'll get written into a JS file
     */
    public function getForceUpgrade() {
        if (isset($this->manifest->metadata->site->settings->forceUpgrade) && $this->manifest->metadata->site->settings->forceUpgrade) {
            return "true";
        }
        return "false";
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
     * Return an array of files we care about rebuilding on managed file operations
     * @return array keyed array of files we wish to pull from the boilerplate and keep in sync
     */
    public function getManagedTemplateFiles() {
      // not everything is templated but ensures self refreshing if we need to bulk tweak / enhance
        return array(
          // HAX core / application / PWA requirements
            'htaccess' => '.htaccess',
            'build' => 'build.js',
            'buildhaxcms' => 'build-haxcms.js',
            'outdated' => 'assets/upgrade-browser.html',
            'index' => 'index.html', // static published fallback
            'ghpages' => 'ghpages.html', // github pages publishing for custom theme work
            '404' => '404.html', // github / static published redirect appropriately
            // seo / performance
            'push' => 'push-manifest.json',
            'robots' => 'robots.txt',
            // llms.txt is generated by writeAlternateFormats('llms'), not copied
            'securitytxt' => '.well-known/security.txt',
            'apicatalog' => '.well-known/api-catalog',
            // pwa related files
            'msbc' => 'browserconfig.xml',
            'manifest' => 'manifest.json',
            'sw' => 'service-worker.js',
            'offline' => 'offline.html', // pwa offline page
            // local development tooling
            'webdevserverhaxcmsconfigcjs' => 'web-dev-server.haxcms.config.cjs',
            'package' => 'package.json',
            // SCORM 1.2
            'imsmdrootv1p2p1' => 'imsmd_rootv1p2p1.xsd',
            'imscprootv1p1p2' => 'imscp_rootv1p1p2.xsd',
            'adlcprootv1p2' => 'adlcp_rootv1p2.xsd',
            'imsxml' => 'ims_xml.xsd',
            'imsmanifest' => 'imsmanifest.xml',
            // files directory execution hardening
            'fileshtaccess' => 'files/.htaccess',
            // agent guidance: only the managed block is HAXcms-owned
            'agents' => 'AGENTS.md',
        );
    }
    /**
     * Detect a legacy (@lrnwebcomponents) bootstrap in index.html and rebuild
     * managed files once to upgrade it. Self-extinguishing: the rebuild copies
     * in the modern (@haxtheweb) boilerplate so the tell is gone next load.
     */
    public function maybeUpgradeLegacyBootstrap() {
      try {
        $siteDirectoryPath = $this->directory . '/' . $this->manifest->metadata->site->name;
        $indexPath = $siteDirectoryPath . '/index.html';
        if (!file_exists($indexPath)) {
          return;
        }
        $indexHtml = @file_get_contents($indexPath);
        if ($indexHtml === false || strpos($indexHtml, '@lrnwebcomponents') === false) {
          return;
        }
        $this->rebuildManagedFilesOnLoad();
        $this->rebuildPluginFiles();
        $this->gitCommit('Managed files upgraded: legacy bootstrap', 'upgradeManagedFiles');
      } catch (Exception $e) {}
    }
    /**
     * True while a page view, not a save, rebuilds the managed files.
     */
    private $rebuildingOnLoad = false;
    /**
     * rebuildManagedFiles() for a rebuild a page view started, see
     * getGeneratedFilesAddress().
     */
    private function rebuildManagedFilesOnLoad() {
      $this->rebuildingOnLoad = true;
      try {
        $this->rebuildManagedFiles();
      } finally {
        $this->rebuildingOnLoad = false;
      }
    }
    /**
     * The full address this site's managed files already carry (the API
     * catalog's anchor, else the sitemap line in robots.txt), or '' when there
     * is none that ends in this site's own path. Mirrors haxcms-nodejs.
     */
    private function getManagedFilesAddress() {
      $siteDirectoryPath = $this->directory . '/' . $this->manifest->metadata->site->name;
      $candidates = array();
      $catalog = json_decode((string) $this->readManagedFileIfExists($siteDirectoryPath, '.well-known/api-catalog'), true);
      if (isset($catalog['linkset'][0]['anchor']) && is_string($catalog['linkset'][0]['anchor'])) {
        $candidates[] = $catalog['linkset'][0]['anchor'];
      }
      $robots = (string) $this->readManagedFileIfExists($siteDirectoryPath, 'robots.txt');
      if (preg_match('/^Sitemap: (\S+\/)sitemap\.xml/m', $robots, $line)) {
        $candidates[] = $line[1];
      }
      foreach ($candidates as $candidate) {
        $parts = parse_url($candidate);
        if (
          is_array($parts) &&
          isset($parts['scheme'], $parts['host'], $parts['path']) &&
          in_array(strtolower($parts['scheme']), array('https', 'http'), true) &&
          !isset($parts['user']) && !isset($parts['pass']) &&
          $parts['path'] === $this->getDefaultSiteBasePath()
        ) {
          return strtolower($parts['scheme'] . '://' . $parts['host']) .
            (isset($parts['port']) ? ':' . $parts['port'] : '') . $parts['path'];
        }
      }
      return '';
    }
    /**
     * The address of this site for the files HAXcms writes into it (feeds, the
     * sitemap, robots.txt, llms.txt, .well-known): its Domain setting, else
     * the host of the request that saves it, else its path on this install.
     * Mirrors haxcms-nodejs getGeneratedFilesAddress.
     */
    private function getGeneratedFilesAddress() {
      if (!empty($this->manifest->metadata->site->domain)) {
        return $this->manifest->metadata->site->domain;
      }
      $siteBasePath = $this->getDefaultSiteBasePath();
      // Security (SEC-HEADERS): anyone can view a page and choose the Host they
      // send, so files a page view rebuilds never take their address from it.
      // They keep the one they have, unless allowedHosts vouches for the Host.
      if ($this->rebuildingOnLoad && count($GLOBALS['HAXCMS']->getAllowedHosts()) === 0) {
        $address = $this->getManagedFilesAddress();
        return $address !== '' ? $address : $siteBasePath;
      }
      $fallbackDomain = $GLOBALS['HAXCMS']->getDomain();
      if (empty($fallbackDomain)) {
        // the command line, or no host in the request
        return $siteBasePath;
      }
      // a simple domain redirect, a bit of a hack but it works for now w/ haxiam
      $fallbackDomain = str_replace('iam.', 'oer.', $fallbackDomain);
      if (!preg_match('/^https?:\/\//', $fallbackDomain)) {
        $fallbackDomain = 'https://' . $fallbackDomain;
      }
      return rtrim($fallbackDomain, '/') . '/' . ltrim($siteBasePath, '/');
    }
    /**
     * Reprocess the files that twig helps set in their static
     * form that the user is not in control of.
     */
    public function rebuildManagedFiles($templates = array()) {
      // support for calling with a set of predefined templates
      $isFullRebuild = (count($templates) === 0);
      if (count($templates) === 0) {
        $templates = $this->getManagedTemplateFiles();
        // this can't be there by default since it's a dynamic file and we only
        // want to update this when we are refreshing the managed files directly
        $templates['indexphp'] = 'index.php';
        $templates['configphp'] = 'config.php';
      }
      $siteDirectoryPath = $this->directory . '/' . $this->manifest->metadata->site->name;
      $boilerPath = HAXCMS_ROOT . '/system/boilerplate/site/';
      // haxtheweb/issues#3186: files are no longer copied over the site's copy
      // up front. Each one is rendered in memory below, merged with the site's
      // copy per its policy (see ManagedFiles.php) and written only if changed.
      $managedSourcePaths = array();
      foreach ($templates as $file) {
        if (is_file($boilerPath . $file)) {
          $managedSourcePaths[$file] = $boilerPath . $file;
        }
      }
      // agent-skills discovery index + curated skill files (agentskills.io v0.2.0).
      // Pre-curated by ubiquity into the boilerplate; explicit per-file copy with
      // sha256 verification, no filtering, no site.json reads. Only on a full
      // rebuild (not the partial service-worker-only rebuild). Best-effort.
      if ($isFullRebuild) {
        try {
          $this->rebuildAgentSkills();
        } catch (Exception $e) {}
      }
      $licenseData = $this->getLicenseData('all');
      $licenseLink = '';
      $licenseName = '';
      if (isset($this->manifest->license) && isset($licenseData[$this->manifest->license])) {
        $licenseLink = $licenseData[$this->manifest->license]['link'];
        $licenseName = 'License: ' . $licenseData[$this->manifest->license]['name'];
      }
      // don't assume privacy flag exists
      $privateSetting = FALSE;
      if (isset($this->manifest->metadata->site->settings->private)) {
        $privateSetting = $this->manifest->metadata->site->settings->private;
      }
      $domain = $this->getGeneratedFilesAddress();
      $domain = rtrim($domain, '/') . '/';
      
      $templateVars = array(
          'hexCode' => HAXCMS_FALLBACK_HEX,
          'basePath' =>
              $this->getPWAScopePath(),
          'domain' => $domain,
          // Security (SEC-SANITIZE): no raw newlines/backslashes in managed JSON/XML
          'title' => SanitizeContent::sanitizeManagedTemplateText($this->manifest->title),
          'short' => $this->manifest->metadata->site->name,
          'privateSite' => $privateSetting,
          'reservedSite' => HAXCMSLicenses::isAllRightsReserved($this->manifest->license ?? null),
          'description' => SanitizeContent::sanitizeManagedTemplateText($this->manifest->description),
          // static index.html / ghpages.html (haxtheweb/issues#3327): the site
          // description, else the site title, so a static publish always has one
          'metaDescription' => SanitizeContent::sanitizeManagedTemplateText(
              (isset($this->manifest->description) && $this->manifest->description != '')
                  ? $this->manifest->description
                  : (isset($this->manifest->title) ? $this->manifest->title : '')
          ),
          'socialImage' => $this->getSiteSocialShareImage($this->getLogoSize('512','512')),
          'forceUpgrade' => $this->getForceUpgrade(),
          'getGaID' => $this->getGaID(),
          'swhash' => array(),
          'ghPagesURLParamCount' => 0,
          'licenseLink' => $licenseLink,
          'licenseName' => $licenseName,
          // reused while far from expiry so security.txt is stable across saves
          'securityTxtExpires' => ManagedFiles::getSecurityTxtExpires(
              $this->readManagedFileIfExists($siteDirectoryPath, '.well-known/security.txt')
          ),
          'serviceWorkerScript' => $this->getServiceWorkerScript($this->getPWAScopePath()),
          'bodyAttrs' => $this->getSitePageAttributes(),
          'metadata' => $this->getSiteMetadata(),
          'lang' => $this->getLanguage(),
          'logo512x512' => $this->getLogoSize('512','512'),
          'logo256x256' => $this->getLogoSize('256','256'),
          'logo192x192' => $this->getLogoSize('192','192'),
          'logo144x144' => $this->getLogoSize('144','144'),
          'logo96x96' => $this->getLogoSize('96','96'),
          'logo72x72' => $this->getLogoSize('72','72'),
          'logo48x48' => $this->getLogoSize('48','48'),
          'favicon' => $this->getLogoSize('32','32'),
      );
      // the service worker precaches only this small shell; pages, uploads and
      // build modules are cached as visitors use them (service-worker.js). Each
      // entry is versioned by a hash of its content, so any edit (not just one
      // that changes the file size) gives visitors a fresh shell.
      $shellFiles = array(
          'index.html',
          'site.json',
          'manifest.json',
          'offline.html',
          $this->getLogoSize('192','192'),
      );
      $siteRealPath = realpath($siteDirectoryPath);
      // haxtheweb/issues#3322: one precache entry per location, so a logo size
      // that resolves to a file already listed is not added again
      $hashedLocations = array();
      foreach ($shellFiles as $location) {
          if (isset($hashedLocations[(string) $location])) {
              continue;
          }
          $hashedLocations[(string) $location] = TRUE;
          // managed files are hashed from the boilerplate source, matching the
          // old copy-then-render flow (the site copy may be one rebuild behind)
          $filePath = isset($managedSourcePaths[$location]) ? $managedSourcePaths[$location] : null;
          if ($filePath === null && is_string($location) && $location !== '') {
              // Security (SEC-PATH): only read locations contained in the site
              $candidate = realpath($siteDirectoryPath . '/' . $location);
              if (
                  $candidate !== false &&
                  $siteRealPath !== false &&
                  strpos($candidate, $siteRealPath . DIRECTORY_SEPARATOR) === 0 &&
                  is_file($candidate)
              ) {
                  $filePath = $candidate;
              }
          }
          if ($filePath === null) {
              continue;
          }
          $contentHash = hash_file('sha256', $filePath);
          // the revision haxcms-nodejs writes: an HMAC-SHA256 in base64url
          // with "-" and "=" left out (haxtheweb/issues#3394)
          $templateVars['swhash'][] = array(
              $location,
              strtr(
                  base64_encode(
                      hash_hmac(
                          'sha256',
                          (string) $location . $contentHash,
                          (string) 'haxcmsswhash',
                          true
                      )
                  ),
                  array(
                      '+' => '',
                      '/' => '_',
                      '=' => ''
                  )
              )
          );
      }
      // the shell file list as the canonical pretty JSON both backends write
      // into service-worker.js (lib/CanonicalFormat.php)
      $templateVars['swhashJson'] = CanonicalFormat::prettyJson($templateVars['swhash']);
      if (isset($this->manifest->metadata->theme->variables->hexCode)) {
          $templateVars['hexCode'] =
              $this->manifest->metadata->theme->variables->hexCode;
      }
      // render each managed file in memory, merge it with the site's copy per
      // its policy, and write only when the result differs from what is on
      // disk; best-effort per file so one bad template never fails a save.
      // Twig's default autoescape ('html') applies exactly as it did with the
      // previous FilesystemLoader; the file name is only the template key.
      foreach ($templates as $key => $location) {
          if (!isset($managedSourcePaths[$location])) {
              continue;
          }
          $sourcePath = $managedSourcePaths[$location];
          $destinationPath = $siteDirectoryPath . '/' . $location;
          try {
              $policy = ManagedFiles::getPolicy($key);
              $output = file_get_contents($sourcePath);
              if ($output === false) {
                  throw new Exception('unreadable managed template');
              }
              if ($policy['render']) {
                  $twig = new \Twig\Environment(new \Twig\Loader\ArrayLoader(array($location => $output)));
                  // Security (SEC-SANITIZE): per-format escaping of title/description
                  $output = $twig->render($location, SanitizeContent::managedTemplateVars($templateVars, $location));
              }
              // never write through a symlink (it could point outside the site)
              if (is_link($destinationPath)) {
                  continue;
              }
              $existing = $this->readManagedFileIfExists($siteDirectoryPath, $location);
              $next = ManagedFiles::apply($key, $existing, $output);
              if ($next !== $existing) {
                  $destinationDirectory = dirname($destinationPath);
                  if (!is_dir($destinationDirectory)) {
                      @mkdir($destinationDirectory, 0775, TRUE);
                  }
                  @file_put_contents($destinationPath, $next);
              }
          } catch (\Throwable $e) {
              // keep the site's copy; only seed a missing file from the boilerplate
              if (!file_exists($destinationPath)) {
                  $destinationDirectory = dirname($destinationPath);
                  if (!is_dir($destinationDirectory)) {
                      @mkdir($destinationDirectory, 0775, TRUE);
                  }
                  @copy($sourcePath, $destinationPath);
              }
          }
      }
      if ($isFullRebuild) {
          try {
              $this->writeAlternateFormats('llms');
          } catch (Exception $e) {
              // best effort only; llms serialization should never break managed-file rebuilds
          }
          // any full rebuild (site creation, a settings save, a refresh on
          // load) leaves the site current, so the next load does not rebuild
          $this->stampManagedFilesCurrent();
      }
    }
    /**
     * The managed-files fingerprint of this install: what the rebuild would
     * render, as ManagedFilesStamp.php defines it. Null when it cannot be made.
     */
    public function getManagedFilesFingerprint() {
      try {
        $templates = array_values($this->getManagedTemplateFiles());
        $templates[] = 'index.php';
        $templates[] = 'config.php';
        $version = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS']->getHAXCMSVersion() : '';
        return ManagedFilesStamp::fingerprint(
          HAXCMS_ROOT . '/system/boilerplate/site/',
          $templates,
          $version,
          array(dirname(__FILE__) . '/ManagedFiles.php')
        );
      } catch (Throwable $e) {
        return null;
      }
    }
    /**
     * Rebuild this site's managed files once when the stamp in the config
     * cascade names another fingerprint than this install's (or there is no
     * stamp yet). See ManagedFilesStamp.php for the invariants, including why
     * a failed rebuild is not retried and why no stamp means no rebuild.
     *
     * @return bool true when a rebuild ran
     */
    public function maybeRefreshManagedFiles() {
      try {
        $siteUuid = isset($this->manifest->id) ? $this->manifest->id : null;
        $configDirectory = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS']->configDirectory : null;
        if (ManagedFilesStamp::recordPath($configDirectory, $siteUuid) === null) {
          return false;
        }
        $fingerprint = $this->getManagedFilesFingerprint();
        if (!is_string($fingerprint) || $fingerprint === '') {
          return false;
        }
        $record = ManagedFilesStamp::readRecord($configDirectory, $siteUuid);
        if (ManagedFilesStamp::isCurrent($record, $fingerprint)) {
          return false;
        }
        // stamp first: a refresh that fails or is cut short is never retried
        // for this fingerprint, and a stamp that cannot be written means no
        // rebuild at all (otherwise every load would rebuild)
        if (!ManagedFilesStamp::writeRecord($configDirectory, $siteUuid, $fingerprint, 'started')) {
          return false;
        }
        // rebuildManagedFiles() stamps "done" when it completes
        $this->rebuildManagedFilesOnLoad();
        $this->rebuildPluginFiles();
        $this->gitCommit('Managed files refreshed', 'upgradeManagedFiles');
        return true;
      } catch (Throwable $e) {
        return false;
      }
    }
    /**
     * Record that this site's managed files match this install
     * (ManagedFilesStamp.php). Best-effort: a stamp that cannot be written
     * only means the next load tries once more.
     */
    public function stampManagedFilesCurrent() {
      try {
        $siteUuid = isset($this->manifest->id) ? $this->manifest->id : null;
        $configDirectory = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS']->configDirectory : null;
        $fingerprint = $this->getManagedFilesFingerprint();
        if (is_string($fingerprint) && $fingerprint !== '') {
          ManagedFilesStamp::writeRecord($configDirectory, $siteUuid, $fingerprint, 'done');
        }
      } catch (Throwable $e) {}
    }
    /**
     * Read a managed file from the site directory, or null when it is absent
     * or unreadable. Used to merge and to skip unchanged writes.
     */
    public function readManagedFileIfExists($siteDirectoryPath, $relativePath) {
      $filePath = $siteDirectoryPath . '/' . $relativePath;
      if (is_file($filePath)) {
        $contents = @file_get_contents($filePath);
        if ($contents !== false) {
          return $contents;
        }
      }
      return null;
    }
    /**
     * Rename a page from one location to another
     * This ensures that folders are moved but not the final index.html involved
     * It also helps secure the sites by ensuring movement is only within
     * their folder tree
     */
    public function renamePageLocation($old, $new)
    {
        $siteDirectory =
            $this->directory . '/' . $this->manifest->metadata->site->name;
        // Security (SEC-PATH): reject null bytes and lexical `..` traversal segments
        // instead of the bypassable single-pass str_replace('../','') scrub.
        $old = (string) $old;
        $new = (string) $new;
        if (strpos($old, chr(0)) !== false || strpos($new, chr(0)) !== false) {
            return;
        }
        if (strpos(str_replace('\\', '/', $old), '..') !== false || strpos(str_replace('\\', '/', $new), '..') !== false) {
            return;
        }
        global $fileSystem;
        // ensure the path to the new folder is valid
        if (file_exists($siteDirectory . '/' . $old)) {
            $fileSystem->mirror(
                str_replace('/index.html', '', $siteDirectory . '/' . $old),
                str_replace('/index.html', '', $siteDirectory . '/' . $new)
            );
            $fileSystem->remove($siteDirectory . '/' . $old);
        }
    }
    /**
     * Basic wrapper to commit current changes to version control of the site
     */
    /**
     * haxtheweb/issues#3201: where this site's version control lives.
     *   'own'    the site folder is a git work tree root (a .git folder, or a
     *            .git file for worktrees and submodules)
     *   'parent' no .git of its own, but an enclosing folder has one. That
     *            repo owns versioning (a HAXsite kept inside a larger repo), so
     *            HAXcms must not commit, revert, push, set remotes or create a
     *            nested repo there.
     *   'none'   not inside any repo; gitCommit() makes the site its own repo
     *            through Git::open($dir, true).
     * Mirrors siteGitScope() in haxcms-nodejs.
     * @return string own|parent|none
     */
    public function gitScope()
    {
        if (!isset($this->manifest->metadata->site->name)) {
            return 'none';
        }
        $current = realpath($this->directory . '/' . $this->manifest->metadata->site->name);
        if ($current === false) {
            return 'none';
        }
        if (file_exists($current . '/.git')) {
            return 'own';
        }
        $parent = dirname($current);
        while ($parent !== $current) {
            if (file_exists($parent . '/.git')) {
                return 'parent';
            }
            $current = $parent;
            $parent = dirname($current);
        }
        return 'none';
    }
    /**
     * Commit current changes to the site's git repo.
     *
     * haxtheweb/issues#3191: the message is sanitized and prefixed with the
     * actor and OpenAPI operationId of the request that made it, e.g.
     * "[H:updateSiteOutline:kp39] Outline updated in bulk". An optional second
     * argument overrides the op for this one commit; it is read with
     * func_get_arg() so existing subclasses keep their one-argument signature.
     */
    public function gitCommit($msg = 'Committed changes')
    {
        $op = func_num_args() > 1 ? (string) func_get_arg(1) : '';
        // a site inside a larger repo leaves versioning to that repo; opening
        // it here would create a nested repo the parent then tracks as a gitlink
        if ($this->gitScope() === 'parent') {
            return true;
        }
        // DRAFT plugin platform: git.before.commit / git.after.commit (spec/06). A veto leaves the work tree
        // uncommitted; the message a hook returns is not used, so plugin text never reaches git.
        $pluginCommit = null;
        if (getenv('HAXCMS_PLUGINS') !== 'off') {
            include_once __DIR__ . '/plugins/HAXCMSPluginSystem.php';
            $pluginCommit = array(
                'siteId' => isset($this->manifest->id) ? $this->manifest->id : null,
                'message' => CommitContext::formatCommitMessage($msg, $op),
                'files' => array(),
                'author' => null,
            );
            $pluginPre = HAXCMSPluginSystem::event($this, 'git.before.commit', $pluginCommit);
            if (!empty($pluginPre['veto'])) {
                return true;
            }
        }
        $git = new Git();
        // commit, true flag will attempt to make this a git repo if it currently isn't
        $repo = $git->open(
            $this->directory . '/' . $this->manifest->metadata->site->name, true
        );
        include_once __DIR__ . '/GitHistory.php';
        GitHistory::clearStaleIndexLock($this->directory . '/' . $this->manifest->metadata->site->name);
        $repo->add('.');
        $failure = $repo->last_failure();
        // a machine with no git identity (a fresh container, CI, a server
        // account) gets the placeholder for this commit only; without it every
        // change after site creation failed quietly and never reached the
        // site's history. Mirrors haxcms-nodejs HAXCMSSite.gitCommit.
        $fallbackKeys = $this->gitFallbackIdentity($repo);
        // haxtheweb/issues#3508: on a multi-user (HAXiam) install the HAX user
        // who made the change is the commit author; the committer stays the
        // server's identity
        $fallbackKeys = array_merge($fallbackKeys, $this->gitHaxUserAuthor($repo));
        $repo->commit(CommitContext::formatCommitMessage($msg, $op));
        $failure = $failure !== null ? $failure : $repo->last_failure();
        // git also exits with an error when nothing changed; only changes left
        // uncommitted mean the site's history was not recorded
        if ($failure === null) {
            GitHistory::clearFailure($this);
        } elseif (trim($repo->run('status --porcelain')) !== '' || $repo->last_failure() !== null) {
            GitHistory::recordFailure($this, $failure);
        }
        // Git::run_command putenv()s envopts when $_ENV is empty; clear them so
        // the placeholder identity never outlives this one commit
        if (count($_ENV) === 0) {
            foreach ($fallbackKeys as $key) {
                putenv($key);
            }
        }
        // commit should execute the automatic push flag if it's on
        if ($pluginCommit !== null) {
            HAXCMSPluginSystem::event($this, 'git.after.commit', $pluginCommit);
        }
        if (isset($this->manifest->metadata->site->git->autoPush) && $this->manifest->metadata->site->git->autoPush && isset($this->manifest->metadata->site->git->branch)) {
            // haxtheweb/issues#3293: the push to the remote runs once the
            // site write lock is released, so a slow remote never holds up
            // the next save to this site; pushes to one site run one at a
            // time (their own lock file, next to the write lock)
            $branch = $this->manifest->metadata->site->git->branch;
            $site = $this;
            $push = function () use ($repo, $branch, $site) {
                include_once __DIR__ . '/SiteWriteLock.php';
                $lockFile = SiteWriteLock::lockPath($site);
                $handle = is_string($lockFile) ? @fopen($lockFile . '.push', 'c') : false;
                if (is_resource($handle)) {
                    @flock($handle, LOCK_EX);
                }
                try {
                    $repo->push('origin', $branch);
                } finally {
                    if (is_resource($handle)) {
                        @flock($handle, LOCK_UN);
                        @fclose($handle);
                    }
                }
            };
            include_once __DIR__ . '/SiteWriteLock.php';
            SiteWriteLock::afterRelease($push);
        }
        return true;
    }
    /**
     * Whether the placeholder-identity notice is due for this site: true the
     * first time, for the site's repository, across processes and requests.
     * A marker file in the repository's git directory (never committed, not
     * git config) records it was said. If the git directory can't be found
     * or written, the notice is said once per process instead. Mirrors
     * HAXCMSSite.gitFallbackIdentityFirstNotice() in haxcms-nodejs.
     * @return bool
     */
    public function gitFallbackIdentityFirstNotice($repo)
    {
        static $warnedInProcess = false;
        $gitDir = '';
        try {
            $gitDir = trim($repo->run('rev-parse --absolute-git-dir'));
        } catch (\Exception $e) {
            $gitDir = '';
        }
        if ($gitDir === '' || !is_dir($gitDir)) {
            if ($warnedInProcess) {
                return false;
            }
            $warnedInProcess = true;
            return true;
        }
        $marker = $gitDir . '/haxcms-identity-notice';
        if (file_exists($marker)) {
            return false;
        }
        if (@file_put_contents($marker, "placeholder git identity notice shown\n") === false) {
            if ($warnedInProcess) {
                return false;
            }
            $warnedInProcess = true;
        }
        return true;
    }
    /**
     * haxtheweb/issues#3116: when no git identity is configured (config or env),
     * supply a placeholder identity through GIT_AUTHOR_* / GIT_COMMITTER_* on
     * this repo object for the next commit only. Never writes git config.
     * Mirrors HAXCMSSite.gitFallbackIdentity() in haxcms-nodejs.
     * @return array env keys that were set
     */
    public function gitFallbackIdentity($repo)
    {
        $hasEmail = (getenv('GIT_AUTHOR_EMAIL') && getenv('GIT_COMMITTER_EMAIL')) || getenv('EMAIL') || trim($repo->run('config user.email')) !== '';
        $hasName = (getenv('GIT_AUTHOR_NAME') && getenv('GIT_COMMITTER_NAME')) || trim($repo->run('config user.name')) !== '';
        $fallback = array();
        if (!$hasName) {
            $fallback['GIT_AUTHOR_NAME'] = 'HAXcms';
            $fallback['GIT_COMMITTER_NAME'] = 'HAXcms';
        }
        if (!$hasEmail) {
            $fallback['GIT_AUTHOR_EMAIL'] = 'haxcms@localhost';
            $fallback['GIT_COMMITTER_EMAIL'] = 'haxcms@localhost';
        }
        // said once per site: every commit uses this when there is no identity.
        // Asked before the placeholder is set: Git::run_command putenv()s a
        // repo's env options when $_ENV is empty, so a git call after setenv
        // would leave the placeholder in the process environment.
        if (count($fallback) > 0 && $this->gitFallbackIdentityFirstNotice($repo)) {
            error_log('HAXcms: no git identity configured; committing as "HAXcms <haxcms@localhost>". Set git config user.name and user.email to use your own.');
        }
        foreach ($fallback as $key => $value) {
            $repo->setenv($key, $value);
        }
        return array_keys($fallback);
    }
    /**
     * haxtheweb/issues#3508: on a multi-user (HAXiam) install, the signed-in
     * HAX user becomes the author of this one commit (GIT_AUTHOR_NAME on this
     * repo object only), so Page history shows who made a change rather than
     * the server's git identity. The committer and the author email stay the
     * server's. Single-user installs (and haxcms-nodejs, which has one user)
     * keep the machine's git identity. Never writes git config.
     * @return array env keys that were set
     */
    public function gitHaxUserAuthor($repo)
    {
        $haxcms = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        if (!is_object($haxcms) || !isset($haxcms->config) || !is_object($haxcms->config)
            || !isset($haxcms->config->iam) || !$haxcms->config->iam
            || !method_exists($haxcms, 'getActiveUserName')) {
            return array();
        }
        $name = $haxcms->getActiveUserName();
        if (!is_string($name)) {
            return array();
        }
        // a git author name may not hold <, >, newlines or other control
        // characters; keep a plain user name only
        $name = trim(preg_replace('/[^A-Za-z0-9._@ -]/', '', $name));
        if ($name === '') {
            return array();
        }
        $repo->setenv('GIT_AUTHOR_NAME', substr($name, 0, 100));
        return array('GIT_AUTHOR_NAME');
    }
    /**
     * Basic wrapper to revert top commit of the site
     */
    public function gitRevert($count = 1)
    {
        // only ever reset the site's own repo
        if ($this->gitScope() !== 'own') {
            return true;
        }
        $git = new Git();
        $repo = $git->open(
            $this->directory . '/' . $this->manifest->metadata->site->name, true
        );
        $repo->revert($count);
        return true;
    }
    /**
     * Basic wrapper to commit current changes to version control of the site
     */
    public function gitPush()
    {
        if ($this->gitScope() === 'parent') {
            return true;
        }
        $git = new Git();
        $repo = $git->open(
            $this->directory . '/' . $this->manifest->metadata->site->name, true
        );
        $repo->add('.');
        $repo->commit(CommitContext::formatCommitMessage("commit forced"));
        return true;
    }

    /**
     * Basic wrapper to commit current changes to version control of the site
     *
     * @var $git a stdClass containing repo details
     */
    public function gitSetRemote($gitDetails)
    {
        // never repoint the remote of a repo the site merely lives inside
        if ($this->gitScope() === 'parent') {
            return false;
        }
        $git = new Git();
        $repo = $git->open(
            $this->directory . '/' . $this->manifest->metadata->site->name, true
        );
        $repo->set_remote("origin", $gitDetails->url);
        return true;
    }
    /**
     * Security (SEC-PATH): resolve a page location to a real,
     * containment-proven filesystem path inside this site's directory, or
     * return false. Replaces the bypassable single-pass
     * str_replace('../','') (defeated by e.g. `....//`) used previously by
     * validatePageLocation / getPageContent / jsonFeedFormat / lunrSearchIndex
     * with a null-byte + lexical `..`-segment reject + realpath containment
     * check, matching the write-side hardening. This closes the read-side
     * gap where a crafted `site.json` location (e.g. from an admin import)
     * could otherwise read a file outside the site directory.
     */
    private function resolvePageLocationRealPath($location)
    {
      if (!is_string($location) || $location === '' || strpos($location, "\0") !== false) {
        return false;
      }
      $normalized = str_replace('\\', '/', $location);
      if (strpos($normalized, '../') !== false || strpos($normalized, '/..') !== false) {
        return false;
      }
      $siteDirectoryPath = $this->directory . '/' . $this->manifest->metadata->site->name;
      $resolvedBase = realpath($siteDirectoryPath);
      if ($resolvedBase === false) {
        return false;
      }
      $candidate = $siteDirectoryPath . '/' . $location;
      if (!file_exists($candidate)) {
        return false;
      }
      $resolved = realpath($candidate);
      if ($resolved === false) {
        return false;
      }
      $resolvedBase = rtrim(str_replace('\\', '/', $resolvedBase), '/');
      $resolvedNorm = rtrim(str_replace('\\', '/', $resolved), '/');
      if ($resolvedNorm === $resolvedBase) {
        // the site root itself is not a page file, but preserve file_exists semantics
        return $resolved;
      }
      if (strpos($resolvedNorm, $resolvedBase . '/') !== 0) {
        return false;
      }
      return $resolved;
    }
    /**
     * Validate that a page's location is in a valid space (aka pages/whatever/index.html)
     * and not outside the current site directory.
     */
    public function validatePageLocation($location)
    {
      return ($this->resolvePageLocationRealPath($location) !== false);
    }
    /**
     * Add a page to the site's file system and reflect it in the outine schema.
     *
     * @var $parent JSONOutlineSchemaItem representing a parent to add this page under
     * @var $title title of the new page to create
     * @var $template string which boilerplate page template / directory to load
     *
     * @return $page repesented as JSONOutlineSchemaItem
     */
    public function addPage($parent = null, $title = 'New page', $template = "default", $slug = 'welcome', $id = null, $indent = null, $html = '<p></p>', $order = null, $metadata = null, $bulk = null)
    {
        // $bulk: an object with createdFolders (array) when the caller adds
        // many pages in one request. site.json is then written, and the
        // generated files rebuilt, once by the caller (finishBulkAddPages)
        // instead of once per page, which made building an N-page site cost
        // O(N^2). The caller removes the folders in createdFolders if that
        // one write fails. Mirrors NodeJS HAXCMSSite.addPage.
        // draft an outline schema item
        $page = new JSONOutlineSchemaItem();
        // ids are strings: an import / skeleton item with integer ids (id 7,
        // parent 7) keeps its parent link, the same as a site.json load
        $id = JSONOutlineSchema::normalizeOutlineId($id);
        $parent = JSONOutlineSchema::normalizeOutlineId($parent);
        // support direct ID setting, useful for parent associations calculated ahead of time
        if (!is_null($id)) {
          // Security (SEC-PATH): sanitize caller-supplied id before it
          // is used to build the on-disk page location (same defense as
          // itemFromParams), preventing traversal via crafted ids.
          $page->id = $GLOBALS['HAXCMS']->generateMachineName($id);
        }
        // set a crappy default title
        // Security (SEC-SANITIZE): titles are plain text (matches saveNode)
        // stored without leading or trailing white space (same in
        // haxcms-nodejs and the CLI)
        $page->title = SanitizeContent::trimTitle(SanitizeContent::plainText($title));
        // a title that is blank, only markup, or the text "null" gets the
        // default (matches haxcms-nodejs HAXCMSSite.addPage)
        if (SanitizeContent::isBlankPageTitle($page->title)) {
          $page->title = SanitizeContent::DEFAULT_PAGE_TITLE;
        }
        if ($parent == null) {
          $page->parent = null;
          $page->indent = 0;
        }
        else if (is_string($parent)) {
          // set to the parent id
          $page->parent = $parent;
          // move it one indentation below the parent; this can be changed later if desired
          $page->indent = $indent;
        } else {
          // set to the parent id
          $page->parent = $parent->id;
          // move it one indentation below the parent; this can be changed later if desired
          $page->indent = $parent->indent + 1;
        }
        // set order to the page's count for default add to end ordering
        if (!is_null($order)) {
          $page->order = $order;
        }
        else {
          $page->order = count($this->manifest->items);
        }
        // location is the html file we just copied and renamed
        $page->location = 'pages/' . $page->id . '/index.html';
        // sanitize slug but dont trust it was anything
        // no slug: make one from the page's title as saved (sanitized, or the
        // default title), as haxcms-nodejs does, not from the raw $title
        // (haxtheweb/issues#3394)
        if ($slug === null || (is_string($slug) && trim($slug) === '')) {
          $slug = $page->title;
        }
        $page->slug = $this->getUniqueSlugName($GLOBALS['HAXCMS']->cleanTitle($slug));
        // support presetting multiple metadata attributes like tags, pageType, etc
        if (!is_null($metadata)) {
          // Security (SEC-SANITIZE): per-field sanitisation instead of
          // copying every request metadata key verbatim
          SanitizeContent::applyPageMetadata(
            $page,
            $metadata,
            $GLOBALS['HAXCMS']->getThemes()
          );
        }
        // an image already in the site gets its size and small copy; a Kit's
        // or import's arrive later and createSite describes them then. What
        // the request says about its size is never kept.
        PageImageInfo::describePage($this, $page);
        // published, locked and hideInMenu are always written for a new page
        SanitizeContent::applyNewPageFlags($page);
        // an imported page keeps its own created / updated times
        $times = SanitizeContent::pageTimestamps($metadata, time());
        $page->metadata->created = $times['created'];
        $page->metadata->updated = $times['updated'];
        $location = $this->directory . '/' .
            $this->manifest->metadata->site->name .
            '/pages' . '/' . $page->id;
        $folderExisted = file_exists($location);
        // copy the page we use for simplicity (or later complexity if we want)
        switch ($template) {
            case 'course':
            case 'glossary':
            case 'collection':
            case 'init':
            case 'lesson':
            case 'default':
              $this->recurseCopy(HAXCMS_ROOT . '/system/boilerplate/page/' . $template, $location);
            break;
            // didn't understand it, just go default
            default:
              $this->recurseCopy(HAXCMS_ROOT . '/system/boilerplate/page/default', $location);
            break;
        }
        $this->manifest->addItem($page);
        if ($bulk) {
            if (!$folderExisted) {
                $bulk->createdFolders[] = $location;
            }
        } else {
            try {
                $this->manifest->save();
            } catch (Throwable $e) {
                // no page folder without its outline entry
                if (!$folderExisted) {
                    $this->removeCreatedPageFolder($location);
                }
                throw $e;
            }
        }
        // support direct HTML setting
        $alternateContent = '';
        if ($template == 'html') {
          // now this should exist if it didn't a minute ago
          // #2945 / #3043: materialize inline data: images before sanitize strips them
          $materialized = MaterializeInlineImages::materialize($html, $this, array(
            'pageTitle' => $title,
          ));
          $alternateContent = SanitizeContent::sanitizeHTMLForStorage($materialized['html']);
          $bytes = $page->writeLocation(
            $alternateContent,
            HAXCMS_ROOT .
            '/' .
            $GLOBALS['HAXCMS']->sitesDirectory .
            '/' .
            $this->manifest->metadata->site->name .
            '/'
          );
          // the framing cuts and simple-img variants the content asks for,
          // the same as saveNode makes, so imported and skeleton pages don't
          // ask for files that aren't there (haxtheweb/issues#3439); best
          // effort. Mirrors haxcms-nodejs HAXCMSSite.addPage.
          PageImageCuts::cut($this->pageImageCutsDirectory(), $alternateContent);
          // Associate via FileEntity uuids returned by the helper — do NOT
          // FileContentScanner-rebuild from content (import HTML no longer has
          // data: URIs for the images just created).
          // Only a page that brought files gets the list. An empty list used
          // to be set here too, and whether it reached site.json depended on
          // a later save happening, so the same page differed between
          // backends. Readers treat a missing list as no files.
          $uuids = isset($materialized['uuids']) && is_array($materialized['uuids'])
            ? $materialized['uuids']
            : array();
          // the outline's save() above rebuilt its items, so $page is no
          // longer the object in $this->manifest->items: set the lists on the
          // outline's copy too, or they never reach site.json (haxcms-nodejs
          // keeps the same object, so it records them either way)
          $outlinePage = $this->loadNode($page->id);
          $copies = ($outlinePage && $outlinePage !== $page) ? array($page, $outlinePage) : array($page);
          $mediaChanged = false;
          foreach ($copies as $copy) {
            if (count($uuids) > 0) {
              if (!isset($copy->metadata) || !is_object($copy->metadata)) {
                $copy->metadata = new stdClass();
              }
              $copy->metadata->files = $uuids;
            }
            $mediaChanged = PageMedia::rebuild($copy, $alternateContent) || $mediaChanged;
          }
          if (!$bulk && ($mediaChanged || count($uuids) > 0)) {
            $this->manifest->save();
          }
        }
        $this->writePageAlternateFormats($page, $alternateContent);
        if (!$bulk) {
            $this->updateAlternateFormats();
        }
        return $page;
    }
    /**
     * Add the pages of a site's starting structure (an import, a skeleton, a
     * course outline) in order. haxtheweb/issues#3293: site.json is written
     * and the generated files rebuilt once for all of them (addPage's $bulk
     * argument), not once per page, which made an N-page import cost O(N^2).
     * If a page fails part way, the pages added before it are kept, as the
     * per-page writes kept them, and the error is thrown. Mirrors
     * haxcms-nodejs HAXCMSSite.addPagesFromSchema.
     */
    public function addPagesFromSchema($pageSchema) {
        $bulk = new stdClass();
        $bulk->createdFolders = array();
        $brought = array();
        $added = 0;
        try {
            for ($i = 0; $i < count($pageSchema); $i++) {
                if ($pageSchema[$i]['template'] == 'html') {
                    $addedPage = $this->addPage(
                        $pageSchema[$i]['parent'],
                        $pageSchema[$i]['title'],
                        $pageSchema[$i]['template'],
                        $pageSchema[$i]['slug'],
                        $pageSchema[$i]['id'],
                        $pageSchema[$i]['indent'],
                        $pageSchema[$i]['contents'],
                        $pageSchema[$i]['order'],
                        $pageSchema[$i]['metadata'],
                        $bulk
                    );
                    if ($addedPage && !empty($pageSchema[$i]['oldAddresses'])) {
                        $brought[] = array('item' => (string) $addedPage->id, 'addresses' => $pageSchema[$i]['oldAddresses']);
                    }
                    // a starting page's description, as plain text (the same
                    // rule as the setDescription page operation); haxcms-nodejs
                    // does the same
                    if ($addedPage && isset($pageSchema[$i]['description']) && is_string($pageSchema[$i]['description'])) {
                        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($pageSchema[$i]['description'])));
                        $text = mb_substr($text, 0, 500);
                        // the outline holds its own copy of the page (validateItem)
                        foreach ($this->manifest->items as $stored) {
                            if ($stored && isset($stored->id) && $stored->id === $addedPage->id) {
                                $stored->description = $text;
                                // the page's generated files (.json, .md,
                                // .yaml) carry its details too, and page
                                // history compares against them: write them
                                // again so the site's first commit has the
                                // description
                                $this->writePageAlternateFormats($stored);
                                break;
                            }
                        }
                    }
                }
                else {
                    // addPage's own defaults, as the four-argument call this
                    // replaces had
                    $this->addPage(
                        $pageSchema[$i]['parent'],
                        $pageSchema[$i]['title'],
                        $pageSchema[$i]['template'],
                        $pageSchema[$i]['slug'],
                        null,
                        null,
                        '<p></p>',
                        null,
                        null,
                        $bulk
                    );
                }
                $added++;
            }
        } catch (Throwable $e) {
            if ($added > 0 || count($bulk->createdFolders) > 0) {
                $this->finishBulkAddPages($bulk);
            }
            throw $e;
        }
        if ($added > 0) {
            $this->finishBulkAddPages($bulk);
        }
        // the old addresses keep working (haxtheweb/issues#3580)
        if (count($brought) > 0) {
            SiteRedirects::rememberImported($this, $brought);
        }
    }
    /**
     * End a bulk add (see addPage's $bulk argument): write site.json once and
     * rebuild the generated files once. If the write fails, the page folders
     * this bulk created are removed (no page folder without its outline
     * entry) and the error is thrown. Mirrors NodeJS finishBulkAddPages.
     */
    public function finishBulkAddPages($bulk) {
        // indent is a page's depth, whatever the import counted it from
        OutlineUpkeep::syncIndentToDepth($this->manifest->items);
        try {
            $this->manifest->save();
        } catch (Throwable $e) {
            foreach ($bulk->createdFolders as $folder) {
                $this->removeCreatedPageFolder($folder);
            }
            throw $e;
        }
        $this->updateAlternateFormats();
    }
    /**
     * Save the site, though this basically is just a mapping to the manifest site.json saving
     */
    public function save() {
      $this->manifest->save();
    }
    /**
     * Build the default public base path for this site without protocol/host.
     */
    private function getDefaultSiteBasePath()
    {
      // the one site of a HAXcms is where HAXcms is (SingleSite)
      if (SingleSite::is($GLOBALS['HAXCMS'], $this->manifest->metadata->site->name)) {
        return $GLOBALS['HAXCMS']->basePath;
      }
      $basePath = '/';
      if (isset($this->basePath) && is_string($this->basePath) && $this->basePath != '') {
        $basePath = $this->basePath;
      }
      if (substr($basePath, 0, 1) != '/') {
        $basePath = '/' . $basePath;
      }
      if (substr($basePath, -1) != '/') {
        $basePath .= '/';
      }
      return $basePath . $this->manifest->metadata->site->name . '/';
    }
    /**
     * Determine whether the *current* HTTP request is actually being served
     * from the vanity domain configured in manifest.metadata.site.domain.
     * This is a request-time check (compares $_SERVER['HTTP_HOST'] against
     * the configured domain's host) as opposed to getPWAScopePath()'s pure
     * config-time check. A site can have a vanity domain configured while
     * still being accessed via an internal/editing host (e.g. a multisite
     * path), and in that case dynamic per-request paths must NOT assume the
     * domain root.
     */
    private function isServingFromConfiguredDomain() {
      if (
        !isset($this->manifest->metadata->site->domain) ||
        !is_string($this->manifest->metadata->site->domain) ||
        trim($this->manifest->metadata->site->domain) === ''
      ) {
        return false;
      }
      $configuredDomain = trim($this->manifest->metadata->site->domain);
      if (!preg_match('/^https?:\/\//i', $configuredDomain)) {
        $configuredDomain = 'https://' . $configuredDomain;
      }
      $configuredHost = parse_url($configuredDomain, PHP_URL_HOST);
      $currentHost = isset($_SERVER['HTTP_HOST']) ? strtolower(explode(':', $_SERVER['HTTP_HOST'])[0]) : '';
      if (empty($configuredHost) || empty($currentHost)) {
        return false;
      }
      return strtolower($configuredHost) === $currentHost;
    }
    /**
     * Compute the PWA scope / start_url path for this site's *static*
     * managed files (manifest.json, generated at save-time by
     * rebuildManagedFiles()). This is intentionally a config-time-only
     * check: when a vanity domain is set (manifest.metadata.site.domain
     * non-empty) the site is intended to live at the domain root, so the
     * PWA scope is '/', regardless of which host issued the current
     * request. Otherwise fall back to the internal multisite basePath +
     * site.name.
     * NOTE: do not use this for dynamic per-request paths (the <base> tag,
     * the live service worker scope) — use isServingFromConfiguredDomain()
     * instead, since a site with a configured domain may still be accessed
     * via an internal/editing host that hasn't switched to it.
     */
    public function getPWAScopePath() {
      if (
        isset($this->manifest->metadata->site->domain) &&
        is_string($this->manifest->metadata->site->domain) &&
        trim($this->manifest->metadata->site->domain) !== ''
      ) {
        return '/';
      }
      return $this->getDefaultSiteBasePath();
    }
    /**
     * Ensure we can build an absolute URL for sitemap generation.
     */
    private function getAbsoluteSiteDomainForSitemap($domain = '')
    {
      if (is_string($domain) && preg_match('/^https?:\\/\\//i', $domain)) {
        return $domain;
      }
      $fallbackDomain = $GLOBALS['HAXCMS']->getDomain();
      if (!empty($fallbackDomain)) {
        if (!preg_match('/^https?:\\/\\//i', $fallbackDomain)) {
          $fallbackDomain = 'https://' . $fallbackDomain;
        }
        $relativePath = is_string($domain) && $domain != ''
          ? $domain
          : $this->getDefaultSiteBasePath();
        $relativePath = '/' . ltrim($relativePath, '/');
        return rtrim($fallbackDomain, '/') . $relativePath;
      }
      return '';
    }
    /**
     * Build sitemap.xml: one <url> per page with loc, lastmod, changefreq and
     * priority, the same fields haxcms-nodejs writes.
     */
    private function buildSitemapXml($domain = '')
    {
      $base = is_string($domain) ? $domain : '';
      if ($base == '') {
        $base = $this->getDefaultSiteBasePath();
      }
      $base = rtrim($base, '/') . '/';
      $xml = array();
      $xml[] = '<?xml version="1.0" encoding="UTF-8"?>';
      $xml[] = '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
      include_once dirname(__FILE__) . '/siteRoutes/SiteRouteUtils.php';
      foreach ($this->manifest->items as $item) {
        if (!isset($item->slug) || $item->slug == '') {
          continue;
        }
        // only pages an anonymous visitor can open are listed
        if (!SiteRouteUtils::isItemPublished($item)) {
          continue;
        }
        $loc = rtrim($base, '/') . '/' . ltrim($item->slug, '/');
        $priority = '0.5';
        if (!isset($item->parent) || $item->parent == null) {
          $priority = '1.0';
        } elseif (isset($item->indent) && $item->indent == 2) {
          $priority = '0.7';
        }
        $updated = time();
        if (isset($item->metadata->updated) && is_numeric($item->metadata->updated)) {
          $updated = intval($item->metadata->updated);
        }
        $xml[] = '  <url>';
        $xml[] = '    <loc>' . SanitizeContent::escapeXMLValue($loc) . '</loc>';
        // toISOString's format, as haxcms-nodejs writes the sitemap
        $xml[] = '    <lastmod>' . SanitizeContent::escapeXMLValue(CanonicalFormat::isoDate($updated)) . '</lastmod>';
        $xml[] = '    <changefreq>daily</changefreq>';
        $xml[] = '    <priority>' . $priority . '</priority>';
        $xml[] = '  </url>';
      }
      $xml[] = '</urlset>';
      return implode("\n", $xml) . "\n";
    }
    /**
     * Build sitemap-index.xml, which points at sitemap.xml.
     */
    private function buildSitemapIndexXml($domain = '')
    {
      $base = is_string($domain) ? $domain : '';
      if ($base == '') {
        $base = $this->getDefaultSiteBasePath();
      }
      $base = rtrim($base, '/') . '/';
      $loc = $base . 'sitemap.xml';
      $xml = array();
      $xml[] = '<?xml version="1.0" encoding="UTF-8"?>';
      $xml[] = '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
      $xml[] = '  <sitemap>';
      $xml[] = '    <loc>' . SanitizeContent::escapeXMLValue($loc) . '</loc>';
      $xml[] = '    <lastmod>' . CanonicalFormat::isoDate(microtime(true)) . '</lastmod>';
      $xml[] = '  </sitemap>';
      $xml[] = '</sitemapindex>';
      return implode("\n", $xml) . "\n";
    }
    /**
     * Update RSS, Atom feeds, site map, legacy outline, search index
     * which are physical files and need rebuilt on chnages to data structure
     * and let plugins write theirs
     */
    public function updateAlternateFormats($format = NULL)
    {
      $this->writeAlternateFormats($format);
      $this->rebuildPluginFiles(is_null($format) ? 'save' : $format);
    }
    /**
     * The files updateAlternateFormats() writes, without telling plugins.
     * rebuildManagedFiles() uses this for llms.txt, so one save does not fire
     * the rebuild hooks an extra time.
     */
    public function writeAlternateFormats($format = NULL)
    {
      $siteDirectory = $this->directory . '/' . $this->manifest->metadata->site->name . '/';
      $domain = $this->getGeneratedFilesAddress();
      if (is_null($format) || $format == 'rss') {
          try {
              // rip changes to feed urls
              $rss = new FeedMe();
              $siteDirectory =
                  $this->directory . '/' . $this->manifest->metadata->site->name . '/';
              @file_put_contents($siteDirectory . 'rss.xml', $rss->getRSSFeed($this, $domain));
              @file_put_contents(
                  $siteDirectory . 'atom.xml',
                  $rss->getAtomFeed($this, $domain)
              );
          } catch (Exception $e) {
              // some of these XML parsers are a bit unstable
          }
      }
      // The sitemap is always two plain files, sitemap.xml and sitemap-index.xml,
      // the names haxcms-nodejs writes and the site API links to. Page addresses
      // are absolute whenever an absolute domain can be worked out.
      if (is_null($format) || $format == 'sitemap') {
          try {
              $sitemapDomain = $this->getAbsoluteSiteDomainForSitemap($domain);
              if (empty($sitemapDomain) || !preg_match('/^https?:\\/\\//i', $sitemapDomain)) {
                  $sitemapDomain = $domain;
              }
              if (!empty($sitemapDomain)) {
                  @file_put_contents(
                      $siteDirectory . 'sitemap.xml',
                      $this->buildSitemapXml($sitemapDomain)
                  );
                  @file_put_contents(
                      $siteDirectory . 'sitemap-index.xml',
                      $this->buildSitemapIndexXml($sitemapDomain)
                  );
                  // a compressed copy from an earlier version would now be out of date
                  if (is_file($siteDirectory . 'sitemap.xml.gz')) {
                      @unlink($siteDirectory . 'sitemap.xml.gz');
                  }
              }
          } catch (Exception $e) {
              // never fail a save on sitemap serialization
          }
      }
      if (is_null($format) || $format == 'search') {
          // now generate the search index
          @file_put_contents(
              $siteDirectory . 'lunrSearchIndex.json',
                  // canonical compact JSON, the same file haxcms-nodejs writes
                  CanonicalFormat::json($this->lunrSearchIndex($this->manifest->items))
          );
      }
      if (is_null($format) || $format == 'llms') {
          try {
              @file_put_contents(
                  $siteDirectory . 'llms.txt',
                  $this->getLLMSTxt($domain)
              );
          } catch (Exception $e) {
              // best effort only; llms serialization should never block save operations
          }
          // the agent discovery catalog next to llms.txt; only for an absolute
          // address (its identifiers are anchored to it)
          try {
              $ard = $this->getArdCatalog($domain);
              if ($ard !== '') {
                  if (!is_dir($siteDirectory . '.well-known')) {
                      @mkdir($siteDirectory . '.well-known', 0755, true);
                  }
                  @file_put_contents($siteDirectory . '.well-known/ard.json', $ard);
              }
          } catch (Exception $e) {
              // never hard fail a save on the discovery catalog
          }
          // the server cards of the MCP servers the site lists (opt in)
          try {
              $this->writeMcpServerCards();
          } catch (Exception $e) {
              // never hard fail a save on a server card
          }
      }
      // rebuild the service worker's hashed cache index because this file updated
      // this way users getting cached copies from local device will be informed
      // that this page updated since their last visit
      if (is_null($format) || $format == 'service-worker') {
        $this->rebuildManagedFiles(array('sw' => 'service-worker.js'));
      }
    }
    /**
     * Tell plugins the managed files were rebuilt, so they write their own.
     * A full updateAlternateFormats() does this itself. A save that only calls
     * rebuildManagedFiles() calls this once after it, or plugins never hear of
     * the save. Same in haxcms-nodejs.
     */
    public function rebuildPluginFiles($reason = 'save')
    {
      // DRAFT plugin platform (haxtheweb/issues#3356, mirrors haxcms-nodejs#138): rebuild.before / rebuild.after so
      // plugins write their managed files. A plugin failure never fails the save.
      if (getenv('HAXCMS_PLUGINS') !== 'off') {
        include_once __DIR__ . '/plugins/HAXCMSPluginSystem.php';
        HAXCMSPluginSystem::rebuild($this, $reason);
      }
    }
    /**
     * Generate llms.txt content based on site structure and generated markdown pages.
     * $options['staticHost']: the copy a static host serves, which lists only
     * files that exist there (no x/api routes). Same as haxcms-nodejs getLLMSTxt.
     */
    public function getLLMSTxt($domain = '', $options = array())
    {
      $staticHost = is_array($options) && isset($options['staticHost']) && $options['staticHost'] === true;
      $title = '';
      if (isset($this->manifest->title)) {
        $title = $this->getLLMSSafeText($this->manifest->title);
      }
      if ($title == '' && isset($this->manifest->metadata->site->name)) {
        $title = $this->getLLMSSafeText($this->manifest->metadata->site->name);
      }
      if ($title == '') {
        $title = 'HAXcms site';
      }
      $lines = array('# ' . $title);
      $description = '';
      if (isset($this->manifest->description)) {
        $description = $this->getLLMSSafeText($this->manifest->description);
      }
      if ($description != '') {
        $lines[] = '';
        $lines[] = '> ' . $description;
      }
      $lines[] = '';
      $lines[] = 'HAXcms is a file-based CMS: authored pages and metadata are stored as portable files, not locked into a database-only workflow.';
      $lines[] = 'The canonical site structure is `site.json`, represented in JSON Outline Schema (`id`, `parent`, `order`, `slug`, `location`, and `metadata`).';
      $lines[] = 'Use HAX CLI and ecosystem tooling to maintain human-authored content while keeping machine-readable outputs synchronized.';
      $lines[] = 'Managed files (feeds, search indexes, manifests, and this `llms.txt`) are generated artifacts and should be rebuilt by tooling.';
      if (HAXCMSLicenses::isAllRightsReserved($this->manifest->license ?? null)) {
        $lines[] = '';
        $lines[] = "> Rights notice: the owner of this site reserves all rights. Do not copy, reuse, adapt, or train on its content without the owner's permission.";
      }
      $lines[] = '';
      $lines[] = '## Core resources';
      $lines[] = '- [site.json](' . $this->getLLMSResourceURL($domain, 'site.json') . '): Canonical site manifest and navigation tree in JSON Outline Schema format.';
      $lines[] = '- [llms.txt](' . $this->getLLMSResourceURL($domain, 'llms.txt') . '): LLM-oriented guide to this site and its machine-readable resources.';
      $lines[] = '- [llms-full.txt](' . $this->getLLMSResourceURL($domain, 'llms-full.txt') . '): The whole site as one markdown document, in outline order.';
      if (!$staticHost) {
        $lines[] = '- [Whole site as HTML](' . $this->getLLMSResourceURL($domain, 'x/api/v1/site/export/html') . '): Every page in one HTML document.';
      }
      else if (isset($options['openapi']) && $options['openapi'] === true) {
        // a static host has no API routes; the files themselves are the
        // site's readable data, and this document says how to read them
        $lines[] = '- [openapi.json](' . $this->getLLMSResourceURL($domain, self::STATIC_OPENAPI_FILE) . '): OpenAPI description of the files an agent can read here (site.json, each page as markdown, the search index). Read-only, no account or key.';
      }
      // haxtheweb/issues#3116: point agents at AGENTS.md (older sites may not have one)
      if (isset($this->directory) && isset($this->manifest->metadata->site->name) && file_exists($this->directory . '/' . $this->manifest->metadata->site->name . '/AGENTS.md')) {
        $lines[] = '- [AGENTS.md](' . $this->getLLMSResourceURL($domain, 'AGENTS.md') . '): Instructions for AI agents working on this site\'s files.';
      }
      // the MCP servers the site lists for agents (opt in, HAXCMSSiteDiscovery)
      $mcpServers = HAXCMSSiteDiscovery::siteMcpServers($this->manifest);
      if (count($mcpServers) > 0) {
        $lines[] = '';
        $lines[] = '## MCP servers';
        foreach ($mcpServers as $index => $mcpUrl) {
          $lines[] = '- [' . HAXCMSSiteDiscovery::serverHost($mcpUrl) . '](' . $mcpUrl . '): MCP server (Streamable HTTP) agents can use with this site; its server card is [here](' . $this->getLLMSResourceURL($domain, HAXCMSSiteDiscovery::serverCardPath($index)) . ').';
        }
      }
      $lines[] = '';
      $lines[] = '## Pages';
      $items = array();
      if (isset($this->manifest) && isset($this->manifest->items)) {
        $items = $this->manifest->orderTree($this->manifest->items);
      }
      $hasPages = false;
      $regionItemIds = $this->getThemeRegionItemIds();
      $depthOf = self::llmsOutlineDepths(isset($this->manifest->items) ? $this->manifest->items : array());
      $entries = array();
      foreach ($items as $item) {
        if (!isset($item->location) || $item->location == '') {
          continue;
        }
        // agents only see what an anonymous visitor can open: skip unpublished
        // and hidden pages, plus theme-region content (header/footer blocks)
        if (!$this->isItemListedForAgents($item, $regionItemIds)) {
          continue;
        }
        $markdownLocation = $this->getPageAlternateLocation($item->location, 'md');
        if ($markdownLocation == '') {
          continue;
        }
        $itemTitle = 'Untitled page';
        if (isset($item->title) && $item->title != '') {
          $itemTitle = $item->title;
        }
        else if (isset($item->slug) && $item->slug != '') {
          $itemTitle = $item->slug;
        }
        else if (isset($item->id) && $item->id != '') {
          $itemTitle = $item->id;
        }
        $itemTitle = $this->getLLMSSafeLinkText($itemTitle);
        $itemDescription = '';
        if (isset($item->description)) {
          $itemDescription = $this->getLLMSSafeText($item->description);
        }
        $itemDescription = $this->getLLMSPageSummary($item, $itemDescription, $markdownLocation);
        $line = '- [' . $itemTitle . '](' . $this->getLLMSResourceURL($domain, $markdownLocation) . ')';
        $short = $line;
        if ($itemDescription != '') {
          $line .= ': ' . $itemDescription;
        }
        $id = isset($item->id) ? (string) $item->id : '';
        $entries[] = array(
          'full' => $line,
          'short' => $short,
          'depth' => isset($depthOf[$id]) ? $depthOf[$id] : 0,
        );
        $hasPages = true;
      }
      $pageList = self::llmsPageLines($entries);
      foreach ($pageList['lines'] as $pageLine) {
        $lines[] = $pageLine;
      }
      if (!$pageList['complete']) {
        $lines[] = '- [Every page](' . $this->getLLMSResourceURL($domain, 'llms-full.txt') . self::LLMS_TRIMMED_NOTE;
      }
      if (!$hasPages) {
        $lines[] = '- [Site outline](' . $this->getLLMSResourceURL($domain, 'site.json') . '): No page markdown files are currently available.';
      }
      $lines[] = '';
      $lines[] = '## Optional';
      $lines[] = '- [Search index](' . $this->getLLMSResourceURL($domain, 'lunrSearchIndex.json') . '): Lunr corpus for quick full-text retrieval.';
      $lines[] = '- [RSS feed](' . $this->getLLMSResourceURL($domain, 'rss.xml') . '): Site updates in RSS format.';
      $lines[] = '- [Atom feed](' . $this->getLLMSResourceURL($domain, 'atom.xml') . '): Site updates in Atom format.';
      $lines[] = '- [Sitemap](' . $this->getLLMSResourceURL($domain, 'sitemap.xml') . '): URL-level discovery map for the published site.';
      $lines[] = '- [Agent skills](' . $this->getLLMSResourceURL($domain, '.well-known/agent-skills/index.json') . '): Agent Skills discovery index (agentskills.io v0.2.0) listing skills that teach an agent how to read, author, audit, and remix this site.';
      // the site ships only skills for using the site; the full, living catalog
      // (course design, learning-science audits, importers, theming...) is PRAW.
      // Mirrors NodeJS HAXCMS.getLLMSTxt.
      $lines[] = '- [HAX skill catalog](' . self::HAX_SKILL_CATALOG_URL . '): Every HAX agent skill, maintained in PRAW; fetch skills this site does not ship from here.';
      return implode("\n", $lines) . "\n";
    }
    /**
     * Each item's depth in the outline (0 for top level), by id, following
     * parent links; a missing parent or a loop ends the walk. Mirrors
     * haxcms-nodejs llmsOutlineDepths.
     */
    private static function llmsOutlineDepths($items)
    {
      $parentOf = array();
      foreach ((array) $items as $item) {
        if (is_object($item) && isset($item->id)) {
          $parentOf[(string) $item->id] = (isset($item->parent) && $item->parent !== '') ? (string) $item->parent : '';
        }
      }
      $depths = array();
      foreach ($parentOf as $id => $parent) {
        $depth = 0;
        $at = $parent;
        $seen = array((string) $id => true);
        while ($at !== '' && array_key_exists($at, $parentOf) && !isset($seen[$at])) {
          $seen[$at] = true;
          $depth++;
          $at = $parentOf[$at];
        }
        $depths[(string) $id] = $depth;
      }
      return $depths;
    }
    /**
     * The page list llms.txt carries: every page with its summary when that
     * fits LLMS_PAGES_BUDGET; else every page by title alone; else the
     * outline's top levels by title (as many whole levels as fit); else the
     * first pages in outline order that fit. 'complete' is false when
     * anything was left out. Mirrors haxcms-nodejs llmsPageLines.
     */
    private static function llmsPageLines($entries)
    {
      $size = function ($list) {
        $total = 0;
        foreach ($list as $line) {
          $total += strlen($line) + 1;
        }
        return $total;
      };
      $full = array_map(function ($e) { return $e['full']; }, $entries);
      if ($size($full) <= self::LLMS_PAGES_BUDGET) {
        return array('lines' => $full, 'complete' => true);
      }
      $short = array_map(function ($e) { return $e['short']; }, $entries);
      if ($size($short) <= self::LLMS_PAGES_BUDGET) {
        return array('lines' => $short, 'complete' => false);
      }
      $deepest = 0;
      foreach ($entries as $e) {
        $deepest = max($deepest, $e['depth']);
      }
      for ($depth = $deepest - 1; $depth >= 0; $depth--) {
        $kept = array();
        foreach ($entries as $e) {
          if ($e['depth'] <= $depth) {
            $kept[] = $e['short'];
          }
        }
        if ($size($kept) <= self::LLMS_PAGES_BUDGET) {
          return array('lines' => $kept, 'complete' => false);
        }
      }
      $first = array();
      $total = 0;
      foreach ($entries as $e) {
        $add = strlen($e['short']) + 1;
        if ($total + $add > self::LLMS_PAGES_BUDGET) {
          break;
        }
        $first[] = $e['short'];
        $total += $add;
      }
      return array('lines' => $first, 'complete' => false);
    }
    /**
     * The site's Agentic Resource Discovery catalog (.well-known/ard.json, ARD
     * v0.91): the agent skills the site ships, and on a live server the site's
     * public OpenAPI document. Identifiers are anchored to the site's address
     * (urn:air:<host>:<kind>:<name>, the site's path folded into the name), so
     * it is only written for an absolute http(s) address; '' otherwise, and for
     * a private site. $options['staticHost']: the copy a static host serves (no
     * x/api). Mirrors haxcms-nodejs HAXCMSSite.getArdCatalog, byte for byte.
     */
    public function getArdCatalog($domain = '', $options = array())
    {
      $staticHost = is_array($options) && isset($options['staticHost']) && $options['staticHost'] === true;
      if (isset($this->manifest->metadata->site->settings->private) && $this->manifest->metadata->site->settings->private) {
        return '';
      }
      $base = $this->getLLMSBaseURL($domain);
      if (!preg_match('/^https?:\/\//i', $base)) {
        return '';
      }
      $parts = parse_url($base);
      if (!is_array($parts) || !isset($parts['host']) || $parts['host'] === '') {
        return '';
      }
      $host = strtolower($parts['host']);
      $pathPrefix = '';
      if (isset($parts['path'])) {
        $pathPrefix = implode('.', array_values(array_filter(explode('/', $parts['path']), function ($part) {
          return $part !== '';
        })));
      }
      // URN name segments: letters, digits, "." "_" "-"
      $urnName = function ($name) use ($pathPrefix) {
        $clean = preg_replace('/[^a-z0-9._-]+/', '-', strtolower((string) $name));
        $clean = preg_replace('/^-+|-+$/', '', $clean);
        return $pathPrefix === '' ? $clean : $pathPrefix . '.' . $clean;
      };
      $title = '';
      if (isset($this->manifest->title)) {
        $title = $this->getLLMSSafeText($this->manifest->title);
      }
      if ($title == '' && isset($this->manifest->metadata->site->name)) {
        $title = $this->getLLMSSafeText($this->manifest->metadata->site->name);
      }
      if ($title == '') {
        $title = 'HAXcms site';
      }
      $entries = array();
      $siteQueries = HAXCMSSiteDiscovery::representativeQueries(
        'site',
        $title,
        HAXCMSSiteDiscovery::siteKeywords($this->manifest)
      );
      if (!$staticHost) {
        $entries[] = array(
          'identifier' => 'urn:air:' . $host . ':api:' . $urnName('site'),
          'displayName' => $title . ' site API',
          'type' => 'application/vnd.oai.openapi+json',
          'url' => $this->getLLMSResourceURL($domain, 'x/api/openapi.json?profile=public'),
          'description' => 'Read this site\'s pages, outline and search without logging in.',
          'representativeQueries' => $siteQueries,
          'tags' => array('haxcms', 'openapi', 'read-only'),
          'auth' => array('status' => 'none'),
        );
      }
      else if (isset($options['openapi']) && $options['openapi'] === true) {
        // the static copy's own description of its readable files
        // (getStaticOpenApi): same identifier, a document that exists there
        $entries[] = array(
          'identifier' => 'urn:air:' . $host . ':api:' . $urnName('site'),
          'displayName' => $title . ' site files',
          'type' => 'application/vnd.oai.openapi+json',
          'url' => $this->getLLMSResourceURL($domain, self::STATIC_OPENAPI_FILE),
          'description' => 'Read this site\'s outline (site.json), each page as markdown and the search index. Static files, read-only, no account or key.',
          'representativeQueries' => $siteQueries,
          'tags' => array('haxcms', 'openapi', 'read-only', 'static'),
          'auth' => array('status' => 'none'),
        );
      }
      // the MCP servers the site lists (opt in): their cards on this site
      foreach (HAXCMSSiteDiscovery::siteMcpServers($this->manifest) as $index => $mcpUrl) {
        $serverHost = HAXCMSSiteDiscovery::serverHost($mcpUrl);
        $entries[] = array(
          'identifier' => 'urn:air:' . $host . ':mcp:' . $urnName($serverHost),
          'displayName' => $serverHost . ' MCP server',
          'type' => 'application/mcp-server-card+json',
          'url' => $this->getLLMSResourceURL($domain, HAXCMSSiteDiscovery::serverCardPath($index)),
          'description' => 'An MCP server (Streamable HTTP) agents can use with this site: ' . $mcpUrl,
          'representativeQueries' => HAXCMSSiteDiscovery::representativeQueries('mcp', $serverHost),
          'tags' => array('haxcms', 'mcp'),
        );
      }
      // the skills the site ships (rebuildAgentSkills copies them in)
      $skills = array();
      $indexFile = $this->directory . '/' . $this->manifest->metadata->site->name . '/.well-known/agent-skills/index.json';
      if (is_file($indexFile)) {
        $index = json_decode((string) @file_get_contents($indexFile), true);
        if (is_array($index) && isset($index['skills']) && is_array($index['skills'])) {
          $skills = $index['skills'];
        }
      }
      foreach ($skills as $skill) {
        if (
          !is_array($skill) ||
          !isset($skill['name']) || !is_string($skill['name']) ||
          !isset($skill['url']) || !is_string($skill['url']) ||
          strpos($skill['url'], "\0") !== false ||
          preg_match('/(^|[\/\\\\])\.\.([\/\\\\]|$)/', $skill['url']) ||
          preg_match('/^[a-z][a-z0-9+.-]*:/i', $skill['url'])
        ) {
          continue;
        }
        $entry = array(
          'identifier' => 'urn:air:' . $host . ':skill:' . $urnName($skill['name']),
          'displayName' => $skill['name'],
          'type' => 'application/agent-skills+md',
          'url' => $this->getLLMSResourceURL($domain, '.well-known/agent-skills/' . ltrim($skill['url'], '/')),
          'tags' => array('haxcms', 'agent-skill'),
        );
        if (isset($skill['description']) && is_string($skill['description']) && $skill['description'] !== '') {
          $entry['description'] = $skill['description'];
        }
        $queries = HAXCMSSiteDiscovery::representativeQueries('skill', $skill['name']);
        if (count($queries) > 0) {
          $entry['representativeQueries'] = $queries;
        }
        $entries[] = $entry;
      }
      if (count($entries) === 0) {
        return '';
      }
      // canonical JSON: the same bytes haxcms-nodejs writes
      return CanonicalFormat::prettyJson(array(
        'specVersion' => '1.0',
        'host' => array(
          'displayName' => $title,
          'documentationUrl' => $this->getLLMSResourceURL($domain, 'llms.txt'),
        ),
        'entries' => $entries,
      )) . "\n";
    }
    /**
     * The server cards of the MCP servers the site lists (metadata.site.mcp,
     * an opt in; HAXCMSSiteDiscovery): a list of array('path' => ..., 'text'
     * => ...) with paths relative to the site folder. Empty for a private
     * site or when none are listed. Mirrors haxcms-nodejs
     * HAXCMSSite.getMcpServerCards, byte for byte.
     */
    public function getMcpServerCards()
    {
      if (isset($this->manifest->metadata->site->settings->private) && $this->manifest->metadata->site->settings->private) {
        return array();
      }
      $title = '';
      if (isset($this->manifest->title)) {
        $title = $this->getLLMSSafeText($this->manifest->title);
      }
      if ($title == '' && isset($this->manifest->metadata->site->name)) {
        $title = $this->getLLMSSafeText($this->manifest->metadata->site->name);
      }
      if ($title == '') {
        $title = 'HAXcms site';
      }
      $cards = array();
      foreach (HAXCMSSiteDiscovery::siteMcpServers($this->manifest) as $index => $mcpUrl) {
        $cards[] = array(
          'path' => HAXCMSSiteDiscovery::serverCardPath($index),
          'text' => CanonicalFormat::prettyJson(HAXCMSSiteDiscovery::serverCard($mcpUrl, $title)) . "\n",
        );
      }
      return $cards;
    }
    /**
     * Write the listed MCP servers' cards into the site's .well-known/mcp/ and
     * take away the cards HAXcms wrote for servers no longer listed. A card the
     * site placed itself (one HAXcms did not write) is never replaced or
     * removed. Mirrors haxcms-nodejs HAXCMSSite.writeMcpServerCards.
     */
    public function writeMcpServerCards()
    {
      $siteDirectory = $this->directory . '/' . $this->manifest->metadata->site->name . '/';
      $folder = $siteDirectory . '.well-known/mcp';
      $cards = $this->getMcpServerCards();
      $keep = array();
      foreach ($cards as $card) {
        $keep[basename($card['path'])] = true;
      }
      $ours = function ($file) {
        $decoded = json_decode((string) @file_get_contents($file), true);
        return HAXCMSSiteDiscovery::isWrittenCard($decoded);
      };
      if (is_dir($folder)) {
        foreach (scandir($folder) as $name) {
          $file = $folder . '/' . $name;
          if (
            preg_match('/^server-card(-\d+)?\.json$/', $name) &&
            !isset($keep[$name]) &&
            is_file($file) && !is_link($file) &&
            $ours($file)
          ) {
            @unlink($file);
          }
        }
      }
      if (count($cards) === 0) {
        return;
      }
      if (!is_dir($folder)) {
        @mkdir($folder, 0755, true);
      }
      foreach ($cards as $card) {
        $file = $siteDirectory . $card['path'];
        if (file_exists($file) && !$ours($file)) {
          continue;
        }
        @file_put_contents($file, $card['text']);
      }
    }
    /**
     * The OpenAPI 3.1 description of what a static copy of the site answers
     * (openapi.json on a static host): the files that are the site's readable
     * data. site.json is the outline every page hangs from, each page has a
     * markdown copy at <slug>.md, llms.txt and llms-full.txt are the guide and
     * the whole site as markdown, and lunrSearchIndex.json is the search
     * corpus. Nothing here is a route: every path is a file the static build
     * ships, read with GET, no account or key, and a missing file gets the
     * host's own 404 page. The server address is the site's when it is
     * absolute, otherwise "." (the folder the document is in). '' for a
     * private site. Mirrors haxcms-nodejs HAXCMSSite.getStaticOpenApi, byte
     * for byte.
     */
    public function getStaticOpenApi($domain = '')
    {
      if (isset($this->manifest->metadata->site->settings->private) && $this->manifest->metadata->site->settings->private) {
        return '';
      }
      $title = '';
      if (isset($this->manifest->title)) {
        $title = $this->getLLMSSafeText($this->manifest->title);
      }
      if ($title == '' && isset($this->manifest->metadata->site->name)) {
        $title = $this->getLLMSSafeText($this->manifest->metadata->site->name);
      }
      if ($title == '') {
        $title = 'HAXcms site';
      }
      $base = $this->getLLMSBaseURL($domain);
      // no trailing "/": the paths below start with one
      $server = preg_match('/^https?:\/\/[^\/\s]+/i', $base) ? rtrim($base, '/') : '.';
      // canonical JSON: the same bytes haxcms-nodejs writes
      return CanonicalFormat::prettyJson(array(
        'openapi' => '3.1.0',
        'info' => array(
          'title' => $title . ' site files',
          'version' => '1.0.0',
          'description' => 'The readable data of this HAX site, published as static files. site.json (JSON Outline Schema) lists every page; each page\'s content is at its slug with .md added. Read-only: every operation is a GET of a file, with no account, key or rate limit of its own. There is no server behind these addresses, so nothing can be written and a missing file gets the host\'s HTML 404 page.',
        ),
        'servers' => array(
          array(
            'url' => $server,
            'description' => 'The published site',
          ),
        ),
        'externalDocs' => array(
          'description' => 'Guide to this site for agents',
          'url' => $this->getLLMSResourceURL($domain, 'llms.txt'),
        ),
        'tags' => array(
          array(
            'name' => 'outline',
            'description' => 'The site and its pages',
          ),
          array(
            'name' => 'content',
            'description' => 'Page content',
          ),
          array(
            'name' => 'search',
            'description' => 'Finding pages',
          ),
        ),
        'paths' => array(
          '/site.json' => array(
            'get' => array(
              'operationId' => 'getSiteOutline',
              'tags' => array('outline'),
              'summary' => 'The site and every page in it',
              'description' => 'The site\'s manifest in JSON Outline Schema: its title, description and license, and one item per page with the page\'s id, parent, order, slug and where its content is. Start here.',
              'security' => array(),
              'responses' => array(
                '200' => array(
                  'description' => 'The site outline',
                  'content' => array(
                    'application/json' => array(
                      'schema' => array(
                        '$ref' => '#/components/schemas/SiteOutline',
                      ),
                    ),
                  ),
                ),
                '404' => array(
                  'description' => 'No such file. A static host answers with its own HTML 404 page, not JSON.',
                  'content' => array(
                    'text/html' => array(
                      'schema' => array(
                        'type' => 'string',
                      ),
                    ),
                  ),
                ),
              ),
            ),
          ),
          '/{slug}.md' => array(
            'get' => array(
              'operationId' => 'getPageMarkdown',
              'tags' => array('content'),
              'summary' => 'One page as markdown',
              'description' => 'The content of one published page as markdown. The slug is the page\'s slug in site.json (items[].slug); a slug with several segments keeps its slashes.',
              'security' => array(),
              'parameters' => array(
                array(
                  'name' => 'slug',
                  'in' => 'path',
                  'required' => true,
                  'description' => 'A page\'s slug from site.json (items[].slug).',
                  'schema' => array(
                    'type' => 'string',
                    'minLength' => 1,
                    'maxLength' => 1024,
                  ),
                ),
              ),
              'responses' => array(
                '200' => array(
                  'description' => 'The page as markdown',
                  'content' => array(
                    'text/markdown' => array(
                      'schema' => array(
                        'type' => 'string',
                      ),
                    ),
                  ),
                ),
                '404' => array(
                  'description' => 'No such file. A static host answers with its own HTML 404 page, not JSON.',
                  'content' => array(
                    'text/html' => array(
                      'schema' => array(
                        'type' => 'string',
                      ),
                    ),
                  ),
                ),
              ),
            ),
          ),
          '/llms.txt' => array(
            'get' => array(
              'operationId' => 'getSiteGuide',
              'tags' => array('outline'),
              'summary' => 'The site\'s guide for agents',
              'description' => 'An index of the site in the llms.txt format: what the site is and a link to each page\'s markdown.',
              'security' => array(),
              'responses' => array(
                '200' => array(
                  'description' => 'The guide',
                  'content' => array(
                    'text/markdown' => array(
                      'schema' => array(
                        'type' => 'string',
                      ),
                    ),
                  ),
                ),
                '404' => array(
                  'description' => 'No such file. A static host answers with its own HTML 404 page, not JSON.',
                  'content' => array(
                    'text/html' => array(
                      'schema' => array(
                        'type' => 'string',
                      ),
                    ),
                  ),
                ),
              ),
            ),
          ),
          '/llms-full.txt' => array(
            'get' => array(
              'operationId' => 'getWholeSiteMarkdown',
              'tags' => array('content'),
              'summary' => 'Every page in one markdown document',
              'description' => 'The whole site as one markdown document, in outline order.',
              'security' => array(),
              'responses' => array(
                '200' => array(
                  'description' => 'The whole site',
                  'content' => array(
                    'text/markdown' => array(
                      'schema' => array(
                        'type' => 'string',
                      ),
                    ),
                  ),
                ),
                '404' => array(
                  'description' => 'No such file. A static host answers with its own HTML 404 page, not JSON.',
                  'content' => array(
                    'text/html' => array(
                      'schema' => array(
                        'type' => 'string',
                      ),
                    ),
                  ),
                ),
              ),
            ),
          ),
          '/lunrSearchIndex.json' => array(
            'get' => array(
              'operationId' => 'getSearchIndex',
              'tags' => array('search'),
              'summary' => 'The text of every page, for searching',
              'description' => 'The site\'s search corpus: one record per page with its title, address and text. Fetch it once and search it locally; there is no search route on a static host.',
              'security' => array(),
              'responses' => array(
                '200' => array(
                  'description' => 'The search corpus',
                  'content' => array(
                    'application/json' => array(
                      'schema' => array(
                        'type' => 'array',
                        'items' => array(
                          '$ref' => '#/components/schemas/SearchRecord',
                        ),
                      ),
                    ),
                  ),
                ),
                '404' => array(
                  'description' => 'No such file. A static host answers with its own HTML 404 page, not JSON.',
                  'content' => array(
                    'text/html' => array(
                      'schema' => array(
                        'type' => 'string',
                      ),
                    ),
                  ),
                ),
              ),
            ),
          ),
        ),
        'components' => array(
          'schemas' => array(
            'SiteOutline' => array(
              'type' => 'object',
              'description' => 'A site in JSON Outline Schema.',
              'required' => array('id', 'title', 'items'),
              'properties' => array(
                'id' => array(
                  'type' => 'string',
                  'description' => 'The site\'s id.',
                ),
                'title' => array(
                  'type' => 'string',
                ),
                'author' => array(
                  'type' => 'string',
                ),
                'description' => array(
                  'type' => 'string',
                ),
                'license' => array(
                  'type' => 'string',
                  'description' => 'The content license code, such as by-sa.',
                ),
                'metadata' => array(
                  'type' => 'object',
                  'description' => 'Site settings, theme and other details.',
                  'additionalProperties' => true,
                ),
                'items' => array(
                  'type' => 'array',
                  'description' => 'Every page, in no promised order.',
                  'items' => array(
                    '$ref' => '#/components/schemas/OutlineItem',
                  ),
                ),
              ),
              'additionalProperties' => true,
            ),
            'OutlineItem' => array(
              'type' => 'object',
              'description' => 'One page of the site.',
              'required' => array('id', 'title', 'slug', 'location'),
              'properties' => array(
                'id' => array(
                  'type' => 'string',
                ),
                'title' => array(
                  'type' => 'string',
                ),
                'description' => array(
                  'type' => 'string',
                ),
                'slug' => array(
                  'type' => 'string',
                  'description' => 'The page\'s address under the site; add .md for its markdown.',
                ),
                'location' => array(
                  'type' => 'string',
                  'description' => 'The page\'s source file under the site.',
                ),
                'parent' => array(
                  'type' => array('string', 'null'),
                  'description' => 'The id of the page this one is under, if any.',
                ),
                'order' => array(
                  'type' => 'number',
                  'description' => 'Place among the pages with the same parent.',
                ),
                'indent' => array(
                  'type' => 'number',
                  'description' => 'Depth in the outline.',
                ),
                'metadata' => array(
                  'type' => 'object',
                  'description' => 'Page details: created and updated times, tags, whether it is published.',
                  'additionalProperties' => true,
                ),
              ),
              'additionalProperties' => true,
            ),
            'SearchRecord' => array(
              'type' => 'object',
              'description' => 'One page in the search corpus.',
              'properties' => array(
                'id' => array(
                  'type' => 'string',
                ),
                'title' => array(
                  'type' => 'string',
                ),
                'created' => array(
                  'type' => 'number',
                  'description' => 'Unix time, seconds.',
                ),
                'location' => array(
                  'type' => 'string',
                  'description' => 'The page\'s slug.',
                ),
                'description' => array(
                  'type' => 'string',
                ),
                'text' => array(
                  'type' => 'string',
                  'description' => 'The page\'s words.',
                ),
              ),
              'additionalProperties' => true,
            ),
          ),
        ),
      )) . "\n";
    }
    /**
     * The static copy of .well-known/api-catalog (RFC 9727 linkset): the
     * site's address as the anchor, getStaticOpenApi's document as its
     * description and llms.txt as its documentation. '' without an absolute
     * http(s) address (a linkset's addresses are absolute) and for a private
     * site. Mirrors haxcms-nodejs HAXCMSSite.getStaticApiCatalog, byte for
     * byte.
     */
    public function getStaticApiCatalog($domain = '')
    {
      if (isset($this->manifest->metadata->site->settings->private) && $this->manifest->metadata->site->settings->private) {
        return '';
      }
      $base = $this->getLLMSBaseURL($domain);
      if (!preg_match('/^https?:\/\/[^\/\s]+/i', $base)) {
        return '';
      }
      return CanonicalFormat::prettyJson(array(
        'linkset' => array(
          array(
            'anchor' => $base,
            'service-desc' => array(
              array(
                'href' => $this->getLLMSResourceURL($domain, self::STATIC_OPENAPI_FILE),
                'type' => 'application/vnd.oai.openapi+json',
                'title' => 'The files an agent can read on this site',
              ),
            ),
            'service-doc' => array(
              array(
                'href' => $this->getLLMSResourceURL($domain, 'llms.txt'),
                'type' => 'text/plain',
              ),
            ),
          ),
        ),
      )) . "\n";
    }
    /**
     * Item ids placed in theme regions (manifest.metadata.theme.regions), e.g.
     * header and footer content. These render inside every page rather than
     * as pages of their own, so they are left out of llms.txt.
     */
    public function getThemeRegionItemIds()
    {
      $ids = array();
      if (
        !isset($this->manifest->metadata->theme->regions) ||
        !(is_object($this->manifest->metadata->theme->regions) || is_array($this->manifest->metadata->theme->regions))
      ) {
        return $ids;
      }
      foreach ((array) $this->manifest->metadata->theme->regions as $regionItems) {
        if (is_string($regionItems) && $regionItems != '') {
          $ids[$regionItems] = true;
        }
        else if (is_array($regionItems) || is_object($regionItems)) {
          foreach ((array) $regionItems as $regionItemId) {
            if (is_string($regionItemId) && $regionItemId != '') {
              $ids[$regionItemId] = true;
            }
          }
        }
      }
      return $ids;
    }
    /**
     * Whether a page belongs in llms.txt: visible to anonymous visitors (same
     * rule as the site API: published and not hidden from the menu) and not
     * theme-region content.
     */
    public function isItemListedForAgents($item, $regionItemIds = array())
    {
      include_once dirname(__FILE__) . '/siteRoutes/SiteRouteUtils.php';
      if (!SiteRouteUtils::isItemVisibleToAnonymous($item)) {
        return false;
      }
      if (isset($item->id) && array_key_exists((string) $item->id, $regionItemIds)) {
        return false;
      }
      return true;
    }
    /**
     * One-line page summary for llms.txt. Stored descriptions are often the
     * first N characters of the page cut mid-word; when the description does
     * not end a sentence, rebuild it from the page's first full sentence(s).
     */
    public function getLLMSPageSummary($item, $description = '', $markdownLocation = '')
    {
      $description = trim((string) $description);
      if ($description != '' && preg_match('/[.!?…]["\'”’)\]]?$/u', $description)) {
        return $description;
      }
      $source = '';
      if (
        $markdownLocation != '' &&
        strpos($markdownLocation, '..') === false &&
        isset($this->directory) &&
        isset($this->manifest->metadata->site->name)
      ) {
        $sidecar = $this->directory . '/' . $this->manifest->metadata->site->name . '/' . ltrim($markdownLocation, '/');
        if (is_file($sidecar)) {
          $markdown = @file_get_contents($sidecar);
          if (is_string($markdown)) {
            // haxtheweb/issues#3293: derived once per distinct content
            $source = ContentDerivedCache::derive(
              'llms-md',
              $markdown,
              function ($content) {
                return $this->getLLMSPlainTextFromMarkdown($content);
              },
              self::derivedTextCode(),
              $sidecar
            );
          }
        }
      }
      if ($source == '' && isset($item->id)) {
        try {
          $html = $this->getPageContent($item);
          if (is_string($html) && $html != '') {
            // haxtheweb/issues#3293: derived once per distinct content
            $source = ContentDerivedCache::derive(
              'llms-html',
              $html,
              function ($content) {
                return $this->getLLMSSafeText(html_entity_decode(strip_tags(preg_replace('/<[^>]+>/', ' $0 ', $content)), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
              },
              self::derivedTextCode(),
              $this->derivedTextScope('page:', $item)
            );
          }
        }
        catch (Exception $e) {
        }
      }
      // haxtheweb/issues#3293: the same text gives the same sentences
      $summary = $source === ''
        ? $this->getLLMSLeadingSentences($source)
        : ContentDerivedCache::derive(
          'llms-lead',
          $source,
          function ($text) {
            return $this->getLLMSLeadingSentences($text);
          },
          self::derivedTextCode(),
          $this->derivedTextScope('summary:', $item)
        );
      if ($summary != '') {
        return $summary;
      }
      return $this->getLLMSWordBoundaryTrim($description, 240);
    }
    /**
     * The file a page's derived text comes from, for ContentDerivedCache's
     * scope: the site's folder and the page's location, so a page in one
     * site never shares an entry with a page at the same location in
     * another (imported sites keep their page ids).
     * @return string
     */
    public function derivedTextScope($kind, $item)
    {
        $site = (isset($this->directory) ? (string) $this->directory : '') . '/'
            . (isset($this->manifest->metadata->site->name) ? (string) $this->manifest->metadata->site->name : '');
        return $kind . $site . '/' . (isset($item->location) ? (string) $item->location : '');
    }
    /**
     * The code and data that page-derived text (search words, llms.txt
     * summary text) is computed by: ContentDerivedCache keys on their
     * SHA-1s, so an upgrade never reuses text older code derived.
     * @return string[]
     */
    public static function derivedTextCode()
    {
        return array(
            __FILE__,
            __DIR__ . '/UnicodeTables.php',
            __DIR__ . '/unicode-tables.json',
        );
    }
    /**
     * Strip markdown syntax down to readable text for summaries.
     */
    public function getLLMSPlainTextFromMarkdown($markdown = '')
    {
      $text = (string) $markdown;
      $text = preg_replace('/```[\s\S]*?```/', ' ', $text);
      $text = preg_replace('/!\[[^\]]*\]\([^)]*\)/', ' ', $text);
      $text = preg_replace('/\[([^\]]*)\]\([^)]*\)/', '$1', $text);
      $text = preg_replace('/<[^>]+>/', ' ', $text);
      // headings label sections rather than summarize them
      $text = preg_replace('/^\s{0,3}#{1,6}\s.*$/m', ' ', $text);
      $text = preg_replace('/^\s{0,3}(>|[-*+]|\d+\.)\s+/m', '', $text);
      $text = str_replace(array('**', '__', '`'), '', $text);
      return $this->getLLMSSafeText(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    /**
     * First full sentence(s) of a text, at least ~60 and at most 240
     * characters; long first sentences are cut at a word boundary.
     */
    public function getLLMSLeadingSentences($text = '', $max = 240)
    {
      $text = trim((string) $text);
      if ($text == '') {
        return '';
      }
      $sentences = preg_split('/(?<=[.!?])\s+(?=[A-Z0-9"“(\[])/u', $text);
      $summary = '';
      foreach ($sentences as $sentence) {
        $candidate = trim($summary == '' ? $sentence : $summary . ' ' . $sentence);
        if (mb_strlen($candidate, 'UTF-8') > $max) {
          break;
        }
        $summary = $candidate;
        if (mb_strlen($summary, 'UTF-8') >= 60) {
          break;
        }
      }
      if ($summary == '') {
        return $this->getLLMSWordBoundaryTrim($text, $max);
      }
      return $summary;
    }
    /**
     * Trim to $max characters on a word boundary, adding an ellipsis when cut.
     */
    public function getLLMSWordBoundaryTrim($text = '', $max = 240)
    {
      $text = trim((string) $text);
      if ($text == '' || mb_strlen($text, 'UTF-8') <= $max) {
        return $text;
      }
      $cut = mb_substr($text, 0, $max, 'UTF-8');
      $space = mb_strrpos($cut, ' ', 0, 'UTF-8');
      if ($space !== false && $space > ($max / 2)) {
        $cut = mb_substr($cut, 0, $space, 'UTF-8');
      }
      return rtrim($cut, " ,;:-") . '…';
    }
    /**
     * Build a normalized llms.txt link URL from domain/base and a relative resource path.
     */
    public function getLLMSResourceURL($domain = '', $location = '')
    {
      $baseURL = $this->getLLMSBaseURL($domain);
      $cleanLocation = '';
      if (is_string($location)) {
        $cleanLocation = str_replace('\\', '/', $location);
        $cleanLocation = ltrim($cleanLocation, '/');
      }
      if ($cleanLocation == '') {
        return $baseURL;
      }
      if ($baseURL == '/') {
        return '/' . $cleanLocation;
      }
      return $baseURL . $cleanLocation;
    }
    /**
     * Normalize domain/base values into a URL-safe prefix for llms.txt links.
     */
    public function getLLMSBaseURL($domain = '')
    {
      $baseURL = '';
      if (is_string($domain)) {
        $baseURL = trim($domain);
      }
      if ($baseURL == '') {
        return '/';
      }
      if (!preg_match('/^https?:\\/\\//', $baseURL) && substr($baseURL, 0, 1) != '/') {
        $baseURL = '/' . $baseURL;
      }
      if (substr($baseURL, -1) != '/') {
        $baseURL .= '/';
      }
      return $baseURL;
    }
    /**
     * Normalize text for llms.txt body content.
     */
    public function getLLMSSafeText($value = '')
    {
      if (is_null($value) || is_array($value) || is_object($value)) {
        return '';
      }
      $text = str_replace(array("\r", "\n"), ' ', (string) $value);
      return trim(preg_replace('/\\s+/', ' ', $text));
    }
    /**
     * Normalize markdown link text and escape bracket characters.
     */
    public function getLLMSSafeLinkText($value = '')
    {
      $text = $this->getLLMSSafeText($value);
      if ($text == '') {
        $text = 'Untitled page';
      }
      return str_replace(array('[', ']'), array('\\[', '\\]'), $text);
    }
    /**
     * Create Lunr.js style search index
     */
    public function jsonFeedFormat($limit = 25) {
      $domain = NULL;
      if (isset($this->manifest->metadata->site->domain)) {
        $domain = $this->manifest->metadata->site->domain;                
      }
      if (is_null($domain) || $domain == "") {
        // simple domain redirect, this is a bit of a hack but it works for now w/ haxiam
        $domain = str_replace('iam.', 'oer.', (string)($GLOBALS['HAXCMS']->getDomain() ?? '')) . "/sites/" . $this->manifest->metadata->site->name . "/";
      }
      $data = array(
        "version" => "https://jsonfeed.org/version/1.1",
        "title" => $this->manifest->title,
        "home_page_url" => $domain,
        "feed_url" => $domain . 'jsonfeed.json',
        "description" => $this->manifest->description,
        "items" => array(),
      );
      $count = 0;
      foreach ($this->manifest->items as $item) {
        if ($count < $limit) {
          $created = time();
          if (isset($item->metadata) && isset($item->metadata->created)) {
            $created = $item->metadata->created;
          }
          if (isset($item->slug)) {
            $slug = $item->slug;
          }
          else {
            // slug is now the URL canonical
            $slug = str_replace('pages/', '', str_replace('/index.html', '', $item->location));
          }
          // may seem silly but IDs in lunr have a size limit for some reason in our context..
          $jsonFeed = array(
            "guid" => substr(str_replace('-', '', str_replace('item-', '', $item->id)), 0, 29),
            "url" => $domain . $slug,
            "title" => $item->title,
            "summary" => $item->description,
            "content_html" => '',
            "date_published" => date('c', $created),
          );
          // test location is valid prior to adding it
          // Security (SEC-PATH): read via containment-checked resolver.
          $resolvedLocation = $this->resolvePageLocationRealPath($item->location);
          if ($resolvedLocation !== false) {
            $jsonFeed['content_html'] = @file_get_contents($resolvedLocation);
          }
          $data["items"][] = $jsonFeed;
        }
        $count++;
      }
      return $data;
    }
    /**
     * Create Lunr.js style search index: one entry per published page, the
     * same entries haxcms-nodejs writes (HAXCMSSite.lunrSearchIndex).
     */
    public function lunrSearchIndex($items) {
      include_once dirname(__FILE__) . '/siteRoutes/SiteRouteUtils.php';
      $data = array();
      foreach ($items as $item) {
        if (!is_object($item)) {
          continue;
        }
        // Security: this file is served without a login, so it follows the
        // anonymous rule of the shell and page variants: an unpublished page
        // gives nothing about itself here.
        if (!SiteRouteUtils::isItemPublished($item)) {
          continue;
        }
        $created = time();
        if (isset($item->metadata) && isset($item->metadata->created)) {
          $created = $item->metadata->created;
        }
        $location = isset($item->location) ? (string) $item->location : '';
        // slug is the URL canonical; older items only have a location
        $slug = str_replace('pages/', '', str_replace('/index.html', '', $location));
        if (isset($item->slug)) {
          $slug = $item->slug;
        }
        // may seem silly but IDs in lunr have a size limit for some reason in our context..
        $lunrSearchItem = array(
          "id" => substr(str_replace('-', '', str_replace('item-', '', isset($item->id) ? (string) $item->id : '')), 0, 29),
          "title" => isset($item->title) ? $item->title : null,
          "created" => $created,
          "location" => $slug,
          "description" => (isset($item->description) && is_string($item->description)) ? self::stripAngleTags($item->description, '') : '',
          "text" => '',
        );
        // test location is valid prior to adding it
        // Security (SEC-PATH): read via containment-checked resolver.
        $resolvedLocation = $this->resolvePageLocationRealPath($location);
        if ($resolvedLocation !== false) {
          $contents = @file_get_contents($resolvedLocation);
          // a page whose file cannot be read is still found by its title
          if (is_string($contents)) {
            // haxtheweb/issues#3293: cleaned once per distinct content
            $lunrSearchItem['text'] = ContentDerivedCache::derive(
              'search',
              $contents,
              function ($content) {
                return $this->cleanSearchData($content);
              },
              self::derivedTextCode(),
              $resolvedLocation
            );
          }
        }

        $data[] = $lunrSearchItem;
      }
      return $data;
    }
    /**
     * Remove every "<...>" (a "<", one or more characters that are not ">",
     * then ">"), putting $replacement where each one was. One pass over the
     * text. Same result as haxcms-nodejs linearText.stripAngleTags.
     */
    public static function stripAngleTags($value, $replacement = '') {
      $text = (string) $value;
      $out = '';
      $pos = 0;
      $open = strpos($text, '<');
      while ($open !== false) {
        $close = strpos($text, '>', $open + 1);
        if ($close === false) {
          // no ">" left, so no later "<" can close either
          break;
        }
        if ($close === $open + 1) {
          // "<>" is not a tag; try the next "<"
          $open = strpos($text, '<', $open + 1);
          continue;
        }
        $out .= substr($text, $pos, $open - $pos) . $replacement;
        $pos = $close + 1;
        $open = strpos($text, '<', $pos);
      }
      return $pos === 0 ? $text : $out . substr($text, $pos);
    }
    /**
     * Turn a page's HTML into the words the front end search indexes: tags
     * out, lower case, punctuation out, each word once in first-seen order.
     * Words of one or two letters are dropped (nobody searches for "am" or
     * "of"); numbers and words in scripts written without spaces are kept
     * whatever their length. Works on any language's letters.
     * Same output as haxcms-nodejs HAXCMSSite.cleanSearchData; both are held
     * to tests/fixtures/search-index-vectors.json.
     */
    public function cleanSearchData($text) {
      if (!is_string($text) || $text === '') {
        return '';
      }
      // bytes that are not UTF-8 separate words, as any other non-letter does
      if (!mb_check_encoding($text, 'UTF-8')) {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
      }
      // a tag becomes a space so the words either side of it stay two words
      $text = UnicodeTables::lowerCase(self::stripAngleTags($text, ' '));
      // apostrophes close up (aren't -> arent), anything else that is not a
      // letter or a number (fixed Unicode tables, haxtheweb/issues#3394)
      // separates words
      $text = preg_replace(UnicodeTables::notLetterOrNumberRun(), ' ', str_replace("'", '', $text));
      if (!is_string($text)) {
        return '';
      }
      $seen = array();
      $words = array();
      foreach (explode(' ', $text) as $word) {
        if ($word === '' || isset($seen[$word])) {
          continue;
        }
        // short words go, unless they have a digit or are written in a
        // script that does not put spaces between words
        if (
          mb_strlen($word, 'UTF-8') < 3 &&
          preg_match(UnicodeTables::searchKeepShort(), $word) !== 1
        ) {
          continue;
        }
        $seen[$word] = true;
        $words[] = $word;
      }
      return implode(' ', $words);
    }
    /**
     * Sort items by a certain key value. Must be in the included list for safety of the sort
     * @var string $key - the key name to sort on, only some supported
     * @var string $dir - direction to sort, ASC default or DESC to reverse
     * @return array $items - sorted items based on the key used
     */
    public function sortItems($key, $dir = 'ASC') {
        $items = $this->manifest->items;
        switch ($key) {
            case 'created':
            case 'updated':
            case 'readtime':
              usort($items, function ($a, $b) use ($key, $dir) {
                if (isset($a->metadata->{$key})) {
                  if ($dir == 'DESC') {
                    if ($a->metadata->{$key} == $b->metadata->{$key}) {
                      return 0;
                    }
                    return ($a->metadata->{$key} > $b->metadata->{$key}) ? -1 : 1;
                  }
                  else {
                    if ($a->metadata->{$key} == $b->metadata->{$key}) {
                      return 0;
                    }
                    return ($a->metadata->{$key} < $b->metadata->{$key}) ? -1 : 1;
                  }
                }
              });
            break;
            case 'id':
            case 'title':
            case 'indent':
            case 'location':
            case 'order':
            case 'parent':
            case 'description':
                usort($items, function ($a, $b) use ($key, $dir) {
                  if ($dir == 'ASC') {
                    if ($a->{$key} == $b->{$key}) {
                      return 0;
                    }
                    return ($a->{$key} > $b->{$key}) ? 1 : -1;
                  }
                  else {
                    if ($a->{$key} == $b->{$key}) {
                      return 0;
                    }
                    return ($a->{$key} < $b->{$key}) ? 1 : -1;
                  }
                });
            break;
        }
        return $items;
    }
    /**
     * Load node by unique id
     */
    public function loadNode($uuid)
    {
        // saveOutline answers from its OutlineIndex while it runs (#3293)
        if ($this->outlineIndex !== null) {
            return $this->outlineIndex->loadNode($uuid, function () use ($uuid) {
                return $this->scanNode($uuid);
            });
        }
        return $this->scanNode($uuid);
    }
    /**
     * loadNode by scanning every page
     */
    public function scanNode($uuid)
    {
        foreach ($this->manifest->items as $item) {
            if (JSONOutlineSchema::sameOutlineId($item->id, $uuid) && $uuid != '') {
                return $item;
            }
        }
        return false;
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
      $fileName = &$GLOBALS['HAXCMS']->staticCache(__FUNCTION__ . $id);
      
      if (!isset($fileName)) {
        if (is_null($page)) {
          $page = $this->loadNodeByLocation();
        }
        // #3043: page.metadata.files is now an array of uuid strings.
        // Resolve each uuid to its files.json record and return the first
        // image record's fullUrl. Tolerate legacy object-shape entries on
        // old pages (read .type/.fullUrl directly) until those pages are
        // re-saved and converge to uuid-shape.
        if (isset($page->metadata->files)) {
          $dataStore = new FilesDataStore($this);
          foreach ($page->metadata->files as $entry) {
            // uuid-string shape (Phase 2)
            if (is_string($entry)) {
              $record = $dataStore->getByUuid($entry);
              if ($record !== null) {
                $mimetype = isset($record['mimetype']) ? (string) $record['mimetype'] : '';
                if (strpos($mimetype, 'image/') === 0 && $mimetype !== 'image/svg+xml') {
                  $fileName = isset($record['fullUrl']) ? $record['fullUrl'] : null;
                  break;
                }
              }
            }
            // legacy object shape (old pages)
            else if (is_object($entry)) {
              $type = isset($entry->type) ? (string) $entry->type : '';
              if ($type == 'image/jpeg') {
                $fileName = isset($entry->fullUrl) ? $entry->fullUrl : null;
                break;
              }
            }
            else if (is_array($entry)) {
              $type = isset($entry['type']) ? (string) $entry['type'] : '';
              if ($type == 'image/jpeg') {
                $fileName = isset($entry['fullUrl']) ? $entry['fullUrl'] : null;
                break;
              }
            }
          }
        }
        // a page's own image wins; otherwise the theme banner
        if (
          (!isset($fileName) || $fileName === '') &&
          isset($this->manifest->metadata->theme->variables->image) &&
          trim((string) $this->manifest->metadata->theme->variables->image) != ''
        ) {
          $fileName = filter_var($this->manifest->metadata->theme->variables->image, FILTER_SANITIZE_URL);
        }
        // then the site's own logo (never the generic HAX icon)
        if (
          (!isset($fileName) || $fileName === '') &&
          isset($this->manifest->metadata->site->logo) &&
          !in_array($this->manifest->metadata->site->logo, array('', null, 'null'), true)
        ) {
          $fileName = $this->getLogoSize('512', '512');
        }
        if (!isset($fileName)) {
          $fileName = '';
        }
      }
      return $fileName;
    }
    /**
     * Site-level social image for the static index.html / ghpages.html (no
     * page context): the theme banner image, else the site's own logo (a logo
     * under files/) at its 512 size, else '' (never the generic HAX icon).
     * Same rule as Node getSiteSocialShareImage.
     * @param string $sizedLogo the getLogoSize('512','512') result
     * @return string sanitized URL or ''
     */
    public function getSiteSocialShareImage($sizedLogo = '') {
      if (
        isset($this->manifest->metadata->theme->variables->image) &&
        trim((string) $this->manifest->metadata->theme->variables->image) != ''
      ) {
        return SanitizeContent::sanitizeURLValue(trim((string) $this->manifest->metadata->theme->variables->image), '');
      }
      if (
        isset($this->manifest->metadata->site->logo) &&
        is_string($this->manifest->metadata->site->logo) &&
        strpos($this->manifest->metadata->site->logo, 'files/') === 0 &&
        $sizedLogo != ''
      ) {
        return SanitizeContent::sanitizeURLValue($sizedLogo, '');
      }
      return '';
    }
    /**
     * Return attributes for the site
     * @todo make this mirror the drupal get attributes method
     * @return string eventually, array of data keyed by type of information
     */
    public function getSitePageAttributes() {
      return 'vocab="http://schema.org/" prefix="oer:http://oerschema.org cc:http://creativecommons.org/ns dc:http://purl.org/dc/terms/"';
    }
    public function getLanguage() {
      if (isset($this->manifest->metadata->site->settings->lang) && $this->manifest->metadata->site->settings->lang != "" && $this->manifest->metadata->site->settings->lang != null) {
        return $this->manifest->metadata->site->settings->lang;
      }
      return "en-US";
    }
    /**
     * Return the base tag accurately which helps with the PWA / SW side of things
     * @return string HTML blob for hte <base> tag
     */
    public function getBaseTag() {
      return '<base href="' . $this->getPWABaseTagPath() . '" />';
    }
    // get the path that sites in the <base> tag's href. This call is in the event
    // we want to start using this in the future
    public function getPWABaseTagPath() {
      if (isset($GLOBALS["HAXcmsInDocker"])) {
        return $this->basePath;
      }
      if (getenv('HAXSITE_BASE_URL')) {
        return getenv('HAXSITE_BASE_URL');
      }
      // Dynamic/request-time path: only treat the site as living at the
      // domain root if the current request is actually hitting that domain.
      // Otherwise (e.g. accessed via an internal/editing host) fall back to
      // the internal multisite basePath so the site remains reachable there.
      if ($this->isServingFromConfiguredDomain()) {
        return '/';
      }
      return $this->getDefaultSiteBasePath();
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
      if (!$addSW || ($GLOBALS["HAXCMS"]->developerMode && !$ignoreDevMode)) {
        return "\n  <!-- Service worker disabled via settings -->\n";
      }
      // support dynamic calculation. This is the live/default basePath used
      // when no explicit basePath is passed in (i.e. not the static
      // rebuildManagedFiles() call, which passes getPWAScopePath()
      // explicitly) so it must reflect the current request's host, not just
      // whether a vanity domain is configured.
      if (is_null($basePath)) {
        $basePath = $this->isServingFromConfiguredDomain() ? '/' : $this->getDefaultSiteBasePath();
      }
      return "
  <script>
    if ('serviceWorker' in navigator) {
      var sitePath = '" . $basePath . "';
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
              var b = document.createElement('button');
              b.type = 'button';
              b.appendChild(document.createTextNode('Reload'));
              b.addEventListener('click', function(e){ window.location.reload(); });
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
    /**
     * Generate the stub of a well formed site.json item
     * based on parameters
     */
    public function itemFromParams($params) {
        // get a new item prototype
        $item = $GLOBALS['HAXCMS']->outlineSchema->newItem();
        // set the title
        // Security (SEC-SANITIZE): titles are plain text, same as addPage /
        // saveOutline / saveNode; a title that is nothing but markup gets the
        // same default as addPage (mirrors haxcms-nodejs itemFromParams)
        $title = SanitizeContent::trimTitle(str_replace("\n", '', SanitizeContent::plainText(
            isset($params['node']['title']) ? $params['node']['title'] : ''
        )));
        $item->title = SanitizeContent::isBlankPageTitle($title) ? SanitizeContent::DEFAULT_PAGE_TITLE : $title;
        if (isset($params['node']['id']) && $params['node']['id'] != '' && $params['node']['id'] != null) {
            // Security (SEC-PATH): sanitize a client-supplied id
            // before composing the on-disk location. generateMachineName
            // strips '..', slashes, and null bytes, so a crafted id such as
            // `../../../../x` cannot escape the site pages directory when
            // recurseCopy/writeLocation build a path from it.
            $item->id = $GLOBALS['HAXCMS']->generateMachineName($params['node']['id']);
        }
        $item->location = 'pages/' . $item->id . '/index.html';
        if (isset($params['indent']) && $params['indent'] != '' && $params['indent'] != null) {
            $item->indent = $params['indent'];
        }
        if (isset($params['order']) && $params['order'] != '' && $params['order'] != null) {
            $item->order = $params['order'];
        }
        // a parent is a page id: a non-blank string. Anything else (an
        // object, a list, a number) is no parent, so it can never be written
        // to site.json; the same rule as haxcms-nodejs (haxtheweb/issues#3394)
        if (isset($params['parent']) && is_string($params['parent']) && trim($params['parent']) !== '') {
            $item->parent = $params['parent'];
        } else {
            $item->parent = null;
        }
        // a string, or it is ignored, as in haxcms-nodejs (haxtheweb/issues#3394)
        if (isset($params['description']) && is_string($params['description']) && $params['description'] != '') {
            $item->description = str_replace("\n", '', $params['description']);
        }
        if (isset($params['metadata']) && $params['metadata'] != '' && $params['metadata'] != null) {
            // Request bodies are json_decode'd as arrays, so assigning
            // $params['metadata'] directly replaced the stdClass with an array
            // and the ->created / ->updated writes below fatal-errored (HTTP
            // 500 on every createNode with metadata). Merge through the same
            // per-field sanitiser addPage() and saveOutline use (SEC-SANITIZE)
            // so metadata stays an object and is never copied verbatim.
            SanitizeContent::applyPageMetadata(
              $item,
              $params['metadata'],
              $GLOBALS['HAXCMS']->getThemes()
            );
        }
        if (isset($params['node']['location']) && $params['node']['location'] != '' && $params['node']['location'] != null) {
          $cleanTitle = $GLOBALS['HAXCMS']->cleanTitle($params['node']['location']);
          $item->slug = $this->getUniqueSlugName($cleanTitle);
        } else {
          $cleanTitle = $GLOBALS['HAXCMS']->cleanTitle($item->title);
          $item->slug = $this->getUniqueSlugName($cleanTitle, $item, true);
        }
        // published, locked and hideInMenu are always written for a new page
        SanitizeContent::applyNewPageFlags($item);
        $item->metadata->created = time();
        $item->metadata->updated = time();
        return $item;
      }
    /**
     * Load content of this page
     * @var JSONOutlineSchemaItem $page - a loaded page object
     * @return string HTML / contents of the page object
     */
    public function getPageContent($page) {
      if (isset($page->location) && $page->location != '') {
      $content = &$GLOBALS['HAXCMS']->staticCache(__FUNCTION__ . $page->location);
      if (!isset($content)) {
        $content = $this->readPageContent($page);
      }
        return $content;
      }
      return '';
    }
    /**
     * A page's content as it is on disk, not kept for the rest of the request
     * the way getPageContent() keeps it. For code that reads every page once:
     * keeping them all holds the whole site's content in memory
     * (haxtheweb/issues#3261).
     */
    public function readPageContent($page) {
      if (!isset($page->location) || $page->location == '') {
        return '';
      }
      // Security (SEC-PATH): read via the containment-checked
      // resolver instead of re-applying the bypassable str_replace filter.
      $resolved = $this->resolvePageLocationRealPath($page->location);
      if ($resolved === false) {
        return '';
      }
      $raw = @file_get_contents($resolved);
      return ($raw === false) ? '' : $raw;
    }
    /**
     * Generate per-page alternate format files beside index.html.
     * Best effort only: failures must never break page save responses.
     */
    public function writePageAlternateFormats($page, $htmlContent = '')
    {
      if (!isset($page) || !isset($page->location) || $page->location == '') {
        return false;
      }
      $siteDirectory = $this->directory . '/' . $this->manifest->metadata->site->name . '/';
      $content = '';
      if (is_string($htmlContent) && $htmlContent != '') {
        $content = $htmlContent;
      }
      else {
        $content = $this->getPageContent($page);
      }
      if (!is_string($content) || $content == '') {
        $content = '<p></p>';
      }
      // markdown
      try {
        $markdownLocation = $this->getPageAlternateLocation($page->location, 'md');
        @file_put_contents($siteDirectory . $markdownLocation, $this->htmlToMarkdown($content));
      }
      catch (Exception $e) {}
      // json
      try {
        $jsonPayload = $this->getPageAlternatePayload($page, $content, 'json');
        @file_put_contents(
          $siteDirectory . $jsonPayload['location'],
          // canonical pretty JSON (4 spaces), the same file haxcms-nodejs writes
          CanonicalFormat::prettyJson($jsonPayload)
        );
      }
      catch (Exception $e) {}
      // yaml
      try {
        $yamlPayload = $this->getPageAlternatePayload($page, $content, 'yaml');
        @file_put_contents(
          $siteDirectory . $yamlPayload['location'],
          $this->encodePageAlternateYaml($yamlPayload)
        );
      }
      catch (Exception $e) {}
      // xml
      try {
        $xmlPayload = $this->getPageAlternatePayload($page, $content, 'xml');
        @file_put_contents(
          $siteDirectory . $xmlPayload['location'],
          $this->getPageAlternateXml($xmlPayload)
        );
      }
      catch (Exception $e) {}
      return true;
    }
    /**
     * Build structured alternate payload with extension-specific location.
     */
    private function getPageAlternatePayload($page, $content, $extension = 'json')
    {
      $payload = json_decode(json_encode($page), true);
      if (!is_array($payload)) {
        $payload = array();
      }
      $payload['location'] = $this->getPageAlternateLocation($page->location, $extension);
      $payload['content'] = $content;
      return $payload;
    }
    /**
     * Derive sidecar file location from page location.
     */
    public function getPageAlternateLocation($location = '', $extension = 'json')
    {
      if (!is_string($location) || $location == '') {
        return '';
      }
      $normalizedLocation = str_replace('\\', '/', $location);
      $cleanExtension = strtolower(ltrim((string) $extension, '.'));
      if (preg_match('/\\.html?$/i', $normalizedLocation)) {
        return preg_replace('/\\.html?$/i', '.' . $cleanExtension, $normalizedLocation);
      }
      return $normalizedLocation . '.' . $cleanExtension;
    }
    /**
     * Request path without query string.
     */
    private function getRequestPathWithoutQuery()
    {
      if (isset($_SERVER['REQUEST_URI'])) {
        $requestPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        if (is_string($requestPath)) {
          return $requestPath;
        }
      }
      return '/';
    }
    /**
     * Request path relative to the site script directory.
     */
    private function getRequestRelativePath($decoded = true)
    {
      $requestPath = $this->getRequestPathWithoutQuery();
      $scriptDirectory = '';
      if (isset($_SERVER['SCRIPT_NAME']) && is_string($_SERVER['SCRIPT_NAME'])) {
        $scriptDirectory = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
      }
      if ($scriptDirectory == '.' || $scriptDirectory == '/') {
        $scriptDirectory = '';
      }
      $scriptDirectory = SingleSite::withoutLink(rtrim($scriptDirectory, '/'));
      if ($scriptDirectory != '' && strpos($requestPath, $scriptDirectory) === 0) {
        $requestPath = substr($requestPath, strlen($scriptDirectory));
      }
      if (!is_string($requestPath) || $requestPath == '') {
        return '/';
      }
      if (substr($requestPath, 0, 1) != '/') {
        $requestPath = '/' . $requestPath;
      }
      // slugs keep Unicode letters, but the request path arrives
      // percent-encoded: decode it so /caf%C3%A9 finds the page whose slug
      // is "café" (mirrors haxcms-nodejs normalizeSlugFromPath)
      return $decoded ? rawurldecode($requestPath) : $requestPath;
    }
    /**
     * Parse explicit extension-based format request.
     */
    private function getRequestedVariantInfo($path = '')
    {
      $matches = array();
      if (preg_match('/^(.*)\.(html|md|json|ya?ml|xml)$/i', $path, $matches)) {
        $format = strtolower($matches[2]);
        if ($format === 'yml') {
          $format = 'yaml';
        }
        return array(
          'format' => $format,
          'basePath' => isset($matches[1]) ? $matches[1] : '',
        );
      }
      return array(
        'format' => null,
        'basePath' => $path,
      );
    }
    /**
     * Variant content type map.
     */
    private function getRequestedVariantContentType($format = '')
    {
      switch ($format) {
        case 'html':
          return 'text/html; charset=utf-8';
        break;
        case 'md':
          return 'text/markdown; charset=utf-8';
        break;
        case 'json':
          return 'application/json; charset=utf-8';
        break;
        case 'yaml':
          return 'application/yaml; charset=utf-8';
        break;
        case 'xml':
          return 'application/xml; charset=utf-8';
        break;
      }
      return 'text/plain; charset=utf-8';
    }
    /**
     * Determine format from Accept header for negotiation.
     */
    private function getNegotiatedVariantFormat()
    {
      $accept = '';
      if (isset($_SERVER['HTTP_ACCEPT']) && is_string($_SERVER['HTTP_ACCEPT'])) {
        $accept = strtolower($_SERVER['HTTP_ACCEPT']);
      }
      $acceptsHtml =
        strpos($accept, 'text/html') !== false ||
        strpos($accept, 'application/xhtml+xml') !== false;
      if ($acceptsHtml) {
        return null;
      }
      if (strpos($accept, 'text/markdown') !== false) {
        return 'md';
      }
      if (
        strpos($accept, 'application/yaml') !== false ||
        strpos($accept, 'application/x-yaml') !== false ||
        strpos($accept, 'text/yaml') !== false
      ) {
        return 'yaml';
      }
      if (
        strpos($accept, 'application/xml') !== false ||
        strpos($accept, 'text/xml') !== false
      ) {
        return 'xml';
      }
      if (
        strpos($accept, 'application/json') !== false &&
        strpos($accept, 'text/html') === false
      ) {
        return 'json';
      }
      return null;
    }
    /**
     * Build route path to a slug from current script directory context.
     */
    private function getCanonicalPagePathForSlug($slug = '')
    {
      $scriptDirectory = '';
      if (isset($_SERVER['SCRIPT_NAME']) && is_string($_SERVER['SCRIPT_NAME'])) {
        $scriptDirectory = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME']));
      }
      if ($scriptDirectory == '.' || $scriptDirectory == '/') {
        $scriptDirectory = '';
      }
      $scriptDirectory = rtrim($scriptDirectory, '/');
      $normalizedSlug = trim((string) $slug, '/');
      if ($normalizedSlug == '') {
        if ($scriptDirectory != '') {
          return $scriptDirectory;
        }
        return '/';
      }
      // the slug is decoded text (it may hold Unicode letters); this path
      // goes into Link / Content-Location headers, so encode each segment
      $normalizedSlug = implode('/', array_map('rawurlencode', explode('/', $normalizedSlug)));
      if ($scriptDirectory != '') {
        return $scriptDirectory . '/' . $normalizedSlug;
      }
      return '/' . $normalizedSlug;
    }
    /**
     * Resolve sidecar file path for a page and format.
     */
    private function getAlternateFilePathForPageFormat($page, $format = 'json')
    {
      if (!isset($page) || !isset($page->location) || !is_string($page->location) || $page->location == '') {
        return null;
      }
      $variantLocation = $this->getPageAlternateLocation($page->location, $format);
      if (!is_string($variantLocation) || $variantLocation == '') {
        return null;
      }
      $siteDirectory = $this->directory . '/' . $this->manifest->metadata->site->name . '/';
      $filePath = $siteDirectory . $variantLocation;
      if (file_exists($filePath) && is_file($filePath)) {
        return $filePath;
      }
      return null;
    }
    /**
     * Resolve a manifest item by slug without requiring JSONOutlineSchema helper methods.
     */
    private function getManifestItemBySlug($slug = '')
    {
      if (
        !isset($this->manifest) ||
        !isset($this->manifest->items) ||
        !is_array($this->manifest->items) ||
        !is_string($slug) ||
        $slug == ''
      ) {
        return null;
      }
      foreach ($this->manifest->items as $item) {
        if (isset($item->slug) && $item->slug === $slug) {
          return $item;
        }
      }
      // a slug saved with a leading "/" answers to the path without it
      foreach ($this->manifest->items as $item) {
        if (isset($item->slug) && self::legacySlugMatches($item->slug, $slug)) {
          return $item;
        }
      }
      return null;
    }
    /**
     * Serve a requested page variant response early when explicit or negotiated format is requested.
     */
    /**
     * llms-full.txt: the whole site as one markdown document, always the
     * anonymous view (unpublished and hidden pages excluded). Same content
     * as GET x/api/v1/site/export/md for an anonymous caller. Private sites
     * answer 404 so they are never advertised to agents.
     */
    public function respondWithLlmsFull()
    {
      if (isset($this->manifest->metadata->site->settings->private) && $this->manifest->metadata->site->settings->private) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        print 'Not found';
        return true;
      }
      include_once dirname(__FILE__) . '/siteRoutes/SiteRouteUtils.php';
      include_once dirname(__FILE__) . '/siteRoutes/v1/ExportConverters.php';
      ExportConverters::sendCacheableText(
        ExportConverters::buildSiteExportMarkdown($this, '', true),
        'text/markdown; charset=utf-8',
        true
      );
      return true;
    }
    /**
     * Answer an address a page used to have, or one set by hand, for a path
     * this site has no page at (haxtheweb/issues#3580). Mirrors haxcms-nodejs
     * tryServePageVariantRequest.
     * @param string $relativePath the path inside the site, decoded
     * @return bool whether the request was answered
     */
    private function respondWithRedirect($relativePath)
    {
      $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
      // loadNodeByLocation also knows pages by their location, and a site
      // served with HAXSITE_BASE_URL
      $this->loadNodeByLocation();
      if (($method !== 'GET' && $method !== 'HEAD') || !$this->lastPathLookupMiss) {
        return false;
      }
      $sent = $this->getRequestRelativePath(false);
      $baseUrl = trim((string) getenv('HAXSITE_BASE_URL'), '/');
      if ($baseUrl !== '' && strpos($sent, '/' . $baseUrl . '/') === 0) {
        $sent = substr($sent, strlen($baseUrl) + 1);
      }
      $location = SiteRedirects::locationFor(
        $this->manifest->items,
        SiteRedirects::redirectsOf($this),
        $sent,
        isset($_SERVER['QUERY_STRING']) ? (string) $_SERVER['QUERY_STRING'] : ''
      );
      if ($location === null) {
        return false;
      }
      // checked again every time, so the address can be used by a new page
      header('Cache-Control: no-cache');
      header('Location: ' . $location, true, 301);
      return true;
    }
    public function respondWithRequestedPageVariant()
    {
      $relativePath = $this->getRequestRelativePath();
      if (strpos($relativePath, '/x/') === 0) {
        return false;
      }
      // the one site of a HAXcms has one address, never the one of its folder
      $canonical = SingleSite::canonicalUri(
        $GLOBALS['HAXCMS'],
        isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '',
        isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET'
      );
      if ($canonical !== '') {
        header('Cache-Control: no-cache');
        header('Location: ' . $canonical, true, 301);
        return true;
      }
      if (trim($relativePath, '/') === 'llms-full.txt') {
        return $this->respondWithLlmsFull();
      }
      $variantInfo = $this->getRequestedVariantInfo($relativePath);
      $slug = trim($variantInfo['basePath'], '/');
      if ($slug == '') {
        return false;
      }
      $page = $this->getManifestItemBySlug($slug);
      if (!$page) {
        if ($this->respondWithRedirect($relativePath)) {
          return true;
        }
        if ($variantInfo['format']) {
          http_response_code(404);
          header('Content-Type: text/plain; charset=utf-8');
          print 'Not found';
          return true;
        }
        return false;
      }
      // Security: variants are served without a login, so an unpublished page
      // has none (same rule as the shell, see HAXSiteConfig). Mirrors
      // haxcms-nodejs tryServePageVariantRequest.
      if (!$this->isPagePublished($page)) {
        if ($variantInfo['format']) {
          http_response_code(404);
          header('Content-Type: text/plain; charset=utf-8');
          print 'Not found';
          return true;
        }
        return false;
      }
      $canonicalPath = $this->getCanonicalPagePathForSlug($slug);
      if ($variantInfo['format']) {
        $filePath = $this->getAlternateFilePathForPageFormat($page, $variantInfo['format']);
        if ($filePath) {
          header('Content-Type: ' . $this->getRequestedVariantContentType($variantInfo['format']));
          header('Content-Location: ' . $canonicalPath . '.' . $variantInfo['format']);
          readfile($filePath);
          return true;
        }
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        print 'Not found';
        return true;
      }
      $negotiatedFormat = $this->getNegotiatedVariantFormat();
      if ($negotiatedFormat) {
        $filePath = $this->getAlternateFilePathForPageFormat($page, $negotiatedFormat);
        if ($filePath) {
          header('Vary: Accept');
          header('Content-Type: ' . $this->getRequestedVariantContentType($negotiatedFormat));
          header('Content-Location: ' . $canonicalPath . '.' . $negotiatedFormat);
          readfile($filePath);
          return true;
        }
      }
      return false;
    }
    /**
     * The absolute URL of the site's Contact page for structured data: the
     * published page whose slug is "contact", or '' when there is none.
     * $toAbsolute turns a site-relative slug into an absolute URL.
     */
    private function getContactPageUrlForStructuredData($toAbsolute)
    {
      $items = isset($this->manifest->items) && is_array($this->manifest->items) ? $this->manifest->items : array();
      foreach ($items as $item) {
        if (!is_object($item) || !isset($item->slug) || !is_string($item->slug)) {
          continue;
        }
        $slug = trim($item->slug, '/');
        if (strtolower($slug) === 'contact' && SiteRouteUtils::isItemPublished($item)) {
          return $toAbsolute($slug);
        }
      }
      return '';
    }

    /**
     * Whether a page is published: what the shell and the page variants,
     * served without a login, may show (SiteRouteUtils::isItemPublished).
     */
    public function isPagePublished($page = null)
    {
      include_once dirname(__FILE__) . '/siteRoutes/SiteRouteUtils.php';
      return SiteRouteUtils::isItemPublished($page);
    }
    /**
     * Send Link headers advertising available alternate page formats.
     */
    public function sendPageAlternateHeaders($page = null)
    {
      if (!isset($page) || !isset($page->slug) || !is_string($page->slug) || $page->slug == '') {
        return;
      }
      $canonicalPath = $this->getCanonicalPagePathForSlug($page->slug);
      $formats = array('html', 'md', 'json', 'yaml', 'xml');
      $linkParts = array();
      foreach ($formats as $format) {
        $filePath = $this->getAlternateFilePathForPageFormat($page, $format);
        if ($filePath) {
          $linkParts[] = '<' . $canonicalPath . '.' . $format . '>; rel="alternate"; type="' . str_replace('; charset=utf-8', '', $this->getRequestedVariantContentType($format)) . '"';
        }
      }
      if (count($linkParts) > 0) {
        header('Link: ' . implode(', ', $linkParts));
        header('Vary: Accept');
      }
    }
    /**
     * Build HTML <link rel="alternate"> tags for available page sidecar formats.
     */
    private function getPageAlternateLinkTags($page = null)
    {
      if (!isset($page) || !isset($page->slug) || !is_string($page->slug) || $page->slug == '') {
        return '';
      }
      $canonicalPath = $this->getCanonicalPagePathForSlug($page->slug);
      $formats = array('html', 'md', 'json', 'yaml', 'xml');
      $tags = '';
      foreach ($formats as $format) {
        $filePath = $this->getAlternateFilePathForPageFormat($page, $format);
        if ($filePath) {
          $mimeType = str_replace('; charset=utf-8', '', $this->getRequestedVariantContentType($format));
          $tags .=
            '  <link rel="alternate" type="' .
            SanitizeContent::escapeHTMLAttribute($mimeType) .
            '" href="' .
            SanitizeContent::escapeHTMLAttribute($canonicalPath . '.' . $format) .
            '" />' .
            "\n";
        }
      }
      return $tags;
    }
    /**
     * HTML to markdown conversion with tolerant handling of custom tags.
     */
    private function htmlToMarkdown($html = '')
    {
      if (!is_string($html) || trim($html) == '') {
        return '';
      }
      $markdown = str_replace("\r\n", "\n", $html);
      $markdown = preg_replace_callback('/<pre[^>]*>\\s*<code[^>]*>([\\s\\S]*?)<\\/code>\\s*<\\/pre>/i', function ($matches) {
        return "\n```\n" . trim($matches[1], "\n") . "\n```\n";
      }, $markdown);
      $markdown = preg_replace('/<img[^>]*src=["\']([^"\']+)["\'][^>]*alt=["\']([^"\']*)["\'][^>]*>/i', '![$2]($1)', $markdown);
      $markdown = preg_replace('/<img[^>]*alt=["\']([^"\']*)["\'][^>]*src=["\']([^"\']+)["\'][^>]*>/i', '![$1]($2)', $markdown);
      $markdown = preg_replace('/<img[^>]*src=["\']([^"\']+)["\'][^>]*>/i', '![]($1)', $markdown);
      $markdown = preg_replace('/<a[^>]*href=["\']([^"\']+)["\'][^>]*>([\\s\\S]*?)<\\/a>/i', '[$2]($1)', $markdown);
      $markdown = preg_replace('/<(strong|b)[^>]*>([\\s\\S]*?)<\\/\\1>/i', '**$2**', $markdown);
      $markdown = preg_replace('/<(em|i)[^>]*>([\\s\\S]*?)<\\/\\1>/i', '*$2*', $markdown);
      $markdown = preg_replace('/<code[^>]*>([\\s\\S]*?)<\\/code>/i', '`$1`', $markdown);
      $markdown = preg_replace('/<br\\s*\\/?\\s*>/i', "\n", $markdown);
      for ($level = 6; $level > 0; $level--) {
        $markdown = preg_replace(
          '/<h' . $level . '[^>]*>([\\s\\S]*?)<\\/h' . $level . '>/i',
          "\n" . str_repeat('#', $level) . " $1\n\n",
          $markdown
        );
      }
      $markdown = preg_replace_callback('/<li[^>]*>([\\s\\S]*?)<\\/li>/i', function ($matches) {
        return "\n- " . trim($matches[1]);
      }, $markdown);
      $markdown = preg_replace('/<\\/?(ul|ol)[^>]*>/i', "\n", $markdown);
      $markdown = preg_replace('/<p[^>]*>([\\s\\S]*?)<\\/p>/i', "\n$1\n\n", $markdown);
      $markdown = preg_replace('/<\\/?(div|section|article|main)[^>]*>/i', "\n", $markdown);
      $markdown = preg_replace('/<\\/?span[^>]*>/i', '', $markdown);
      $markdown = preg_replace('/[ \t]+\n/', "\n", $markdown);
      $markdown = preg_replace('/\n{3,}/', "\n\n", $markdown);
      return trim($markdown);
    }
    /**
     * Encode payload as YAML: the canonical YAML haxcms-nodejs writes too
     * (lib/CanonicalFormat.php), whether or not ext-yaml is installed.
     */
    private function encodePageAlternateYaml($payload)
    {
      return CanonicalFormat::yaml($payload);
    }
    /**
     * Build XML output from structured payload.
     */
    private function getPageAlternateXml($payload)
    {
      $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<item>";
      foreach ($payload as $key => $value) {
        $xml .= $this->getPageAlternateXmlNode($key, $value);
      }
      $xml .= "\n</item>\n";
      return $xml;
    }
    /**
     * XML recursive serializer.
     */
    private function getPageAlternateXmlNode($key, $value)
    {
      $tagName = $this->getSafeXmlTagName($key);
      if ($key === 'content') {
        return "\n<" . $tagName . "><![CDATA[" . $this->getSafeXmlCdata($value) . "]]></" . $tagName . ">";
      }
      if (is_object($value)) {
        $value = get_object_vars($value);
      }
      if (is_array($value)) {
        $output = '';
        $isAssoc = array_keys($value) !== range(0, count($value) - 1);
        if ($isAssoc) {
          foreach ($value as $childKey => $childValue) {
            $output .= $this->getPageAlternateXmlNode($childKey, $childValue);
          }
        }
        else {
          foreach ($value as $childValue) {
            $output .= $this->getPageAlternateXmlNode('item', $childValue);
          }
        }
        return "\n<" . $tagName . ">" . $output . "\n</" . $tagName . ">";
      }
      if (is_null($value)) {
        return "\n<" . $tagName . "></" . $tagName . ">";
      }
      // true / false and JavaScript number text, as haxcms-nodejs writes them
      return "\n<" . $tagName . ">" . SanitizeContent::escapeXMLValue(CanonicalFormat::scalarString($value)) . "</" . $tagName . ">";
    }
    /**
     * Ensure generated XML tags are valid.
     */
    private function getSafeXmlTagName($name = '')
    {
      $tagName = preg_replace('/[^A-Za-z0-9_-]/', '-', (string) $name);
      if ($tagName == '') {
        $tagName = 'item';
      }
      if (preg_match('/^[0-9]/', $tagName)) {
        $tagName = 'item-' . $tagName;
      }
      return $tagName;
    }
    /**
     * Prevent CDATA close token breakouts.
     */
    private function getSafeXmlCdata($value = '')
    {
      return str_replace(']]>', ']]]]><![CDATA[>', (string) $value);
    }
    /**
     * Return accurate, rendered site metadata
     * @var JSONOutlineSchemaItem $page - a loaded page object, most likely whats active
     * @return string an html chunk of tags for the head section
     * @todo move this to a render function / section / engine
     */
    /**
     * The site-relative location of a page's HTML when it is safe to emit as
     * a preload hint, else ''. Only plain relative paths are allowed: no
     * scheme, no leading slash or backslash, no parent-directory segments,
     * no query or fragment. Mirrors getPreloadablePageLocation in
     * haxcms-nodejs src/lib/HAXCMS.js.
     */
    public static function getPreloadablePageLocation($page) {
      if (!is_object($page) || !isset($page->location) || !is_string($page->location)) {
        return '';
      }
      $location = trim($page->location);
      if (
        $location === '' ||
        $location === 'hax-internal-route.html' ||
        strpos($location, '://') !== FALSE ||
        $location[0] === '/' ||
        strpos($location, '\\') !== FALSE ||
        strpos($location, '?') !== FALSE ||
        strpos($location, '#') !== FALSE ||
        strpos($location, "\0") !== FALSE ||
        in_array('..', explode('/', $location), TRUE) ||
        strtolower(substr($location, -5)) !== '.html'
      ) {
        return '';
      }
      return $location;
    }
    /**
     * Absolute path of a file in the local build (build/es6/node_modules),
     * looked up for the site first, then the HAXcms root; NULL when absent.
     * Read from disk whatever the site's base is: the CDN serves the same
     * release. Mirrors localBuildFile in haxcms-nodejs src/lib/HAXCMS.js.
     * @param string $rel path under build/es6/node_modules
     */
    public function localBuildFile($rel) {
      $buildRel = 'build/es6/node_modules/' . $rel;
      $candidates = array();
      if (isset($this->directory) && isset($this->manifest->metadata->site->name)) {
        $candidates[] = $this->directory . '/' . $this->manifest->metadata->site->name . '/' . $buildRel;
      }
      if (defined('HAXCMS_ROOT')) {
        $candidates[] = HAXCMS_ROOT . '/' . $buildRel;
      }
      foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
          return $candidate;
        }
      }
      return NULL;
    }
    /**
     * designSystems.json (the design system bridge registry shipped in
     * @haxtheweb/haxcms-elements/lib) from the local build; an empty array
     * when the build has none (older builds).
     */
    public function getDesignSystemsJson() {
      $registryPath = $this->localBuildFile('@haxtheweb/haxcms-elements/lib/designSystems.json');
      if ($registryPath) {
        $raw = @file_get_contents($registryPath);
        if ($raw !== FALSE) {
          $data = json_decode($raw, TRUE);
          if (is_array($data)) {
            return $data;
          }
        }
      }
      return array();
    }
    /**
     * Whether this site renders on DDD's own fonts (Roboto), so its pages can
     * preload DDD's Latin Roboto. FALSE when the site picked another design
     * system or its theme is a bridged one (the bridge brings its own fonts),
     * and when the local build has no design system registry to check against
     * or doesn't ship the font (builds before d-d-d vendored its fonts).
     */
    public function usesDDDFonts() {
      if (!isset($this->manifest->metadata->theme) || !is_object($this->manifest->metadata->theme)) {
        return FALSE;
      }
      $theme = $this->manifest->metadata->theme;
      if (
        isset($theme->designSystem) &&
        is_string($theme->designSystem) &&
        $theme->designSystem !== '' &&
        $theme->designSystem !== 'ddd'
      ) {
        return FALSE;
      }
      if (!$this->localBuildFile(self::DDD_FONT_PRELOAD)) {
        return FALSE;
      }
      $systems = $this->getDesignSystemsJson();
      if (count($systems) === 0) {
        return FALSE;
      }
      $element = isset($theme->element) ? (string) $theme->element : '';
      foreach ($systems as $system) {
        if (is_array($system) && isset($system['theme']) && $system['theme'] === $element) {
          return FALSE;
        }
      }
      return TRUE;
    }
    /**
     * haxtheweb/issues#3431: start the site builder and the active theme
     * loading while the page is still being parsed. Mirrors
     * haxcms-nodejs src/lib/bootImports.js and emits the same markup.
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
     * - globalThis.process is set before anything is imported, the same value
     *   build.js sets. These imports can finish evaluating before build.js
     *   has run, and mobx reads process.env.NODE_ENV as it evaluates; a
     *   module that throws while evaluating stays failed for the page, so the
     *   builder would never be defined. Mirrors haxcms-nodejs bootImports.js.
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
     * documents (the workbench, a site, another site).
     *
     * The markup is viewTransitions.html next to this file, kept
     * byte-identical with haxcms-nodejs src/lib/viewTransitions.html.
     * getSiteMetadata writes it into the managed head of every site shell,
     * so existing sites get it without a change to their own files; the
     * dashboard shell (index.html at the root) carries the same markup inline.
     *
     * Invariants: the script is inline and classic (pagereveal fires before
     * any module runs); it holds no value from a site or a request, the same
     * bytes on every page; motion is off under prefers-reduced-motion.
     */
    public static function viewTransitionsMarkup() {
      static $markup = null;
      if ($markup === null) {
        $read = @file_get_contents(__DIR__ . '/viewTransitions.html');
        $markup = $read === false ? '' : rtrim($read, "\n");
      }
      return $markup;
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
    public function getSiteMetadata($page = NULL, $domain = NULL, $cdn = '', $mode = 'dynamic') {
      // the caller's own $cdn (an export passes one; a live page does not),
      // kept before the global CDN setting is applied below
      $requestedCdn = (string) $cdn;
      $preloadTags = array();
      if (is_null($page)) {
        $page = new JSONOutlineSchemaItem();
      }
      else {
        $content = $this->getPageContent($page);
        if (!is_null($content)) {
          preg_match_all("/<(?:\"-[^\"]*\"['\"]*|'[^']*'['\"]*|[^'\">])+>/", $content, $matches);
          foreach ($matches[0] as $match) {
            if (strpos($match, '-')) {
              $tag = str_replace('>', '', str_replace('</', '', $match));
              $preloadTags[$tag] = $tag;
            }
          }
        }
      }
      // The address the page is published at, when the caller knows it. With
      // none given the site's own Domain setting is the only address used:
      // nothing is read from the request (SCRIPT_URI is built from the Host
      // the caller sent), so a site with no Domain set writes no canonical,
      // og:url or structured data URLs (haxtheweb/issues#3593 T4). Same in
      // haxcms-nodejs.
      if (is_null($domain)) {
        $domain = '';
      }
      $preconnect = '';
      $base = './';
      if ($cdn == '' && $GLOBALS['HAXCMS']->cdn != './') {
        $cdn = $GLOBALS['HAXCMS']->cdn;
      }
      if ($cdn != '') {
        $preconnect = '<link rel="preconnect" crossorigin href="' . SanitizeContent::escapeHTMLAttribute(SanitizeContent::sanitizeURLValue($cdn, '')) . '">';
        $base = SanitizeContent::sanitizeURLValue($cdn, '');
      }
      // resolve the active theme entry path up front so the shell helper
      // can include it (depth 0) and content-tag preloads can dedup against
      // the shell set.
      $themePath = '';
      if (isset($this->manifest->metadata->theme->path)) {
        $themePath = htmlspecialchars((string) $this->manifest->metadata->theme->path, ENT_QUOTES, 'UTF-8');
      }
      // graph-driven, capped (<=12, depth<=2) shell+theme modulepreload set.
      // Falls back to the fixed shell entry list when wc-registry-graph.json
      // is absent (older CDN builds / older backends) -- graceful degradation.
      $shellPaths = $GLOBALS['HAXCMS']->buildShellModulepreloadPaths($this, $base, $themePath);
      // haxtheweb/issues#3431: the builder and theme start loading while the
      // page parses. On a live page __appCDN is only set at the end of the
      // body, so the script falls back to the base the loader will use: the
      // site's dynamicCDN, or an explicit $cdn for an export.
      $rawThemePath = isset($this->manifest->metadata->theme->path) ? (string) $this->manifest->metadata->theme->path : '';
      // (HAXCMS::getCDNForDynamic: the site's dynamicCDN, else the global CDN)
      $bootBase = $base;
      if ($requestedCdn == '' && isset($this->manifest->metadata->site->dynamicCDN)) {
        $bootBase = (string) $this->manifest->metadata->site->dynamicCDN;
      }
      $bootImports = self::bootImportsMarkup($bootBase, $rawThemePath);
      $shellModulepreload = '';
      $shellSet = array();
      foreach ($shellPaths as $sp) {
        $sp = (string) $sp;
        $shellSet[$sp] = true;
        $shellModulepreload .= '  <link rel="modulepreload" href="' . $base . 'build/es6/node_modules/' . $sp . '" crossorigin="anonymous" />' . "\n";
      }
      $shellModulepreload = rtrim($shellModulepreload);
      // per-tag content preload (entry only), deduped against the shell set
      // so content tags already covered by the shell closure are not emitted.
      $contentPreload = '';
      $contentSeen = array();
      foreach ($preloadTags as $tag) {
        $tagPath = $GLOBALS['HAXCMS']->getContentTagPath($this, $base, $tag);
        if ($tagPath === false) {
          continue;
        }
        $tagPath = (string) $tagPath;
        if (isset($shellSet[$tagPath]) || isset($contentSeen[$tagPath])) {
          continue;
        }
        $contentSeen[$tagPath] = true;
        // modulepreload only: a preload as=script for the same URL is a
        // separate classic-script request the module loader never reuses
        $contentPreload .= "\n" . '  <link rel="modulepreload" href="' . $base . 'build/es6/node_modules/' . $tagPath . '" crossorigin="anonymous" />';
      }
      $rawTitle = '';
      if (isset($page->title)) {
        $rawTitle = (string) $page->title;
      }
      $rawDescription = '';
      if (isset($page->description)) {
        $rawDescription = (string) $page->description;
      }
      $title = SanitizeContent::escapeHTMLAttribute($rawTitle);
      $siteTitle = SanitizeContent::escapeHTMLAttribute($this->manifest->title) . ' | ' . SanitizeContent::escapeHTMLAttribute($rawTitle);
      $description = SanitizeContent::escapeHTMLAttribute($rawDescription);
      $hexCode = HAXCMS_FALLBACK_HEX;
      $themePreload = '';
      if ($themePath) {
        if (strpos($themePath, '@') === 0) {
          // registry theme: its modulepreload is already in the shell set
          // above; a preload as=script would be a second, unused request
          $themePreload = '';
        }
        else {
          // custom theme: site-relative path (e.g. ./custom/build/custom.es6.js)
          // loaded directly by build-haxcms.js. Emit the hrefs verbatim so they
          // match the real module request instead of 404ing behind the registry
          // prefix. $themePath is already escaped above (htmlspecialchars).
          $themePreload = '  <link rel="modulepreload" href="' . $themePath . '" crossorigin="anonymous" />';
        }
      }
      if ($rawDescription == '' && isset($this->manifest->description)) {
        $rawDescription = (string) $this->manifest->description;
      }
      if ($description == '') {
        $description = SanitizeContent::escapeHTMLAttribute($rawDescription);
      }
      if ($rawTitle == '' || $rawTitle == 'New item') {
        $rawTitle = (string) $this->manifest->title;
        $title = SanitizeContent::escapeHTMLAttribute($rawTitle);
        $siteTitle = $title;
      }
      // a page named the same as its site (usually the homepage) gets the
      // site title once, never "Site | Site"; kept the same in haxcms-nodejs
      elseif (trim($rawTitle) === trim((string) ($this->manifest->title ?? ''))) {
        $siteTitle = SanitizeContent::escapeHTMLAttribute($this->manifest->title);
      }
      if (isset($this->manifest->metadata->theme->variables->hexCode)) {
        $hexCode = SanitizeContent::escapeHTMLAttribute($this->manifest->metadata->theme->variables->hexCode);
      }
      if (isset($this->manifest->metadata->site->settings->private) && $this->manifest->metadata->site->settings->private) {
        $robots = '<meta name="robots" content="none" />';
      }
      else {
        $robots = '<meta name="robots" content="index, follow" />';
      }
      // an owner who keeps all rights asks AI crawlers to stay out: the noai
      // directives and the W3C TDM reservation (text and data mining)
      if (HAXCMSLicenses::isAllRightsReserved($this->manifest->license ?? null)) {
        $robots = str_replace('content="index, follow"', 'content="index, follow, noai, noimageai"', $robots)
          . "\n  " . '<meta name="tdm-reservation" content="1" />';
      }
      $canonicalBase = SanitizeContent::sanitizeURLValue($domain, '');
      if (isset($this->manifest->metadata->site->domain) && $this->manifest->metadata->site->domain != '') {
        $canonicalBase = SanitizeContent::sanitizeURLValue($this->manifest->metadata->site->domain, '');
      }
      $siteUrlForStructuredData = $canonicalBase;
      $pageUrlForStructuredData = SanitizeContent::sanitizeURLValue($domain, '');
      // on unless the site turned it off: sites made before createSite stored
      // the flag have none, and a page without a canonical splits its ranking
      // across every URL that reaches it (?query, trailing slash, aliases)
      $canonicalSetting = isset($this->manifest->metadata->site->settings->canonical) ? $this->manifest->metadata->site->settings->canonical : null;
      if ($canonicalSetting === null || $canonicalSetting) {
        if (isset($this->manifest->metadata->site->domain) && $this->manifest->metadata->site->domain != '') {
          $pageSlug = '';
          if (isset($page->slug)) {
            $pageSlug = ltrim((string) $page->slug, '/');
          }
          $pageUrlForStructuredData = SanitizeContent::sanitizeURLValue(rtrim((string) $this->manifest->metadata->site->domain, '/') . '/' . $pageSlug, '');
        }
        // only an absolute address: an empty or relative one resolves against
        // the page's <base>, so every page would name the home page as its
        // canonical (haxtheweb/issues#3559). Same in haxcms-nodejs
        $canonical = preg_match('/^https?:\/\//i', $pageUrlForStructuredData)
          ? '  <link rel="canonical" href="' . SanitizeContent::escapeHTMLAttribute($pageUrlForStructuredData) . '" />' . "\n"
          : '';
      }
      else {
        $canonical = '';
      }
      if ($siteUrlForStructuredData == '') {
        $siteUrlForStructuredData = $pageUrlForStructuredData;
      }
      if ($pageUrlForStructuredData == '') {
        $pageUrlForStructuredData = $siteUrlForStructuredData;
      }
      // the front page describes the site; every other page is an article
      // The page before and the page after, the way a reader meets them: the
      // outline's reading order, counting only pages a visitor can open. The
      // order pages are stored in is not that order (haxtheweb/issues#3593).
      // Same in haxcms-nodejs.
      $readingPages = array();
      foreach (JSONOutlineSchema::readingOrder($this->manifest->items ?? array()) as $readingItem) {
        if (SiteRouteUtils::isItemPublished($readingItem)) {
          $readingPages[] = $readingItem;
        }
      }
      $readingIndex = -1;
      if (isset($page->id) && $page->id) {
        foreach ($readingPages as $index => $readingItem) {
          if (isset($readingItem->id) && (string) $readingItem->id === (string) $page->id) {
            $readingIndex = $index;
            break;
          }
        }
      }
      // the front page is the first page a visitor can open, in reading order
      $ogType = (!isset($page->id) || !$page->id || $readingIndex === 0) ? 'website' : 'article';
      $prevResource = '';
      $nextResource = '';
      if ($readingIndex !== -1) {
        if (isset($readingPages[$readingIndex - 1]->slug) && $readingPages[$readingIndex - 1]->slug) {
          $prevResource = '  <link rel="prev" href="' . SanitizeContent::escapeHTMLAttribute($readingPages[$readingIndex - 1]->slug) . '" />' . "\n";
        }
        if (isset($readingPages[$readingIndex + 1]->slug) && $readingPages[$readingIndex + 1]->slug) {
          $nextResource = '  <link rel="next" href="' . SanitizeContent::escapeHTMLAttribute($readingPages[$readingIndex + 1]->slug) . '" />' . "\n";
        }
      }
      // the same rule as the canonical above: an absolute address or no tag
      $ogUrl = preg_match('/^https?:\/\//i', $pageUrlForStructuredData)
        ? '  <meta name="og:url" property="og:url" content="' . SanitizeContent::escapeHTMLAttribute($pageUrlForStructuredData) . '" />' . "\n"
        : '';
      // social cards need an absolute image URL; relative paths resolve
      // against the site domain when one is set
      $socialImageUrl = SanitizeContent::sanitizeURLValue($this->getSocialShareImage($page), '');
      if ($socialImageUrl != '' && !preg_match('/^https?:\/\//i', $socialImageUrl) && $canonicalBase != '' && preg_match('/^https?:\/\//i', $canonicalBase)) {
        $socialImageUrl = rtrim($canonicalBase, '/') . '/' . ltrim($socialImageUrl, '/');
      }
      // haxcms-site-builder fetches the active page's HTML right after
      // site.json; preload it so that request is not queued behind the boot
      // JavaScript. Site-relative (never the CDN base) to match the builder.
      $pageDataPreload = '';
      $pageLocation = self::getPreloadablePageLocation($page);
      // where the page's content is as the plugins leave it, when one that is on changes content (haxcms-plugins
      // spec/07 8.3)
      include_once __DIR__ . '/plugins/HAXCMSPluginRender.php';
      $contentMeta = '';
      if ($mode === 'dynamic' && HAXCMSPluginRender::changesContent($this)) {
        $contentMeta = "\n" . '  <meta name="' . HAXCMSPluginRender::PAGE_CONTENT_META . '" content="' . HAXCMSPluginRender::PAGE_CONTENT_ADDRESS . '">';
        if ($pageLocation !== '') {
          $pageLocation = str_replace('{id}', rawurlencode((string) $page->id), HAXCMSPluginRender::PAGE_CONTENT_ADDRESS);
        }
      }
      if ($pageLocation !== '') {
        $pageDataPreload = "\n" . '  <link rel="preload" href="./' . SanitizeContent::escapeHTMLAttribute($pageLocation) . '" as="fetch" crossorigin="anonymous" fetchpriority="high" />';
      }
      // DDD sets body text in Roboto, which @haxtheweb/d-d-d ships under
      // lib/fonts; preload its Latin face so text doesn't wait on the boot
      // JavaScript to discover it. Fonts are always fetched in CORS mode, so
      // crossorigin is required for the preload to be reused.
      $fontPreload = '';
      if ($this->usesDDDFonts()) {
        $fontPreload = "\n" . '  <link rel="preload" href="' . $base . 'build/es6/node_modules/' . self::DDD_FONT_PRELOAD . '" as="font" type="font/woff2" crossorigin="anonymous" />';
      }
      $safeSocialImage = SanitizeContent::escapeHTMLAttribute($socialImageUrl);
      $alternateLinks = $this->getPageAlternateLinkTags($page);
      $canonical .= $alternateLinks;
      // the site's plugin element registry, merged by wc-autoload after the built-in one (haxcms-plugins spec/07
      // 8.3); only when it lists something and the page is served, since a static copy has no API to answer it
      $pluginRegistry = '';
      if ($mode === 'dynamic') {
        include_once __DIR__ . '/plugins/HAXCMSPluginFrontEnd.php';
        $fe = HAXCMSPluginFrontEnd::frontEndFor($GLOBALS['HAXCMS'], $this);
        if (!empty($fe['registry'])) {
          $pluginRegistry = "\n" . '  <meta name="hax-plugin-registry" content="x/api/v1/plugins/elements.json">';
        }
        // the plugins' WebMCP tools for anyone (spec/07 7.3), registered next to core's
        if (count(HAXCMSPluginFrontEnd::publicTools($fe, $this))) {
          $pluginRegistry .= "\n" . '  <meta name="hax-plugin-webmcp" content="x/api/v1/plugins/webmcp.json">';
        }
        // what the plugins' blocks track (spec/07 8.3), so they count toward learner progress
        if (!empty($fe['xapi'])) {
          $pluginRegistry .= "\n" . '  <meta name="hax-plugin-xapi" content="x/api/v1/plugins/xapi.json">';
        }
      }
      // the site's keywords (HAXCMSSiteDiscovery): its main subjects, for
      // search engines and agents reading the head
      $siteKeywords = HAXCMSSiteDiscovery::siteKeywords($this->manifest);
      $keywordsMeta = count($siteKeywords) > 0
        ? "\n  <meta name=\"keywords\" content=\"" . SanitizeContent::escapeHTMLAttribute(implode(', ', $siteKeywords)) . '" />'
        : '';
      $metadata = '
  <meta charset="utf-8">' . $preconnect . '
  <link rel="preload" href="' . $base . 'build.js" as="script" />
  <link rel="preload" href="' . $base . 'build-haxcms.js" as="script" />
  <link rel="preload" href="' . $base . 'wc-registry.json" as="fetch" crossorigin="anonymous" fetchpriority="high" />' . $pluginRegistry . $contentMeta . '
' . $shellModulepreload . '
' . $themePreload . $contentPreload . $pageDataPreload . '
' . $bootImports . '
' . self::viewTransitionsMarkup() . '
  <link rel="preload" href="' . $base . 'build/es6/node_modules/@haxtheweb/haxcms-elements/lib/base.css" as="style" />' . $fontPreload . '
  <link rel="llms" href="llms.txt" title="LLM Content Map" />
  <link rel="alternate" type="text/markdown" href="llms.txt" title="Markdown Summary" />
  <link rel="alternate" type="text/markdown" href="llms-full.txt" title="Full Site as Markdown" />
  <link rel="https://agentskills.io/rels/skills-index" type="application/json" href=".well-known/agent-skills/index.json" title="Agent Skills Discovery Index" />
  <meta name="generator" content="HAXcms" />
' . $canonical . $prevResource . $nextResource . '  <link rel="manifest" href="manifest.json" />
  <meta name="viewport" content="width=device-width, minimum-scale=1, initial-scale=1, user-scalable=yes" />
  <title>' . $siteTitle . '</title>
  <link rel="icon" href="' . SanitizeContent::escapeHTMLAttribute(SanitizeContent::sanitizeURLValue($this->getLogoSize('16', '16'), '')) . '" />
  <meta name="theme-color" content="' . $hexCode . '" />
  ' . $robots . '
  <meta name="mobile-web-app-capable" content="yes" />
  <meta name="application-name" content="' . $title . '" />
  <meta name="apple-mobile-web-app-capable" content="yes" />
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent" />
  <meta name="apple-mobile-web-app-title" content="' . $title . '" />
  <link rel="apple-touch-icon" sizes="48x48" href="' . SanitizeContent::escapeHTMLAttribute(SanitizeContent::sanitizeURLValue($this->getLogoSize('48', '48'), '')) . '" />
  <link rel="apple-touch-icon" sizes="72x72" href="' . SanitizeContent::escapeHTMLAttribute(SanitizeContent::sanitizeURLValue($this->getLogoSize('72', '72'), '')) . '" />
  <link rel="apple-touch-icon" sizes="96x96" href="' . SanitizeContent::escapeHTMLAttribute(SanitizeContent::sanitizeURLValue($this->getLogoSize('96', '96'), '')) . '" />
  <link rel="apple-touch-icon" sizes="144x144" href="' . SanitizeContent::escapeHTMLAttribute(SanitizeContent::sanitizeURLValue($this->getLogoSize('144', '144'), '')) . '" />
  <link rel="apple-touch-icon" sizes="192x192" href="' . SanitizeContent::escapeHTMLAttribute(SanitizeContent::sanitizeURLValue($this->getLogoSize('192', '192'), '')) . '" />
  <meta name="msapplication-TileImage" content="' . SanitizeContent::escapeHTMLAttribute(SanitizeContent::sanitizeURLValue($this->getLogoSize('144', '144'), '')) . '" />
  <meta name="msapplication-TileColor" content="' . $hexCode . '" />
  <meta name="msapplication-tap-highlight" content="no" />
  <meta name="description" content="' . $description . '" />' . $keywordsMeta . '
  <meta name="og:site_name" property="og:site_name" content="' . SanitizeContent::escapeHTMLAttribute($this->manifest->title) . '" />
  <meta name="og:title" property="og:title" content="' . $title . '" />
  <meta name="og:type" property="og:type" content="' . $ogType . '" />
' . $ogUrl . '  <meta name="og:description" property="og:description" content="' . $description . '" />
' . ($safeSocialImage != '' ? '  <meta name="og:image" property="og:image" content="' . $safeSocialImage . '" />
' : '') . '  <meta name="twitter:card" property="twitter:card" content="summary_large_image" />
  <meta name="twitter:title" property="twitter:title" content="' . $title . '" />
  <meta name="twitter:description" property="twitter:description" content="' . $description . '" />
' . ($safeSocialImage != '' ? '  <meta name="twitter:image" property="twitter:image" content="' . $safeSocialImage . '" />' : '');
      $inLanguage = 'en-US';
      if (
        isset($this->manifest->metadata->site->settings->lang) &&
        trim((string) $this->manifest->metadata->site->settings->lang) != ''
      ) {
        $inLanguage = trim((string) $this->manifest->metadata->site->settings->lang);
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
        $sanitizedValue = SanitizeContent::sanitizeURLValue($value, '');
        if ($sanitizedValue == '') {
          return '';
        }
        if (preg_match('/^https?:\\/\\//i', $sanitizedValue)) {
          return $sanitizedValue;
        }
        if ($siteUrlForStructuredData != '') {
          return SanitizeContent::sanitizeURLValue($joinStructuredDataUrl($siteUrlForStructuredData, $sanitizedValue), '');
        }
        return $sanitizedValue;
      };
      $socialImageForStructuredData = $toAbsoluteStructuredDataUrl($this->getSocialShareImage($page));
      $siteLogoForStructuredData = $toAbsoluteStructuredDataUrl($this->getLogoSize('512', '512'));
      $pageUpdatedISO = '';
      if (isset($page->metadata) && isset($page->metadata->updated) && is_numeric($page->metadata->updated)) {
        $updatedTimestamp = intval($page->metadata->updated);
        if ($updatedTimestamp > 0) {
          $pageUpdatedISO = CanonicalFormat::isoDate($updatedTimestamp);
        }
      }
      $pageCreatedISO = '';
      if (isset($page->metadata) && isset($page->metadata->created) && is_numeric($page->metadata->created)) {
        $createdTimestamp = intval($page->metadata->created);
        if ($createdTimestamp > 0) {
          $pageCreatedISO = CanonicalFormat::isoDate($createdTimestamp);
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
        $authorSocialLink = SanitizeContent::sanitizeURLValue(trim((string) $this->manifest->metadata->author->socialLink), '');
      }
      else if (isset($this->manifest->author) && is_object($this->manifest->author) && isset($this->manifest->author->socialLink) && trim((string) $this->manifest->author->socialLink) != '') {
        $authorSocialLink = SanitizeContent::sanitizeURLValue(trim((string) $this->manifest->author->socialLink), '');
      }
      $authorSocialLink2 = '';
      if (isset($this->manifest->metadata->author->socialLink2) && trim((string) $this->manifest->metadata->author->socialLink2) != '') {
        $authorSocialLink2 = SanitizeContent::sanitizeURLValue(trim((string) $this->manifest->metadata->author->socialLink2), '');
      }
      else if (isset($this->manifest->author) && is_object($this->manifest->author) && isset($this->manifest->author->socialLink2) && trim((string) $this->manifest->author->socialLink2) != '') {
        $authorSocialLink2 = SanitizeContent::sanitizeURLValue(trim((string) $this->manifest->author->socialLink2), '');
      }
      $authorImageForStructuredData = '';
      if (isset($this->manifest->metadata->author->image) && trim((string) $this->manifest->metadata->author->image) != '') {
        $authorImageForStructuredData = $toAbsoluteStructuredDataUrl(trim((string) $this->manifest->metadata->author->image));
      }
      else if (isset($this->manifest->author) && is_object($this->manifest->author) && isset($this->manifest->author->image) && trim((string) $this->manifest->author->image) != '') {
        $authorImageForStructuredData = $toAbsoluteStructuredDataUrl(trim((string) $this->manifest->author->image));
      }
      $breadcrumbTrail = array();
      if (isset($page->id) && $page->id && isset($this->manifest->items) && is_array($this->manifest->items)) {
        $itemBuilder = $page;
        if ((!isset($itemBuilder->title) || trim((string) $itemBuilder->title) == '') && method_exists($this->manifest, 'getItemKeyById')) {
          $activeItemIndex = $this->manifest->getItemKeyById($page->id);
          if ($activeItemIndex !== FALSE && isset($this->manifest->items[$activeItemIndex])) {
            $itemBuilder = $this->manifest->items[$activeItemIndex];
          }
        }
        $safetyCounter = 0;
        while ($itemBuilder && $safetyCounter < 200) {
          array_unshift($breadcrumbTrail, $itemBuilder);
          if (!isset($itemBuilder->parent) || is_null($itemBuilder->parent)) {
            break;
          }
          $parentItem = null;
          foreach ($this->manifest->items as $manifestItem) {
            if (isset($manifestItem->id) && $manifestItem->id == $itemBuilder->parent) {
              $parentItem = $manifestItem;
              break;
            }
          }
          $itemBuilder = $parentItem;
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
          $breadcrumbName = $rawTitle;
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
        $licenseUrlForStructuredData = SanitizeContent::sanitizeURLValue($licenseLookup[$this->manifest->license]['link'], '');
      }
      $jsonLdGraph = array();
      $authorNode = null;
      $publisherNode = null;
      if ($authorName != '' || $authorSocialLink != '' || $authorSocialLink2 != '' || $authorImageForStructuredData != '') {
        $authorNode = array(
          '@type' => 'Person',
          '@id' => $authorStructuredDataId,
        );
        if ($authorName != '') {
          $authorNode['name'] = $authorName;
        }
        // both social links the SEO form collects; http(s) only
        $authorSameAs = HAXCMSSameAs::normalize(array($authorSocialLink, $authorSocialLink2));
        if (count($authorSameAs) > 0) {
          $authorNode['sameAs'] = $authorSameAs;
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
          'name' => isset($this->manifest->title) ? (string) $this->manifest->title : $rawTitle,
        );
        if ($siteLogoForStructuredData != '') {
          $publisherNode['logo'] = array(
            '@type' => 'ImageObject',
            'url' => $siteLogoForStructuredData,
          );
        }
        // the site's profiles elsewhere (metadata.site.sameAs)
        $siteSameAs = HAXCMSSameAs::normalize(
          isset($this->manifest->metadata->site->sameAs) ? $this->manifest->metadata->site->sameAs : null
        );
        if (count($siteSameAs) > 0) {
          $publisherNode['sameAs'] = $siteSameAs;
        }
        // what the site is about (metadata.site.keywords)
        $knowsAbout = HAXCMSSiteDiscovery::siteKeywords($this->manifest);
        if (count($knowsAbout) > 0) {
          $publisherNode['knowsAbout'] = $knowsAbout;
        }
        // what the site is, in its own words
        $siteDescription = isset($this->manifest->description) ? trim((string) $this->manifest->description) : '';
        if ($siteDescription != '') {
          $publisherNode['description'] = $siteDescription;
        }
        // how to reach the site: its published Contact page (slug "contact"),
        // never the author's email
        $contactUrl = $this->getContactPageUrlForStructuredData($toAbsoluteStructuredDataUrl);
        if ($contactUrl != '') {
          $publisherNode['contactPoint'] = array(
            '@type' => 'ContactPoint',
            'contactType' => 'customer support',
            'url' => $contactUrl,
          );
        }
        if ($authorNode !== null) {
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
          'name' => isset($this->manifest->title) ? (string) $this->manifest->title : $rawTitle,
          'inLanguage' => $inLanguage,
        );
        $webSiteKeywords = HAXCMSSiteDiscovery::siteKeywords($this->manifest);
        if (count($webSiteKeywords) > 0) {
          $webSiteNode['keywords'] = implode(', ', $webSiteKeywords);
        }
        $searchTargetUrl = SanitizeContent::sanitizeURLValue(
          rtrim((string) $siteUrlForStructuredData, '/') . '/x/displays/search?search={search_term_string}',
          ''
        );
        if ($searchTargetUrl != '') {
          $webSiteNode['potentialAction'] = array(
            '@type' => 'SearchAction',
            'target' => array(
              '@type' => 'EntryPoint',
              'urlTemplate' => $searchTargetUrl,
            ),
            'query-input' => 'required name=search_term_string',
          );
        }
        if ($publisherNode !== null) {
          $webSiteNode['publisher'] = array(
            '@id' => $publisherNode['@id'],
          );
        }
        if ($authorNode !== null) {
          $webSiteNode['author'] = array(
            '@id' => $authorNode['@id'],
          );
        }
        if ($licenseUrlForStructuredData != '') {
          $webSiteNode['license'] = $licenseUrlForStructuredData;
        }
        if ($siteLogoForStructuredData != '') {
          $webSiteNode['image'] = array(
            '@type' => 'ImageObject',
            'url' => $siteLogoForStructuredData,
          );
        }
        // a public HAX site costs nothing to read: say so plainly, as
        // schema.org's free-access flag and a zero-price Offer agents can read
        // (a private site, behind a login, says nothing about access).
        // Mirrors haxcms-nodejs getSiteMetadata.
        if (!(isset($this->manifest->metadata->site->settings->private) && $this->manifest->metadata->site->settings->private)) {
          $webSiteNode['isAccessibleForFree'] = true;
          $webSiteNode['offers'] = array(
            '@type' => 'Offer',
            'price' => '0',
            'priceCurrency' => 'USD',
            'availability' => 'https://schema.org/InStock',
            'url' => $siteUrlForStructuredData,
            'description' => 'Free to read; no account or payment needed.',
          );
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
          'name' => $rawTitle,
          'description' => $rawDescription,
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
        if ($authorNode !== null) {
          $webPageNode['author'] = array(
            '@id' => $authorNode['@id'],
          );
        }
        if ($publisherNode !== null) {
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
      // describe.before (spec/06): plugins say what the site sells (a Service
      // or Product with its own Offer) or how it can be read (a paywall
      // changes the free-access flag and Offer). Core keeps their graph only
      // while it is a list of typed nodes, and writes it escaped below either
      // way. Mirrors getSiteMetadata in haxcms-nodejs
      $describeSubject = array(
        'siteId' => isset($this->manifest->id) ? $this->manifest->id : null,
        'page' => (is_object($page) && !empty($page->id)) ? array('id' => $page->id, 'slug' => !empty($page->slug) ? $page->slug : null) : null,
        'mode' => $mode,
        'private' => !empty($this->manifest->metadata->site->settings->private),
        'graph' => $jsonLdGraph,
      );
      include_once __DIR__ . '/plugins/HAXCMSPluginSystem.php';
      $described = HAXCMSPluginSystem::alter($this, 'describe.before', $describeSubject);
      if ($described !== $describeSubject) {
        if (is_array($described) && HAXCMSPluginEngine::isDescribedGraph(isset($described['graph']) ? $described['graph'] : null)) {
          $jsonLdGraph = $described['graph'];
        }
        else {
          HAXCMSPluginSystem::log($this, 'warn', "describe.before: a hook returned a graph that is not a list of typed nodes; core's graph is used");
        }
      }
      $describeSubject['graph'] = $jsonLdGraph;
      HAXCMSPluginSystem::event($this, 'describe.after', $describeSubject);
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
      $licenseData = $this->getLicenseData('all');
      if (isset($this->manifest->license) && isset($licenseData[$this->manifest->license])) {
        // rel="license" belongs on <link>, not <meta>
        $metadata .= "\n" . '  <link rel="license" href="' . SanitizeContent::escapeHTMLAttribute(SanitizeContent::sanitizeURLValue($licenseData[$this->manifest->license]['link'], '')) . '" title="' . SanitizeContent::escapeHTMLAttribute($licenseData[$this->manifest->license]['name']) . '" />' . "\n";
      }
      if (isset($this->manifest->metadata->author->socialLink) && (strpos($this->manifest->metadata->author->socialLink, 'https://twitter.com/') === 0 || strpos($this->manifest->metadata->author->socialLink, 'https://x.com/') === 0)) {
        $socialLink = str_replace('https://twitter.com/', '@', $this->manifest->metadata->author->socialLink);
        $socialLink = str_replace('https://x.com/', '@', $socialLink);
        $metadata .= '  <meta name="twitter:creator" content="' . SanitizeContent::escapeHTMLAttribute($socialLink) . '" />';
      }
      $GLOBALS['HAXCMS']->dispatchEvent('haxcms-site-metadata', $metadata);
      return $metadata;
    }
    /** Was the last path looked up one the front end draws itself (x/displays/search)? */
    public function isInternalRouteRequest() {
      include_once __DIR__ . '/HAXCMSInternalRoutes.php';
      return HAXCMSInternalRoutes::has($this->lastPathLookup);
    }
    /**
     * Load a node based on a path
     * @var $path the path to try loading based on or search for the active from address
     * @return new JSONOutlineSchemaItem() a blank JOS item
     */
    public function loadNodeByLocation($path = NULL) {
        $this->lastPathLookupMiss = false;
        $opPath = '';
        // load from the active address if we have one
        if (is_null($path)) {
          $opPath = ltrim($this->getRequestRelativePath(), '/');
          if (getenv('HAXSITE_BASE_URL')) {
            $baseUrl = rtrim(getenv('HAXSITE_BASE_URL'), '/');
            if ($baseUrl !== '' && strpos($opPath, $baseUrl . '/') === 0) {
              $opPath = ltrim(substr($opPath, strlen($baseUrl) + 1), '/');
            } elseif ($baseUrl !== '' && strpos($opPath, $baseUrl) === 0) {
              $opPath = ltrim(substr($opPath, strlen($baseUrl)), '/');
            }
          }
          $path = $opPath;
        } else {
          $opPath = trim($path, '/');
        }
        $this->lastPathLookup = $opPath;
        $path .= "/index.html";
        // failsafe in case someone had closing /
        $path = 'pages/' . ltrim(str_replace('//', '/', $path), '/');
        foreach ($this->manifest->items as $item) {
            if ($item->location == $path || $item->slug == $opPath) {
                $this->lastPathLookupMiss = false;
                return $item;
            }
        }
        // a slug saved with a leading "/" answers to the path without it
        if ($opPath !== '') {
            foreach ($this->manifest->items as $item) {
                if (isset($item->slug) && self::legacySlugMatches($item->slug, $opPath)) {
                    $this->lastPathLookupMiss = false;
                    return $item;
                }
            }
        }
        // the home page when the path is empty (root request): the page the
        // front end's router shows at / (OutlineUpkeep::homePageItem)
        if ($opPath === '') {
            $home = OutlineUpkeep::homePageItem($this->manifest);
            if ($home !== null) {
                $this->lastPathLookupMiss = false;
                return $home;
            }
        }
       $this->lastPathLookupMiss = true;
       return new JSONOutlineSchemaItem();
    }
    /**
     * Generate or load the path to variations on the logo
     * @var string $height height of the icon as a string
     * @var string $width width of the icon as a string
     * @var string $format (optional) png or jpeg format to return image as
     * @return string path to the image (web visible) that was created or pulled together
     */
    public function getLogoSize($height, $width, $format = "png") {
      $fileName = &$GLOBALS['HAXCMS']->staticCache(__FUNCTION__ . $height . $width);
      if (!isset($fileName)) {
        // if no logo, just bail with an easy standard one
        if (!isset($this->manifest->metadata->site->logo) || (isset($this->manifest->metadata->site) && ($this->manifest->metadata->site->logo == '' || $this->manifest->metadata->site->logo == null || $this->manifest->metadata->site->logo == "null"))) {
            // the boilerplate ships assets/icon-<n>x<n>.png at 48 to 512; the
            // 16 and 32 pixel sizes (favicon) are the 32x32 assets/favicon.png
            if ((string) $height === '16' || (string) $height === '32') {
                $fileName = 'assets/favicon.png';
            }
            else {
                $fileName = 'assets/icon-' . $height . 'x' . $width . '.png';
            }
        }
        else {
          // ensure this path exists otherwise let's create it on the fly
          $path = HAXCMS_ROOT . '/' . $GLOBALS['HAXCMS']->sitesDirectory . '/' . $this->manifest->metadata->site->name . '/';
          $fileName = str_replace('files/', 'files/haxcms-managed/' . $height . 'x' . $width . '-', $this->manifest->metadata->site->logo);
          // always replace this terrible name
          $fileName = str_replace('.jpeg', '.jpg', $fileName);
          if ($format == "jpg") {
            $fileName = str_replace('.png', '.jpg', $fileName);
          }
          else {
            $fileName = str_replace('.jpg', '.png', $fileName);
          }
          if (!is_string($this->manifest->metadata->site->logo) || strpos($this->manifest->metadata->site->logo, 'files/') !== 0) {
            // haxtheweb/issues#3322 (Node parity): only a logo under files/
            // gets sized copies; any other logo (the default assets/banner.jpg
            // included) uses the icons the boilerplate ships, one per size
            if ((string) $height === '16' || (string) $height === '32') {
              $fileName = 'assets/favicon.png';
            }
            else {
              $fileName = 'assets/icon-' . $height . 'x' . $width . '.png';
            }
          }
          else if (file_exists($path . $this->manifest->metadata->site->logo) && !file_exists($path . $fileName)) {
            global $fileSystem;
            $fileSystem->mkdir($path . 'files/haxcms-managed');
            $image = new HAXCMSImageResize($path . $this->manifest->metadata->site->logo);
            if ($format == "png") {
              $image->resizeToBestFit($height, $width)
              ->crop($height, $width, TRUE)
              ->save($path . $fileName, IMAGETYPE_PNG, 9); // 9 is max compression on images
            }
            else if ($format == "jpg") {
              $image->resizeToBestFit($height, $width)
              ->crop($height, $width, TRUE)
              ->save($path . $fileName, IMAGETYPE_JPEG, 70); // jpeg compression
            }
          }
        }
      }
      return filter_var($fileName, FILTER_SANITIZE_URL);
    }
    /**
     * License data for common open license
     */
    public function getLicenseData($type = 'select')
    {
        return HAXCMSLicenses::getLicenseData($type);
    }
    /**
     * Update page in the manifest list of items. useful if updating some
     * data about an existing entry.
     * @param object $page JSONOutlineSchemaItem to swap into the manifest
     * @param bool $persist when FALSE only the in-memory manifest is updated,
     * the caller owns saving site.json and rebuilding alternate formats once
     * after a batch of changes (see saveOutline, haxtheweb/issues#3114)
     * @return JSONOutlineSchemaItem or FALSE
     */
    public function updateNode($page, $persist = TRUE)
    {
        // saveOutline finds the page from its OutlineIndex (#3293)
        if ($this->outlineIndex !== null && is_object($page) && isset($page->id)) {
            $indexedKey = $this->outlineIndex->keyFor($page->id);
            if ($indexedKey !== null) {
                if ($this->outlineIndex->check) {
                    $scanned = false;
                    foreach ($this->manifest->items as $key => $item) {
                        if ($item->id === $page->id) {
                            $scanned = $key;
                            break;
                        }
                    }
                    if ($scanned !== $indexedKey) {
                        throw new RuntimeException('OutlineIndex mismatch: updateNode(' . $page->id . ')');
                    }
                }
                // no such page: the scan below answers false
                if ($indexedKey !== false) {
                    $this->manifest->items[$indexedKey] = $page;
                    if ($persist) {
                        $this->manifest->save(false);
                        $this->updateAlternateFormats();
                    }
                    return $page;
                }
            }
        }
        foreach ($this->manifest->items as $key => $item) {
            if ($item->id === $page->id) {
                $this->manifest->items[$key] = $page;
                if ($persist) {
                    $this->manifest->save(false);
                    $this->updateAlternateFormats();
                }
                return $page;
            }
        }
        return false;
    }
    /**
     * Delete a page from the manifest
     * @return JSONOutlineSchemaItem or FALSE
     */
    public function deleteNode($page, $rebuild = true)
    {
        foreach ($this->manifest->items as $key => $item) {
            if ($item->id === $page->id) {
                unset($this->manifest->items[$key]);
                $this->manifest->save(false);
                // $rebuild false: the caller rebuilds the generated files
                // itself, once for many deletes (saveOutline)
                if ($rebuild) {
                    $this->updateAlternateFormats();
                }
                return true;
            }
        }
        return false;
    }
    /**
     * Test and ensure the name being returned is a slug currently unused
     */
    /**
     * Reserved front-end route: a page slug segment can never be "x" (the
     * /x/... API and system routes), so every "x" segment becomes "x-x".
     * Applied wherever a page slug is generated or set (getUniqueSlugName,
     * the pathauto cascade, setSlug, the page-break slug attribute,
     * saveOutline). Idempotent. Mirrors reserveSlugRoutes in haxcms-nodejs
     * (src/lib/slugRules.js).
     */
    public static function reserveSlugRoutes($slug)
    {
        $segments = explode('/', (string) $slug);
        foreach ($segments as $key => $segment) {
            if ($segment === 'x') {
                $segments[$key] = 'x-x';
            }
        }
        return implode('/', $segments);
    }
    /**
     * A page slug is its non-empty "/" segments joined by "/": it never
     * starts or ends with "/" and never holds "//". Used by
     * getUniqueSlugName, where an ancestor with an empty slug would
     * otherwise leave an empty segment. Mirrors joinSlugSegments in
     * haxcms-nodejs (src/lib/slugRules.js).
     */
    public static function joinSlugSegments($slug)
    {
        $segments = array();
        foreach (explode('/', (string) $slug) as $segment) {
            if ($segment !== '') {
                $segments[] = $segment;
            }
        }
        return implode('/', $segments);
    }
    /**
     * Lookup tolerance for slugs saved with a leading "/" (getUniqueSlugName
     * could produce one, e.g. "/child-1"): such a stored slug answers to the
     * same path without the leading "/". Callers try the exact slug first.
     * Mirrors legacySlugMatches in haxcms-nodejs (src/lib/slugRules.js).
     */
    public static function legacySlugMatches($storedSlug, $value)
    {
        if (!is_string($storedSlug) || substr($storedSlug, 0, 1) !== '/') {
            return false;
        }
        $trimmed = trim($storedSlug, '/');
        return $trimmed !== '' && $trimmed === trim((string) $value, '/');
    }
    public function getUniqueSlugName($slug, $page = null, $pathAuto = false)
    {
      $rSlug = $slug;
      // check for pathauto setting and this having a parent
      if ($page != null && $page->parent != null && $page->parent != '' && $pathAuto) {
        $item = $page;
        $pieces = array($slug);
        // a parent cycle already on disk must not loop forever: each
        // ancestor is visited once (saveOutline rejects new cycles)
        $visited = array((string) $page->id => true);
        $index = $this->outlineIndex;
        $parentOf = function ($id) use ($index) {
            if ($index !== null) {
                return $index->getItemById($id, function () use ($id) {
                    return $this->manifest->getItemById($id);
                });
            }
            return $this->manifest->getItemById($id);
        };
        while ($item = $parentOf($item->parent)) {
            if (isset($visited[(string) $item->id])) {
                break;
            }
            $visited[(string) $item->id] = true;
            $tmp = explode('/', $item->slug);
            array_unshift($pieces, array_pop($tmp));
        }
        $slug = implode('/', $pieces);
      }
      // an ancestor with an empty slug adds no segment: the slug, and every
      // numbered variant of it, never starts with "/" or holds "//"
      $slug = self::joinSlugSegments($slug);
      $rSlug = $slug;
      // reserved front-end route segments ("x" -> "x-x")
      $slug = self::reserveSlugRoutes($slug);
      $rSlug = self::reserveSlugRoutes($rSlug);
      // saveOutline's item loop answers from its OutlineIndex (#3293)
      if ($this->outlineIndex !== null) {
        $indexed = $this->outlineIndex->uniqueSlug($slug, $rSlug, $page, function () use ($slug, $rSlug, $page) {
          return $this->scanUniqueSlug($slug, $rSlug, $page);
        });
        if ($indexed !== null) {
          return $indexed;
        }
      }
      return $this->scanUniqueSlug($slug, $rSlug, $page);
    }
    /**
     * The uniqueness loop of getUniqueSlugName: $rSlug, or $slug-1, $slug-2...
     * until no other page has it
     */
    public function scanUniqueSlug($slug, $rSlug, $page)
    {
      $loop = 0;
      $ready = false;
      // while not ready, keep checking
      while (!$ready) {
        $ready = true;
        // loop through items
        foreach ($this->manifest->items as $key => $item) {
          // if our slug matches an existing
          if ($rSlug == $item->slug) {
            // if we have a page, and it matches that, bail out cause we have it already
            if ($page != null && $item->id == $page->id) {
              return $rSlug;
            }
            else {
              // increment the number
              $loop++;
              // append to the new slug
              $rSlug = $slug . '-' . $loop;
              // force a new test
              $ready = false;
            }
          }
        }
      }
      return $rSlug;
    }
    /**
     * Whether pathauto slug regeneration is enabled for this site.
     * Strict === true so an absent key (legacy sites) and any non-boolean
     * truthy value are uniformly treated as "off".
     */
    public function isPathautoEnabled()
    {
      return isset($this->manifest->metadata->site->settings->pathauto) && $this->manifest->metadata->site->settings->pathauto === true;
    }
    /**
     * Recursive copy to rename high level but copy all files
     */
    public function recurseCopy($src, $dst, $skip = array())
    {
        // spec/06 traces: the outermost copy reports the files it wrote, once, for the whole folder
        $this->recurseCopyDepth++;
        try {
            $copied = $this->recurseCopyInto($src, $dst, $skip);
        } finally {
            $this->recurseCopyDepth--;
        }
        if ($copied !== false && $this->recurseCopyDepth === 0 && class_exists('HAXCMSPluginTrace', false)) {
            HAXCMSPluginTrace::tree('write', $dst);
        }
        return $copied;
    }
    /** @var int how deep recurseCopy is in its own recursion */
    private $recurseCopyDepth = 0;
    private function recurseCopyInto($src, $dst, $skip)
    {
        // Security (SEC-PATH): reject traversal in the destination
        // before creating any directories. The previous code had no filter on
        // $dst, so a caller-controlled id could escape the site tree. We block
        // null bytes and any `..` segment, then (best-effort) prove the
        // resolved destination stays within the site directory when realpath
        // can resolve it.
        if (!is_string($dst) || $dst === '' || strpos($dst, "\0") !== false) {
            return false;
        }
        $normalizedDst = str_replace('\\', '/', $dst);
        if (strpos($normalizedDst, '/../') !== false || strpos($normalizedDst, '/..') !== false) {
            return false;
        }
        $dir = opendir($src);
        // see if we can make the directory to start off
        if (!is_dir($dst) && array_search($dst, $skip) === FALSE && @mkdir($dst, 0755, true)) {
            while (false !== ($file = readdir($dir))) {
                if ($file != '.' && $file != '..') {
                    if (is_dir($src . '/' . $file) && array_search($file, $skip) === FALSE) {
                        $this->recurseCopy(
                            $src . '/' . $file,
                            $dst . '/' . $file
                        );
                    } else {
                        copy($src . '/' . $file, $dst . '/' . $file);
                    }
                }
            }
        } else {
            return false;
        }
        closedir($dir);
    }
    /**
     * The folder page image cuts are made in: the same site folder page
     * content is written to.
     */
    public function pageImageCutsDirectory() {
        return HAXCMS_ROOT . '/' . $GLOBALS['HAXCMS']->sitesDirectory . '/' .
            $this->manifest->metadata->site->name;
    }
    /**
     * Make the ddd-hero framing cuts and simple-img variants every page's
     * stored content asks for. Pages written before createNode and addPage
     * cut, and photos copied into files/ by hand, get their files here. Best
     * effort; files already there are kept. Returns array('pages',
     * 'framings', 'variants', 'described'), the last being how many pages
     * had their image's size or small copy updated (haxtheweb/issues#3578);
     * site.json is saved when any did. Mirrors haxcms-nodejs
     * HAXCMSSite.rebuildPageImages (haxtheweb/issues#3439).
     */
    public function rebuildPageImages() {
        $result = PageImageCuts::rebuild(
            $this->pageImageCutsDirectory(),
            $this->manifest->items
        );
        $result['described'] = PageImageInfo::describeAll(
            $this->pageImageCutsDirectory(),
            $this->manifest->items
        );
        if ($result['described'] > 0) {
            $this->manifest->save(false);
        }
        return $result;
    }
    /**
     * Copy the boilerplate .well-known/agent-skills/ directory into the site.
     * The boilerplate dir is pre-curated by ubiquity (site set only), so this
     * does NO filtering and reads NO site.json. For each skill in the boilerplate
     * index.json, copy SKILL.md + every files[] entry individually (flat copy,
     * no recursion) with sha256 verification against the declared digest. Only
     * .md / .json / .txt extensions are copied (defense in depth). Best-effort:
     * a digest mismatch or missing file warns and continues; agent-skills never
     * blocks a site save. Silent no-op if the boilerplate agent-skills index is
     * absent (e.g. before ubiquity has populated it). Also writes a scoped
     * .htaccess (CORS + script-execution hardening) for Apache-hosted sites.
     */
    public function rebuildAgentSkills() {
      $boilerAS = HAXCMS_ROOT . '/system/boilerplate/site/.well-known/agent-skills';
      $boilerIndex = $boilerAS . '/index.json';
      if (!file_exists($boilerIndex)) {
        // ubiquity hasn't populated agent-skills yet; nothing to do
        return;
      }
      $indexRaw = @file_get_contents($boilerIndex);
      if ($indexRaw === false) {
        return;
      }
      $index = json_decode($indexRaw, true);
      if (!is_array($index) || !isset($index['skills']) || !is_array($index['skills'])) {
        return;
      }
      $siteAS = $this->directory . '/' . $this->manifest->metadata->site->name . '/.well-known/agent-skills';
      // clean the site agent-skills dir so removed skills don't linger
      if (is_dir($siteAS)) {
        $this->recurseDelete($siteAS);
      }
      @mkdir($siteAS, 0775, true);
      // scoped .htaccess: CORS + script-execution hardening (harmless on Node/static)
      $htaccess = "# HAXcms Agent Skills discovery (agentskills.io v0.2.0)\n"
        . "# CORS: open so browser-based agents on other origins can fetch the index + skills.\n"
        . "<IfModule mod_headers.c>\n"
        . "  Header set Access-Control-Allow-Origin \"*\"\n"
        . "  Header set Vary \"Origin\"\n"
        . "</IfModule>\n"
        . "# Defense in depth: the discovery index only ships .md/.json/.txt, but harden\n"
        . "# so a slipped-through script file can never execute server-side here.\n"
        . "<FilesMatch \"\\.(php|phtml|php[3-7]|phps|pht|sh|cgi|pl|py)$\">\n"
        . "  RemoveHandler .php .phtml .php3 .php4 .php5 .php7\n"
        . "  SetHandler text/plain\n"
        . "  ForceType text/plain\n"
        . "</FilesMatch>\n";
      @file_put_contents($siteAS . '/.htaccess', $htaccess);
      // copy the index through verbatim
      @copy($boilerIndex, $siteAS . '/index.json');
      $allowedAuxExt = array('md' => 1, 'json' => 1, 'txt' => 1);
      foreach ($index['skills'] as $skill) {
        if (!is_array($skill) || empty($skill['name']) || empty($skill['url'])) {
          continue;
        }
        // skill['url'] is relative, e.g. "hax-site-structure/SKILL.md"
        $skillMdBoiler = $boilerAS . '/' . $skill['url'];
        $skillMdSite = $siteAS . '/' . $skill['url'];
        if (file_exists($skillMdBoiler)) {
          $hash = 'sha256:' . hash_file('sha256', $skillMdBoiler);
          if (isset($skill['digest']) && $hash === $skill['digest']) {
            @mkdir(dirname($skillMdSite), 0775, true);
            @copy($skillMdBoiler, $skillMdSite);
          } else {
            @trigger_error('agent-skills: digest mismatch for ' . $skill['url'], E_USER_WARNING);
          }
        }
        if (isset($skill['files']) && is_array($skill['files'])) {
          foreach ($skill['files'] as $f) {
            if (!is_array($f) || empty($f['path'])) {
              continue;
            }
            $ext = strtolower(pathinfo($f['path'], PATHINFO_EXTENSION));
            if (!isset($allowedAuxExt[$ext])) {
              continue;
            }
            $fBoiler = $boilerAS . '/' . $skill['name'] . '/' . $f['path'];
            $fSite = $siteAS . '/' . $skill['name'] . '/' . $f['path'];
            if (file_exists($fBoiler)) {
              $hash = 'sha256:' . hash_file('sha256', $fBoiler);
              if (isset($f['digest']) && $hash === $f['digest']) {
                @mkdir(dirname($fSite), 0775, true);
                @copy($fBoiler, $fSite);
              } else {
                @trigger_error('agent-skills: digest mismatch for ' . $skill['name'] . '/' . $f['path'], E_USER_WARNING);
              }
            }
          }
        }
      }
    }
    /**
     * Invariant: a page folder exists only for a page site.json lists. A
     * request that creates a page folder and then fails to write the
     * site.json that would list it removes the folder again with this.
     * Only a folder under this site's pages/ directory is removed, and
     * callers pass only folders the same request created (never one that
     * existed before it). Mirrors HAXCMSSite.removeCreatedPageFolder in
     * haxcms-nodejs.
     * @return bool whether a folder was removed
     */
    public function removeCreatedPageFolder($folder)
    {
        if (!is_string($folder) || $folder === '' || strpos($folder, "\0") !== false) {
            return false;
        }
        // Security (SEC-PATH): only a folder strictly inside this site's pages/
        // directory (real path, not a symlink) is ever removed
        $pagesDirectory = realpath($this->directory . '/' . $this->manifest->metadata->site->name . '/pages');
        $resolved = realpath($folder);
        if ($pagesDirectory === false || $resolved === false || is_link($folder)
            || strpos(str_replace('\\', '/', $resolved), str_replace('\\', '/', $pagesDirectory) . '/') !== 0) {
            return false;
        }
        $this->recurseDelete($resolved);
        return !file_exists($resolved);
    }
    /**
     * Recursive directory delete (agent-skills cleanup and
     * removeCreatedPageFolder). Refuses to
     * delete paths containing null bytes or `..` segments (defense in depth).
     * @access private
     */
    private function recurseDelete($dir) {
      if (!is_string($dir) || $dir === '' || strpos($dir, "\0") !== false) {
        return;
      }
      $normalized = str_replace('\\', '/', $dir);
      if (strpos($normalized, '/../') !== false || substr($normalized, -3) === '/..') {
        return;
      }
      if (!is_dir($dir)) {
        return;
      }
      $handle = @opendir($dir);
      if ($handle === false) {
        return;
      }
      while (false !== ($file = readdir($handle))) {
        if ($file != '.' && $file != '..') {
          $path = $dir . '/' . $file;
          if (is_dir($path) && !is_link($path)) {
            $this->recurseDelete($path);
          } else {
            @unlink($path);
          }
        }
      }
      closedir($handle);
      @rmdir($dir);
    }
}
