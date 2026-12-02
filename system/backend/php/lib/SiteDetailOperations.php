<?php
include_once dirname(__FILE__) . '/SanitizeContent.php';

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
    );

    // operations that change a settings form a platform can turn off
    const OPERATION_CAPABILITIES = array(
        'setAuthorName' => 'authorManifest',
        'setAuthorImage' => 'authorManifest',
    );

    /**
     * @return array array('status' => 200, 'data' => summary) or
     *               array('__failed' => array('status' => int, 'message' => string))
     */
    public static function apply($site, $details)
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
            return self::failed(403, 'Author settings are disabled for this site');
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
                    $variables->icon = SanitizeContent::sanitizeMetadataValue((string) $details['icon']);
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
        }
        if (!isset($site->manifest->metadata->site) || !is_object($site->manifest->metadata->site)) {
            $site->manifest->metadata->site = new stdClass();
        }
        $site->manifest->metadata->site->updated = time();
        $site->manifest->save(false);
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
            'authorName' => $authorValue('name'),
            'authorImage' => $authorValue('image'),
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
