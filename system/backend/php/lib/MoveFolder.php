<?php
include_once __DIR__ . '/HAXCMSCoreLog.php';
/**
 * Move a folder, also when the two ends are on different filesystems. A
 * container keeps _sites and _archived on volumes of their own (the Dockerfile
 * declares them), and rename() refuses to take a folder from one to the other,
 * so archiving and restoring a site has to be able to copy instead. Same rules
 * as haxcms-nodejs src/lib/moveFolder.js.
 *
 * Invariants:
 * - the folder is never half there: it is copied under a hidden name next to
 *   where it goes and takes its own name once the copy is complete;
 * - a move that fails leaves the original as it was and nothing at the new
 *   place;
 * - the original goes only once the copy is in place;
 * - links are copied as links, never followed (a site's build/ can be one, and
 *   what it points at is not the site's to copy).
 *
 * The hidden name starts with a dot, which every listing of sites skips.
 */
class MoveFolder
{
    const PREFIX = '.moving-';

    /**
     * @param string $from an existing folder
     * @param string $to   where it goes; must not exist
     * @return bool
     */
    public static function move($from, $to)
    {
        error_clear_last();
        if (@rename($from, $to)) {
            return true;
        }
        return self::crossesFilesystems() && self::copyAcross($from, $to);
    }

    /**
     * Whether the rename that just failed did so because of where the two ends
     * are. PHP only says so in its warning. The device number can't tell: two
     * mounts of one disk share it, and rename() still refuses.
     */
    private static function crossesFilesystems()
    {
        $error = error_get_last();
        return $error !== null && preg_match('/cross-device|EXDEV|\(code: 17\)/i', $error['message']) === 1;
    }

    private static function hiddenBeside($path)
    {
        return dirname($path) . '/' . self::PREFIX . bin2hex(random_bytes(8));
    }

    private static function copyAcross($from, $to)
    {
        // a large site takes longer than a page view may
        @set_time_limit(0);
        $staged = self::hiddenBeside($to);
        if (!self::copyTree($from, $staged) || !@rename($staged, $to)) {
            HAXCMSCoreLog::writeFailed('moving to', $to);
            self::removeTree($staged);
            return false;
        }
        // out of the way in one step, so the site is never listed half deleted
        $leaving = self::hiddenBeside($from);
        if (!@rename($from, $leaving)) {
            HAXCMSCoreLog::writeFailed('moving away', $from);
            self::removeTree($to);
            return false;
        }
        if (!self::removeTree($leaving)) {
            // the move is done; what is left over only takes up space
            HAXCMSCoreLog::writeFailed('clearing the moved folder', $leaving);
        }
        return true;
    }

    private static function copyTree($from, $to)
    {
        $names = @scandir($from);
        if ($names === false || !@mkdir($to, 0755)) {
            return false;
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $source = $from . '/' . $name;
            $target = $to . '/' . $name;
            if (is_link($source)) {
                $link = readlink($source);
                if ($link === false || !@symlink($link, $target)) {
                    return false;
                }
            }
            else if (is_dir($source)) {
                if (!self::copyTree($source, $target)) {
                    return false;
                }
            }
            else {
                if (!@copy($source, $target) || filesize($source) !== filesize($target)) {
                    return false;
                }
                self::sameAttributes($source, $target);
            }
        }
        // after its contents, which change a folder's time
        self::sameAttributes($from, $to);
        return true;
    }

    /** Permissions and time; a filesystem that keeps neither is no reason to refuse the move. */
    private static function sameAttributes($from, $to)
    {
        @chmod($to, fileperms($from) & 0777);
        @touch($to, filemtime($from));
    }

    private static function removeTree($path)
    {
        if (is_link($path) || is_file($path)) {
            return @unlink($path);
        }
        if (!is_dir($path)) {
            return true;
        }
        $done = true;
        foreach (@scandir($path) ?: array() as $name) {
            if ($name !== '.' && $name !== '..') {
                $done = self::removeTree($path . '/' . $name) && $done;
            }
        }
        return @rmdir($path) && $done;
    }
}
