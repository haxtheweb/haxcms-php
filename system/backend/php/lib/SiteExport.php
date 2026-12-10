<?php
/**
 * Zip exports of a site folder, shared by downloadSite (a live site) and the
 * archived sites download (haxtheweb/issues#3455).
 *
 * Invariants:
 * - Exports are written to the web-served published directory under an
 *   unguessable name (<site>-<32 hex>.zip, or .pdf/.docx/.epub from a
 *   site-export job) that only the caller is told, and exports older than
 *   the TTL are swept before a new one is written.
 * - node_modules and .git are left out (.git is history, not site content,
 *   and can hold revisions the author removed), and so are symlinks: a
 *   scaffolded site links build, dist and wc-registry.json (and, on older
 *   sites, the retired babel shims) to the multi-site root, which is
 *   plumbing, not site content.
 * Matches haxcms-nodejs src/systemRoutes/v1/routes/downloadSite.js.
 */
if (!class_exists('SiteExport')) {
    class SiteExport
    {
        /**
         * Seconds a generated download zip stays in the published directory
         * before the next export removes it.
         */
        public static $ttlSeconds = 900;

        /**
         * What a published file is called: <site>-<32 hex>.zip from a
         * download, .pdf/.docx/.epub from a site-export job. Only these are
         * ever swept. Matches haxcms-nodejs lib/uploadSecurity.js.
         */
        const PUBLISHED_FILE = '/^.+-[0-9a-f]{32}\.(zip|pdf|docx|epub)$/';

        /**
         * Any zip (legacy downloads before random names were guessable
         * <site>.zip) or a random-named site-export file.
         */
        public static function isSweepable($entry)
        {
            return strtolower(substr((string) $entry, -4)) === '.zip'
                || preg_match(self::PUBLISHED_FILE, (string) $entry) === 1;
        }

        /** <siteName>-<32 hex chars>.zip, 128 bits from random_bytes. */
        public static function randomName($siteName)
        {
            return $siteName . '-' . bin2hex(random_bytes(16)) . '.zip';
        }

        /**
         * Remove top-level published files (any .zip download, and
         * <site>-<32 hex>.pdf/.docx/.epub from a site-export job) in $publishedDir
         * older than $ttlSeconds; anything else there is left alone.
         */
        public static function sweepStale($publishedDir, $ttlSeconds)
        {
            if (!is_dir($publishedDir)) {
                return 0;
            }
            $removed = 0;
            $cutoff = time() - (int) $ttlSeconds;
            $entries = @scandir($publishedDir);
            if (!is_array($entries)) {
                return 0;
            }
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..' || !self::isSweepable($entry)) {
                    continue;
                }
                $path = $publishedDir . '/' . $entry;
                if (is_link($path) || !is_file($path)) {
                    continue;
                }
                $mtime = @filemtime($path);
                if ($mtime !== false && $mtime < $cutoff && @unlink($path)) {
                    $removed++;
                }
            }
            return $removed;
        }

        /** Zip the folder at $rootPath (a real path) into $zipFile. */
        public static function zipFolder($rootPath, $zipFile)
        {
            $zip = new ZipArchive();
            if ($zip->open($zipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                return false;
            }
            $directory = new RecursiveDirectoryIterator($rootPath, FilesystemIterator::SKIP_DOTS);
            $filtered = new RecursiveCallbackFilterIterator($directory, function ($file) {
                return !($file->isDir() && in_array($file->getFilename(), array('node_modules', '.git'), true));
            });
            foreach (new RecursiveIteratorIterator($filtered) as $file) {
                if ($file->isDir() || $file->isLink()) {
                    continue;
                }
                $filePath = $file->getRealPath();
                $relativePath = substr($filePath, strlen($rootPath) + 1);
                if ($filePath != '' && $relativePath != '') {
                    $zip->addFile($filePath, $relativePath);
                }
            }
            return $zip->close();
        }

        /**
         * Export the folder at $folder as <name>-<hex>.zip in the published
         * directory. Answers array('link', 'name') or false.
         */
        public static function export($folder, $name)
        {
            $haxcms = $GLOBALS['HAXCMS'];
            $publishedDir = HAXCMS_ROOT . '/' . $haxcms->publishedDirectory;
            if (!is_dir($publishedDir)) {
                @mkdir($publishedDir, 0755, true);
            }
            self::sweepStale($publishedDir, self::$ttlSeconds);
            $rootPath = realpath($folder);
            if ($rootPath === false) {
                return false;
            }
            $zipName = self::randomName($name);
            if (!self::zipFolder($rootPath, $publishedDir . '/' . $zipName)) {
                return false;
            }
            return array(
                'link' => $haxcms->basePath . $haxcms->publishedDirectory . '/' . $zipName,
                // the download filename the UI puts on the link stays <name>.zip
                'name' => $name . '.zip',
            );
        }
    }
}
