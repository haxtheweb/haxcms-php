<?php
include_once dirname(__FILE__) . '/JSONOutlineSchema.php';
/**
 * Page check status kept per site, for the workbench (haxtheweb/issues#3455).
 *
 * Page check runs in the browser (insights-analyzer.js), never here. The
 * editor reports a page's counts after it saves, and a site Insights scan
 * reports every page it scanned (POST x/api/v1/site/page-check). This class
 * stores those reports and rolls them up for listSites.
 *
 * Invariants:
 * - The record lives in the private config cascade, outside the site
 *   folder: <config>/siteData/<siteUuid>/page-check.json. A clone, commit or
 *   static build of the site never carries it, and saveOutline never
 *   touches it.
 * - The site UUID is the only part of the path that comes from data, and it
 *   must match SITE_UUID_PATTERN, so the record can never resolve outside
 *   <config>/siteData.
 * - Only ids of pages in the site's outline are stored or counted; counts
 *   are whole numbers from 0 to MAX_COUNT.
 * - A write is atomic (JSONOutlineSchema::writeFileAtomic): a failed write
 *   leaves the previous record as it was.
 * Mirrors haxcms-nodejs src/lib/pageCheckStatus.js.
 */
class PageCheckStatus
{
    const SITE_UUID_PATTERN = '/^[A-Za-z0-9_-]{1,128}$/';
    const MAX_COUNT = 100000;
    const FILE_NAME = 'page-check.json';
    private static $sources = array('save', 'insights');

    private static function emptyRecord()
    {
        return array('version' => 1, 'pages' => array());
    }

    /** Where a site's record lives, or null when the UUID cannot be used. */
    public static function recordPath($configDirectory, $siteUuid)
    {
        $uuid = is_scalar($siteUuid) ? (string) $siteUuid : '';
        if (!is_string($configDirectory) || $configDirectory === '' || !preg_match(self::SITE_UUID_PATTERN, $uuid)) {
            return null;
        }
        return rtrim($configDirectory, '/') . '/siteData/' . $uuid . '/' . self::FILE_NAME;
    }

    /** The stored record, or an empty one when there is none or it cannot be read. */
    public static function readRecord($configDirectory, $siteUuid)
    {
        $file = self::recordPath($configDirectory, $siteUuid);
        if ($file === null || !is_file($file)) {
            return self::emptyRecord();
        }
        $data = json_decode((string) @file_get_contents($file), true);
        if (is_array($data) && isset($data['pages']) && is_array($data['pages'])) {
            $pages = array();
            foreach ($data['pages'] as $id => $entry) {
                if (is_array($entry)) {
                    $pages[(string) $id] = $entry;
                }
            }
            return array('version' => 1, 'pages' => $pages);
        }
        // an unreadable record is treated as none; the next report replaces it
        return self::emptyRecord();
    }

    public static function toCount($value)
    {
        if (is_bool($value) || !is_numeric($value)) {
            return 0;
        }
        $n = (float) $value;
        if (!is_finite($n) || $n < 0) {
            return 0;
        }
        return (int) min(self::MAX_COUNT, floor($n));
    }

    private static function itemIds($items)
    {
        $ids = array();
        if (is_array($items)) {
            foreach ($items as $item) {
                $id = is_object($item) ? (isset($item->id) ? $item->id : null) : (is_array($item) && isset($item['id']) ? $item['id'] : null);
                if ($id !== null && $id !== '') {
                    $ids[(string) $id] = true;
                }
            }
        }
        return $ids;
    }

    /**
     * Check a report body. Answers array('error' => ...) or
     * array('source' => ..., 'pages' => ...) where pages holds only ids found
     * in the outline.
     */
    public static function validateReport($body, $items)
    {
        $data = is_array($body) ? $body : array();
        $source = array_key_exists('source', $data) ? $data['source'] : 'save';
        if (!is_string($source) || !in_array($source, self::$sources, true)) {
            return array('error' => 'invalid source value (save or insights)');
        }
        $pages = isset($data['pages']) ? $data['pages'] : null;
        // a JSON object decodes to an associative array; a JSON list does not count
        if (!is_array($pages) || (count($pages) > 0 && array_keys($pages) === range(0, count($pages) - 1))) {
            return array('error' => 'pages is required');
        }
        if (count($pages) === 0) {
            return array('error' => 'invalid pages value (no page of this site)');
        }
        $known = self::itemIds($items);
        $kept = array();
        foreach ($pages as $id => $entry) {
            $id = (string) $id;
            if (!isset($known[$id]) || !is_array($entry)) {
                continue;
            }
            $kept[$id] = array(
                'fix' => self::toCount(isset($entry['fix']) ? $entry['fix'] : 0),
                'check' => self::toCount(isset($entry['check']) ? $entry['check'] : 0),
            );
        }
        if (count($kept) === 0) {
            return array('error' => 'invalid pages value (no page of this site)');
        }
        return array('source' => $source, 'pages' => $kept);
    }

    /**
     * Store a validated report, merged over what is stored. Answers the record.
     * Throws when the record cannot be written; the previous record is kept.
     */
    public static function writeReport($configDirectory, $siteUuid, $report, $now = null)
    {
        $file = self::recordPath($configDirectory, $siteUuid);
        if ($file === null) {
            throw new RuntimeException('site has no usable id for page check status');
        }
        $record = self::readRecord($configDirectory, $siteUuid);
        $checked = is_int($now) ? $now : time();
        foreach ($report['pages'] as $id => $counts) {
            $record['pages'][(string) $id] = array(
                'fix' => $counts['fix'],
                'check' => $counts['check'],
                'checked' => $checked,
                'source' => $report['source'],
            );
        }
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException('unable to create the page check status folder');
        }
        $out = array('version' => 1, 'pages' => (object) $record['pages']);
        JSONOutlineSchema::writeFileAtomic($file, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return $record;
    }

    /**
     * Roll a record up over the pages still in the outline. Answers null when
     * none of them has been checked.
     */
    public static function summarize($record, $items)
    {
        $pages = (is_array($record) && isset($record['pages']) && is_array($record['pages'])) ? $record['pages'] : array();
        $known = self::itemIds($items);
        $fix = 0;
        $check = 0;
        $pagesChecked = 0;
        $checked = 0;
        foreach (array_keys($known) as $id) {
            if (!isset($pages[$id]) || !is_array($pages[$id])) {
                continue;
            }
            $entry = $pages[$id];
            $pagesChecked++;
            $fix += self::toCount(isset($entry['fix']) ? $entry['fix'] : 0);
            $check += self::toCount(isset($entry['check']) ? $entry['check'] : 0);
            if (isset($entry['checked']) && is_numeric($entry['checked']) && !is_bool($entry['checked']) && $entry['checked'] > 0) {
                $checked = max($checked, (int) floor((float) $entry['checked']));
            }
        }
        if ($pagesChecked === 0) {
            return null;
        }
        return array(
            'state' => $fix > 0 ? 'fix' : ($check > 0 ? 'check' : 'clear'),
            'fix' => $fix,
            'check' => $check,
            'pagesChecked' => $pagesChecked,
            'pagesTotal' => count($known),
            'checked' => $checked,
        );
    }
}
