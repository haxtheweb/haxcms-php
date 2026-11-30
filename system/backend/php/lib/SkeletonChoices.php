<?php
/**
 * Kit answers for a skeleton (haxtheweb/issues#3434).
 *
 * A skeleton may carry `choices`: the questions a Workbench asks before a
 * site is created from it (schema: json-outline-schema skeleton.schema.json,
 * $defs/skeletonChoice). createSite passes the request's `build.choices`
 * answers here together with the trusted skeleton, and builds from the copy
 * this returns. Same rules as haxcms-nodejs src/lib/skeletonChoices.js; both
 * backends run tests/fixtures/skeleton-choices-cases.json.
 *
 * Invariants:
 * - Nothing is written here; a refused answer is reported before createSite
 *   touches the disk.
 * - Answers only fill the skeleton's own `{{choices.<id>}}` placeholders,
 *   drop pages a `pages` choice lists, and set the theme from a `theme`
 *   choice. An answer never adds keys, pages or markup of its own.
 * - Answers are text: in page `content` / `contents` they are HTML-escaped,
 *   in `slug` they are reduced to a URL-safe slug, elsewhere control
 *   characters are removed. Text answers are at most 500 characters.
 * - A theme answer must be one of the choice's options, or (without
 *   options) a theme this HAXcms has installed.
 */
class SkeletonChoices
{
    const MAX_TEXT_LENGTH = 500;
    const CHOICE_TYPES = array('text', 'select', 'boolean', 'pages', 'theme');
    const CHOICE_ID = '/^[a-z][a-zA-Z0-9]*$/';
    const PLACEHOLDER = '/\{\{\s*choices\.([A-Za-z0-9]+)\s*\}\}/';
    const CONTROL_CHARS = '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/';
    // keys that are references or ordering, never filled in
    const SKIP_KEYS = array('id', 'parent', 'order', 'indent', 'location');

    /**
     * A JSON object decoded as an associative array (empty arrays count:
     * json_decode cannot tell {} from []).
     */
    private static function isPlainObject($value)
    {
        if (!is_array($value)) {
            return false;
        }
        if (count($value) === 0) {
            return true;
        }
        return array_keys($value) !== range(0, count($value) - 1);
    }

    private static function isList($value)
    {
        return is_array($value) && (count($value) === 0 || array_keys($value) === range(0, count($value) - 1));
    }

    private static function escapeHtml($value)
    {
        return strtr((string)$value, array(
            '&' => '&amp;',
            '<' => '&lt;',
            '>' => '&gt;',
            '"' => '&quot;',
            "'" => '&#39;',
        ));
    }

    private static function toSlug($value)
    {
        $slug = preg_replace('/[^a-z0-9]+/', '-', strtolower((string)$value));
        return trim($slug, '-');
    }

    /** The skeleton's usable choices; malformed entries are ignored. */
    private static function readChoices($skeleton)
    {
        $list = (is_array($skeleton) && isset($skeleton['choices']) && self::isList($skeleton['choices']))
            ? $skeleton['choices']
            : array();
        $seen = array();
        $choices = array();
        foreach ($list as $c) {
            if (
                !self::isPlainObject($c) ||
                !isset($c['id']) || !is_string($c['id']) ||
                !preg_match(self::CHOICE_ID, $c['id']) ||
                !isset($c['type']) || !in_array($c['type'], self::CHOICE_TYPES, true) ||
                isset($seen[$c['id']])
            ) {
                continue;
            }
            $seen[$c['id']] = true;
            $options = array();
            if (isset($c['options']) && self::isList($c['options'])) {
                foreach ($c['options'] as $o) {
                    if (self::isPlainObject($o) && isset($o['value']) && is_string($o['value'])) {
                        $options[] = $o['value'];
                    }
                }
            }
            $choices[] = array(
                'id' => $c['id'],
                'type' => $c['type'],
                'required' => isset($c['required']) && $c['required'] === true,
                'options' => $options,
                'hasDefault' => array_key_exists('default', $c),
                'default' => array_key_exists('default', $c) ? $c['default'] : null,
                'source' => $c,
            );
        }
        return $choices;
    }

    private static function isStringList($value)
    {
        if (!self::isList($value)) {
            return false;
        }
        foreach ($value as $v) {
            if (!is_string($v)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The skeleton's questions as the skeletonsList entry shows them, so a
     * Workbench can ask them before calling createSite. Same entries
     * readChoices accepts, in order: id, type, label, description, required,
     * options, plus `default` when the skeleton gives one of the right kind.
     * A missing label shows the id; a missing option label shows its value.
     * Mirrors haxcms-nodejs listSkeletonChoices; both run
     * tests/fixtures/skeleton-choices-list-cases.json.
     *
     * @param mixed $skeleton decoded as associative arrays
     * @return array
     */
    public static function listChoices($skeleton)
    {
        $listed = array();
        foreach (self::readChoices($skeleton) as $choice) {
            $source = $choice['source'];
            $options = array();
            if (isset($source['options']) && self::isList($source['options'])) {
                foreach ($source['options'] as $o) {
                    if (self::isPlainObject($o) && isset($o['value']) && is_string($o['value'])) {
                        $options[] = array(
                            'value' => $o['value'],
                            'label' => (isset($o['label']) && is_string($o['label']) && $o['label'] !== '')
                                ? $o['label']
                                : $o['value'],
                        );
                    }
                }
            }
            $entry = array(
                'id' => $choice['id'],
                'type' => $choice['type'],
                'label' => (isset($source['label']) && is_string($source['label']) && $source['label'] !== '')
                    ? $source['label']
                    : $choice['id'],
                'description' => (isset($source['description']) && is_string($source['description']))
                    ? $source['description']
                    : '',
                'required' => $choice['required'],
                'options' => $options,
            );
            $d = $choice['default'];
            if (
                $choice['hasDefault'] &&
                (($choice['type'] === 'boolean' && is_bool($d)) ||
                    ($choice['type'] === 'pages' && self::isStringList($d)) ||
                    (in_array($choice['type'], array('text', 'select', 'theme'), true) && is_string($d)))
            ) {
                $entry['default'] = $d;
            }
            $listed[] = $entry;
        }
        return $listed;
    }

    private static function refuse($message, $choice = null)
    {
        $result = array('ok' => false, 'status' => 400, 'message' => $message);
        if ($choice !== null) {
            $result['choice'] = $choice;
        }
        return $result;
    }

    /** Check one answer against its choice; returns ['value'], ['empty'] or ['error']. */
    private static function normalizeAnswer($choice, $raw, $installedThemes)
    {
        $id = $choice['id'];
        if ($choice['type'] === 'text') {
            if (!is_string($raw)) {
                return array('error' => 'Choice "' . $id . '" must be text of at most 500 characters');
            }
            $value = trim(preg_replace(self::CONTROL_CHARS, '', $raw));
            if (mb_strlen($value, 'UTF-8') > self::MAX_TEXT_LENGTH) {
                return array('error' => 'Choice "' . $id . '" must be text of at most 500 characters');
            }
            if ($value === '') {
                return array('empty' => true);
            }
            return array('value' => $value);
        }
        if ($choice['type'] === 'select') {
            if (!is_string($raw) || !in_array($raw, $choice['options'], true)) {
                return array('error' => 'Choice "' . $id . '" must be one of its options');
            }
            return array('value' => $raw);
        }
        if ($choice['type'] === 'boolean') {
            if ($raw === true || $raw === 'true') {
                return array('value' => true);
            }
            if ($raw === false || $raw === 'false') {
                return array('value' => false);
            }
            return array('error' => 'Choice "' . $id . '" must be true or false');
        }
        if ($choice['type'] === 'pages') {
            if (!self::isList($raw)) {
                return array('error' => 'Choice "' . $id . '" must be a list of its page options');
            }
            $picked = array();
            foreach ($raw as $v) {
                if (!is_string($v) || !in_array($v, $choice['options'], true)) {
                    return array('error' => 'Choice "' . $id . '" must be a list of its page options');
                }
                if (!in_array($v, $picked, true)) {
                    $picked[] = $v;
                }
            }
            return array('value' => $picked);
        }
        // theme
        $tag = is_string($raw) ? strtolower(trim($raw)) : '';
        $allowed = count($choice['options']) > 0
            ? array_map('strtolower', $choice['options'])
            : $installedThemes;
        if ($tag === '' || !in_array($tag, $allowed, true)) {
            return array('error' => 'Choice "' . $id . '" must be an installed theme');
        }
        return array('value' => $tag);
    }

    private static function answerText($choice, $hasValue, $value)
    {
        if (!$hasValue) {
            return '';
        }
        if ($choice['type'] === 'boolean') {
            return $value ? 'true' : 'false';
        }
        if ($choice['type'] === 'pages') {
            return implode(', ', $value);
        }
        return (string)$value;
    }

    private static function fillString($value, $texts, $mode)
    {
        return preg_replace_callback(self::PLACEHOLDER, function ($m) use ($texts, $mode) {
            if (!array_key_exists($m[1], $texts)) {
                return $m[0];
            }
            $text = $texts[$m[1]];
            if ($mode === 'content') {
                return self::escapeHtml($text);
            }
            if ($mode === 'slug') {
                return self::toSlug($text);
            }
            return preg_replace(self::CONTROL_CHARS, '', $text);
        }, $value);
    }

    private static function fillValue($value, $texts, $mode)
    {
        if (is_string($value)) {
            return self::fillString($value, $texts, $mode);
        }
        if (!is_array($value)) {
            return $value;
        }
        if (self::isList($value) && count($value) > 0) {
            $out = array();
            foreach ($value as $v) {
                $out[] = self::fillValue($v, $texts, $mode);
            }
            return $out;
        }
        $out = array();
        foreach ($value as $key => $v) {
            if (in_array($key, self::SKIP_KEYS, true)) {
                $out[$key] = $v;
            }
            else if ($key === 'content' || $key === 'contents') {
                $out[$key] = self::fillValue($v, $texts, 'content');
            }
            else if ($key === 'slug') {
                $out[$key] = self::fillValue($v, $texts, 'slug');
            }
            else {
                $out[$key] = self::fillValue($v, $texts, $mode);
            }
        }
        return $out;
    }

    /** Items left out by a pages answer, and every item under them. */
    private static function dropPages($items, $dropIds)
    {
        if (count($dropIds) === 0 || !is_array($items)) {
            return $items;
        }
        $drop = array();
        foreach ($dropIds as $id) {
            $drop[$id] = true;
        }
        $grew = true;
        while ($grew) {
            $grew = false;
            foreach ($items as $item) {
                if (
                    self::isPlainObject($item) &&
                    isset($item['id']) && is_string($item['id']) &&
                    !isset($drop[$item['id']]) &&
                    isset($item['parent']) && is_string($item['parent']) &&
                    isset($drop[$item['parent']])
                ) {
                    $drop[$item['id']] = true;
                    $grew = true;
                }
            }
        }
        $kept = array();
        foreach ($items as $item) {
            if (self::isPlainObject($item) && isset($item['id']) && is_string($item['id']) && isset($drop[$item['id']])) {
                continue;
            }
            $kept[] = $item;
        }
        return $kept;
    }

    /**
     * Apply Kit answers to a trusted skeleton (an associative array, as
     * json_decode(..., true) gives it). The skeleton passed in is not changed.
     *
     * @param array $skeleton
     * @param mixed $answers the request's build.choices
     * @param array $installedThemes theme tags this HAXcms has
     * @return array ['ok' => true, 'skeleton' => array] or
     *   ['ok' => false, 'status' => 400, 'message' => string, 'choice' => string?]
     */
    public static function apply($skeleton, $answers, $installedThemes)
    {
        $themes = array();
        if (is_array($installedThemes)) {
            foreach ($installedThemes as $t) {
                $themes[] = strtolower((string)$t);
            }
        }
        $given = $answers;
        if ($given === null) {
            $given = array();
        }
        if (is_object($given)) {
            $given = json_decode(json_encode($given), true);
        }
        if (!self::isPlainObject($given)) {
            return self::refuse('build.choices must be an object keyed by choice id');
        }
        $choices = self::readChoices($skeleton);
        $byId = array();
        foreach ($choices as $c) {
            $byId[$c['id']] = $c;
        }
        foreach (array_keys($given) as $key) {
            if (!array_key_exists((string)$key, $byId)) {
                return self::refuse('Unknown choice "' . $key . '"', (string)$key);
            }
        }
        $values = array();
        foreach ($choices as $choice) {
            $answered = array_key_exists($choice['id'], $given) && $given[$choice['id']] !== null;
            $result = null;
            if ($answered) {
                $result = self::normalizeAnswer($choice, $given[$choice['id']], $themes);
                if (isset($result['error'])) {
                    return self::refuse($result['error'], $choice['id']);
                }
            }
            if (($result === null || isset($result['empty'])) && $choice['hasDefault']) {
                $result = self::normalizeAnswer($choice, $choice['default'], $themes);
                // a default the skeleton gets wrong is treated as no default
                if (isset($result['error'])) {
                    $result = null;
                }
            }
            if ($result === null || isset($result['empty'])) {
                if ($choice['required']) {
                    return self::refuse('Choice "' . $choice['id'] . '" is required', $choice['id']);
                }
                continue;
            }
            $values[$choice['id']] = $result['value'];
        }
        $texts = array();
        foreach ($choices as $choice) {
            $has = array_key_exists($choice['id'], $values);
            $texts[$choice['id']] = self::answerText($choice, $has, $has ? $values[$choice['id']] : null);
        }
        $copy = self::isPlainObject($skeleton) ? $skeleton : array();
        unset($copy['choices']);
        // pages: drop the listed pages that were not picked
        $dropIds = array();
        foreach ($choices as $choice) {
            if ($choice['type'] === 'pages' && isset($values[$choice['id']]) && is_array($values[$choice['id']])) {
                foreach ($choice['options'] as $o) {
                    if (!in_array($o, $values[$choice['id']], true)) {
                        $dropIds[] = $o;
                    }
                }
            }
        }
        if (isset($copy['build']) && self::isPlainObject($copy['build']) && isset($copy['build']['items']) && is_array($copy['build']['items'])) {
            $copy['build']['items'] = self::dropPages($copy['build']['items'], $dropIds);
        }
        // theme: the answer replaces the skeleton's theme and the tile that described it
        foreach ($choices as $choice) {
            if ($choice['type'] === 'theme' && isset($values[$choice['id']]) && is_string($values[$choice['id']])) {
                if (!isset($copy['site']) || !self::isPlainObject($copy['site'])) {
                    $copy['site'] = array();
                }
                if (!isset($copy['site']['theme']) || $copy['site']['theme'] !== $values[$choice['id']]) {
                    $copy['site']['theme'] = $values[$choice['id']];
                    unset($copy['theme']);
                    if (isset($copy['_skeleton']) && self::isPlainObject($copy['_skeleton'])) {
                        unset($copy['_skeleton']['fullThemeConfig']);
                    }
                }
            }
        }
        return array('ok' => true, 'skeleton' => self::fillValue($copy, $texts, 'text'));
    }
}
