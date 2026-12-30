<?php
/**
 * Old page addresses that still work (haxtheweb/issues#3580): the redirects
 * entity, where a path leads, and what a moved page leaves behind.
 * Spec and conformance cases (redirects.json):
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#redirects-the-redirects-entity
 * Mirrors haxcms-nodejs src/lib/siteRedirects.js.
 *
 * Invariants:
 * - redirects are stored only through ConfigStorage at site scope
 *   (<site>/_config/settings/redirects.json). The file is public, so an entry never
 *   says who made it or when;
 * - an automatic redirect names a page of the same site by its id, never an
 *   address, so it can't leave the site and never makes a chain;
 * - an address that leaves the site is http(s) with a plain host, and only
 *   ever comes from what was stored, never from the request;
 * - a page always wins over a redirect at its address;
 * - a move is recorded after site.json is written, and a failure to record
 *   it is logged, never the save's failure;
 * - an imported page's old addresses are kept once, when the site is made, on
 *   a private site too: they were public where the page came from. The import
 *   names paths only, never where they lead;
 * - a private site records no moves: its addresses are not for visitors, and
 *   this file is public. What it holds already stays;
 * - a redirect to a page that is unpublished or gone answers exactly as no
 *   redirect does, so it never says that the page exists.
 */
include_once dirname(__FILE__) . '/EntityRegistry.php';
include_once dirname(__FILE__) . '/ConfigStorage.php';
include_once dirname(__FILE__) . '/ConfigDocument.php';
include_once dirname(__FILE__) . '/StorageResolver.php';
include_once dirname(__FILE__) . '/HAXCMSCoreLog.php';

class SiteRedirectsException extends RuntimeException
{
    public $errorCode;
    public $status = 400;

    public function __construct($errorCode, $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
        $this->errorCode = $errorCode;
    }
}

class SiteRedirects
{
    const KEY = 'redirects';
    const SOURCES = array('auto', 'import', 'manual');
    const MAX_ENTRIES = 1000;
    const MAX_PATH_LENGTH = 512;
    // a config document holds 262144 bytes; every entry is counted as its
    // text plus more than its JSON around it takes
    const MAX_BYTES = 240000;
    const ENTRY_BYTES = 100;
    const NOT_IN_A_PATH = '/[\x00-\x1f\x7f\\\\?#<>"]/';
    const HTTP_URL = '~^https?://[A-Za-z0-9.-]+(?::[0-9]{1,5})?(?:[/?#][^\x00-\x20\x7f"<>\\\\]*)?$~iD';

    private static function isText($value)
    {
        return is_string($value) && $value !== '';
    }

    /**
     * A page address as redirects keep it: without its outer slashes. Null
     * when it can't be the address of a page.
     */
    public static function normalizePath($value)
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || preg_match(self::NOT_IN_A_PATH, $value) === 1) {
            return null;
        }
        $path = preg_replace('~^/~', '', $value);
        $path = preg_replace('~/$~D', '', $path);
        if ($path === '' || mb_strlen($path, 'UTF-8') > self::MAX_PATH_LENGTH) {
            return null;
        }
        $segments = explode('/', $path);
        if ($segments[0] === 'files' || strpos($segments[0], '_') === 0 || strpos($segments[0], '.') === 0) {
            return null;
        }
        foreach ($segments as $segment) {
            if (in_array($segment, array('', '.', '..', 'x'), true)) {
                return null;
            }
        }
        return $path;
    }

    /** The path a request asks for: decoded once, then as normalizePath. */
    public static function pathFromRequest($value)
    {
        $value = (string) $value;
        // not valid percent-encoding
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $value) === 1) {
            return null;
        }
        return self::normalizePath(rawurldecode($value));
    }

    /** The rule one entry breaks, or null. */
    private static function entryProblem($entry)
    {
        if (!is_array($entry) || !in_array($entry['source'] ?? null, self::SOURCES, true)) {
            return 'is not a redirect';
        }
        $from = $entry['from'] ?? null;
        if (!self::isText($from) || self::normalizePath($from) !== $from) {
            return "has a path that is not a page's address";
        }
        $toItem = array_key_exists('item', $entry);
        if ($toItem === array_key_exists('url', $entry)) {
            return 'leads to a page or to an address, one of them';
        }
        if ($toItem) {
            return self::isText($entry['item']) ? null : 'does not name a page';
        }
        if ($entry['source'] === 'auto') {
            return 'is automatic, so it leads to a page';
        }
        return is_string($entry['url']) && preg_match(self::HTTP_URL, $entry['url']) === 1
            ? null
            : 'has an address that is not http or https';
    }

    /** Throws invalid-redirects when the list breaks a rule. */
    private static function checkRedirects(array $redirects)
    {
        $seen = array();
        foreach (array_values($redirects) as $i => $entry) {
            // "k" keeps a path that is a whole number from becoming a list position
            $problem = isset($seen['k' . $entry['from']]) ? 'has a path that is there already' : self::entryProblem($entry);
            if ($problem !== null) {
                throw new SiteRedirectsException('invalid-redirects', 'redirect ' . ($i + 1) . ' ' . $problem);
            }
            $seen['k' . $entry['from']] = true;
        }
    }

    private static function definition($site)
    {
        $registry = new EntityRegistry($site);
        return $registry->getDefinition('redirects');
    }

    private static function storageFor($site)
    {
        return new ConfigStorage(self::definition($site), array(
            'site' => array(
                'siteDirectory' => StorageResolver::siteDirectoryOf($site),
                'id' => StorageResolver::siteUuidOf($site),
            ),
        ));
    }

    /** Save a site's whole list. */
    public static function save($site, array $redirects)
    {
        $document = array('redirects' => $redirects);
        $storageBlock = self::definition($site)->getStorageBlock();
        // the value schema first (invalid-document), then the rules
        $problem = ConfigDocument::shapeProblem($document);
        if ($problem === null) {
            $problem = ConfigDocument::schemaProblem($storageBlock['valueSchema'], $document, 'document', array());
        }
        if ($problem !== null) {
            throw new ConfigStorageException('invalid-document', $problem);
        }
        self::checkRedirects($redirects);
        self::storageFor($site)->update(self::KEY, function () use ($document) {
            return $document;
        });
    }

    /**
     * The site's redirects. A file edited by hand still loads: entries that
     * break a rule are left out, and the first of two with one path counts.
     */
    public static function redirectsOf($site)
    {
        try {
            return self::entriesOf(self::storageFor($site)->read(self::KEY));
        } catch (\Throwable $e) {
            return array();
        }
    }

    // the entries of a stored document that keep the rules
    private static function entriesOf($doc)
    {
        $doc = json_decode(json_encode($doc), true);
        $out = array();
        $seen = array();
        foreach (is_array($doc) && isset($doc['redirects']) && is_array($doc['redirects']) ? $doc['redirects'] : array() as $entry) {
            if (self::entryProblem($entry) !== null || isset($seen['k' . $entry['from']])) {
                continue;
            }
            $seen['k' . $entry['from']] = true;
            $out[] = $entry;
        }
        return $out;
    }

    // a slug as it was saved, compared as a path ("/a" was written by old releases)
    private static function slugOf($page)
    {
        return self::normalizePath($page['slug'] ?? null);
    }

    private static function isPublished($item)
    {
        return !(isset($item->metadata->published) && $item->metadata->published === false);
    }

    /**
     * Where a path leads: ['item' => id, 'slug' => address], ['url' => address]
     * or null.
     * @param array $items the site's pages (objects)
     * @param array $redirects from redirectsOf
     * @param string|null $path from pathFromRequest
     */
    public static function resolve($items, array $redirects, $path)
    {
        $entry = null;
        foreach ($path === null ? array() : $redirects as $r) {
            if ($r['from'] === $path) {
                $entry = $r;
                break;
            }
        }
        // most requests end here, before any page is looked at
        if ($entry === null) {
            return null;
        }
        $target = null;
        foreach ($items as $item) {
            $slug = self::normalizePath($item->slug ?? null);
            if ($slug === $path) {
                return null;
            }
            if ($target === null && isset($entry['item']) && (string) $item->id === $entry['item'] && $slug !== null && self::isPublished($item)) {
                $target = array('item' => $entry['item'], 'slug' => $slug);
            }
        }
        return isset($entry['url']) ? array('url' => $entry['url']) : $target;
    }

    private static function bytesOf($r)
    {
        return strlen($r['from'] . ($r['url'] ?? $r['item'])) + self::ENTRY_BYTES;
    }

    // the oldest automatic redirects make room
    private static function withinLimits(array $redirects)
    {
        $count = count($redirects);
        $size = 0;
        foreach ($redirects as $r) {
            $size += self::bytesOf($r);
        }
        $out = array();
        foreach ($redirects as $r) {
            if (($count > self::MAX_ENTRIES || $size > self::MAX_BYTES) && $r['source'] === 'auto') {
                $count--;
                $size -= self::bytesOf($r);
                continue;
            }
            $out[] = $r;
        }
        return $out;
    }

    /**
     * What pages brought in from another website leave: a redirect at each
     * address they had there. Every page's first address goes ahead of any
     * second one.
     * @param array $items the new site's pages (objects)
     * @param array $pages [['item' => id, 'addresses' => [path, ..]], ..], from
     *   the root of the website each page came from
     * @return array a list that can be stored
     */
    public static function imported($items, array $pages)
    {
        $slugs = array();
        $published = array();
        foreach ($items as $item) {
            $slug = self::normalizePath($item->slug ?? null);
            if ($slug !== null) {
                $slugs['k' . $slug] = true;
            }
            if (self::isPublished($item)) {
                $published['k' . $item->id] = true;
            }
        }
        $left = array();
        $rounds = 0;
        foreach ($pages as $page) {
            $id = $page['item'] ?? null;
            $addresses = $page['addresses'] ?? null;
            if (!self::isText($id) || mb_strlen($id) > 128 || !isset($published['k' . $id]) || !is_array($addresses)) {
                continue;
            }
            $paths = array();
            foreach ($addresses as $address) {
                $path = self::normalizePath($address);
                if ($path !== null && !isset($slugs['k' . $path])) {
                    $paths[] = $path;
                }
            }
            $left[] = array($id, $paths);
            $rounds = max($rounds, count($paths));
        }
        $list = array();
        $seen = array();
        $size = 0;
        for ($round = 0; $round < $rounds; $round++) {
            foreach ($left as list($id, $paths)) {
                $from = $paths[$round] ?? null;
                if ($from === null || isset($seen['k' . $from])) {
                    continue;
                }
                $entry = array('from' => $from, 'item' => $id, 'source' => 'import');
                $size += self::bytesOf($entry);
                if (count($list) === self::MAX_ENTRIES || $size > self::MAX_BYTES) {
                    return $list;
                }
                $seen['k' . $from] = true;
                $list[] = $entry;
            }
        }
        return $list;
    }

    /**
     * A HAX site that is imported brings the old addresses its pages have.
     * @param array $items its pages, as an import answers them
     * @param mixed $doc its redirects file, decoded
     * @return array the pages
     */
    public static function carry(array $items, $doc)
    {
        $at = array();
        foreach ($items as $i => $item) {
            if (is_array($item)) {
                // only what its redirects say
                unset($items[$i]['oldAddresses']);
                if (isset($item['id']) && is_scalar($item['id'])) {
                    $at['k' . $item['id']] = $i;
                }
            }
        }
        foreach (self::entriesOf($doc) as $entry) {
            if (isset($entry['item'], $at['k' . $entry['item']])) {
                $items[$at['k' . $entry['item']]]['oldAddresses'][] = $entry['from'];
            }
        }
        return $items;
    }

    /**
     * Keep the addresses imported pages had. Never throws: the site is made,
     * and redirects that could not be kept must not fail that.
     * @param object $site a site that was just made
     * @param array $pages as imported
     */
    public static function rememberImported($site, array $pages)
    {
        try {
            $list = self::imported($site->manifest->items, $pages);
            if (count($list) > 0) {
                self::save($site, $list);
            }
        } catch (Throwable $e) {
            HAXCMSCoreLog::writeFailed('keeping the old addresses of imported pages in', StorageResolver::siteDirectoryOf($site) . '/_config/settings/redirects.json', $e);
        }
    }

    /**
     * The list after pages moved: each page that was published and has
     * another address now leaves a redirect at its old one.
     * @param array $redirects from redirectsOf
     * @param array $before [id => ['slug' => .., 'published' => ..]]
     * @param array $after [id => ['slug' => ..]]
     * @return array a new list
     */
    public static function recordMoves(array $redirects, array $before, array $after)
    {
        $list = array();
        foreach ($redirects as $r) {
            $list['k' . $r['from']] = $r;
        }
        foreach ($after as $id => $page) {
            $id = (string) $id;
            $was = $before[$id] ?? null;
            $from = self::slugOf($was);
            $now = self::slugOf($page);
            if ($from === $now) {
                continue;
            }
            $at = $now === null ? null : ($list['k' . $now] ?? null);
            if ($at !== null && $at['source'] !== 'manual' && ($at['item'] ?? null) === $id) {
                unset($list['k' . $now]);
            }
            $kept = $from === null ? null : ($list['k' . $from] ?? null);
            if ($from !== null && ($was['published'] ?? null) !== false && !($kept !== null && $kept['source'] === 'manual')) {
                // out and in again, so it is the newest
                unset($list['k' . $from]);
                $list['k' . $from] = array('from' => $from, 'item' => $id, 'source' => 'auto');
            }
        }
        return self::withinLimits(array_values($list));
    }

    // the site's "private" setting, stored as a boolean or as the text of one
    private static function isPrivate($site)
    {
        $value = $site->manifest->metadata->site->settings->private ?? false;
        return $value === true || $value === 'true';
    }

    /**
     * Keep the old addresses of pages a save moved. Never throws: the pages
     * are saved already, and a redirect that could not be kept must not fail
     * that.
     */
    public static function remember($site, array $before, array $after)
    {
        try {
            if (self::isPrivate($site)) {
                return;
            }
            $was = self::redirectsOf($site);
            // a move of unpublished pages only: no file is made for it
            if (self::recordMoves($was, $before, $after) === $was) {
                return;
            }
            // read again inside the site's lock
            self::storageFor($site)->update(self::KEY, function ($doc) use ($before, $after) {
                return array('redirects' => self::recordMoves(self::entriesOf($doc), $before, $after));
            });
        } catch (\Throwable $e) {
            HAXCMSCoreLog::writeFailed('keeping old page addresses in', StorageResolver::siteDirectoryOf($site) . '/_config/settings/redirects.json', $e);
        }
    }

    // a page variant's address: the page's own plus one of these
    const VARIANT = '/^(.*)\.(html|md|json|ya?ml|xml)$/isD';

    private static function hasPageAt($items, $path)
    {
        foreach ($items as $item) {
            if (self::normalizePath($item->slug ?? null) === $path) {
                return true;
            }
        }
        return false;
    }

    /**
     * The address to send a request to, for a path the site has no page at,
     * or null. The way to a page is relative to the address asked for, so it
     * holds wherever the site is served from: its own domain, a folder, a
     * proxy.
     * @param array $items the site's pages (objects)
     * @param array $redirects from redirectsOf
     * @param string $requestPath the path inside the site as it was sent
     *   ("/old/lesson%20one")
     * @param string $query what follows "?", as it was sent
     */
    public static function locationFor($items, array $redirects, $requestPath, $query = '')
    {
        $target = self::resolve($items, $redirects, self::pathFromRequest($requestPath));
        $ending = '';
        if (preg_match(self::VARIANT, $requestPath, $variant) === 1) {
            $pagePath = self::pathFromRequest($variant[1]);
            // the page is there, so its variant is not for a redirect to answer
            if ($pagePath === null || self::hasPageAt($items, $pagePath)) {
                return null;
            }
            if ($target === null) {
                $target = self::resolve($items, $redirects, $pagePath);
                $ending = '.' . strtolower($variant[2]);
                // an address set by hand has no variants
                if (isset($target['url'])) {
                    return null;
                }
            }
        }
        if ($target === null) {
            return null;
        }
        if (isset($target['url'])) {
            return $target['url'];
        }
        $up = count(explode('/', preg_replace('~^/~', '', $requestPath))) - 1;
        return ($up > 0 ? str_repeat('../', $up) : './')
            . implode('/', array_map('rawurlencode', explode('/', $target['slug'])))
            . $ending
            . ($query === '' ? '' : '?' . $query);
    }
}
