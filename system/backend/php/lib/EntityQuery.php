<?php
/**
 * The shared list query for entities (haxtheweb/issues#3055 Phase 3): item,
 * region and template lists all go through EntityQuery::records, so a
 * filter means the same thing on pages, regions and templates. Mirrors
 * haxcms-nodejs src/lib/entityQuery.js. Spec and conformance:
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#querying-a-list
 *
 * Invariants:
 * - only fields the entity lists in filterableFields, sortableFields and
 *   selectableFields can be used; anything else is refused (unknown-field);
 * - values compare as text (true, false, null as those words, numbers as
 *   JSON writes them), so an HTTP query string and a stored value mean the
 *   same;
 * - sorting is by Unicode code point, never by locale, and ties fall back to
 *   order then id, so both backends answer in the same order;
 * - limit is 1 to 500 (50 by default); total counts every match.
 */

class EntityQueryException extends RuntimeException
{
    public $errorCode;
    public $status = 400;

    public function __construct($errorCode, $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
        $this->errorCode = $errorCode;
    }
}

class EntityQuery
{
    const DEFAULT_LIMIT = 50;
    const MAX_LIMIT = 500;

    // a marker for a field that is not there (null is a value)
    private static $missing = null;

    private static function missing()
    {
        if (self::$missing === null) {
            self::$missing = new stdClass();
        }
        return self::$missing;
    }

    private static function fieldsOf($value)
    {
        if ($value instanceof stdClass) {
            return get_object_vars($value);
        }
        return is_array($value) ? $value : null;
    }

    // the value of a top-level field or metadata.<name>; missing() when absent
    public static function fieldValue($record, $field)
    {
        $fields = self::fieldsOf($record);
        if ($fields === null) {
            return self::missing();
        }
        if (strpos($field, 'metadata.') === 0) {
            $metadata = array_key_exists('metadata', $fields) ? self::fieldsOf($fields['metadata']) : null;
            $name = substr($field, strlen('metadata.'));
            if ($metadata === null || (is_array($fields['metadata']) && array_is_list($fields['metadata']) && count($fields['metadata']) > 0)) {
                return self::missing();
            }
            return array_key_exists($name, $metadata) ? $metadata[$name] : self::missing();
        }
        return array_key_exists($field, $fields) ? $fields[$field] : self::missing();
    }

    // a scalar as the text it is compared by; null for anything else
    public static function asText($value)
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value)) {
            return (string) $value;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                return null;
            }
            // JSON.stringify writes a whole float as a whole number
            if (floor($value) === $value && abs($value) < 1e15) {
                return (string) (int) $value;
            }
            return json_encode($value);
        }
        if (is_string($value)) {
            return $value;
        }
        return null;
    }

    private static function isNumber($value)
    {
        return is_int($value) || is_float($value);
    }

    // missing and null are lower than anything; two numbers compare as
    // numbers; anything else as text, by code point (strcmp on UTF-8)
    public static function compareValues($a, $b)
    {
        $aMissing = $a === self::missing() || $a === null;
        $bMissing = $b === self::missing() || $b === null;
        if ($aMissing || $bMissing) {
            return $aMissing && $bMissing ? 0 : ($aMissing ? -1 : 1);
        }
        if (self::isNumber($a) && self::isNumber($b)) {
            return $a == $b ? 0 : ($a < $b ? -1 : 1);
        }
        $x = self::asText($a);
        $y = self::asText($b);
        $c = strcmp($x === null ? json_encode($a) : $x, $y === null ? json_encode($b) : $y);
        return $c === 0 ? 0 : ($c < 0 ? -1 : 1);
    }

    private static function defaultOrder($a, $b)
    {
        $orderA = self::fieldValue($a, 'order');
        $orderB = self::fieldValue($b, 'order');
        $byOrder = self::compareValues(
            self::isNumber($orderA) ? $orderA : 0,
            self::isNumber($orderB) ? $orderB : 0
        );
        if ($byOrder !== 0) {
            return $byOrder;
        }
        $idA = self::fieldValue($a, 'id');
        $idB = self::fieldValue($b, 'id');
        return self::compareValues(
            is_string($idA) ? $idA : (string) self::asText($idA === self::missing() ? '' : $idA),
            is_string($idB) ? $idB : (string) self::asText($idB === self::missing() ? '' : $idB)
        );
    }

    // a non-negative whole number from a number or a digit string, else null
    private static function wholeNumber($value)
    {
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }
        if (is_float($value)) {
            return floor($value) === $value && $value >= 0 ? (int) $value : null;
        }
        if (is_string($value) && preg_match('/^\d{1,9}$/', $value)) {
            return (int) $value;
        }
        return null;
    }

    private static function given($query, $name)
    {
        return array_key_exists($name, $query) && $query[$name] !== null && $query[$name] !== '';
    }

    /**
     * The records a query asks for.
     *
     * @param array $records plain records (arrays)
     * @param array $query array('filter', 'sort', 'offset', 'limit', 'fields')
     * @param array $fields array('primaryKey', 'filterableFields', 'sortableFields', 'selectableFields')
     * @return array array('items' => array, 'total' => int)
     */
    public static function records($records, $query = array(), $fields = array())
    {
        $q = is_array($query) ? $query : array();
        $filterable = isset($fields['filterableFields']) ? $fields['filterableFields'] : array();
        $sortable = isset($fields['sortableFields']) ? $fields['sortableFields'] : array();
        $selectable = isset($fields['selectableFields']) ? $fields['selectableFields'] : array();
        $primaryKey = isset($fields['primaryKey']) && $fields['primaryKey'] !== '' ? $fields['primaryKey'] : 'id';

        $filters = array();
        $filter = isset($q['filter']) && is_array($q['filter']) ? $q['filter'] : array();
        foreach ($filter as $field => $raw) {
            $field = (string) $field;
            if (!in_array($field, $filterable, true)) {
                throw new EntityQueryException('unknown-field', '"' . $field . '" is not a field this list can be filtered by');
            }
            $wanted = array();
            foreach (is_array($raw) ? $raw : array($raw) as $value) {
                $text = self::asText($value);
                if ($text !== null) {
                    $wanted[] = $text;
                }
            }
            $filters[] = array($field, $wanted);
        }

        $sortField = null;
        $descending = false;
        if (self::given($q, 'sort')) {
            if (!is_string($q['sort'])) {
                throw new EntityQueryException('invalid-query', 'sort is one field name');
            }
            $descending = strpos($q['sort'], '-') === 0;
            $sortField = $descending ? substr($q['sort'], 1) : $q['sort'];
            if (!in_array($sortField, $sortable, true)) {
                throw new EntityQueryException('unknown-field', '"' . $sortField . '" is not a field this list can be sorted by');
            }
        }

        $offset = self::given($q, 'offset') ? self::wholeNumber($q['offset']) : 0;
        if ($offset === null) {
            throw new EntityQueryException('invalid-query', 'offset is a whole number from 0');
        }
        $limit = self::given($q, 'limit') ? self::wholeNumber($q['limit']) : self::DEFAULT_LIMIT;
        if ($limit === null || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw new EntityQueryException('invalid-query', 'limit is a whole number from 1 to ' . self::MAX_LIMIT);
        }

        $selected = null;
        if (self::given($q, 'fields')) {
            $list = is_array($q['fields']) ? $q['fields'] : explode(',', (string) $q['fields']);
            foreach ($list as $field) {
                if (!in_array($field, $selectable, true)) {
                    throw new EntityQueryException('unknown-field', '"' . $field . '" is not a field this list can return');
                }
            }
            $selected = array($primaryKey);
            foreach ($list as $field) {
                if ($field !== $primaryKey) {
                    $selected[] = $field;
                }
            }
        }

        $matches = array();
        foreach ($records as $record) {
            $ok = true;
            foreach ($filters as $pair) {
                list($field, $wanted) = $pair;
                $value = self::fieldValue($record, $field);
                if ($value === self::missing()) {
                    $ok = false;
                    break;
                }
                $values = is_array($value) && array_is_list($value) ? $value : array($value);
                $any = false;
                foreach ($values as $v) {
                    $text = self::asText($v);
                    if ($text !== null && in_array($text, $wanted, true)) {
                        $any = true;
                        break;
                    }
                }
                if (!$any) {
                    $ok = false;
                    break;
                }
            }
            if ($ok) {
                $matches[] = $record;
            }
        }
        usort($matches, function ($a, $b) use ($sortField, $descending) {
            if ($sortField !== null) {
                $c = self::compareValues(self::fieldValue($a, $sortField), self::fieldValue($b, $sortField));
                if ($c !== 0) {
                    return $descending ? -$c : $c;
                }
            }
            return self::defaultOrder($a, $b);
        });
        $page = array();
        foreach (array_slice($matches, $offset, $limit) as $record) {
            if ($selected === null) {
                $page[] = $record;
                continue;
            }
            $fieldsOfRecord = self::fieldsOf($record);
            $out = array();
            foreach ($selected as $field) {
                if (is_array($fieldsOfRecord) && array_key_exists($field, $fieldsOfRecord)) {
                    $out[$field] = $fieldsOfRecord[$field];
                }
            }
            $page[] = $out;
        }
        return array('items' => $page, 'total' => count($matches));
    }

    /**
     * The query fields of an entity definition.
     */
    public static function fieldsOfDefinition($definition)
    {
        $primaryKey = $definition->getPrimaryKey();
        return array(
            'primaryKey' => is_string($primaryKey) && $primaryKey !== '' ? $primaryKey : 'id',
            'filterableFields' => $definition->getFilterableFields(),
            'sortableFields' => $definition->getSortableFields(),
            'selectableFields' => $definition->getSelectableFields(),
        );
    }

    /**
     * The query from a request's address query (already parsed, as $_GET):
     * filter[field]=value, filter[field][]=value once per value, sort,
     * offset, limit, fields=a,b. Anything else is not part of the query.
     * Mirrors queryFromRequest in haxcms-nodejs src/lib/entityQuery.js.
     */
    public static function fromRequest($params = array())
    {
        $query = array();
        $filter = array();
        if (!is_array($params)) {
            return $query;
        }
        foreach ($params as $name => $raw) {
            $name = (string) $name;
            if ($name === 'filter' && is_array($raw) && ($raw === array() || !array_is_list($raw))) {
                foreach ($raw as $field => $value) {
                    $filter[(string) $field] = $value;
                }
            } elseif (in_array($name, array('sort', 'offset', 'limit', 'fields'), true)) {
                $query[$name] = is_array($raw) ? end($raw) : $raw;
            }
        }
        if (count($filter) > 0) {
            $query['filter'] = $filter;
        }
        return $query;
    }
}
