<?php
/**
 * The image and video lists each page keeps in site.json: metadata.images and
 * metadata.videos, the addresses as written, in page order
 * (haxtheweb/issues#3574).
 *
 * Invariants:
 * - The lists come from the page's stored HTML, never from what a client says
 *   is in it, so a page saved in the editor, an imported page and a rebuilt
 *   one list the same things. Media inside other blocks is listed too.
 * - A data: address is not listed: it is the file itself, not where it is.
 * - A page that has no media and no lists is left without lists.
 * Reports counts the same tags and attributes (insights-analyzer.js,
 * mediaIndex). Mirrors haxcms-nodejs src/lib/pageMedia.js.
 */
class PageMedia
{
    // tag => list, attribute that holds the address
    const MEDIA = array(
        'img' => array('images', 'src'),
        'a11y-gif-player' => array('images', 'src'),
        'media-image' => array('images', 'source'),
        'video-player' => array('videos', 'source'),
    );

    /** The media in a page's HTML: images => addresses, videos => addresses. */
    public static function extract($html)
    {
        $found = array('images' => array(), 'videos' => array());
        if (!is_string($html) || $html === '') {
            return $found;
        }
        $doc = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8"><div>' . $html . '</div>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        foreach ($doc->getElementsByTagName('*') as $element) {
            $tag = strtolower($element->nodeName);
            if (!isset(self::MEDIA[$tag])) {
                continue;
            }
            list($list, $attribute) = self::MEDIA[$tag];
            $address = trim($element->getAttribute($attribute));
            if ($address !== '' && stripos($address, 'data:') !== 0) {
                $found[$list][] = $address;
            }
        }
        return $found;
    }

    /**
     * Set a page's lists from its HTML.
     * @return bool whether either list changed
     */
    public static function rebuild($page, $html)
    {
        $changed = false;
        foreach (self::extract($html) as $list => $addresses) {
            $has = isset($page->metadata->{$list});
            if ((!$has && count($addresses) === 0) || ($has && $page->metadata->{$list} === $addresses)) {
                continue;
            }
            if (!isset($page->metadata) || !is_object($page->metadata)) {
                $page->metadata = new stdClass();
            }
            $page->metadata->{$list} = $addresses;
            $changed = true;
        }
        return $changed;
    }
}
