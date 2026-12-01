<?php
include_once dirname(__FILE__) . '/ImageFraming.php';
include_once dirname(__FILE__) . '/SimpleImgVariants.php';

/**
 * The image files a page's content asks for: ddd-hero framings
 * (ImageFraming) and simple-img variants (SimpleImgVariants).
 *
 * Every write of page content makes them: saveNode, createNode, addPage
 * (items import, skeletons) and HAXCMSSite::rebuildPageImages. A page written
 * any other way would ask for files that are not there
 * (haxtheweb/issues#3439).
 *
 * Invariant: cutting is best effort. A photo that can't be cut, a cut that
 * throws, or a cut that runs out of time never fails the write that called
 * it; the element falls back to the original photo and a later write or
 * rebuild carries on. Files already there are kept, so calling this again is
 * cheap. Mirrors haxcms-nodejs src/lib/pageImageCuts.js.
 */
class PageImageCuts
{
    /**
     * Make the framing cuts and simple-img variants `$html` asks for, inside
     * `$siteDirectory`. Returns array('framings' => [...], 'variants' => [...]):
     * the locations written.
     */
    public static function cut($siteDirectory, $html)
    {
        $written = array('framings' => array(), 'variants' => array());
        if (!is_string($siteDirectory) || $siteDirectory === '' || !is_string($html) || $html === '') {
            return $written;
        }
        try {
            $written['framings'] = ImageFraming::cutFramings($siteDirectory, $html);
        } catch (\Throwable $e) {
            // never fail a write over a cut
        }
        try {
            $written['variants'] = SimpleImgVariants::cut($siteDirectory, $html);
        } catch (\Throwable $e) {
            // never fail a write over a variant
        }
        return $written;
    }

    /**
     * Cut for every page in the site, reading each page's stored content.
     * Covers pages written before createNode cut, and photos copied into
     * files/ by hand. Returns array('pages' => n, 'framings' => [...],
     * 'variants' => [...]).
     */
    public static function rebuild($siteDirectory, $items)
    {
        $result = array('pages' => 0, 'framings' => array(), 'variants' => array());
        if (!is_array($items)) {
            return $result;
        }
        foreach ($items as $item) {
            if (!is_object($item) || !isset($item->location) || !is_string($item->location)) {
                continue;
            }
            // Security (SEC-PATH): only a page file inside the site is read
            $file = ImageFraming::containedPath($siteDirectory, $item->location);
            if ($file === false || !is_file($file)) {
                continue;
            }
            $html = @file_get_contents($file);
            if ($html === false) {
                continue;
            }
            $result['pages']++;
            $written = self::cut($siteDirectory, $html);
            $result['framings'] = array_merge($result['framings'], $written['framings']);
            $result['variants'] = array_merge($result['variants'], $written['variants']);
        }
        return $result;
    }
}
