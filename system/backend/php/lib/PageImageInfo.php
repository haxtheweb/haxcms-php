<?php
include_once dirname(__FILE__) . '/ImageFraming.php';
include_once dirname(__FILE__) . '/SimpleImgVariants.php';

/**
 * What a theme needs to draw a page's own image (metadata.image) without
 * loading the original first: its size, and a smaller copy to show in lists
 * (haxtheweb/issues#3578). Kept beside it as
 *
 *   metadata.imageInfo = { image, width, height, small }
 *
 * - image: the metadata.image this describes. A reader uses the rest only
 *   while the two match, so an image changed by anything that doesn't write
 *   this (an older backend, a hand edit) is never drawn with another
 *   image's size.
 * - width, height: as the photo displays, EXIF orientation applied.
 * - small: a copy under files/haxcms-managed/simple-img/, at most
 *   WIDTH x HEIGHT. Only there when the file is.
 *
 * Every page save writes it (saveNode, details, restore, addPage), and so do
 * createSite once a Kit's or import's files are in, and rebuildPageImages.
 *
 * Invariants:
 * - Best effort: an image that can't be read or copied never fails the write
 *   that asked; the page keeps its image and has no imageInfo or no copy.
 * - Security (SEC-PATH): only a plain files/ image inside the site is read,
 *   through ImageFraming::containedPath. Nothing is fetched from another
 *   host.
 * - A copy is a jpeg, so an image that can be see-through never gets one.
 *
 * Mirrors haxcms-nodejs src/lib/pageImageInfo.js.
 */
class PageImageInfo
{
    // about two rows of a photo wall on a dense screen
    const WIDTH = 1600;
    const HEIGHT = 800;

    /** the simple-img values of a page image's small copy */
    private static function attributes($image)
    {
        return array(
            'src' => $image,
            'width' => self::WIDTH,
            'height' => self::HEIGHT,
            'fit' => 'inside',
            'format' => 'jpg',
            'quality' => 80,
        );
    }

    /** where a page image's small copy lives, or null when it can't have one */
    public static function small($image)
    {
        return SimpleImgVariants::variantUrl(self::attributes($image));
    }

    /**
     * Whether an image may have see-through parts, from its header: any gif,
     * a png with an alpha channel or a palette, a webp whose header says so.
     * Unreadable counts as yes.
     */
    public static function maybeTransparent($file, $ext)
    {
        if ($ext === 'jpg' || $ext === 'jpeg') {
            return false;
        }
        $head = @file_get_contents($file, false, null, 0, 32);
        if (!is_string($head) || strlen($head) < 32) {
            return true;
        }
        if ($ext === 'png') {
            // color type: 0 gray and 2 RGB have no alpha channel or palette
            $type = ord($head[25]);
            return $type !== 0 && $type !== 2;
        }
        if ($ext === 'webp') {
            $chunk = substr($head, 12, 4);
            if ($chunk === 'VP8 ') {
                return false;
            }
            if ($chunk === 'VP8L') {
                return (ord($head[24]) & 0x10) !== 0;
            }
            if ($chunk === 'VP8X') {
                return (ord($head[20]) & 0x10) !== 0;
            }
        }
        return true;
    }

    /** array(width, height) as the photo displays, or null */
    private static function size($file, $ext)
    {
        // the rules of ImageFraming::framingPhoto, but for its memory check:
        // measuring reads the header only, so a photo too big to copy here
        // still gets its size
        if (!is_file($file) || is_link($file) || filesize($file) > ImageFraming::MAX_BYTES) {
            return null;
        }
        if (ImageFraming::sniffImage($file) !== ($ext === 'jpeg' ? 'jpg' : $ext)) {
            return null;
        }
        $size = @getimagesize($file);
        if (!is_array($size) || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > ImageFraming::MAX_PIXELS) {
            return null;
        }
        list($width, $height) = $size;
        // a turned photo swaps sides once its orientation is applied
        if (($ext === 'jpg' || $ext === 'jpeg') && function_exists('exif_read_data')) {
            $exif = @exif_read_data($file);
            if (is_array($exif) && isset($exif['Orientation']) && (int) $exif['Orientation'] >= 5) {
                return array($height, $width);
            }
        }
        return array($width, $height);
    }

    /** the small copy's location once it is there, or '' */
    private static function makeSmall($siteDirectory, $image, $ext, $file, $options)
    {
        $location = self::small($image);
        $target = $location ? ImageFraming::containedPath($siteDirectory, $location) : false;
        if ($target === false || self::maybeTransparent($file, $ext)) {
            return '';
        }
        clearstatcache(true, $target);
        // a photo replaced under the same name gets a new copy
        if (is_file($target) && filemtime($file) > filemtime($target)) {
            @unlink($target);
        }
        if (!is_file($target)) {
            $a = self::attributes($image);
            // $image is a plain files/ path (SimpleImgVariants::source), so it
            // needs no escaping
            SimpleImgVariants::cut(
                $siteDirectory,
                '<simple-img src="' . $image . '" width="' . $a['width'] . '" height="' . $a['height'] .
                    '" fit="' . $a['fit'] . '" format="' . $a['format'] . '" quality="' . $a['quality'] . '"></simple-img>',
                $options
            );
            clearstatcache(true, $target);
        }
        // a copy that came out no lighter than the original isn't worth using
        return is_file($target) && filesize($target) < filesize($file) ? $location : '';
    }

    /**
     * Write metadata.imageInfo for metadata.image, or remove it when the page
     * has no image this can describe. $options['maxSeconds'] limits the
     * copying (0 records the size alone). Returns whether the metadata
     * changed.
     */
    public static function describe($siteDirectory, $metadata, $options = array())
    {
        if (!is_string($siteDirectory) || $siteDirectory === '' || !is_object($metadata)) {
            return false;
        }
        $before = isset($metadata->imageInfo) ? json_encode($metadata->imageInfo) : null;
        $info = null;
        try {
            $image = isset($metadata->image) ? $metadata->image : null;
            $source = SimpleImgVariants::source($image);
            $file = $source && $source['path'] === $image
                ? ImageFraming::containedPath($siteDirectory, $image)
                : false;
            $size = $file !== false ? self::size($file, $source['ext']) : null;
            if ($size) {
                $info = new stdClass();
                $info->image = $image;
                $info->width = $size[0];
                $info->height = $size[1];
                if ($size[0] > self::WIDTH || $size[1] > self::HEIGHT) {
                    $small = self::makeSmall($siteDirectory, $image, $source['ext'], $file, $options);
                    if ($small !== '') {
                        $info->small = $small;
                    }
                }
            }
        } catch (\Throwable $e) {
            // never fail a write over a picture; what was measured still holds
        }
        if ($info) {
            $metadata->imageInfo = $info;
        } else {
            unset($metadata->imageInfo);
        }
        return ($info ? json_encode($info) : null) !== $before;
    }

    /** describe() for one page of a site, after a change to the page */
    public static function describePage($site, $page)
    {
        if (is_object($page) && isset($page->metadata) && method_exists($site, 'pageImageCutsDirectory')) {
            self::describe($site->pageImageCutsDirectory(), $page->metadata);
        }
    }

    /**
     * describe() for every page in $items, spending at most $maxSeconds on
     * copies in all; a later save or rebuild makes the rest. Returns how many
     * pages changed.
     */
    public static function describeAll($siteDirectory, $items, $maxSeconds = SimpleImgVariants::MAX_SECONDS)
    {
        $changed = 0;
        $deadline = microtime(true) + $maxSeconds;
        foreach (is_array($items) ? $items : array() as $item) {
            if (is_object($item) && isset($item->metadata) && is_object($item->metadata)) {
                $left = max(0, $deadline - microtime(true));
                if (self::describe($siteDirectory, $item->metadata, array('maxSeconds' => $left))) {
                    $changed++;
                }
            }
        }
        return $changed;
    }
}
