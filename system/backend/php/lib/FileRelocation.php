<?php
include_once dirname(__FILE__) . '/StorageResolver.php';
include_once dirname(__FILE__) . '/FileFolders.php';
include_once dirname(__FILE__) . '/FilesDataStore.php';
include_once dirname(__FILE__) . '/FileContentScanner.php';
include_once dirname(__FILE__) . '/PageImageInfo.php';
include_once dirname(__FILE__) . '/FileReferenceRewrite.php';
include_once dirname(__FILE__) . '/CanonicalFormat.php';
include_once dirname(__FILE__) . '/EntityRegistry.php';
include_once dirname(__FILE__) . '/JosIndexStorage.php';
include_once dirname(__FILE__) . '/ConfigStorage.php';
include_once dirname(__FILE__) . '/ThemeSettingsForm.php';
/**
 * Moving a site's files (haxtheweb/issues#3525) and renaming one (#3542 A3):
 * what names each file, and changing it with the move as one operation. Same
 * as haxcms-nodejs src/lib/fileRelocation.js.
 *
 * Invariants:
 * - everything is checked before anything moves: a name already taken, a
 *   locked page that would have to change, a plugin that refuses. Any of them
 *   and nothing is written;
 * - a file keeps its uuid;
 * - what names a file is a page's content and metadata, the site's metadata,
 *   a region, a theme's settings, and a slide deck's own deck.json. A caller
 *   that leaves them alone is told which ones they are.
 *
 * $moves is always files/... path => its new path.
 */
class FileRelocation
{
    const DECK = 'deck.json';

    private static function isPageLocked($page)
    {
        return is_object($page) && isset($page->metadata) && is_object($page->metadata) &&
            isset($page->metadata->locked) && ($page->metadata->locked === true || $page->metadata->locked === 'true');
    }

    /** Pages whose content or metadata names a moved file, and what each becomes. */
    private static function planPages($site, array $moves)
    {
        $pages = array();
        $items = isset($site->manifest->items) && is_array($site->manifest->items) ? $site->manifest->items : array();
        foreach ($items as $item) {
            if (!is_object($item) || !isset($item->id) || $item->id === '') {
                continue;
            }
            $page = $site->loadNode($item->id);
            if (!$page) {
                continue;
            }
            $html = '';
            try {
                $html = (string) $site->getPageContent($page);
            } catch (\Throwable $e) {
                $html = '';
            }
            $rewritten = FileReferenceRewrite::rewriteHtml($html, $moves);
            // a deep copy, changed without touching the loaded page
            $metadata = isset($page->metadata) && is_object($page->metadata)
                ? json_decode(json_encode($page->metadata))
                : new stdClass();
            if (!is_object($metadata)) {
                $metadata = new stdClass();
            }
            $metadataCount = FileReferenceRewrite::rewriteMetadata($metadata, $moves);
            if ($rewritten['count'] > 0 || $metadataCount > 0) {
                $pages[] = array(
                    'page' => $page,
                    'previous' => $html,
                    'content' => $rewritten['count'] > 0 ? $rewritten['content'] : $html,
                    'contentChanged' => $rewritten['count'] > 0,
                    'metadata' => $metadata,
                );
            }
        }
        return $pages;
    }

    private static function regionStorage($site)
    {
        $definition = (new EntityRegistry($site))->getDefinition('region');
        return $definition && $definition->isEnabled() ? new JosIndexStorage($definition, array('site' => $site)) : null;
    }

    /** Regions whose content names a moved file. */
    private static function planRegions($site, array $moves)
    {
        $out = array();
        try {
            $storage = self::regionStorage($site);
            foreach ($storage ? $storage->readIndex('site') : array() as $record) {
                $stored = $storage->get($record['id'], array('scope' => 'site'));
                $rewritten = FileReferenceRewrite::rewriteHtml($stored ? $stored['content'] : '', $moves);
                if ($rewritten['count'] > 0) {
                    $next = array('content' => $rewritten['content']);
                    foreach (array('id', 'title', 'order', 'metadata') as $key) {
                        if (isset($stored[$key])) {
                            $next[$key] = $stored[$key];
                        }
                    }
                    $out[] = $next;
                }
            }
        } catch (\Throwable $e) {
            // regions that can't be read name nothing
        }
        return $out;
    }

    /** Themes whose saved settings name a moved file. */
    private static function planThemeSettings($site, array $moves)
    {
        $out = array();
        try {
            $storage = ThemeSettingsForm::storageFor($site);
            foreach ($storage->storedKeys() as $theme) {
                $doc = $storage->read($theme);
                if ($doc && FileReferenceRewrite::rewriteMetadata($doc, $moves) > 0) {
                    $out[] = array('theme' => $theme, 'doc' => $doc);
                }
            }
        } catch (\Throwable $e) {
            // settings that can't be read name nothing
        }
        return $out;
    }

    /** A deck's text changed: markup in its slides, plain addresses elsewhere. */
    private static function rewriteDeck($at, array $moves, &$count, $depth = 0)
    {
        if (is_string($at)) {
            $isMarkup = strpos($at, '<') !== false;
            $result = $isMarkup ? FileReferenceRewrite::rewriteHtml($at, $moves) : FileReferenceRewrite::rewriteValue($at, $moves);
            $count += $result['count'];
            return $isMarkup ? $result['content'] : $result['value'];
        }
        if ($depth > 12 || (!is_object($at) && !is_array($at))) {
            return $at;
        }
        $next = is_object($at) ? new stdClass() : array();
        foreach (is_object($at) ? get_object_vars($at) : $at as $key => $value) {
            $changed = self::rewriteDeck($value, $moves, $count, $depth + 1);
            if (is_object($next)) {
                $next->{$key} = $changed;
            } else {
                $next[$key] = $changed;
            }
        }
        return $next;
    }

    /** Slide decks (deck.json) that name a moved file. */
    private static function planDecks($site, array $moves, array $records)
    {
        $out = array();
        foreach ($records as $record) {
            $file = (string) ($record['path'] ?? '');
            $absolute = FileFolders::siteDirectory($site) . '/' . $file;
            if (basename($file) !== self::DECK || strpos($file, '..') !== false || is_link($absolute) || !is_file($absolute)) {
                continue;
            }
            $deck = json_decode((string) @file_get_contents($absolute));
            if (!is_object($deck)) {
                continue;
            }
            $count = 0;
            $deck = self::rewriteDeck($deck, $moves, $count);
            if ($count > 0) {
                // where it is once the files have moved
                $out[] = array('from' => $file, 'path' => $moves[$file] ?? $file, 'deck' => $deck);
            }
        }
        return $out;
    }

    /**
     * Everything in the site that names a file about to move, with what each
     * becomes. Nothing is written.
     */
    public static function planReferences($site, array $moves)
    {
        $siteMetadata = isset($site->manifest->metadata) && is_object($site->manifest->metadata)
            ? json_decode(json_encode($site->manifest->metadata))
            : null;
        $siteCount = is_object($siteMetadata) ? FileReferenceRewrite::rewriteMetadata($siteMetadata, $moves) : 0;
        return array(
            'pages' => self::planPages($site, $moves),
            'siteMetadata' => $siteCount > 0 ? $siteMetadata : null,
            'regions' => self::planRegions($site, $moves),
            'themeSettings' => self::planThemeSettings($site, $moves),
            'decks' => self::planDecks($site, $moves, (new FilesDataStore($site))->getRecords()),
        );
    }

    private static function pageSummary(array $entry)
    {
        return array(
            'id' => (string) $entry['page']->id,
            'title' => isset($entry['page']->title) ? (string) $entry['page']->title : '',
            'locked' => self::isPageLocked($entry['page']),
        );
    }

    /** The places other than pages, for a person: type, id and title of each. */
    private static function otherPlaces(array $plan)
    {
        $out = array();
        if ($plan['siteMetadata'] !== null) {
            $out[] = array('type' => 'site', 'id' => '', 'title' => '');
        }
        foreach ($plan['regions'] as $region) {
            $out[] = array('type' => 'region', 'id' => $region['id'], 'title' => isset($region['title']) ? $region['title'] : '');
        }
        foreach ($plan['themeSettings'] as $entry) {
            $out[] = array('type' => 'theme-settings', 'id' => $entry['theme'], 'title' => '');
        }
        foreach ($plan['decks'] as $entry) {
            $out[] = array('type' => 'deck', 'id' => $entry['from'], 'title' => '');
        }
        return $out;
    }

    /** Throws for the locked pages a plan would have to write. */
    private static function refuseLocked(array $plan)
    {
        $lockedPages = array();
        foreach ($plan['pages'] as $entry) {
            if (self::isPageLocked($entry['page'])) {
                $title = isset($entry['page']->title) ? (string) $entry['page']->title : '';
                $lockedPages[] = array('id' => (string) $entry['page']->id, 'title' => $title !== '' ? $title : 'Untitled');
            }
        }
        if (count($lockedPages) > 0) {
            // the wording of the shared PAGE_LOCKED message code; lockedPages
            // lists every page for a client that names them
            throw new FileFolderException(
                'Page "' . implode('", "', array_column($lockedPages, 'title')) . '" is locked',
                423,
                array('reason' => 'locked', 'lockedPages' => $lockedPages)
            );
        }
    }

    private static function pluginsListen($site)
    {
        if (getenv('HAXCMS_PLUGINS') === 'off') {
            return false;
        }
        include_once dirname(__FILE__) . '/plugins/HAXCMSPluginSystem.php';
        return HAXCMSPluginSystem::listening($site);
    }

    /** Throws a plugin's refusal. */
    private static function refuseVeto(array $veto)
    {
        $failed = HAXCMSPluginSystem::vetoFailure($veto)['__failed'];
        throw new FileFolderException($failed['message'], $failed['status'], array('data' => $failed['data']));
    }

    /**
     * Each page, region and theme's settings a plan rewrites is a save of
     * it; a veto throws, before any file has moved. Returns what saved()
     * takes for each: array('pages' => [], 'regions' => [], 'themeSettings'
     * => []), the last two by the entry's place in the plan.
     */
    private static function askPlugins($site, array $plan, $actor)
    {
        $states = array('pages' => array(), 'regions' => array(), 'themeSettings' => array());
        if (count($plan['pages']) + count($plan['regions']) + count($plan['themeSettings']) === 0 || !self::pluginsListen($site)) {
            return $states;
        }
        $ask = function ($type, $record, $previous) use ($site, $actor) {
            $save = HAXCMSPluginSystem::recordSave($site, $type, $record, $previous, array('user' => $actor));
            if (!empty($save['veto'])) {
                self::refuseVeto($save['veto']);
            }
            return $save['state'];
        };
        foreach ($plan['pages'] as $entry) {
            $page = json_decode(json_encode($entry['page']), true);
            if (!is_array($page)) {
                continue;
            }
            $save = HAXCMSPluginSystem::pageSave(
                $site,
                array_merge($page, array('content' => $entry['content'], 'metadata' => json_decode(json_encode($entry['metadata']), true))),
                array_merge($page, array('content' => $entry['previous'])),
                array('user' => $actor)
            );
            if (!empty($save['veto'])) {
                self::refuseVeto($save['veto']);
            }
            $states['pages'][] = $save['state'];
        }
        foreach ($plan['regions'] as $i => $region) {
            $stored = self::regionStorage($site)->get($region['id'], array('scope' => 'site'));
            $states['regions'][$i] = $ask('region', $region, $stored);
        }
        foreach ($plan['themeSettings'] as $i => $entry) {
            $stored = ThemeSettingsForm::storageFor($site)->read($entry['theme']);
            $states['themeSettings'][$i] = $ask(
                'theme-settings',
                array('id' => $entry['theme'], 'values' => $entry['doc']['values']),
                array('id' => $entry['theme'], 'values' => $stored['values'])
            );
        }
        return $states;
    }

    /**
     * Write a plan through the content write path: each page's file, its
     * files list ("used in"), its metadata and alternate formats, regions,
     * theme settings and decks, then site.json once. The caller commits.
     */
    private static function applyReferences($site, array $plan, array $states)
    {
        $now = time();
        foreach ($plan['pages'] as $entry) {
            $page = $entry['page'];
            if ($entry['contentChanged'] && $page->writeLocation($entry['content'], FileFolders::siteDirectory($site) . '/') === false) {
                throw new FileFolderException('failed to write', 500);
            }
            $page->metadata = $entry['metadata'];
            FileContentScanner::rebuildPageFilesUuids($site, $page, $entry['content']);
            // a page image that moved gets a small copy under its new name
            PageImageInfo::describe(FileFolders::siteDirectory($site), $page->metadata);
            $page->metadata->updated = $now;
            $site->updateNode($page, false);
            if (method_exists($site, 'writePageAlternateFormats')) {
                $site->writePageAlternateFormats($page, $entry['content']);
            }
        }
        // the files have moved: one of these that can't be saved is reported
        // and the rest still are
        $attempt = function ($what, $work) {
            try {
                $work();
            } catch (\Throwable $e) {
                error_log("HAXcms moved files: $what was not updated: " . $e->getMessage());
            }
        };
        $saved = function ($type, $i, $stored) use ($site, $states) {
            if (isset($states[$type][$i])) {
                HAXCMSPluginSystem::saved($site, $states[$type][$i], $stored);
            }
        };
        foreach ($plan['regions'] as $i => $region) {
            $attempt('region ' . $region['id'], function () use ($site, $region, $i, $saved) {
                $saved('regions', $i, self::regionStorage($site)->put($region, array('scope' => 'site')));
            });
        }
        foreach ($plan['themeSettings'] as $i => $entry) {
            $attempt('the ' . $entry['theme'] . ' settings', function () use ($site, $entry, $i, $saved) {
                ThemeSettingsForm::storageFor($site)->write($entry['theme'], $entry['doc']);
                $saved('themeSettings', $i, null);
            });
        }
        foreach ($plan['decks'] as $entry) {
            $attempt($entry['path'], function () use ($site, $entry) {
                ConfigStorage::writeFileAtomic(FileFolders::siteDirectory($site) . '/' . $entry['path'], CanonicalFormat::prettyJson($entry['deck']));
            });
        }
        if ($plan['siteMetadata'] !== null) {
            foreach (get_object_vars($plan['siteMetadata']) as $key => $value) {
                if ($key !== '__proto__' && $key !== 'constructor' && $key !== 'prototype') {
                    $site->manifest->metadata->{$key} = $value;
                }
            }
        }
        if (count($plan['pages']) > 0 || $plan['siteMetadata'] !== null) {
            if (isset($site->manifest->metadata->site) && is_object($site->manifest->metadata->site)) {
                $site->manifest->metadata->site->updated = $now;
            }
            $site->manifest->save(false);
        }
    }

    /**
     * Move files and change what names them.
     * @param array $opts move (callable: moves them on disk and in the file
     *   index), updateReferences (false leaves what names them alone), preview
     *   (only say what would change), actor (the plugins' user record)
     * @return array{pages: array, places: array, moved: mixed}
     */
    public static function relocate($site, array $moves, array $opts)
    {
        $plan = self::planReferences($site, $moves);
        $result = array(
            'pages' => array_map(array(self::class, 'pageSummary'), $plan['pages']),
            'places' => self::otherPlaces($plan),
            'moved' => null,
        );
        if (($opts['preview'] ?? false) === true) {
            return $result;
        }
        if (($opts['updateReferences'] ?? true) === false) {
            $result['moved'] = call_user_func($opts['move']);
            return $result;
        }
        self::refuseLocked($plan);
        $states = self::askPlugins($site, $plan, $opts['actor'] ?? null);
        $result['moved'] = call_user_func($opts['move']);
        self::applyReferences($site, $plan, $states);
        foreach ($states['pages'] as $state) {
            HAXCMSPluginSystem::saved($site, $state);
        }
        return $result;
    }

    /**
     * The file hooks around moving files; a veto throws before anything
     * moves. Returns what fires the after hooks.
     */
    public static function fileHooks($site, array $records, array $moves, $actor)
    {
        if (!self::pluginsListen($site)) {
            return function () {
            };
        }
        $subject = function ($record, $path) {
            return array(
                'id' => $record['uuid'] ?? null,
                'name' => basename($path),
                'path' => $path,
                'mimeType' => (string) ($record['mimetype'] ?? ''),
                'size' => (int) ($record['size'] ?? 0),
                'operation' => 'move',
            );
        };
        $subjects = array();
        foreach ($records as $record) {
            $was = $subject($record, $record['path']);
            $pre = HAXCMSPluginSystem::before($site, 'file', $was, $was, array('user' => $actor));
            if (!empty($pre['veto'])) {
                self::refuseVeto($pre['veto']);
            }
            $subjects[] = array($was, $subject($record, $moves[$record['path']]));
        }
        return function () use ($site, $subjects, $actor) {
            foreach ($subjects as $one) {
                try {
                    HAXCMSPluginSystem::after($site, 'file', $one[1], $one[0], array('user' => $actor));
                } catch (\Throwable $e) {
                    // the files have moved; a plugin failing afterwards never undoes it
                    error_log('HAXcms plugins: file after hooks failed: ' . $e->getMessage());
                }
            }
        };
    }

    /** " (2 pages updated)" for a commit message, or ''. */
    public static function pagesNote($count)
    {
        return $count === 0 ? '' : ' (' . $count . ($count === 1 ? ' page' : ' pages') . ' updated)';
    }
}
