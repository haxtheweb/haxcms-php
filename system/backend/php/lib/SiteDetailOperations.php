<?php
include_once dirname(__FILE__) . '/SanitizeContent.php';
include_once dirname(__FILE__) . '/Licenses.php';
include_once dirname(__FILE__) . '/HAXCMSLineage.php';

/**
 * Single-field site operations: the site-level counterpart of the node
 * detail operations (updateItem setTitle / setDescription / setIcon).
 * One operation changes one value in site.json and nothing else, so a
 * theme or Merlin can change the site title in place without sending the
 * whole Details or SEO form. Kept the same as haxcms-nodejs
 * src/lib/siteDetailOperations.js.
 *
 * Invariants:
 * - only the named field (and metadata.site.updated) changes
 * - the site title is trimmed and can never be blank
 * - an empty description is allowed; an empty icon removes the icon
 * - the banner image (theme.variables.image) is tag-free and passes the
 *   shared URL allow-list (no script or data addresses); an empty value
 *   removes the banner and its alt text, and a value that does not pass is
 *   refused, not stored as empty
 * - banner alt text is plain text; it can be empty (a decorative banner)
 * - the author's name (metadata.author.name) is plain text and the author's
 *   image (metadata.author.image) passes the same URL allow-list as the
 *   banner; an empty value removes either, and an image that does not pass
 *   is refused. Both belong to the author settings, so a site whose platform
 *   turns those off (authorManifest: false) refuses them
 * - the logo (metadata.site.logo) is tag-free, passes the URL allow-list and
 *   is never a path that leaves the site (no `..` segment, not absolute):
 *   it is read from disk to size the site's icons. An empty value removes
 *   it. It belongs to the SEO settings (seoManifest)
 * - the license (manifest.license) is a code on the license list
 *   (Licenses.php, HAXCMSLicenses); anything else, empty included, is refused
 * - attribution (metadata.site.settings.attribution) is true or false, an
 *   author setting; turning it off is refused (409) while the site holds a
 *   lineage (HAXCMSLineage.php)
 * - the author's email is a plain address, and the author's two social
 *   links pass the URL allow-list; an empty value removes either. Author
 *   settings, like the name and image
 * - the logo and license appear in the generated files, so changing either
 *   rebuilds them, as the SEO settings save does
 */
class SiteDetailOperations
{
    const OPERATIONS = array(
        'setTitle',
        'setDescription',
        'setIcon',
        'setImage',
        'setImageAlt',
        'setAuthorName',
        'setAuthorImage',
        'setLogo',
        'setLicense',
        'setAuthorEmail',
        'setAuthorSocialLink',
        'setAuthorSocialLink2',
        'setAttribution',
    );

    // operations whose value appears in the generated files
    const REBUILDS_MANAGED_FILES = array('setLogo', 'setLicense');

    const EMAIL = '/^[^\\s@<>"\']+@[^\\s@<>"\']+\\.[^\\s@<>"\']+$/';

    // operations that change a settings form a platform can turn off
    const OPERATION_CAPABILITIES = array(
        'setAuthorName' => 'authorManifest',
        'setAuthorImage' => 'authorManifest',
        'setLicense' => 'authorManifest',
        'setAuthorEmail' => 'authorManifest',
        'setAuthorSocialLink' => 'authorManifest',
        'setAuthorSocialLink2' => 'authorManifest',
        'setAttribution' => 'authorManifest',
        'setLogo' => 'seoManifest',
    );

    const CAPABILITY_REFUSED = array(
        'authorManifest' => 'Author settings are disabled for this site',
        'seoManifest' => 'SEO settings are disabled for this site',
    );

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
        if (!in_array($operation, self::OPERATIONS, true)) {
            return self::failed(400, 'Unsupported site operation "' . $operation . '"');
        }
        if (
            isset(self::OPERATION_CAPABILITIES[$operation]) &&
            !self::platformAllows($site, self::OPERATION_CAPABILITIES[$operation])
        ) {
            return self::failed(403, self::CAPABILITY_REFUSED[self::OPERATION_CAPABILITIES[$operation]]);
        }
        switch ($operation) {
            case 'setTitle':
                $title = isset($details['title']) && is_string($details['title'])
                    ? trim(strip_tags($details['title']))
                    : '';
                if ($title === '' || strtolower($title) === 'null') {
                    return self::failed(400, 'A site title is required');
                }
                $site->manifest->title = $title;
                break;
            case 'setDescription':
                if (!array_key_exists('description', $details) || !is_string($details['description'])) {
                    return self::failed(400, 'description is required for setDescription');
                }
                $site->manifest->description = trim(strip_tags($details['description']));
                break;
            case 'setIcon':
                if (!array_key_exists('icon', $details)) {
                    return self::failed(400, 'icon is required for setIcon');
                }
                $variables = self::themeVariables($site);
                if ($details['icon'] !== '' && $details['icon'] !== null) {
                    // the same rule as the appearance settings icon: saving it again
                    // never encodes an & twice
                    $variables->icon = SanitizeContent::sanitizeSettingText($details['icon']);
                } else {
                    unset($variables->icon);
                }
                break;
            case 'setImage':
                if (
                    !array_key_exists('image', $details) ||
                    ($details['image'] !== null && !is_string($details['image']))
                ) {
                    return self::failed(400, 'image is required for setImage');
                }
                $variables = self::themeVariables($site);
                $raw = $details['image'] === null ? '' : trim($details['image']);
                if ($raw === '') {
                    unset($variables->image);
                    unset($variables->imageAlt);
                    break;
                }
                // strip_tags then the shared URL allow-list, the same steps as
                // haxcms-nodejs (the two full saves filter differently; this does not)
                $image = SanitizeContent::sanitizeURLValue(trim(strip_tags($raw)), '');
                if ($image === '') {
                    return self::failed(400, 'image must be a file path or web address');
                }
                $variables->image = $image;
                break;
            case 'setImageAlt':
                if (!array_key_exists('imageAlt', $details) || !is_string($details['imageAlt'])) {
                    return self::failed(400, 'imageAlt is required for setImageAlt');
                }
                $variables = self::themeVariables($site);
                // plain text like setDescription: tags stripped, not entity-encoded
                // (the theme escapes it when it draws the alt attribute)
                $variables->imageAlt = trim(strip_tags($details['imageAlt']));
                break;
            case 'setAuthorName':
                if (
                    !array_key_exists('authorName', $details) ||
                    ($details['authorName'] !== null && !is_string($details['authorName']))
                ) {
                    return self::failed(400, 'authorName is required for setAuthorName');
                }
                $author = self::author($site);
                $name = $details['authorName'] === null ? '' : trim(strip_tags($details['authorName']));
                if ($name === '') {
                    unset($author->name);
                } else {
                    $author->name = $name;
                }
                break;
            case 'setAuthorImage':
                if (
                    !array_key_exists('authorImage', $details) ||
                    ($details['authorImage'] !== null && !is_string($details['authorImage']))
                ) {
                    return self::failed(400, 'authorImage is required for setAuthorImage');
                }
                $author = self::author($site);
                $raw = $details['authorImage'] === null ? '' : trim($details['authorImage']);
                if ($raw === '') {
                    unset($author->image);
                    break;
                }
                $image = SanitizeContent::sanitizeURLValue(trim(strip_tags($raw)), '');
                if ($image === '') {
                    return self::failed(400, 'authorImage must be a file path or web address');
                }
                $author->image = $image;
                break;
            case 'setLogo':
                $raw = self::optionalString($details, 'logo');
                if (is_array($raw)) {
                    return $raw;
                }
                $siteMeta = self::siteMetadata($site);
                if ($raw === '') {
                    unset($siteMeta->logo);
                    break;
                }
                $logo = SanitizeContent::sanitizeURLValue(trim(strip_tags($raw)), '');
                // the logo is read from disk to size the site's icons: it
                // never names a path outside the site
                if ($logo === '' || SanitizeContent::isUnsafeRelativePath($logo)) {
                    return self::failed(400, 'logo must be a file in the site or a web address');
                }
                $siteMeta->logo = $logo;
                break;
            case 'setLicense':
                $code = HAXCMSLicenses::normalize(
                    array_key_exists('license', $details) && is_string($details['license'])
                        ? strip_tags($details['license'])
                        : ''
                );
                if (!$code) {
                    return self::failed(400, 'license must be a license on the list');
                }
                $site->manifest->license = $code;
                break;
            case 'setAttribution':
                // opt in to attribution (haxtheweb/issues#2743); it stays on
                // while the site holds a lineage, so credit that came with a
                // remix can't be switched off
                if (!array_key_exists('attribution', $details) || !is_bool($details['attribution'])) {
                    return self::failed(400, 'attribution must be true or false');
                }
                if (!$details['attribution'] && HAXCMSLineage::attributionRequired($site)) {
                    return self::failed(409, 'This site credits work it was remixed from, so attribution stays on');
                }
                if (!isset($site->manifest->metadata->site) || !is_object($site->manifest->metadata->site)) {
                    $site->manifest->metadata->site = new stdClass();
                }
                if (!isset($site->manifest->metadata->site->settings) || !is_object($site->manifest->metadata->site->settings)) {
                    $site->manifest->metadata->site->settings = new stdClass();
                }
                $site->manifest->metadata->site->settings->attribution = $details['attribution'];
                break;
            case 'setAuthorEmail':
                $raw = self::optionalString($details, 'authorEmail');
                if (is_array($raw)) {
                    return $raw;
                }
                $author = self::author($site);
                $email = trim(strip_tags($raw));
                if ($email === '') {
                    unset($author->email);
                    break;
                }
                if (strlen($email) > 254 || !preg_match(self::EMAIL, $email)) {
                    return self::failed(400, 'authorEmail must be an email address');
                }
                $author->email = $email;
                break;
            case 'setAuthorSocialLink':
            case 'setAuthorSocialLink2':
                $key = $operation === 'setAuthorSocialLink' ? 'socialLink' : 'socialLink2';
                $field = $operation === 'setAuthorSocialLink' ? 'authorSocialLink' : 'authorSocialLink2';
                $raw = self::optionalString($details, $field);
                if (is_array($raw)) {
                    return $raw;
                }
                $author = self::author($site);
                if ($raw === '') {
                    unset($author->{$key});
                    break;
                }
                $link = SanitizeContent::sanitizeURLValue(trim(strip_tags($raw)), '');
                if ($link === '') {
                    return self::failed(400, $field . ' must be a web address');
                }
                $author->{$key} = $link;
                break;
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

    private static function themeVariables($site)
    {
        if (!isset($site->manifest->metadata->theme) || !is_object($site->manifest->metadata->theme)) {
            $site->manifest->metadata->theme = new stdClass();
        }
        if (
            !isset($site->manifest->metadata->theme->variables) ||
            !is_object($site->manifest->metadata->theme->variables)
        ) {
            $site->manifest->metadata->theme->variables = new stdClass();
        }
        return $site->manifest->metadata->theme->variables;
    }

    /**
     * The operation's value: a string, or null / "" to remove it. Anything
     * else (or no value at all) is refused: a __failed array is returned.
     */
    private static function optionalString($details, $key)
    {
        if (!array_key_exists($key, $details)) {
            return self::failed(400, $key . ' is required');
        }
        if ($details[$key] === null) {
            return '';
        }
        if (!is_string($details[$key])) {
            return self::failed(400, $key . ' must be text');
        }
        return trim($details[$key]);
    }

    private static function siteMetadata($site)
    {
        if (!isset($site->manifest->metadata->site) || !is_object($site->manifest->metadata->site)) {
            $site->manifest->metadata->site = new stdClass();
        }
        return $site->manifest->metadata->site;
    }

    private static function author($site)
    {
        if (!isset($site->manifest->metadata->author) || !is_object($site->manifest->metadata->author)) {
            $site->manifest->metadata->author = new stdClass();
        }
        return $site->manifest->metadata->author;
    }

    /**
     * The platform check of Operations::platformAllows for a capability with
     * no aliases: platform.features first, then the legacy flags on platform
     * (haxcms-nodejs src/lib/platformFeatures.js)
     */
    private static function platformAllows($site, $capability)
    {
        if (
            !isset($site->manifest->metadata->platform) ||
            (!is_object($site->manifest->metadata->platform) && !is_array($site->manifest->metadata->platform))
        ) {
            return true;
        }
        $platform = (array) $site->manifest->metadata->platform;
        $sources = array();
        if (isset($platform['features']) && (is_object($platform['features']) || is_array($platform['features']))) {
            $sources[] = (array) $platform['features'];
        }
        $sources[] = $platform;
        foreach ($sources as $source) {
            if (array_key_exists($capability, $source) && is_bool($source[$capability])) {
                return $source[$capability] !== false;
            }
        }
        return true;
    }

    private static function failed($status, $message)
    {
        return array('__failed' => array('status' => $status, 'message' => $message));
    }
}
