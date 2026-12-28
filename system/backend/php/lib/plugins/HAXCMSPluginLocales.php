<?php
/**
 * What a plugin says about itself, in the reader's language (haxcms-plugins spec/07, Plugin text in other languages):
 * its name and description, its settings form, its admin panel, and its dashboard and Merlin entries.
 *
 * English is in the plugin's own files. registries/locales/<language>.json (or .yaml) holds only what changes, a flat
 * map of key to text:
 *   plugin.title, plugin.enableOptions.region.title   the manifest
 *   settings.maxPerHour.title                         the settings form
 *   admin.panel.title                                 config/admin.yaml
 *   dashboard.quick-poll-insights.label               registries/dashboard, by id
 *   merlin.scorm-add-course.option.title              registries/merlin, by program name
 * A list is addressed by its items' `property` (a form field), else by number.
 *
 * Rules this file keeps:
 * - Only text that is already there is replaced, never a value, an id or a new field; a key that names nothing is
 *   ignored.
 * - The caller's language picks a file by the language registry, so what a request sends never becomes part of a path.
 *
 * Mirrors haxcms-nodejs src/lib/plugins/pluginLocales.js (same keys, same answers; tests/Unit/PluginLocalesTest.php).
 */
include_once dirname(__DIR__) . '/LanguageRegistry.php';

class HAXCMSPluginLocales
{
    /** The suffix of a language's files ("fr-CA" reads fr), or "" for English and anything unknown. */
    public static function localeCode($lang)
    {
        if (!is_string($lang) || $lang === '' || strlen($lang) > 35) {
            return '';
        }
        $found = HAXCMSLanguageRegistry::getLanguage($lang) ?: HAXCMSLanguageRegistry::getLanguage(preg_split('/[-_]/', $lang)[0]);
        $code = $found ? (string) ($found['locale'] ?? $found['code']) : '';
        return $code === 'en' ? '' : $code;
    }

    /** One plugin's words in a language: [key => text], [] when it has none. */
    public static function wordsOf($dir, $lang)
    {
        $code = self::localeCode($lang);
        if ($code === '' || !is_string($dir) || $dir === '') {
            return [];
        }
        foreach (['json', 'yaml', 'yml'] as $ext) {
            $file = "$dir/registries/locales/$code.$ext";
            if (!is_file($file)) {
                continue;
            }
            try {
                $words = $ext === 'json'
                    ? json_decode((string) file_get_contents($file), true, 8, JSON_THROW_ON_ERROR)
                    : \Symfony\Component\Yaml\Yaml::parseFile($file);
            } catch (\Throwable $e) {
                error_log("HAXcms plugins: $file is not a map of key to text");
                return [];
            }
            return is_array($words) && !array_is_list($words) ? $words : [];
        }
        return [];
    }

    /** Where a step of a key leads: a field, or in a list the item with that `property`, or the item at that number. */
    private static function step($node, $name)
    {
        if (!is_array($node)) {
            return null;
        }
        if (array_is_list($node)) {
            foreach ($node as $at => $item) {
                if (is_array($item) && ($item['property'] ?? null) === $name) {
                    return $at;
                }
            }
            return preg_match('/^\d{1,4}$/D', $name) && (int) $name < count($node) ? (int) $name : null;
        }
        return array_key_exists($name, $node) ? $name : null;
    }

    /** `$value` with every text that `$words` has under `$prefix`. */
    public static function localize($value, $prefix, array $words)
    {
        if (!is_array($value)) {
            return $value;
        }
        $start = "$prefix.";
        foreach ($words as $key => $text) {
            if (!is_string($text) || $text === '' || strpos((string) $key, $start) !== 0) {
                continue;
            }
            $node = &$value;
            foreach (explode('.', substr((string) $key, strlen($start))) as $name) {
                $at = self::step($node, $name);
                if ($at === null) {
                    unset($node);
                    continue 2;
                }
                $node = &$node[$at];
            }
            if (is_string($node)) {
                $node = $text;
            }
            unset($node);
        }
        return $value;
    }

    /** A plugin registry entry (spec/03) in a language. */
    public static function localizeEntry(array $entry, $dir, $lang)
    {
        $words = self::wordsOf($dir, $lang);
        if (!$words) {
            return $entry;
        }
        $out = self::localize($entry, 'plugin', $words);
        if (isset($entry['admin'])) {
            $out['admin'] = self::localize($entry['admin'], 'admin', $words);
        }
        return $out;
    }

    /** A settings form and its values (spec/13 section 7) in a language. */
    public static function localizeSettings(array $view, $dir, $lang)
    {
        $view['fields'] = self::localize($view['fields'] ?? [], 'settings', self::wordsOf($dir, $lang));
        return $view;
    }

    /** The contributions answer (spec/07) in a language; $plugins are the engine's. */
    public static function localizeContributions(array $data, array $plugins, $lang)
    {
        if (self::localeCode($lang) === '') {
            return $data;
        }
        $words = [];
        // providers are listed by title alone, so core never sees whose they are
        $titles = [];
        foreach ($plugins as $p) {
            $words[$p->id] = self::wordsOf($p->dir, $lang);
            if (!empty($p->manifest['title'])) {
                $titles[$p->manifest['title']] = self::localize($p->manifest, 'plugin', $words[$p->id])['title'];
            }
        }
        foreach ($data['contributions'] as $i => $c) {
            $data['contributions'][$i] = self::localize($c, 'dashboard.' . ($c['id'] ?? ''), $words[$c['plugin']] ?? []);
        }
        foreach ($data['choices'] as $name => $list) {
            foreach ($list as $i => $c) {
                $data['choices'][$name][$i] = self::localize($c, 'plugin', $words[$c['id']] ?? []);
            }
        }
        foreach ($data['contracts'] as $name => $contract) {
            foreach ($contract['providers'] as $i => $provider) {
                $data['contracts'][$name]['providers'][$i]['title'] = $titles[$provider['title']] ?? $provider['title'];
            }
        }
        foreach ($data['merlin'] as $i => $m) {
            $id = $m['option']['value']['machineName'] ?? '';
            if (is_string($id) && $id !== '') {
                $data['merlin'][$i] = self::localize($m, "merlin.$id", $words[$m['plugin']] ?? []);
            }
        }
        return $data;
    }
}
