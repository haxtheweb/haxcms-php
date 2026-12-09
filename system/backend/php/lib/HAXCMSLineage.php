<?php
/**
 * Lineage of a site made from a remixed Kit, and the attribution notice
 * built from it (haxtheweb/issues#2743). Spec and conformance cases
 * (lineage.json):
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#lineage-the-lineage-entity
 * The lineage format is kit-schema's (SPEC.md, Lineage).
 * Mirrors haxcms-nodejs src/lib/lineage.js.
 *
 * Invariants:
 * - a lineage is stored only through ConfigStorage at site scope
 *   (<site>/_config/lineage.json), so it is public, cloned and published,
 *   written atomically inside the site write lock;
 * - nothing is written unless every entry keeps the rules: http(s)
 *   addresses only, a safe license id, a YYYY-MM-DD date, the first entry
 *   unmodified, and nothing after a NoDerivatives license;
 * - a save may only extend what is stored, so attribution is added to but
 *   never edited or removed;
 * - the notice is built only from stored entries and every text and
 *   attribute in it is escaped, so a lineage can never put markup or a
 *   script on a page; it is stamped, never stored as a region record.
 * - attribution is opt in (metadata.site.settings.attribution, true): a
 *   site without it is never asked for its lineage by the front end. Saving
 *   a lineage turns it on, and it stays on while the site holds a lineage,
 *   so credit that came with a remix can't be switched off.
 */
include_once dirname(__FILE__) . '/EntityRegistry.php';
include_once dirname(__FILE__) . '/ConfigStorage.php';
include_once dirname(__FILE__) . '/ConfigDocument.php';
include_once dirname(__FILE__) . '/StorageResolver.php';

class HAXCMSLineageException extends RuntimeException
{
    public $errorCode;
    public $status;

    public function __construct($errorCode, $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
        $this->errorCode = $errorCode;
        $this->status = $errorCode === 'lineage-not-extended' ? 409 : 400;
    }
}

class HAXCMSLineage
{
    const KEY = 'lineage';
    const LICENSE_ID = '/^[A-Za-z0-9][A-Za-z0-9.+-]{0,63}$/';
    const DATE = '/^\d{4}-\d{2}-\d{2}$/';
    const NO_DERIVATIVES = '/(^|-)ND(-|$)/i';
    const SHARE_ALIKE = '/(^|-)SA(-|$)/i';

    private static function isObject($value)
    {
        return is_array($value) && ($value === array() || array_keys($value) !== range(0, count($value) - 1));
    }

    public static function isHttpUrl($value)
    {
        if (!is_string($value) || $value === '') {
            return false;
        }
        $parts = parse_url($value);
        if (!is_array($parts) || !isset($parts['scheme']) || !isset($parts['host']) || $parts['host'] === '') {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        return $scheme === 'http' || $scheme === 'https';
    }

    /** The rule a list of entries breaks, or null. */
    public static function lineageProblem($entries)
    {
        if (!is_array($entries) || count($entries) === 0 || self::isObject($entries)) {
            return 'a lineage has at least one entry';
        }
        foreach (array_values($entries) as $i => $entry) {
            $n = $i + 1;
            if (!self::isObject($entry)) {
                return 'entry ' . $n . ' is not an object';
            }
            $license = isset($entry['license']) && self::isObject($entry['license']) ? $entry['license'] : array();
            $addresses = array(
                array(true, isset($entry['source']) ? $entry['source'] : null),
                array(true, isset($license['url']) ? $license['url'] : null),
            );
            foreach (array('author', 'assembledBy', 'generator') as $party) {
                if (isset($entry[$party]) && self::isObject($entry[$party]) && array_key_exists('url', $entry[$party])) {
                    $addresses[] = array(true, $entry[$party]['url']);
                }
            }
            if (isset($entry['kit']) && self::isObject($entry['kit'])) {
                $addresses[] = array(true, isset($entry['kit']['supplier']) ? $entry['kit']['supplier'] : null);
            }
            foreach ($addresses as $address) {
                if (!self::isHttpUrl($address[1])) {
                    return 'entry ' . $n . ' has an address that is not http or https';
                }
            }
            if (!isset($license['id']) || !is_string($license['id']) || preg_match(self::LICENSE_ID, $license['id']) !== 1) {
                return 'entry ' . $n . ' has a license id that is not an SPDX-style id';
            }
            if (!isset($entry['date']) || !is_string($entry['date']) || preg_match(self::DATE, $entry['date']) !== 1) {
                return 'entry ' . $n . ' has a date that is not YYYY-MM-DD';
            }
            if ($i === 0 && (!isset($entry['modified']) || $entry['modified'] !== false)) {
                return 'the first entry is the original, so it is not modified';
            }
            if ($i > 0) {
                $before = array_values($entries)[$i - 1];
                if (preg_match(self::NO_DERIVATIVES, (string) $before['license']['id']) === 1) {
                    return 'entry ' . $n . ' follows a license that allows no derivatives';
                }
            }
        }
        return null;
    }

    public static function checkEntries($entries)
    {
        $problem = self::lineageProblem($entries);
        if ($problem !== null) {
            throw new HAXCMSLineageException('invalid-lineage', $problem);
        }
    }

    /** Whether an offered lineage may be remixed; throws invalid-lineage or license-forbids-remix. */
    public static function remixAllowed($entries)
    {
        self::checkEntries($entries);
        $list = array_values($entries);
        $last = $list[count($list) - 1];
        if (preg_match(self::NO_DERIVATIVES, (string) $last['license']['id']) === 1) {
            throw new HAXCMSLineageException('license-forbids-remix', 'The license of this site allows no derivatives');
        }
        return true;
    }

    /** Whether any entry's license is ShareAlike. */
    public static function shareAlike($entries)
    {
        foreach (is_array($entries) ? $entries : array() as $entry) {
            if (self::isObject($entry) && isset($entry['license']['id']) && preg_match(self::SHARE_ALIKE, (string) $entry['license']['id']) === 1) {
                return true;
            }
        }
        return false;
    }

    private static function definition($site)
    {
        $registry = new EntityRegistry($site);
        return $registry->getDefinition('lineage');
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

    private static function canonical($value)
    {
        if ($value instanceof stdClass) {
            $value = get_object_vars($value);
        }
        if (is_array($value)) {
            if (self::isObject($value)) {
                ksort($value);
            }
            foreach ($value as $k => $v) {
                $value[$k] = self::canonical($v);
            }
        }
        return $value;
    }

    /**
     * Save a site's lineage (on import of a remix): the value schema, then the
     * lineage rules, then the append-only check, inside the site lock.
     */
    public static function save($site, $entries)
    {
        $definition = self::definition($site);
        $storageBlock = $definition->getStorageBlock();
        $document = array('entries' => $entries);
        $problem = ConfigDocument::shapeProblem($document);
        if ($problem === null && isset($storageBlock['valueSchema'])) {
            $problem = ConfigDocument::schemaProblem($storageBlock['valueSchema'], $document, 'document', array());
        }
        if ($problem !== null) {
            throw new ConfigStorageException('invalid-document', $problem);
        }
        self::checkEntries($entries);
        $entries = array_values($entries);
        $saved = self::storageFor($site)->update(self::KEY, function ($current) use ($entries) {
            $stored = is_array($current) && isset($current['entries']) && is_array($current['entries'])
                ? array_values($current['entries'])
                : array();
            if (count($stored) > count($entries)) {
                throw new HAXCMSLineageException('lineage-not-extended', 'A lineage can only be extended; stored entries stay as they are');
            }
            foreach ($stored as $i => $entry) {
                if (json_encode(HAXCMSLineage::canonical($entry)) !== json_encode(HAXCMSLineage::canonical($entries[$i]))) {
                    throw new HAXCMSLineageException('lineage-not-extended', 'A lineage can only be extended; stored entries stay as they are');
                }
            }
            return array('entries' => $entries);
        });
        self::markAttribution($site);
        return $saved;
    }

    /** Whether the site has attribution turned on (opt in). */
    public static function attributionOn($site)
    {
        return is_object($site) && isset($site->manifest->metadata->site->settings) &&
            is_object($site->manifest->metadata->site->settings) &&
            isset($site->manifest->metadata->site->settings->attribution) &&
            $site->manifest->metadata->site->settings->attribution === true;
    }

    /** Whether the site holds a lineage, so its attribution must stay on. */
    public static function attributionRequired($site)
    {
        return count(self::entriesOf($site)) > 0;
    }

    // turn attribution on (a lineage was saved), saving site.json when it changed
    private static function markAttribution($site)
    {
        if (!is_object($site) || !isset($site->manifest) || !is_object($site->manifest) || self::attributionOn($site)) {
            return;
        }
        $manifest = $site->manifest;
        if (!isset($manifest->metadata) || !is_object($manifest->metadata)) {
            $manifest->metadata = new stdClass();
        }
        if (!isset($manifest->metadata->site) || !is_object($manifest->metadata->site)) {
            $manifest->metadata->site = new stdClass();
        }
        if (!isset($manifest->metadata->site->settings) || !is_object($manifest->metadata->site->settings)) {
            $manifest->metadata->site->settings = new stdClass();
        }
        $manifest->metadata->site->settings->attribution = true;
        if (method_exists($manifest, 'save')) {
            $manifest->save(false);
        }
    }

    /** The stored document, or null. */
    public static function load($site)
    {
        return self::storageFor($site)->read(self::KEY);
    }

    /** The site's entries, array() when it has none or they can't be read. */
    public static function entriesOf($site)
    {
        try {
            $doc = self::load($site);
        } catch (Throwable $e) {
            return array();
        }
        return is_array($doc) && isset($doc['entries']) && is_array($doc['entries']) ? array_values($doc['entries']) : array();
    }

    private static function escape($value)
    {
        return str_replace(
            array('&', '<', '>', '"'),
            array('&amp;', '&lt;', '&gt;', '&quot;'),
            (string) $value
        );
    }

    // Security (SEC-SANITIZE): a link in the notice is an http(s) address or it is not a link. Entries are checked
    // when they are saved, and checked again here, because the notice is built from the file on disk and is stamped
    // into every page, published static copies included. Anything else is shown as its text.
    private static function noticeLink($url, $text, $attributes = '')
    {
        return self::isHttpUrl($url)
            ? '<a href="' . self::escape($url) . '"' . $attributes . '>' . $text . '</a>'
            : $text;
    }

    /** The attribution notice for these entries, '' when there are none. */
    public static function notice($entries)
    {
        if (!is_array($entries) || count($entries) === 0) {
            return '';
        }
        $items = '';
        foreach ($entries as $entry) {
            $entry = is_array($entry) ? $entry : array();
            $author = isset($entry['author']) && is_array($entry['author']) ? $entry['author'] : array('name' => '');
            $by = self::noticeLink(isset($author['url']) ? $author['url'] : '', self::escape(isset($author['name']) ? $author['name'] : ''));
            $license = isset($entry['license']) && is_array($entry['license']) ? $entry['license'] : array();
            $items .= '<li>'
                . self::noticeLink(isset($entry['source']) ? $entry['source'] : '', self::escape(isset($entry['title']) ? $entry['title'] : ''))
                . ' by ' . $by . ', '
                . self::noticeLink(isset($license['url']) ? $license['url'] : '', self::escape(isset($license['id']) ? $license['id'] : ''), ' rel="license"')
                . (isset($entry['modified']) && $entry['modified'] === true ? ', changed' : '')
                . '</li>';
        }
        return '<aside class="haxcms-attribution" data-haxcms-attribution aria-label="Attribution">'
            . '<p>This site is a remix of:</p><ul>' . $items . '</ul></aside>';
    }

    /**
     * Put the notice as the last child of the footerPrimary site-region, or
     * just before </body> when there is none; markup unchanged when there is
     * no lineage or no place for it.
     */
    public static function stampNotice($markup, $entries)
    {
        $html = self::notice($entries);
        if ($html === '' || !is_string($markup)) {
            return $markup;
        }
        if (preg_match('/<site-region\b[^>]*\bname\s*=\s*"footerPrimary"[^>]*>/i', $markup, $m, PREG_OFFSET_CAPTURE) === 1) {
            $close = strpos($markup, '</site-region>', $m[0][1] + strlen($m[0][0]));
            if ($close !== false) {
                return substr($markup, 0, $close) . $html . substr($markup, $close);
            }
        }
        $body = strrpos(strtolower($markup), '</body>');
        if ($body !== false) {
            return substr($markup, 0, $body) . $html . substr($markup, $body);
        }
        return $markup;
    }
}
