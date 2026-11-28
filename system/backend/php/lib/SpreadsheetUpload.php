<?php
include_once dirname(__FILE__) . '/BoundedZip.php';

/**
 * Security (SEC-UPLOAD, SEC-DOS): an uploaded spreadsheet is read only by the
 * reader its extension names (xlsx, xls, ods), and only when its bytes start
 * the way that format does. PhpSpreadsheet's IOFactory::load() otherwise
 * guesses the format from the content and would hand HTML, CSV, SYLK or XML
 * Spreadsheet uploads to readers this route never meant to offer, and a
 * non-zip upload would skip the zip limits. The zip formats are measured by
 * BoundedZip before any reader opens them. Same rule as haxcms-nodejs
 * lib/spreadsheetUpload.js.
 */
class HAXCMSSpreadsheetUpload
{
    const READERS = array(
        'xlsx' => 'Xlsx',
        'xls' => 'Xls',
        'ods' => 'Ods',
    );
    // OLE2 compound document header (legacy .xls)
    const OLE_SIGNATURE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    /**
     * Lowercased extension of $filename when it is one of $allowed, else ''.
     */
    public static function extension($filename, $allowed = null)
    {
        $allowed = is_array($allowed) ? $allowed : array_keys(self::READERS);
        if (!is_string($filename) || preg_match('/\.([A-Za-z0-9]+)$/', $filename, $match) !== 1) {
            return '';
        }
        $ext = strtolower($match[1]);
        return (isset(self::READERS[$ext]) && in_array($ext, $allowed, true)) ? $ext : '';
    }

    /**
     * True when the file at $path starts like a $ext file.
     */
    public static function hasSignature($path, $ext)
    {
        if ($ext === 'xlsx' || $ext === 'ods') {
            return BoundedZip::hasZipSignature($path);
        }
        if ($ext === 'xls') {
            $handle = @fopen($path, 'rb');
            if ($handle === false) {
                return false;
            }
            $head = fread($handle, strlen(self::OLE_SIGNATURE));
            fclose($handle);
            return $head === self::OLE_SIGNATURE;
        }
        return false;
    }

    /**
     * Load the spreadsheet at $path with the reader for $ext. Throws a
     * RuntimeException with a message safe to show the uploader when the
     * content is not that format.
     */
    public static function load($path, $ext)
    {
        if (!isset(self::READERS[$ext])) {
            throw new \RuntimeException('Unsupported spreadsheet type');
        }
        if (!is_string($path) || $path === '' || !self::hasSignature($path, $ext)) {
            throw new \RuntimeException('Uploaded file is not a valid .' . $ext . ' file');
        }
        if ($ext === 'xlsx' || $ext === 'ods') {
            BoundedZip::assertWithinLimits($path, $ext);
        }
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReader(self::READERS[$ext]);
        return $reader->load($path);
    }
}
