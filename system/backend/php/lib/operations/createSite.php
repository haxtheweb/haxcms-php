<?php
include_once dirname(__FILE__) . '/../SsrfGuard.php';
include_once dirname(__FILE__) . '/../stageRemoteFile.php';
include_once dirname(__FILE__) . '/../SiteZip.php';
include_once dirname(__FILE__) . '/../EntityRegistry.php';
include_once dirname(__FILE__) . '/../FileStorage.php';
include_once dirname(__FILE__) . '/../FileEntity.php';
include_once dirname(__FILE__) . '/../FileContentScanner.php';
include_once dirname(__FILE__) . '/../PageImageInfo.php';
include_once dirname(__FILE__) . '/../MediaSettingsService.php';
include_once dirname(__FILE__) . '/../SkeletonChoices.php';
include_once dirname(__FILE__) . '/../KitConfig.php';
include_once dirname(__FILE__) . '/../KitPlugins.php';
include_once dirname(__FILE__) . '/../HAXCMSPublishing.php';
include_once dirname(__FILE__) . '/../HAXCMSLineage.php';
trait OperationsRouteCreateSite {
  private function isSystemV1Request()
  {
    $requestPath = '';
    if (isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI']) && $_SERVER['REQUEST_URI'] !== '') {
      $parsedPath = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
      if (is_string($parsedPath) && $parsedPath !== '') {
        $requestPath = $parsedPath;
      }
    }
    if ($requestPath === '' && isset($_SERVER['SCRIPT_NAME']) && is_string($_SERVER['SCRIPT_NAME'])) {
      $requestPath = $_SERVER['SCRIPT_NAME'];
    }
    return (strpos($requestPath, '/system/api/v1/') !== false);
  }
  private function hasValidCreateSiteRequestToken()
  {
    return $this->isSystemV1Request();
  }
  private function hasValidCreateSiteUserToken()
  {
    return $this->isSystemV1Request();
  }
  public function createSite() {
    if ($this->hasValidCreateSiteRequestToken() && $this->hasValidCreateSiteUserToken()) {
      $refusal = SingleSite::refusal($GLOBALS['HAXCMS']);
      if ($refusal !== null) {
        return $refusal;
      }
      // the site to make is an object, and build, when sent, is one too: any
      // other shape is answered 400 before anything is made (same in
      // haxcms-nodejs createSite)
      $isObjectLike = function ($value) {
        return is_object($value) || (is_array($value) && ($value === array() || !array_is_list($value)));
      };
      if (!isset($this->params['site']) || !$isObjectLike($this->params['site'])) {
        return array('__failed' => array('status' => 400, 'message' => 'Invalid site payload'));
      }
      if (isset($this->params['build']) && !$isObjectLike($this->params['build'])) {
        return array('__failed' => array('status' => 400, 'message' => 'Invalid build payload'));
      }
      // build.plugins (haxtheweb/issues#3521): the Kit plugins the person kept
      // checked; a list of ids or nothing (same in haxcms-nodejs createSite)
      if (isset($this->params['build']) && is_array($this->params['build'])
        && array_key_exists('plugins', $this->params['build'])
        && !KitPlugins::validRequest($this->params['build']['plugins'])) {
        return array('__failed' => array('status' => 400, 'message' => 'Invalid build payload'));
      }
      $domain = null;
      // woohoo we can edit this thing!
      if (isset($this->params['site']['domain']) && $this->params['site']['domain'] != null && $this->params['site']['domain'] != '') {
        $domain = $this->params['site']['domain'];
      }
      // null in the event we get hits that don't have this
      $build = null;
      $filesToDownload = Array();
      $trustedSkeleton = null;
      $trustedSkeletonFilePath = null;
      $kitConfig = null;
      // support for build info. the details used to actually create this site originally
      if (isset($this->params['build'])) {
        $build = new stdClass();
        // the platform version is intentionally not recorded: site.json is
        // public and the running version must not be shown to visitors
        // course, website, portfolio, etc
        // a key the request leaves out stays out of site.json (as on
        // haxcms-nodejs), rather than being stored as null
        $buildStructure = isset($this->params['build']['structure']) ? $this->params['build']['structure'] : null;
        if (array_key_exists('structure', $this->params['build'])) {
          $build->structure = $buildStructure;
        }
        // TYPE of structure we are creating
        $buildType = isset($this->params['build']['type']) ? $this->params['build']['type'] : null;
        if (array_key_exists('type', $this->params['build'])) {
          $build->type = $buildType;
        }
        if ($buildType == 'docx import' || $buildStructure == "import" || $buildStructure == "from-skeleton") {
          // JSONOutlineSchemaItem Array
          $build->items = $this->params['build']['items'];
        }
        if (isset($this->params['build']['files'])) {
          $filesToDownload = $this->params['build']['files'];
        }
        $isFromSkeleton =
          isset($build->structure) &&
          $build->structure === 'from-skeleton';
        if ($isFromSkeleton) {
          $skeletonMachineName = (
            isset($this->params['build']['skeletonMachineName']) &&
            is_string($this->params['build']['skeletonMachineName'])
          )
            ? $this->params['build']['skeletonMachineName']
            : '';
          $resolvedSkeleton = null;
          if ($skeletonMachineName !== '') {
            $resolvedSkeleton = $this->resolveSkeletonBuildByMachineName($skeletonMachineName);
            if (!is_array($resolvedSkeleton) || !isset($resolvedSkeleton['skeleton']) || !is_array($resolvedSkeleton['skeleton'])) {
              $resolvedSkeleton = $this->resolveSkeletonBuildByThemeMachineName($skeletonMachineName);
            }
          }
          if (
            (!is_array($resolvedSkeleton) || !isset($resolvedSkeleton['skeleton']) || !is_array($resolvedSkeleton['skeleton'])) &&
            isset($build->items) &&
            is_array($build->items) &&
            count($build->items) > 0
          ) {
            $resolvedSkeleton = $this->resolveSkeletonByBuildItems($build->items);
          }
          if (
            $skeletonMachineName !== '' &&
            (!is_array($resolvedSkeleton) || !isset($resolvedSkeleton['skeleton']) || !is_array($resolvedSkeleton['skeleton']))
          ) {
            return array(
              '__failed' => array(
                'status' => 400,
                'message' => 'Unable to resolve skeletonMachineName for from-skeleton build',
                'skeletonMachineName' => $skeletonMachineName,
              )
            );
          }
          if (is_array($resolvedSkeleton) && isset($resolvedSkeleton['skeleton']) && is_array($resolvedSkeleton['skeleton'])) {
            $trustedSkeleton = $resolvedSkeleton['skeleton'];
            $trustedSkeletonFilePath = isset($resolvedSkeleton['filePath']) ? $resolvedSkeleton['filePath'] : null;
            // Kit answers (haxtheweb/issues#3434): fill the skeleton's
            // {{choices.<id>}}, drop unpicked pages, apply a theme answer.
            // A refused answer stops here, before anything is written.
            $installedThemes = array();
            $themeList = $GLOBALS['HAXCMS']->getThemes();
            if (is_object($themeList) || is_array($themeList)) {
              foreach ($themeList as $themeKey => $themeValue) {
                $installedThemes[] = (string)$themeKey;
              }
            }
            $answered = SkeletonChoices::apply(
              $trustedSkeleton,
              isset($this->params['build']['choices']) ? $this->params['build']['choices'] : null,
              $installedThemes
            );
            if (!$answered['ok']) {
              $failure = array(
                'status' => 400,
                'message' => $answered['message'],
              );
              if (isset($answered['choice'])) {
                $failure['choice'] = $answered['choice'];
              }
              return array('__failed' => $failure);
            }
            $trustedSkeleton = $answered['skeleton'];
            $trustedBuild = (isset($trustedSkeleton['build']) && is_array($trustedSkeleton['build']))
              ? $trustedSkeleton['build']
              : array();
            if (isset($trustedBuild['structure']) && is_string($trustedBuild['structure']) && $trustedBuild['structure'] !== '') {
              $build->structure = $trustedBuild['structure'];
            }
            if (isset($trustedBuild['type']) && is_string($trustedBuild['type']) && $trustedBuild['type'] !== '') {
              $build->type = $trustedBuild['type'];
            }
            $build->items = (isset($trustedBuild['items']) && is_array($trustedBuild['items']))
              ? $trustedBuild['items']
              : array();
            // the site config the Kit carries (regions, templates, theme
            // settings); only ever from a Kit resolved here, never the request
            if (isset($trustedBuild['config']) && (is_array($trustedBuild['config']) || is_object($trustedBuild['config']))) {
              $kitConfig = $trustedBuild['config'];
            }
            if (isset($trustedBuild['files']) && (is_array($trustedBuild['files']) || is_object($trustedBuild['files']))) {
              $filesToDownload = is_object($trustedBuild['files'])
                ? (array)$trustedBuild['files']
                : $trustedBuild['files'];
            }
          }
        }
      }
      $useTrustedSkeleton =
        is_object($build) &&
        isset($build->structure) &&
        $build->structure === 'from-skeleton' &&
        is_array($trustedSkeleton);
      // An imported site brings back its own site config and lineage (what a
      // site zip's _config held; json-outline-schema ENTITIES.md, "Importing
      // a site zip carries its site config"). The person is making their own
      // site from their own upload, so this is the same as saving each record
      // through the routes afterwards, and it goes through the same entity
      // layer checks. Never alongside a Kit: a Kit's config comes only from
      // the Kit resolved here. Parity: haxcms-nodejs createSite.js.
      $importConfig = null;
      $importLineage = null;
      if (!$useTrustedSkeleton && is_object($build) && isset($build->structure) && $build->structure === 'import') {
        if (isset($this->params['build']['config']) && is_array($this->params['build']['config'])
          && (count($this->params['build']['config']) === 0 || !array_is_list($this->params['build']['config']))) {
          $importConfig = $this->params['build']['config'];
        }
        if (isset($this->params['build']['lineage']) && is_array($this->params['build']['lineage'])
          && array_is_list($this->params['build']['lineage'])) {
          $importLineage = $this->params['build']['lineage'];
        }
      }
      // sanitize name
      $name = $GLOBALS['HAXCMS']->generateMachineName($this->params['site']['name']);
      // DRAFT plugin platform: site.before.create on the system engine (the site does not exist yet); a veto
      // refuses the request before a folder is made
      include_once __DIR__ . '/../plugins/HAXCMSPluginSystem.php';
      $pluginOpts = array('user' => HAXCMSPluginSystem::userRecord($GLOBALS['HAXCMS']->getActiveUserName()));
      $pluginPre = HAXCMSPluginSystem::event(null, 'site.before.create', array(
        'id' => null,
        'name' => strtolower($name),
        'title' => isset($this->params['site']['title']) && is_string($this->params['site']['title']) ? $this->params['site']['title'] : $name,
        'path' => null,
        'theme' => null,
        'owner' => $GLOBALS['HAXCMS']->getActiveUserName() ?: null,
      ), $pluginOpts);
      if (!empty($pluginPre['veto'])) {
        return HAXCMSPluginSystem::vetoFailure($pluginPre['veto']);
      }
      $site = $GLOBALS['HAXCMS']->loadSite(
          strtolower($name),
          true,
          $domain,
          $build
      );
      include_once dirname(__FILE__) . '/../Licenses.php';
      $supportedSiteLicenses = array_keys(HAXCMSLicenses::all());
      if (method_exists($site, 'getLicenseData')) {
        $licenseOptions = $site->getLicenseData('select');
        if (is_array($licenseOptions) && count($licenseOptions) > 0) {
          $normalizedSupportedLicenses = array();
          foreach (array_keys($licenseOptions) as $licenseKey) {
            $normalizedKey = strtolower(trim(str_replace('_', '-', strval($licenseKey))));
            if ($normalizedKey !== '') {
              $normalizedSupportedLicenses[] = $normalizedKey;
            }
          }
          if (count($normalizedSupportedLicenses) > 0) {
            $supportedSiteLicenses = array_values(array_unique($normalizedSupportedLicenses));
          }
        }
      }
      $normalizeSiteLicenseValue = function ($rawValue) use ($supportedSiteLicenses) {
        return HAXCMSLicenses::normalize($rawValue, $supportedSiteLicenses);
      };
      $requestedLicense = null;
      if (isset($this->params['site']['license']) && is_string($this->params['site']['license'])) {
        $requestedLicense = $this->params['site']['license'];
      }
      $normalizedSiteLicense = $normalizeSiteLicenseValue($requestedLicense);
      if (
        is_null($normalizedSiteLicense) &&
        $useTrustedSkeleton &&
        isset($trustedSkeleton['site']) &&
        is_array($trustedSkeleton['site']) &&
        isset($trustedSkeleton['site']['license']) &&
        is_string($trustedSkeleton['site']['license'])
      ) {
        $normalizedSiteLicense = $normalizeSiteLicenseValue($trustedSkeleton['site']['license']);
      }
      if (!is_null($normalizedSiteLicense)) {
        $site->manifest->license = $normalizedSiteLicense;
      }
      // this could have changed after creation because of on file system
      $name = $site->manifest->metadata->site->name;
      // now get a new item to reference this into the top level sites listing
      $schema = $GLOBALS['HAXCMS']->outlineSchema->newItem();
      $schema->id = $site->manifest->id;
      $schema->title = $name;
      $schema->location =
          SingleSite::sitePath($GLOBALS['HAXCMS'], $site->manifest->metadata->site->name) . 'index.html';
      $schema->slug = $schema->location;
      $schema->metadata->site = new stdClass();
      $schema->metadata->theme = new stdClass();
      if ($useTrustedSkeleton) {
        $trustedPlatform = $this->getTrustedSkeletonPlatform($trustedSkeleton);
        if (is_array($trustedPlatform)) {
          $schema->metadata->platform = $this->toObject($trustedPlatform);
        }
      }
      if (!isset($schema->metadata->platform) || !is_object($schema->metadata->platform)) {
        // platform settings scaffold (prevents front-end null handling)
        $schema->metadata->platform = new stdClass();
        $schema->metadata->platform->audience = 'expert';
        $schema->metadata->platform->features = new stdClass();
        $schema->metadata->platform->allowedBlocks = array();
      }
      // store build data in case we need it down the road (non-skeleton only)
      if (!$useTrustedSkeleton && is_object($build)) {
        $schema->metadata->build = $build;
        // we don't need to store replication of all items imported on site creation
        if (isset($schema->metadata->build->items)) {
          unset($schema->metadata->build->items);
        }
      }
      $schema->metadata->site->name = $site->manifest->metadata->site->name;
      if (!is_null($normalizedSiteLicense)) {
        $schema->metadata->site->license = $normalizedSiteLicense;
      }
      if (
        $useTrustedSkeleton &&
        isset($trustedSkeleton['site']) &&
        is_array($trustedSkeleton['site']) &&
        isset($trustedSkeleton['site']['theme']) &&
        is_string($trustedSkeleton['site']['theme']) &&
        $trustedSkeleton['site']['theme'] !== ''
      ) {
        $theme = $trustedSkeleton['site']['theme'];
      }
      else if (isset($this->params['site']['theme']) && is_string($this->params['site']['theme'])) {
        $theme = $this->params['site']['theme'];
      }
      else {
        $theme = HAXCMS_DEFAULT_THEME;
      }
      if (is_string($theme)) {
        $theme = strtolower(trim($theme));
      }
      if ($useTrustedSkeleton) {
        $trustedTheme = $this->getTrustedSkeletonTheme($trustedSkeleton);
        if (is_array($trustedTheme)) {
          $schema->metadata->theme = $this->toObject($trustedTheme);
        }
      }
      // set when the theme is the site's own (custom build in build.siteFiles)
      $customThemeBuildKey = null;
      // look for a match so we can set the correct data
      if (!is_object($schema->metadata->theme) || count((array)$schema->metadata->theme) === 0) {
        $requestSiteFiles = (isset($this->params['build']['siteFiles']) && is_array($this->params['build']['siteFiles']))
          ? $this->params['build']['siteFiles']
          : null;
        $requestedCustomTheme = (!$useTrustedSkeleton && $this->findCustomThemeBuildKey($requestSiteFiles) !== null)
          ? $this->customThemeEntry($theme)
          : null;
        $themes = $GLOBALS['HAXCMS']->getThemes();
        if (is_object($themes)) {
          $themes = (array)$themes;
        }
        if (is_array($themes) && isset($themes[$theme])) {
          $schema->metadata->theme = is_object($themes[$theme])
            ? json_decode(json_encode($themes[$theme]))
            : $this->toObject($themes[$theme]);
        }
        else if ($requestedCustomTheme !== null) {
          // checked again once siteFiles are written (below)
          $schema->metadata->theme = $requestedCustomTheme;
          $customThemeBuildKey = $this->findCustomThemeBuildKey($requestSiteFiles);
        }
        else {
          return array(
            '__failed' => array(
              'status' => 400,
              'message' => 'Invalid theme supplied for site creation',
              'theme' => $theme,
            )
          );
        }
      }
      if (!is_object($schema->metadata->theme)) {
        $schema->metadata->theme = new stdClass();
      }
      if (!isset($schema->metadata->theme->variables) || !is_object($schema->metadata->theme->variables)) {
        $schema->metadata->theme->variables = new stdClass();
      }
      // theme.regions maps region name => item ids, so it is written as a JSON
      // object even when empty (a skeleton's "regions": {} decodes to an empty
      // PHP array and would be written as []); mirrors createSite in
      // haxcms-nodejs
      if (
        isset($schema->metadata->theme->regions) &&
        is_array($schema->metadata->theme->regions) &&
        count($schema->metadata->theme->regions) === 0
      ) {
        $schema->metadata->theme->regions = new stdClass();
      }
      // description for an overview if desired
      if (isset($this->params['site']['description']) && $this->params['site']['description'] != '' && $this->params['site']['description'] != null) {
          $schema->description = strip_tags($this->params['site']['description']);
      }
      else if (
        $useTrustedSkeleton &&
        isset($trustedSkeleton['site']) &&
        is_array($trustedSkeleton['site']) &&
        isset($trustedSkeleton['site']['description']) &&
        is_string($trustedSkeleton['site']['description'])
      ) {
          $schema->description = strip_tags($trustedSkeleton['site']['description']);
      }
      // site title: the machine name unless the request names one. Plain
      // text only; a title that is blank once markup is stripped keeps the name.
      $requestedTitle = (
        isset($this->params['site']['title']) &&
        is_string($this->params['site']['title'])
      ) ? SanitizeContent::trimTitle(SanitizeContent::plainText($this->params['site']['title'])) : '';
      if (!SanitizeContent::isBlankPageTitle($requestedTitle)) {
        $schema->title = $requestedTitle;
        $site->manifest->title = $requestedTitle;
      }
      // site logo (request does not control this): a skeleton's own logo,
      // else the Future Traveler as he looks today (hax:future-traveler)
      if (
        $useTrustedSkeleton &&
        isset($trustedSkeleton['site']) &&
        is_array($trustedSkeleton['site']) &&
        isset($trustedSkeleton['site']['logo']) &&
        is_string($trustedSkeleton['site']['logo']) &&
        $trustedSkeleton['site']['logo'] !== ''
      ) {
        $schema->metadata->site->logo = $trustedSkeleton['site']['logo'];
      }
      else {
        $schema->metadata->site->logo = 'assets/future-traveler.png';
      }
      // icon to express the concept / visually identify site
      $icon = 'icons:record-voice-over';
      if (
        isset($schema->metadata->theme->variables->icon) &&
        is_string($schema->metadata->theme->variables->icon) &&
        $schema->metadata->theme->variables->icon !== ''
      ) {
          $icon = $schema->metadata->theme->variables->icon;
      }
      $schema->metadata->theme->variables->icon = $icon;
      // slightly style the site based on css vars and hexcode
      if (
        isset($schema->metadata->theme->variables->hexCode) &&
        is_string($schema->metadata->theme->variables->hexCode) &&
        $schema->metadata->theme->variables->hexCode !== ''
      ) {
          $hex = $schema->metadata->theme->variables->hexCode;
      } else {
          $hex = HAXCMS_FALLBACK_HEX;
      }
      $schema->metadata->theme->variables->hexCode = $hex;
      if (
        isset($schema->metadata->theme->variables->cssVariable) &&
        is_string($schema->metadata->theme->variables->cssVariable) &&
        $schema->metadata->theme->variables->cssVariable !== ''
      ) {
          $cssvar = $schema->metadata->theme->variables->cssVariable;
      } else {
          $cssvar = '--simple-colors-default-theme-light-blue-7';
      }
      $schema->metadata->theme->variables->cssVariable = $cssvar;
      $trustedSettings = $useTrustedSkeleton
        ? $this->getTrustedSkeletonSettings($trustedSkeleton)
        : null;
      if (is_array($trustedSettings)) {
        $schema->metadata->site->settings = $this->toObject($trustedSettings);
      }
      else {
        $schema->metadata->site->settings = new stdClass();
      }
      if (!isset($schema->metadata->site->settings->lang) || $schema->metadata->site->settings->lang === '') {
        // fall back to the system-wide default language (set at install time
        // and editable via the Configuration admin panel) when present, else
        // the documented en-US default.
        $systemDefaultLang = 'en-US';
        if (
          isset($GLOBALS['HAXCMS']->config->localization) &&
          is_object($GLOBALS['HAXCMS']->config->localization) &&
          isset($GLOBALS['HAXCMS']->config->localization->defaultLanguage) &&
          is_string($GLOBALS['HAXCMS']->config->localization->defaultLanguage) &&
          $GLOBALS['HAXCMS']->config->localization->defaultLanguage !== ''
        ) {
          $systemDefaultLang = $GLOBALS['HAXCMS']->config->localization->defaultLanguage;
        }
        $schema->metadata->site->settings->lang = $systemDefaultLang;
      }
      if (!isset($schema->metadata->site->settings->publishPagesOn)) {
        $schema->metadata->site->settings->publishPagesOn = true;
      }
      if (!isset($schema->metadata->site->settings->canonical)) {
        $schema->metadata->site->settings->canonical = true;
      }
      if (!isset($schema->metadata->site->settings->pathauto)) {
        $schema->metadata->site->settings->pathauto = true;
      }
      $schema->metadata->site->created = time();
      $schema->metadata->site->updated = time();
      // check for publishing settings being set globally in HAXCMS
      // this would allow them to fork off to different locations down stream
      $schema->metadata->site->git = new stdClass();
      if (isset($GLOBALS['HAXCMS']->config->site->git->vendor)) {
          $schema->metadata->site->git =
              $GLOBALS['HAXCMS']->config->site->git;
          unset($schema->metadata->site->git->keySet);
          unset($schema->metadata->site->git->email);
          unset($schema->metadata->site->git->user);
      }
      // mirror the metadata information into the site's info
      // this means that this info is available to the full site listing
      // as well as this individual site. saves on performance / calls
      // later on if we only need to hit 1 file each time to get all the
      // data we need.
      foreach ($schema->metadata as $key => $value) {
          $site->manifest->metadata->{$key} = $value;
      }
      $site->manifest->metadata->node = new stdClass();
      $site->manifest->metadata->node->fields = new stdClass();
      $site->manifest->description = $schema->description;
      // save the outline into the new site
      $site->manifest->save(false);
      // walk through files if any came across and save each of them. build.files
      // is best-effort: a single bad/undownloadable entry must not fail the
      // whole site, so skipped entries are collected into $buildFileWarnings
      // (returned as data.warnings) and the site is still created. The
      // SSRF/extension/path guards inside importBuildFile still refuse to fetch
      // or write anything unsafe; they just no longer abort the request.
      $buildFileWarnings = array();
      if (is_array($filesToDownload)) {
        // one client for any remote files, configured as the importers do
        $client = new \GuzzleHttp\Client(['timeout' => 30, 'connect_timeout' => 10]);
        $offline = new HAXCMSOfflineHosts();
        foreach ($filesToDownload as $locationName => $downloadLocation) {
          $this->importBuildFile($site, $locationName, $downloadLocation, $client, $buildFileWarnings, $offline);
        }
        if (count($filesToDownload) > 0) {
          $this->linkImportedPageFiles($site);
          // the files are in: page images get their size and small copy
          // (haxtheweb/issues#3578)
          if (PageImageInfo::describeAll($site->pageImageCutsDirectory(), $site->manifest->items) > 0) {
            $site->manifest->save(false);
          }
        }
      }
      // download user-customized theme and custom files (imported from another instance)
      // the custom theme stays selected only if its build was written
      $customThemeBuildWritten = false;
      if (isset($this->params['build']['siteFiles']) && is_array($this->params['build']['siteFiles'])) {
        foreach ($this->params['build']['siteFiles'] as $relativePath => $downloadUrl) {
          $normalizedPath = $this->normalizeSiteFilePath($relativePath);
          if ($normalizedPath === false) {
            continue;
          }
          if (!is_string($downloadUrl) || $downloadUrl === '') {
            continue;
          }
          // a file staged by a site zip import (haxtheweb/issues#3405): written
          // only while site zip import is on, only from the bulk-import
          // staging root, and removed from there once used
          if (!preg_match('/^https?:\/\//i', $downloadUrl)) {
            if (HAXCMSSiteZip::enabled() && HAXCMSFile::isValidBulkImportTmpPath($downloadUrl)) {
              $content = @file_get_contents($downloadUrl);
              if (is_string($content)) {
                $targetPath = $site->directory . '/' . $site->manifest->metadata->site->name . '/' . $normalizedPath;
                $targetDir = dirname($targetPath);
                if (!is_dir($targetDir)) {
                  mkdir($targetDir, 0755, true);
                }
                if (file_put_contents($targetPath, $content) !== false && $relativePath === $customThemeBuildKey) {
                  $customThemeBuildWritten = true;
                }
              }
              haxcms_import_unlink_staged_files(array($downloadUrl));
            }
            continue;
          }
          // Security (SEC-UPLOAD): the site's own JavaScript from a URL takes
          // the same rule as one from a site zip, and is refused before any
          // fetch (see HAXCMSSiteZip::isSiteScript)
          if (HAXCMSSiteZip::isSiteScript($normalizedPath) && !HAXCMSSiteZip::enabled()) {
            continue;
          }
          // SSRF guard: reject private/loopback/link-local/metadata targets
          // before fetching, and disable redirects (matches the Node.js
          // safeFetch baseline; closes the redirect-to-metadata window).
          try {
            $content = SsrfGuard::safeFileGetContents($downloadUrl);
          } catch (SsrfGuardException $e) {
            $content = false;
          }
          if ($content !== false && $content !== '') {
            // CWE-434: verify the fetched content's MIME matches the target
            // extension before writing into the web-served site tree.
            if ($this->siteFileContentMimeAcceptable($content, $normalizedPath)) {
              $targetPath = $site->directory . '/' . $site->manifest->metadata->site->name . '/' . $normalizedPath;
              $targetDir = dirname($targetPath);
              if (!is_dir($targetDir)) {
                mkdir($targetDir, 0755, true);
              }
              if (file_put_contents($targetPath, $content) !== false && $relativePath === $customThemeBuildKey) {
                $customThemeBuildWritten = true;
              }
            }
          }
        }
      }
      if ($customThemeBuildKey !== null && !$customThemeBuildWritten) {
        // the build did not land (refused, unreachable, or site zip import
        // off): the site gets the default theme instead of one that can't load
        $themes = $GLOBALS['HAXCMS']->getThemes();
        if (is_object($themes)) {
          $themes = (array)$themes;
        }
        $defaultTheme = (is_array($themes) && isset($themes[HAXCMS_DEFAULT_THEME]))
          ? json_decode(json_encode($themes[HAXCMS_DEFAULT_THEME]))
          : new stdClass();
        // the theme's own variables, the create defaults filling any gaps
        $variables = (array)$schema->metadata->theme->variables;
        if (isset($defaultTheme->variables) && (is_object($defaultTheme->variables) || is_array($defaultTheme->variables))) {
          $variables = array_merge($variables, (array)$defaultTheme->variables);
        }
        $defaultTheme->variables = (object)$variables;
        $schema->metadata->theme = $defaultTheme;
        $site->manifest->metadata->theme = $defaultTheme;
        $site->manifest->save(false);
      }
      // a Kit's site config, once the pages exist and the theme is set; what
      // the entity layer refuses is skipped and reported, the site still made
      $siteConfig = $useTrustedSkeleton ? $kitConfig : $importConfig;
      if ($siteConfig !== null) {
        $buildFileWarnings = array_merge(
          $buildFileWarnings,
          KitConfig::apply($site, $siteConfig, array('themes' => $GLOBALS['HAXCMS']->getThemes()))
        );
      }
      // the lineage it was remixed from, checked like a PUT to the lineage
      // route; a refused lineage is reported and the site still made
      if ($importLineage !== null) {
        try {
          HAXCMSLineage::save($site, $importLineage);
        } catch (HAXCMSLineageException $e) {
          $buildFileWarnings[] = array('type' => 'lineage', 'id' => 'lineage', 'reason' => $e->errorCode);
        } catch (ConfigStorageException $e) {
          $buildFileWarnings[] = array('type' => 'lineage', 'id' => 'lineage', 'reason' => $e->errorCode);
        }
      }
      // the plugins the Kit turns on (haxtheweb/issues#3521), once its pages,
      // theme and config are in place and before the first commit, so what
      // the plugins set up is part of it; only a Kit resolved here names them,
      // except for an import, where only the ones the person kept are turned on
      $kitPluginResult = null;
      if ($useTrustedSkeleton) {
        $kitPluginResult = KitPlugins::enableKitPlugins(
          $site,
          $trustedSkeleton,
          (isset($this->params['build']) && is_array($this->params['build']) && array_key_exists('plugins', $this->params['build']))
            ? $this->params['build']['plugins'] : null,
          array('user' => $pluginOpts['user'])
        );
      } elseif ($build && isset($build->structure) && $build->structure === 'import') {
        $kitPluginResult = KitPlugins::enableImportPlugins(
          $site,
          $this->params['build']['plugins'] ?? null,
          array('user' => $pluginOpts['user'])
        );
      }
      // the Waypoints this install sets up for every site
      // (haxtheweb/issues#3422), written on the install side; the record is
      // private, outside the site folder. A name left out is reported and the
      // site still made
      $buildFileWarnings = array_merge(
        $buildFileWarnings,
        HAXCMSPublishing::applyInstallLocks($site, $GLOBALS['HAXCMS'])
      );
      // main site schema doesn't care about publishing settings
      unset($schema->metadata->site->git);
      $git = new Git();
      $repo = $git->open(
          $site->directory . '/' . $site->manifest->metadata->site->name
      );
      $repo->add('.');
      // haxtheweb/issues#3191: the request's op (createSite or the importer
      // that called it), else siteCreate, matching haxcms-nodejs
      $createContext = CommitContext::get();
      $site->gitCommit(
          'A new journey begins: ' .
              $site->manifest->title .
              ' (' .
              $site->manifest->id .
              ')',
          ($createContext !== null && $createContext['op'] !== '') ? '' : 'siteCreate'
      );
      // make a branch but dont use it
      if (isset($site->manifest->metadata->site->git->staticBranch)) {
          $repo->create_branch(
              $site->manifest->metadata->site->git->staticBranch
          );
      }
      if (isset($site->manifest->metadata->site->git->branch)) {
          $repo->create_branch(
              $site->manifest->metadata->site->git->branch
          );
      }
      // build the success response. Best-effort file-ingest warnings are
      // response-only metadata, returned as data.warnings (same shape as the
      // Node backend) but NEVER set on the $schema JSONOutlineSchemaItem: PHP
      // 8.3 flags ad-hoc properties on a typed class as a Deprecated notice
      // ("Creation of dynamic property") which can print before headers are
      // sent, and JSONOutlineSchema::save() would serialize the property into
      // site.json. So data is a stdClass copy of the schema's public
      // properties plus what the answer adds; the schema item is untouched.
      $data = (object) get_object_vars($schema);
      if (count($buildFileWarnings) > 0) {
        $data->warnings = $buildFileWarnings;
      }
      if ($kitPluginResult !== null) {
        $data->plugins = $kitPluginResult;
      }
      // Security (SEC-SESSION): the new site's token, so the caller can use
      // its site API without another request. Bound to the person who made
      // this request, as the X-HAXCMS-Site-Token check binds it; on the
      // answer only, never in the site or its listing record.
      $data->siteToken = $GLOBALS['HAXCMS']->getRequestToken(
        $this->getSiteTokenUserName() . ':' . $site->manifest->metadata->site->name
      );
      $response = array(
        "status" => 200,
        "data" => $data
      );
      HAXCMSPluginSystem::event(null, 'site.after.create', HAXCMSPluginSystem::siteSummary($site), $pluginOpts);
      return $response;
    }
    else {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'invalid request token',
        )
      );
    }
  }
  /**
   * #3060: bring one build.files entry into the site. Importers hand over
   * remote files as http(s) URLs, so a URL is fetched through SsrfGuard into
   * the bulk-import staging root. From there every entry takes the same path:
   * the staged-path check, then a bulk-import HAXCMSFile::save that validates
   * the content and records the file entity in files.json. Ingestion is
   * best-effort: any entry that is unsafe or cannot be fetched/saved is skipped
   * rather than failing the site.
   *
   * Returns false for an invalid entry (unsafe name, disallowed extension, or
   * a source that is neither an http(s) URL nor a valid staged path) and true
   * otherwise (including a URL that could not be fetched or a file
   * HAXCMSFile::save rejected internally, where no entity is created). This
   * boolean contract is exercised directly by the unit suite, so it must not
   * change shape.
   *
   * When an optional `&$warnings` array is passed, every skip is recorded as
   * array('file'=>..., 'reason'=>...) so createSite can surface data.warnings
   * on its 200 response instead of aborting with 400. The collector is
   * intentionally optional so the boolean-only call path used by tests behaves
   * exactly as before. Mirrors importBuildFile in haxcms-nodejs createSite.js.
   */
  private function importBuildFile($site, $locationName, $downloadLocation, $client, &$warnings = null, $offline = null) {
    $normalizedImportName = $this->normalizeBulkImportName($locationName);
    if ($normalizedImportName === false) {
      if (is_array($warnings)) {
        $warnings[] = array('file' => $locationName, 'reason' => 'Invalid file name in build.files');
      }
      return false;
    }
    if (preg_match($this->safeBulkImportFilePattern, $normalizedImportName) !== 1) {
      if (is_array($warnings)) {
        $warnings[] = array('file' => $locationName, 'reason' => 'Disallowed file extension in build.files');
      }
      return false;
    }
    // haxtheweb/issues#3054: a format turned off in Media settings is skipped
    // before anything is downloaded, and says why (the save would refuse it)
    if (!HAXCMSMediaSettingsService::isUploadFormatAccepted(
      HAXCMSMediaSettingsService::readMediaSettings($GLOBALS['HAXCMS']),
      pathinfo($normalizedImportName, PATHINFO_EXTENSION)
    )) {
      if (is_array($warnings)) {
        $warnings[] = array('file' => $locationName, 'reason' => 'File format turned off in Media settings');
      }
      return false;
    }
    $downloaded = false;
    if (is_string($downloadLocation) && preg_match('/^https?:\/\//i', $downloadLocation) === 1) {
      $skipped = $offline !== null && $offline->gaveUpOn($downloadLocation);
      $downloaded = haxcms_import_stage_remote_file($client, $downloadLocation, $normalizedImportName, $offline);
      if ($downloaded === false) {
        if (is_array($warnings)) {
          $warnings[] = array('file' => $locationName, 'reason' => $skipped ? 'Not downloaded: its website stopped answering' : 'Remote file could not be downloaded');
        }
        return true;
      }
      $downloadLocation = $downloaded;
    }
    $valid = HAXCMSFile::isValidBulkImportTmpPath($downloadLocation);
    if ($valid) {
      $file = new HAXCMSFile();
      // check for a file upload; we block a few formats by design. save() can
      // still reject the content (MIME/extension mismatch, over the size limit,
      // symlink TOCTOU, etc.) after the staged-path check passed; surface that
      // reason too so the caller knows why no entity was created.
      $saveResult = $file->save(Array(
        "name" => $normalizedImportName,
        "tmp_name" => $downloadLocation,
        "bulk-import" => TRUE
      ), $site);
      if (is_array($warnings) && is_array($saveResult) && isset($saveResult['status']) && $saveResult['status'] !== 200) {
        $reason = (is_string($saveResult['data']) && $saveResult['data'] !== '')
          ? $saveResult['data']
          : (is_array($saveResult['data']) && isset($saveResult['data']['message']) && is_string($saveResult['data']['message']) ? $saveResult['data']['message'] : 'File rejected during build.files import');
        $warnings[] = array('file' => $locationName, 'reason' => $reason);
      }
    }
    else if (is_array($warnings)) {
      $warnings[] = array('file' => $locationName, 'reason' => 'Invalid bulk import source path in build.files');
    }
    // save copies the file into the site, so a download is always removed
    if ($downloaded !== false) {
      @unlink($downloaded);
    }
    // Security (SEC-SSRF): a haxbi_* file an importer staged in an earlier
    // request (convertHaxcmsToSite hands these back as build.files paths) is
    // consumed here too, so remove it rather than leaving it in staging.
    // Only remote-file stagings (haxbi_*) that passed the staging-root check
    // are removed; other staged inputs are left to their producers.
    else if ($valid && is_string($downloadLocation) && strpos(basename($downloadLocation), 'haxbi_') === 0) {
      @unlink($downloadLocation);
    }
    return $valid;
  }
  /**
   * #3043: point each page at the file entities its content references, once
   * the imported files exist. createSite writes the pages before it ingests
   * build.files, so the page metadata files cannot be set as each page is
   * written. Identity comes from files.json through the Entity API, as it
   * does for the docx import and for page saves; the FileStorage is created
   * after the ingest so it reads the records the ingest just wrote. Returns
   * the pages linked. Mirrors linkImportedPageFiles in haxcms-nodejs
   * createSite.js.
   */
  private function linkImportedPageFiles($site) {
    $fileStorage = FileStorage::registerOn(new EntityRegistry($site));
    $linked = 0;
    foreach ($site->manifest->items as $page) {
      $content = $site->getPageContent($page);
      $uuids = array();
      foreach (FileContentScanner::extractFileReferences($content) as $reference) {
        $uuid = $fileStorage->getDataStore()->resolveUuidByPath($reference);
        $entity = ($uuid !== '') ? $fileStorage->load($uuid) : null;
        if ($entity instanceof FileEntity && !in_array($entity->getUuid(), $uuids, true)) {
          $uuids[] = $entity->getUuid();
        }
      }
      if (count($uuids) > 0) {
        if (!isset($page->metadata) || !is_object($page->metadata)) {
          $page->metadata = new stdClass();
        }
        $page->metadata->files = $uuids;
        $linked++;
      }
    }
    if ($linked > 0) {
      $site->manifest->save(false);
    }
    return $linked;
  }
}
