<?php
/**
 * What a config document may hold (haxtheweb/issues#3447). Spec and
 * conformance cases:
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#what-a-config-document-may-hold
 * Mirrors haxcms-nodejs src/lib/configDocument.js.
 *
 * Invariants:
 * - a document is a JSON object, at most MAX_DEPTH levels deep, with no
 *   object key that is a whole number (JavaScript orders those first, so
 *   the two backends would write different bytes);
 * - a document as written is at most MAX_BYTES;
 * - a value schema is a small subset of JSON Schema. Every keyword here is
 *   implemented the same way in both backends and the registry schema
 *   refuses any other, so a schema never means two things.
 *
 * PHP has one empty array for both {} and []. An empty array is taken as
 * whichever of the two the schema asks for.
 */
class ConfigDocument
{
    const MAX_BYTES = 262144;
    const MAX_DEPTH = 32;

    // the JSON kind of a value; "empty" is an empty PHP array
    public static function kindOf($value)
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return 'boolean';
        }
        if (is_string($value)) {
            return 'string';
        }
        if (is_int($value) || is_float($value)) {
            return 'number';
        }
        if ($value instanceof stdClass) {
            return 'object';
        }
        if (is_array($value)) {
            if (count($value) === 0) {
                return 'empty';
            }
            return array_is_list($value) ? 'array' : 'object';
        }
        return 'other';
    }

    private static function fieldsOf($value)
    {
        return $value instanceof stdClass ? get_object_vars($value) : $value;
    }

    /**
     * Why a value cannot be a config document, or null when it can.
     *
     * @param mixed $value
     * @return string|null
     */
    public static function shapeProblem($value)
    {
        $kind = self::kindOf($value);
        if ($kind !== 'object' && $kind !== 'empty') {
            return 'a config document is an object';
        }
        return self::walk($value, 1, 'document');
    }

    private static function walk($node, $depth, $where)
    {
        $kind = self::kindOf($node);
        if ($kind === 'other') {
            return $where . ' is not a JSON value';
        }
        if ($kind !== 'object' && $kind !== 'array') {
            return null;
        }
        if ($depth > self::MAX_DEPTH) {
            return $where . ' is nested deeper than ' . self::MAX_DEPTH . ' levels';
        }
        foreach (self::fieldsOf($node) as $key => $child) {
            // PHP turns a whole-number key into an integer key
            if ($kind === 'object' && (is_int($key) || preg_match('/^(0|[1-9][0-9]*)$/', (string) $key))) {
                return $where . ' has the whole-number key "' . $key . '"; use a list';
            }
            $problem = self::walk($child, $depth + 1, $where . '.' . $key);
            if ($problem !== null) {
                return $problem;
            }
        }
        return null;
    }

    private static function isType($type, $value)
    {
        $kind = self::kindOf($value);
        if ($type === 'integer') {
            return is_int($value) || (is_float($value) && is_finite($value) && floor($value) === $value);
        }
        if ($kind === 'empty') {
            return $type === 'object' || $type === 'array';
        }
        return $kind === $type;
    }

    private static function inEnum($allowed, $value)
    {
        foreach ($allowed as $candidate) {
            $numbers = (is_int($candidate) || is_float($candidate)) && (is_int($value) || is_float($value));
            if ($numbers ? $candidate == $value : $candidate === $value) {
                return true;
            }
        }
        return false;
    }

    /**
     * Why a value does not follow a value schema, or null when it does.
     *
     * @param mixed $schema the subset the registry schema allows
     * @param mixed $value
     * @param string $where the path, for the message
     * @param array $skip top-level fields the schema does not own
     * @return string|null
     */
    public static function schemaProblem($schema, $value, $where = 'document', $skip = array())
    {
        if (!is_array($schema)) {
            return null;
        }
        $kind = self::kindOf($value);
        if (isset($schema['enum']) && is_array($schema['enum']) && !self::inEnum($schema['enum'], $value)) {
            return $where . ' is not one of the allowed values';
        }
        // one type name, or a list of them when a field may be more than one kind
        $types = isset($schema['type']) ? (array) $schema['type'] : array();
        if (count($types) > 0) {
            $matches = false;
            foreach ($types as $type) {
                $matches = $matches || self::isType($type, $value);
            }
            if (!$matches) {
                return $where . ' is not ' . implode(' or ', $types);
            }
        }
        if ($kind === 'string') {
            // characters, not bytes
            $length = preg_match_all('/./us', $value);
            if ($length === false) {
                return $where . ' is not valid UTF-8';
            }
            if (isset($schema['minLength']) && $length < $schema['minLength']) {
                return $where . ' is shorter than ' . $schema['minLength'];
            }
            if (isset($schema['maxLength']) && $length > $schema['maxLength']) {
                return $where . ' is longer than ' . $schema['maxLength'];
            }
        }
        if ($kind === 'number') {
            if (isset($schema['minimum']) && $value < $schema['minimum']) {
                return $where . ' is less than ' . $schema['minimum'];
            }
            if (isset($schema['maximum']) && $value > $schema['maximum']) {
                return $where . ' is more than ' . $schema['maximum'];
            }
        }
        $asked = count($types) > 0 ? $types : array('object', 'array');
        if ($kind === 'array' || ($kind === 'empty' && in_array('array', $asked, true))) {
            if (isset($schema['minItems']) && count($value) < $schema['minItems']) {
                return $where . ' has fewer than ' . $schema['minItems'] . ' items';
            }
            if (isset($schema['maxItems']) && count($value) > $schema['maxItems']) {
                return $where . ' has more than ' . $schema['maxItems'] . ' items';
            }
            if (isset($schema['items'])) {
                foreach ($value as $i => $item) {
                    $problem = self::schemaProblem($schema['items'], $item, $where . '[' . $i . ']');
                    if ($problem !== null) {
                        return $problem;
                    }
                }
            }
        }
        if ($kind === 'object' || ($kind === 'empty' && in_array('object', $asked, true))) {
            $fields = self::fieldsOf($value);
            $properties = isset($schema['properties']) && is_array($schema['properties']) ? $schema['properties'] : array();
            $required = isset($schema['required']) && is_array($schema['required']) ? $schema['required'] : array();
            foreach ($required as $key) {
                if (!array_key_exists($key, $fields)) {
                    return $where . '.' . $key . ' is required';
                }
            }
            $additional = array_key_exists('additionalProperties', $schema) ? $schema['additionalProperties'] : null;
            foreach ($fields as $key => $field) {
                $key = (string) $key;
                if (in_array($key, $skip, true)) {
                    continue;
                }
                $rule = null;
                if (array_key_exists($key, $properties)) {
                    $rule = $properties[$key];
                }
                else if ($additional === false) {
                    return $where . '.' . $key . ' is not a field of this document';
                }
                else if (is_array($additional)) {
                    $rule = $additional;
                }
                if ($rule !== null) {
                    $problem = self::schemaProblem($rule, $field, $where . '.' . $key);
                    if ($problem !== null) {
                        return $problem;
                    }
                }
            }
        }
        return null;
    }
}
