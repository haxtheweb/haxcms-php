<?php
/**
 * Regions on a page (haxtheweb/issues#3408): which region records a page
 * shows, and moving page-based regions (site.json metadata.theme.regions)
 * to region records. Mirrors haxcms-nodejs src/lib/regions.js (which also
 * stamps records into drawn static pages; PHP draws none). Spec and
 * conformance cases (regions.json):
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#regions-on-a-page
 *
 * Invariants:
 * - a record shows only in the region its metadata names, and only on the
 *   pages its visibility reaches; an orphan (scoped to no page in site.json)
 *   shows nowhere and is never deleted here;
 * - a parent chain that loops stops, so resolving always ends;
 * - moving page-based regions writes the records first and site.json last:
 *   if a record cannot be saved, site.json is left as it was, and a second
 *   run writes the same records (their ids come from the region name and
 *   page id).
 */
include_once dirname(__FILE__) . '/EntityRegistry.php';
include_once dirname(__FILE__) . '/JosIndexStorage.php';

class Regions
{
    const NAME_MAX = 64;
    const TITLE_MAX = 200;
    private static $visibilities = array('everywhere', 'page', 'pageAndChildren');

    private static function field($value, $name)
    {
        if (is_array($value)) {
            return array_key_exists($name, $value) ? $value[$name] : null;
        }
        if (is_object($value)) {
            return isset($value->$name) ? $value->$name : null;
        }
        return null;
    }

    private static function metadataOf($record)
    {
        $metadata = self::field($record, 'metadata');
        if ($metadata instanceof stdClass) {
            return get_object_vars($metadata);
        }
        return is_array($metadata) ? $metadata : array();
    }

    /** page id => parent id, for the pages in site.json */
    private static function parentsOf($items)
    {
        $parents = array();
        foreach (is_array($items) ? $items : array() as $item) {
            $id = self::field($item, 'id');
            if (is_string($id)) {
                $parent = self::field($item, 'parent');
                $parents[$id] = is_string($parent) && $parent !== '' ? $parent : null;
            }
        }
        return $parents;
    }

    /** the page and every page above it, stopping at a loop */
    private static function chainOf($pageId, $parents)
    {
        $chain = array();
        $cursor = $pageId;
        while (is_string($cursor) && array_key_exists($cursor, $parents) && !isset($chain[$cursor])) {
            $chain[$cursor] = true;
            $cursor = $parents[$cursor];
        }
        return $chain;
    }

    public static function isOrphan($record, $items, $parents = null)
    {
        if ($parents === null) {
            $parents = self::parentsOf($items);
        }
        $metadata = self::metadataOf($record);
        if (isset($metadata['visibility']) && $metadata['visibility'] === 'everywhere') {
            return false;
        }
        return !(isset($metadata['page']) && is_string($metadata['page']) && array_key_exists($metadata['page'], $parents));
    }

    /** the default list order: order, then id by code point */
    private static function byOrderThenId($a, $b)
    {
        $oa = self::field($a, 'order');
        $ob = self::field($b, 'order');
        $oa = is_int($oa) ? $oa : 0;
        $ob = is_int($ob) ? $ob : 0;
        if ($oa !== $ob) {
            return $oa < $ob ? -1 : 1;
        }
        return strcmp((string) self::field($a, 'id'), (string) self::field($b, 'id'));
    }

    /**
     * The records each region shows on a page.
     *
     * @param array $records the region index items
     * @param array $items the site.json outline
     * @param string|null $pageId the page, or null for one not in the outline
     * @return array region name => records in order (names with none left out)
     */
    public static function forPage($records, $items, $pageId)
    {
        $parents = self::parentsOf($items);
        $chain = is_string($pageId) && array_key_exists($pageId, $parents)
            ? self::chainOf($pageId, $parents)
            : array();
        $out = array();
        foreach (is_array($records) ? $records : array() as $record) {
            $metadata = self::metadataOf($record);
            $name = isset($metadata['region']) ? $metadata['region'] : null;
            if (!is_string($name) || $name === '') {
                continue;
            }
            $visibility = isset($metadata['visibility']) ? $metadata['visibility'] : null;
            if (!in_array($visibility, self::$visibilities, true)) {
                continue;
            }
            if (self::isOrphan($record, $items, $parents)) {
                continue;
            }
            if ($visibility === 'everywhere') {
                $shows = true;
            } elseif ($visibility === 'page') {
                $shows = $metadata['page'] === $pageId;
            } else {
                $shows = isset($chain[$metadata['page']]);
            }
            if ($shows) {
                $out[$name][] = $record;
            }
        }
        foreach ($out as $name => $list) {
            usort($list, array('Regions', 'byOrderThenId'));
            $out[$name] = $list;
        }
        return $out;
    }

    /** the ids of the orphan records, sorted */
    public static function orphans($records, $items)
    {
        $parents = self::parentsOf($items);
        $ids = array();
        foreach (is_array($records) ? $records : array() as $record) {
            if (self::isOrphan($record, $items, $parents)) {
                $ids[] = (string) self::field($record, 'id');
            }
        }
        sort($ids, SORT_STRING);
        return $ids;
    }

    /** the id a page-based region becomes: region- + 32 hex of sha256 */
    public static function movedRegionId($name, $pageId)
    {
        return 'region-' . substr(hash('sha256', $name . "\n" . $pageId), 0, 32);
    }

    /** the page ids under one region name, in order */
    private static function pageIdsOf($value)
    {
        if (is_string($value)) {
            return $value === '' ? array() : array($value);
        }
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        $ids = array();
        if (is_array($value)) {
            foreach ($value as $id) {
                if (is_string($id) && $id !== '') {
                    $ids[] = $id;
                }
            }
        }
        return $ids;
    }

    private static function mapOf($manifest)
    {
        if (!is_object($manifest) || !isset($manifest->metadata) || !is_object($manifest->metadata)
            || !isset($manifest->metadata->theme) || !is_object($manifest->metadata->theme)
            || !isset($manifest->metadata->theme->regions)) {
            return null;
        }
        $map = $manifest->metadata->theme->regions;
        if ($map instanceof stdClass) {
            return get_object_vars($map);
        }
        return is_array($map) && ($map === array() || !array_is_list($map)) ? $map : null;
    }

    /** does this site still have page-based regions to move? */
    public static function hasPageRegions($manifest)
    {
        $map = self::mapOf($manifest);
        if ($map === null) {
            return false;
        }
        foreach ($map as $value) {
            if (count(self::pageIdsOf($value)) > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * Move page-based regions to region records.
     *
     * @param object $manifest the site's outline (site.json as objects)
     * @param callable $readPage function ($item) => the page's HTML
     * @param callable $saveManifest function () that writes site.json
     * @param JosIndexStorage $storage the region type's storage
     * @return int how many records were saved (0: not touched)
     */
    public static function movePageRegions($manifest, $readPage, $saveManifest, $storage)
    {
        if (!self::hasPageRegions($manifest)) {
            return 0;
        }
        $map = self::mapOf($manifest);
        $items = isset($manifest->items) && is_array($manifest->items) ? $manifest->items : array();
        $byId = array();
        foreach ($items as $item) {
            if (is_object($item) && isset($item->id) && is_string($item->id)) {
                $byId[$item->id] = $item;
            }
        }
        $moved = array();
        foreach ($map as $name => $value) {
            $name = (string) $name;
            $length = mb_strlen($name, 'UTF-8');
            if ($length < 1 || $length > self::NAME_MAX) {
                continue;
            }
            $order = 0;
            foreach (self::pageIdsOf($value) as $pageId) {
                if (!isset($byId[$pageId])) {
                    continue;
                }
                $item = $byId[$pageId];
                $title = isset($item->title) && is_string($item->title) ? mb_substr($item->title, 0, self::TITLE_MAX, 'UTF-8') : '';
                $content = call_user_func($readPage, $item);
                $storage->put(array(
                    'id' => self::movedRegionId($name, $pageId),
                    'title' => $title !== '' ? $title : $name,
                    'order' => $order,
                    'metadata' => array('region' => $name, 'visibility' => 'everywhere', 'page' => null),
                    'content' => is_string($content) ? $content : '',
                ), array('scope' => 'site'));
                $moved[] = $item;
                $order++;
            }
        }
        foreach ($moved as $item) {
            if (!isset($item->metadata) || !is_object($item->metadata)) {
                $item->metadata = new stdClass();
            }
            $item->metadata->published = false;
            $item->metadata->hideInMenu = true;
        }
        $manifest->metadata->theme->regions = new stdClass();
        call_user_func($saveManifest);
        return count($moved);
    }

    /**
     * Move a loaded HAXCMSSite's page-based regions, if it has any. Callers
     * hold the site's write lock (SiteApiRouter does, before a site API write).
     */
    public static function moveSitePageRegions($site)
    {
        if (!is_object($site) || !isset($site->manifest) || !self::hasPageRegions($site->manifest)) {
            return 0;
        }
        $registry = new EntityRegistry($site);
        $definition = $registry->getDefinition('region');
        if (!$definition) {
            return 0;
        }
        $storage = new JosIndexStorage($definition, array('site' => $site));
        return self::movePageRegions(
            $site->manifest,
            function ($item) use ($site) {
                $content = $site->getPageContent($item);
                return is_string($content) ? $content : '';
            },
            function () use ($site) {
                $site->manifest->save();
            },
            $storage
        );
    }
}
