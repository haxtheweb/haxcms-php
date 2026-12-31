<?php
/**
 * Which way up a JPEG is meant to be shown.
 *
 * Phones store a portrait photo lying on its side and say in its EXIF data how
 * to turn it. GD ignores that and drops the EXIF data when it saves, so a photo
 * must be turned upright before GD writes it again. haxcms-nodejs gets the same
 * from sharp's autoOrient().
 *
 * Reads the bytes itself: PHP's exif extension is optional (the official Docker
 * images leave it out).
 */
final class ImageOrientation
{
    /** EXIF data sits near the start of the file, in segments of up to 64 KB */
    private const HEAD_BYTES = 262144;

    /** the EXIF orientation of the JPEG at $path, 1 to 8; 1 when it has none */
    public static function ofFile($path)
    {
        $head = @file_get_contents($path, false, null, 0, self::HEAD_BYTES);
        return is_string($head) ? self::ofBytes($head) : 1;
    }

    /** the EXIF orientation in a JPEG's bytes, 1 to 8; 1 when it has none */
    public static function ofBytes($bytes)
    {
        foreach (self::segments($bytes) as list($marker, $data)) {
            if ($marker === 0xe1 && strncmp($data, "Exif\0\0", 6) === 0) {
                return self::ofTiff(substr($data, 6));
            }
        }
        return 1;
    }

    /** whether a JPEG carries EXIF, XMP or IPTC data (where a photo's location is kept) */
    public static function hasMetadata($path)
    {
        $head = @file_get_contents($path, false, null, 0, self::HEAD_BYTES);
        foreach (self::segments(is_string($head) ? $head : '') as list($marker)) {
            if ($marker === 0xe1 || $marker === 0xed) {
                return true;
            }
        }
        return false;
    }

    /** $image turned the way $orientation says it is shown */
    public static function upright($image, $orientation)
    {
        // GD turns counter-clockwise
        $turns = array(3 => 180, 4 => 180, 5 => 270, 6 => 270, 7 => 90, 8 => 90);
        if (isset($turns[$orientation])) {
            $turned = imagerotate($image, $turns[$orientation], 0);
            if ($turned === false) {
                return $image;
            }
            $image = $turned;
        }
        if (in_array($orientation, array(2, 4, 5, 7), true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        return $image;
    }

    /** the segments before a JPEG's picture data, as array(marker, data) */
    private static function segments($bytes)
    {
        $found = array();
        if (strncmp($bytes, "\xff\xd8", 2) !== 0) {
            return $found;
        }
        $length = strlen($bytes);
        $at = 2;
        while ($at + 4 <= $length && $bytes[$at] === "\xff") {
            $marker = ord($bytes[$at + 1]);
            if ($marker === 0xff) {
                // padding
                $at++;
                continue;
            }
            $size = (ord($bytes[$at + 2]) << 8) | ord($bytes[$at + 3]);
            // 0xda starts the picture itself
            if ($marker === 0xda || $size < 2) {
                break;
            }
            $found[] = array($marker, substr($bytes, $at + 4, $size - 2));
            $at += 2 + $size;
        }
        return $found;
    }

    /** the orientation tag (0x0112) of the first directory in TIFF data */
    private static function ofTiff($tiff)
    {
        $order = substr($tiff, 0, 2);
        if (strlen($tiff) < 14 || ($order !== 'II' && $order !== 'MM')) {
            return 1;
        }
        $short = $order === 'II' ? 'v' : 'n';
        $long = $order === 'II' ? 'V' : 'N';
        $at = unpack($long, $tiff, 4)[1];
        if ($at + 2 > strlen($tiff)) {
            return 1;
        }
        $entries = unpack($short, $tiff, $at)[1];
        for ($i = 0, $at += 2; $i < $entries && $at + 12 <= strlen($tiff); $i++, $at += 12) {
            if (unpack($short, $tiff, $at)[1] === 0x0112) {
                $value = unpack($short, $tiff, $at + 8)[1];
                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }
        return 1;
    }
}
