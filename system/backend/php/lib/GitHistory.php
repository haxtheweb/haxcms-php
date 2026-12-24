<?php
include_once __DIR__ . '/ConfigStorage.php';
include_once __DIR__ . '/HAXCMSCoreLog.php';

/**
 * Whether a site's git history is being recorded.
 *
 * Invariants (haxcms-nodejs src/lib/gitHistory.js keeps the same ones):
 * - a save never fails because its history could not be recorded, but the
 *   failure is never silent: it is logged and the Status page names the site
 *   until a later commit works;
 * - "nothing changed, so nothing to commit" is not a failure. That is read
 *   from the work tree, never from git's messages, which are translated;
 * - git makes index.lock for the length of one command. One older than
 *   STALE_LOCK_SECONDS was left behind by a git process that died, and is
 *   removed so the site's history starts recording again;
 * - a record is one small file per site in <config>/tmp/git-history, so two
 *   sites never write the same file. It holds the site's name, when recording
 *   stopped and git's reason without any absolute HAXcms path.
 */
class GitHistory
{
    const STALE_LOCK_SECONDS = 600;

    private static function recordsDirectory($configDirectory = null)
    {
        if ($configDirectory === null) {
            $haxcms = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
            $configDirectory = is_object($haxcms) && isset($haxcms->configDirectory) ? $haxcms->configDirectory : '';
        }
        return is_string($configDirectory) && $configDirectory !== ''
            ? rtrim($configDirectory, '/') . '/tmp/git-history'
            : '';
    }

    private static function siteName($site)
    {
        return isset($site->manifest->metadata->site->name) ? (string) $site->manifest->metadata->site->name : '';
    }

    /** The record file of a site, or '' when the site has no usable id. */
    private static function recordFile($site)
    {
        $directory = self::recordsDirectory();
        $id = isset($site->manifest->id) ? (string) $site->manifest->id : '';
        return $directory !== '' && preg_match('/^[A-Za-z0-9_-]{1,128}$/D', $id) === 1
            ? $directory . '/' . $id . '.json'
            : '';
    }

    /** Remove an index.lock a dead git process left behind; true when one was. */
    public static function clearStaleIndexLock($siteDirectory)
    {
        $lock = $siteDirectory . '/.git/index.lock';
        clearstatcache(true, $lock);
        if (is_link($lock) || !is_file($lock)) {
            return false;
        }
        $modified = @filemtime($lock);
        if ($modified === false || time() - $modified < self::STALE_LOCK_SECONDS || !@unlink($lock)) {
            return false;
        }
        HAXCMSCoreLog::write(
            null,
            'warning',
            'removed a stale git lock (' . HAXCMSCoreLog::relativePath($lock) . '); history was not being recorded'
        );
        return true;
    }

    /** A commit failed: log it and record it for the Status page. Never throws. */
    public static function recordFailure($site, $reason)
    {
        $message = HAXCMSCoreLog::cleanMessage($reason !== '' ? $reason : 'git commit failed');
        $name = self::siteName($site);
        error_log('HAXcms: history of site ' . $name . ' not recorded: ' . $message);
        HAXCMSCoreLog::write(null, 'error', 'history of site ' . $name . ' was not recorded: ' . $message);
        $file = self::recordFile($site);
        if ($file === '') {
            return;
        }
        $previous = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        $since = is_array($previous) && isset($previous['since']) && is_string($previous['since'])
            ? $previous['since']
            : gmdate('Y-m-d\TH:i:s\Z');
        try {
            ConfigStorage::writeFileAtomic($file, (string) json_encode(
                array('site' => $name, 'since' => $since, 'message' => $message),
                JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            ));
        } catch (Throwable $e) {
            // the log has it
        }
    }

    /** A commit worked: the site is no longer named on the Status page. */
    public static function clearFailure($site)
    {
        $file = self::recordFile($site);
        if ($file !== '' && is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * Sites whose last commit failed, by name. A site that is no longer in
     * $sitesDirectory (deleted, archived, renamed) is left out.
     *
     * @return array<int, array{site: string, since: string}>
     */
    public static function listFailures($configDirectory, $sitesDirectory)
    {
        $directory = self::recordsDirectory($configDirectory);
        $files = $directory !== '' && is_dir($directory) ? @scandir($directory) : false;
        $failures = array();
        foreach (is_array($files) ? $files : array() as $file) {
            if ($file[0] === '.' || substr($file, -5) !== '.json') {
                continue;
            }
            $record = json_decode((string) @file_get_contents($directory . '/' . $file), true);
            $name = is_array($record) && isset($record['site']) && is_string($record['site']) ? $record['site'] : '';
            if ($name === '' || basename($name) !== $name || !is_file($sitesDirectory . '/' . $name . '/site.json')) {
                continue;
            }
            $failures[] = array(
                'site' => $name,
                'since' => isset($record['since']) && is_string($record['since']) ? $record['since'] : '',
            );
        }
        usort($failures, function ($a, $b) {
            return strcmp($a['site'], $b['site']);
        });
        return $failures;
    }
}
