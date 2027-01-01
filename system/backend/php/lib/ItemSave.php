<?php
include_once dirname(__FILE__) . '/SanitizeContent.php';
include_once dirname(__FILE__) . '/OutlineUpkeep.php';

/** A page value that can't be saved: the HTTP status, why, and which one. */
class ItemSaveException extends RuntimeException
{
    public $status;
    public $field;
    public $reason;

    public function __construct($status, $message, $field = '', $reason = '')
    {
        parent::__construct($message);
        $this->status = $status;
        $this->field = $field;
        $this->reason = $reason;
    }

    /** what an operation answers for a refused save */
    public function failure()
    {
        $failed = array('status' => $this->status, 'message' => $this->getMessage());
        if ($this->field !== '') {
            $failed['field'] = $this->field;
        }
        if ($this->reason !== '') {
            $failed['reason'] = $this->reason;
        }
        return array('__failed' => $failed);
    }
}

/**
 * Saving one page by its values (haxtheweb/issues#3483): which page
 * operations (operations/saveNodeDetails.php) turn the page into what was asked.
 * It decides nothing about how a page changes: parents, order, slugs, the
 * branch below and the page's files stay with the operations, so a value
 * saved here ends up exactly as that operation leaves it. saveOutline and the
 * content save do not come through here.
 * Spec: https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#saving-one-page
 * Mirrors haxcms-nodejs src/lib/itemSave.js.
 *
 * Invariants:
 * - every value is checked before anything changes, so a refused save
 *   changes nothing
 * - a value the page already has is not a change: sending a whole page back
 *   never moves it, renames it or gives it a new address
 * - order is the page's place among its siblings, counted from 0
 * - a page is never placed under itself or a page below it
 * - a locked page only moves, unless the same save unlocks it
 * - an address another page has is refused
 */
class ItemSave
{
    // name => operation, kind, meta: kept in the page's metadata, in the
    // order they are applied: the title sets the address, so a chosen
    // address follows it
    const FIELDS = array(
        'overridePathauto' => array('operation' => 'setOverridePathauto', 'kind' => 'flag', 'meta' => true),
        'title' => array('operation' => 'setTitle', 'kind' => 'title', 'meta' => false),
        'slug' => array('operation' => 'setSlug', 'kind' => 'slug', 'meta' => false),
        'description' => array('operation' => 'setDescription', 'kind' => 'text', 'meta' => false),
        'tags' => array('operation' => 'setTags', 'kind' => 'list', 'meta' => true),
        'icon' => array('operation' => 'setIcon', 'kind' => 'text', 'meta' => true),
        'image' => array('operation' => 'setImage', 'kind' => 'image', 'meta' => true),
        'relatedItems' => array('operation' => 'setRelatedItems', 'kind' => 'list', 'meta' => true),
        'published' => array('operation' => 'setPublished', 'kind' => 'flag', 'meta' => true),
        'hideInMenu' => array('operation' => 'setHideInMenu', 'kind' => 'flag', 'meta' => true),
    );

    // flags that are on until a page turns them off
    const ON_BY_DEFAULT = array('published');

    private static function flagOf($value, $fallback)
    {
        return $value === null ? $fallback : $value !== 'false' && (bool) $value;
    }

    private static function asText($value)
    {
        return is_scalar($value) ? (string) $value : '';
    }

    // a list and its comma separated text are the same value
    private static function asList($value)
    {
        $list = is_array($value) ? $value : explode(',', self::asText($value));
        return implode(',', array_filter(array_map(function ($one) {
            return trim(self::asText($one));
        }, $list), function ($one) {
            return $one !== '';
        }));
    }

    private static function isList($value)
    {
        return is_array($value) && ($value === array() || array_keys($value) === range(0, count($value) - 1)) &&
            count(array_filter($value, 'is_string')) === count($value);
    }

    private static function problemWith($name, $kind, $value)
    {
        $isText = $value === null || is_string($value);
        if ($kind === 'flag') {
            return is_bool($value) ? '' : $name . ' must be true or false';
        }
        if ($kind === 'list') {
            return $isText || self::isList($value) ? '' : $name . ' must be text or a list of text';
        }
        if (!$isText) {
            return $name . ' must be text';
        }
        $text = trim((string) $value);
        if ($kind === 'title' && SanitizeContent::isBlankPageTitle(trim(strip_tags($text)))) {
            return 'A page title is required';
        }
        if ($kind === 'slug' && $text === '') {
            return "The address can't be blank";
        }
        if ($kind === 'image' && $text !== '' && SanitizeContent::sanitizeURLValue($value, '') === '') {
            return 'image must be a file path or web address';
        }
        return '';
    }

    private static function sameValue($page, $name, $value)
    {
        $field = self::FIELDS[$name];
        $holder = $field['meta'] ? (isset($page->metadata) ? $page->metadata : new stdClass()) : $page;
        $stored = isset($holder->{$name}) ? $holder->{$name} : null;
        if ($field['kind'] === 'flag') {
            return self::flagOf($stored, in_array($name, self::ON_BY_DEFAULT, true)) === $value;
        }
        return $field['kind'] === 'list'
            ? self::asList($stored) === self::asList($value)
            : self::asText($stored) === (string) $value;
    }

    /**
     * Refuse a parent the page can't have: one that is not in the site, the
     * page itself or a page below it. The parent it already has is not checked.
     */
    public static function checkParent($items, $page, $parent)
    {
        if ($parent === null || $parent === OutlineUpkeep::parentOf($page)) {
            return;
        }
        $byId = array();
        foreach ($items as $item) {
            $byId[$item->id] = $item;
        }
        if (!is_string($parent) || !isset($byId[$parent])) {
            throw new ItemSaveException(400, 'The parent page must be a page in this site', 'parent');
        }
        $seen = array();
        $id = $parent;
        while ($id !== null && !isset($seen[$id])) {
            if ($id === $page->id) {
                throw new ItemSaveException(400, "A page can't be placed under itself or a page below it", 'parent');
            }
            $seen[$id] = true;
            $id = isset($byId[$id]) ? OutlineUpkeep::parentOf($byId[$id]) : null;
        }
    }

    /** Refuse an address another page has. The one the page has is not checked. */
    public static function checkSlug($items, $page, $slug)
    {
        if (isset($page->slug) && $page->slug === $slug) {
            return;
        }
        foreach ($items as $item) {
            if ($item->id !== $page->id && isset($item->slug) && $item->slug === $slug) {
                throw new ItemSaveException(409, 'Another page already has this address', 'slug');
            }
        }
    }

    // the move, or null when the page stays where it is
    private static function planMove($items, $page, $changes)
    {
        $current = OutlineUpkeep::parentOf($page);
        $parent = $current;
        if (array_key_exists('parent', $changes)) {
            if ($changes['parent'] !== null && !is_string($changes['parent'])) {
                throw new ItemSaveException(400, 'parent must be the id of a page, or null', 'parent');
            }
            $parent = $changes['parent'] === '' ? null : $changes['parent'];
        }
        $moved = $parent !== $current;
        self::checkParent($items, $page, $parent);
        if ($moved && OutlineUpkeep::moveTooDeep($items, $page, $parent)) {
            throw new ItemSaveException(400, 'Pages can be nested at most 10 levels deep', 'parent', 'tooDeep');
        }
        $move = array('operation' => 'setParent', 'parent' => $parent);
        if (array_key_exists('order', $changes)) {
            $order = $changes['order'];
            // 2.0 in JSON is the whole number 2
            if (is_float($order) && floor($order) === $order) {
                $order = (int) $order;
            }
            if (!is_int($order) || $order < 0) {
                throw new ItemSaveException(400, 'The position must be a whole number, 0 or more', 'order');
            }
            $move['order'] = $order;
            if (!$moved) {
                $siblings = OutlineUpkeep::sortedSiblings($items, $parent);
                $position = array_search($page, $siblings, true);
                $wanted = min($order, count($siblings) - 1);
                if ($wanted === $position) {
                    return null;
                }
                // setParent puts the page before whoever holds the spot; going
                // down, the page's own old spot closes behind it, so ask for
                // the next one
                $move['order'] = $wanted > $position ? $wanted + 1 : $wanted;
            }
            return $move;
        }
        return $moved ? $move : null;
    }

    /**
     * The page operations that make these changes, in order; an empty list
     * when the page already is what was sent.
     * @param array $items the site's pages
     * @param object $page the page, one of $items
     * @param mixed $changes value by name
     * @param callable $cleanSlug the address a slug is saved as
     * @return array
     */
    public static function plan($items, $page, $changes, $cleanSlug)
    {
        if (!is_array($changes) || count($changes) === 0) {
            throw new ItemSaveException(400, 'item must name at least one value to change');
        }
        foreach (array_keys($changes) as $name) {
            if (!isset(self::FIELDS[$name]) && !in_array($name, array('id', 'parent', 'order', 'locked'), true)) {
                throw new ItemSaveException(400, 'Unknown page value "' . $name . '"');
            }
        }
        if (array_key_exists('id', $changes) && $changes['id'] !== $page->id) {
            throw new ItemSaveException(400, "A page's id can't be changed", 'id');
        }
        if (array_key_exists('locked', $changes) && !is_bool($changes['locked'])) {
            throw new ItemSaveException(400, 'locked must be true or false', 'locked');
        }
        $plan = array();
        $move = self::planMove($items, $page, $changes);
        if ($move !== null) {
            $plan[] = $move;
        }
        $details = array();
        foreach (self::FIELDS as $name => $field) {
            if (!array_key_exists($name, $changes)) {
                continue;
            }
            $value = $changes[$name];
            $problem = self::problemWith($name, $field['kind'], $value);
            if ($problem !== '') {
                throw new ItemSaveException(400, $problem, $name);
            }
            if (self::sameValue($page, $name, $value)) {
                continue;
            }
            if ($field['kind'] === 'slug') {
                $slug = call_user_func($cleanSlug, $value);
                if ($slug === '') {
                    throw new ItemSaveException(400, "The address can't be blank", $name);
                }
                self::checkSlug($items, $page, $slug);
            }
            $details[] = array('operation' => $field['operation'], $name => $value === null ? '' : $value);
        }
        $wasLocked = OutlineUpkeep::isLocked($page);
        $willLock = array_key_exists('locked', $changes) ? $changes['locked'] : $wasLocked;
        if ($wasLocked && $willLock && count($details) > 0) {
            throw new ItemSaveException(423, 'Page is locked', '', 'locked');
        }
        if ($wasLocked && !$willLock) {
            array_unshift($plan, array('operation' => 'setLocked', 'locked' => false));
        }
        $plan = array_merge($plan, $details);
        if (!$wasLocked && $willLock) {
            $plan[] = array('operation' => 'setLocked', 'locked' => true);
        }
        return $plan;
    }
}
