<?php
/**
 * The kinds of long-running job this backend runs (haxtheweb/issues#3460).
 * Every file that can run a job (the routes that start one, and the job
 * routes, which run queued jobs a finished one made room for) includes this
 * file, so a kind is always registered before a job of that kind runs.
 * Mirrors haxcms-nodejs src/lib/jobKinds.js.
 *
 * site-download: zip a site into the published directory.
 * - Input is array('siteName') only. Who may download the site was checked by
 *   the route that started the job; the job runs as the person who started it.
 * - Steps: collect (load the site), zip (build the archive).
 * - Result: array('link', 'name'), the same as the download route's direct
 *   answer.
 * - The archive keeps its unguessable name and is swept like any other
 *   download (lib/SiteExport.php); removing the job removes it too.
 *
 * site-export: a whole-site pdf, docx or epub into the published directory.
 * - Input is array('siteName', 'format', 'ancestor', 'baseUrl'). The export
 *   route that started it already refused anonymous callers. baseUrl is for
 *   haxcms-nodejs's PDF renderer; Dompdf here resolves images from the site
 *   folder, so it is not used.
 * - Steps: collect (load the site), pages (each page, with progress done of
 *   total), convert (make the file), save (write it).
 * - Result: array('link', 'name', 'format'): link to <site>-<32 hex>.<format>,
 *   and the name the browser saves it as (<site title>.<format>), the same
 *   name the route's direct answer gives. Swept and removed like a download.
 */
include_once dirname(__FILE__) . '/HAXCMSJobs.php';
include_once dirname(__FILE__) . '/SiteExport.php';

class HAXCMSJobKinds
{
    // a published archive name: <site>-<32 hex>.zip (SiteExport::randomName)
    // or .pdf/.docx/.epub from a site-export job
    const ARCHIVE_NAME = '/^[A-Za-z0-9._-]+-[0-9a-f]{32}\.(zip|pdf|docx|epub)$/';
    const EXPORT_FORMATS = array('pdf', 'docx', 'epub');

    /** The archive a download link names, or null for anything else. */
    public static function archivePathFromLink($link)
    {
        $name = basename((string) $link);
        if (preg_match(self::ARCHIVE_NAME, $name) !== 1) {
            return null;
        }
        return HAXCMS_ROOT . '/' . $GLOBALS['HAXCMS']->publishedDirectory . '/' . $name;
    }

    public static function register()
    {
        HAXCMSJobs::registerKind('site-download', array(
            'steps' => array('collect', 'zip'),
            'run' => function ($input, $ctx) {
                $ctx->step('collect');
                $siteName = is_array($input) && isset($input['siteName']) ? (string) $input['siteName'] : '';
                $site = $siteName !== '' ? $GLOBALS['HAXCMS']->loadSite($siteName) : null;
                $name = $site && isset($site->manifest->metadata->site->name) ? $site->manifest->metadata->site->name : '';
                $dir = HAXCMS_ROOT . '/' . $GLOBALS['HAXCMS']->sitesDirectory . '/' . $name;
                if ($name === '' || !is_dir($dir)) {
                    throw new HAXCMSJobError('This site could not be found.');
                }
                $ctx->step('zip');
                $export = SiteExport::export($dir, $name);
                if ($export === false) {
                    throw new HAXCMSJobError('Unable to download site');
                }
                include_once dirname(__FILE__) . '/plugins/HAXCMSPluginSystem.php';
                HAXCMSPluginSystem::event($site, 'site.after.export', HAXCMSPluginSystem::siteSummary($site), array(
                    'user' => HAXCMSPluginSystem::userRecord($ctx->owner),
                    'extra' => array('format' => 'zip'),
                ));
                return array(
                    'link' => $export['link'],
                    'name' => $export['name'],
                    // what the bell calls it
                    'title' => isset($site->manifest->title) ? (string) $site->manifest->title : '',
                );
            },
            'cleanup' => function ($job) {
                $link = is_array($job) && isset($job['result']) && is_array($job['result']) && isset($job['result']['link'])
                    ? $job['result']['link']
                    : '';
                $file = self::archivePathFromLink($link);
                if ($file !== null && is_file($file)) {
                    @unlink($file);
                }
            },
        ));
        HAXCMSJobs::registerKind('site-export', array(
            'steps' => array('collect', 'pages', 'convert', 'save'),
            'run' => function ($input, $ctx) {
                $ctx->step('collect');
                $format = is_array($input) && isset($input['format']) ? (string) $input['format'] : '';
                if (!in_array($format, self::EXPORT_FORMATS, true)) {
                    throw new HAXCMSJobError('Unsupported export format "' . $format . '"');
                }
                $siteName = is_array($input) && isset($input['siteName']) ? (string) $input['siteName'] : '';
                $site = $siteName !== '' ? $GLOBALS['HAXCMS']->loadSite($siteName) : null;
                if (!$site || !isset($site->manifest->metadata->site->name)) {
                    throw new HAXCMSJobError('This site could not be found.');
                }
                include_once dirname(__FILE__) . '/siteRoutes/SiteRouteUtils.php';
                include_once dirname(__FILE__) . '/siteRoutes/v1/ExportConverters.php';
                $ctx->step('pages', array('done' => 0, 'total' => null));
                $ancestor = is_array($input) && isset($input['ancestor']) ? (string) $input['ancestor'] : '';
                try {
                    $bytes = ExportConverters::buildSiteExportBinary($site, $format, $ancestor, function ($done, $total) use ($ctx) {
                        $ctx->step('pages', array('done' => $done, 'total' => $total));
                        if ($done === $total) {
                            $ctx->step('convert');
                        }
                    });
                } catch (HAXCMSJobStopped $e) {
                    throw $e;
                } catch (HAXCMSJobError $e) {
                    throw $e;
                } catch (Exception $e) {
                    // the route answers this with a fixed message too
                    @error_log('haxcms site export job failed: ' . $e->getMessage());
                    throw new HAXCMSJobError('Export conversion failed');
                }
                if (!is_string($bytes) || $bytes === '') {
                    throw new HAXCMSJobError('The export came back empty.');
                }
                $ctx->step('save');
                $name = (string) $site->manifest->metadata->site->name;
                $dir = HAXCMS_ROOT . '/' . $GLOBALS['HAXCMS']->publishedDirectory;
                if (!is_dir($dir)) {
                    @mkdir($dir, 0755, true);
                }
                SiteExport::sweepStale($dir, SiteExport::$ttlSeconds);
                // Security: an unguessable name, like a download archive's
                $file = $name . '-' . bin2hex(random_bytes(16)) . '.' . $format;
                if (@file_put_contents($dir . '/' . $file, $bytes) === false) {
                    throw new HAXCMSJobError('The export could not be saved.');
                }
                include_once dirname(__FILE__) . '/plugins/HAXCMSPluginSystem.php';
                HAXCMSPluginSystem::event($site, 'site.after.export', HAXCMSPluginSystem::siteSummary($site), array(
                    'user' => HAXCMSPluginSystem::userRecord($ctx->owner),
                    'extra' => array('format' => $format),
                ));
                return array(
                    'link' => $GLOBALS['HAXCMS']->basePath . $GLOBALS['HAXCMS']->publishedDirectory . '/' . $file,
                    'name' => ExportConverters::getSiteExportFileBaseName($site) . '.' . $format,
                    'format' => $format,
                );
            },
            'cleanup' => function ($job) {
                $link = is_array($job) && isset($job['result']) && is_array($job['result']) && isset($job['result']['link'])
                    ? $job['result']['link']
                    : '';
                $file = self::archivePathFromLink($link);
                if ($file !== null && is_file($file)) {
                    @unlink($file);
                }
            },
        ));
    }
}

HAXCMSJobKinds::register();
