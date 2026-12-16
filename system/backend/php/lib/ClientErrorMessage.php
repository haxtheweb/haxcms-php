<?php
/**
 * Security (Route policy): exception text that is safe to send to an API client.
 *
 * Library errors (PhpWord, Dompdf, pdfparser, ZipArchive, curl) often carry
 * absolute server paths, temp folders and several lines of internals. A route
 * never puts $e->getMessage() straight into a response: it sends
 * HAXCMSClientErrorMessage::detail($e), which keeps the first line, replaces
 * filesystem paths with "[path]" and cuts the text at 200 characters.
 *
 * Same rule and same output as haxcms-nodejs src/lib/clientErrorMessage.js
 * (clientSafeErrorDetail).
 */
final class HAXCMSClientErrorMessage
{
    const DETAIL_MAX_LENGTH = 200;
    const DEFAULT_DETAIL = 'Unexpected error';

    /**
     * @param \Throwable|string|null $error
     * @param string $fallback sent when there is no usable message
     * @return string
     */
    public static function detail($error, $fallback = self::DEFAULT_DETAIL)
    {
        $message = '';
        if ($error instanceof \Throwable) {
            $message = (string) $error->getMessage();
        } elseif (is_string($error)) {
            $message = $error;
        }
        $lines = preg_split('/\r?\n/', $message);
        $message = trim(is_array($lines) && isset($lines[0]) ? $lines[0] : '');
        if ($message === '') {
            return $fallback;
        }
        // file:// URLs, absolute POSIX paths (after the start, whitespace, a
        // quote, paren, = or ,) and Windows drive paths
        $scrubbed = preg_replace('/file:\/\/[^\s\'"(),]+/i', '[path]', $message);
        $scrubbed = preg_replace('/(^|[\s\'"(=,])\/(?!\/)[^\s\'"(),]+/', '$1[path]', (string) $scrubbed);
        $scrubbed = preg_replace('/(^|[\s\'"(=,])[A-Za-z]:\\\\[^\s\'"(),]*/', '$1[path]', (string) $scrubbed);
        if (!is_string($scrubbed)) {
            return $fallback;
        }
        $length = function_exists('mb_strlen') ? mb_strlen($scrubbed, 'UTF-8') : strlen($scrubbed);
        if ($length > self::DETAIL_MAX_LENGTH) {
            $scrubbed = (function_exists('mb_substr')
                ? mb_substr($scrubbed, 0, self::DETAIL_MAX_LENGTH, 'UTF-8')
                : substr($scrubbed, 0, self::DETAIL_MAX_LENGTH)) . '…';
        }
        return $scrubbed;
    }
}
