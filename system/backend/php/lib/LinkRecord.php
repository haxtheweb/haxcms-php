<?php
include_once dirname(__FILE__) . '/JSONOutlineSchema.php';
include_once dirname(__FILE__) . '/PageCheckStatus.php';
include_once dirname(__FILE__) . '/LinkChecker.php';
include_once dirname(__FILE__) . '/SiteWriteLock.php';
include_once dirname(__FILE__) . '/siteRoutes/SiteRouteUtils.php';
/**
 * The last answer for each outside link of a site (haxtheweb/issues#3574), so
 * Reports can say which ones stopped working, and since when.
 *
 * LinkChecker makes the checks and forgets them after half an hour; this
 * class keeps what they found.
 *
 * Invariants:
 * - The record lives in the private config cascade, outside the site folder:
 *   <config>/siteData/<siteUuid>/links.json. A clone, commit or static build
 *   of the site never carries it, and saveOutline never touches it.
 * - The site UUID is the only part of the path that comes from data, and it
 *   must match PageCheckStatus::SITE_UUID_PATTERN.
 * - Only links that are in the site's pages are kept: every write drops the
 *   others. A link that was not reached (deferred) keeps its last answer.
 * - brokeAt is set only on a link that answered before and now does not. A
 *   link that never worked is broken, but it did not stop working.
 * - When nothing in a check answered, over more than one host, this server is
 *   more likely offline than every site gone: the links are broken for now,
 *   but none of them is said to have stopped working.
 * - A write is atomic (JSONOutlineSchema::writeFileAtomic): a failed write
 *   leaves the previous record as it was.
 * Mirrors haxcms-nodejs src/lib/linkRecord.js.
 */
class LinkRecord
{
    const FILE_NAME = 'links.json';
    const MAX_LINKS = 5000;
    const STATES = array('ok', 'redirected', 'check', 'broken', 'skipped');
    const NOT_ANSWERS = array('deferred', 'not-in-site');

    public static function recordPath($configDirectory, $siteUuid)
    {
        $uuid = is_scalar($siteUuid) ? (string) $siteUuid : '';
        if (!is_string($configDirectory) || $configDirectory === '' || !preg_match(PageCheckStatus::SITE_UUID_PATTERN, $uuid)) {
            return null;
        }
        return rtrim($configDirectory, '/') . '/siteData/' . $uuid . '/' . self::FILE_NAME;
    }

    private static function cleanEntry($raw)
    {
        if (!is_array($raw)
            || !isset($raw['href']) || !is_string($raw['href']) || $raw['href'] === ''
            || !isset($raw['state']) || !in_array($raw['state'], self::STATES, true)
            || !isset($raw['checked']) || !is_int($raw['checked'])) {
            return null;
        }
        $entry = array(
            'href' => $raw['href'],
            'state' => $raw['state'],
            'reason' => isset($raw['reason']) && is_string($raw['reason']) ? $raw['reason'] : '',
            'status' => isset($raw['status']) && is_int($raw['status']) ? $raw['status'] : null,
            'finalUrl' => isset($raw['finalUrl']) && is_string($raw['finalUrl']) ? $raw['finalUrl'] : '',
            'checked' => $raw['checked'],
        );
        if ($entry['state'] === 'broken' && isset($raw['brokeAt']) && is_int($raw['brokeAt'])) {
            $entry['brokeAt'] = $raw['brokeAt'];
        }
        return $entry;
    }

    /** The stored answers, oldest check first. */
    public static function readLinks($configDirectory, $siteUuid)
    {
        $file = self::recordPath($configDirectory, $siteUuid);
        if ($file === null || !is_file($file)) {
            return array();
        }
        // an unreadable record is treated as none; the next check replaces it
        $data = json_decode((string) @file_get_contents($file), true);
        $links = array();
        foreach (is_array($data) && isset($data['links']) && is_array($data['links']) ? $data['links'] : array() as $raw) {
            $entry = self::cleanEntry($raw);
            if ($entry !== null) {
                $links[] = $entry;
            }
        }
        return $links;
    }

    public static function writeLinks($configDirectory, $siteUuid, $links)
    {
        $file = self::recordPath($configDirectory, $siteUuid);
        if ($file === null) {
            throw new RuntimeException('site has no usable id for link checks');
        }
        usort($links, function ($a, $b) {
            return ($a['checked'] <=> $b['checked']) ?: strcmp($a['href'], $b['href']);
        });
        $kept = array_slice($links, -self::MAX_LINKS);
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new RuntimeException('unable to create the link checks folder');
        }
        $json = json_encode(array('version' => 1, 'links' => $kept), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        JSONOutlineSchema::writeFileAtomic($file, $json);
        return $kept;
    }

    /** Whether a check looks like this server had no connection. */
    private static function looksOffline($rows)
    {
        $hosts = array();
        foreach ($rows as $row) {
            if (empty($row['checkedAt'])) {
                continue;
            }
            if ($row['status'] !== null) {
                return false;
            }
            $hosts[(string) parse_url($row['href'], PHP_URL_HOST)] = true;
        }
        return count($hosts) > 1;
    }

    /**
     * Put a check's rows over the stored answers.
     * @param array $links stored answers
     * @param array $rows LinkChecker results
     * @param array $siteLinks the site's outside links, keyed by href
     */
    public static function mergeRows($links, $rows, $siteLinks)
    {
        $byHref = array();
        foreach ($links as $entry) {
            if (isset($siteLinks[$entry['href']])) {
                $byHref[$entry['href']] = $entry;
            }
        }
        $offline = self::looksOffline($rows);
        foreach ($rows as $row) {
            $at = !empty($row['checkedAt']) ? (int) strtotime($row['checkedAt']) : 0;
            $href = $row['href'];
            if ($at <= 0 || in_array($row['reason'], self::NOT_ANSWERS, true) || !isset($siteLinks[$href])) {
                continue;
            }
            $before = isset($byHref[$href]) ? $byHref[$href] : null;
            if ($before !== null && $before['checked'] > $at) {
                continue;
            }
            $entry = self::cleanEntry(array(
                'href' => $href,
                'state' => $row['state'],
                'reason' => $row['reason'],
                'status' => $row['status'],
                'finalUrl' => $row['finalUrl'],
                'checked' => $at,
            ));
            if ($entry === null) {
                continue;
            }
            if ($entry['state'] === 'broken' && $before !== null) {
                if ($before['state'] === 'broken') {
                    if (isset($before['brokeAt'])) {
                        $entry['brokeAt'] = $before['brokeAt'];
                    }
                } elseif ($before['state'] !== 'skipped' && !$offline) {
                    $entry['brokeAt'] = $at;
                }
            }
            $byHref[$href] = $entry;
        }
        return array_values($byHref);
    }

    /** Merge a check's rows into the stored answers and save. Answers them all. */
    public static function updateLinks($configDirectory, $siteUuid, $rows, $siteLinks)
    {
        return self::writeLinks(
            $configDirectory,
            $siteUuid,
            self::mergeRows(self::readLinks($configDirectory, $siteUuid), $rows, $siteLinks)
        );
    }

    /** Links that worked and stopped: count, newest (unix time of the newest). */
    public static function stoppedWorking($links)
    {
        $count = 0;
        $newest = 0;
        foreach ($links as $entry) {
            if (!empty($entry['brokeAt'])) {
                $count++;
                $newest = max($newest, $entry['brokeAt']);
            }
        }
        return array('count' => $count, 'newest' => $newest);
    }

    /** the HTML of every page, published or not: authors fix links in drafts too */
    public static function siteHtml($site)
    {
        $html = '';
        if (!method_exists($site, 'loadNode') || !method_exists($site, 'getPageContent')) {
            return $html;
        }
        foreach (SiteRouteUtils::getOrderedItems($site) as $item) {
            $page = isset($item->id) ? $site->loadNode($item->id) : null;
            $content = $page ? $site->getPageContent($page) : '';
            if (is_string($content) && $content !== '') {
                $html .= '<div>' . $content . '</div>';
            }
        }
        return $html;
    }

    /**
     * Keep a check's answers. Best effort: the check has its answers whether
     * or not they can be stored. Answers the stored ones.
     */
    public static function keep($site, $configDirectory, $rows, $siteLinks)
    {
        $siteUuid = isset($site->manifest->id) ? $site->manifest->id : '';
        if (self::recordPath($configDirectory, $siteUuid) === null) {
            return array();
        }
        try {
            // a check holds no write lock (SiteWriteLock::LOCK_FREE_ROUTES)
            return SiteWriteLock::transaction($site, function () use ($configDirectory, $siteUuid, $rows, $siteLinks) {
                return LinkRecord::updateLinks($configDirectory, $siteUuid, $rows, $siteLinks);
            });
        } catch (Throwable $e) {
            error_log('HAXcms: link check answers not stored: ' . $e->getMessage());
            return array();
        }
    }

    /**
     * Drop the answers for links that are no longer in the pages, so a link
     * somebody removed stops being reported. Reads the pages only when there
     * is something to report.
     */
    public static function forgetRemoved($site, $configDirectory)
    {
        $links = self::readLinks($configDirectory, isset($site->manifest->id) ? $site->manifest->id : '');
        if (self::stoppedWorking($links)['count'] > 0) {
            self::keep($site, $configDirectory, array(), LinkChecker::extractOutsideLinks(self::siteHtml($site)));
        }
    }

    /** An answer as the API gives it, in the shape of a check's rows. */
    public static function toRow($entry)
    {
        return array(
            'href' => $entry['href'],
            'state' => $entry['state'],
            'reason' => $entry['reason'],
            'status' => $entry['status'],
            'finalUrl' => $entry['finalUrl'],
            'checkedAt' => gmdate('Y-m-d\TH:i:s.000\Z', $entry['checked']),
            'brokeAt' => !empty($entry['brokeAt']) ? gmdate('Y-m-d\TH:i:s.000\Z', $entry['brokeAt']) : null,
        );
    }
}
