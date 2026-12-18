<?php
/**
 * Kits carry site config (haxtheweb/issues#3465 Phase 4): a skeleton's
 * build.config holds the site-scope region and template records and the
 * active theme's settings document. Mirrors haxcms-nodejs
 * src/lib/kitConfig.js. Spec and conformance cases (KIT-*):
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#kits-carry-site-config
 *
 * Invariants:
 * - only site-scope records go into a Kit: a person's own templates (user
 *   scope), lineage and every private scope stay behind;
 * - a site made from a Kit gets the records through their jos.index storage
 *   and the theme settings through the theme's settings form, so everything
 *   is checked and sanitized exactly as a save through the routes would be;
 * - config is only ever read from a Kit the backend resolved itself, never
 *   from the request (createSite);
 * - a refused record or document is skipped and reported; the site is
 *   still made.
 */
include_once dirname(__FILE__) . '/EntityRegistry.php';
include_once dirname(__FILE__) . '/JosIndexStorage.php';
include_once dirname(__FILE__) . '/ThemeSettingsForm.php';

class KitConfig
{
    const TYPES = array('regions' => 'region', 'templates' => 'template');
    const MAX_RECORDS = 500;
    const PAGE_VISIBILITIES = array('page', 'pageAndChildren');

    private static function storageOf($site, $type, $context)
    {
        $registry = new EntityRegistry($site);
        return new JosIndexStorage($registry->getDefinition($type), array_merge(array('site' => $site), $context));
    }

    private static function fieldsOf($value)
    {
        if ($value instanceof stdClass) {
            return get_object_vars($value);
        }
        return is_array($value) && (count($value) === 0 || !array_is_list($value)) ? $value : null;
    }

    private static function activeThemeOf($site)
    {
        $theme = null;
        if (is_object($site) && isset($site->manifest->metadata->theme)) {
            $theme = $site->manifest->metadata->theme;
        } elseif (is_array($site) && isset($site['manifest']['metadata']['theme'])) {
            $theme = $site['manifest']['metadata']['theme'];
        }
        $theme = self::fieldsOf($theme);
        return is_array($theme) && isset($theme['element']) && is_string($theme['element']) ? $theme['element'] : '';
    }

    private static function pageIdsOf($site)
    {
        $items = array();
        if (is_object($site) && isset($site->manifest->items) && is_array($site->manifest->items)) {
            $items = $site->manifest->items;
        }
        $ids = array();
        foreach ($items as $item) {
            // outline items are JSONOutlineSchemaItem objects on a real site
            $id = is_object($item) && isset($item->id) ? $item->id : (is_array($item) && isset($item['id']) ? $item['id'] : null);
            if (is_string($id)) {
                $ids[$id] = true;
            }
        }
        return $ids;
    }

    /**
     * What saving a site as a Kit carries in build.config, or null
     *
     * @param mixed $site the site (HAXCMSSite)
     * @param array $context array('systemDirectory' => ...)
     */
    public static function collect($site, $context = array())
    {
        $config = array();
        foreach (self::TYPES as $key => $type) {
            $storage = self::storageOf($site, $type, $context);
            $records = array();
            foreach ($storage->readIndex('site') as $item) {
                $record = $storage->get($item['id'], array('scope' => 'site'));
                if ($record === null) {
                    continue;
                }
                $records[] = array(
                    'id' => $record['id'],
                    'title' => $record['title'],
                    'order' => $record['order'],
                    'metadata' => $record['metadata'],
                    'content' => $record['content'],
                );
            }
            if (count($records) > 0) {
                $config[$key] = $records;
            }
        }
        $element = self::activeThemeOf($site);
        if ($element !== '') {
            try {
                $doc = ThemeSettingsForm::storageFor($site, $context)->read($element);
                $fields = self::fieldsOf($doc);
                if (is_array($fields) && isset($fields['values'])) {
                    $values = self::fieldsOf($fields['values']);
                    if (is_array($values)) {
                        $config['themeSettings'] = array(
                            $element => array('values' => count($values) > 0 ? $values : new stdClass()),
                        );
                    }
                }
            } catch (Exception $e) {
                // a theme name storage does not take has no document
            }
        }
        return count($config) > 0 ? $config : null;
    }

    /**
     * A site zip carries its own theme's settings form as a site file and
     * says which file it is (themeSettings.<element>.form). Once createSite
     * has written that file, the new site's theme names it, so the values are
     * saved through it and it is there to change them. Only for the site's
     * own theme: a registry theme's form comes from its registry entry.
     *
     * @param mixed $site the new site (HAXCMSSite)
     * @param string $element the active theme
     * @param mixed $themes the theme registry
     * @param mixed $doc themeSettings.<element>
     */
    private static function nameOwnThemeForm($site, $element, $themes, $doc)
    {
        $themeList = self::fieldsOf($themes);
        $theme = isset($site->manifest->metadata->theme) ? $site->manifest->metadata->theme : null;
        if (
            !is_array($doc) || !isset($doc['form']) || !is_string($doc['form']) ||
            (is_array($themeList) && isset($themeList[$element]) && $themeList[$element] !== null) ||
            !is_object($theme) || !isset($theme->path) || !is_string($theme->path) ||
            strpos($theme->path, '@') === 0 ||
            (isset($theme->settings) && is_string($theme->settings) && $theme->settings !== '')
        ) {
            return;
        }
        $where = ThemeSettingsForm::formLocation(null, array(
            'path' => $theme->path,
            'settings' => $doc['form'],
        ));
        if ($where === null || strpos($where['file'], 'custom/') !== 0) {
            return;
        }
        $theme->settings = $where['file'];
        if (ThemeSettingsForm::loadForm($themes, $site, $element) === null) {
            // the file did not land (refused, or the zip did not have it)
            unset($theme->settings);
            return;
        }
        $site->manifest->save(false);
    }

    /**
     * Save a Kit's build.config into a new site; the warnings for what was
     * skipped
     *
     * @param mixed $site the new site (HAXCMSSite)
     * @param mixed $config the Kit's build.config
     * @param array $context array('systemDirectory' => ..., 'themes' => the theme registry)
     */
    public static function apply($site, $config, $context = array())
    {
        $warnings = array();
        $config = self::fieldsOf($config);
        if (!is_array($config)) {
            return $warnings;
        }
        $storageContext = array();
        if (isset($context['systemDirectory'])) {
            $storageContext['systemDirectory'] = $context['systemDirectory'];
        }
        $pages = self::pageIdsOf($site);
        foreach (self::TYPES as $key => $type) {
            $records = isset($config[$key]) && is_array($config[$key]) && array_is_list($config[$key]) ? $config[$key] : array();
            if (count($records) === 0) {
                continue;
            }
            $storage = self::storageOf($site, $type, $storageContext);
            foreach ($records as $i => $raw) {
                $record = self::fieldsOf($raw);
                $id = is_array($record) && isset($record['id']) && is_string($record['id']) ? $record['id'] : '';
                if ($i >= self::MAX_RECORDS) {
                    $warnings[] = array('type' => $type, 'id' => $id, 'reason' => 'too-many');
                    continue;
                }
                $metadata = is_array($record) && isset($record['metadata']) ? self::fieldsOf($record['metadata']) : null;
                if (
                    $type === 'region' &&
                    is_array($metadata) &&
                    isset($metadata['visibility']) &&
                    in_array($metadata['visibility'], self::PAGE_VISIBILITIES, true) &&
                    !(isset($metadata['page']) && is_string($metadata['page']) && isset($pages[$metadata['page']]))
                ) {
                    $warnings[] = array('type' => $type, 'id' => $id, 'reason' => 'page-not-in-site');
                    continue;
                }
                try {
                    if (!is_array($record) || $id === '') {
                        throw new JosIndexStorageException('invalid-document', 'not a record');
                    }
                    $storage->put(array(
                        'id' => $id,
                        'title' => isset($record['title']) ? $record['title'] : null,
                        'order' => isset($record['order']) ? $record['order'] : 0,
                        'metadata' => isset($record['metadata']) ? $record['metadata'] : null,
                        'content' => isset($record['content']) ? $record['content'] : '',
                    ), array('scope' => 'site'));
                } catch (JosIndexStorageException $e) {
                    $warnings[] = array('type' => $type, 'id' => $id, 'reason' => $e->errorCode);
                } catch (ConfigStorageException $e) {
                    $warnings[] = array('type' => $type, 'id' => $id, 'reason' => $e->errorCode);
                }
            }
        }
        $element = self::activeThemeOf($site);
        $settings = isset($config['themeSettings']) ? self::fieldsOf($config['themeSettings']) : null;
        if ($element !== '' && is_array($settings) && array_key_exists($element, $settings)) {
            $doc = self::fieldsOf($settings[$element]);
            $themes = isset($context['themes']) ? $context['themes'] : null;
            self::nameOwnThemeForm($site, $element, $themes, $doc);
            $form = ThemeSettingsForm::loadForm($themes, $site, $element);
            if ($form === null) {
                $warnings[] = array('type' => 'themeSettings', 'id' => $element, 'reason' => 'no-form');
            } else {
                try {
                    ThemeSettingsForm::save(
                        ThemeSettingsForm::storageFor($site, $storageContext),
                        $form,
                        is_array($doc) && isset($doc['values'])
                            // an empty object decoded as an array is still an object
                            ? ($doc['values'] === array() ? new stdClass() : $doc['values'])
                            : null
                    );
                } catch (ConfigStorageException $e) {
                    $warnings[] = array('type' => 'themeSettings', 'id' => $element, 'reason' => $e->errorCode);
                }
            }
        }
        return $warnings;
    }
}
