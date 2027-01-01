<?php
/**
 * One site at the web root (haxtheweb/issues#2910).
 *
 * With "singleSite": true in _config/config.json this HAXcms holds one site.
 * The site's folder is where it always is, _sites/<name>/, and its address is
 * the address of HAXcms itself: "/", or "/course/" in a sub-folder. There is
 * no list of sites in front of it; the system's own screens are at
 * system/workbench. Until the site is made, the workbench is what "/" shows.
 *
 * The web server finds the site through the link _site -> _sites/<name> next
 * to index.php, which HAXcms keeps pointing at the one site. Nothing else
 * records which site it is, so renaming, archiving or restoring it needs no
 * extra step.
 *
 * haxcms-nodejs runs one site from the site's own folder (lib/singleSite.js);
 * what a visitor and the editor see is the same.
 */
class SingleSite
{
    const LINK = '_site';
    const WORKBENCH = 'system/workbench/';

    /** @var array root => site name, for this request */
    private static $names = array();

    /** Whether this HAXcms is set up to hold one site. Never a HAXiam. */
    public static function isOn($haxcms)
    {
        return is_object($haxcms) &&
            isset($haxcms->config->singleSite) && $haxcms->config->singleSite === true &&
            empty($haxcms->config->iam);
    }

    /** The one site's folder name, or '' when this is not a one-site HAXcms or the site is not made yet. */
    public static function name($haxcms)
    {
        if (!self::isOn($haxcms)) {
            return '';
        }
        $root = HAXCMS_ROOT . '/' . $haxcms->sitesDirectory;
        if (!isset(self::$names[$root]) || !is_file($root . '/' . self::$names[$root] . '/site.json')) {
            self::$names[$root] = self::find($root);
        }
        return self::$names[$root];
    }

    // the site the link names, else the first folder that is a site
    private static function find($root)
    {
        $linked = @readlink(HAXCMS_ROOT . '/' . self::LINK);
        if (is_string($linked) && is_file($root . '/' . basename($linked) . '/site.json')) {
            return basename($linked);
        }
        foreach (is_dir($root) ? scandir($root) : array() as $entry) {
            if ($entry[0] !== '.' && is_file($root . '/' . $entry . '/site.json')) {
                return $entry;
            }
        }
        return '';
    }

    /**
     * The folder a script was asked for in, as the visitor knows it: the web
     * server runs the one site's index.php through the link.
     */
    public static function withoutLink($scriptDirectory)
    {
        return preg_replace('#/' . self::LINK . '$#', '', $scriptDirectory);
    }

    /** Whether $name is the one site, so its address is the address of HAXcms. */
    public static function is($haxcms, $name)
    {
        return is_string($name) && $name !== '' && $name === self::name($haxcms);
    }

    /**
     * The address of a site, as a path with a closing slash: /_sites/<name>/,
     * or where HAXcms itself is for its one site. Every link to a site is made
     * with this.
     */
    public static function sitePath($haxcms, $name)
    {
        return self::is($haxcms, $name)
            ? $haxcms->basePath
            : $haxcms->basePath . $haxcms->sitesDirectory . '/' . $name . '/';
    }

    /**
     * Point the web server's link at the one site, and take it away when
     * there is none. True when it was changed.
     */
    public static function link($haxcms)
    {
        $link = HAXCMS_ROOT . '/' . self::LINK;
        $name = self::name($haxcms);
        $target = $name === '' ? false : '_sites/' . $name;
        $current = is_link($link) ? @readlink($link) : false;
        if ($current === $target || (!is_link($link) && file_exists($link))) {
            return false;
        }
        if ($current !== false) {
            @unlink($link);
        }
        return $target === false ? true : @symlink($target, $link);
    }

    /** The address of the workbench page, where the system's screens are. */
    public static function workbench($haxcms)
    {
        return $haxcms->basePath . (self::name($haxcms) === '' ? '' : self::WORKBENCH);
    }

    /** What an operation that would add a second site answers, or null when it may go on. */
    public static function refusal($haxcms)
    {
        if (self::name($haxcms) === '') {
            return null;
        }
        return array(
            '__failed' => array(
                'status' => 409,
                'message' => 'This HAXcms holds one site, and it already has it.',
            )
        );
    }

    /**
     * The address a page request under _sites/<name>/ should be sent to: the
     * one site has one address. '' for every other request.
     */
    public static function canonicalUri($haxcms, $requestUri, $method = 'GET')
    {
        $name = self::name($haxcms);
        if ($name === '' || ($method !== 'GET' && $method !== 'HEAD')) {
            return '';
        }
        $pieces = explode('?', (string) $requestUri, 2);
        $path = rawurldecode($pieces[0]);
        foreach (array('_sites/' . $name, 'sites/' . $name, self::LINK) as $folder) {
            $prefix = $haxcms->basePath . $folder;
            if ($path === $prefix || strpos($path, $prefix . '/') === 0) {
                $rest = ltrim(substr($path, strlen($prefix)), '/');
                // the site's API answers where it is asked
                if (strpos($rest, 'x/') === 0) {
                    return '';
                }
                return $haxcms->basePath . str_replace('%2F', '/', rawurlencode($rest)) .
                    (isset($pieces[1]) ? '?' . $pieces[1] : '');
            }
        }
        return '';
    }
}
