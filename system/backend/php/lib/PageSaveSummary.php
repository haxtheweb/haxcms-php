<?php
/**
 * The summary a page content save (saveNode) commits with. A save carries
 * the page body and the page-break's details together, so the summary says
 * which of them changed: "Page content updated", "Page details updated" or
 * "Page content and details updated", followed by ": <title> (<id>)" (the
 * id stays: the hax CLI reads it). A save that changes neither reads as a
 * content save. The commit's op code is not affected. Same rule as
 * src/lib/pageSaveSummary.js in haxcms-nodejs.
 */
class PageSaveSummary
{
    /**
     * A comparable snapshot of a page's details: the ones a content save can
     * set from its page-break. The description counts only when the save
     * sends one: otherwise it is made from the body, so it follows the
     * content and is not a details change.
     */
    public static function detailsSnapshot($page, $withDescription)
    {
        $metadata = (isset($page->metadata) && is_object($page->metadata)) ? $page->metadata : new stdClass();
        $read = function ($key) use ($metadata) {
            return isset($metadata->{$key}) ? $metadata->{$key} : null;
        };
        $theme = $read('theme');
        $themeKey = '';
        if (is_object($theme) && isset($theme->key)) {
            $themeKey = $theme->key;
        } elseif (is_array($theme) && isset($theme['key'])) {
            $themeKey = $theme['key'];
        }
        $values = array(
            isset($page->title) ? $page->title : null,
            isset($page->slug) ? $page->slug : null,
            // published unless it says otherwise
            $read('published') !== false,
            $read('hideInMenu'),
            $read('locked'),
            $read('hideTitle'),
            $read('overridePathauto'),
            $read('pageType'),
            $read('tags'),
            $read('icon'),
            $read('image'),
            $read('accentColor'),
            $read('relatedItems'),
            $read('linkUrl'),
            $read('linkTarget'),
            $themeKey,
        );
        if ($withDescription) {
            $values[] = isset($page->description) ? (string) $page->description : '';
        }
        // false, missing and empty all mean "not set"
        foreach ($values as $i => $value) {
            if ($value === null || $value === false || (is_array($value) && count($value) === 0)) {
                $values[$i] = '';
            }
        }
        return json_encode($values, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function summary($page, $detailsBefore, $detailsAfter, $contentChanged)
    {
        $detailsChanged = $detailsBefore !== $detailsAfter;
        $what = 'Page content updated';
        if ($detailsChanged && $contentChanged) {
            $what = 'Page content and details updated';
        } elseif ($detailsChanged) {
            $what = 'Page details updated';
        }
        return $what . ': ' . $page->title . ' (' . $page->id . ')';
    }
}
