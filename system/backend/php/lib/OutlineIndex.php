<?php
/**
 * Lookup maps for one saveOutline request (haxtheweb/issues#3293).
 *
 * saveOutline looks pages up by id and checks slugs for uniqueness once or
 * more per page it saves. Each of those scanned every page in the outline,
 * so a save cost grew with the square of the page count. An OutlineIndex
 * answers the same questions from maps.
 *
 * Invariant: every answer is the one the scan would give, for the outline
 * as it is at that moment. The index never decides anything itself:
 * - by id: used only while every page id is a distinct string. Otherwise,
 *   and for an id that is not a string, the scan answers. A hit is checked
 *   against the live outline before it is returned; a page that moved, was
 *   replaced or is gone rebuilds the map, and so does any change in the
 *   number of pages. saveOutline detaches the index while it swaps the
 *   manifest's items for a write (flushPending).
 * - by slug: only while saveOutline's item loop runs (enableSlugs /
 *   disableSlugs). Candidates come back in outline order and are checked
 *   against their live slug with ==, so the uniqueness loop is replayed step
 *   for step, with the same numbering and the same "this page already has
 *   it" early return. Slugs PHP's == may compare as numbers (numeric
 *   strings) and slugs that are not strings are always compared with ==.
 *   Between two lookups only the page being saved changes its slug, so the
 *   page of the previous lookup and the current one are re-read each time.
 * - check mode (HAXCMS_OUTLINE_INDEX_CHECK=1, on by default under PHPUnit):
 *   every answer is also computed by the scan and a difference throws, so
 *   the test suites prove the two agree.
 * - HAXCMS_OUTLINE_INDEX=off turns the index off; every lookup scans.
 *
 * Mirrors src/lib/outlineIndex.js in haxcms-nodejs.
 */
class OutlineIndex
{
    public $site;
    public $check = false;
    // id map
    private $count = -1;
    private $byId = null;
    private $idsUsable = false;
    // slug index (item loop only)
    private $slugsEnabled = false;
    private $slugCount = -1;
    // ordinal position => key in the items array, and back
    private $slugKeys = null;
    private $slugPosOfKey = null;
    // slug (non-numeric string) => ascending ordinal positions
    private $bySlug = null;
    // ordinal positions whose slug == may compare loosely
    private $looseSlugs = null;
    private $indexedSlug = null;
    private $indexedItem = null;
    private $lastPage = null;

    public function __construct($site)
    {
        $this->site = $site;
        $this->check = self::checking();
    }

    public static function enabled()
    {
        return getenv('HAXCMS_OUTLINE_INDEX') !== 'off';
    }

    public static function checking()
    {
        $flag = getenv('HAXCMS_OUTLINE_INDEX_CHECK');
        if ($flag === '1') {
            return true;
        }
        if ($flag === '0') {
            return false;
        }
        return defined('PHPUNIT_COMPOSER_INSTALL') || defined('__PHPUNIT_PHAR__');
    }

    private function &liveItems()
    {
        $empty = null;
        if (!isset($this->site->manifest) || !is_object($this->site->manifest) || !is_array($this->site->manifest->items)) {
            return $empty;
        }
        return $this->site->manifest->items;
    }

    /** rebuild the id map; whether it can answer */
    private function rebuildIds(): bool
    {
        $items = &$this->liveItems();
        $this->byId = array();
        $this->idsUsable = is_array($items);
        $this->count = is_array($items) ? count($items) : -1;
        if (!is_array($items)) {
            return false;
        }
        foreach ($items as $key => $item) {
            if (!is_object($item) || !isset($item->id) || !is_string($item->id) || isset($this->byId[$item->id])) {
                $this->idsUsable = false;
                $this->byId = null;
                return false;
            }
            $this->byId[$item->id] = array($key, $item);
        }
        return true;
    }

    /**
     * The [key, item] entry for a string id, false when no page has it, or
     * null when the map cannot answer.
     */
    public function entryFor($id)
    {
        $items = &$this->liveItems();
        $count = is_array($items) ? count($items) : -1;
        if ($this->idsUsable && $this->byId !== null && $count === $this->count + 1) {
            // one page appended (manifest->addItem): index just that one. A
            // page that replaced one already indexed is caught when its id is
            // looked up
            $key = array_key_last($items);
            $item = $items[$key];
            $this->count = $count;
            if (!is_object($item) || !isset($item->id) || !is_string($item->id) || isset($this->byId[$item->id])) {
                $this->idsUsable = false;
                $this->byId = null;
            } else {
                $this->byId[$item->id] = array($key, $item);
            }
        } elseif ($count !== $this->count) {
            $this->rebuildIds();
        }
        if (!$this->idsUsable) {
            return null;
        }
        if (!isset($this->byId[$id])) {
            return false;
        }
        $entry = $this->byId[$id];
        if (!array_key_exists($entry[0], $items) || $items[$entry[0]] !== $entry[1]) {
            // moved or replaced since the map was built
            if (!$this->rebuildIds()) {
                return null;
            }
            return isset($this->byId[$id]) ? $this->byId[$id] : false;
        }
        return $entry;
    }

    /** HAXCMSSite::loadNode($uuid) */
    public function loadNode($uuid, callable $scan)
    {
        if (!is_string($uuid)) {
            return $scan();
        }
        if ($uuid === '') {
            // loadNode never matches an empty id
            $answer = false;
        } else {
            $entry = $this->entryFor($uuid);
            if ($entry === null) {
                return $scan();
            }
            $answer = $entry === false ? false : $entry[1];
        }
        if ($this->check && $scan() !== $answer) {
            throw new RuntimeException('OutlineIndex mismatch: loadNode(' . $uuid . ')');
        }
        return $answer;
    }

    /** JSONOutlineSchema::getItemById($id) (===) */
    public function getItemById($id, callable $scan)
    {
        if (!is_string($id)) {
            return $scan();
        }
        $entry = $this->entryFor($id);
        if ($entry === null) {
            return $scan();
        }
        $answer = $entry === false ? false : $entry[1];
        if ($this->check && $scan() !== $answer) {
            throw new RuntimeException('OutlineIndex mismatch: getItemById(' . $id . ')');
        }
        return $answer;
    }

    /** the key HAXCMSSite::updateNode would replace, false for none, null: scan */
    public function keyFor($id)
    {
        if (!is_string($id)) {
            return null;
        }
        $entry = $this->entryFor($id);
        if ($entry === null) {
            return null;
        }
        return $entry === false ? false : $entry[0];
    }

    public function enableSlugs()
    {
        $this->slugsEnabled = true;
        $this->bySlug = null;
        $this->lastPage = null;
    }

    public function disableSlugs()
    {
        $this->slugsEnabled = false;
        $this->bySlug = null;
        $this->slugKeys = null;
        $this->slugPosOfKey = null;
        $this->looseSlugs = null;
        $this->indexedSlug = null;
        $this->indexedItem = null;
        $this->lastPage = null;
    }

    /** a slug PHP's == only ever matches by identical string */
    private static function exactSlug($slug)
    {
        return is_string($slug) && !is_numeric($slug);
    }

    private function addSlugPosition($pos)
    {
        $items = &$this->liveItems();
        $item = $items[$this->slugKeys[$pos]];
        $slug = is_object($item) && isset($item->slug) ? $item->slug : null;
        $this->indexedItem[$pos] = $item;
        $this->indexedSlug[$pos] = $slug;
        if (self::exactSlug($slug)) {
            if (!isset($this->bySlug[$slug])) {
                $this->bySlug[$slug] = array();
            }
            self::insertSorted($this->bySlug[$slug], $pos);
        } else {
            self::insertSorted($this->looseSlugs, $pos);
        }
    }

    private function removeSlugPosition($pos)
    {
        $slug = $this->indexedSlug[$pos];
        if (self::exactSlug($slug)) {
            if (isset($this->bySlug[$slug])) {
                $at = array_search($pos, $this->bySlug[$slug], true);
                if ($at !== false) {
                    array_splice($this->bySlug[$slug], $at, 1);
                }
            }
        } else {
            $at = array_search($pos, $this->looseSlugs, true);
            if ($at !== false) {
                array_splice($this->looseSlugs, $at, 1);
            }
        }
    }

    private function rebuildSlugs()
    {
        $items = &$this->liveItems();
        $this->slugKeys = array_keys($items);
        $this->slugPosOfKey = array_flip($this->slugKeys);
        $this->slugCount = count($items);
        $this->bySlug = array();
        $this->looseSlugs = array();
        $this->indexedSlug = array();
        $this->indexedItem = array();
        for ($pos = 0; $pos < $this->slugCount; $pos++) {
            $this->addSlugPosition($pos);
        }
    }

    /**
     * Bring the slug index up to date: pages appended since are added, and
     * the pages whose slug may have changed since their last lookup are
     * re-read. false: the index cannot answer.
     */
    private function syncSlugs($page)
    {
        $items = &$this->liveItems();
        if (!is_array($items)) {
            return false;
        }
        // the page being saved is found by id: without the id map its slug
        // could not be re-read, so the slug index does not answer
        $this->entryFor('');
        if (!$this->idsUsable) {
            return false;
        }
        $count = count($items);
        if ($this->bySlug === null || $count < $this->slugCount) {
            $this->rebuildSlugs();
        } elseif ($count > $this->slugCount) {
            // pages appended (manifest->addItem): their keys follow the last
            // indexed one in iteration order
            $keys = $count === $this->slugCount + 1
                ? array($count - 1 => array_key_last($items))
                : array_keys($items);
            for ($pos = $this->slugCount; $pos < $count; $pos++) {
                $this->slugKeys[$pos] = $keys[$pos];
                $this->slugPosOfKey[$keys[$pos]] = $pos;
            }
            $from = $this->slugCount;
            $this->slugCount = $count;
            for ($pos = $from; $pos < $count; $pos++) {
                $this->addSlugPosition($pos);
            }
        }
        // between two lookups only the page being saved changes its slug: the
        // one before it got its final slug after its last lookup, so re-read it
        if ($this->lastPage !== null && $this->lastPage !== $page) {
            $this->touch($this->lastPage);
        }
        if (is_object($page)) {
            $this->touch($page);
            $this->lastPage = $page;
        }
        return true;
    }

    /** re-read the slug of a page that may have changed since it was indexed */
    private function touch($page)
    {
        if ($this->bySlug === null || !isset($page->id) || !is_string($page->id)) {
            return;
        }
        $entry = $this->entryFor($page->id);
        if (!$entry || $entry[1] !== $page) {
            return;
        }
        if (!isset($this->slugPosOfKey[$entry[0]])) {
            return;
        }
        $pos = $this->slugPosOfKey[$entry[0]];
        $slug = isset($page->slug) ? $page->slug : null;
        if ($this->indexedItem[$pos] === $page && $this->indexedSlug[$pos] === $slug) {
            return;
        }
        $this->removeSlugPosition($pos);
        $this->addSlugPosition($pos);
    }

    /**
     * ordinal positions, ascending, of the pages whose slug == $candidate
     * (a string), read from the live outline; null: rebuild needed
     */
    private function candidates($candidate)
    {
        $items = &$this->liveItems();
        $exact = self::exactSlug($candidate) && isset($this->bySlug[$candidate]) ? $this->bySlug[$candidate] : array();
        $loose = $this->looseSlugs;
        $merged = array();
        $a = 0;
        $b = 0;
        $na = count($exact);
        $nb = count($loose);
        while ($a < $na || $b < $nb) {
            if ($b >= $nb || ($a < $na && $exact[$a] < $loose[$b])) {
                $pos = $exact[$a++];
            } else {
                $pos = $loose[$b++];
            }
            $key = $this->slugKeys[$pos];
            if (!array_key_exists($key, $items) || $items[$key] !== $this->indexedItem[$pos]) {
                return null;
            }
            $item = $items[$key];
            if ($candidate == $item->slug) {
                $merged[] = $pos;
            }
        }
        return $merged;
    }

    /**
     * The uniqueness loop of getUniqueSlugName, from maps: the slug the scan
     * would return, or null when the index cannot answer.
     */
    public function uniqueSlug($slug, $rSlug, $page, callable $scan)
    {
        if (!$this->slugsEnabled || !$this->syncSlugs($page)) {
            return null;
        }
        $answer = $this->replayUniqueSlug($slug, $rSlug, $page);
        if ($answer === null) {
            // an item was replaced in place: rebuild once and replay
            $this->rebuildSlugs();
            if (is_object($page)) {
                $this->touch($page);
            }
            $answer = $this->replayUniqueSlug($slug, $rSlug, $page);
            if ($answer === null) {
                return null;
            }
        }
        if ($this->check) {
            $scanned = $scan();
            if ($scanned !== $answer) {
                throw new RuntimeException('OutlineIndex mismatch: getUniqueSlugName(' . $rSlug . ') ' . $answer . ' != ' . $scanned);
            }
        }
        return $answer;
    }

    private function replayUniqueSlug($slug, $rSlug, $page)
    {
        $items = &$this->liveItems();
        $loop = 0;
        // the scan walks the outline in passes; $after is the position of the
        // last match in this pass
        $after = -1;
        $bumped = false;
        while (true) {
            $list = $this->candidates($rSlug);
            if ($list === null) {
                return null;
            }
            $next = -1;
            foreach ($list as $pos) {
                if ($pos > $after) {
                    $next = $pos;
                    break;
                }
            }
            if ($next === -1) {
                // the rest of this pass matches nothing
                if (!$bumped) {
                    return $rSlug;
                }
                // another pass from the top
                $after = -1;
                $bumped = false;
                continue;
            }
            $item = $items[$this->slugKeys[$next]];
            if ($page != null && $item->id == $page->id) {
                return $rSlug;
            }
            $loop++;
            $rSlug = $slug . '-' . $loop;
            $bumped = true;
            $after = $next;
        }
    }

    private static function insertSorted(array &$list, $value)
    {
        $lo = 0;
        $hi = count($list);
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($list[$mid] < $value) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }
        array_splice($list, $lo, 0, array($value));
    }
}
