<?php
/**
 * Trace recording for the files core writes (spec/06, Traces; haxtheweb/issues#3485). Mirrors haxcms-nodejs
 * src/lib/plugins/traceRecorder.js. While a plugin transaction that records a trace is open, the plugin host puts
 * itself here, and core's write chokepoints (site.json, page files, copied boilerplate, trash moves, ConfigStorage
 * records) report each file they write or remove. The host turns the path into a scope and a path relative to that
 * scope's root; an absolute path is never recorded. One PHP request runs one step at a time, so a static is the
 * PHP form of Node's AsyncLocalStorage.
 *
 * Invariants:
 * - recording never changes what is written, in what order, or whether a write fails: a chokepoint reports after
 *   its write, and a report that throws is swallowed;
 * - with no trace being recorded (the usual case) a report is one null check.
 */
class HAXCMSPluginTrace
{
    /** @var object|null the engine whose traced transaction opened last; it records only while that is open */
    public static $engine = null;

    /** Report a file core wrote ("write") or removed ("delete"), by its absolute path. */
    public static function file($kind, $fullPath)
    {
        $e = self::$engine;
        if ($e === null || !$e->tracing()) {
            return;
        }
        try {
            $e->traceFile($kind, $fullPath);
        } catch (\Throwable $t) {
            // a trace never fails the write it describes
        }
    }

    /** Report every file under a folder core just wrote (a copied boilerplate). */
    public static function tree($kind, $dir)
    {
        $e = self::$engine;
        if ($e === null || !$e->tracing()) {
            return;
        }
        try {
            if (!is_dir($dir)) {
                $e->traceFile($kind, $dir);
                return;
            }
            $files = [];
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                if ($f->isFile()) {
                    $files[] = $f->getPathname();
                }
            }
            // the same order Node's walk gives: by path
            sort($files, SORT_STRING);
            foreach ($files as $f) {
                $e->traceFile($kind, $f);
            }
        } catch (\Throwable $t) {
            // a trace never fails the write it describes
        }
    }
}
