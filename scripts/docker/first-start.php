<?php
/**
 * A container's first start: finish the installer with the account given in
 * the environment, as a person would in the browser (haxtheweb/issues#2910).
 * docker-php-entrypoint runs it before Apache starts.
 *
 *   HAXCMS_INSTALL_PASSWORD   the account's password; or its file, for a
 *                             Docker secret, in HAXCMS_INSTALL_PASSWORD_FILE
 *   HAXCMS_INSTALL_USERNAME   admin unless given
 *   HAXCMS_INSTALL_EMAIL      suggested to them after they sign in
 *   HAXCMS_INSTALL_SITES      one: a single site at this address
 *
 * Only an install that isn't finished reads them. After that they do nothing,
 * so the password can be changed in HAXcms and stays changed. Without a
 * password the installer waits in the browser, as it always did.
 *
 * Exit code 1, with the reason, when the account can't be made: a container
 * that was told to set itself up must not start open to whoever comes first.
 */
if (PHP_SAPI !== 'cli') {
  http_response_code(404);
  exit;
}
$haxcmsRoot = dirname(__DIR__, 2);
include_once $haxcmsRoot . '/system/backend/php/lib/HAXCMSInstallGate.php';
$haxcmsConfig = $haxcmsRoot . '/_config/config.php';
if (is_file($haxcmsConfig) && !HAXCMSInstallGate::configSourceIsNotTemplated((string) file_get_contents($haxcmsConfig))) {
  exit(0);
}
$haxcmsGiven = function ($name) {
  $value = getenv('HAXCMS_INSTALL_' . $name);
  return is_string($value) ? trim($value) : '';
};
$haxcmsPassword = (string) getenv('HAXCMS_INSTALL_PASSWORD');
if ($haxcmsGiven('PASSWORD_FILE') !== '') {
  $haxcmsPassword = rtrim((string) @file_get_contents($haxcmsGiven('PASSWORD_FILE')), "\r\n");
  if ($haxcmsPassword === '') {
    fwrite(STDERR, 'HAXcms: no password could be read from HAXCMS_INSTALL_PASSWORD_FILE.' . PHP_EOL);
    exit(1);
  }
}
if ($haxcmsPassword === '') {
  exit(0);
}
// install.php answers in JSON and ends the script
ob_start();
register_shutdown_function(function () {
  $answer = json_decode((string) ob_get_clean(), true);
  if (is_array($answer) && isset($answer['step']) && $answer['step'] === 4 && empty($answer['hasErrors'])) {
    fwrite(STDERR, 'HAXcms: set up, with the account ' . $answer['credentials']['username'] . '.' . PHP_EOL);
    return;
  }
  $reasons = is_array($answer) && isset($answer['errors']) ? implode(' ', $answer['errors']) : (is_array($answer) && isset($answer['error']) ? $answer['error'] : 'the installer gave no answer');
  fwrite(STDERR, 'HAXcms: not set up. ' . $reasons . PHP_EOL);
  exit(1);
});
chdir($haxcmsRoot);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['SCRIPT_NAME'] = '/install.php';
$_GET = array('op' => 'advance');
$_POST = array(
  'toStep' => 4,
  'username' => $haxcmsGiven('USERNAME') !== '' ? $haxcmsGiven('USERNAME') : 'admin',
  'password' => $haxcmsPassword,
  'email' => $haxcmsGiven('EMAIL'),
  'sites' => strtolower($haxcmsGiven('SITES')),
);
include $haxcmsRoot . '/install.php';
