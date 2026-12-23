<?php
/**
 * A site's publishing settings: its Waypoint wiring (haxtheweb/issues#3483,
 * #3422). Which Waypoints the site is set up with, whether each is locked by
 * the install or optional, whether an optional one is on, and what each last
 * reported (status, address, job). Spec and conformance cases
 * (publishing.json):
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#publishing-the-publishing-entity
 * Waypoint names follow waypoint-schema (<supplier machineName>#<id>).
 * Mirrors haxcms-nodejs src/lib/publishing.js.
 *
 * Invariants:
 * - the record is stored only through ConfigStorage at siteData scope
 *   (<system _config>/siteData/<site uuid>/publishing.json): private, never
 *   in the site folder, cloned, published or served as a file, written
 *   atomically inside the site write lock;
 * - it never holds a credential: sign-ins stay with each Waypoint supplier,
 *   and an address that carries a user name or password is refused;
 * - labels (name, icon, destination, access) are not stored; they come from
 *   the supplier when shown;
 * - the site API (save) can turn optional Waypoints on and off, add or
 *   remove optional ones and record results, but can't add, change or
 *   remove a locked one (waypoint-locked); only the install side
 *   (setLocked) writes locked Waypoints;
 * - nothing is written unless every rule holds: unique well-formed names,
 *   locked ones on and set by the install or a Kit, http(s) addresses, and
 *   a canonical Waypoint that is listed and on.
 */
include_once dirname(__FILE__) . '/EntityRegistry.php';
include_once dirname(__FILE__) . '/ConfigStorage.php';
include_once dirname(__FILE__) . '/ConfigDocument.php';
include_once dirname(__FILE__) . '/StorageResolver.php';
include_once dirname(__FILE__) . '/SystemConfigStore.php';

class HAXCMSPublishingException extends RuntimeException
{
    public $errorCode;
    public $status;

    public function __construct($errorCode, $message = '')
    {
        parent::__construct($message !== '' ? $message : $errorCode);
        $this->errorCode = $errorCode;
        $this->status = $errorCode === 'waypoint-locked' ? 409 : 400;
    }
}

class HAXCMSPublishing
{
    const KEY = 'publishing';
    // waypoint-schema's own rules: a supplier machineName
    // (waypoint-supplier.schema.json), # and a Waypoint id
    const WAYPOINT = '/^[a-z0-9]([a-z0-9.-]{0,251}[a-z0-9])?#[a-z0-9][a-z0-9-]{0,62}$/D';
    // waypoint-schema's job id (job.schema.json)
    const JOB_ID = '/^[A-Za-z0-9_-]{1,128}$/D';
    const DATE_TIME = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,9})?(?:Z|[+-](\d{2}):(\d{2}))$/D';

    private static function isObject($value)
    {
        return is_array($value) && ($value === array() || array_keys($value) !== range(0, count($value) - 1));
    }

    private static function isList($value)
    {
        return is_array($value) && ($value === array() || array_keys($value) === range(0, count($value) - 1));
    }

    // Security (SEC-SANITIZE): an address is shown as a link, so it is an
    // http(s) address or nothing; one that carries a user name or password is
    // refused, so a credential can never be stored here.
    public static function isSafeAddress($value)
    {
        if (!is_string($value) || $value === '') {
            return false;
        }
        $parts = parse_url($value);
        if (!is_array($parts) || !isset($parts['scheme']) || !isset($parts['host']) || $parts['host'] === '') {
            return false;
        }
        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }
        return !isset($parts['user']) && !isset($parts['pass']);
    }

    /** An RFC 3339 date-time that names a real day and time. */
    private static function isDateTime($value)
    {
        if (!is_string($value) || preg_match(self::DATE_TIME, $value, $m) !== 1) {
            return false;
        }
        $year = (int) $m[1];
        $month = (int) $m[2];
        $day = (int) $m[3];
        $leap = ($year % 4 === 0 && $year % 100 !== 0) || $year % 400 === 0;
        $days = array(31, $leap ? 29 : 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31);
        return $month >= 1 && $month <= 12
            && $day >= 1 && $day <= $days[$month - 1]
            && (int) $m[4] <= 23 && (int) $m[5] <= 59 && (int) $m[6] <= 59
            && (!isset($m[7]) || (int) $m[7] <= 23)
            && (!isset($m[8]) || (int) $m[8] <= 59);
    }

    /** The rule a document breaks, or null. */
    public static function publishingProblem($doc)
    {
        $seen = array();
        foreach ($doc['waypoints'] as $i => $row) {
            $where = 'waypoint ' . ($i + 1);
            if (!is_string($row['waypoint']) || preg_match(self::WAYPOINT, $row['waypoint']) !== 1) {
                return $where . ' is not named <supplier>#<id>';
            }
            if (isset($seen[$row['waypoint']])) {
                return $where . ' (' . $row['waypoint'] . ') is listed twice';
            }
            $seen[$row['waypoint']] = true;
            if ($row['mode'] === 'locked' && $row['on'] !== true) {
                return $where . ' is locked, so it is on';
            }
            if ($row['mode'] === 'locked' && $row['setBy'] === 'site') {
                return $where . ' is locked, so it is set by the install or a Kit';
            }
            if ($row['address'] !== null && !self::isSafeAddress($row['address'])) {
                return $where . ' has an address that is not a plain http or https address';
            }
            if ($row['job'] !== null && (!is_string($row['job']) || preg_match(self::JOB_ID, $row['job']) !== 1)) {
                return $where . ' has a job id that is not a waypoint-schema job id';
            }
            if ($row['updated'] !== null && !self::isDateTime($row['updated'])) {
                return $where . ' has an updated that is not a date-time';
            }
        }
        if ($doc['canonical'] !== null) {
            $found = null;
            foreach ($doc['waypoints'] as $row) {
                if ($row['waypoint'] === $doc['canonical']) {
                    $found = $row;
                }
            }
            if ($found === null) {
                return 'the canonical Waypoint is not listed';
            }
            if ($found['on'] !== true) {
                return 'the canonical Waypoint is not on';
            }
        }
        return null;
    }

    private static function checkDocument($doc)
    {
        $problem = self::publishingProblem($doc);
        if ($problem !== null) {
            throw new HAXCMSPublishingException('invalid-publishing', $problem);
        }
    }

    private static function definition($site)
    {
        $registry = new EntityRegistry($site);
        return $registry->getDefinition('publishing');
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

    // the value schema (invalid-document)
    private static function checkSchema($site, $doc)
    {
        $storageBlock = self::definition($site)->getStorageBlock();
        $problem = ConfigDocument::shapeProblem($doc);
        if ($problem === null && isset($storageBlock['valueSchema'])) {
            $problem = ConfigDocument::schemaProblem($storageBlock['valueSchema'], $doc, 'document', array());
        }
        if ($problem !== null) {
            throw new ConfigStorageException('invalid-document', $problem);
        }
    }

    // a document with every optional field present, so both backends store
    // the same bytes whatever a caller left out
    public static function normalize($doc)
    {
        $rows = self::isObject($doc) && isset($doc['waypoints']) && self::isList($doc['waypoints']) ? $doc['waypoints'] : array();
        $waypoints = array();
        foreach ($rows as $row) {
            if (!self::isObject($row)) {
                continue;
            }
            $waypoints[] = array(
                'waypoint' => isset($row['waypoint']) ? $row['waypoint'] : null,
                'mode' => isset($row['mode']) ? $row['mode'] : null,
                'setBy' => isset($row['setBy']) ? $row['setBy'] : null,
                'on' => array_key_exists('on', $row) ? $row['on'] : null,
                'status' => array_key_exists('status', $row) ? $row['status'] : null,
                'address' => array_key_exists('address', $row) ? $row['address'] : null,
                'job' => array_key_exists('job', $row) ? $row['job'] : null,
                'updated' => array_key_exists('updated', $row) ? $row['updated'] : null,
            );
        }
        return array(
            'waypoints' => $waypoints,
            'canonical' => self::isObject($doc) && array_key_exists('canonical', $doc) ? $doc['canonical'] : null,
        );
    }

    private static function settingsOf($row)
    {
        return array($row['waypoint'], $row['mode'], $row['setBy'], $row['on']);
    }

    private static function find($rows, $name)
    {
        foreach ($rows as $row) {
            if ($row['waypoint'] === $name) {
                return $row;
            }
        }
        return null;
    }

    /**
     * Save a site's publishing settings from the site API (the Workbench,
     * Site settings). Locked Waypoints keep their settings and stay listed
     * (waypoint-locked otherwise); their reported fields may be updated.
     */
    public static function save($site, $doc)
    {
        // the value schema first (invalid-document), then the publishing rules
        self::checkSchema($site, $doc);
        $next = self::normalize($doc);
        self::checkDocument($next);
        return self::storageFor($site)->update(self::KEY, function ($current) use ($next) {
            $before = $current !== null ? HAXCMSPublishing::normalize($current) : array('waypoints' => array(), 'canonical' => null);
            foreach ($before['waypoints'] as $row) {
                if ($row['mode'] !== 'locked') {
                    continue;
                }
                $after = HAXCMSPublishing::findRow($next['waypoints'], $row['waypoint']);
                if ($after === null || HAXCMSPublishing::settingsKey($after) !== HAXCMSPublishing::settingsKey($row)) {
                    throw new HAXCMSPublishingException('waypoint-locked', $row['waypoint'] . " is set up by the install and can't be changed or removed here");
                }
            }
            foreach ($next['waypoints'] as $row) {
                $was = HAXCMSPublishing::findRow($before['waypoints'], $row['waypoint']);
                if ($row['mode'] === 'locked' && ($was === null || $was['mode'] !== 'locked')) {
                    throw new HAXCMSPublishingException('waypoint-locked', $row['waypoint'] . ' can only be locked by the install');
                }
            }
            return $next;
        });
    }

    /** @internal used inside the update closure */
    public static function findRow($rows, $name)
    {
        return self::find($rows, $name);
    }

    /** @internal used inside the update closure */
    public static function settingsKey($row)
    {
        return json_encode(self::settingsOf($row));
    }

    /**
     * Set the Waypoints the install locks for this site (HAXiam, a supplier):
     * the install side, never the site API. Every locked Waypoint is replaced
     * by the given list; optional ones and every reported field are kept.
     */
    public static function setLocked($site, $locked)
    {
        $list = is_array($locked) ? array_values($locked) : array();
        $definitionSite = $site;
        return self::storageFor($site)->update(self::KEY, function ($current) use ($list, $definitionSite) {
            $before = $current !== null ? HAXCMSPublishing::normalize($current) : array('waypoints' => array(), 'canonical' => null);
            $waypoints = array();
            foreach ($list as $item) {
                $name = is_array($item) ? (isset($item['waypoint']) ? $item['waypoint'] : null) : $item;
                $was = HAXCMSPublishing::findRow($before['waypoints'], $name);
                $waypoints[] = array(
                    'waypoint' => $name,
                    'mode' => 'locked',
                    'setBy' => is_array($item) && isset($item['setBy']) && $item['setBy'] === 'kit' ? 'kit' : 'install',
                    'on' => true,
                    'status' => $was !== null ? $was['status'] : null,
                    'address' => $was !== null ? $was['address'] : null,
                    'job' => $was !== null ? $was['job'] : null,
                    'updated' => $was !== null ? $was['updated'] : null,
                );
            }
            foreach ($before['waypoints'] as $row) {
                if ($row['mode'] === 'optional' && HAXCMSPublishing::findRow($waypoints, $row['waypoint']) === null) {
                    $waypoints[] = $row;
                }
            }
            $next = array('waypoints' => $waypoints, 'canonical' => $before['canonical']);
            if ($next['canonical'] !== null) {
                $keep = HAXCMSPublishing::findRow($waypoints, $next['canonical']);
                if ($keep === null || $keep['on'] !== true) {
                    $next['canonical'] = null;
                }
            }
            HAXCMSPublishing::checkAll($definitionSite, $next);
            return $next;
        });
    }

    /**
     * Lock the Waypoints this install sets up for every new site: the
     * lockedWaypoints system setting
     * (<systemConfig>/settings/lockedWaypoints.json,
     * { "lockedWaypoints": ["<supplier>#<id>", ...] }). createSite calls it;
     * no setting means nothing is locked and nothing is written. A name that
     * breaks the rules is left out and reported, so one typo never drops the
     * others.
     *
     * @param object|array $site a HAXCMSSite
     * @param object $haxcms the HAXCMS instance (its configDirectory)
     * @return array what was left out, each array(type, id, reason)
     */
    public static function applyInstallLocks($site, $haxcms)
    {
        $warnings = array();
        $doc = SystemConfigStore::storage($haxcms)->read('lockedWaypoints');
        $list = self::isObject($doc) && isset($doc['lockedWaypoints']) && self::isList($doc['lockedWaypoints'])
            ? $doc['lockedWaypoints'] : array();
        $names = array();
        foreach ($list as $name) {
            if (!is_string($name) || preg_match(self::WAYPOINT, $name) !== 1) {
                $warnings[] = array(
                    'type' => 'waypoint',
                    'id' => is_string($name) ? mb_substr($name, 0, 317, 'UTF-8') : '',
                    'reason' => 'invalid-name',
                );
            } elseif (!in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        if (count($names) > 0) {
            $locked = array();
            foreach ($names as $name) {
                $locked[] = array('waypoint' => $name, 'setBy' => 'install');
            }
            try {
                self::setLocked($site, $locked);
            } catch (HAXCMSPublishingException $e) {
                $warnings[] = array('type' => 'waypoint', 'id' => 'lockedWaypoints', 'reason' => $e->errorCode);
            } catch (ConfigStorageException $e) {
                $warnings[] = array('type' => 'waypoint', 'id' => 'lockedWaypoints', 'reason' => $e->errorCode);
            }
        }
        return $warnings;
    }

    /** @internal the value schema and the publishing rules */
    public static function checkAll($site, $doc)
    {
        self::checkSchema($site, $doc);
        self::checkDocument($doc);
    }

    /** The stored document, or null. */
    public static function load($site)
    {
        $doc = self::storageFor($site)->read(self::KEY);
        return $doc === null ? null : self::normalize($doc);
    }

    /** The site's settings, empty when it has none. */
    public static function settingsFor($site)
    {
        $doc = self::load($site);
        return $doc === null ? array('waypoints' => array(), 'canonical' => null) : $doc;
    }
}
