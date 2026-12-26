<?php
/**
 * A folder or a move that was refused: what to tell the person, the HTTP
 * status, and anything more the answer says (lockedPages, conflicts).
 */
class FileFolderException extends RuntimeException
{
    public $status;
    public $details;

    public function __construct($message, $status = 400, array $details = array())
    {
        parent::__construct($message);
        $this->status = $status;
        $this->details = $details;
    }

    /** the shape operations refuse with */
    public function toFailure()
    {
        return array('__failed' => array_merge(array('status' => $this->status, 'message' => $this->getMessage()), $this->details));
    }
}

/**
 * Folders under a site's files/ (haxtheweb/issues#3525): the rules for a
 * folder's name, and the folders a site has. Same rules and messages as
 * haxcms-nodejs src/lib/fileFolders.js.
 *
 * Invariants:
 * - a folder made or moved into follows the upload rule (createFile's
 *   subfolder): every name starts with a letter or digit and holds only
 *   letters, digits, ".", "_" and "-", at most 64 characters, at most 8
 *   levels, never haxcms-managed/ (the files HAXcms generates);
 * - a folder that is already there may have a name the rule refuses (an
 *   import, a copied site): it can be listed, opened, renamed and emptied,
 *   but nothing is put into it under that name;
 * - every folder used is a real folder inside files/: no "..", no hidden
 *   folder, no link anywhere on the way to it;
 * - only an empty folder is deleted. The .gitkeep that keeps an empty folder
 *   in the site's git, and what a desktop leaves behind, don't count.
 */
class FileFolders
{
    const MAX_LEVELS = 8;
    const MAX_NAME = 64;
    const NAME = '/^[a-z0-9][a-z0-9._-]*$/iD';
    const MANAGED = 'haxcms-managed';
    const KEEP = '.gitkeep';
    // files that don't make a folder "in use"
    const LEFTOVERS = array('.gitkeep', '.DS_Store', '._.DS_Store');

    const NAME_RULE = 'A folder name starts with a letter or number and has only letters, numbers, dots, dashes and underscores';
    const TOO_LONG = 'A folder name can have at most 64 characters';
    const TOO_DEEP = 'Folders can go at most 8 levels deep';
    const KEPT = 'That folder is kept for the files HAXcms makes';
    const MISSING = 'That folder was not found';
    const EXISTS = 'A folder with this name already exists';
    const FULL = 'Only an empty folder can be deleted';
    const TOP = "The top files folder can't be changed";
    const FILE_EXISTS = 'A file with this name already exists';

    /**
     * The path under files/ a value names: slashes at the ends and a leading
     * "files/" dropped, '' for files/ itself, null when it isn't text.
     */
    public static function relativeFolder($value)
    {
        if ($value === null) {
            return '';
        }
        if (!is_string($value) || strpos($value, "\0") !== false) {
            return null;
        }
        $folder = trim(trim($value), '/');
        if (strtolower($folder) === 'files') {
            return '';
        }
        return stripos($folder, 'files/') === 0 ? ltrim(substr($folder, strlen('files/')), '/') : $folder;
    }

    /**
     * What is wrong with a folder to be made or moved into, in plain words,
     * or '' when it can be used.
     */
    public static function folderProblem($value)
    {
        $folder = self::relativeFolder($value);
        if ($folder === null) {
            return self::NAME_RULE;
        }
        if ($folder === '') {
            return '';
        }
        $parts = explode('/', $folder);
        if (strtolower($parts[0]) === self::MANAGED) {
            return self::KEPT;
        }
        if (count($parts) > self::MAX_LEVELS) {
            return self::TOO_DEEP;
        }
        foreach ($parts as $part) {
            if (preg_match(self::NAME, $part) !== 1) {
                return self::NAME_RULE;
            }
            if (strlen($part) > self::MAX_NAME) {
                return self::TOO_LONG;
            }
        }
        return '';
    }

    /** The folder to be made or moved into, under files/; throws when refused. */
    public static function usableFolder($value)
    {
        $problem = self::folderProblem($value);
        if ($problem !== '') {
            throw new FileFolderException($problem);
        }
        return self::relativeFolder($value);
    }

    /** The site's own folder on disk, with no slash at the end. */
    public static function siteDirectory($site)
    {
        return rtrim(StorageResolver::siteDirectoryOf($site), '/');
    }

    /** The real path of a site's files/ folder. */
    public static function filesRoot($site)
    {
        $siteRoot = realpath(self::siteDirectory($site));
        $root = $siteRoot === false ? '' : $siteRoot . '/files';
        if ($root === '' || is_link($root) || !is_dir($root)) {
            throw new FileFolderException('Files directory was not found', 404);
        }
        return $root;
    }

    /** Whether something is at a path, a broken link included. */
    public static function taken($path)
    {
        return file_exists($path) || is_link($path);
    }

    /**
     * Whether every step from files/ to $folder is a real folder: 'folder',
     * 'missing' (some step isn't there), or 'blocked' (a link or a file is in
     * the way).
     */
    public static function folderState($root, $folder)
    {
        $at = $root;
        foreach ($folder === '' ? array() : explode('/', $folder) as $part) {
            $at .= '/' . $part;
            if (!self::taken($at)) {
                return 'missing';
            }
            if (is_link($at) || !is_dir($at)) {
                return 'blocked';
            }
        }
        return 'folder';
    }

    /**
     * A folder the site already has, whatever its name: its path under files/
     * and on disk. Throws when it isn't there or isn't one people use.
     * @return array{folder: string, absolute: string, root: string}
     */
    public static function existingFolder($site, $value)
    {
        $folder = self::relativeFolder($value);
        $parts = $folder === null || $folder === '' ? array() : explode('/', $folder);
        $odd = $folder === null || strpos($folder, '\\') !== false;
        foreach ($parts as $part) {
            $odd = $odd || $part === '' || $part[0] === '.';
        }
        if ($odd) {
            throw new FileFolderException(self::MISSING, 404);
        }
        if (count($parts) > 0 && strtolower($parts[0]) === self::MANAGED) {
            throw new FileFolderException(self::KEPT);
        }
        $root = self::filesRoot($site);
        if (self::folderState($root, $folder) !== 'folder') {
            throw new FileFolderException(self::MISSING, 404);
        }
        return array('folder' => $folder, 'absolute' => $folder === '' ? $root : "$root/$folder", 'root' => $root);
    }

    /** Make a usable folder and the ones above it; its path on disk. */
    public static function makeFolder($site, $folder)
    {
        $root = self::filesRoot($site);
        if (self::folderState($root, $folder) === 'blocked') {
            throw new FileFolderException(self::FILE_EXISTS);
        }
        $absolute = $folder === '' ? $root : "$root/$folder";
        if (!is_dir($absolute) && !@mkdir($absolute, 0777, true) && !is_dir($absolute)) {
            throw new FileFolderException('Unable to complete file operation', 500);
        }
        return $absolute;
    }

    /** Every folder under files/, hidden and linked ones left out. */
    private static function foldersOnDisk($absolute, $folder, array &$out)
    {
        foreach (@scandir($absolute) ?: array() as $name) {
            $path = "$absolute/$name";
            if (
                $name[0] === '.' || is_link($path) || !is_dir($path) ||
                ($folder === '' && strtolower($name) === self::MANAGED)
            ) {
                continue;
            }
            $child = $folder === '' ? $name : "$folder/$name";
            $out[] = array('path' => 'files/' . $child, 'name' => $name);
            self::foldersOnDisk($path, $child, $out);
        }
    }

    /**
     * The site's folders with what is in each, its own folders included:
     * path, name, parent, files, folders and size, by path.
     * @param array $records the file index's records
     */
    public static function listFolders($site, array $records)
    {
        $found = array();
        try {
            self::foldersOnDisk(self::filesRoot($site), '', $found);
        } catch (FileFolderException $e) {
            return array();
        }
        $byFolder = array();
        foreach ($found as $folder) {
            // a string key even for a name of digits only: it starts files/
            $byFolder[$folder['path']] = array(
                'path' => $folder['path'],
                'name' => $folder['name'],
                'parent' => dirname($folder['path']),
                'files' => 0,
                'folders' => 0,
                'size' => 0,
            );
        }
        $above = function ($path) use ($byFolder) {
            $folders = array();
            while (($at = strrpos($path, '/')) > 0) {
                $path = substr($path, 0, $at);
                if (isset($byFolder[$path])) {
                    $folders[] = $path;
                }
            }
            return $folders;
        };
        foreach ($records as $record) {
            foreach ($above((string) ($record['path'] ?? '')) as $folder) {
                $byFolder[$folder]['files']++;
                $byFolder[$folder]['size'] += (int) ($record['size'] ?? 0);
            }
        }
        foreach (array_keys($byFolder) as $path) {
            foreach ($above($path) as $folder) {
                $byFolder[$folder]['folders']++;
            }
        }
        ksort($byFolder, SORT_STRING);
        return array_values($byFolder);
    }

    /** Whether a folder on disk has nothing in it that counts. */
    public static function isEmptyFolder($absolute)
    {
        return count(array_diff(@scandir($absolute) ?: array('?'), array('.', '..'), self::LEFTOVERS)) === 0;
    }
}
