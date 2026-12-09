<?php
include_once dirname(__FILE__) . '/../SiteExport.php';
trait OperationsRouteDownloadSite {
  /**
   * Seconds a generated download zip stays in the published directory before
   * the next downloadSite call removes it. Long enough for the browser to
   * follow the link it was just handed, short enough that a site export does
   * not sit on disk indefinitely.
   */
  public static $downloadZipTtlSeconds = 900;

  public function downloadSite() {
    if (isset($this->params['user_token']) && $GLOBALS['HAXCMS']->validateRequestToken($this->params['user_token'], $GLOBALS['HAXCMS']->getActiveUserName())) {
      // Security (SEC-ROUTE): object-level authorization before filesystem access
      if (!isset($this->params['site']['name']) || !$GLOBALS['HAXCMS']->userCanAccessSite($this->params['site']['name'])) {
        return array(
          '__failed' => array(
            'status' => 403,
            'message' => 'Access denied to site',
          )
        );
      }
      // load site
      $site = $GLOBALS['HAXCMS']->loadSite($this->params['site']['name']);
      // DRAFT plugin platform: site.before.export / site.after.export (spec/06), format zip
      include_once __DIR__ . '/../plugins/HAXCMSPluginSystem.php';
      $pluginOpts = array(
        'user' => HAXCMSPluginSystem::userRecord($GLOBALS['HAXCMS']->getActiveUserName()),
        'extra' => array('format' => 'zip'),
      );
      $pre = HAXCMSPluginSystem::event($site, 'site.before.export', HAXCMSPluginSystem::siteSummary($site), $pluginOpts);
      if (!empty($pre['veto'])) {
        return HAXCMSPluginSystem::vetoFailure($pre['veto']);
      }
      $siteName = $site->manifest->metadata->site->name;
      // haxtheweb/issues#3460: a client that asks for a job ("job": true)
      // gets the job at once and polls GET /jobs/{jobId}; the zip is built by
      // the site-download job kind (lib/HAXCMSJobKinds.php). Without it the
      // answer is the zip link, as before, for the CLI, MCP and older front ends.
      if (isset($this->params['job']) && $this->params['job'] === true) {
        include_once __DIR__ . '/../HAXCMSJobKinds.php';
        $owner = $GLOBALS['HAXCMS']->getActiveUserName();
        $job = HAXCMSJobs::startJob(
          $GLOBALS['HAXCMS'],
          'site-download',
          array('siteName' => $siteName),
          is_string($owner) ? $owner : ''
        );
        return array(
          'status' => 200,
          'data' => array('job' => $job)
        );
      }
      $dir = HAXCMS_ROOT . '/' . $GLOBALS['HAXCMS']->sitesDirectory . '/' . $siteName;
      // Security: unguessable name, stale exports swept (lib/SiteExport.php)
      SiteExport::$ttlSeconds = self::$downloadZipTtlSeconds;
      $export = SiteExport::export($dir, $siteName);
      if ($export === false) {
        return array(
          '__failed' => array(
            'status' => 500,
            'message' => 'Unable to download site',
          )
        );
      }
      HAXCMSPluginSystem::event($site, 'site.after.export', HAXCMSPluginSystem::siteSummary($site), $pluginOpts);
      return array(
        'status' => 200,
        'data' => $export
      );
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

  /** See SiteExport::randomName. */
  public static function randomDownloadZipName($siteName) {
    return SiteExport::randomName($siteName);
  }

  /** See SiteExport::sweepStale. */
  public static function sweepStaleDownloadZips($publishedDir, $ttlSeconds) {
    return SiteExport::sweepStale($publishedDir, $ttlSeconds);
  }
}
