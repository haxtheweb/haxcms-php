<?php
/**
 * Theme settings (haxtheweb/issues#3467): a theme names a HAXSchema
 * `configure` form and a site keeps its values for that theme as a config
 * document at _config/themes/<element>.json (the theme-settings entity).
 * Mirrors haxcms-nodejs src/lib/themeSettingsForm.js. Spec and conformance
 * cases (THS-01 to THS-25):
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#theme-settings-the-theme-settings-entity
 *
 * Invariants:
 * - a form file is only read from inside its theme's folder: the package
 *   folder in the build for a registry theme, the site folder for a site's
 *   own theme; a path with an empty, dot, hidden or backslash segment, an
 *   absolute path, a path that is not .json, or one that leaves its folder
 *   through a link is no form;
 * - a registry theme's form comes only from its registry entry, never from
 *   site.json;
 * - a theme setting is never secret: an x-secret field is not part of a form;
 * - a save that names a property outside the form, or a value the form's
 *   schema refuses, writes nothing;
 * - the stored document holds the values in effect, defaults included, so a
 *   static host shows what the server shows.
 */
include_once dirname(__FILE__) . '/ConfigStorage.php';
include_once dirname(__FILE__) . '/ConfigDocument.php';
include_once dirname(__FILE__) . '/EntityRegistry.php';
include_once dirname(__FILE__) . '/StorageResolver.php';

class ThemeSettingsForm
{
    const ENTITY_TYPE = 'theme-settings';
    const MAX_FIELDS = 64;
    const PROPERTY = '/^[A-Za-z][A-Za-z0-9_]{0,63}$/';
    const SEGMENT = '/^[A-Za-z0-9_][A-Za-z0-9._-]*$/';
    const TEXT_METHODS = array('textfield', 'url', 'email', 'colorpicker');
    const OTHER_METHODS = array('textarea', 'number', 'boolean', 'select');
    const TRUE_WORDS = array('1', 'true', 'yes', 'on');

    // a JSON object, as an array of its fields; null when it is not one
    private static function fieldsOf($value)
    {
        if ($value instanceof stdClass) {
            return get_object_vars($value);
        }
        if (is_array($value) && count($value) > 0 && !array_is_list($value)) {
            return $value;
        }
        return null;
    }

    private static function isObject($value)
    {
        return $value instanceof stdClass ||
            (is_array($value) && (count($value) === 0 || !array_is_list($value)));
    }

    /**
     * The fields of a configure form a theme may use, in file order, at
     * most 64, each as an array
     */
    public static function keptFields($form)
    {
        $form = self::fieldsOf($form);
        $list = is_array($form) && isset($form['configure']) && is_array($form['configure']) && array_is_list($form['configure'])
            ? $form['configure']
            : array();
        $seen = array();
        $kept = array();
        foreach ($list as $field) {
            if (count($kept) >= self::MAX_FIELDS) {
                break;
            }
            $field = self::fieldsOf($field);
            if (!is_array($field) || !isset($field['property']) || !is_string($field['property'])) {
                continue;
            }
            $property = $field['property'];
            if (preg_match(self::PROPERTY, $property) !== 1 || isset($seen[$property])) {
                continue;
            }
            // a later field with the same property never replaces the first
            $seen[$property] = true;
            if (!empty($field['x-secret'])) {
                continue;
            }
            $method = isset($field['inputMethod']) ? $field['inputMethod'] : null;
            if (!in_array($method, self::TEXT_METHODS, true) && !in_array($method, self::OTHER_METHODS, true)) {
                continue;
            }
            if ($method === 'select') {
                $options = isset($field['options']) ? self::fieldsOf($field['options']) : null;
                if (!is_array($options) || count($options) === 0) {
                    continue;
                }
                $field['options'] = $options;
            }
            $kept[] = $field;
        }
        return $kept;
    }

    private static function fieldSchema($field)
    {
        switch ($field['inputMethod']) {
            case 'textarea':
                return array('type' => array('string', 'null'), 'maxLength' => 10000);
            case 'number':
                return array('type' => array('number', 'null'));
            case 'boolean':
                return array('type' => array('boolean', 'null'));
            case 'select':
                $enum = array_map('strval', array_keys($field['options']));
                $enum[] = null;
                return array('enum' => $enum);
            default:
                return array('type' => array('string', 'null'), 'maxLength' => 2000);
        }
    }

    /**
     * The schema a saved document is checked against
     */
    public static function valueSchema($fields)
    {
        $properties = array();
        foreach ($fields as $field) {
            $properties[$field['property']] = self::fieldSchema($field);
        }
        return array(
            'type' => 'object',
            'additionalProperties' => false,
            'required' => array('values'),
            'properties' => array(
                'values' => array(
                    'type' => 'object',
                    'additionalProperties' => false,
                    'properties' => $properties,
                ),
            ),
        );
    }

    // the values of $source the fields accept, in form order
    private static function accepted($fields, $source)
    {
        $out = array();
        $source = self::fieldsOf($source);
        if (!is_array($source)) {
            return $out;
        }
        foreach ($fields as $field) {
            $key = $field['property'];
            if (!array_key_exists($key, $source)) {
                continue;
            }
            $value = $source[$key];
            if ($value === null || $value === '') {
                continue;
            }
            if (ConfigDocument::schemaProblem(self::fieldSchema($field), $value) === null) {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * The values in effect: the defaults, then the saved document's values
     */
    public static function valuesInEffect($fields, $defaults, $saved)
    {
        $base = self::accepted($fields, $defaults);
        $savedFields = self::fieldsOf($saved);
        $stored = self::accepted($fields, is_array($savedFields) && isset($savedFields['values']) ? $savedFields['values'] : null);
        return self::accepted($fields, array_merge($base, $stored) ?: null);
    }

    private static function coerce($field, $value)
    {
        if ($value === null || $value === '') {
            return $value;
        }
        if ($field['inputMethod'] === 'boolean') {
            if ($value === true || $value === 1) {
                return true;
            }
            if (is_float($value) && $value == 1.0) {
                return true;
            }
            if (is_bool($value) || is_array($value) || $value instanceof stdClass) {
                return false;
            }
            return in_array(strtolower((string) $value), self::TRUE_WORDS, true);
        }
        if ($field['inputMethod'] === 'number' && is_string($value) && trim($value) !== '' && is_numeric(trim($value))) {
            $number = trim($value) + 0;
            // a whole number is written as one, the way JavaScript writes it
            if (is_float($number) && floor($number) == $number && abs($number) < 9007199254740992) {
                return (int) $number;
            }
            return $number;
        }
        return $value;
    }

    /**
     * The document a save stores, or throws a ConfigStorageException
     * (invalid-document, unknown-setting) and nothing is written
     */
    public static function nextDocument($fields, $defaults, $saved, $submitted)
    {
        $submittedFields = self::fieldsOf($submitted);
        if (!is_array($submittedFields)) {
            throw new ConfigStorageException('invalid-document', 'theme settings are an object of values');
        }
        $byProperty = array();
        foreach ($fields as $field) {
            $byProperty[$field['property']] = $field;
        }
        foreach (array_keys($submittedFields) as $key) {
            if (!isset($byProperty[(string) $key])) {
                throw new ConfigStorageException('unknown-setting', '"' . $key . '" is not a setting of this theme');
            }
        }
        $next = self::valuesInEffect($fields, $defaults, $saved);
        $base = self::accepted($fields, $defaults);
        foreach ($submittedFields as $key => $raw) {
            $value = self::coerce($byProperty[$key], $raw);
            if ($value === null || $value === '') {
                unset($next[$key]);
                if (array_key_exists($key, $base)) {
                    $next[$key] = $base[$key];
                }
            } else {
                $next[$key] = $value;
            }
        }
        // form order
        $values = array();
        foreach ($fields as $field) {
            if (array_key_exists($field['property'], $next)) {
                $values[$field['property']] = $next[$field['property']];
            }
        }
        $document = array('values' => count($values) > 0 ? $values : new stdClass());
        $problem = ConfigDocument::schemaProblem(self::valueSchema($fields), $document);
        if ($problem !== null) {
            throw new ConfigStorageException('invalid-document', $problem);
        }
        return $document;
    }

    // a form path made plain, or null when it is not allowed
    private static function cleanFormPath($value)
    {
        if (!is_string($value)) {
            return null;
        }
        $rel = strpos($value, './') === 0 ? substr($value, 2) : $value;
        if ($rel === '' || substr($rel, -5) !== '.json' || strpos($rel, '\\') !== false) {
            return null;
        }
        $segments = explode('/', $rel);
        foreach ($segments as $segment) {
            if (preg_match(self::SEGMENT, $segment) !== 1) {
                return null;
            }
        }
        return implode('/', $segments);
    }

    // the package folder of a registry theme's path: @scope/name or name
    private static function packageOf($themePath)
    {
        if (!is_string($themePath)) {
            return null;
        }
        $segments = explode('/', $themePath);
        $count = strpos($themePath, '@') === 0 ? 2 : 1;
        if (count($segments) <= $count) {
            return null;
        }
        $pkg = array_slice($segments, 0, $count);
        foreach ($pkg as $segment) {
            if (preg_match('/^@?[a-z0-9][a-z0-9._-]*$/', $segment) !== 1) {
                return null;
            }
        }
        return implode('/', $pkg);
    }

    /**
     * Where a theme's form is: array('root' => 'package', 'package', 'file'),
     * array('root' => 'site', 'file') or null
     *
     * @param mixed $registry the theme's registry entry
     * @param mixed $site site.json metadata.theme
     */
    public static function formLocation($registry, $site)
    {
        $registry = self::fieldsOf($registry);
        if (is_array($registry)) {
            $pkg = self::packageOf(isset($registry['path']) ? $registry['path'] : null);
            $file = self::cleanFormPath(isset($registry['settings']) ? $registry['settings'] : null);
            return $pkg !== null && $file !== null
                ? array('root' => 'package', 'package' => $pkg, 'file' => $file)
                : null;
        }
        $site = self::fieldsOf($site);
        // a site's own theme: its path is in the site, not a package
        if (is_array($site) && isset($site['path']) && is_string($site['path']) && strpos($site['path'], '@') !== 0) {
            $file = self::cleanFormPath(isset($site['settings']) ? $site['settings'] : null);
            return $file !== null ? array('root' => 'site', 'file' => $file) : null;
        }
        return null;
    }

    // the file at $rel under $folder, only when its real path stays in the folder
    private static function confined($folder, $rel)
    {
        $root = @realpath($folder);
        $file = @realpath($folder . '/' . $rel);
        if ($root === false || $file === false) {
            return null;
        }
        return strpos($file, $root . DIRECTORY_SEPARATOR) === 0 ? $file : null;
    }

    private static function readJson($file)
    {
        if ($file === null || !is_file($file) || filesize($file) > ConfigDocument::MAX_BYTES) {
            return null;
        }
        $raw = @file_get_contents($file);
        return is_string($raw) ? json_decode($raw, false) : null;
    }

    /**
     * The theme's form for this site: array('element', 'fields', 'defaults')
     * or null
     *
     * @param mixed $themes the theme registry (HAXCMS::getThemes())
     * @param HAXCMSSite $site
     * @param string $element theme element name
     */
    /**
     * Whether $element names a theme this site can use: one in the registry,
     * or the site's own theme. A known theme with no settings form reads as
     * an empty form (emptyView), an unknown one is not found. Same rule as
     * isKnownTheme in haxcms-nodejs.
     */
    public static function isKnownTheme($themes, $site, $element)
    {
        if (!is_string($element) || preg_match(ConfigStorage::MACHINE_NAME, $element) !== 1) {
            return false;
        }
        $themes = self::fieldsOf($themes);
        if (is_array($themes) && isset($themes[$element]) && self::isObject($themes[$element])) {
            return true;
        }
        $own = isset($site->manifest->metadata->theme) ? $site->manifest->metadata->theme : null;
        $ownFields = self::fieldsOf($own);
        return is_array($ownFields) && isset($ownFields['element']) && $ownFields['element'] === $element;
    }

    /**
     * What GET answers for a known theme with no settings form: nothing to
     * set, nothing saved
     */
    public static function emptyView($element)
    {
        return array('theme' => $element, 'fields' => array(), 'values' => new stdClass(), 'saved' => false);
    }

    public static function loadForm($themes, $site, $element)
    {
        if (!is_string($element) || preg_match(ConfigStorage::MACHINE_NAME, $element) !== 1) {
            return null;
        }
        $themes = self::fieldsOf($themes);
        $registry = is_array($themes) && isset($themes[$element]) && self::isObject($themes[$element])
            ? $themes[$element]
            : null;
        $own = isset($site->manifest->metadata->theme) ? $site->manifest->metadata->theme : null;
        $ownFields = self::fieldsOf($own);
        $siteTheme = is_array($ownFields) && isset($ownFields['element']) && $ownFields['element'] === $element ? $own : null;
        $where = self::formLocation($registry, $registry !== null ? null : $siteTheme);
        if ($where === null) {
            return null;
        }
        $folder = null;
        if ($where['root'] === 'package') {
            // the build the site loads its elements from: localBuildFile finds
            // files, so the package folder is the form file's path less the file
            $found = is_object($site) && method_exists($site, 'localBuildFile')
                ? $site->localBuildFile($where['package'] . '/' . $where['file'])
                : null;
            $suffix = '/' . $where['file'];
            if (is_string($found) && substr($found, -strlen($suffix)) === $suffix) {
                $folder = substr($found, 0, -strlen($suffix));
            }
        } else {
            $directory = StorageResolver::siteDirectoryOf($site);
            $folder = $directory !== '' ? $directory : null;
        }
        if ($folder === null) {
            return null;
        }
        $form = self::readJson(self::confined($folder, $where['file']));
        if (!self::isObject($form)) {
            return null;
        }
        $dir = dirname($where['file']);
        $defaultsRel = ($dir === '.' ? '' : $dir . '/') . 'settings.defaults.json';
        $defaults = self::fieldsOf(self::readJson(self::confined($folder, $defaultsRel)));
        return array(
            'element' => $element,
            'fields' => self::keptFields($form),
            'defaults' => is_array($defaults) ? $defaults : array(),
        );
    }

    /**
     * The theme-settings storage for a site
     */
    public static function storageFor($site, $context = array())
    {
        $registry = new EntityRegistry($site);
        return new ConfigStorage($registry->getDefinition(self::ENTITY_TYPE), array_merge(array(
            'site' => array(
                'siteDirectory' => StorageResolver::siteDirectoryOf($site),
                'id' => StorageResolver::siteUuidOf($site),
            ),
        ), $context));
    }

    // a value list for an answer: {} when empty
    private static function asObject($values)
    {
        return count($values) > 0 ? $values : new stdClass();
    }

    /**
     * What GET answers: theme, fields, values, saved
     */
    public static function view($form, $saved)
    {
        return array(
            'theme' => $form['element'],
            'fields' => $form['fields'],
            'values' => self::asObject(self::valuesInEffect($form['fields'], $form['defaults'], $saved)),
            'saved' => $saved !== null,
        );
    }

    public static function readView($storage, $form)
    {
        return self::view($form, $storage->read($form['element']));
    }

    /**
     * Save submitted values; the view of what was saved, or throws a
     * ConfigStorageException and writes nothing
     */
    public static function save($storage, $form, $submitted, $hooks = null)
    {
        $stored = $storage->update(
            $form['element'],
            function ($current) use ($form, $submitted, $hooks) {
                $next = ThemeSettingsForm::nextDocument($form['fields'], $form['defaults'], $current, $submitted);
                if ($hooks !== null) {
                    $hooks->ask($next['values'], isset($current['values']) ? $current['values'] : null);
                }
                return $next;
            },
            array('valueSchema' => self::valueSchema($form['fields']))
        );
        if ($hooks !== null) {
            $hooks->saved($stored['values']);
        }
        return self::view($form, $stored);
    }
}
