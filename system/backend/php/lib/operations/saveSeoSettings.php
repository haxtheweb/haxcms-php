<?php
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

      $licenseValue = null;
      if (array_key_exists('license', $author)) {
        $licenseValue = $author['license'];
      }
      else if (array_key_exists('manifest.license', $manifestAuthor)) {
        $licenseValue = $manifestAuthor['manifest.license'];
      }
      if (!is_null($licenseValue)) {
        $site->manifest->license = SanitizeContent::sanitizeSettingText($licenseValue);
      }

      // attribution (opt in, haxtheweb/issues#2743): stays on while the site
      // holds a lineage, so credit that came with a remix can't be switched
      // off. Parity: haxcms-nodejs saveSeoSettings.js.
      $attributionInput = null;
      if (array_key_exists('attribution', $author)) {
        $attributionInput = $author['attribution'];
      }
      else if (array_key_exists('manifest.metadata.site.settings.attribution', $manifestAuthor)) {
        $attributionInput = $manifestAuthor['manifest.metadata.site.settings.attribution'];
      }
      if (!is_null($attributionInput) && $attributionInput !== '') {
        $attributionValue = filter_var($attributionInput, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if (!is_null($attributionValue)) {
          include_once __DIR__ . '/../HAXCMSLineage.php';
          $site->manifest->metadata->site->settings->attribution =
            $attributionValue || HAXCMSLineage::attributionRequired($site);
        }
      }

      $authorImageValue = null;
      if (array_key_exists('image', $author)) {
        $authorImageValue = $author['image'];
      }
      else if (array_key_exists('manifest.metadata.author.image', $manifestAuthor)) {
        $authorImageValue = $manifestAuthor['manifest.metadata.author.image'];
      }
      if (!is_null($authorImageValue)) {
        $site->manifest->metadata->author->image = SanitizeContent::sanitizeURLChars($authorImageValue);
        $site->manifest->metadata->author->image = SanitizeContent::sanitizeURLValue(
          $site->manifest->metadata->author->image,
          ''
        );
      }

      $authorNameValue = null;
      if (array_key_exists('name', $author)) {
        $authorNameValue = $author['name'];
      }
      else if (array_key_exists('manifest.metadata.author.name', $manifestAuthor)) {
        $authorNameValue = $manifestAuthor['manifest.metadata.author.name'];
      }
      if (!is_null($authorNameValue)) {
        $site->manifest->metadata->author->name = SanitizeContent::sanitizeSettingText($authorNameValue);
      }

      $authorEmailValue = null;
      if (array_key_exists('email', $author)) {
        $authorEmailValue = $author['email'];
      }
      else if (array_key_exists('manifest.metadata.author.email', $manifestAuthor)) {
        $authorEmailValue = $manifestAuthor['manifest.metadata.author.email'];
      }
      if (!is_null($authorEmailValue)) {
        $site->manifest->metadata->author->email = SanitizeContent::sanitizeEmailChars($authorEmailValue);
      }

      $authorSocialLinkValue = null;
      if (array_key_exists('socialLink', $author)) {
        $authorSocialLinkValue = $author['socialLink'];
      }
      else if (array_key_exists('manifest.metadata.author.socialLink', $manifestAuthor)) {
        $authorSocialLinkValue = $manifestAuthor['manifest.metadata.author.socialLink'];
      }
      if (!is_null($authorSocialLinkValue)) {
        $site->manifest->metadata->author->socialLink = SanitizeContent::sanitizeURLChars($authorSocialLinkValue);
        $site->manifest->metadata->author->socialLink = SanitizeContent::sanitizeURLValue(
          $site->manifest->metadata->author->socialLink,
          ''
        );
      }

      $authorSocialLink2Value = null;
      if (array_key_exists('socialLink2', $author)) {
        $authorSocialLink2Value = $author['socialLink2'];
      }
      else if (array_key_exists('manifest.metadata.author.socialLink2', $manifestAuthor)) {
        $authorSocialLink2Value = $manifestAuthor['manifest.metadata.author.socialLink2'];
      }
      if (!is_null($authorSocialLink2Value)) {
        $site->manifest->metadata->author->socialLink2 = SanitizeContent::sanitizeURLChars($authorSocialLink2Value);
        $site->manifest->metadata->author->socialLink2 = SanitizeContent::sanitizeURLValue(
          $site->manifest->metadata->author->socialLink2,
          ''
        );
      }

      $authorPhoneValue = null;
      if (array_key_exists('phone', $author)) {
        $authorPhoneValue = $author['phone'];
      }
      else if (array_key_exists('manifest.metadata.author.phone', $manifestAuthor)) {
        $authorPhoneValue = $manifestAuthor['manifest.metadata.author.phone'];
      }
      if (!is_null($authorPhoneValue)) {
        $site->manifest->metadata->author->phone = SanitizeContent::sanitizeSettingText($authorPhoneValue);
      }

      $authorLocationValue = null;
      if (array_key_exists('location', $author)) {
        $authorLocationValue = $author['location'];
      }
      else if (array_key_exists('manifest.metadata.author.location', $manifestAuthor)) {
        $authorLocationValue = $manifestAuthor['manifest.metadata.author.location'];
      }
      if (!is_null($authorLocationValue)) {
        $site->manifest->metadata->author->location = SanitizeContent::sanitizeSettingText($authorLocationValue);
      }

      $authorWebsiteValue = null;
      if (array_key_exists('website', $author)) {
        $authorWebsiteValue = $author['website'];
      }
      else if (array_key_exists('manifest.metadata.author.website', $manifestAuthor)) {
        $authorWebsiteValue = $manifestAuthor['manifest.metadata.author.website'];
      }
      if (!is_null($authorWebsiteValue)) {
        $site->manifest->metadata->author->website = SanitizeContent::sanitizeURLChars($authorWebsiteValue);
        $site->manifest->metadata->author->website = SanitizeContent::sanitizeURLValue(
          $site->manifest->metadata->author->website,
          ''
        );
      }

      $authorWebsite2Value = null;
      if (array_key_exists('website2', $author)) {
        $authorWebsite2Value = $author['website2'];
      }
      else if (array_key_exists('manifest.metadata.author.website2', $manifestAuthor)) {
        $authorWebsite2Value = $manifestAuthor['manifest.metadata.author.website2'];
      }
      if (!is_null($authorWebsite2Value)) {
        $site->manifest->metadata->author->website2 = SanitizeContent::sanitizeURLChars($authorWebsite2Value);
        $site->manifest->metadata->author->website2 = SanitizeContent::sanitizeURLValue(
          $site->manifest->metadata->author->website2,
          ''
        );
      }

      $descriptionValue = null;
      if (array_key_exists('description', $seo)) {
        $descriptionValue = $seo['description'];
      }
      else if (array_key_exists('manifest.description', $manifestSeo)) {
        $descriptionValue = $manifestSeo['manifest.description'];
      }
      if (!is_null($descriptionValue)) {
        $site->manifest->description = SanitizeContent::sanitizeSettingText($descriptionValue);
      }

      $logoValue = null;
      if (array_key_exists('logo', $seo)) {
        $logoValue = $seo['logo'];
      }
      else if (array_key_exists('manifest.metadata.site.logo', $manifestSeo)) {
        $logoValue = $manifestSeo['manifest.metadata.site.logo'];
      }
      if (!is_null($logoValue)) {
        $site->manifest->metadata->site->logo = SanitizeContent::sanitizeURLChars($logoValue);
        $site->manifest->metadata->site->logo = SanitizeContent::sanitizeURLValue(
          $site->manifest->metadata->site->logo,
          ''
        );
        // the logo is read from disk to size the site's icons: refuse a
        // path that leaves the site (same rule as haxcms-nodejs)
        if (
          $site->manifest->metadata->site->logo !== '' &&
          SanitizeContent::isUnsafeRelativePath($site->manifest->metadata->site->logo)
        ) {
          return array(
            '__failed' => array(
              'status' => 400,
              'message' => 'Invalid logo path',
            )
          );
        }
      }

      $domainValue = null;
      if (array_key_exists('domain', $seo)) {
        $domainValue = $seo['domain'];
      }
      else if (array_key_exists('manifest.metadata.site.domain', $manifestSeo)) {
        $domainValue = $manifestSeo['manifest.metadata.site.domain'];
      }
      if (!is_null($domainValue)) {
        $site->manifest->metadata->site->domain = SanitizeContent::sanitizeURLChars($domainValue);
        $site->manifest->metadata->site->domain = SanitizeContent::sanitizeURLValue(
          $site->manifest->metadata->site->domain,
          ''
        );
      }

      // the site's profiles elsewhere, published as Organization sameAs
      $sameAsSent = false;
      $sameAsValue = null;
      if (array_key_exists('sameAs', $seo)) {
        $sameAsSent = true;
        $sameAsValue = $seo['sameAs'];
      }
      else if (array_key_exists('manifest.metadata.site.sameAs', $manifestSeo)) {
        $sameAsSent = true;
        $sameAsValue = $manifestSeo['manifest.metadata.site.sameAs'];
      }
      if ($sameAsSent) {
        $sameAs = HAXCMSSameAs::normalize($sameAsValue);
        if (count($sameAs) > 0) {
          $site->manifest->metadata->site->sameAs = $sameAs;
        }
        else {
          unset($site->manifest->metadata->site->sameAs);
        }
      }

      // the site's keywords: its main subjects (HAXCMSSiteDiscovery)
      $keywordsSent = false;
      $keywordsValue = null;
      if (array_key_exists('keywords', $seo)) {
        $keywordsSent = true;
        $keywordsValue = $seo['keywords'];
      }
      else if (array_key_exists('manifest.metadata.site.keywords', $manifestSeo)) {
        $keywordsSent = true;
        $keywordsValue = $manifestSeo['manifest.metadata.site.keywords'];
      }
      if ($keywordsSent) {
        $keywords = HAXCMSSiteDiscovery::normalizeKeywords($keywordsValue);
        if (count($keywords) > 0) {
          $site->manifest->metadata->site->keywords = $keywords;
        }
        else {
          unset($site->manifest->metadata->site->keywords);
        }
      }

      // MCP servers the site lists for agents (an opt in, HAXCMSSiteDiscovery)
      $mcpSent = false;
      $mcpValue = null;
      if (array_key_exists('mcp', $seo)) {
        $mcpSent = true;
        $mcpValue = $seo['mcp'];
      }
      else if (array_key_exists('manifest.metadata.site.mcp', $manifestSeo)) {
        $mcpSent = true;
        $mcpValue = $manifestSeo['manifest.metadata.site.mcp'];
      }
      if ($mcpSent) {
        $mcp = HAXCMSSiteDiscovery::normalizeMcpServers($mcpValue);
        if (count($mcp) > 0) {
          $site->manifest->metadata->site->mcp = $mcp;
        }
        else {
          unset($site->manifest->metadata->site->mcp);
        }
      }

      $langValue = null;
      if (array_key_exists('lang', $seo)) {
        $langValue = $seo['lang'];
      }
      else if (array_key_exists('manifest.metadata.site.settings.lang', $manifestSeo)) {
        $langValue = $manifestSeo['manifest.metadata.site.settings.lang'];
      }
      if (!is_null($langValue)) {
        $site->manifest->metadata->site->settings->lang = SanitizeContent::sanitizeSettingText($langValue);
      }

      $gaIDValue = null;
      if (array_key_exists('gaID', $seo)) {
        $gaIDValue = $seo['gaID'];
      }
      else if (array_key_exists('manifest.metadata.site.settings.gaID', $manifestSeo)) {
        $gaIDValue = $manifestSeo['manifest.metadata.site.settings.gaID'];
      }
      if (!is_null($gaIDValue)) {
        $site->manifest->metadata->site->settings->gaID = SanitizeContent::sanitizeSettingText($gaIDValue);
      }

      $privateInput = null;
      $privateHasValue = false;
      if (array_key_exists('private', $seo)) {
        $privateInput = $seo['private'];
        $privateHasValue = true;
      }
      else if (array_key_exists('manifest.metadata.site.settings.private', $manifestSeo)) {
        $privateInput = $manifestSeo['manifest.metadata.site.settings.private'];
        $privateHasValue = true;
      }
      if ($privateHasValue && !is_null($privateInput) && $privateInput !== '') {
        $privateValue = filter_var(
          $privateInput,
          FILTER_VALIDATE_BOOLEAN,
          FILTER_NULL_ON_FAILURE
        );
        if (!is_null($privateValue)) {
          $site->manifest->metadata->site->settings->private = $privateValue;
        }
      }

      $canonicalInput = null;
      $canonicalHasValue = false;
      if (array_key_exists('canonical', $seo)) {
        $canonicalInput = $seo['canonical'];
        $canonicalHasValue = true;
      }
      else if (array_key_exists('manifest.metadata.site.settings.canonical', $manifestSeo)) {
        $canonicalInput = $manifestSeo['manifest.metadata.site.settings.canonical'];
        $canonicalHasValue = true;
      }
      if ($canonicalHasValue && !is_null($canonicalInput) && $canonicalInput !== '') {
        $canonicalValue = filter_var(
          $canonicalInput,
          FILTER_VALIDATE_BOOLEAN,
          FILTER_NULL_ON_FAILURE
        );
        if (!is_null($canonicalValue)) {
          $site->manifest->metadata->site->settings->canonical = $canonicalValue;
        }
      }

      $pathautoInput = null;
      $pathautoHasValue = false;
      if (array_key_exists('pathauto', $seo)) {
        $pathautoInput = $seo['pathauto'];
        $pathautoHasValue = true;
      }
      else if (array_key_exists('manifest.metadata.site.settings.pathauto', $manifestSeo)) {
        $pathautoInput = $manifestSeo['manifest.metadata.site.settings.pathauto'];
        $pathautoHasValue = true;
      }
      if ($pathautoHasValue && !is_null($pathautoInput) && $pathautoInput !== '') {
        $pathautoValue = filter_var(
          $pathautoInput,
          FILTER_VALIDATE_BOOLEAN,
          FILTER_NULL_ON_FAILURE
        );
        if (!is_null($pathautoValue)) {
          $site->manifest->metadata->site->settings->pathauto = $pathautoValue;
        }
      }

      $publishPagesOnInput = null;
      $publishPagesOnHasValue = false;
      if (array_key_exists('publishPagesOn', $seo)) {
        $publishPagesOnInput = $seo['publishPagesOn'];
        $publishPagesOnHasValue = true;
      }
      else if (array_key_exists('manifest.metadata.site.settings.publishPagesOn', $manifestSeo)) {
        $publishPagesOnInput = $manifestSeo['manifest.metadata.site.settings.publishPagesOn'];
        $publishPagesOnHasValue = true;
      }
      if ($publishPagesOnHasValue && !is_null($publishPagesOnInput) && $publishPagesOnInput !== '') {
        $publishPagesOnValue = filter_var(
          $publishPagesOnInput,
          FILTER_VALIDATE_BOOLEAN,
          FILTER_NULL_ON_FAILURE
        );
        if (!is_null($publishPagesOnValue)) {
          $site->manifest->metadata->site->settings->publishPagesOn = $publishPagesOnValue;
        }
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
