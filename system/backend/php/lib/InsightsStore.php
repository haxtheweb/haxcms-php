<?php
include_once dirname(__FILE__) . '/JSONOutlineSchema.php';
include_once dirname(__FILE__) . '/PageCheckStatus.php';
/**
 * What Reports (Insights) keeps per site (haxtheweb/issues#3574): the
 * settings people changed, and the totals of past scans.
 *
 * The scan itself runs in the browser (insights-analyzer.js), never here.
 * After a whole-site scan the browser sends its totals; this class keeps one
 * set per day so Reports can show what changed. Nothing here is needed to
 * run a scan, and no server-side scheduler or CLI is involved.
 *
 * Invariants:
 * - The record lives in the private config cascade, outside the site folder:
 *   <config>/siteData/<siteUuid>/insights.json. A clone, commit or static
 *   build of the site never carries it, and saveOutline never touches it.
 * - The site UUID is the only part of the path that comes from data, and it
 *   must match PageCheckStatus::SITE_UUID_PATTERN.
 * - Only the settings in SETTINGS are stored, each a whole number within its
 *   range. A setting that is not stored means "the default", which the
 *   front end's rules own.
 * - Only the totals in TOTALS are stored: whole numbers, no page titles,
 *   addresses or people. One entry per UTC day, at most MAX_SCANS.
 * - A write is atomic (JSONOutlineSchema::writeFileAtomic): a failed write
 *   leaves the previous record as it was.
 * Mirrors haxcms-nodejs src/lib/insightsStore.js.
 */
class InsightsStore
{
    const FILE_NAME = 'insights.json';
    const MAX_SCANS = 400;
    const MAX_TOTAL = 1000000000;
    const DAY = 86400;

    // name => lowest, highest
    const SETTINGS = array(
        'longPageParagraphs' => array(1, 500),
        'paragraphsPerHeadingWarn' => array(1, 100),
        'thinMaxWords' => array(1, 5000),
        'ageWarningYears' => array(1, 50),
        'ageDangerYears' => array(1, 50),
        // the bell reminds about pages not saved for this many days; not stored = off
        'reminderDays' => array(30, 3650),
        // Reports scans again when the last one is this many days old; not stored = off
        'rescanDays' => array(1, 365),
        // outside links are checked again when the last answer is this many
        // days old, and the bell says which stopped working; not stored = off
        'linkRecheckDays' => array(1, 365),
    );

    // name => highest
    const TOTALS = array(
        'pages' => self::MAX_TOTAL,
        'words' => self::MAX_TOTAL,
        'paragraphs' => self::MAX_TOTAL,
        'images' => self::MAX_TOTAL,
        'videos' => self::MAX_TOTAL,
        'accessibilityErrors' => self::MAX_TOTAL,
        'fix' => self::MAX_TOTAL,
        'check' => self::MAX_TOTAL,
        'score' => 100,
    );

    /** Where a site's record lives, or null when the UUID cannot be used. */
    public static function recordPath($configDirectory, $siteUuid)
    {
        $uuid = is_scalar($siteUuid) ? (string) $siteUuid : '';
        if (!is_string($configDirectory) || $configDirectory === '' || !preg_match(PageCheckStatus::SITE_UUID_PATTERN, $uuid)) {
            return null;
        }
        return rtrim($configDirectory, '/') . '/siteData/' . $uuid . '/' . self::FILE_NAME;
    }

    /** a whole number (5 or 5.0, as JSON has one number type) in range, or null */
    private static function whole($value, $low, $high)
    {
        if (is_float($value) && is_finite($value) && floor($value) === $value && abs($value) <= self::MAX_TOTAL) {
            $value = (int) $value;
        }
        return is_int($value) && $value >= $low && $value <= $high ? $value : null;
    }

    private static function cleanSettings($raw)
    {
        $settings = array();
        foreach (self::SETTINGS as $key => $range) {
            $value = is_array($raw) && isset($raw[$key]) ? self::whole($raw[$key], $range[0], $range[1]) : null;
            if ($value !== null) {
                $settings[$key] = $value;
            }
        }
        return $settings;
    }

    private static function cleanScan($raw)
    {
        if (!is_array($raw) || !isset($raw['at']) || !is_int($raw['at']) || $raw['at'] <= 0) {
            return null;
        }
        $scan = array('at' => $raw['at']);
        foreach (self::TOTALS as $key => $high) {
            $value = isset($raw[$key]) ? self::whole($raw[$key], 0, $high) : null;
            if ($value !== null) {
                $scan[$key] = $value;
            }
        }
        return $scan;
    }

    /**
     * The stored record, or an empty one when there is none or it cannot be
     * read: version, settings, scans (oldest first).
     */
    public static function readRecord($configDirectory, $siteUuid)
    {
        $file = self::recordPath($configDirectory, $siteUuid);
        $data = null;
        if ($file !== null && is_file($file)) {
            // an unreadable record is treated as none; the next write replaces it
            $data = json_decode((string) @file_get_contents($file), true);
        }
        $raw = is_array($data) ? $data : array();
        $scans = array();
        foreach (isset($raw['scans']) && is_array($raw['scans']) ? $raw['scans'] : array() as $entry) {
            $scan = self::cleanScan($entry);
            if ($scan !== null) {
                $scans[] = $scan;
            }
        }
        return array(
            'version' => 1,
            'settings' => self::cleanSettings(isset($raw['settings']) ? $raw['settings'] : null),
            'scans' => array_slice($scans, -self::MAX_SCANS),
        );
    }

    private static function writeRecord($configDirectory, $siteUuid, $record)
    {
        $file = self::recordPath($configDirectory, $siteUuid);
        if ($file === null) {
            throw new RuntimeException('site has no usable id for insights');
        }
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException('unable to create the insights folder');
        }
        $out = $record;
        $out['settings'] = (object) $record['settings'];
        JSONOutlineSchema::writeFileAtomic($file, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        return $record;
    }

    /**
     * Check a settings change: <setting> => whole number, or null for the
     * default. Answers array('error' => ...) or array('changes' => ...).
     */
    public static function validateSettings($body)
    {
        $changes = is_array($body) && isset($body['settings']) ? $body['settings'] : null;
        if (!is_array($changes) || count($changes) === 0) {
            return array('error' => 'settings is required');
        }
        $checked = array();
        foreach ($changes as $key => $value) {
            if (!is_string($key) || !isset(self::SETTINGS[$key])) {
                return array('error' => 'invalid settings value (unknown setting)');
            }
            list($low, $high) = self::SETTINGS[$key];
            $checked[$key] = $value === null ? null : self::whole($value, $low, $high);
            if ($value !== null && $checked[$key] === null) {
                return array('error' => "invalid $key value (a whole number from $low to $high, or null for the default)");
            }
        }
        return array('changes' => $checked);
    }

    /** Save checked setting changes. Answers the record, or array('error' => ...). */
    public static function saveSettings($configDirectory, $siteUuid, $changes)
    {
        $record = self::readRecord($configDirectory, $siteUuid);
        $next = $record['settings'];
        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($next[$key]);
            } else {
                $next[$key] = $value;
            }
        }
        if (isset($next['ageWarningYears'], $next['ageDangerYears']) && $next['ageDangerYears'] < $next['ageWarningYears']) {
            return array('error' => 'invalid ageDangerYears value (lower than ageWarningYears)');
        }
        $record['settings'] = self::cleanSettings($next);
        return self::writeRecord($configDirectory, $siteUuid, $record);
    }

    /** Check a scan's totals. Answers array('error' => ...) or array('totals' => ...). */
    public static function validateScan($body)
    {
        $raw = is_array($body) && isset($body['totals']) ? $body['totals'] : null;
        // a JSON object decodes to an associative array; a JSON list does not count
        if (!is_array($raw) || (count($raw) > 0 && array_is_list($raw))) {
            return array('error' => 'totals is required');
        }
        $totals = array();
        foreach ($raw as $key => $value) {
            if (!is_string($key) || !isset(self::TOTALS[$key])) {
                return array('error' => 'invalid totals value (unknown total)');
            }
            $high = self::TOTALS[$key];
            $totals[$key] = self::whole($value, 0, $high);
            if ($totals[$key] === null) {
                return array('error' => "invalid $key value (a whole number from 0 to $high)");
            }
        }
        if (!isset($totals['pages'])) {
            return array('error' => 'invalid totals value (pages is required)');
        }
        return array('totals' => $totals);
    }

    /** Keep a scan's checked totals; a later scan on the same UTC day replaces it. */
    public static function addScan($configDirectory, $siteUuid, $totals, $now = null)
    {
        $at = is_int($now) ? $now : time();
        $record = self::readRecord($configDirectory, $siteUuid);
        $day = intdiv($at, self::DAY);
        $scans = array_filter($record['scans'], function ($scan) use ($day) {
            return intdiv($scan['at'], self::DAY) !== $day;
        });
        $totals['at'] = $at;
        $scans[] = self::cleanScan($totals);
        usort($scans, function ($a, $b) {
            return $a['at'] <=> $b['at'];
        });
        $record['scans'] = array_slice($scans, -self::MAX_SCANS);
        return self::writeRecord($configDirectory, $siteUuid, $record);
    }

    /**
     * How many published pages were last saved more than $days ago. A page
     * with no usable date is not counted. $items are arrays or objects.
     */
    public static function stalePages($items, $days, $now)
    {
        $before = $now - $days * self::DAY;
        $count = 0;
        foreach (is_array($items) ? $items : array() as $item) {
            $item = (array) $item;
            $metadata = isset($item['metadata']) ? (array) $item['metadata'] : array();
            // older sites hold the date as a string of digits
            $raw = isset($metadata['updated']) && (is_int($metadata['updated']) || is_string($metadata['updated'])) ? (string) $metadata['updated'] : '';
            $updated = preg_match('/^\d{1,15}\z/', $raw) ? (int) $raw : 0;
            if (isset($metadata['published']) && $metadata['published'] === false) {
                continue;
            }
            if ($updated > 0 && $updated < $before) {
                $count++;
            }
        }
        return $count;
    }
}
