<?php
/**
 * Run the scheduled jobs that are due, once, and end. For system cron
 * (haxtheweb/issues#3581), as the user the web server runs as:
 *
 *   *\/5 * * * * www-data php /path/to/haxcms/system/backend/php/scripts/run-schedules.php
 *
 * Without it, jobs run after page requests. Turn that off in _config/config.json
 * once cron runs them: "scheduler": { "automatic": false }
 *
 * Options:
 *   --json    print what ran
 *   --list    print every job and when it is next due
 *
 * Ends with 1 when a job failed.
 */
if (php_sapi_name() !== 'cli') {
    http_response_code(404);
    exit;
}
// read our options before HAXCMS's constructor rewrites $argv
$opts = getopt('', array('json', 'list'));
include_once dirname(__DIR__) . '/bootstrapHAX.php';
$haxcms = $GLOBALS['HAXCMS'];
if (empty($haxcms->configDirectory) || !file_exists($haxcms->configDirectory . '/config.php')) {
    fwrite(STDERR, "HAXcms is not installed here yet.\n");
    exit(1);
}
// files root makes here are ones the web server can't change, and the page
// cache doesn't trust them
if (function_exists('posix_geteuid') && posix_geteuid() === 0 && fileowner($haxcms->configDirectory) !== 0) {
    $owner = function_exists('posix_getpwuid') ? posix_getpwuid(fileowner($haxcms->configDirectory)) : false;
    fwrite(STDERR, 'Run this as the user the web server runs as' . ($owner ? ' (' . $owner['name'] . ')' : '') . ", not as root.\n");
    exit(1);
}
include_once $haxcms->configDirectory . '/config.php';
include_once dirname(__DIR__) . '/lib/HAXCMSScheduler.php';
if (isset($opts['list'])) {
    fwrite(STDOUT, json_encode(HAXCMSScheduler::status($haxcms), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    exit(0);
}
$result = array('ran' => array(), 'failed' => array(), 'left' => 0);
if (HAXCMSScheduler::isDue($haxcms)) {
    // cron waits for nobody, so it may take longer than a page request does
    $result = HAXCMSScheduler::runDue($haxcms, array('budget' => 600000));
}
if (isset($opts['json'])) {
    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES) . "\n");
}
foreach ($result['failed'] as $key) {
    fwrite(STDERR, "HAXCMS scheduler: $key failed\n");
}
exit(count($result['failed']) > 0 ? 1 : 0);
