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
 */
class SiteDetailOperations
{
    const OPERATIONS = array('setTitle', 'setDescription', 'setIcon');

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
        $icon = '';
        if (
            isset($site->manifest->metadata->theme) &&
            is_object($site->manifest->metadata->theme) &&
            isset($site->manifest->metadata->theme->variables) &&
            is_object($site->manifest->metadata->theme->variables) &&
            isset($site->manifest->metadata->theme->variables->icon)
        ) {
            $icon = (string) $site->manifest->metadata->theme->variables->icon;
        }
        return array(
            'title' => isset($site->manifest->title) ? (string) $site->manifest->title : '',
            'description' => isset($site->manifest->description) ? (string) $site->manifest->description : '',
            'icon' => $icon,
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

    private static function failed($status, $message)
    {
        return array('__failed' => array('status' => $status, 'message' => $message));
    }
}
