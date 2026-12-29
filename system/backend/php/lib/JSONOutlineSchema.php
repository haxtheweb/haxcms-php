<?php
include_once dirname(__FILE__) . '/CanonicalFormat.php';
include_once dirname(__FILE__) . '/HAXCMSCoreLog.php';
/**
 * JSONOutlineSchema - An object for interfacing with the JSON Outline schema
 * specification. @see https://github.com/haxtheweb/json-outline-schema
 * for more details. This provides a simple way of loading outlines, parsing
 * and working with the items in them while writing back to the specification
 * accurately.
 */

include_once 'JSONOutlineSchemaItem.php';
include_once dirname(__FILE__) . '/Licenses.php';

class JSONOutlineSchema implements JsonSerializable
{
    // top-level site.json keys load() reads; items are rebuilt separately.
    // Mirrors JSONOutlineSchema.TOP_LEVEL_KEYS in haxcms-nodejs.
    const TOP_LEVEL_KEYS = array('id', 'title', 'author', 'description', 'license', 'metadata', 'location');
    public $file;
    public $id;
    public $title;
    public $author;
    public $description;
    public $license;
    public $metadata;
    public $items;
    public $location;
    // outlines someone asked to hear about moved pages from (onPagesMoved),
    // with the addresses last read from or written to the file. Kept beside
    // the outline, never on it, so nothing of it can reach site.json
    private static $watched = null;
    /**
     * Establish defaults
     */
    public function __construct()
    {
        $this->file = null;
        $this->id = $this->generateUUID();
        $this->title = 'New site';
        $this->author = '';
        $this->description = '';
        $this->license = 'by-sa';
        $this->metadata = new stdClass();
        $this->items = array();
    }

    /**
     * Security (SEC-ROUTE): what an answer holds of the outline. Where the
     * file is on the server (file) is for this process only and is never part
     * of it, whichever route sends the outline. Mirrors haxcms-nodejs, where
     * the property is not enumerable.
     */
    #[\ReturnTypeWillChange]
    public function jsonSerialize()
    {
        $schema = get_object_vars($this);
        unset($schema['file']);
        return $schema;
    }

    /**
     * Get a reasonable license name from the short hand
     */
    public function getLicenseDetails($all = FALSE)
    {
        $list = HAXCMSLicenses::all();
        if ($all) {
            return $list;
        }
        if (isset($list[$this->license])) {
            return $list[$this->license];
        }
        return array();
    }
    /**
     * Get a new item matching schema standards
     * @return new JSONOutlineSchemaItem Object
     */
    public function newItem()
    {
        $item = new JSONOutlineSchemaItem();
        return $item;
    }
    /**
     * Add an item to the outline
     * @var $item an array of values, keyed to match JSON Outline Schema
     * @return count of items in the array
     */
    public function addItem($item)
    {
        $safeItem = $this->validateItem($item);
        $count = array_push($this->items, $safeItem);
        return $count;
    }
    /**
     * Validate that an item matches JSONOutlineSchemaItem format
     * @var $item JSONOutlineSchemaItem
     * @return JSONOutlineSchemaItem matching the specification
     */
    private function validateItem($item)
    {
        // create a generic schema item
        $tmp = new JSONOutlineSchemaItem();
        // crush the item given into a stdClass object
        $ary = get_object_vars($item);
        foreach ($ary as $key => $value) {
            // only set what the element from spec allows into a new object.
            // property_exists (not isset) so spec keys whose value is null,
            // like a top-level parent, are still copied.
            if (property_exists($tmp, $key)) {
                $tmp->{$key} = $value;
            }
        }
        return $tmp;
    }
    /**
     * Remove an item from the outline if it exists
     * @var $id an id that's in the array of items
     * @return JSONOutlineSchemaItem or FALSE if not found
     */
    public function removeItem($id)
    {
        foreach ($this->items as $key => $item) {
            if (self::sameOutlineId($item->id, $id)) {
                $tmp = $this->items[$key];
                unset($this->items[$key]);
                return $tmp;
            }
        }
        return false;
    }
    /**
     * Update an item in the outline
     * @var $id an id that's in the array of items
     * @return JSONOutlineSchemaItem or FALSE if not found
     */
    public function updateItem($item, $save = false)
    {
        // verify this is a legit item
        $safeItem = $this->validateItem($item);
        foreach ($this->items as $key => $tmpItem) {
            // match the current item's ID to our safeItem passed in
            if (self::sameOutlineId($tmpItem->id, $safeItem->id)) {
                // overwrite the item
                $this->items[$key] = $safeItem;
                // if we save, then we let that return the whole file
                if ($save) {
                    return $this->save();
                }
                // this was successful
                return true;
            }
        }
        // we didn't find a match on the ID to bother saving an update
        return false;
    }
    /**
     * Load a schema from a file
     */
    public function load($location)
    {
        if (file_exists($location)) {
            $this->file = $location;
            $fileData = json_decode(file_get_contents($location));
            // Invariant: a site.json that exists but does not parse is never
            // treated as an empty outline. Loading it throws, so no request
            // can go on to save the default "New site" outline over it
            // (haxcms-nodejs: JSON.parse throws in JSONOutlineSchema.load).
            if (!is_object($fileData)) {
                $refused = new RuntimeException('JSONOutlineSchema: ' . basename($location) . ' is not a valid JSON outline');
                HAXCMSCoreLog::siteRefused($location, $refused);
                throw $refused;
            }
            $vars = get_object_vars($fileData);
            // Security: only the schema's own top-level keys are read from
            // disk; site.json can never set where the manifest is written
            // (file). array_key_exists (not isset) so a declared property
            // that is still null, such as location, is loaded too.
            foreach (self::TOP_LEVEL_KEYS as $key) {
                if (array_key_exists($key, $vars)) {
                    $this->{$key} = $vars[$key];
                }
            }
            // Invariant: after a load, items are exactly the file's. Loading
            // again into the same outline (the site API refreshes it after
            // waiting for the site write lock) must not keep pages the file
            // no longer lists, or a later save would write them back.
            $this->items = array();
            // check for items and escalate to full JSONOutlineSchemaItem object
            // also ensures data matches only what is supported
            if (isset($vars['items'])) {
                foreach ($vars['items'] as $key => $item) {
                    // the id is set from site.json on the next line, so none is generated
                    $newItem = new JSONOutlineSchemaItem('');
                    // ids are strings (see normalizeOutlineId)
                    $newItem->id = self::normalizeOutlineId($item->id);
                    $newItem->indent = $item->indent;
                    $newItem->location = $item->location;
                    // support for legacy spec prior to slug existing
                    $newItem->slug = (isset($item->slug) ? $item->slug : str_replace('pages/', '', str_replace('/index.html','', $item->location)));
                    $newItem->order = $item->order;
                    $newItem->parent = self::normalizeOutlineId($item->parent);
                    $newItem->title = $item->title;
                    $newItem->description = $item->description;
                    // metadata can be anything so whatever
                    $newItem->metadata = $item->metadata;
                    $this->items[$key] = $newItem;
                }
            }
            if (self::$watched !== null && isset(self::$watched[$this])) {
                self::$watched[$this]->pages = self::addressesOf($this->items);
            }
            return true;
        }
        return false;
    }
    /**
     * Get an item by ID
     */
    public function getItemById($id) {
        foreach ($this->items as $item) {
            if ($item->id === $id) {
                return $item;
            }
        }
        return false;
    }
    
    /**
     * Get a key by ID, useful to find previous and next items quickly
     */
    public function getItemKeyById($id) {
        foreach ($this->items as $key => $item) {
            if ($item->id === $id) {
                return $key;
            }
        }
        return false;
    }
    /**
     * Save data back to the file system location
     * (returns the bytes written)
     *
     * @throws RuntimeException when the outline cannot be encoded or written
     */
    public function save($reorder = true)
    {
        // on every save we ensure it's sorted in the right order
        if ($reorder) {
            $this->items = $this->orderTree($this->items);
        }
        // write canonical value types (see normalizeItemValues)
        foreach ($this->items as $key => $item) {
            $this->items[$key] = self::normalizeItemValues($item);
        }
        $this->metadata = self::normalizeSiteMetadata($this->metadata);
        $schema = get_object_vars($this);
        $file = $schema['file'];
        unset($schema['file']);
        // the item objects themselves: JSON writes an item's public properties,
        // so no array copy of every page is made (haxtheweb/issues#3261)
        $schema['items'] = array_values($this->items);
        // Invariant: an outline that cannot be encoded (invalid UTF-8, INF /
        // NAN, nesting too deep) is an error, never a silent no-op: save()
        // throws and site.json is left as it was. Mirrors
        // JSONOutlineSchema.save in haxcms-nodejs. The bytes are the
        // canonical pretty JSON haxcms-nodejs writes too (lib/CanonicalFormat.php,
        // haxtheweb/issues#3394).
        $output = CanonicalFormat::prettyJsonOrFalse($schema);
        if (!is_string($output)) {
            throw new RuntimeException('JSONOutlineSchema: unable to encode ' . basename((string) $file) . ': ' . json_last_error_msg());
        }
        $written = self::writeFileAtomic($file, $output);
        if (self::$watched !== null && isset(self::$watched[$this]) && self::$watched[$this]->pages !== null) {
            $watch = self::$watched[$this];
            $before = $watch->pages;
            $after = self::addressesOf($this->items);
            $watch->pages = $after;
            foreach ($after as $id => $page) {
                if (isset($before[$id]) && $before[$id]['slug'] !== $page['slug']) {
                    ($watch->listener)($before, $after);
                    break;
                }
            }
        }
        return $written;
    }
    /**
     * Hear about pages whose address a save changed (haxtheweb/issues#3580).
     * Called after site.json is written, never when the write failed, with
     * every page's ['slug' => .., 'published' => ..] by id before and after.
     * Ask before load(). The listener must not throw. Mirrors
     * JSONOutlineSchema.onPagesMoved in haxcms-nodejs.
     */
    public function onPagesMoved(callable $listener)
    {
        if (self::$watched === null) {
            self::$watched = new WeakMap();
        }
        self::$watched[$this] = (object) array('listener' => $listener, 'pages' => null);
    }
    /**
     * This outline is read again from the same file as another: whoever hears
     * about that one's moved pages hears about this one's. Ask before load().
     */
    public function reportMovesLike($other)
    {
        if (self::$watched !== null && $other instanceof self && isset(self::$watched[$other])) {
            $this->onPagesMoved(self::$watched[$other]->listener);
        }
    }
    /** Every page's address, and whether visitors could see it, by page id. */
    private static function addressesOf($items)
    {
        $pages = array();
        foreach ($items as $item) {
            $pages[(string) $item->id] = array(
                'slug' => $item->slug,
                'published' => !(isset($item->metadata->published) && $item->metadata->published === false),
            );
        }
        return $pages;
    }
    /**
     * Invariant: a site.json write is atomic. Readers and the next request
     * see either the previous file or the complete new one, never a truncated
     * or half-written file: the data goes to a temp file next to the target
     * (same directory, so the same filesystem), is flushed to disk, and is
     * then renamed over the target. A write that fails at any step throws a
     * RuntimeException, removes the temp file and leaves the previous file as
     * it was. A symlinked target is written through to the file it points at.
     * Mirrors JSONOutlineSchema.writeFileAtomic in haxcms-nodejs.
     *
     * @return int bytes written
     */
    public static function writeFileAtomic($file, $data)
    {
        $target = (string) $file;
        if (is_link($target)) {
            $resolved = realpath($target);
            if ($resolved !== false) {
                $target = $resolved;
            }
        }
        // keep the permissions the file had
        $mode = file_exists($target) ? (@fileperms($target) & 0777) : null;
        $directory = dirname($target);
        $temp = $directory . '/.' . basename($target) . '.' . bin2hex(random_bytes(8)) . '.tmp';
        // 'x': never follow or reuse something already at the temp path
        $handle = @fopen($temp, 'xb');
        if ($handle === false) {
            HAXCMSCoreLog::writeFailed('writing', $target);
            throw new RuntimeException('JSONOutlineSchema: unable to write ' . basename($target));
        }
        $length = strlen($data);
        $written = 0;
        $failed = false;
        while ($written < $length) {
            $bytes = @fwrite($handle, substr($data, $written));
            if ($bytes === false || $bytes === 0) {
                $failed = true;
                break;
            }
            $written += $bytes;
        }
        if (!$failed && @fflush($handle) === false) {
            $failed = true;
        }
        // flush to disk (a full disk can surface only here); a stream that
        // cannot fsync (not a plain file) is skipped
        if (!$failed && function_exists('fsync')) {
            $meta = stream_get_meta_data($handle);
            if (@fsync($handle) === false && $meta['wrapper_type'] === 'plainfile') {
                $failed = true;
            }
        }
        if (@fclose($handle) === false) {
            $failed = true;
        }
        if (!$failed && $mode !== null) {
            @chmod($temp, $mode);
        }
        if ($failed || !@rename($temp, $target)) {
            HAXCMSCoreLog::writeFailed('writing', $target);
            @unlink($temp);
            throw new RuntimeException('JSONOutlineSchema: unable to write ' . basename($target));
        }
        if (class_exists('HAXCMSPluginTrace', false)) {
            HAXCMSPluginTrace::file('write', $target);
        }
        return $written;
    }
    /**
     * Whether two outline ids are the same id. Ids are opaque: two strings
     * match only when they are identical (PHP's == would also match " 4 "
     * with "4" and "01" with "1"; JavaScript's == used by haxcms-nodejs
     * does not). Anything else compares loosely, as before.
     *
     * @param mixed $a
     * @param mixed $b
     */
    public static function sameOutlineId($a, $b): bool
    {
        if (is_string($a) && is_string($b)) {
            return $a === $b;
        }
        return $a == $b;
    }
    /**
     * Invariant: an outline item id, and a parent that refers to one, is a
     * string (haxtheweb/json-outline-schema: id is a string, parent an id or
     * null). A hand-made site.json may hold integers (7); load() and every
     * save turn an integer into its decimal string ("7") so ids always
     * compare as strings. Only integers both backends read exactly (up to
     * 2^53 - 1) are converted; anything else (null, "", a string, a
     * fraction) is returned unchanged. Mirrors
     * JSONOutlineSchema.normalizeOutlineId in haxcms-nodejs.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function normalizeOutlineId($value)
    {
        $max = 9007199254740991;
        if (is_int($value) && $value >= -$max && $value <= $max) {
            return (string) $value;
        }
        // json_decode reads 7.0 as a float; JavaScript reads it as 7
        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) <= $max) {
            return (string) (int) $value;
        }
        return $value;
    }
    /**
     * Canonical value types for site.json, per haxtheweb/json-outline-schema:
     * item ids and parents are strings (normalizeOutlineId), top-level parent
     * is null, indent / order / timestamps are integers,
     * published / hideInMenu / hideTitle / locked are booleans, tags and relatedItems are
     * arrays. Older sites stored "1" / "" flags, numeric strings and
     * comma-separated tags; readers keep accepting those, every save writes
     * the canonical form. Meaning is preserved: published is only false for
     * an explicit false / 0 / "0" / "false" / "no" / "off" (matching
     * SiteRouteUtils::isMetadataBooleanFalse and the front end's
     * `published !== false`), hideInMenu / locked are only true for an
     * explicit true / 1 / "1" / "true" / "yes" / "on".
     */
    public static function normalizeItemValues($item)
    {
        if (!is_object($item)) {
            return $item;
        }
        if (property_exists($item, 'id')) {
            $item->id = self::normalizeOutlineId($item->id);
        }
        if (property_exists($item, 'parent')) {
            $item->parent = self::normalizeOutlineId($item->parent);
        }
        if (property_exists($item, 'parent') && ($item->parent === '' || $item->parent === false)) {
            $item->parent = null;
        }
        foreach (array('indent', 'order') as $key) {
            if (property_exists($item, $key)) {
                $item->{$key} = self::normalizeInteger($item->{$key});
            }
        }
        if (isset($item->metadata) && (is_object($item->metadata) || is_array($item->metadata))) {
            $isArray = is_array($item->metadata);
            $metadata = $isArray ? $item->metadata : get_object_vars($item->metadata);
            if (array_key_exists('published', $metadata)) {
                $metadata['published'] = !self::isFalseLike($metadata['published']);
            }
            foreach (array('hideInMenu', 'hideTitle', 'locked') as $flag) {
                if (array_key_exists($flag, $metadata)) {
                    $metadata[$flag] = self::isTrueLike($metadata[$flag]);
                }
            }
            foreach (array('created', 'updated') as $stamp) {
                if (array_key_exists($stamp, $metadata)) {
                    $metadata[$stamp] = self::normalizeInteger($metadata[$stamp]);
                }
            }
            foreach (array('tags', 'relatedItems') as $listKey) {
                if (array_key_exists($listKey, $metadata) && !is_null($metadata[$listKey])) {
                    $metadata[$listKey] = self::normalizeList($metadata[$listKey]);
                }
            }
            $item->metadata = $isArray ? $metadata : (object) $metadata;
        }
        return $item;
    }
    /**
     * Canonical site-level metadata: metadata.site.tags as an array and
     * metadata.site.created / updated as integers.
     */
    public static function normalizeSiteMetadata($metadata)
    {
        if (!is_object($metadata) || !isset($metadata->site) || !is_object($metadata->site)) {
            return $metadata;
        }
        if (isset($metadata->site->tags)) {
            $metadata->site->tags = self::normalizeList($metadata->site->tags);
        }
        foreach (array('created', 'updated') as $stamp) {
            if (property_exists($metadata->site, $stamp)) {
                $metadata->site->{$stamp} = self::normalizeInteger($metadata->site->{$stamp});
            }
        }
        return $metadata;
    }
    // A page's order as a number for sorting: a number or a numeric string
    // counts as itself, anything else (missing, null, "x", true) counts as 0.
    // haxcms-nodejs JSONOutlineSchema.orderValue keeps the same rule
    // (tests/fixtures/outline-order-vectors.json), so pages with an unusable
    // order land in the same place on both backends.
    public static function orderValue($order)
    {
        if (is_int($order)) {
            return $order;
        }
        if (is_float($order)) {
            return is_finite($order) ? $order : 0;
        }
        if (is_string($order) && preg_match('/^[ \t\n\r\v\f]*[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?[ \t\n\r\v\f]*$/', $order)) {
            $value = (float) trim($order, " \t\n\r\v\f");
            return is_finite($value) ? $value : 0;
        }
        return 0;
    }
    // signed comparator (<0, 0, >0) by order; equal orders keep their place
    public static function compareByOrder($a, $b)
    {
        return self::orderValue($a->order ?? null) <=> self::orderValue($b->order ?? null);
    }
    private static function normalizeInteger($value)
    {
        if (is_string($value) && preg_match('/^-?[0-9]+$/', trim($value))) {
            return (int) trim($value);
        }
        if (is_float($value) && floor($value) == $value) {
            return (int) $value;
        }
        return $value;
    }
    private static function isFalseLike($value)
    {
        if ($value === false || $value === 0) {
            return true;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), array('0', 'false', 'no', 'off'), true);
        }
        return false;
    }
    private static function isTrueLike($value)
    {
        if ($value === true || $value === 1) {
            return true;
        }
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), array('1', 'true', 'yes', 'on'), true);
        }
        return false;
    }
    /**
     * Comma-separated string or array -> array of trimmed, non-empty, unique strings.
     */
    private static function normalizeList($value)
    {
        $parts = is_array($value) ? $value : (is_object($value) ? array_values(get_object_vars($value)) : explode(',', (string) $value));
        $list = array();
        foreach ($parts as $part) {
            if (is_scalar($part)) {
                $part = trim((string) $part);
                if ($part !== '' && !in_array($part, $list, true)) {
                    $list[] = $part;
                }
            }
        }
        return $list;
    }
    /**
     * Pages in the order a reader meets them: top-level pages by order, each
     * followed by its sub-pages by order, all the way down. The order pages
     * are stored in is not this order (a sub-page whose order is lower than
     * its parent's is stored ahead of it), so anything that needs "the page
     * before" or "the first page" asks here (haxtheweb/issues#3593). Kept
     * identical in haxcms-nodejs (JSONOutlineSchema.readingOrder), checked on
     * both sides with tests/fixtures/reading-order-vectors.json.
     *
     * A page whose parent is missing, or is itself, counts as top-level. Pages
     * with the same order keep the place they are stored in. Every page comes
     * out exactly once: pages only reachable through a loop of parents follow
     * the rest, in stored order.
     */
    public static function readingOrder($items)
    {
        $list = array();
        if (is_array($items) || is_object($items)) {
            foreach ($items as $item) {
                if (is_object($item)) {
                    $list[] = $item;
                }
            }
        }
        $idOf = function ($item) {
            $id = $item->id ?? '';
            return is_scalar($id) ? (string) $id : '';
        };
        $known = array();
        foreach ($list as $item) {
            $known[$idOf($item)] = true;
        }
        $roots = array();
        $children = array();
        foreach ($list as $item) {
            $parent = $item->parent ?? null;
            $parentId = is_scalar($parent) ? (string) $parent : '';
            if ($parent === null || $parentId === '' || $parentId === $idOf($item) || !isset($known[$parentId])) {
                $roots[] = $item;
                continue;
            }
            $children[$parentId][] = $item;
        }
        // usort is stable from PHP 8.0, so equal orders keep their stored place
        $byOrder = function ($pages) {
            usort($pages, array(__CLASS__, 'compareByOrder'));
            return $pages;
        };
        $sorted = array();
        $placed = array();
        // a stack, not recursion: depth is whatever the outline holds
        $stack = array_reverse($byOrder($roots));
        while (count($stack) > 0) {
            $item = array_pop($stack);
            $key = spl_object_id($item);
            if (isset($placed[$key])) {
                continue;
            }
            $placed[$key] = true;
            $sorted[] = $item;
            $id = $idOf($item);
            if (isset($children[$id])) {
                foreach (array_reverse($byOrder($children[$id])) as $child) {
                    $stack[] = $child;
                }
            }
        }
        foreach ($list as $item) {
            $key = spl_object_id($item);
            if (!isset($placed[$key])) {
                $placed[$key] = true;
                $sorted[] = $item;
            }
        }
        return $sorted;
    }
    /**
     * Organize the items based on tree order. This makes front end navigation line up correctly
     */
    public function orderTree($items)
    {
        $sorted = array();
        // do an initial by order
        usort($items, array(__CLASS__, 'compareByOrder'));
        $childIndex = $this->buildChildIndex($items);
        if ($childIndex !== null) {
            $placed = array();
            $this->orderRecurseIndexed($items, $sorted, $placed, $childIndex);
        } else {
            $this->orderRecurse($items, $sorted);
        }
        // sanity check, should always be equal
        if (count($sorted) == count($items)) {
            return $sorted;
        }
        // if it bombed just pass it through... again, sanity
        return $items;
    }
    /**
     * Sort a JOS
     */
    private function orderRecurse(
        $currentItems,
        &$sorted = array(),
        &$idList = array()
    ) {
        foreach ($currentItems as $item) {
            // strict: array_search() returns 0 for the first id placed, which
            // !array_search() read as "not placed yet", so that page was
            // placed twice, the count check below failed and site.json was
            // written unsorted (the NodeJS backend never had this)
            if (!in_array($item->id, $idList, true)) {
                array_push($idList, $item->id);
                array_push($sorted, $item);
                $children = array();
                foreach ($this->items as $child) {
                    if ($child->parent == $item->id) {
                        array_push($children, $child);
                    }
                }
                // sort the kids
                usort($children, array(__CLASS__, 'compareByOrder'));
                
                // only walk deeper if there were children for this page
                if (count($children) > 0) {
                    $this->orderRecurse($children, $sorted, $idList);
                }
            }
        }
    }
    /**
     * Parent id => children (in $this->items order) for orderRecurseIndexed,
     * so each page's children are a lookup instead of a scan of every item
     * (orderRecurse is O(n^2): 26ms at 1,000 pages, 226ms at 3,000, and it
     * runs on every manifest save).
     *
     * Returns null unless every id (in $this->items and in the list being
     * ordered) is a non-empty, non-numeric string and every parent is a
     * string or null. Only then do orderRecurse's loose == and strict
     * in_array match exact string comparison (PHP 8 compares two numeric
     * strings as numbers), so the result is identical; anything else takes
     * the original orderRecurse path unchanged. Mirrors
     * JSONOutlineSchema.buildChildIndex in haxcms-nodejs.
     */
    private function buildChildIndex($items)
    {
        foreach ($items as $item) {
            if (!is_object($item) || !$this->isIndexableId($item->id ?? null)) {
                return null;
            }
        }
        $childIndex = array();
        foreach ($this->items as $item) {
            if (!is_object($item) || !$this->isIndexableId($item->id ?? null)) {
                return null;
            }
            $parent = $item->parent ?? null;
            if ($parent === null) {
                continue;
            }
            if (!is_string($parent)) {
                return null;
            }
            $childIndex[$parent][] = $item;
        }
        return $childIndex;
    }
    /**
     * An id that compares the same under ==, === and as an array key.
     */
    private function isIndexableId($id)
    {
        return is_string($id) && $id !== '' && !is_numeric($id);
    }
    /**
     * orderRecurse with the child scan replaced by a $childIndex lookup and
     * the placed-id list by an isset map. Same visiting order, same output.
     */
    private function orderRecurseIndexed(
        $currentItems,
        &$sorted,
        &$placed,
        &$childIndex
    ) {
        foreach ($currentItems as $item) {
            if (!isset($placed[$item->id])) {
                $placed[$item->id] = true;
                array_push($sorted, $item);
                if (!empty($childIndex[$item->id])) {
                    // copy-on-assign: sorting $children leaves the index alone
                    $children = $childIndex[$item->id];
                    usort($children, array(__CLASS__, 'compareByOrder'));
                    $this->orderRecurseIndexed($children, $sorted, $placed, $childIndex);
                }
            }
        }
    }
    /**
     * Generate a UUID
     */
    private function generateUUID()
    {
        // Security (SEC-EXPORT): use a CSPRNG (random_bytes) instead of mt_rand so
        // identifiers are not predictable, matching SiteRouteUtils::generateUUID.
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
