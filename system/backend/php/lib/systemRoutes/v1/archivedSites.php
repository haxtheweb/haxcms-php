<?php
include_once dirname(__FILE__) . '/../../siteRoutes/SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../PageCheckStatus.php';
include_once dirname(__FILE__) . '/../../JSONOutlineSchemaItem.php';
include_once dirname(__FILE__) . '/../../SiteExport.php';
include_once dirname(__FILE__) . '/../../MoveFolder.php';
/**
 * Archived sites for the workbench (haxtheweb/issues#3455):
 * GET v1/archived-sites lists what archiveSite moved into <root>/_archived,
 * POST v1/archived-sites/:archivedName/restore brings one back and
 * POST v1/archived-sites/:archivedName/download zips one without restoring it.
 *
 * Invariants:
 * - Only folders directly inside <root>/_archived are listed, restored or
 *   downloaded, and both ends of a restore are realpath-checked inside their roots, so a
 *   crafted name cannot move anything else.
 * - A restore never overwrites: when a live site already has the archived
 *   site's name the request answers 409 and nothing moves.
 * - A download leaves the archive where it is; the zip gets the same
 *   unguessable published name downloadSite gives a live site's export.
 * - A site is restored under its own machine name (metadata.site.name), so
 *   an archive renamed name-1 on a collision comes back as name.
 * - A restore asks plugins first (site.before.restore): on a veto nothing
 *   moves. Once the folder has moved they are told (site.after.restore). Both
 *   go to the system engine, with the name the site has once restored.
 * - Under HAXiam the roots are the signed-in user's own (HAXCMS_ROOT is
 *   scoped to them); a root that is not answers 403.
 * Mirrors haxcms-nodejs src/systemRoutes/v1/routes/archivedSites.js.
 */
if (!class_exists('ArchivedSites')) {
    class ArchivedSites
    {
        public static function archivedRoot()
        {
            return HAXCMS_ROOT . '/' . $GLOBALS['HAXCMS']->archivedDirectory;
        }

        public static function sitesRoot()
        {
            return HAXCMS_ROOT . '/' . $GLOBALS['HAXCMS']->sitesDirectory;
        }

        // Security (SEC-PATH): one path segment, normalized the way loadSite does
        public static function folderName($raw)
        {
            $name = rawurldecode(is_string($raw) ? $raw : '');
            $name = $GLOBALS['HAXCMS']->cleanTitle($name, false);
            if (!is_string($name) || $name === '' || $name === '.' || $name === '..' || strpos($name, '/') !== false || strpos($name, '\\') !== false) {
                return '';
            }
            return $name;
        }

        /** The real path of $name inside $base, or false. $name may not exist yet. */
        public static function contained($base, $name)
        {
            $realBase = realpath($base);
            if ($realBase === false || $name === '') {
                return false;
            }
            $candidate = $base . '/' . $name;
            $real = realpath($candidate);
            if ($real !== false) {
                return haxcmsPathWithinBase($real, $realBase) ? $real : false;
            }
            // not created yet: its parent is the base itself
            return haxcmsPathWithinBase(realpath(dirname($candidate)), $realBase) ? $realBase . '/' . $name : false;
        }

        // Security (SEC-ROUTE): under HAXiam only the signed-in user's own root
        public static function rootBelongsToUser()
        {
            $haxcms = $GLOBALS['HAXCMS'];
            if (!(isset($haxcms->config->iam) && $haxcms->config->iam)) {
                return true;
            }
            $user = $haxcms->getActiveUserName();
            if (!is_string($user) || $user === '') {
                return false;
            }
            $root = str_replace('\\', '/', HAXCMS_ROOT);
            return preg_match('#/users/' . preg_quote($user, '#') . '(/|$)#', $root) === 1;
        }

        public static function readManifest($folder)
        {
            $file = $folder . '/site.json';
            if (!is_file($file)) {
                return null;
            }
            $site = json_decode((string) @file_get_contents($file));
            return is_object($site) ? $site : null;
        }

        public static function listing()
        {
            $data = array(
                'id' => 'archived-sites',
                'title' => 'Archived sites',
                'author' => 'me',
                'description' => 'Sites you archived; restore one to work on it again',
                'license' => 'by-sa',
                'metadata' => array('pageCount' => 0),
                'items' => array(),
            );
            $root = self::archivedRoot();
            if (!is_dir($root)) {
                return $data;
            }
            $names = scandir($root);
            sort($names);
            foreach ($names as $name) {
                if ($name === '' || $name[0] === '.') {
                    continue;
                }
                $folder = self::contained($root, $name);
                if ($folder === false || !is_dir($folder)) {
                    continue;
                }
                $site = self::readManifest($folder);
                if (!$site || !isset($site->metadata) || !is_object($site->metadata)) {
                    continue;
                }
                $items = (isset($site->items) && is_array($site->items)) ? $site->items : array();
                $site->archivedName = $name;
                $site->metadata->pageCount = count($items);
                if (!isset($site->metadata->site) || !is_object($site->metadata->site)) {
                    $site->metadata->site = new stdClass();
                }
                $status = array('archived' => true);
                $pageCheck = PageCheckStatus::summarize(
                    PageCheckStatus::readRecord($GLOBALS['HAXCMS']->configDirectory, isset($site->id) ? $site->id : ''),
                    $items
                );
                if ($pageCheck !== null) {
                    $status['pageCheck'] = (object) $pageCheck;
                }
                $site->metadata->site->status = (object) $status;
                unset($site->items);
                $data['items'][] = $site;
            }
            return $data;
        }

        /** The archived folder $rawName names, with its manifest, or null. */
        public static function find($rawName)
        {
            $archivedName = self::folderName($rawName);
            $source = $archivedName === '' ? false : self::contained(self::archivedRoot(), $archivedName);
            $manifest = ($source !== false && is_dir($source)) ? self::readManifest($source) : null;
            return $manifest ? array($archivedName, $source, $manifest) : null;
        }

        /** Answers array(statusCode, data). */
        public static function restore($rawName)
        {
            $found = self::find($rawName);
            if ($found === null) {
                return array(404, array('message' => 'Site not found'));
            }
            $refusal = SingleSite::refusal($GLOBALS['HAXCMS']);
            if ($refusal !== null) {
                return array($refusal['__failed']['status'], array('message' => $refusal['__failed']['message']));
            }
            list($archivedName, $source, $manifest) = $found;
            $name = self::folderName(
                (isset($manifest->metadata->site->name) && is_string($manifest->metadata->site->name)) ? $manifest->metadata->site->name : ''
            );
            if ($name === '') {
                $name = $archivedName;
            }
            $live = self::sitesRoot();
            if (!is_dir($live)) {
                @mkdir($live, 0755, true);
            }
            if (file_exists($live . '/' . $name)) {
                return array(409, array('message' => 'A site named "' . $name . '" already exists'));
            }
            $destination = self::contained($live, $name);
            if ($destination === false) {
                return array(500, array('message' => 'Unable to restore site'));
            }
            // plugin platform: site.before.restore / site.after.restore (spec/06)
            include_once dirname(__FILE__) . '/../../plugins/HAXCMSPluginSystem.php';
            $pluginOpts = array('user' => HAXCMSPluginSystem::userRecord(
                method_exists($GLOBALS['HAXCMS'], 'getActiveUserName') ? $GLOBALS['HAXCMS']->getActiveUserName() : null
            ));
            // the site as it will be once restored: its own name, and where it lands
            $summary = new stdClass();
            $summary->manifest = $manifest;
            $pluginSubject = HAXCMSPluginSystem::siteSummary($summary, array('name' => $name, 'path' => $destination));
            $pre = HAXCMSPluginSystem::event(null, 'site.before.restore', $pluginSubject, $pluginOpts);
            if (!empty($pre['veto'])) {
                return array(
                    !empty($pre['veto']['status']) ? $pre['veto']['status'] : 409,
                    array(
                        'message' => $pre['veto']['message'],
                        'plugin' => isset($pre['veto']['plugin']) ? $pre['veto']['plugin'] : null,
                    ),
                );
            }
            if (!MoveFolder::move($source, $destination)) {
                return array(500, array('message' => 'Unable to restore site'));
            }
            // the folder has moved: the system engine hears that the site is back
            HAXCMSPluginSystem::event(null, 'site.after.restore', $pluginSubject, $pluginOpts);
            return array(200, array(
                'name' => $name,
                'archivedName' => $archivedName,
                'detail' => 'Site restored',
            ));
        }

        /** Answers array(statusCode, data); the archive does not move. */
        public static function download($rawName)
        {
            $found = self::find($rawName);
            if ($found === null) {
                return array(404, array('message' => 'Site not found'));
            }
            $export = SiteExport::export($found[1], $found[0]);
            if ($export === false) {
                return array(500, array('message' => 'Unable to download site'));
            }
            return array(200, $export);
        }
    }
}

return function ($context) {
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/system/api';
    $send = function ($statusCode, $data) use ($context, $apiBasePath) {
        SiteRouteUtils::sendFormattedResponse(
            $data,
            array('statusCode' => $statusCode, 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $context->routeSuffix,
            $apiBasePath
        );
    };
    if (!ArchivedSites::rootBelongsToUser()) {
        $send(403, array('message' => 'Access denied to site'));
        return;
    }
    if ($context->method === 'GET') {
        $send(200, ArchivedSites::listing());
        return;
    }
    $archivedName = isset($context->params['archivedName']) ? $context->params['archivedName'] : '';
    $route = isset($context->routeSuffix) && is_string($context->routeSuffix) ? $context->routeSuffix : '';
    $result = preg_match('#/download$#', $route) === 1
        ? ArchivedSites::download($archivedName)
        : ArchivedSites::restore($archivedName);
    $send($result[0], $result[1]);
};
