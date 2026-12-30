<?php
/**
 * Read an uploaded HAXcms site zip (haxtheweb/issues#3405).
 *
 * A HAXcms site zip is what Download site gives: site.json (JSON Outline
 * Schema) with pages/, files/ and maybe custom/ beside it, either at the top
 * of the zip or inside one folder. Reading one gives the same result as
 * importing the site from its address (convertHaxcmsToSite): items with their
 * page contents, files staged under the bulk-import root, and a filename.
 *
 * Security (SEC-UPLOAD, SEC-DOS, SEC-PATH): the zip is measured under
 * BoundedZip's limits before anything reads it; only entries under the folder
 * that holds site.json are read; a path named by site.json is used only when
 * it stays inside that folder (no "..", no absolute path, no scheme). Nothing
 * is written but the staged copies, which createSite takes through its own
 * checks.
 *
 * Parity: haxcms-nodejs src/lib/siteZip.js (same results, same reasons).
 */
include_once dirname(__FILE__) . '/BoundedZip.php';
include_once dirname(__FILE__) . '/stageRemoteFile.php';
include_once dirname(__FILE__) . '/FileContentScanner.php';
include_once dirname(__FILE__) . '/ThemeSettingsForm.php';
include_once dirname(__FILE__) . '/SiteRedirects.php';

class HAXCMSSiteZipException extends \Exception
{
    /** @var string NOT_A_ZIP, INVALID_SITE or ZIP_BUDGET */
    public $reason;

    public function __construct($message, $codeName)
    {
        parent::__construct($message);
        $this->reason = $codeName;
    }
}

class HAXCMSSiteZip
{
    const MAX_SITE_ITEMS = 5000;
    const CUSTOM_BUILD = 'custom/build/custom.es6.js';
    const BOILERPLATE_CUSTOM_ES6 = '// custom comment script here';
    const DEFAULT_CONVERSION_MAX_UPLOAD_MB = 50;
    const MAX_CONVERSION_MAX_UPLOAD_MB = 1024;
    // a theme element as a machine name (ConfigStorage's rule)
    const THEME_ELEMENT = '/^[a-z][a-z0-9]*(-[a-z0-9]+)*$/';

    /**
     * What an address import may bring in all: a site zip's limits (pages
     * and files together). Public so tests can lower them. Parity:
     * haxcms-nodejs convertHaxcmsToSite importLimits.
     */
    public static $importMaxBytes = BoundedZip::MAX_TOTAL_BYTES;
    public static $importMaxEntries = BoundedZip::MAX_ENTRIES;

    /**
     * A site zip can carry custom/build/custom.es6.js: the site's own
     * JavaScript, which runs for everyone who opens the site and for its
     * editors on this origin. So importing a site from a zip is off unless
     * the operator turns it on: config security.siteZipImport = true, or the
     * environment variable HAXCMS_SITE_ZIP_IMPORT=true. haxcms-browser turns
     * it on, because there HAXcms runs in the person's own tab.
     * @return bool
     */
    public static function enabled()
    {
        if (getenv('HAXCMS_SITE_ZIP_IMPORT') === 'true') {
            return true;
        }
        global $HAXCMS;
        return isset($HAXCMS) && is_object($HAXCMS)
            && isset($HAXCMS->config) && is_object($HAXCMS->config)
            && isset($HAXCMS->config->security) && is_object($HAXCMS->config->security)
            && isset($HAXCMS->config->security->siteZipImport)
            && $HAXCMS->config->security->siteZipImport === true;
    }

    /**
     * Security (SEC-UPLOAD): true when a build.siteFiles path is the site's
     * own JavaScript (a .js file under custom/). createSite writes one only
     * while enabled() is true, whether it comes staged from a site zip or
     * from a URL, so the address import cannot bring in what the zip import
     * refuses. Parity: haxcms-nodejs createSite.js isSiteScriptPath.
     * @param mixed $normalizedPath
     * @return bool
     */
    public static function isSiteScript($normalizedPath)
    {
        return is_string($normalizedPath) && preg_match('/\.js$/i', $normalizedPath) === 1;
    }

    /**
     * The conversion upload cap in bytes (haxcms-nodejs
     * getConversionUploadMaxBytes): config security.conversionMaxUploadMb or
     * HAXCMS_CONVERSION_MAX_UPLOAD_MB, default 50 MB, at most 1024 MB.
     * @return int
     */
    public static function maxUploadBytes()
    {
        $mb = self::DEFAULT_CONVERSION_MAX_UPLOAD_MB;
        $candidate = null;
        global $HAXCMS;
        if (isset($HAXCMS) && is_object($HAXCMS) && isset($HAXCMS->config) && is_object($HAXCMS->config)
            && isset($HAXCMS->config->security) && is_object($HAXCMS->config->security)
            && isset($HAXCMS->config->security->conversionMaxUploadMb)) {
            $candidate = $HAXCMS->config->security->conversionMaxUploadMb;
        }
        $env = getenv('HAXCMS_CONVERSION_MAX_UPLOAD_MB');
        if (is_string($env) && trim($env) !== '') {
            $candidate = trim($env);
        }
        if ($candidate !== null && is_numeric($candidate) && (float) $candidate > 0) {
            $mb = min((float) $candidate, self::MAX_CONVERSION_MAX_UPLOAD_MB);
        }
        return (int) floor($mb * 1024 * 1024);
    }

    private static function optional($value, $type)
    {
        if ($value === null) {
            return true;
        }
        if ($type === 'string') {
            return is_string($value);
        }
        return is_int($value) || is_float($value);
    }

    private static function isPlainObject($value)
    {
        return is_array($value) && ($value === array() || array_keys($value) !== range(0, count($value) - 1));
    }

    /**
     * True when site.json is a HAXcms site outline: a list of pages, each
     * with a safe unique id, its HTML under pages/, and any files it names
     * under files/. Anything else is refused whole, before a page or file is
     * read. Parity: haxcms-nodejs isSiteOutline.
     * @param mixed $site decoded site.json (associative arrays)
     * @return bool
     */
    public static function isSiteOutline($site)
    {
        if (!self::isPlainObject($site) || !isset($site['items']) || !is_array($site['items'])
            || count($site['items']) === 0 || count($site['items']) > self::MAX_SITE_ITEMS
            || !self::optional(isset($site['title']) ? $site['title'] : null, 'string')
            || !self::optional(isset($site['description']) ? $site['description'] : null, 'string')
            || (isset($site['metadata']) && !self::isPlainObject($site['metadata']))) {
            return false;
        }
        $ids = array();
        foreach ($site['items'] as $item) {
            if (!self::isPlainObject($item) || !isset($item['id']) || !is_string($item['id'])) {
                return false;
            }
            if (!preg_match('/^[A-Za-z0-9_.:\-]{1,255}$/', $item['id']) || isset($ids[$item['id']])) {
                return false;
            }
            $ids[$item['id']] = true;
            $location = self::siteRelativePath(isset($item['location']) ? $item['location'] : null);
            if (!preg_match('/^pages\/.+\.html$/', $location)) {
                return false;
            }
            foreach (array('title' => 'string', 'slug' => 'string', 'parent' => 'string', 'indent' => 'number', 'order' => 'number') as $key => $type) {
                if (array_key_exists($key, $item) && !self::optional($item[$key], $type)) {
                    return false;
                }
            }
            if (array_key_exists('metadata', $item) && !self::isPlainObject($item['metadata'])) {
                return false;
            }
            if (isset($item['metadata']) && array_key_exists('files', $item['metadata'])) {
                $files = $item['metadata']['files'];
                if (!is_array($files)) {
                    return false;
                }
                foreach ($files as $file) {
                    // a { url } under files/, or the id of a files/files.json
                    // record, which is how a page saved since
                    // haxtheweb/issues#3043 lists them
                    if (self::isFileId($file)) {
                        continue;
                    }
                    if (!self::isPlainObject($file) || !isset($file['url'])
                        || !preg_match('/^files\/./', self::siteRelativePath($file['url']))) {
                        return false;
                    }
                }
            }
        }
        return true;
    }

    /**
     * The id of a files/files.json record, as a saved page lists its files.
     * @param mixed $value
     * @return bool
     */
    private static function isFileId($value)
    {
        return is_string($value) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,127}$/', $value) === 1;
    }

    /**
     * files/files.json: the site's file records, as id => files/ path.
     * @param callable $read
     * @return array
     */
    private static function readFileIndex($read)
    {
        $bytes = $read('files/files.json');
        if ($bytes === null) {
            return array();
        }
        return self::fileIndexOf(json_decode($bytes, true));
    }

    /**
     * The id => files/ path map from a files/files.json document.
     * @param mixed $doc
     * @return array
     */
    public static function fileIndexOf($doc)
    {
        $index = array();
        $records = is_array($doc) && isset($doc['data']['files']) && is_array($doc['data']['files'])
            ? $doc['data']['files']
            : array();
        foreach ($records as $record) {
            if (!is_array($record) || !isset($record['uuid']) || !self::isFileId($record['uuid'])) {
                continue;
            }
            $filePath = self::siteRelativePath(isset($record['path']) ? $record['path'] : '');
            if (preg_match('/^files\/./', $filePath)) {
                $index[$record['uuid']] = $filePath;
            }
        }
        return $index;
    }

    /**
     * The files/ paths a page uses: what it lists, what its HTML names and
     * its banner image.
     * @param array $item
     * @param string $contents the page HTML
     * @param array $fileIndex id => files/ path
     * @return string[]
     */
    public static function pageFilePaths($item, $contents, $fileIndex)
    {
        $found = array();
        $add = function ($value) use (&$found) {
            $filePath = HAXCMSSiteZip::siteRelativePath($value);
            if (preg_match('/^files\/./', $filePath) && $filePath !== 'files/files.json') {
                $found[$filePath] = true;
            }
        };
        $metadata = isset($item['metadata']) && is_array($item['metadata']) ? $item['metadata'] : array();
        if (isset($metadata['files']) && is_array($metadata['files'])) {
            foreach ($metadata['files'] as $file) {
                if (is_string($file)) {
                    if (isset($fileIndex[$file])) {
                        $found[$fileIndex[$file]] = true;
                    }
                } elseif (is_array($file) && isset($file['url']) && is_string($file['url'])) {
                    $add($file['url']);
                }
            }
        }
        foreach (FileContentScanner::extractFileReferences($contents) as $reference) {
            $add($reference);
        }
        if (isset($metadata['image']) && is_string($metadata['image'])) {
            $add($metadata['image']);
        }
        return array_keys($found);
    }

    /**
     * A site's own theme's settings form and its defaults beside it, as site
     * paths under custom/ (where createSite writes siteFiles), or [].
     * @param array $siteJson
     * @return string[]
     */
    public static function themeFormPaths($siteJson)
    {
        $theme = isset($siteJson['metadata']['theme']) && is_array($siteJson['metadata']['theme'])
            ? $siteJson['metadata']['theme']
            : null;
        if (
            !is_array($theme) ||
            !isset($theme['element']) || !is_string($theme['element']) ||
            // the element names config documents and, in an address import,
            // the address its saved values are read from: a machine name
            // only, so a crafted name can't steer that fetch
            preg_match(self::THEME_ELEMENT, $theme['element']) !== 1 ||
            !isset($theme['path']) || !is_string($theme['path']) ||
            strpos($theme['path'], '@') === 0
        ) {
            return array();
        }
        $location = ThemeSettingsForm::formLocation(null, $theme);
        if ($location === null || strpos($location['file'], 'custom/') !== 0) {
            return array();
        }
        return array(
            $location['file'],
            dirname($location['file']) . '/settings.defaults.json',
        );
    }

    /**
     * A relative path from site.json that stays inside the site folder, or ''.
     * @param mixed $value
     * @return string
     */
    public static function siteRelativePath($value)
    {
        if (!is_string($value) || $value === '' || strlen($value) > 1024) {
            return '';
        }
        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $value) || strpos($value, '\\') !== false) {
            return '';
        }
        $cleaned = explode('#', explode('?', $value)[0])[0];
        $cleaned = preg_replace('/^\.\//', '', $cleaned);
        if ($cleaned === '' || $cleaned[0] === '/') {
            return '';
        }
        $parts = array();
        foreach (explode('/', $cleaned) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if (count($parts) === 0) {
                    return '';
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        return implode('/', $parts);
    }

    /**
     * The folder in the zip that holds site.json: '' at the top, 'name/' one
     * folder down, or null when there is none.
     * @param \ZipArchive $zip
     * @return string|null
     */
    private static function siteRoot($zip)
    {
        if ($zip->locateName('site.json') !== false) {
            return '';
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $parts = explode('/', (string) $name);
            if (count($parts) === 2 && $parts[1] === 'site.json' && $parts[0] !== '') {
                return $parts[0] . '/';
            }
        }
        return null;
    }

    /**
     * The site config a downloaded site keeps in its public _config travels
     * with the zip (json-outline-schema ENTITIES.md, "Importing a site zip
     * carries its site config"): the site-scope region and template records,
     * the active theme's settings, the lineage and the list of plugins the
     * site had on (ids only, offered to the person; nothing here turns one
     * on). Only these files are read,
     * each name checked against its storage's own pattern; they are copied
     * into a fresh folder and read back through the same storage classes a
     * site uses, so the result is exactly what saving that site as a Kit
     * would carry. Nothing from the zip is written into a site here:
     * createSite saves it through the entity layer, checked like any save.
     * Parity: haxcms-nodejs siteZip.js readSiteConfig.
     */
    const CONFIG_FILE = '/^_config\/(?:entities\/(?:regions|templates)\.json|(?:regions|templates)\/[A-Za-z0-9][A-Za-z0-9_-]{0,127}\.html|themes\/[a-z][a-z0-9]*(?:-[a-z0-9]+)*\.json|plugins\/enabled\.json|lineage\.json)$/';

    private static function removeTree($dir)
    {
        if (!is_dir($dir) || is_link($dir)) {
            if (is_file($dir) || is_link($dir)) {
                @unlink($dir);
            }
            return;
        }
        foreach (scandir($dir) as $name) {
            if ($name !== '.' && $name !== '..') {
                self::removeTree($dir . '/' . $name);
            }
        }
        @rmdir($dir);
    }

    /**
     * @param \ZipArchive $zip
     * @param string $root
     * @param array $siteJson
     * @return array{config: array|null, lineage: array|null, plugins: array|null}
     */
    private static function readSiteConfig($zip, $root, $siteJson)
    {
        $names = array();
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = (string) $zip->getNameIndex($i);
            if ($entry === '' || substr($entry, -1) === '/' || strpos($entry, $root) !== 0) {
                continue;
            }
            $relative = substr($entry, strlen($root));
            if (preg_match(self::CONFIG_FILE, $relative) === 1) {
                $names[] = $relative;
            }
        }
        if (count($names) === 0) {
            return array('config' => null, 'lineage' => null, 'plugins' => null);
        }
        include_once dirname(__FILE__) . '/KitPlugins.php';
        include_once dirname(__FILE__) . '/KitConfig.php';
        include_once dirname(__FILE__) . '/HAXCMSLineage.php';
        $stagingRoot = haxcms_import_get_staging_root();
        if (!is_dir($stagingRoot)) {
            @mkdir($stagingRoot, 0700, true);
        }
        $folder = $stagingRoot . '/site-config-' . bin2hex(random_bytes(8));
        if (!@mkdir($folder, 0700)) {
            return array('config' => null, 'lineage' => null, 'plugins' => null);
        }
        try {
            foreach ($names as $name) {
                $target = $folder . '/' . $name;
                if (!is_dir(dirname($target))) {
                    mkdir(dirname($target), 0700, true);
                }
                $bytes = $zip->getFromName($root . $name);
                file_put_contents($target, $bytes === false ? '' : $bytes);
            }
            $manifest = new stdClass();
            $manifest->id = isset($siteJson['id']) && is_string($siteJson['id']) ? $siteJson['id'] : '';
            $manifest->metadata = json_decode(json_encode(isset($siteJson['metadata']) ? $siteJson['metadata'] : new stdClass()));
            $manifest->items = array();
            $site = new stdClass();
            $site->siteDirectory = $folder;
            $site->manifest = $manifest;
            try {
                $config = KitConfig::collect($site, array());
            } catch (\Throwable $e) {
                $config = null;
            }
            $entries = HAXCMSLineage::entriesOf($site);
            return array(
                'config' => $config,
                'plugins' => KitPlugins::importedPlugins($site),
                'lineage' => count($entries) > 0 && HAXCMSLineage::lineageProblem($entries) === null ? $entries : null,
            );
        } finally {
            self::removeTree($folder);
        }
    }

    /**
     * @param string $path the uploaded file
     * @return array{items: array, files: array, siteFiles: array, filename: string, site: array, config: array|null, lineage: array|null, plugins: array|null}
     * @throws HAXCMSSiteZipException
     */
    public static function read($path)
    {
        if (!is_string($path) || $path === '' || !BoundedZip::hasZipSignature($path)) {
            throw new HAXCMSSiteZipException('Uploaded file is not a valid .zip file.', 'NOT_A_ZIP');
        }
        try {
            BoundedZip::assertWithinLimits($path, 'zip');
        } catch (BoundedZipException $e) {
            throw new HAXCMSSiteZipException(
                $e->getMessage(),
                $e->reason === 'ZIP_BUDGET' ? 'ZIP_BUDGET' : 'NOT_A_ZIP'
            );
        }
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new HAXCMSSiteZipException('Uploaded file is not a valid .zip file.', 'NOT_A_ZIP');
        }
        $files = array();
        $siteFiles = array();
        try {
            $root = self::siteRoot($zip);
            if ($root === null) {
                throw new HAXCMSSiteZipException('Invalid site.json structure', 'INVALID_SITE');
            }
            $siteJson = json_decode((string) $zip->getFromName($root . 'site.json'), true);
            if (!self::isSiteOutline($siteJson)) {
                throw new HAXCMSSiteZipException('Invalid site.json structure', 'INVALID_SITE');
            }
            $read = function ($relative) use ($zip, $root) {
                $safe = HAXCMSSiteZip::siteRelativePath($relative);
                if ($safe === '') {
                    return null;
                }
                $data = $zip->getFromName($root . $safe);
                return $data === false ? null : $data;
            };
            $fileIndex = self::readFileIndex($read);
            foreach ($siteJson['items'] as $i => $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (isset($item['location']) && $item['location'] !== '') {
                    $page = $read($item['location']);
                    $siteJson['items'][$i]['contents'] = $page === null ? '' : $page;
                }
                // what the page uses from files/: the files it lists (a
                // { url }, or the id of a files/files.json record, as pages
                // saved since haxtheweb/issues#3043 list them), the files/
                // paths its HTML names and its banner image, so a page that
                // lists nothing still brings what it shows
                $contents = isset($siteJson['items'][$i]['contents']) ? $siteJson['items'][$i]['contents'] : '';
                foreach (self::pageFilePaths($item, $contents, $fileIndex) as $filePath) {
                    if (isset($files[$filePath])) {
                        continue;
                    }
                    $bytes = $read($filePath);
                    if ($bytes === null) {
                        continue;
                    }
                    $staged = haxcms_import_stage_bytes($bytes, $filePath);
                    if ($staged !== false) {
                        $files[$filePath] = $staged;
                    }
                }
            }
            // the site's own code (a custom theme): carried as a staged file
            // that createSite writes to custom/build/custom.es6.js
            $code = $zip->getFromName($root . self::CUSTOM_BUILD);
            if (is_string($code)) {
                $text = trim($code);
                if ($text !== '' && $text !== self::BOILERPLATE_CUSTOM_ES6) {
                    $staged = haxcms_import_stage_bytes($code, 'custom.es6.js');
                    if ($staged !== false) {
                        $siteFiles[self::CUSTOM_BUILD] = $staged;
                    }
                }
            }
            // the site's own theme's settings form and its defaults (Theme
            // settings, haxtheweb/issues#3467), so the site keeps its
            // settings and the form to change them; createSite writes them
            // through the same siteFiles checks
            $formPaths = self::themeFormPaths($siteJson);
            foreach ($formPaths as $formPath) {
                $bytes = $read($formPath);
                if ($bytes === null) {
                    continue;
                }
                $staged = haxcms_import_stage_bytes($bytes, $formPath);
                if ($staged !== false) {
                    $siteFiles[$formPath] = $staged;
                }
            }
            $redirects = $zip->getFromName($root . '_config/settings/redirects.json');
            $siteJson['items'] = SiteRedirects::carry(
                $siteJson['items'],
                is_string($redirects) ? json_decode($redirects, true) : null
            );
            $carried = self::readSiteConfig($zip, $root, $siteJson);
            if (count($formPaths) > 0 && isset($siteFiles[$formPaths[0]])) {
                // which file is the form: the new site's theme names it once
                // written
                $element = $siteJson['metadata']['theme']['element'];
                $config = is_array($carried['config']) ? $carried['config'] : array();
                $settings = isset($config['themeSettings']) && is_array($config['themeSettings'])
                    ? $config['themeSettings']
                    : array();
                $doc = isset($settings[$element]) && is_array($settings[$element]) ? $settings[$element] : array();
                $doc['form'] = $formPaths[0];
                $settings[$element] = $doc;
                $config['themeSettings'] = $settings;
                $carried['config'] = $config;
            }
        } catch (\Throwable $e) {
            haxcms_import_unlink_staged_files(array_values($files));
            haxcms_import_unlink_staged_files(array_values($siteFiles));
            throw $e;
        } finally {
            $zip->close();
        }

        $metadata = isset($siteJson['metadata']) && is_array($siteJson['metadata']) ? $siteJson['metadata'] : array();
        $siteMeta = isset($metadata['site']) && is_array($metadata['site']) ? $metadata['site'] : array();
        $theme = (isset($metadata['theme']) && is_array($metadata['theme'])
            && isset($metadata['theme']['element']) && is_string($metadata['theme']['element']))
            ? $metadata['theme']['element']
            : null;
        $title = isset($siteJson['title']) && is_string($siteJson['title']) ? $siteJson['title'] : '';
        if (isset($siteMeta['name']) && is_string($siteMeta['name']) && $siteMeta['name'] !== '') {
            $filename = $siteMeta['name'];
        } elseif ($title !== '') {
            $filename = $title;
        } else {
            $filename = rtrim($root, '/') !== '' ? rtrim($root, '/') : 'imported-site';
        }
        return array(
            'items'    => $siteJson['items'],
            'files'    => $files,
            'siteFiles' => $siteFiles,
            'filename' => $filename,
            'config'   => $carried['config'],
            'lineage'  => $carried['lineage'],
            'plugins'  => $carried['plugins'],
            'site'     => array(
                'title'       => $title,
                'description' => isset($siteJson['description']) && is_string($siteJson['description']) ? $siteJson['description'] : '',
                'theme'       => $theme,
            ),
        );
    }
}
