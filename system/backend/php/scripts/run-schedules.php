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
 * On a HAXiam it runs the jobs of everyone's space, each in a process of its
 * own; nothing else runs them there. The line is the same, with the path of the
 * core: /var/www/iam/cores/HAXcms-1.x.x/system/backend/php/scripts/run-schedules.php
 *
 * Options:
 *   --iamUser=<name>  on a HAXiam, only this person's space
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
$opts = getopt('', array('json', 'list', 'iamUser:'));
include_once dirname(__DIR__) . '/lib/HAXCMSSchedulerSpaces.php';
// files root makes here are ones the web server can't change, and the page
// cache doesn't trust them
$notAsRoot = function ($folder) {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0 && fileowner($folder) !== 0) {
        $owner = function_exists('posix_getpwuid') ? posix_getpwuid(fileowner($folder)) : false;
        fwrite(STDERR, 'Run this as the user the web server runs as' . ($owner ? ' (' . $owner['name'] . ')' : '') . ", not as root.\n");
        exit(1);
    }
};
$users = HAXCMSSchedulerSpaces::usersDirectory(dirname(__DIR__, 4));
if ($users !== '') {
    if (!isset($opts['iamUser'])) {
        $notAsRoot($users);
        if (isset($opts['list'])) {
            fwrite(STDERR, "Name one space to list its jobs: --list --iamUser=<name>\n");
            exit(1);
        }
        $result = HAXCMSSchedulerSpaces::runAll($users, function ($name) {
            return HAXCMSSchedulerSpaces::runSpace(__FILE__, $name);
        });
        if (isset($opts['json'])) {
            fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES) . "\n");
        }
        foreach ($result['broken'] as $name) {
            fwrite(STDERR, "HAXCMS scheduler: the jobs of $name did not finish\n");
        }
        // each space has already said which of its jobs failed
        exit(count($result['failed']) + count($result['broken']) > 0 ? 1 : 0);
    }
    if (!IamTenant::isValidName($opts['iamUser']) || !is_dir("$users/{$opts['iamUser']}/_config")) {
        fwrite(STDERR, "There is no such space.\n");
        exit(1);
    }
    // the instance's own config reads whose space it is from the address, as in a request
    $_SERVER['REQUEST_URI'] = '/' . $opts['iamUser'] . '/';
    $_SERVER['SCRIPT_NAME'] = '/' . $opts['iamUser'] . '/index.php';
}
include_once dirname(__DIR__) . '/bootstrapHAX.php';
$haxcms = $GLOBALS['HAXCMS'];
if (empty($haxcms->configDirectory) || !file_exists($haxcms->configDirectory . '/config.php')) {
    fwrite(STDERR, "HAXcms is not installed here yet.\n");
    exit(1);
}
$notAsRoot($haxcms->configDirectory);
include_once $haxcms->configDirectory . '/config.php';
if (isset($opts['list'])) {
    fwrite(STDOUT, json_encode(HAXCMSScheduler::status($haxcms), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    exit(0);
}
$result = array('ran' => array(), 'failed' => array(), 'left' => 0);
if (HAXCMSScheduler::isDue($haxcms)) {
    // cron waits for nobody, so it may take longer than a page request does,
    // but one space of a HAXiam does not hold up the others
    $result = HAXCMSScheduler::runDue($haxcms, $users === '' ? array('budget' => 600000) : array());
}
if (isset($opts['json'])) {
    fwrite(STDOUT, json_encode($result, JSON_UNESCAPED_SLASHES) . "\n");
}
foreach ($result['failed'] as $key) {
    fwrite(STDERR, 'HAXCMS scheduler: ' . ($users === '' ? '' : $opts['iamUser'] . '/') . "$key failed\n");
}
exit(count($result['failed']) > 0 ? 1 : 0);
