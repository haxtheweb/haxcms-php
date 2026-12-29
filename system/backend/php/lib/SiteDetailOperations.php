<?php
include_once dirname(__FILE__) . '/HAXCMSSiteSettings.php';
include_once dirname(__FILE__) . '/HAXCMSLineage.php';

/**
 * Single-field site operations: the site-level counterpart of the node
 * detail operations (updateItem setTitle / setDescription / setIcon).
 * One operation changes one value in site.json and nothing else, so a
 * theme or Merlin can change the site title in place without sending the
 * whole Details or SEO form. Kept the same as haxcms-nodejs
 * src/lib/siteDetailOperations.js.
 *
 * The rule each value follows is the shared one (HAXCMSSiteSettings.php), the same
 * as the settings screens and /x/api/v1/site/settings.
 *
 * Invariants:
 * - only the named field (and metadata.site.updated) changes
 * - removing the banner image removes its alt text; the alt text alone can
 *   be empty (a decorative banner)
 * - the title, description, logo and license appear in the generated files
 *   (manifest.json names the site by its title), so changing any of them
 *   rebuilds those files, as the SEO settings save does
 *   (haxtheweb/issues#3593 T6)
 */
class SiteDetailOperations
{
    // operation => the site setting it changes, and whether null removes it
    const OPERATIONS = array(
        'setTitle' => array('title', false),
        'setDescription' => array('description', false),
        'setIcon' => array('icon', true),
        'setImage' => array('image', true),
        'setImageAlt' => array('imageAlt', false),
        'setAuthorName' => array('authorName', true),
        'setAuthorImage' => array('authorImage', true),
        'setLogo' => array('logo', true),
        'setLicense' => array('license', false),
        'setAuthorEmail' => array('authorEmail', true),
        'setAuthorSocialLink' => array('authorSocialLink', true),
        'setAuthorSocialLink2' => array('authorSocialLink2', true),
        'setAttribution' => array('attribution', false),
    );

    // operations whose value appears in the generated files
    const REBUILDS_MANAGED_FILES = array('setTitle', 'setDescription', 'setLogo', 'setLicense');

    /**
     * @param callable|null $beforeSave called with the changed site before
     *               anything is written; what HAXCMSPluginSystem::siteSave
     *               returns. A veto refuses the change.
     * @return array array('status' => 200, 'data' => summary) or
     *               array('__failed' => array('status' => int, 'message' => string))
     */
    public static function apply($site, $details, $beforeSave = null)
    {
        if (!$site || !isset($site->manifest) || !isset($site->manifest->metadata)) {
            return self::failed(404, 'Unable to resolve site context');
        }
        if (!is_array($details)) {
            $details = array();
        }
        $operation = isset($details['operation']) && is_string($details['operation'])
            ? trim($details['operation'])
            : '';
        if (!isset(self::OPERATIONS[$operation])) {
            return self::failed(400, 'Unsupported site operation "' . $operation . '"');
        }
        list($setting, $blank) = self::OPERATIONS[$operation];
        $has = array_key_exists($setting, $details);
        $value = $has ? $details[$setting] : null;
        if (in_array($setting, array('title', 'license'), true)) {
            $value = is_string($value) ? $value : '';
        } elseif ($setting !== 'attribution') {
            if (!$has || ($value === null && !$blank)) {
                return self::failed(400, $setting . ' is required for ' . $operation);
            }
            if ($value !== null && !is_string($value)) {
                return self::failed(400, $setting . ' must be text');
            }
        }
        try {
            HAXCMSSiteSettings::applySettings($site, array($setting => $value), array($setting));
        } catch (HAXCMSSiteSettingsException $e) {
            return $e->failure();
        }
        // the alt text describes the banner, so it goes with it; an empty
        // description or alt text is a value, not a missing one
        if ($operation === 'setImage' && !isset($site->manifest->metadata->theme->variables->image)) {
            unset($site->manifest->metadata->theme->variables->imageAlt);
        }
        if ($operation === 'setDescription' && !isset($site->manifest->description)) {
            $site->manifest->description = '';
        }
        if ($operation === 'setImageAlt' && !isset($site->manifest->metadata->theme->variables->imageAlt)) {
            $site->manifest->metadata->theme->variables->imageAlt = '';
        }
        if (!isset($site->manifest->metadata->site) || !is_object($site->manifest->metadata->site)) {
            $site->manifest->metadata->site = new stdClass();
        }
        $site->manifest->metadata->site->updated = time();
        $pluginSave = is_callable($beforeSave) ? call_user_func($beforeSave, $site) : null;
        if (!empty($pluginSave['veto'])) {
            return HAXCMSPluginSystem::vetoFailure($pluginSave['veto']);
        }
        $site->manifest->save(false);
        if (!empty($pluginSave['state'])) {
            HAXCMSPluginSystem::saved($site, $pluginSave['state']);
        }
        if (in_array($operation, self::REBUILDS_MANAGED_FILES, true)) {
            $site->rebuildManagedFiles();
        }
        $site->updateAlternateFormats();
        $site->gitCommit('Site operation: ' . $operation);
        return array(
            'status' => 200,
            'data' => array_merge(array('operation' => $operation), self::summary($site)),
        );
    }

    public static function summary($site)
    {
        $variables = null;
        if (
            isset($site->manifest->metadata->theme) &&
            is_object($site->manifest->metadata->theme) &&
            isset($site->manifest->metadata->theme->variables) &&
            is_object($site->manifest->metadata->theme->variables)
        ) {
            $variables = $site->manifest->metadata->theme->variables;
        }
        $variable = function ($key) use ($variables) {
            return $variables && isset($variables->{$key}) ? (string) $variables->{$key} : '';
        };
        $author = isset($site->manifest->metadata->author) && is_object($site->manifest->metadata->author)
            ? $site->manifest->metadata->author
            : null;
        $authorValue = function ($key) use ($author) {
            return $author && isset($author->{$key}) ? (string) $author->{$key} : '';
        };
        return array(
            'title' => isset($site->manifest->title) ? (string) $site->manifest->title : '',
            'description' => isset($site->manifest->description) ? (string) $site->manifest->description : '',
            'icon' => $variable('icon'),
            'image' => $variable('image'),
            'imageAlt' => $variable('imageAlt'),
            'logo' => isset($site->manifest->metadata->site) && is_object($site->manifest->metadata->site) && isset($site->manifest->metadata->site->logo)
                ? (string) $site->manifest->metadata->site->logo
                : '',
            'license' => isset($site->manifest->license) ? (string) $site->manifest->license : '',
            'attribution' => HAXCMSLineage::attributionOn($site),
            'authorName' => $authorValue('name'),
            'authorImage' => $authorValue('image'),
            'authorEmail' => $authorValue('email'),
            'authorSocialLink' => $authorValue('socialLink'),
            'authorSocialLink2' => $authorValue('socialLink2'),
            'updated' => isset($site->manifest->metadata->site->updated) ? $site->manifest->metadata->site->updated : null,
        );
    }

    private static function failed($status, $message)
    {
        return array('__failed' => array('status' => $status, 'message' => $message));
    }
}
