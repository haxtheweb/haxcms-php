<?php
include_once __DIR__ . '/../HAXCMSSiteSettings.php';
trait OperationsRouteSaveSeoSettings {
  public function saveSeoSettings() {
    if (!isset($this->params['site']) || !isset($this->params['site']['name'])) {
      return array(
        '__failed' => array(
          'status' => 400,
          'message' => 'missing site name',
        )
      );
    }
    if (isset($this->params['site_token']) && $GLOBALS['HAXCMS']->validateRequestToken($this->params['site_token'], $this->getSiteTokenUserName() . ':' . $this->params['site']['name'])) {
      $site = $GLOBALS['HAXCMS']->loadSite($this->params['site']['name']);
      if (!$this->platformAllows($site, 'seoManifest')) {
        return array(
          '__failed' => array(
            'status' => 403,
            'message' => 'SEO settings are disabled for this site',
          )
        );
      }
      if (!isset($site->manifest->metadata)) {
        $site->manifest->metadata = new stdClass();
      }
      if (!isset($site->manifest->metadata->site)) {
        $site->manifest->metadata->site = new stdClass();
      }
      if (!isset($site->manifest->metadata->site->settings)) {
        $site->manifest->metadata->site->settings = new stdClass();
      }
      if (!isset($site->manifest->metadata->author)) {
        $site->manifest->metadata->author = new stdClass();
      }

      $author = array();
      if (isset($this->params['author']) && is_array($this->params['author'])) {
        $author = $this->params['author'];
      }
      $seo = array();
      if (isset($this->params['seo']) && is_array($this->params['seo'])) {
        $seo = $this->params['seo'];
      }
      $manifestAuthor = array();
      if (
        isset($this->params['manifest']) &&
        isset($this->params['manifest']['author']) &&
        is_array($this->params['manifest']['author'])
      ) {
        $manifestAuthor = $this->params['manifest']['author'];
      }
      $manifestSeo = array();
      if (
        isset($this->params['manifest']) &&
        isset($this->params['manifest']['seo']) &&
        is_array($this->params['manifest']['seo'])
      ) {
        $manifestSeo = $this->params['manifest']['seo'];
      }

      // site setting => its name in `author` / `seo`; the older
      // manifest.author / manifest.seo names are used when that is not sent
      $values = array();
      // author settings the platform turned off are kept as they are
      if ($this->platformAllows($site, 'authorManifest')) {
        $values += HAXCMSSiteSettings::submitted(array(
          'license' => 'license',
          'attribution' => 'attribution',
          'authorImage' => 'image',
          'authorName' => 'name',
          'authorEmail' => 'email',
          'authorPhone' => 'phone',
          'authorLocation' => 'location',
          'authorWebsite' => 'website',
          'authorWebsite2' => 'website2',
          'authorSocialLink' => 'socialLink',
          'authorSocialLink2' => 'socialLink2',
        ), $author);
        $values += HAXCMSSiteSettings::submitted(array(
          'license' => 'manifest.license',
          'attribution' => 'manifest.metadata.site.settings.attribution',
          'authorImage' => 'manifest.metadata.author.image',
          'authorName' => 'manifest.metadata.author.name',
          'authorEmail' => 'manifest.metadata.author.email',
          'authorPhone' => 'manifest.metadata.author.phone',
          'authorLocation' => 'manifest.metadata.author.location',
          'authorWebsite' => 'manifest.metadata.author.website',
          'authorWebsite2' => 'manifest.metadata.author.website2',
          'authorSocialLink' => 'manifest.metadata.author.socialLink',
          'authorSocialLink2' => 'manifest.metadata.author.socialLink2',
        ), $manifestAuthor);
      }
      $values += HAXCMSSiteSettings::submitted(array(
        'description' => 'description',
        'logo' => 'logo',
        'domain' => 'domain',
        'sameAs' => 'sameAs',
        'keywords' => 'keywords',
        'mcp' => 'mcp',
        'lang' => 'lang',
        'gaID' => 'gaID',
        'private' => 'private',
        'loginLink' => 'loginLink',
        'canonical' => 'canonical',
        'pathauto' => 'pathauto',
        'publishPagesOn' => 'publishPagesOn',
      ), $seo);
      $values += HAXCMSSiteSettings::submitted(array(
        'description' => 'manifest.description',
        'logo' => 'manifest.metadata.site.logo',
        'domain' => 'manifest.metadata.site.domain',
        'sameAs' => 'manifest.metadata.site.sameAs',
        'keywords' => 'manifest.metadata.site.keywords',
        'mcp' => 'manifest.metadata.site.mcp',
        'lang' => 'manifest.metadata.site.settings.lang',
        'gaID' => 'manifest.metadata.site.settings.gaID',
        'private' => 'manifest.metadata.site.settings.private',
        'loginLink' => 'manifest.metadata.site.settings.loginLink',
        'canonical' => 'manifest.metadata.site.settings.canonical',
        'pathauto' => 'manifest.metadata.site.settings.pathauto',
        'publishPagesOn' => 'manifest.metadata.site.settings.publishPagesOn',
      ), $manifestSeo);
      try {
        HAXCMSSiteSettings::applyForm($site, $values);
      }
      catch (HAXCMSSiteSettingsException $e) {
        return $e->failure();
      }

      $site->manifest->metadata->site->updated = time();
      // DRAFT plugin platform: this screen writes site.json, so it is a manifest save (manifest.before.save, and
      // theme.before.change when the theme changed). A veto refuses it before anything is written.
      include_once __DIR__ . '/../plugins/HAXCMSPluginSystem.php';
      $pluginSiteName = $site->manifest->metadata->site->name;
      $pluginSave = HAXCMSPluginSystem::siteSave($site, array(
        'stored' => function () use ($pluginSiteName) {
          return $GLOBALS['HAXCMS']->loadSite($pluginSiteName);
        },
        'user' => HAXCMSPluginSystem::userRecord($this->getSiteTokenUserName()),
      ));
      if (!empty($pluginSave['veto'])) {
        return HAXCMSPluginSystem::vetoFailure($pluginSave['veto']);
      }
      $site->manifest->save(false);
      HAXCMSPluginSystem::saved($site, $pluginSave['state']);
      // rebuild managed files after manifest changes that may affect generated output
      $site->rebuildManagedFiles();
      // the feeds and the sitemap carry the Domain and title set here
      // (haxtheweb/issues#3596); this writes the plugins' own files too
      $site->updateAlternateFormats();
      $site->gitCommit('Managed files updated');
      $site->gitCommit('SEO settings updated');
      return $site->manifest;
    }
    else {
      return array(
        '__failed' => array(
          'status' => 403,
          'message' => 'invalid site token',
        )
      );
    }
  }
}
