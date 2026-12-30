<?php
include_once dirname(__FILE__) . '/../../../siteRoutes/SiteRouteUtils.php';
include_once dirname(__FILE__) . '/importUtils.php';

$__vendorAutoload = dirname(__FILE__) . '/../../../../vendor/autoload.php';
if (file_exists($__vendorAutoload)) {
    require_once $__vendorAutoload;
}
include_once dirname(__FILE__) . '/../../../SsrfGuard.php';
// files are staged locally so createSite can ingest them as file entities
include_once dirname(__FILE__) . '/../../../stageRemoteFile.php';
// an uploaded site zip is read here (haxtheweb/issues#3405)
include_once dirname(__FILE__) . '/../../../SiteZip.php';

if (!function_exists('haxcmsImportConvertHaxcmsToSite')) {
    // $client is an optional Guzzle client (tests inject a handler-backed one)
    function haxcmsImportConvertHaxcmsToSite($context, $client = null)
    {
        $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/system/api';
        $body        = $context->body;
        if (!is_array($body)) { $body = array(); }

        // an uploaded site zip (what Download site gives) instead of an address
        $upload = haxcmsImportUploadedFile();
        if ($upload !== null) {
            haxcmsImportConvertHaxcmsZipToSite($context, $upload);
            return;
        }

        if (!isset($body['repoUrl']) || $body['repoUrl'] === '') {
            SiteRouteUtils::sendFormattedResponse(
                array('status' => 400, 'data' => array('error' => 'missing `repoUrl` param', 'items' => array(), 'filename' => null)),
                array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
                $context->routeSuffix, $apiBasePath
            );
            return;
        }

        $url = str_replace('/site.json', '', (string) $body['repoUrl']);
        $url = rtrim($url, '/');

        // Replace iam. with oer. in hostname
        $parsed = @parse_url($url);
        if (!$parsed || !isset($parsed['host'])) {
            SiteRouteUtils::sendFormattedResponse(
                array('status' => 400, 'data' => array('error' => 'Invalid repoUrl', 'items' => array(), 'filename' => null)),
                array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
                $context->routeSuffix, $apiBasePath
            );
            return;
        }

        $host = str_replace('iam.', 'oer.', $parsed['host']);
        $scheme = isset($parsed['scheme']) ? $parsed['scheme'] : 'https';
        $path   = isset($parsed['path'])   ? $parsed['path']   : '';
        $base   = $scheme . '://' . $host . $path;

        if ($client === null) {
            $client = new \GuzzleHttp\Client(['timeout' => 30, 'connect_timeout' => 10]);
        }
        $siteJson   = null;
        try {
            $response = SsrfGuard::safeGuzzleRequest($client, 'GET', $base . '/site.json');
            $siteJson = json_decode((string) $response->getBody(), true);
        } catch (\Exception $e) {
            SiteRouteUtils::sendFormattedResponse(
                array('status' => 400, 'data' => array('error' => 'Unable to fetch site.json: ' . HAXCMSClientErrorMessage::detail($e), 'items' => array(), 'filename' => null)),
                array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
                $context->routeSuffix, $apiBasePath
            );
            return;
        }

        if (!$siteJson || !isset($siteJson['items']) || !is_array($siteJson['items'])) {
            SiteRouteUtils::sendFormattedResponse(
                array('status' => 400, 'data' => array('error' => 'Invalid site.json structure', 'items' => array(), 'filename' => null)),
                array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
                $context->routeSuffix, $apiBasePath
            );
            return;
        }

        $downloads  = array();
        // Security (SEC-SSRF): files staged below are handed to createSite in
        // a later request (which removes them once ingested). If this import
        // fails part-way, remove what was staged instead of leaking it.
        try {
            $siteFiles  = array();
            // theme/ left the site boilerplate (haxtheweb/issues#3337) and is not a
            // createSite siteFiles target; only the custom build carries over.
            $siteFileKeys = array('custom/build/custom.es6.js');
            $boilerplateEs6 = '// custom comment script here';

            // the site's file records, so a page that lists files by id (as
            // pages saved since haxtheweb/issues#3043 do) brings them too
            $fileIndex = HAXCMSSiteZip::fileIndexOf(haxcmsImportFetchJson($client, $base . '/files/files.json'));
            // Security (SEC-DOS): an address import brings no more than a
            // site zip may hold: the same total bytes (pages and files
            // together) and the same number of entries, so a site.json can't
            // make this server download without end. Over either limit the
            // import stops, removes what it staged and answers an error, as
            // an oversized zip does.
            $budgetBytes = 0;
            $budgetEntries = 0;
            $overBudget = function ($size) use (&$budgetBytes, &$budgetEntries) {
                $budgetBytes += $size;
                $budgetEntries += 1;
                return $budgetBytes > HAXCMSSiteZip::$importMaxBytes
                    || $budgetEntries > HAXCMSSiteZip::$importMaxEntries;
            };

            foreach ($siteJson['items'] as &$item) {
                if (!is_array($item)) {
                    continue;
                }
                if (isset($item['slug'])) {
                    // Security (SEC-PATH): sanitize remote-sourced slug.
                    $item['slug'] = SiteRouteUtils::cleanSlug((string) $item['slug']);
                }
                if (isset($item['location']) && $item['location'] !== '') {
                    try {
                        $resp = SsrfGuard::safeGuzzleRequest($client, 'GET', $base . '/' . $item['location']);
                        $item['contents'] = (string) $resp->getBody();
                    } catch (\Exception $e) {
                        $item['contents'] = '';
                    }
                    if ($overBudget(strlen($item['contents']))) {
                        throw new HAXCMSImportTooLarge();
                    }
                }
                // the same files a site zip brings: what the page lists, the
                // files/ paths its HTML names and its banner image
                $contents = isset($item['contents']) ? $item['contents'] : '';
                foreach (HAXCMSSiteZip::pageFilePaths($item, $contents, $fileIndex) as $filePath) {
                    if (isset($downloads[$filePath])) {
                        continue;
                    }
                    $stagedPath = haxcms_import_stage_remote_file($client, $base . '/' . $filePath, $filePath);
                    if ($stagedPath !== false) {
                        $downloads[$filePath] = $stagedPath;
                        if ($overBudget((int) @filesize($stagedPath))) {
                            throw new HAXCMSImportTooLarge();
                        }
                    }
                }
            }
            unset($item);

            foreach ($siteFileKeys as $filePath) {
                try {
                    $resp = SsrfGuard::safeGuzzleRequest($client, 'GET', $base . '/' . $filePath);
                    $text = trim((string) $resp->getBody());
                    if ($text !== '') {
                        // the untouched boilerplate custom build carries nothing over
                        if ($text === $boilerplateEs6) { continue; }
                        $siteFiles[$filePath] = $base . '/' . $filePath;
                    }
                } catch (\Exception $e) {}
            }

            // the site's own theme's settings form and its defaults, and the
            // values the site published for it, so the new site keeps its
            // settings (as a site zip does); createSite fetches the form
            // through its siteFiles checks
            $config = null;
            $formPaths = HAXCMSSiteZip::themeFormPaths($siteJson);
            foreach ($formPaths as $formPath) {
                $doc = haxcmsImportFetchJson($client, $base . '/' . $formPath);
                if (is_array($doc) && !array_is_list($doc)) {
                    $siteFiles[$formPath] = $base . '/' . $formPath;
                }
            }
            if (count($formPaths) > 0 && isset($siteFiles[$formPaths[0]])) {
                $element = $siteJson['metadata']['theme']['element'];
                $doc = array('form' => $formPaths[0]);
                $published = haxcmsImportFetchJson($client, $base . '/_config/themes/' . $element . '.json');
                if (is_array($published) && isset($published['values']) && is_array($published['values'])
                    && ($published['values'] === array() || !array_is_list($published['values']))) {
                    $doc['values'] = $published['values'];
                }
                $config = array('themeSettings' => array($element => $doc));
            }

            // old addresses the site published redirects for
            // (haxtheweb/issues#3580); a live HAXcms server doesn't serve the
            // file, so there are none from there
            $siteJson['items'] = SiteRedirects::carry(
                $siteJson['items'],
                haxcmsImportFetchJson($client, $base . '/_config/settings/redirects.json')
            );

            $filename = (isset($siteJson['metadata']['site']['name']) && $siteJson['metadata']['site']['name'] !== '')
                ? $siteJson['metadata']['site']['name']
                : basename($path);
        } catch (HAXCMSImportTooLarge $e) {
            haxcms_import_unlink_staged_files(array_values($downloads));
            // REQUEST_TOO_LARGE in the API message catalog
            SiteRouteUtils::sendFormattedResponse(
                array('status' => 400, 'data' => array('error' => 'File too large or too many files', 'items' => array(), 'filename' => null)),
                array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
                $context->routeSuffix, $apiBasePath
            );
            return;
        } catch (\Throwable $e) {
            haxcms_import_unlink_staged_files(array_values($downloads));
            SiteRouteUtils::sendFormattedResponse(
                array('status' => 500, 'data' => array('error' => 'Unable to import site', 'items' => array(), 'filename' => null)),
                array('statusCode' => 500, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
                $context->routeSuffix, $apiBasePath
            );
            return;
        }

        SiteRouteUtils::sendFormattedResponse(
            array('status' => 200, 'data' => array(
                'items'     => $siteJson['items'],
                'filename'  => $filename,
                'files'     => $downloads,
                'siteFiles' => $siteFiles,
                'config'    => $config,
                'site'      => array(
                    'title'       => isset($siteJson['title']) && is_string($siteJson['title']) ? $siteJson['title'] : '',
                    'description' => isset($siteJson['description']) && is_string($siteJson['description']) ? $siteJson['description'] : '',
                    'theme'       => isset($siteJson['metadata']['theme']['element']) && is_string($siteJson['metadata']['theme']['element'])
                        ? $siteJson['metadata']['theme']['element']
                        : null,
                ),
            )),
            array('statusCode' => 200, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
            $context->routeSuffix, $apiBasePath
        );
    }
}

if (!class_exists('HAXCMSImportTooLarge')) {
    /** An address import went past what a site zip may hold. */
    class HAXCMSImportTooLarge extends \Exception {}
}

if (!function_exists('haxcmsImportFetchJson')) {
    /**
     * A JSON document at a URL, decoded as arrays, or null (not there, not
     * JSON, over 2 MB). Parity: haxcms-nodejs convertHaxcmsToSite fetchJson.
     */
    function haxcmsImportFetchJson($client, $url)
    {
        try {
            $response = SsrfGuard::safeGuzzleRequest($client, 'GET', $url);
            $text = (string) $response->getBody();
            if (strlen($text) > 2 * 1024 * 1024) {
                return null;
            }
            $doc = json_decode($text, true);
            return is_array($doc) ? $doc : null;
        } catch (\Exception $e) {
            return null;
        }
    }
}

if (!function_exists('haxcmsImportUploadedFile')) {
    // the first uploaded file of the request (any field name, like
    // haxcms-nodejs's req.files[0]), or null
    function haxcmsImportUploadedFile()
    {
        foreach ($_FILES as $file) {
            if (isset($file['tmp_name']) && is_string($file['tmp_name'])
                && $file['tmp_name'] !== '' && (!isset($file['error']) || $file['error'] === UPLOAD_ERR_OK)) {
                return $file;
            }
        }
        return null;
    }
}

if (!function_exists('haxcmsImportConvertHaxcmsZipToSite')) {
    /**
     * The same import from an uploaded HAXcms site zip. Returns the URL
     * import's shape plus `site` (title, description, theme); the site's
     * custom build comes back in siteFiles as a staged file, which createSite
     * writes only while site zip import is on. The site config kept in the
     * zip's _config (config: regions, templates, the active theme's settings,
     * shaped like a Kit's build.config), its lineage and the plugins it had on
     * (plugins: ids) come back too, null
     * when the zip has none, for the caller to pass to createSite.
     * Parity: haxcms-nodejs convertHaxcmsZipToSite.
     */
    function haxcmsImportConvertHaxcmsZipToSite($context, $file)
    {
        $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/system/api';
        // off unless the operator turns it on (HAXCMSSiteZip::enabled)
        if (!HAXCMSSiteZip::enabled()) {
            SiteRouteUtils::sendFormattedResponse(
                array('status' => 403, 'data' => array('error' => 'site-zip-import is disabled', 'reason' => 'DISABLED', 'items' => array(), 'filename' => null)),
                array('statusCode' => 403, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
                $context->routeSuffix, $apiBasePath
            );
            return;
        }
        // Security (SEC-DOS): the conversion upload cap applies before the zip is read
        $maxBytes = HAXCMSSiteZip::maxUploadBytes();
        $size = @filesize($file['tmp_name']);
        if ($size !== false && $size > $maxBytes) {
            SiteRouteUtils::sendFormattedResponse(
                array('status' => 400, 'data' => array('error' => 'File exceeds the maximum upload size of ' . round($maxBytes / (1024 * 1024)) . ' MB', 'reason' => 'ZIP_BUDGET', 'items' => array(), 'filename' => null)),
                array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
                $context->routeSuffix, $apiBasePath
            );
            return;
        }
        try {
            $read = HAXCMSSiteZip::read($file['tmp_name']);
        } catch (HAXCMSSiteZipException $e) {
            SiteRouteUtils::sendFormattedResponse(
                array('status' => 400, 'data' => array('error' => $e->getMessage(), 'reason' => $e->reason, 'items' => array(), 'filename' => null)),
                array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
                $context->routeSuffix, $apiBasePath
            );
            return;
        } catch (\Throwable $e) {
            SiteRouteUtils::sendFormattedResponse(
                array('status' => 400, 'data' => array('error' => 'Uploaded file is not a valid .zip file.', 'reason' => 'NOT_A_ZIP', 'items' => array(), 'filename' => null)),
                array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
                $context->routeSuffix, $apiBasePath
            );
            return;
        }
        SiteRouteUtils::sendFormattedResponse(
            array('status' => 200, 'data' => array(
                'items'     => $read['items'],
                'filename'  => $read['filename'],
                'files'     => (object) $read['files'],
                'siteFiles' => (object) $read['siteFiles'],
                'site'      => $read['site'],
                'config'    => $read['config'],
                'lineage'   => $read['lineage'],
                'plugins'   => $read['plugins'],
            )),
            array('statusCode' => 200, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
            $context->routeSuffix, $apiBasePath
        );
    }
}
