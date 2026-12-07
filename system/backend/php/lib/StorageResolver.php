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
        return array('scope' => $scope, 'directory' => $directory, 'public' => !$isPrivate);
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
