<?php
/**
 * Which blocks the editor offers across the whole install
 * (haxtheweb/issues#2818). Kept identical in haxcms-nodejs
 * (src/lib/blockSettings.js).
 *
 * Invariants:
 * - the choice is a config entity document (CMI, the `config` entity, key
 *   enabledBlocks): <systemConfig>/settings/enabledBlocks.json holding
 *   { "enabled": [tag, ...] }, written atomically through ConfigStorage. An
 *   older file that is a bare array of tags is still read;
 * - with no document nothing changes: the editor gets config.json's
 *   appStore.autoloader exactly as before;
 * - the blocks that can be chosen are config.json's autoloader plus the
 *   autoloader HAXcms ships (system/boilerplate/systemsetup/config.json), so a
 *   block someone took out of config.json by hand can be turned back on here;
 * - a saved choice names only those blocks, by tag, and holds at least one;
 *   it is never a path or an import address, which come from the autoloaders.
 */
include_once dirname(__FILE__) . '/ConfigStorage.php';
include_once dirname(__FILE__) . '/EntityRegistry.php';

class HAXCMSBlockSettingsException extends RuntimeException
{
    public $reason;
    public $status = 400;

    public function __construct($reason, $message)
    {
        parent::__construct($message);
        $this->reason = $reason;
    }
}

class HAXCMSBlockSettings
{
    const KEY = 'enabledBlocks';
    const TAG = '/^[a-z][a-z0-9]*(-[a-z0-9]+)+$/';
    const MAX_BLOCKS = 2000;

    private static $shipped = null;

    private static function storage($haxcms)
    {
        $registry = new EntityRegistry();
        return new ConfigStorage($registry->getDefinition('config'), array(
            'systemDirectory' => $haxcms->configDirectory,
        ));
    }

    /** tag => import (or the tag itself when an autoloader lists bare tags) */
    public static function autoloaderEntries($autoloader)
    {
        $entries = array();
        if (is_object($autoloader)) {
            $autoloader = get_object_vars($autoloader);
        }
        if (!is_array($autoloader)) {
            return $entries;
        }
        $isList = array_keys($autoloader) === range(0, count($autoloader) - 1);
        foreach ($autoloader as $key => $value) {
            $tag = strtolower(trim((string) ($isList ? $value : $key)));
            if (preg_match(self::TAG, $tag) === 1) {
                $entries[$tag] = $isList ? $tag : $value;
            }
        }
        return $entries;
    }

    private static function shippedAutoloader()
    {
        if (self::$shipped === null) {
            self::$shipped = array();
            $file = dirname(__DIR__, 3) . '/boilerplate/systemsetup/config.json';
            $raw = is_file($file) ? @file_get_contents($file) : false;
            if (is_string($raw)) {
                $config = json_decode($raw);
                if (is_object($config) && isset($config->appStore->autoloader)) {
                    self::$shipped = self::autoloaderEntries($config->appStore->autoloader);
                }
            }
        }
        return self::$shipped;
    }

    private static function configAutoloader($haxcms)
    {
        return isset($haxcms->config->appStore->autoloader) ? $haxcms->config->appStore->autoloader : null;
    }

    /**
     * Every block that can be turned on or off: config.json's autoloader,
     * then the shipped blocks it leaves out, as array(tag => import).
     */
    public static function availableBlocks($haxcms)
    {
        $available = self::autoloaderEntries(self::configAutoloader($haxcms));
        foreach (self::shippedAutoloader() as $tag => $import) {
            if (!array_key_exists($tag, $available)) {
                $available[$tag] = $import;
            }
        }
        return $available;
    }

    private static function cleanList($list)
    {
        if (!is_array($list)) {
            return null;
        }
        $out = array();
        foreach ($list as $tag) {
            $tag = strtolower(trim(is_scalar($tag) ? (string) $tag : ''));
            if (preg_match(self::TAG, $tag) === 1 && !in_array($tag, $out, true)) {
                $out[] = $tag;
            }
        }
        sort($out);
        return $out;
    }

    /**
     * The saved choice as a sorted list of tags, or null when there is none
     * (the editor then gets config.json's autoloader unchanged).
     */
    public static function readEnabledBlocks($haxcms)
    {
        $file = rtrim((string) $haxcms->configDirectory, '/') . '/settings/' . self::KEY . '.json';
        if (!is_file($file)) {
            return null;
        }
        $raw = @file_get_contents($file);
        $doc = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($doc)) {
            return null;
        }
        $isList = count($doc) === 0 || array_keys($doc) === range(0, count($doc) - 1);
        $clean = self::cleanList($isList ? $doc : (isset($doc['enabled']) ? $doc['enabled'] : null));
        return is_array($clean) && count($clean) > 0 ? $clean : null;
    }

    /**
     * The blocks that are on: the saved choice, or config.json's autoloader
     * when nothing was chosen. Sorted tags.
     */
    public static function effectiveEnabledBlocks($haxcms)
    {
        $saved = self::readEnabledBlocks($haxcms);
        if ($saved !== null) {
            return $saved;
        }
        $config = self::configAutoloader($haxcms);
        $tags = array_keys(self::autoloaderEntries($config === null ? array('grid-plate') : $config));
        sort($tags);
        return $tags;
    }

    /**
     * Save the choice. null puts the editor back on config.json's autoloader.
     * @return array|null the saved list
     * @throws HAXCMSBlockSettingsException invalid-blocks, unknown-block,
     *   no-blocks
     */
    public static function saveEnabledBlocks($haxcms, $list, $hooks = null)
    {
        $storage = self::storage($haxcms);
        if ($list === null) {
            if ($hooks !== null) {
                $hooks->ask(null, $storage->read(self::KEY));
            }
            $storage->remove(self::KEY);
            if ($hooks !== null) {
                $hooks->saved(null);
            }
            return null;
        }
        if (!is_array($list) || count($list) > self::MAX_BLOCKS || (count($list) > 0 && array_keys($list) !== range(0, count($list) - 1))) {
            throw new HAXCMSBlockSettingsException('invalid-blocks', 'Invalid enabledBlocks payload');
        }
        $available = self::availableBlocks($haxcms);
        $clean = array();
        foreach ($list as $tag) {
            $tag = is_string($tag) ? strtolower(trim($tag)) : '';
            if (preg_match(self::TAG, $tag) !== 1) {
                throw new HAXCMSBlockSettingsException('invalid-blocks', 'Invalid enabledBlocks payload');
            }
            if (!array_key_exists($tag, $available)) {
                throw new HAXCMSBlockSettingsException('unknown-block', $tag . ' is not a block this system has');
            }
            if (!in_array($tag, $clean, true)) {
                $clean[] = $tag;
            }
        }
        if (count($clean) === 0) {
            throw new HAXCMSBlockSettingsException('no-blocks', 'Turn on at least one block');
        }
        sort($clean);
        $next = array('enabled' => $clean);
        $storage->update(self::KEY, function ($existing) use ($next, $hooks) {
            if ($hooks !== null) {
                $hooks->ask($next, $existing);
            }
            return $next;
        });
        if ($hooks !== null) {
            $hooks->saved($next);
        }
        return $clean;
    }

    /**
     * The autoloader the editor gets: the chosen blocks out of every
     * available block, in config.json's order then the shipped order, or
     * config.json's autoloader unchanged when nothing was chosen.
     */
    public static function editorAutoloader($haxcms)
    {
        $chosen = self::readEnabledBlocks($haxcms);
        $fallback = self::configAutoloader($haxcms);
        if ($fallback === null) {
            $fallback = array('grid-plate');
        }
        if ($chosen === null) {
            return $fallback;
        }
        $available = self::availableBlocks($haxcms);
        $tags = array();
        foreach (array_keys($available) as $tag) {
            if (in_array($tag, $chosen, true)) {
                $tags[] = $tag;
            }
        }
        // an autoloader of bare tags stays one
        if (is_array($fallback)) {
            return $tags;
        }
        $out = new stdClass();
        foreach ($tags as $tag) {
            $out->{$tag} = $available[$tag];
        }
        return $out;
    }
}
