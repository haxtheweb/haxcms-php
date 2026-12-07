<?php
/**
 * The one storage resolver (haxtheweb/issues#3447, #3055 Phase 4). It is the
 * only code that turns an entity scope into a folder, so public versus
 * private is decided in one place. Mirrors haxcms-nodejs
 * src/lib/storageResolver.js. Spec and conformance cases:
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md
 *
 * Invariant: a private scope (siteData, system, user) never resolves to a
 * folder inside the site folder, so nothing private is ever written where a
 * clone, commit or static build would pick it up. The resolver creates
 * nothing; storage creates the folders it writes to.
 *
 * Invariant: a path under the site scope stays in the site. A site folder
 * arrives from a clone, an import or an upload, so pathIn() refuses a
 * location when the site's _config, any folder under it on the way to the
 * file, or the file itself is a symbolic link. A link in a site's _config
 * can never make a read return a private file or a write land outside the
 * site. The private scopes belong to whoever runs HAXcms; links there are
 * theirs to make.
 *
 * Invariant: private site data belongs to one site folder. siteData/<uuid>
 * is keyed by the id in site.json, which is public and authored, so an id
 * alone never reaches it: the folder that first took the site's lock is
 * recorded in siteData/<uuid>/.haxcms-owner.json, and resolving siteData
 * for another site folder with that id is refused while the recorded
 * folder still exists. A renamed or moved site keeps its data, because a
 * record whose folder is gone can be taken over.
 */
class StorageResolverException extends RuntimeException
{
    public $errorCode;

    public function __construct($errorCode, $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
        $this->errorCode = $errorCode;
    }
}

class StorageResolver
{
    const SCOPES = array('site', 'siteData', 'system', 'user');
    const PRIVATE_SCOPES = array('siteData', 'system', 'user');
    // a site's site.json id; refused otherwise so it can never name a folder
    // outside siteData/
    const SITE_UUID_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$/';
    const OWNER_FILE_NAME = '.haxcms-owner.json';

    /**
     * Resolve a scope to the folder its data lives in.
     *
     * @param string $scope site | siteData | system | user
     * @param array $context array('site' => HAXCMSSite|array, 'systemDirectory' => string)
     * @return array array('scope' => string, 'directory' => string, 'public' => bool)
     */
    public static function resolve($scope, $context = array())
    {
        $scope = (string) $scope;
        if (!in_array($scope, self::SCOPES, true)) {
            throw new StorageResolverException('unknown-scope', 'unknown scope "' . $scope . '"');
        }
        $site = isset($context['site']) ? $context['site'] : null;
        $system = self::normalize(
            isset($context['systemDirectory']) && $context['systemDirectory'] !== ''
                ? $context['systemDirectory']
                : self::defaultSystemDirectory()
        );
        $siteDirectory = self::siteDirectoryOf($site);
        if (($scope === 'site' || $scope === 'siteData') && $siteDirectory === '') {
            throw new StorageResolverException('site-required', 'scope "' . $scope . '" needs a site');
        }
        if ($scope === 'site') {
            $directory = self::normalize($siteDirectory) . '/_config';
        }
        else if ($scope === 'siteData') {
            $uuid = self::siteUuidOf($site);
            if (!preg_match(self::SITE_UUID_PATTERN, $uuid)) {
                throw new StorageResolverException('invalid-site-uuid', 'the site id cannot name a storage folder');
            }
            $directory = $system . '/siteData/' . $uuid;
        }
        else if ($scope === 'user') {
            // one folder today; HAXiam resolves it per user later without
            // changing callers
            $directory = $system . '/user';
        }
        else {
            $directory = $system;
        }
        $isPrivate = in_array($scope, self::PRIVATE_SCOPES, true);
        if ($isPrivate && $siteDirectory !== '' &&
            self::isInside(self::realPathOf($directory), self::realPathOf($siteDirectory))) {
            throw new StorageResolverException(
                'private-inside-site',
                'private scope "' . $scope . '" would be stored inside the site folder'
            );
        }
        if ($scope === 'siteData' && self::claimedByAnother($directory, $siteDirectory)) {
            throw new StorageResolverException(
                'site-id-claimed',
                'another site already uses this site\'s id; this site needs an id of its own'
            );
        }
        return array('scope' => $scope, 'directory' => $directory, 'public' => !$isPrivate);
    }

    /**
     * The file at $relativePath under the folder a scope resolves to. The
     * only way storage turns a location into a file.
     *
     * @param string $scope site | siteData | system | user
     * @param string $relativePath "/"-separated, relative to the scope folder
     * @param array $context as for resolve()
     * @return string the absolute path
     */
    public static function pathIn($scope, $relativePath, $context = array())
    {
        $resolved = self::resolve($scope, $context);
        $location = (string) $relativePath;
        $segments = explode('/', $location);
        $plain = $location !== '' && strpos($location, "\0") === false &&
            strpos($location, '\\') === false && !preg_match('/^[A-Za-z]:/', $location);
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                $plain = false;
            }
        }
        if (!$plain) {
            throw new StorageResolverException('unsafe-path', 'a storage location is a relative path inside its scope');
        }
        if ($scope === 'site') {
            // walk from the site folder down: _config, each folder, the file
            $current = self::normalize(self::siteDirectoryOf(isset($context['site']) ? $context['site'] : null));
            foreach (array_merge(array('_config'), $segments) as $segment) {
                $current .= '/' . $segment;
                if (is_link($current)) {
                    throw new StorageResolverException('unsafe-path', 'a link inside a site\'s _config is never followed');
                }
                if (!file_exists($current)) {
                    break;
                }
            }
        }
        return $resolved['directory'] . '/' . $location;
    }

    // the site folder a siteData folder is recorded for, or null
    private static function recordedOwner($siteDataDirectory)
    {
        $raw = @file_get_contents($siteDataDirectory . '/' . self::OWNER_FILE_NAME);
        $record = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($record) && isset($record['directory']) && is_string($record['directory']) && $record['directory'] !== ''
            ? $record['directory']
            : null;
    }

    // true when another site folder that still exists holds this site's id
    private static function claimedByAnother($siteDataDirectory, $siteDirectory)
    {
        $owner = self::recordedOwner($siteDataDirectory);
        if ($owner === null || self::realPathOf($owner) === self::realPathOf($siteDirectory)) {
            return false;
        }
        return is_dir($owner);
    }

    /**
     * Record a site folder as the owner of its siteData folder. Storage
     * calls this once it holds the site's lock, so two folders with one id
     * cannot both become the owner.
     *
     * @param mixed $site
     * @param array $context as for resolve()
     */
    public static function claimSiteData($site, $context = array())
    {
        $context['site'] = $site;
        $resolved = self::resolve('siteData', $context);
        $directory = $resolved['directory'];
        $siteDirectory = self::normalize(self::siteDirectoryOf($site));
        $owner = self::recordedOwner($directory);
        if ($owner !== null && self::realPathOf($owner) === self::realPathOf($siteDirectory)) {
            return;
        }
        if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new RuntimeException('Unable to create the site data folder');
        }
        $record = $directory . '/' . self::OWNER_FILE_NAME;
        $temp = $record . '.' . bin2hex(random_bytes(6)) . '.tmp';
        $contents = json_encode(array('directory' => $siteDirectory), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        if (@file_put_contents($temp, $contents, LOCK_EX) !== strlen($contents) || !@chmod($temp, 0600) || !@rename($temp, $record)) {
            @unlink($temp);
            throw new RuntimeException('Unable to record the owner of the site data folder');
        }
    }

    public static function siteDirectoryOf($site)
    {
        if (is_array($site)) {
            return isset($site['siteDirectory']) ? (string) $site['siteDirectory'] : '';
        }
        if (is_object($site)) {
            if (isset($site->siteDirectory) && is_string($site->siteDirectory) && $site->siteDirectory !== '') {
                return $site->siteDirectory;
            }
            if (isset($site->directory) && isset($site->manifest->metadata->site->name)) {
                return $site->directory . '/' . $site->manifest->metadata->site->name;
            }
        }
        return '';
    }

    public static function siteUuidOf($site)
    {
        if (is_array($site)) {
            return isset($site['id']) ? (string) $site['id'] : '';
        }
        if (is_object($site) && isset($site->manifest) && isset($site->manifest->id)) {
            return (string) $site->manifest->id;
        }
        return '';
    }

    private static function defaultSystemDirectory()
    {
        if (isset($GLOBALS['HAXCMS']) && is_object($GLOBALS['HAXCMS']) &&
            isset($GLOBALS['HAXCMS']->configDirectory) && is_string($GLOBALS['HAXCMS']->configDirectory) &&
            $GLOBALS['HAXCMS']->configDirectory !== '') {
            return $GLOBALS['HAXCMS']->configDirectory;
        }
        return rtrim(getcwd(), '/') . '/_config';
    }

    // an absolute path without . or .. segments or a trailing slash
    private static function normalize($path)
    {
        $path = str_replace('\\', '/', (string) $path);
        if ($path === '' || $path[0] !== '/') {
            $path = rtrim(getcwd(), '/') . '/' . $path;
        }
        $out = array();
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($out);
                continue;
            }
            $out[] = $segment;
        }
        return '/' . implode('/', $out);
    }

    // the real path of a folder that may not exist yet
    private static function realPathOf($target)
    {
        $current = self::normalize($target);
        $rest = array();
        while (true) {
            $real = realpath($current);
            if ($real !== false) {
                return rtrim($real, '/') . (count($rest) ? '/' . implode('/', $rest) : '');
            }
            $parent = dirname($current);
            if ($parent === $current) {
                return $current . (count($rest) ? '/' . implode('/', $rest) : '');
            }
            array_unshift($rest, basename($current));
            $current = $parent;
        }
    }

    private static function isInside($child, $parent)
    {
        $parent = rtrim($parent, '/');
        return $child === $parent || strpos($child, $parent . '/') === 0;
    }
}
