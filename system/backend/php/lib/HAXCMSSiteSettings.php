<?php
include_once dirname(__FILE__) . '/SanitizeContent.php';
include_once dirname(__FILE__) . '/Licenses.php';
include_once dirname(__FILE__) . '/HAXCMSLineage.php';
include_once dirname(__FILE__) . '/HAXCMSSameAs.php';
include_once dirname(__FILE__) . '/HAXCMSSiteDiscovery.php';

/** A site setting that can't be saved: the HTTP status, why, and which one. */
class HAXCMSSiteSettingsException extends RuntimeException
{
    public $status;
    public $setting;

    public function __construct($status, $message, $setting = '')
    {
        parent::__construct($message);
        $this->status = $status;
        $this->setting = $setting;
    }

    /** what an operation answers for a refused save */
    public function failure()
    {
        return array('__failed' => array('status' => $this->status, 'message' => $this->getMessage()));
    }
}

/**
 * Site settings (haxtheweb/issues#3483): the one set of rules for the values
 * a site keeps about itself in site.json (title, description, license,
 * metadata.author, metadata.site and metadata.site.settings). Every door
 * uses it: the site details, SEO and appearance screens, in-place edits
 * (SiteDetailOperations.php) and /x/api/v1/site/settings.
 * Spec: https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#site-settings-the-site-settings-entity
 * Mirrors haxcms-nodejs src/lib/siteSettings.js.
 *
 * Invariants:
 * - values stay at the keys they have always had; nothing moves
 * - reading never checks: a value an old site holds is answered as it is
 * - every value of a save is checked before any is written, so a refused
 *   save changes nothing
 * - only the named keys change; a key this file does not know is kept
 * - a license or email that did not change is always accepted, so an old
 *   value can't block saving the others
 * - an address passes the URL allow-list; one that does not is refused, not
 *   stored as empty
 * - the logo never names a path outside the site: it is read from disk
 * - attribution stays on while the site holds a lineage
 */
class HAXCMSSiteSettings
{
    const EMAIL = '/^[^\\s@<>"\']+@[^\\s@<>"\']+\\.[^\\s@<>"\']+$/';

    // name => at: the objects that hold it, key, rule, form: the settings
    // form a platform can turn off, theme: an appearance value, not a site
    // setting
    const FIELDS = array(
        'title' => array('at' => array(), 'key' => 'title', 'rule' => 'title'),
        'description' => array('at' => array(), 'key' => 'description', 'rule' => 'text'),
        'license' => array('at' => array(), 'key' => 'license', 'rule' => 'license', 'form' => 'authorManifest'),
        'attribution' => array('at' => array('metadata', 'site', 'settings'), 'key' => 'attribution', 'rule' => 'attribution', 'form' => 'authorManifest'),
        'authorName' => array('at' => array('metadata', 'author'), 'key' => 'name', 'rule' => 'text', 'form' => 'authorManifest'),
        'authorImage' => array('at' => array('metadata', 'author'), 'key' => 'image', 'rule' => 'file', 'form' => 'authorManifest'),
        'authorEmail' => array('at' => array('metadata', 'author'), 'key' => 'email', 'rule' => 'email', 'form' => 'authorManifest'),
        'authorPhone' => array('at' => array('metadata', 'author'), 'key' => 'phone', 'rule' => 'text', 'form' => 'authorManifest'),
        'authorLocation' => array('at' => array('metadata', 'author'), 'key' => 'location', 'rule' => 'text', 'form' => 'authorManifest'),
        'authorWebsite' => array('at' => array('metadata', 'author'), 'key' => 'website', 'rule' => 'link', 'form' => 'authorManifest'),
        'authorWebsite2' => array('at' => array('metadata', 'author'), 'key' => 'website2', 'rule' => 'link', 'form' => 'authorManifest'),
        'authorSocialLink' => array('at' => array('metadata', 'author'), 'key' => 'socialLink', 'rule' => 'link', 'form' => 'authorManifest'),
        'authorSocialLink2' => array('at' => array('metadata', 'author'), 'key' => 'socialLink2', 'rule' => 'link', 'form' => 'authorManifest'),
        'logo' => array('at' => array('metadata', 'site'), 'key' => 'logo', 'rule' => 'logo', 'form' => 'seoManifest'),
        'domain' => array('at' => array('metadata', 'site'), 'key' => 'domain', 'rule' => 'domain', 'form' => 'seoManifest'),
        'sameAs' => array('at' => array('metadata', 'site'), 'key' => 'sameAs', 'rule' => 'sameAs', 'form' => 'seoManifest'),
        'keywords' => array('at' => array('metadata', 'site'), 'key' => 'keywords', 'rule' => 'keywords', 'form' => 'seoManifest'),
        'mcp' => array('at' => array('metadata', 'site'), 'key' => 'mcp', 'rule' => 'mcp', 'form' => 'seoManifest'),
        'homePageId' => array('at' => array('metadata', 'site'), 'key' => 'homePageId', 'rule' => 'page', 'form' => 'siteManifest'),
        'lang' => array('at' => array('metadata', 'site', 'settings'), 'key' => 'lang', 'rule' => 'setting', 'form' => 'seoManifest'),
        'gaID' => array('at' => array('metadata', 'site', 'settings'), 'key' => 'gaID', 'rule' => 'setting', 'form' => 'seoManifest'),
        'private' => array('at' => array('metadata', 'site', 'settings'), 'key' => 'private', 'rule' => 'flag', 'form' => 'seoManifest'),
        'canonical' => array('at' => array('metadata', 'site', 'settings'), 'key' => 'canonical', 'rule' => 'flag', 'form' => 'seoManifest'),
        'pathauto' => array('at' => array('metadata', 'site', 'settings'), 'key' => 'pathauto', 'rule' => 'flag', 'form' => 'seoManifest'),
        'publishPagesOn' => array('at' => array('metadata', 'site', 'settings'), 'key' => 'publishPagesOn', 'rule' => 'flag', 'form' => 'seoManifest'),
        // absent means off: a visitor sees a "Log in" link only where the
        // site's owner asked for one (haxtheweb/issues#2345)
        'loginLink' => array('at' => array('metadata', 'site', 'settings'), 'key' => 'loginLink', 'rule' => 'flag', 'form' => 'seoManifest'),
        // absent means on (SiteRedirects.php)
        'recordRedirects' => array('at' => array('metadata', 'site', 'settings'), 'key' => 'recordRedirects', 'rule' => 'flag', 'form' => 'seoManifest'),
        'sw' => array('at' => array('metadata', 'site', 'settings'), 'key' => 'sw', 'rule' => 'flag', 'form' => 'siteManifest'),
        'forceUpgrade' => array('at' => array('metadata', 'site', 'settings'), 'key' => 'forceUpgrade', 'rule' => 'flag', 'form' => 'siteManifest'),
        'pageCache' => array('at' => array('metadata', 'site', 'settings'), 'key' => 'pageCache', 'rule' => 'flag', 'form' => 'siteManifest'),
        'icon' => array('at' => array('metadata', 'theme', 'variables'), 'key' => 'icon', 'rule' => 'setting', 'theme' => true),
        'image' => array('at' => array('metadata', 'theme', 'variables'), 'key' => 'image', 'rule' => 'file', 'theme' => true),
        'imageAlt' => array('at' => array('metadata', 'theme', 'variables'), 'key' => 'imageAlt', 'rule' => 'alt', 'theme' => true),
        'imageLink' => array('at' => array('metadata', 'theme', 'variables'), 'key' => 'imageLink', 'rule' => 'link', 'theme' => true),
    );

    const FORM_REFUSED = array(
        'authorManifest' => 'Author settings are disabled for this site',
        'seoManifest' => 'SEO settings are disabled for this site',
        'siteManifest' => 'Manifest editing is disabled for this site',
    );

    const LISTS = array('sameAs', 'keywords', 'mcp');

    private static function asText($value)
    {
        return is_string($value) || is_int($value) || is_float($value) ? (string) $value : '';
    }

    // true, false, or null when the value says neither
    private static function asFlag($value)
    {
        if (is_bool($value)) {
            return $value;
        }
        $text = strtolower(trim(self::asText($value)));
        if (in_array($text, array('1', 'true', 'on', 'yes'), true)) {
            return true;
        }
        return in_array($text, array('0', 'false', 'off', 'no'), true) ? false : null;
    }

    private static function holderOf($site, $at, $create = false)
    {
        $holder = $site->manifest;
        foreach ($at as $key) {
            if (!isset($holder->{$key}) || !is_object($holder->{$key})) {
                if (!$create) {
                    return null;
                }
                $holder->{$key} = new stdClass();
            }
            $holder = $holder->{$key};
        }
        return $holder;
    }

    private static function storedValue($site, $name)
    {
        $field = self::FIELDS[$name];
        $holder = self::holderOf($site, $field['at']);
        return $holder !== null && isset($holder->{$field['key']}) ? $holder->{$field['key']} : null;
    }

    private static function hasPage($site, $id)
    {
        $items = isset($site->manifest->items) && is_array($site->manifest->items) ? $site->manifest->items : array();
        foreach ($items as $item) {
            if (isset($item->id) && $item->id === $id) {
                return true;
            }
        }
        return false;
    }

    private static function answer($value)
    {
        return $value === '' ? array('empty' => true) : array('value' => $value);
    }

    /**
     * One value by its rule: array('value' => x) to store it, 'empty' when
     * there is no value, 'keep' to leave what is stored. Throws
     * HAXCMSSiteSettingsException when the value can't be used.
     */
    private static function checked($site, $name, $input)
    {
        $refuse = function ($message, $status = 400) use ($name) {
            return new HAXCMSSiteSettingsException($status, $message, $name);
        };
        $rule = self::FIELDS[$name]['rule'];
        $text = trim(self::asText($input));
        switch ($rule) {
            case 'title':
                $title = trim(strip_tags($text));
                if ($title === '' || strtolower($title) === 'null') {
                    throw $refuse('A site title is required');
                }
                return array('value' => $title);
            case 'text':
                return self::answer(trim(SanitizeContent::plainText($text)));
            case 'alt':
                // plain text, not entity-encoded: themes escape it when they draw it
                return self::answer(trim(strip_tags($text)));
            case 'setting':
                return self::answer(SanitizeContent::sanitizeSettingText($text));
            case 'license':
                if ($text !== '' && $text === self::storedValue($site, $name)) {
                    return array('keep' => true);
                }
                $code = HAXCMSLicenses::normalize(strip_tags($text));
                if (!$code) {
                    throw $refuse('The license must be one on the list');
                }
                return array('value' => $code);
            case 'email':
                $email = preg_replace('/ *@ */', '@', trim(strip_tags($text)), 1);
                if ($email === '') {
                    return array('empty' => true);
                }
                if ($text === self::storedValue($site, $name)) {
                    return array('keep' => true);
                }
                if (strlen($email) > 254 || !preg_match(self::EMAIL, $email)) {
                    throw $refuse('That is not an email address');
                }
                return array('value' => $email);
            case 'file':
            case 'link':
            case 'logo':
                if ($text === '') {
                    return array('empty' => true);
                }
                $address = SanitizeContent::sanitizeURLValue(
                    trim((string) preg_replace('/[\x00-\x1f\x7f]/', '', strip_tags($text))),
                    ''
                );
                if ($rule === 'logo') {
                    if ($address === '' || SanitizeContent::isUnsafeRelativePath($address)) {
                        throw $refuse('The logo must be a file in this site or a web address');
                    }
                } elseif ($address === '') {
                    throw $refuse($name . ($rule === 'file'
                        ? ' must be a file path or web address'
                        : ' must be a web address'));
                }
                return array('value' => $address);
            case 'domain':
                // also written to the CNAME file, so only URL characters are kept
                $domain = SanitizeContent::sanitizeURLValue(SanitizeContent::sanitizeURLChars($text), '');
                if ($text !== '' && $domain === '') {
                    throw $refuse('The domain must be a web address');
                }
                return self::answer($domain);
            case 'page':
                if ($text === '') {
                    return array('empty' => true);
                }
                if (!self::hasPage($site, $text)) {
                    throw $refuse('The home page must be a page in this site');
                }
                return array('value' => $text);
            case 'flag':
                $flag = self::asFlag($input);
                return $flag === null ? array('keep' => true) : array('value' => $flag);
            case 'attribution':
                $flag = self::asFlag($input);
                if ($flag === null) {
                    return array('keep' => true);
                }
                if (!$flag && HAXCMSLineage::attributionRequired($site)) {
                    throw $refuse('This site credits work it was remixed from, so attribution stays on', 409);
                }
                return array('value' => $flag);
            case 'sameAs':
                $list = HAXCMSSameAs::normalize($input);
                break;
            case 'keywords':
                $list = HAXCMSSiteDiscovery::normalizeKeywords($input);
                break;
            default:
                $list = HAXCMSSiteDiscovery::normalizeMcpServers($input);
        }
        return count($list) > 0 ? array('value' => $list) : array('empty' => true);
    }

    private static function store($site, $name, $result, $storeEmpty)
    {
        if (isset($result['keep'])) {
            return;
        }
        $field = self::FIELDS[$name];
        $holder = self::holderOf($site, $field['at'], true);
        $settings = $name === 'homePageId' ? self::holderOf($site, array('metadata', 'site', 'settings')) : null;
        if ($settings !== null) {
            // older saves also wrote it here
            unset($settings->homePageId);
        }
        if (!isset($result['empty'])) {
            $holder->{$field['key']} = $result['value'];
        } elseif ($storeEmpty && !in_array($field['rule'], self::LISTS, true)) {
            $holder->{$field['key']} = '';
        } else {
            unset($holder->{$field['key']});
        }
    }

    /**
     * The values of a settings form. A form sends every field it shows, so
     * it is forgiving where a value has an obvious safe reading: null (no
     * answer) and a blank license leave what is stored, a start page that is
     * gone is unset, and attribution a remix requires stays on. Blank text
     * is stored as '', as the forms always have.
     */
    public static function applyForm($site, $values)
    {
        $results = array();
        foreach ($values as $name => $input) {
            if ($input === null && !in_array($name, self::LISTS, true)) {
                continue;
            }
            if ($name === 'license' && trim(self::asText($input)) === '') {
                continue;
            }
            if ($name === 'attribution' && HAXCMSLineage::attributionRequired($site)) {
                $input = self::asFlag($input) === null ? null : true;
            }
            if ($name === 'homePageId' && !self::hasPage($site, trim(self::asText($input)))) {
                $input = '';
            }
            $results[$name] = self::checked($site, $name, $input);
        }
        foreach ($results as $name => $result) {
            self::store($site, $name, $result, $name !== 'homePageId');
        }
    }

    // what a save through the API may send for a rule
    private static function typeProblem($name, $input)
    {
        $rule = self::FIELDS[$name]['rule'];
        if ($rule === 'flag' || $rule === 'attribution') {
            return is_bool($input) || ($input === null && $rule === 'flag') ? '' : $name . ' must be true or false';
        }
        if (in_array($rule, self::LISTS, true)) {
            $isList = is_array($input) && ($input === array() || array_keys($input) === range(0, count($input) - 1));
            return $input === null || $isList ? '' : $name . ' must be a list';
        }
        return $input === null || is_string($input) ? '' : $name . ' must be text';
    }

    /**
     * Change the named settings and nothing else: null or '' removes a value.
     * $names limits which may be sent (the API leaves appearance values out).
     */
    public static function applySettings($site, $changes, $names = null)
    {
        if (!is_array($changes) || count($changes) === 0) {
            throw new HAXCMSSiteSettingsException(400, 'settings must name at least one setting');
        }
        if ($names === null) {
            $names = self::settingNames();
        }
        $results = array();
        foreach ($changes as $name => $input) {
            if (!in_array((string) $name, $names, true)) {
                throw new HAXCMSSiteSettingsException(400, 'Unknown site setting "' . $name . '"');
            }
            $field = self::FIELDS[$name];
            if (isset($field['form']) && !self::platformAllows($site, $field['form'])) {
                throw new HAXCMSSiteSettingsException(403, self::FORM_REFUSED[$field['form']], $name);
            }
            $problem = self::typeProblem($name, $input);
            if ($problem !== '') {
                throw new HAXCMSSiteSettingsException(400, $problem, $name);
            }
            $results[$name] = $field['rule'] === 'flag' && $input === null
                ? array('empty' => true)
                : self::checked($site, $name, $input);
        }
        foreach ($results as $name => $result) {
            self::store($site, $name, $result, false);
        }
    }

    public static function settingNames()
    {
        return array_keys(array_filter(self::FIELDS, function ($field) {
            return !isset($field['theme']);
        }));
    }

    /** Every site setting as stored, null for one the site doesn't have. */
    public static function readSettings($site)
    {
        $out = array();
        foreach (self::settingNames() as $name) {
            $out[$name] = self::storedValue($site, $name);
        }
        return $out;
    }

    /**
     * The settings that came across, by name; one that did not is left as it
     * is. $form is name => key in $section.
     */
    public static function submitted($form, $section)
    {
        $values = array();
        foreach ($form as $name => $key) {
            if (is_array($section) && array_key_exists($key, $section)) {
                $values[$name] = $section[$key];
            }
        }
        return $values;
    }

    /**
     * A Kit can keep its palette (platform feature "palette" off). Call
     * before a theme save; the function it answers puts the palette back
     * afterwards, a theme change included.
     */
    public static function keepLockedPalette($site)
    {
        $features = isset($site->manifest->metadata->platform->features) ? $site->manifest->metadata->platform->features : null;
        if (!is_object($features) || !isset($features->palette) || $features->palette !== false) {
            return function () {
            };
        }
        $at = array('metadata', 'theme', 'variables');
        $variables = self::holderOf($site, $at);
        $palette = $variables !== null && isset($variables->palette) && is_string($variables->palette)
            ? $variables->palette
            : null;
        return function () use ($site, $at, $palette) {
            $holder = self::holderOf($site, $at, true);
            if ($palette === null) {
                unset($holder->palette);
            } else {
                $holder->palette = $palette;
            }
        };
    }

    /** Whether the site's platform leaves a settings form on. */
    public static function formAllowed($site, $form)
    {
        return self::platformAllows($site, $form);
    }

    /**
     * The platform check of Operations::platformAllows for the settings
     * forms: platform.features first, then the legacy flags on platform
     * (haxcms-nodejs src/lib/platformFeatures.js)
     */
    private static function platformAllows($site, $capability)
    {
        if (
            !isset($site->manifest->metadata->platform) ||
            (!is_object($site->manifest->metadata->platform) && !is_array($site->manifest->metadata->platform))
        ) {
            return true;
        }
        $platform = (array) $site->manifest->metadata->platform;
        $sources = array();
        if (isset($platform['features']) && (is_object($platform['features']) || is_array($platform['features']))) {
            $sources[] = (array) $platform['features'];
        }
        $sources[] = $platform;
        foreach ($sources as $source) {
            foreach ($capability === 'siteManifest' ? array('siteManifest', 'manifest') : array($capability) as $key) {
                if (array_key_exists($key, $source) && is_bool($source[$key])) {
                    return $source[$key] !== false;
                }
            }
        }
        return true;
    }
}
