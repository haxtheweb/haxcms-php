<?php
/**
 * Page structure history (haxtheweb/issues#3191). Mirrors haxcms-nodejs
 * src/lib/structureHistory.js; keep the two in step.
 *
 * Outline saves (moves, renames, publish toggles) and page detail changes
 * (description, tags) only change site.json, so
 * `git log -- <page file>` never shows them in a page's revision history.
 * This reads site.json at each recent commit that touched it and reports the
 * commits where one item's outline entry changed, with before/after values.
 *
 * Read-only: nothing here writes to the site or changes how saves work.
 */
class StructureHistory
{
    const SITE_FILE = 'site.json';
    // how many of the most recent site.json commits are inspected per request
    const STRUCTURE_SCAN_LIMIT = 300;

    private static $topLevelFields = array('title', 'description', 'slug', 'parent', 'order');
    private static $metadataFields = array('published', 'hideInMenu', 'locked', 'tags');

    /**
     * Read many blobs with one `git cat-file --batch` process. Returns an
     * array aligned with $specs: the blob contents, or null when missing.
     *
     * The specs are "<hash>:site.json" lines (about 50 bytes each, at most
     * STRUCTURE_SCAN_LIMIT + 1 of them), so they fit in the pipe buffer and
     * writing them all before reading cannot deadlock.
     */
    public static function readBlobs($siteDirectory, $specs)
    {
        if (count($specs) === 0) {
            return array();
        }
        $empty = array_fill(0, count($specs), null);
        $gitBin = Git::get_bin();
        if (!is_string($gitBin) || $gitBin === '') {
            $gitBin = 'git';
        }
        // Security (SEC-EXEC): argv array, so no shell ever parses the arguments
        $command = array($gitBin, '--no-pager', 'cat-file', '--batch');
        $pipes = array();
        $process = @proc_open(
            $command,
            array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes,
            $siteDirectory
        );
        if (!is_resource($process)) {
            return $empty;
        }
        fwrite($pipes[0], implode("\n", $specs) . "\n");
        fclose($pipes[0]);
        $data = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        proc_close($process);
        if (!is_string($data)) {
            return $empty;
        }
        $results = array();
        $pos = 0;
        $length = strlen($data);
        foreach ($specs as $spec) {
            $newline = $pos < $length ? strpos($data, "\n", $pos) : false;
            if ($newline === false) {
                $results[] = null;
                continue;
            }
            $header = substr($data, $pos, $newline - $pos);
            $pos = $newline + 1;
            $parts = explode(' ', $header);
            if (count($parts) < 3 || $parts[1] !== 'blob') {
                // "<spec> missing" or a non-blob object
                $results[] = null;
                continue;
            }
            $size = intval($parts[2]);
            $results[] = substr($data, $pos, $size);
            // content is followed by a newline
            $pos = $pos + $size + 1;
        }
        return $results;
    }

    /**
     * Stream many blobs out of one `git cat-file --batch` process, calling
     * $onBlob($index, string|null) for each spec in order as soon as it has
     * been read, so only one blob is held at a time (readBlobs keeps the
     * whole output plus a copy of every blob: up to 301 site.json versions).
     * Missing objects and anything after a truncated stream read as null, as
     * with readBlobs; if git cannot be started every spec reads as null.
     * Mirrors forEachBlob in haxcms-nodejs lib/structureHistory.js.
     */
    public static function forEachBlob($siteDirectory, $specs, $onBlob)
    {
        $count = count($specs);
        $next = 0;
        if ($count === 0) {
            return;
        }
        $gitBin = Git::get_bin();
        if (!is_string($gitBin) || $gitBin === '') {
            $gitBin = 'git';
        }
        // Security (SEC-EXEC): argv array, so no shell ever parses the arguments
        $command = array($gitBin, '--no-pager', 'cat-file', '--batch');
        $pipes = array();
        // a site directory git cannot start in reads as all-null below
        $process = @proc_open(
            $command,
            array(0 => array('pipe', 'r'), 1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes,
            $siteDirectory
        );
        if (!is_resource($process)) {
            for (; $next < $count; $next++) {
                $onBlob($next, null);
            }
            return;
        }
        fwrite($pipes[0], implode("\n", $specs) . "\n");
        fclose($pipes[0]);
        while ($next < $count) {
            $header = fgets($pipes[1]);
            if ($header === false) {
                break;
            }
            $parts = explode(' ', rtrim($header, "\n"));
            if (count($parts) < 3 || $parts[1] !== 'blob') {
                // "<spec> missing" or a non-blob object
                $onBlob($next++, null);
                continue;
            }
            $size = intval($parts[2]);
            $body = '';
            while (strlen($body) < $size) {
                $chunk = fread($pipes[1], min(1048576, $size - strlen($body)));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $body .= $chunk;
            }
            if (strlen($body) < $size) {
                // truncated output: this and every later spec read as null
                break;
            }
            // content is followed by a newline
            fread($pipes[1], 1);
            $onBlob($next++, $body);
            $body = null;
        }
        for (; $next < $count; $next++) {
            $onBlob($next, null);
        }
        fclose($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[2]);
        proc_close($process);
    }

    public static function parseManifest($blob)
    {
        if (!is_string($blob) || $blob === '') {
            return null;
        }
        $manifest = json_decode($blob, true);
        if (is_array($manifest) && isset($manifest['items']) && is_array($manifest['items'])) {
            return $manifest;
        }
        return null;
    }

    private static function displayValue($value)
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value) && array_values($value) === $value) {
            // a list (page tags) reads as its text entries, comma separated
            $entries = array();
            foreach ($value as $entry) {
                if (is_string($entry) || is_int($entry) || is_float($entry)) {
                    $entries[] = (string) $entry;
                }
            }
            return implode(', ', $entries);
        }
        if (is_array($value) || is_object($value)) {
            return '';
        }
        return (string) $value;
    }

    /**
     * The outline snapshot of one item within a manifest, or null when the
     * item is not in it. Parent is resolved to its title in the same manifest.
     */
    public static function itemSnapshot($manifest, $itemId)
    {
        if (!is_array($manifest)) {
            return null;
        }
        $item = null;
        $titles = array();
        foreach ($manifest['items'] as $entry) {
            if (!is_array($entry) || !isset($entry['id'])) {
                continue;
            }
            $titles[(string) $entry['id']] = isset($entry['title']) ? $entry['title'] : '';
            if ((string) $entry['id'] === (string) $itemId) {
                $item = $entry;
            }
        }
        if ($item === null) {
            return null;
        }
        $metadata = isset($item['metadata']) && is_array($item['metadata']) ? $item['metadata'] : array();
        $parentId = isset($item['parent']) && $item['parent'] ? (string) $item['parent'] : '';
        $snapshot = array(
            'title' => self::displayValue(isset($item['title']) ? $item['title'] : null),
            'description' => self::displayValue(isset($item['description']) ? $item['description'] : null),
            'slug' => self::displayValue(isset($item['slug']) ? $item['slug'] : null),
            'parent' => $parentId === ''
                ? ''
                : self::displayValue(isset($titles[$parentId]) && $titles[$parentId] !== '' ? $titles[$parentId] : $parentId),
            'parentId' => $parentId,
            'order' => self::displayValue(isset($item['order']) ? $item['order'] : null),
            // for telling a real move from an order number shifted by a page
            // added or removed beside it; not reported themselves
            'id' => (string) $item['id'],
            'siblings' => self::siblingOrder($manifest, $parentId),
        );
        foreach (self::$metadataFields as $field) {
            if ($field === 'published') {
                // a page with no published flag is published (the site API,
                // search, RSS and the editor all read it that way), so unset
                // reads as 'true' and only an explicit false is unpublished
                $value = array_key_exists($field, $metadata) ? $metadata[$field] : null;
                $snapshot[$field] = ($value === false || $value === 'false') ? 'false' : 'true';
            } elseif ($field === 'tags') {
                $snapshot[$field] = self::displayValue(isset($metadata[$field]) ? $metadata[$field] : null);
            } else {
                // hideInMenu and locked: unset and false read the same
                $snapshot[$field] = (isset($metadata[$field]) && $metadata[$field] === true) ? 'true' : 'false';
            }
        }
        return $snapshot;
    }

    /**
     * The ids under one parent ('' for the top level), in outline order.
     */
    private static function siblingOrder($manifest, $parentId)
    {
        $rows = array();
        foreach ($manifest['items'] as $index => $entry) {
            if (!is_array($entry) || !isset($entry['id'])) {
                continue;
            }
            $entryParent = isset($entry['parent']) && $entry['parent'] ? (string) $entry['parent'] : '';
            if ($entryParent === $parentId) {
                $rows[] = array(
                    'id' => (string) $entry['id'],
                    'order' => isset($entry['order']) ? (int) $entry['order'] : 0,
                    'index' => $index,
                );
            }
        }
        usort($rows, function ($a, $b) {
            if ($a['order'] !== $b['order']) {
                return $a['order'] - $b['order'];
            }
            return $a['index'] - $b['index'];
        });
        return array_map(function ($row) {
            return $row['id'];
        }, $rows);
    }

    /**
     * Whether a page kept its place among the siblings it had before and
     * after (an order number that only shifted because a page was added or
     * removed around it is not a move).
     */
    private static function keptPlace($before, $after, $itemId)
    {
        if (!is_array($before) || !is_array($after)) {
            return false;
        }
        $shared = array_values(array_intersect($before, $after));
        $rank = function ($list) use ($shared, $itemId) {
            $filtered = array_values(array_filter($list, function ($id) use ($shared) {
                return in_array($id, $shared, true);
            }));
            $at = array_search($itemId, $filtered, true);
            return $at === false ? -1 : $at;
        };
        $was = $rank($before);
        return $was !== -1 && $was === $rank($after);
    }

    /**
     * The field changes between two snapshots, [] when nothing changed. A
     * parent that is renamed but not changed is not reported as a move.
     */
    public static function diffSnapshots($before, $after)
    {
        $changes = array();
        if (!is_array($before) || !is_array($after)) {
            return $changes;
        }
        foreach (array_merge(self::$topLevelFields, self::$metadataFields) as $field) {
            if ($field === 'parent') {
                if ($before['parentId'] !== $after['parentId']) {
                    $changes[] = array(
                        'field' => 'parent',
                        'from' => $before['parent'],
                        'to' => $after['parent'],
                        'fromId' => $before['parentId'],
                        'toId' => $after['parentId'],
                    );
                }
                continue;
            }
            if (
                $field === 'order' &&
                $before['parentId'] === $after['parentId'] &&
                isset($before['id'], $before['siblings'], $after['siblings']) &&
                self::keptPlace($before['siblings'], $after['siblings'], $before['id'])
            ) {
                continue;
            }
            if ($before[$field] !== $after[$field]) {
                $changes[] = array('field' => $field, 'from' => $before[$field], 'to' => $after[$field]);
            }
        }
        return $changes;
    }

    /**
     * Map of commit hash => changes for the site.json commits where $itemId's
     * outline entry changed. $hashes must be newest first; each commit is
     * compared with the next older site.json version in the list (the oldest
     * one is only used as a baseline).
     */
    public static function findStructureChanges($siteDirectory, $itemId, $hashes)
    {
        $result = array();
        if (!is_array($hashes) || count($hashes) < 2) {
            return $result;
        }
        $specs = array();
        foreach ($hashes as $hash) {
            $specs[] = $hash . ':' . self::SITE_FILE;
        }
        // one site.json version in memory at a time, compared as it streams in
        $newer = null;
        self::forEachBlob($siteDirectory, $specs, function ($index, $blob) use (&$newer, &$result, $hashes, $itemId) {
            $snapshot = self::itemSnapshot(self::parseManifest($blob), $itemId);
            if ($index > 0) {
                $changes = self::diffSnapshots($snapshot, $newer);
                if (count($changes) > 0) {
                    $result[$hashes[$index - 1]] = $changes;
                }
            }
            $newer = $snapshot;
        });
        return $result;
    }
}
