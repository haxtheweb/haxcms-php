<?php
include_once dirname(__FILE__) . '/FileRelocation.php';
/**
 * Moving files between folders and making, renaming and deleting folders under
 * a site's files/ (haxtheweb/issues#3525). The rules for a folder are in
 * FileFolders, and what a move does to the pages that use a file in
 * FileRelocation. Same as haxcms-nodejs src/lib/fileFolderOperations.js. Each
 * function returns data and commitMessage, or throws a FileFolderException;
 * the caller commits.
 */
class FileFolderOperations
{
    const MAX_FILES = 500;

    private static function under($folder)
    {
        return $folder === '' ? 'files' : 'files/' . $folder;
    }

    private static function summaryOf($site, $path)
    {
        foreach (FileFolders::listFolders($site, (new FilesDataStore($site))->getRecords()) as $folder) {
            if ($folder['path'] === $path) {
                return $folder;
            }
        }
        return null;
    }

    /** What a move found or changed, for the answer. */
    private static function outcome(array $result, array $opts)
    {
        $kept = ($opts['preview'] ?? false) === true || ($opts['updateReferences'] ?? true) === false;
        return array(
            'pages' => $result['pages'],
            'otherPlaces' => $result['places'],
            'pagesUpdated' => $kept ? 0 : count($result['pages']),
            'referencesUpdated' => !$kept,
        );
    }

    /** A file in the index as a real file on disk, or throws. */
    private static function sourceOf($root, array $record)
    {
        $relative = preg_replace('#^files/#', '', (string) $record['path']);
        $folder = dirname($relative);
        $absolute = $root . '/' . $relative;
        if (
            in_array('..', explode('/', $relative), true) ||
            FileFolders::folderState($root, $folder === '.' ? '' : $folder) !== 'folder' ||
            is_link($absolute) || !is_file($absolute)
        ) {
            throw new FileFolderException('Requested file was not found', 404);
        }
        return $absolute;
    }

    /**
     * Move files into a folder, made if it isn't there. Files already in it
     * stay.
     * @param mixed $uuids a list of file uuids
     * @param mixed $folder where to, under files/ ('' is files/ itself)
     * @param array $opts preview, updateReferences, actor (FileRelocation)
     */
    public static function moveFiles($site, $uuids, $folder, array $opts = array())
    {
        $to = FileFolders::usableFolder($folder);
        $isList = is_array($uuids) && array_values($uuids) === $uuids && count($uuids) > 0 && count($uuids) <= self::MAX_FILES;
        if (!$isList || count(array_filter($uuids, 'is_string')) !== count($uuids)) {
            throw new FileFolderException('Name from 1 to ' . self::MAX_FILES . ' files to move');
        }
        $root = FileFolders::filesRoot($site);
        if (FileFolders::folderState($root, $to) === 'blocked') {
            throw new FileFolderException(FileFolders::FILE_EXISTS);
        }
        $siteDirectory = FileFolders::siteDirectory($site);
        $store = new FilesDataStore($site);
        $moves = array();
        $steps = array();
        $records = array();
        foreach (array_unique($uuids) as $uuid) {
            $record = $store->getByUuid(strtolower(trim($uuid)));
            if (!is_array($record) || empty($record['path'])) {
                throw new FileFolderException('Requested file was not found', 404);
            }
            $from = self::sourceOf($root, $record);
            $target = self::under($to) . '/' . basename($record['path']);
            if ($target !== $record['path']) {
                $moves[$record['path']] = $target;
                $steps[] = array($from, $siteDirectory . '/' . $target);
                $records[] = $record;
            }
        }
        // two of them can have the same name in different folders
        $uses = array_count_values($moves);
        $conflicts = array();
        foreach ($moves as $target) {
            if ($uses[$target] > 1 || FileFolders::taken($siteDirectory . '/' . $target)) {
                $conflicts[$target] = $target;
            }
        }
        if (count($conflicts) > 0) {
            throw new FileFolderException(FileFolders::FILE_EXISTS, 400, array('conflicts' => array_values($conflicts)));
        }
        $data = array('folder' => self::under($to), 'moves' => array());
        foreach ($moves as $from => $target) {
            $data['moves'][] = array('from' => $from, 'to' => $target);
        }
        if (count($moves) === 0) {
            return array(
                'commitMessage' => '',
                'data' => $data + array('files' => array()) + self::outcome(array('pages' => array(), 'places' => array()), $opts),
            );
        }
        $after = null;
        $result = FileRelocation::relocate($site, $moves, array_merge($opts, array(
            'move' => function () use ($site, $to, $moves, $steps, $records, $opts, &$after) {
                $after = FileRelocation::fileHooks($site, $records, $moves, $opts['actor'] ?? null);
                FileFolders::makeFolder($site, $to);
                $done = array();
                foreach ($steps as $step) {
                    if (!@rename($step[0], $step[1])) {
                        // put back what moved, so the site is as it was
                        foreach (array_reverse($done) as $undo) {
                            @rename($undo[1], $undo[0]);
                        }
                        throw new FileFolderException('Unable to move file', 500);
                    }
                    $done[] = $step;
                }
                return (new FilesDataStore($site))->moveRecords($moves);
            },
        )));
        if ($after !== null) {
            $after();
        }
        $found = self::outcome($result, $opts);
        $what = count($moves) === 1
            ? 'File moved: ' . $data['moves'][0]['from'] . ' -> ' . $data['moves'][0]['to']
            : count($moves) . ' files moved to ' . self::under($to);
        return array(
            'commitMessage' => ($opts['preview'] ?? false) === true ? '' : $what . FileRelocation::pagesNote($found['pagesUpdated']),
            'data' => $data + array('files' => $result['moved'] ?: array()) + $found,
        );
    }

    /** Make a folder, and the ones above it. */
    public static function createFolder($site, $value)
    {
        $folder = FileFolders::usableFolder($value);
        if ($folder === '') {
            throw new FileFolderException(FileFolders::NAME_RULE);
        }
        if (FileFolders::folderState(FileFolders::filesRoot($site), $folder) === 'folder') {
            throw new FileFolderException(FileFolders::EXISTS);
        }
        $absolute = FileFolders::makeFolder($site, $folder);
        // git keeps no empty folder, so a clone of the site would lose it
        @file_put_contents($absolute . '/' . FileFolders::KEEP, '');
        return array(
            'commitMessage' => 'Folder added: ' . self::under($folder),
            'data' => array('folder' => self::summaryOf($site, self::under($folder))),
        );
    }

    /** Rename a folder where it is; every file in it, at any depth, keeps its uuid. */
    public static function renameFolder($site, $value, $newName, array $opts = array())
    {
        $source = FileFolders::existingFolder($site, $value);
        if ($source['folder'] === '') {
            throw new FileFolderException(FileFolders::TOP);
        }
        $name = is_string($newName) ? trim($newName) : '';
        $slash = strrpos($source['folder'], '/');
        $parent = $slash === false ? '' : substr($source['folder'], 0, $slash);
        $to = $parent === '' ? $name : "$parent/$name";
        // only the new name has to follow the rule: a folder above may be older
        $problem = $name === '' || strpos($name, '/') !== false || strtolower($name) === 'files'
            ? FileFolders::NAME_RULE
            : FileFolders::folderProblem($name);
        if ($problem !== '' && !($problem === FileFolders::KEPT && $parent !== '')) {
            throw new FileFolderException($problem);
        }
        $target = dirname($source['absolute']) . '/' . $name;
        if (FileFolders::taken($target)) {
            throw new FileFolderException(FileFolders::EXISTS);
        }
        $store = new FilesDataStore($site);
        $store->reconcileMissingFromDisk();
        $prefix = self::under($source['folder']) . '/';
        $records = array();
        $moves = array();
        foreach ($store->getRecords() as $record) {
            $path = (string) ($record['path'] ?? '');
            if (strpos($path, $prefix) === 0) {
                $records[] = $record;
                $moves[$path] = self::under($to) . '/' . substr($path, strlen($prefix));
            }
        }
        $after = null;
        $result = FileRelocation::relocate($site, $moves, array_merge($opts, array(
            'move' => function () use ($site, $source, $target, $moves, $records, $opts, &$after) {
                $after = FileRelocation::fileHooks($site, $records, $moves, $opts['actor'] ?? null);
                if (!@rename($source['absolute'], $target)) {
                    throw new FileFolderException('Unable to complete file operation', 500);
                }
                return (new FilesDataStore($site))->moveRecords($moves);
            },
        )));
        if ($after !== null) {
            $after();
        }
        $found = self::outcome($result, $opts);
        $preview = ($opts['preview'] ?? false) === true;
        return array(
            'commitMessage' => $preview
                ? ''
                : 'Folder renamed: ' . self::under($source['folder']) . ' -> ' . self::under($to) . FileRelocation::pagesNote($found['pagesUpdated']),
            'data' => array(
                'source' => self::under($source['folder']),
                'folder' => $preview ? array('path' => self::under($to), 'name' => $name) : self::summaryOf($site, self::under($to)),
                'files' => count($records),
            ) + $found,
        );
    }

    /** Delete a folder with nothing in it. */
    public static function deleteFolder($site, $value)
    {
        $source = FileFolders::existingFolder($site, $value);
        if ($source['folder'] === '') {
            throw new FileFolderException(FileFolders::TOP);
        }
        if (!FileFolders::isEmptyFolder($source['absolute'])) {
            throw new FileFolderException(FileFolders::FULL, 409);
        }
        foreach (FileFolders::LEFTOVERS as $name) {
            if (FileFolders::taken($source['absolute'] . '/' . $name)) {
                @unlink($source['absolute'] . '/' . $name);
            }
        }
        if (!@rmdir($source['absolute'])) {
            throw new FileFolderException('Unable to complete file operation', 500);
        }
        return array(
            'commitMessage' => 'Folder deleted: ' . self::under($source['folder']),
            'data' => array('folder' => self::under($source['folder']), 'deleted' => true),
        );
    }
}
