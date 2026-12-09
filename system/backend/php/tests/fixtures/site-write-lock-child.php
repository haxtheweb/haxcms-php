<?php
// One writer in its own process, for SiteWriteLockTest: takes the site's
// request lock, appends its label to the log, holds the lock briefly.
//   php site-write-lock-child.php <configDir> <siteId> <label> <logFile> <waitSeconds> <holdMs>
// Appends "<label>" on taking the lock, or "<label>:gave-up" on a timeout.
require dirname(__DIR__, 2) . '/lib/SiteWriteLock.php';
list(, $config, $siteId, $label, $log, $wait, $holdMs) = $argv;
$GLOBALS['HAXCMS'] = (object) array('configDirectory' => $config);
$site = (object) array('manifest' => (object) array('id' => $siteId));
$handle = SiteWriteLock::acquire($site, (float) $wait);
if ($handle === false) {
    file_put_contents($log, $label . ":gave-up\n", FILE_APPEND);
    exit(3);
}
file_put_contents($log, $label . "\n", FILE_APPEND);
usleep(((int) $holdMs) * 1000);
SiteWriteLock::release($handle);
