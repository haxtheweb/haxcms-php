<?php
/**
 * End the response while this process goes on, so nobody waits for what runs
 * after it: mail plugins send, and scheduled jobs.
 *
 * PHP-FPM and LiteSpeed have a call for it. Elsewhere (PHP inside Apache) the
 * browser is told how long the answer is, so it does not wait for the
 * connection to close; an answer that has already started, or is compressed,
 * ends when this process does. For shutdown functions only.
 */
class HAXCMSAnswerFirst
{
    private static $done = false;

    /** Whether this server can finish any answer first. */
    public static function always()
    {
        return function_exists('fastcgi_finish_request') || function_exists('litespeed_finish_request');
    }

    /** Whether the answer has been finished, or can be. */
    public static function possible()
    {
        if (self::$done || self::always()) {
            return true;
        }
        return PHP_SAPI !== 'cli' && !headers_sent() && ob_get_level() === 1 && !ini_get('zlib.output_compression');
    }

    public static function finish()
    {
        if (self::$done || !self::possible()) {
            return;
        }
        self::$done = true;
        // the browser leaving does not end what comes next
        ignore_user_abort(true);
        foreach (array('fastcgi_finish_request', 'litespeed_finish_request') as $finish) {
            if (function_exists($finish)) {
                $finish();
                return;
            }
        }
        header('Content-Length: ' . ob_get_length());
        header('Connection: close');
        ob_end_flush();
        flush();
    }
}
