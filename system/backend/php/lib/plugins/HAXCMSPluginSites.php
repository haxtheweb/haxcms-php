<?php
include_once dirname(__FILE__) . '/../SingleSite.php';
/**
 * What ctx->sites reads (spec/13 section 4a; haxtheweb/issues#1210): the sites of this HAXcms, for a system plugin
 * with the sites:read capability. Reading only. The engine checks the capability and decides which fields a plugin
 * sees; this decides which sites the person asking can open: the ones the workbench lists for them.
 * Mirrored in haxcms-nodejs src/lib/plugins/pluginSites.js.
 */
require_once __DIR__ . '/../JSONOutlineSchemaItem.php';

class HAXCMSPluginSites
{
    /** A site's name is one folder in the sites folder, never a path. */
    private static function isSiteName($name)
    {
        return is_string($name) && $name !== '' && $name[0] !== '.' && !preg_match('#[/\\\\\x00]#', $name);
    }

    /**
     * Security (SEC-ROUTE): on HAXiam the sites folder read here must be the user's own (their sites, and those shared
     * with them as links in it); anywhere else nothing is readable. A self-hosted HAXcms has one sites folder and every
     * signed-in user opens all of it, as listSites answers.
     */
    private static function readsTheirFolder($haxcms, $user, $root)
    {
        if (empty($haxcms->config->iam)) {
            return true;
        }
        return preg_match('#/users/([^/]+)(/|$)#', str_replace('\\', '/', $root), $tenant) === 1 && $tenant[1] === $user['id'];
    }

    private static function publicUrl(array $site, $name)
    {
        $domain = $site['metadata']['site']['domain'] ?? null;
        if (is_string($domain) && $domain !== '') {
            return substr($domain, -1) === '/' ? $domain : "$domain/";
        }
        $base = getenv('HAXCMS_PUBLIC_URL');
        if (!$base) {
            return null;
        }
        return (substr($base, -1) === '/' ? substr($base, 0, -1) : $base) . '/' . (getenv('HAXCMS_SITES_PATH') ?: 'sites') . "/$name/";
    }

    /** The site it was remixed from, as the workbench's site list says it. */
    private static function remixedFrom($json, $folder)
    {
        if (!class_exists('Operations')) {
            include_once __DIR__ . '/../Operations.php';
        }
        $manifest = json_decode($json);
        return isset($manifest->metadata) && is_object($manifest->metadata) ? Operations::remixedFrom($manifest, $folder) : null;
    }

    /**
     * The sites $user can open: all of them, or the one named.
     * @param object $haxcms the HAXCMS object
     * @param array|null $user the signed-in user record, or null
     * @param string|null $name
     * @param string|null $root the HAXcms root (HAXCMS_ROOT)
     * @return array<int, array> [name, path, url, folder, site (site.json), remixedFrom]
     */
    public static function openableSites($haxcms, $user, $name = null, $root = null)
    {
        $root = $root ?? HAXCMS_ROOT;
        if (empty($user['id']) || !self::readsTheirFolder($haxcms, $user, $root)) {
            return [];
        }
        $root = rtrim($root, '/') . '/' . $haxcms->sitesDirectory;
        $names = [$name];
        if ($name === null) {
            // a HAXcms with one site has nothing to read across
            $names = \SingleSite::name($haxcms) === '' && is_dir($root) ? (scandir($root) ?: []) : [];
        }
        $out = [];
        foreach ($names as $folderName) {
            if (!self::isSiteName($folderName)) {
                continue;
            }
            $folder = "$root/$folderName";
            $json = is_file("$folder/site.json") ? @file_get_contents("$folder/site.json") : false;
            $site = is_string($json) ? json_decode($json, true) : null;
            if (!is_array($site) || !is_array($site['items'] ?? null)) {
                continue;
            }
            $out[] = [
                'name' => $folderName,
                'path' => \SingleSite::sitePath($haxcms, $folderName),
                'url' => self::publicUrl($site, $folderName),
                'folder' => $folder,
                'site' => $site,
                'remixedFrom' => self::remixedFrom($json, $folder),
            ];
        }
        return $out;
    }

    /**
     * The stored HTML of one page of a site openableSites returned, or null.
     * Security (SEC-PATH): only a page file under the site's own pages/ folder.
     * @param array $site
     * @param array $item the page's entry in site.json
     * @return string|null
     */
    public static function siteContent(array $site, array $item)
    {
        $location = $item['location'] ?? null;
        if (!is_string($location) || !preg_match('#^pages/.+\.html$#D', $location)) {
            return null;
        }
        $page = new JSONOutlineSchemaItem();
        $page->location = substr($location, strlen('pages/'));
        $html = $page->readLocation($site['folder'] . '/pages/');
        return is_string($html) ? $html : null;
    }
}
