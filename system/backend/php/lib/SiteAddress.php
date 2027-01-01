<?php
include_once dirname(__FILE__) . '/SingleSite.php';
/**
 * A site's address (haxtheweb/issues#3548): changing the folder and machine
 * name a live site is served from, and what the old address answers after.
 * Kept the same in haxcms-nodejs (src/lib/siteAddress.js).
 *
 * Invariants:
 * - a new name is always the machine name createSite would give it, so
 *   loadSite can find the folder again; the caller is told the cleaned name.
 *   A name with no letter or digit, one in RESERVED_NAMES or longer than
 *   MAX_NAME_LENGTH, and one a folder already has are refused;
 * - a rename is all or nothing: whatever fails, the folder goes back to its
 *   old name with the files the rename rewrites as they were;
 * - in site.json only metadata.site.name changes. Page content is never
 *   rewritten, even where it holds the old address;
 * - a site that is a link to someone else's folder cannot be renamed: only
 *   the folder's owner can;
 * - the site's private data follows it: the new folder is recorded as its
 *   owner before the old name can be used by another site;
 * - renaming is off on a managed host (HAXiam) unless its config says
 *   "siteRename": true, and off anywhere with "siteRename": false. A server
 *   that serves one site has no address to change;
 * - an old address redirects only while no site has that name, and only to a
 *   site that exists. The target is a relative path built from a stored
 *   machine name, so it can never leave this host.
 */
include_once dirname(__FILE__) . '/ConfigStorage.php';
include_once dirname(__FILE__) . '/StorageResolver.php';
include_once dirname(__FILE__) . '/SiteWriteLock.php';
include_once dirname(__FILE__) . '/SystemConfigStore.php';
include_once dirname(__FILE__) . '/HAXCMSPublishing.php';
include_once dirname(__FILE__) . '/HAXCMSCoreLog.php';

class SiteAddressException extends RuntimeException
{
    const MESSAGES = array(
        'invalid' => 'A site address needs at least one letter or number',
        'too-long' => 'A site address can be at most 100 characters',
        'reserved' => 'That address is reserved by HAXcms',
        'same' => "That is already this site's address",
        'taken' => 'A site already has that address',
        'not-owner' => 'Only the owner of this site can change its address',
        'disabled' => "Changing a site's address is turned off on this server",
        'busy' => 'This site is busy saving another change; try again',
        'failed' => 'The address could not be changed. The site is where it was',
    );
    const STATUS = array('taken' => 409, 'not-owner' => 403, 'disabled' => 403, 'busy' => 503, 'failed' => 500);

    public $problem;
    public $status;

    public function __construct($problem)
    {
        parent::__construct(self::messageFor($problem));
        $this->problem = $problem;
        $this->status = isset(self::STATUS[$problem]) ? self::STATUS[$problem] : 400;
    }

    public static function messageFor($problem)
    {
        return isset(self::MESSAGES[$problem]) ? self::MESSAGES[$problem] : '';
    }
}

class SiteAddress
{
    const MAX_NAME_LENGTH = 100;
    // Folder names inside a site that the servers route by: a site with one
    // of these names would have its own pages answered as those files. The
    // rest are HAXcms's own folders next to or above the sites.
    const RESERVED_NAMES = array(
        'api', 'assets', 'build', 'custom', 'dist', 'files', 'node_modules',
        'pages', 'sites', 'system', 'theme', 'x',
    );
    const REDIRECTS_FILE = 'siteRedirects.json';
    const STORED_NAME = '/^[a-z0-9]+([-_][a-z0-9]+)*$/D';

    /** Whether sites on this server can be renamed at all. */
    public static function isRenameEnabled($haxcms)
    {
        // one site at the web root (Docker, or a site.json beside HAXcms)
        if (SingleSite::isOn($haxcms) || isset($GLOBALS['HAXcmsInDocker']) || is_file(HAXCMS_ROOT . '/site.json')) {
            return false;
        }
        $config = isset($haxcms->config) && is_object($haxcms->config) ? $haxcms->config : new stdClass();
        if (isset($config->siteRename) && is_bool($config->siteRename)) {
            return $config->siteRename;
        }
        $managed = isset($config->deploymentProfile) && strtolower((string) $config->deploymentProfile) === 'haxiam-managed';
        return empty($config->iam) && !$managed;
    }

    /** The machine name a typed name becomes; "" when nothing usable is left. */
    public static function cleanSiteName($haxcms, $rawName)
    {
        // a typed name is not URL encoded: "%" is one more character to replace
        $raw = is_string($rawName) ? str_replace('%', '-', $rawName) : '';
        return preg_match('/[a-z0-9]/i', $raw) === 1 ? $haxcms->generateMachineName($raw) : '';
    }

    // is_link too: a link whose target is gone still holds the name
    private static function nameIsTaken($sitesRoot, $name)
    {
        return file_exists($sitesRoot . '/' . $name) || is_link($sitesRoot . '/' . $name);
    }

    /** Why a cleaned name can't be used for the site in $currentName, or "". */
    public static function nameProblem($sitesRoot, $currentName, $name)
    {
        if ($name === '') {
            return 'invalid';
        }
        if (strlen($name) > self::MAX_NAME_LENGTH) {
            return 'too-long';
        }
        if (in_array($name, self::RESERVED_NAMES, true)) {
            return 'reserved';
        }
        if ($name === $currentName) {
            return 'same';
        }
        return self::nameIsTaken($sitesRoot, $name) ? 'taken' : '';
    }

    // a remote as it can be shown: no user name or password in it
    private static function shownRemote($url)
    {
        return preg_replace('#^([a-z][a-z0-9+.-]*://)[^/@]*@#i', '$1', trim((string) $url));
    }

    /**
     * What else points at this site's address and is not changed by a rename:
     * array of array('type' => domain | gitRemote | publishTarget, 'value').
     */
    public static function addressNotices($site)
    {
        $notices = array();
        $add = function ($type, $value) use (&$notices) {
            $value = is_string($value) ? trim($value) : '';
            $notice = array('type' => $type, 'value' => $value);
            if ($value !== '' && !in_array($notice, $notices, true)) {
                $notices[] = $notice;
            }
        };
        $meta = isset($site->manifest->metadata->site) ? $site->manifest->metadata->site : new stdClass();
        $add('domain', isset($meta->domain) ? $meta->domain : '');
        if (isset($meta->git->url) && is_string($meta->git->url)) {
            $add('gitRemote', self::shownRemote($meta->git->url));
        }
        $gitConfig = @file_get_contents($site->directory . '/' . $site->name . '/.git/config');
        foreach (explode("\n", is_string($gitConfig) ? $gitConfig : '') as $line) {
            $entry = trim($line);
            if (preg_match('/^url\s*=/', $entry) === 1) {
                $add('gitRemote', self::shownRemote(substr($entry, strpos($entry, '=') + 1)));
            }
        }
        try {
            $stored = HAXCMSPublishing::load($site);
            $rows = is_array($stored) && isset($stored['waypoints']) ? $stored['waypoints'] : array();
            foreach ($rows as $row) {
                if (isset($row['on']) && $row['on'] === true) {
                    $add('publishTarget', !empty($row['address']) ? $row['address'] : $row['waypoint']);
                }
            }
        } catch (Throwable $e) {
            // no readable publishing settings: nothing to list
        }
        return $notices;
    }

    /** What renaming this site to $rawName would do; changes nothing. */
    public static function checkRename($haxcms, $site, $rawName)
    {
        $newName = '';
        $problem = '';
        $valid = false;
        if (is_link($site->directory . '/' . $site->name)) {
            $problem = 'not-owner';
        } elseif (is_string($rawName) && $rawName !== '') {
            $newName = self::cleanSiteName($haxcms, $rawName);
            $problem = self::nameProblem($site->directory, $site->name, $newName);
            $valid = $problem === '';
        }
        return array(
            'name' => $site->name,
            'newName' => $newName,
            'valid' => $valid,
            'problem' => $problem,
            'message' => SiteAddressException::messageFor($problem),
            'notices' => self::addressNotices($site),
        );
    }

    private static function redirectsPath($haxcms)
    {
        return SystemConfigStore::systemConfigDirectory($haxcms) . '/settings/' . self::REDIRECTS_FILE;
    }

    /**
     * old name => current name; only entries whose target is a machine name.
     * A name of digits only comes back as an int key, as PHP arrays do.
     */
    public static function readRedirects($haxcms)
    {
        $file = self::redirectsPath($haxcms);
        $stored = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        $redirects = array();
        if (is_array($stored) && isset($stored['redirects']) && is_array($stored['redirects'])) {
            foreach ($stored['redirects'] as $from => $to) {
                if ((string) $from !== '' && is_string($to) && preg_match(self::STORED_NAME, $to) === 1) {
                    $redirects[$from] = $to;
                }
            }
        }
        return $redirects;
    }

    // Earlier addresses of the same site keep working in one hop, and the
    // name the site now has is no longer an old one.
    private static function recordRename($haxcms, $from, $to, $keepOld)
    {
        $before = self::readRedirects($haxcms);
        $redirects = $before;
        unset($redirects[$to]);
        foreach ($redirects as $old => $target) {
            if ($target === $from) {
                $redirects[$old] = $to;
            }
        }
        unset($redirects[$from]);
        if ($keepOld) {
            $redirects[$from] = $to;
        }
        if ($redirects === $before) {
            return;
        }
        ksort($redirects, SORT_STRING);
        // an object even when every name is a number
        $contents = json_encode(array('redirects' => (object) $redirects), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        ConfigStorage::writeFileAtomic(self::redirectsPath($haxcms), $contents . "\n");
    }

    /**
     * Where a request under an old site address goes, relative to that
     * request, or "" when it goes nowhere. $requestPath is the path below the
     * sites folder, as requested (still encoded): "/old-name/some/page"
     */
    public static function redirectFor($haxcms, $sitesRoot, $requestPath)
    {
        $parts = explode('/', ltrim((string) $requestPath, '/'));
        // the site API is never redirected: its callers hold a token for one site
        if ($parts[0] === '' || (isset($parts[1]) && $parts[1] === 'x')) {
            return '';
        }
        $name = $haxcms->cleanTitle(rawurldecode($parts[0]), false);
        if (self::nameIsTaken($sitesRoot, $name)) {
            return '';
        }
        $redirects = self::readRedirects($haxcms);
        if (!isset($redirects[$name]) || !is_file($sitesRoot . '/' . $redirects[$name] . '/site.json')) {
            return '';
        }
        return './' . str_repeat('../', count($parts) - 1) . $redirects[$name] . '/' . implode('/', array_slice($parts, 1));
    }

    // the folders sites are reached under on the web: "sites" is a link to
    // "_sites" on a PHP install, and either may be in an address
    private static function webFolders($haxcms)
    {
        return array_values(array_unique(array(trim((string) $haxcms->sitesDirectory, '/'), 'sites', '_sites')));
    }

    /**
     * The same for a whole request URI ("/base/_sites/old-name/page?a=b"),
     * query kept.
     */
    public static function redirectForUri($haxcms, $requestUri)
    {
        $pieces = explode('?', explode('#', (string) $requestUri)[0], 2);
        $base = '/' . trim(isset($haxcms->basePath) ? (string) $haxcms->basePath : '/', '/');
        $base = $base === '/' ? '/' : $base . '/';
        foreach (self::webFolders($haxcms) as $folder) {
            $prefix = $base . $folder . '/';
            if (strpos($pieces[0], $prefix) === 0) {
                $target = self::redirectFor(
                    $haxcms,
                    HAXCMS_ROOT . '/' . $haxcms->sitesDirectory,
                    '/' . substr($pieces[0], strlen($prefix))
                );
                return $target === '' ? '' : $target . (isset($pieces[1]) ? '?' . $pieces[1] : '');
            }
        }
        return '';
    }

    // the files a rename rewrites: those directly in the site folder, the
    // ones in .well-known, and the upload index
    private static function snapshotFiles($directory)
    {
        $saved = array();
        $readFolder = function ($relative) use (&$readFolder, &$saved, $directory) {
            $entries = is_dir($directory . '/' . $relative) ? scandir($directory . '/' . $relative) : array();
            foreach ($entries as $entry) {
                $file = $relative . $entry;
                $path = $directory . '/' . $file;
                if ($entry === '.' || $entry === '..' || is_link($path)) {
                    continue;
                }
                if (is_file($path)) {
                    $contents = @file_get_contents($path);
                    if ($contents === false) {
                        throw new RuntimeException('Unable to read ' . $file);
                    }
                    $saved[$file] = $contents;
                } elseif (strpos($relative, '.well-known/') === 0) {
                    $readFolder($file . '/');
                }
            }
        };
        $readFolder('');
        $readFolder('.well-known/');
        if (is_file($directory . '/files/files.json')) {
            $saved['files/files.json'] = (string) file_get_contents($directory . '/files/files.json');
        }
        return $saved;
    }

    private static function restoreFiles($directory, $saved)
    {
        foreach (self::snapshotFiles($directory) as $file => $contents) {
            if (!array_key_exists($file, $saved)) {
                @unlink($directory . '/' . $file);
            }
        }
        foreach ($saved as $file => $contents) {
            $path = $directory . '/' . $file;
            if (!is_file($path) || file_get_contents($path) !== $contents) {
                file_put_contents($path, $contents);
            }
        }
    }

    // files.json holds each upload's full address; the ids stay as they are
    private static function rewriteFilesIndex($haxcms, $directory, $from, $to)
    {
        $file = $directory . '/files/files.json';
        $index = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        // unreadable: it is rebuilt the next time files are listed
        if (!is_array($index) || !isset($index['data']['files']) || !is_array($index['data']['files'])) {
            return;
        }
        $index['site'] = $to;
        foreach ($index['data']['files'] as $key => $record) {
            if (!is_array($record) || !isset($record['fullUrl']) || !is_string($record['fullUrl'])) {
                continue;
            }
            foreach (self::webFolders($haxcms) as $folder) {
                $old = '/' . $folder . '/' . $from . '/files/';
                $at = strpos($record['fullUrl'], $old);
                if ($at !== false) {
                    $index['data']['files'][$key]['fullUrl'] = substr($record['fullUrl'], 0, $at) .
                        '/' . $folder . '/' . $to . '/files/' .
                        substr($record['fullUrl'], $at + strlen($old));
                    break;
                }
            }
        }
        $contents = json_encode($index, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (!is_string($contents)) {
            throw new RuntimeException('Unable to encode files.json');
        }
        ConfigStorage::writeFileAtomic($file, $contents);
    }

    // the rebuild keeps going past a file it cannot write; a rename does not
    private static function checkManifest($site, $directory, $name)
    {
        $manifest = json_decode((string) @file_get_contents($directory . '/manifest.json'), true);
        $scope = $site->getPWAScopePath();
        foreach (array('short_name' => $name, 'id' => $scope, 'scope' => $scope, 'start_url' => $scope) as $key => $expected) {
            if (!is_array($manifest) || !isset($manifest[$key]) || $manifest[$key] !== $expected) {
                throw new RuntimeException('manifest.json was not updated');
            }
        }
    }

    // only a site with an id of the usual form has private data to follow it
    private static function claimMovedData($site, $systemDirectory)
    {
        try {
            StorageResolver::claimSiteData(array(
                'siteDirectory' => $site->directory . '/' . $site->name,
                'id' => isset($site->manifest->id) ? $site->manifest->id : '',
            ), array('systemDirectory' => $systemDirectory));
        } catch (StorageResolverException $e) {
            // nothing to follow
        }
    }

    private static function moveSite($haxcms, $site, $name, $keepOld)
    {
        $root = $site->directory;
        $from = $root . '/' . $site->name;
        $to = $root . '/' . $name;
        $systemDirectory = SystemConfigStore::systemConfigDirectory($haxcms);
        $saved = self::snapshotFiles($from);
        if (@rename($from, $to) === false) {
            throw new RuntimeException('Unable to rename the site folder');
        }
        try {
            $class = get_class($site);
            $moved = new $class();
            $moved->load($root, $site->basePath, $name);
            $moved->manifest->metadata->site->name = $name;
            $moved->manifest->save(false);
            self::rewriteFilesIndex($haxcms, $to, $site->name, $name);
            self::claimMovedData($moved, $systemDirectory);
            $moved->rebuildManagedFiles();
            $moved->updateAlternateFormats();
            self::checkManifest($moved, $to, $name);
            self::recordRename($haxcms, $site->name, $name, $keepOld);
            return $moved;
        } catch (Throwable $e) {
            HAXCMSCoreLog::writeFailed('renaming', $from, $e);
            if (@rename($to, $from) !== false) {
                self::restoreFiles($from, $saved);
                self::claimMovedData($site, $systemDirectory);
            }
            throw new SiteAddressException('failed');
        }
    }

    /**
     * Rename a site: its folder, metadata.site.name and every generated file.
     * $options['redirect'] (default true) keeps the old address working.
     * Answers array('name', 'previousName', 'redirect', 'notices', 'site') or
     * throws SiteAddressException.
     */
    public static function rename($haxcms, $site, $rawName, $options = array())
    {
        if (is_link($site->directory . '/' . $site->name)) {
            throw new SiteAddressException('not-owner');
        }
        $keepOld = !isset($options['redirect']) || $options['redirect'] !== false;
        $previousName = $site->name;
        $name = self::cleanSiteName($haxcms, $rawName);
        $notices = self::addressNotices($site);
        // no save to this site is in progress, and no other rename is
        // choosing the same name
        $lock = SiteWriteLock::acquire($site);
        if ($lock === false) {
            throw new SiteAddressException('busy');
        }
        try {
            $moved = SiteWriteLock::systemTransaction(function () use ($haxcms, $site, $name, $keepOld) {
                $problem = SiteAddress::nameProblem($site->directory, $site->name, $name);
                if ($problem !== '') {
                    throw new SiteAddressException($problem);
                }
                return self::moveSite($haxcms, $site, $name, $keepOld);
            }, array('systemDirectory' => SystemConfigStore::systemConfigDirectory($haxcms)));
        } catch (SiteAddressException $e) {
            throw $e;
        } catch (SiteLockedException $e) {
            throw new SiteAddressException('busy');
        } catch (Throwable $e) {
            HAXCMSCoreLog::writeFailed('renaming', $site->directory . '/' . $previousName, $e);
            throw new SiteAddressException('failed');
        } finally {
            SiteWriteLock::release($lock);
        }
        $moved->gitCommit('Site address changed from ' . $previousName . ' to ' . $name, 'renameSite');
        return array(
            'name' => $name,
            'previousName' => $previousName,
            'redirect' => $keepOld,
            'notices' => $notices,
            'site' => $moved,
        );
    }
}
