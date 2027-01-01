<?php
// HAXcms installer — Drupal-style 4-step wizard backend.
//
// The back-end lives entirely in this file. The front-end is a web component
// (<hax-app-installer>) loaded by the thin bootstrap HTML page rendered when
// no ?op query param is present.
//
// Steps:
//   1. Choose language      — language select (~100 languages), front-end-driven
//   2. Verify requirements  — status checks grouped into needsConfiguration / allPassed
//   3. Configure system     — admin username + optional email + optional password
//   4. Start HAXcms          — credentials, community links, -> index.php
//
// State file: _config/tmp/.install-state.json
//   { "step": 1|2|3|4, "language": "<code>", "username": "<chosen>", "sites": "many"|"one" }
//   Deleted on successful step 4.
//
// Endpoints:
//   GET  install.php?op=state    — read state, re-evaluate environment, return JSON
//   POST install.php?op=prepare  — auto-create missing runtime dirs + non-secret boilerplate (no credentials), return step-2 JSON
//   POST install.php?op=advance  — validate + persist state, run side effects, return JSON
//   GET  install.php             — thin HTML page loading <hax-app-installer>
//
// Hosting-provider automation (e.g. Reclaim Cloud / haxcms-jps) may POST
// toStep=4 with user + pass + install_token to skip the interactive wizard
// (and email, optional, as the wizard sends it, and sites: "one" for a HAXcms
// that holds one site at its own address, haxtheweb/issues#2910).
// The credential override is honored ONLY when a pre-dropped
// _config/_installtoken.txt (legacy: _installtoken.txt at the root) file
// matches the POSTed install_token (timing-safe hash_equals). Without
// the token file, POST-supplied credentials are ignored and the installer
// uses an auto-generated admin password.
//
// When _installtoken.txt exists, the token is required for EVERY prepare /
// advance request. People using the browser wizard open
// install.php?install_token=<token> once; that sets an HttpOnly cookie the
// wizard's fetches carry automatically.

$failed = false;
$failedMessages = array();
$resolvedUsername = 'admin';
$pass = '';
$passwordWasGenerated = false;

include_once __DIR__ . '/system/backend/php/lib/SystemStatusService.php';
include_once __DIR__ . '/system/backend/php/lib/LocalizationSettingsService.php';
include_once __DIR__ . '/system/backend/php/lib/Git.php';
include_once __DIR__ . '/system/backend/php/lib/HAXCMSInstallGate.php';

// Ensure _config/tmp/ exists for the wizard state file. This is lightweight
// and non-destructive — it does NOT create config.php or any boilerplate, so
// the index.php half-configured guard still redirects to the installer.
@mkdir(__DIR__ . '/_config/tmp', 0755, true);

// Security (SEC-INSTALL): once HAXcms is already installed (the four
// core directories exist AND _config/config.php exists AND config.php has
// been templated with real secrets), the installer must never run setup
// logic again — it is an unauthenticated endpoint that creates credentials.
// Redirect to the dashboard and stop before any POST/file logic executes.
//
// The "not finished installing" flag: if config.php still holds the exact
// boilerplate placeholder assignments (privateKey / refreshPrivateKey /
// superUser password), step 4 has NOT run yet. We must keep serving the wizard
// so the user can enter credentials and complete the install. Redirecting
// away in this state returns HTML to the wizard's ?op=state JSON fetch and
// breaks the front-end (issue #2974).
// Security (SEC-INSTALL): exact assignment match via HAXCMSInstallGate, never a
// substring scan -- a username like "jeffrey" used to reopen this
// unauthenticated installer on a live site.
$installerConfigPhpPath = __DIR__ . '/_config/config.php';
$installerConfigNotTemplated = false;
if (file_exists($installerConfigPhpPath)) {
  $installerConfigNotTemplated = HAXCMSInstallGate::configSourceIsNotTemplated(@file_get_contents($installerConfigPhpPath));
}
if (
  is_dir(__DIR__ . '/_sites') &&
  is_dir(__DIR__ . '/_config') &&
  is_dir(__DIR__ . '/_published') &&
  is_dir(__DIR__ . '/_archived') &&
  file_exists($installerConfigPhpPath) &&
  !$installerConfigNotTemplated
) {
  // Absolute, root-relative redirect so a 404 on a static asset (rewritten
  // to this install.php by .htaccess) cannot turn into a redirect loop.
  $installBase = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
  header('Location: ' . ($installBase === '' ? '' : $installBase) . '/index.php');
  exit();
}

// --- helpers ---------------------------------------------------------------
if (!function_exists('haxcmsInstallerStatusEscape')) {
  function haxcmsInstallerStatusEscape($value)
  {
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
  }
}
if (!function_exists('haxcmsInstallerPasswordMeetsPolicy')) {
  // Policy mirrors the front-end checklist in <hax-app-installer> step 3:
  // at least 12 characters, one uppercase letter, one lowercase letter, one
  // number, and one symbol. Keeping front-end and back-end in sync prevents
  // the wizard enabling submit for a password the backend then rejects.
  function haxcmsInstallerPasswordMeetsPolicy($password)
  {
    if (!is_string($password) || strlen($password) < 12) {
      return false;
    }
    if (!preg_match('/[a-z]/', $password)) {
      return false;
    }
    if (!preg_match('/[A-Z]/', $password)) {
      return false;
    }
    if (!preg_match('/[0-9]/', $password)) {
      return false;
    }
    if (!preg_match('/[^a-zA-Z0-9]/', $password)) {
      return false;
    }
    return true;
  }
}
if (!function_exists('haxcmsInstallerGeneratePassword')) {
  function haxcmsInstallerGeneratePassword()
  {
    // Guarantee at least one character of each required class so the
    // generated password always satisfies haxcmsInstallerPasswordMeetsPolicy
    // (used by the hosting-provider direct-install path when no password is
    // supplied). Without a guaranteed symbol/uppercase/lowercase/digit a
    // random draw could produce a password that fails its own policy.
    $lower = 'abcdefghijklmnopqrstuvwxyz';
    $upper = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $digits = '123456789';
    $symbols = '!@#$%^&*';
    $all = $lower . $upper . $digits . $symbols;
    $pass = array();
    $pass[] = $lower[random_int(0, strlen($lower) - 1)];
    $pass[] = $upper[random_int(0, strlen($upper) - 1)];
    $pass[] = $digits[random_int(0, strlen($digits) - 1)];
    $pass[] = $symbols[random_int(0, strlen($symbols) - 1)];
    $allLen = strlen($all) - 1;
    for ($i = 0; $i < 10; $i++) {
      $pass[] = $all[random_int(0, $allLen)];
    }
    // Security (SEC-INSTALL): order the characters with random_int too;
    // shuffle() draws from the non-cryptographic Mt19937 generator
    for ($i = count($pass) - 1; $i > 0; $i--) {
      $j = random_int(0, $i);
      $swap = $pass[$i];
      $pass[$i] = $pass[$j];
      $pass[$j] = $swap;
    }
    return implode($pass);
  }
}
if (!function_exists('haxcmsInstallerGenerateSecureSecret')) {
  function haxcmsInstallerGenerateSecureSecret()
  {
    $parts = array();
    for ($i = 0; $i < 4; $i++) {
      $parts[] = bin2hex(random_bytes(16));
    }
    return implode('-', $parts);
  }
}
if (!function_exists('haxcmsInstallerGuardedMkdir')) {
  function haxcmsInstallerGuardedMkdir($path, $permissions, &$failed, &$failedMessages)
  {
    if (!is_dir($path)) {
      if (!@mkdir($path, $permissions)) {
        $failed = true;
        $failedMessages[] = 'Unable to create directory: ' . $path;
        return false;
      }
    }
    return true;
  }
}
if (!function_exists('haxcmsInstallerGuardedGitCreate')) {
  function haxcmsInstallerGuardedGitCreate($path, &$failed, &$failedMessages)
  {
    try {
      $git = new Git();
      $git->create($path);
      return true;
    } catch (Exception $e) {
      $failed = true;
      $failedMessages[] = 'Unable to initialize git repository in ' . $path . ': ' . $e->getMessage();
      return false;
    }
  }
}

if (!function_exists('haxcmsInstallerGuardedCopy')) {
  function haxcmsInstallerGuardedCopy($src, $dst, &$failed, &$failedMessages)
  {
    if (!file_exists($dst)) {
      if (!@copy($src, $dst)) {
        $failed = true;
        $failedMessages[] = 'Unable to copy file: ' . $src . ' -> ' . $dst;
        return false;
      }
    }
    return true;
  }
}

if (!function_exists('haxcmsInstallerEnsureRuntimeDirectories')) {
  function haxcmsInstallerEnsureRuntimeDirectories(&$failed, &$failedMessages)
  {
    // Lightweight and idempotent: create the runtime directory tree AND
    // copy all boilerplate files the system needs to boot without
    // warnings. config.php is copied WITH placeholder tokens (templated
    // at step 4 with real keys + password hash); SALT.txt is generated
    // with a real random secret now so HAXCMS.php never loads an empty
    // salt. The installed-guard's "not finished installing" flag
    // (placeholder tokens in config.php) keeps the wizard active until
    // step 4 completes, and index.php redirects to the installer while
    // placeholders remain, so the system never runs with known keys.
    if (!is_dir(__DIR__ . '/_config')) {
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config', 0755, $failed, $failedMessages);
    }
    if (!$failed) {
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config/.ssh', 0755, $failed, $failedMessages);
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config/tmp', 0755, $failed, $failedMessages);
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config/cache', 0755, $failed, $failedMessages);
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config/settings', 0755, $failed, $failedMessages);
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config/user', 0755, $failed, $failedMessages);
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config/user/files', 0755, $failed, $failedMessages);
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config/node_modules', 0755, $failed, $failedMessages);

      // Boilerplate files — copied so _config is functional enough for
      // HAXCMS.php to load config.json / userData.json without warnings
      // (issue #2974). config.php and SALT.txt are included below.
      $bp = __DIR__ . '/system/boilerplate/systemsetup';
      haxcmsInstallerGuardedCopy($bp . '/config.json', __DIR__ . '/_config/config.json', $failed, $failedMessages);
      haxcmsInstallerGuardedCopy($bp . '/my-custom-elements.js', __DIR__ . '/_config/my-custom-elements.js', $failed, $failedMessages);
      haxcmsInstallerGuardedCopy($bp . '/userData.json', __DIR__ . '/_config/userData.json', $failed, $failedMessages);
      haxcmsInstallerGuardedCopy($bp . '/.htaccess', __DIR__ . '/_config/.htaccess', $failed, $failedMessages);
      haxcmsInstallerGuardedCopy($bp . '/.user-files-htaccess', __DIR__ . '/_config/user/files/.htaccess', $failed, $failedMessages);
      // config.php — copy boilerplate (with placeholder tokens; step 4
      // replaces them with real private keys + password hash). The
      // placeholder tokens ARE the "not finished installing" flag.
      haxcmsInstallerGuardedCopy($bp . '/config.php', __DIR__ . '/_config/config.php', $failed, $failedMessages);
      if (file_exists(__DIR__ . '/_config/config.php')) {
        @chmod(__DIR__ . '/_config/config.php', 0600);
      }
      // SALT.txt — generate a real secret now (not the empty boilerplate)
      // so HAXCMS.php never loads an empty salt. Step 4 skips generation
      // since the file already exists.
      if (!file_exists(__DIR__ . '/_config/SALT.txt')) {
        @file_put_contents(__DIR__ . '/_config/SALT.txt', haxcmsInstallerGenerateSecureSecret(), LOCK_EX);
        @chmod(__DIR__ . '/_config/SALT.txt', 0600);
      }
      if (!file_exists(__DIR__ . '/_config/.isHAXcmsConfig')) {
        @file_put_contents(__DIR__ . '/_config/.isHAXcmsConfig', '');
      }
      // readable modes on the copied files
      foreach (array('/_config/config.json', '/_config/userData.json', '/_config/my-custom-elements.js') as $rel) {
        if (file_exists(__DIR__ . $rel)) {
          @chmod(__DIR__ . $rel, 0644);
        }
      }
    }
    foreach (array('/_sites', '/_published', '/_archived') as $rel) {
      if (!is_dir(__DIR__ . $rel)) {
        if (haxcmsInstallerGuardedMkdir(__DIR__ . $rel, 0755, $failed, $failedMessages)) {
          @chmod(__DIR__ . $rel, 0755);
        }
      }
    }
    // Security (SEC-DEPLOY): archived sites must not stay publicly served.
    if (is_dir(__DIR__ . '/_archived')) {
      haxcmsInstallerGuardedCopy(__DIR__ . '/system/boilerplate/systemsetup/.archived-htaccess', __DIR__ . '/_archived/.htaccess', $failed, $failedMessages);
    }
    // Security: export zips in _published carry random names; the directory
    // must not be listable or those names leak.
    if (is_dir(__DIR__ . '/_published')) {
      haxcmsInstallerGuardedCopy(__DIR__ . '/system/boilerplate/systemsetup/.published-htaccess', __DIR__ . '/_published/.htaccess', $failed, $failedMessages);
    }
  }
}

// --- state file helpers ----------------------------------------------------
$stateFilePath = __DIR__ . '/_config/tmp/.install-state.json';

if (!function_exists('haxcmsInstallerReadState')) {
  function haxcmsInstallerReadState()
  {
    global $stateFilePath;
    $defaults = array('step' => 1, 'language' => 'en', 'username' => 'admin', 'sites' => haxcmsInstallerDefaultSites());
    if (!file_exists($stateFilePath)) {
      return $defaults;
    }
    $raw = @file_get_contents($stateFilePath);
    if (!is_string($raw) || trim($raw) === '') {
      return $defaults;
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
      return $defaults;
    }
    $state = $defaults;
    if (isset($decoded['step']) && is_numeric($decoded['step'])) {
      $stepVal = (int) $decoded['step'];
      if ($stepVal >= 1 && $stepVal <= 4) {
        $state['step'] = $stepVal;
      }
    }
    if (isset($decoded['language']) && is_string($decoded['language'])) {
      $state['language'] = $decoded['language'];
    }
    if (isset($decoded['username']) && is_string($decoded['username'])) {
      $state['username'] = $decoded['username'];
    }
    if (isset($decoded['sites'])) {
      $state['sites'] = haxcmsInstallerSanitizeSites($decoded['sites']);
    }
    return $state;
  }
}

if (!function_exists('haxcmsInstallerWriteState')) {
  function haxcmsInstallerWriteState($state)
  {
    global $stateFilePath;
    $payload = array(
      'step' => isset($state['step']) ? (int) $state['step'] : 1,
      'language' => isset($state['language']) ? $state['language'] : 'en',
      'username' => isset($state['username']) ? $state['username'] : 'admin',
      'sites' => isset($state['sites']) ? $state['sites'] : 'many',
    );
    file_put_contents($stateFilePath, json_encode($payload), LOCK_EX);
  }
}

if (!function_exists('haxcmsInstallerSanitizeLanguage')) {
  function haxcmsInstallerSanitizeLanguage($value)
  {
    if (!is_string($value)) {
      return 'en';
    }
    $clean = preg_replace('/[^a-zA-Z0-9_-]/', '', $value);
    if ($clean === '') {
      return 'en';
    }
    return $clean;
  }
}

if (!function_exists('haxcmsInstallerSanitizeUsername')) {
  function haxcmsInstallerSanitizeUsername($value)
  {
    if (!is_string($value) || trim($value) === '') {
      return 'admin';
    }
    // Security (SEC-INSTALL): strict allowlist. The username is written into
    // config.php; characters such as a trailing backslash previously broke
    // the PHP string literal and took the site down.
    $clean = substr(preg_replace('/[^A-Za-z0-9_.-]/', '', trim($value)), 0, 64);
    return $clean !== '' ? $clean : 'admin';
  }
}

if (!function_exists('haxcmsInstallerSanitizeSites')) {
  // one site at the address of HAXcms, or many (the default)
  function haxcmsInstallerSanitizeSites($value)
  {
    return $value === 'one' ? 'one' : 'many';
  }
}

if (!function_exists('haxcmsInstallerDefaultSites')) {
  // what a container was told to hold, until the person picks (the
  // environment of the web server; scripts/docker/first-start.php)
  function haxcmsInstallerDefaultSites()
  {
    return haxcmsInstallerSanitizeSites(strtolower(trim((string) getenv('HAXCMS_INSTALL_SITES'))));
  }
}

if (!function_exists('haxcmsInstallerSetConfigValue')) {
  // Security (SEC-INSTALL): replace ONE exact boilerplate assignment
  // (`$HAXCMS-><property> = '<placeholder>';`) with a var_export()-escaped
  // PHP literal. Never a global str_replace, so other text in config.php is
  // untouched and user input can never break out of the string literal.
  function haxcmsInstallerSetConfigValue($configFile, $property, $placeholder, $value)
  {
    $pattern = '/(\$HAXCMS->' . preg_quote($property, '/') . '\s*=\s*)([\'"])' . preg_quote($placeholder, '/') . '\2(\s*;)/';
    $result = preg_replace_callback($pattern, function ($m) use ($value) {
      return $m[1] . var_export((string) $value, true) . $m[3];
    }, $configFile, 1);
    return is_string($result) ? $result : $configFile;
  }
}

// Security (SEC-INSTALL): nobody is signed in here, so an answer never says
// which version of HAXcms or git runs, or where on the server HAXcms is. Paths
// are given from the HAXcms folder, which is where its commands are run.
if (!function_exists('haxcmsInstallerLocalPaths')) {
  function haxcmsInstallerLocalPaths($text)
  {
    return str_replace(array(__DIR__ . '/', __DIR__), array('', '.'), (string) $text);
  }
}

// --- build state response for a given step ---------------------------------
if (!function_exists('haxcmsInstallerBuildStateResponse')) {
  function haxcmsInstallerBuildStateResponse($step, $state, $credentials = null)
  {
    $language = isset($state['language']) ? $state['language'] : 'en';
    $username = isset($state['username']) ? $state['username'] : 'admin';

    if ($step === 2) {
      $report = HAXCMSSystemStatusService::buildInstallerStatusReport(__DIR__);
      $needsConfiguration = array();
      $allPassed = array();
      $hasErrors = false;
      if (is_array($report) && isset($report['rows']) && is_array($report['rows'])) {
        foreach ($report['rows'] as $row) {
          if (!is_array($row) || (isset($row['key']) && $row['key'] === 'haxcms-version')) {
            continue;
          }
          if (isset($row['key'], $row['tone']) && $row['key'] === 'git-installed' && $row['tone'] === 'ok') {
            $row['description'] = 'Keeps the history of your pages.';
          }
          $tone = isset($row['tone']) ? $row['tone'] : 'info';
          $entry = array(
            'key' => isset($row['key']) ? $row['key'] : '',
            'tone' => $tone,
            'title' => isset($row['title']) ? $row['title'] : '',
            'value' => haxcmsInstallerLocalPaths(isset($row['value']) ? $row['value'] : ''),
            'description' => haxcmsInstallerLocalPaths(isset($row['description']) ? $row['description'] : ''),
            'suggestedCommand' => haxcmsInstallerLocalPaths(isset($row['suggestedCommand']) ? $row['suggestedCommand'] : ''),
          );
          // Only blocking errors stay under "needs configuration". Non-
          // blocking warnings (e.g. security secrets pending before step 4,
          // owner mismatch, version check) fold into "passed checks" so the
          // user sees a clean Continue path once real errors are resolved.
          if ($tone === 'error') {
            $needsConfiguration[] = $entry;
            $hasErrors = true;
          } else if ($tone === 'warning' || $tone === 'ok') {
            $allPassed[] = $entry;
          }
        }
      }
      return array(
        'step' => 2,
        'language' => $language,
        'needsConfiguration' => $needsConfiguration,
        'allPassed' => $allPassed,
        'hasErrors' => $hasErrors,
      );
    }

    if ($step === 3) {
      return array(
        'step' => 3,
        'language' => $language,
        'username' => $username,
        'sites' => isset($state['sites']) ? $state['sites'] : 'many',
      );
    }

    if ($step === 4) {
      $response = array(
        'step' => 4,
        'language' => $language,
      );
      if ($credentials !== null && is_array($credentials)) {
        $response['credentials'] = array(
          'username' => isset($credentials['username']) ? $credentials['username'] : $username,
          'password' => isset($credentials['password']) ? $credentials['password'] : '',
          'passwordWasGenerated' => isset($credentials['passwordWasGenerated']) ? (bool) $credentials['passwordWasGenerated'] : false,
        );
      } else {
        $response['credentials'] = array(
          'username' => $username,
          'password' => '',
          'passwordWasGenerated' => false,
        );
      }
      return $response;
    }

    // step 1 (default)
    return array(
      'step' => 1,
      'language' => $language,
    );
  }
}

// --- install execution (config-bootstrap fix) ------------------------------
//
// Decoupled from directory existence: subdirectories, boilerplate files,
// SALT.txt, config.php templating, and localization are each applied
// idempotently (only if missing / only if placeholders still present).
if (!function_exists('haxcmsInstallerRunInstallBlock')) {
  function haxcmsInstallerRunInstallBlock(
    $selectedLanguage,
    $resolvedUsername,
    $pass,
    $passwordWasGenerated,
    &$failed,
    &$failedMessages,
    $sites = 'many'
  ) {
    // --- _config directory (create if missing) ---
    if (!is_dir(__DIR__ . '/_config')) {
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config', 0755, $failed, $failedMessages);
    }

    if (!$failed) {
      // Subdirectories — created if missing (not only when _config is new)
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config/.ssh', 0755, $failed, $failedMessages);
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config/tmp', 0755, $failed, $failedMessages);
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config/cache', 0755, $failed, $failedMessages);
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config/settings', 0755, $failed, $failedMessages);
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config/user', 0755, $failed, $failedMessages);
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config/user/files', 0755, $failed, $failedMessages);
      haxcmsInstallerGuardedMkdir(__DIR__ . '/_config/node_modules', 0755, $failed, $failedMessages);

      // Boilerplate files — copied only if target does not exist
      if (!file_exists(__DIR__ . '/_config/config.json')) {
        copy(__DIR__ . '/system/boilerplate/systemsetup/config.json', __DIR__ . '/_config/config.json');
      }
      if (!file_exists(__DIR__ . '/_config/my-custom-elements.js')) {
        copy(__DIR__ . '/system/boilerplate/systemsetup/my-custom-elements.js', __DIR__ . '/_config/my-custom-elements.js');
      }
      if (!file_exists(__DIR__ . '/_config/userData.json')) {
        copy(__DIR__ . '/system/boilerplate/systemsetup/userData.json', __DIR__ . '/_config/userData.json');
      }
      if (!file_exists(__DIR__ . '/_config/config.php')) {
        copy(__DIR__ . '/system/boilerplate/systemsetup/config.php', __DIR__ . '/_config/config.php');
      }
      if (!file_exists(__DIR__ . '/_config/.htaccess')) {
        copy(__DIR__ . '/system/boilerplate/systemsetup/.htaccess', __DIR__ . '/_config/.htaccess');
      }
      if (!file_exists(__DIR__ . '/_config/user/files/.htaccess')) {
        copy(__DIR__ . '/system/boilerplate/systemsetup/.user-files-htaccess', __DIR__ . '/_config/user/files/.htaccess');
      }

      // Localization defaultLanguage — write only if config.json lacks a
      // localization block
      $configJsonPath = __DIR__ . '/_config/config.json';
      if (file_exists($configJsonPath)) {
        $configJsonRaw = @file_get_contents($configJsonPath);
        $configJson = json_decode($configJsonRaw, true);
        if (is_array($configJson)) {
          if (!isset($configJson['localization']) || !is_array($configJson['localization'])) {
            $configJson['localization'] = array();
            // store the canonical registry code (zh_CN -> zh-CN, iw -> he);
            // anything the registry does not know is kept as the installer got it
            $canonicalLanguage = HAXCMSLocalizationSettingsService::normalizeDefaultLanguageValue($selectedLanguage);
            $configJson['localization']['defaultLanguage'] = $canonicalLanguage !== null ? $canonicalLanguage : $selectedLanguage;
            file_put_contents($configJsonPath, json_encode($configJson, JSON_PRETTY_PRINT) . PHP_EOL, LOCK_EX);
          }
        }
        // one site at the address of HAXcms (SingleSite). Read again as
        // objects, so an empty "themes": {} stays one
        $configJson = json_decode((string) @file_get_contents($configJsonPath));
        if ($sites === 'one' && is_object($configJson) && !isset($configJson->singleSite)) {
          $configJson->singleSite = true;
          $configJson->deploymentProfile = 'single-site';
          file_put_contents($configJsonPath, json_encode($configJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL, LOCK_EX);
        }
      }

      // Permissions
      chmod(__DIR__ . '/_config', 0755);
      chmod(__DIR__ . '/_config/tmp', 0755);
      if (file_exists(__DIR__ . '/_config/config.json')) {
        chmod(__DIR__ . '/_config/config.json', 0644);
      }
      if (file_exists(__DIR__ . '/_config/userData.json')) {
        chmod(__DIR__ . '/_config/userData.json', 0644);
      }

      // Marker file — only if missing
      if (!file_exists(__DIR__ . '/_config/.isHAXcmsConfig')) {
        file_put_contents(__DIR__ . '/_config/.isHAXcmsConfig', '');
      }

      // SALT — generated only if missing; restrict to 0600
      if (!file_exists(__DIR__ . '/_config/SALT.txt')) {
        file_put_contents(__DIR__ . '/_config/SALT.txt', haxcmsInstallerGenerateSecureSecret(), LOCK_EX);
        @chmod(__DIR__ . '/_config/SALT.txt', 0600);
      }

      // config.php templating — runs only if placeholders still present
      $configPhpPath = __DIR__ . '/_config/config.php';
      if (file_exists($configPhpPath)) {
        $configFile = file_get_contents($configPhpPath);
        $needsTemplating = HAXCMSInstallGate::configSourceIsNotTemplated($configFile);
        if ($needsTemplating) {
          $configFile = haxcmsInstallerSetConfigValue($configFile, 'privateKey', 'HAXTHEWEBPRIVATEKEY', haxcmsInstallerGenerateSecureSecret());
          $configFile = haxcmsInstallerSetConfigValue($configFile, 'refreshPrivateKey', 'HAXTHEWEBREFRESHPRIVATEKEY', haxcmsInstallerGenerateSecureSecret());
          $configFile = haxcmsInstallerSetConfigValue($configFile, 'superUser->name', 'jeff', $resolvedUsername);
          // persist a password_hash (bcrypt/argon2), never the plaintext
          $configFile = haxcmsInstallerSetConfigValue($configFile, 'superUser->password', 'jimmerson', password_hash($pass, PASSWORD_DEFAULT));
          // basePath locked to where this was installed
          $basePath = str_replace('install.php', '', $_SERVER['SCRIPT_NAME']);
          $configFile = haxcmsInstallerSetConfigValue($configFile, 'basePath', '/', $basePath);
          // config.php holds JWT private key + password hash; restrict to 0600
          file_put_contents($configPhpPath, $configFile, LOCK_EX);
          @chmod($configPhpPath, 0600);
        }
      }

      // git init for _config (only if not already a git repo)
      if (!is_dir(__DIR__ . '/_config/.git')) {
        haxcmsInstallerGuardedGitCreate(__DIR__ . '/_config', $failed, $failedMessages);
      }
    }

    // --- _sites directory ---
    if (!is_dir(__DIR__ . '/_sites')) {
      if (haxcmsInstallerGuardedMkdir(__DIR__ . '/_sites', 0755, $failed, $failedMessages)) {
        chmod(__DIR__ . '/_sites', 0755);
        @chown(__DIR__ . '/_sites', get_current_user());
        @chgrp(__DIR__ . '/_sites', get_current_user());
        haxcmsInstallerGuardedGitCreate(__DIR__ . '/_sites', $failed, $failedMessages);
      }
    }

    // --- _published directory ---
    if (!is_dir(__DIR__ . '/_published')) {
      if (haxcmsInstallerGuardedMkdir(__DIR__ . '/_published', 0755, $failed, $failedMessages)) {
        chmod(__DIR__ . '/_published', 0755);
        @chown(__DIR__ . '/_published', get_current_user());
        @chgrp(__DIR__ . '/_published', get_current_user());
      }
    }

    // --- _archived directory ---
    if (!is_dir(__DIR__ . '/_archived')) {
      if (haxcmsInstallerGuardedMkdir(__DIR__ . '/_archived', 0755, $failed, $failedMessages)) {
        chmod(__DIR__ . '/_archived', 0755);
        @chown(__DIR__ . '/_archived', get_current_user());
        @chgrp(__DIR__ . '/_archived', get_current_user());
      }
    }
    // Security (SEC-DEPLOY): archived sites must not stay publicly served.
    if (is_dir(__DIR__ . '/_archived')) {
      haxcmsInstallerGuardedCopy(__DIR__ . '/system/boilerplate/systemsetup/.archived-htaccess', __DIR__ . '/_archived/.htaccess', $failed, $failedMessages);
    }
    // Security: export zips in _published carry random names; the directory
    // must not be listable or those names leak.
    if (is_dir(__DIR__ . '/_published')) {
      haxcmsInstallerGuardedCopy(__DIR__ . '/system/boilerplate/systemsetup/.published-htaccess', __DIR__ . '/_published/.htaccess', $failed, $failedMessages);
    }
  }
}

// --- install token gate ----------------------------------------------------
// Security (SEC-INSTALL): when a hosting provider (or operator) pre-drops a
// non-empty _installtoken.txt, the token is REQUIRED for every state-changing
// installer op (prepare + advance), not only when a request happens to send
// it. Previously a request that simply omitted install_token fell through to
// the open wizard path and could claim the superUser account first.
//
// The token can arrive two ways:
//   1. POSTed install_token field (hosting-provider direct install).
//   2. An HttpOnly, SameSite=Strict cookie set when a person opens
//      install.php?install_token=<token> in the browser. The wizard front end
//      (<hax-app-installer>) posts JSON without the token, so the cookie lets
//      the interactive wizard work with no front-end change.
// When no token file exists the wizard behaves exactly as before.
// The token file lives in _config/, which is denied over HTTP by
// _config/.htaccess and the nginx snippet, so a web request can never read
// it. The pre-existing root location (next to install.php, inside the
// document root) is still honoured when a provider drops the file there.
$installTokenFilePath = __DIR__ . '/_config/_installtoken.txt';
$installTokenLegacyFilePath = __DIR__ . '/_installtoken.txt';
if (!file_exists($installTokenFilePath) && file_exists($installTokenLegacyFilePath)) {
  $installTokenFilePath = $installTokenLegacyFilePath;
}
$installTokenCookieName = 'haxcms_install_token';
if (!function_exists('haxcmsInstallerReadTokenFile')) {
  function haxcmsInstallerReadTokenFile($path)
  {
    if (file_exists($path) && is_file($path)) {
      return trim((string) @file_get_contents($path));
    }
    return '';
  }
}
if (!function_exists('haxcmsInstallerTokenMatches')) {
  function haxcmsInstallerTokenMatches($expected, $candidate)
  {
    return is_string($expected) && $expected !== '' &&
      is_string($candidate) && $candidate !== '' &&
      hash_equals($expected, $candidate);
  }
}
if (!function_exists('haxcmsInstallerRequestIsHttps')) {
  function haxcmsInstallerRequestIsHttps()
  {
    return (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') ||
      (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443);
  }
}
if (!function_exists('haxcmsInstallerSetTokenCookie')) {
  function haxcmsInstallerSetTokenCookie($name, $value, $expires)
  {
    if (headers_sent()) {
      return;
    }
    setcookie($name, $value, array(
      'expires' => $expires,
      'path' => rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') . '/',
      'secure' => haxcmsInstallerRequestIsHttps(),
      'httponly' => true,
      'samesite' => 'Strict',
    ));
  }
}
$installTokenFromFile = haxcmsInstallerReadTokenFile($installTokenFilePath);
$installTokenEnabled = ($installTokenFromFile !== '');
$installTokenCookieValue = (isset($_COOKIE[$installTokenCookieName]) && is_string($_COOKIE[$installTokenCookieName]))
  ? $_COOKIE[$installTokenCookieName]
  : '';
$installTokenCookieValid = $installTokenEnabled &&
  haxcmsInstallerTokenMatches($installTokenFromFile, $installTokenCookieValue);

// --- ?op handling ----------------------------------------------------------
$op = isset($_GET['op']) ? $_GET['op'] : '';

// Security (SEC-INSTALL): reject state-changing ops without a valid token
// whenever the token file is present. A POSTed install_token is validated
// again (and enables the direct-install credential override) inside advance.
if ($installTokenEnabled && ($op === 'prepare' || $op === 'advance')) {
  $installTokenGateBody = json_decode((string) file_get_contents('php://input'), true);
  if (!is_array($installTokenGateBody)) {
    $installTokenGateBody = $_POST;
  }
  $installTokenGatePosted = (isset($installTokenGateBody['install_token']) && is_string($installTokenGateBody['install_token']))
    ? $installTokenGateBody['install_token']
    : '';
  if (
    !$installTokenCookieValid &&
    !haxcmsInstallerTokenMatches($installTokenFromFile, $installTokenGatePosted)
  ) {
    header('HTTP/1.1 403 Forbidden');
    header('Content-Type: application/json');
    print json_encode(array(
      'error' => 'This server requires an install token. Open install.php?install_token=<token from _config/_installtoken.txt> to continue.',
      'installTokenRequired' => true,
    ));
    exit();
  }
}

// ?op=state — GET: read state, re-evaluate environment, return JSON
if ($op === 'state') {
  $state = haxcmsInstallerReadState();
  $response = haxcmsInstallerBuildStateResponse($state['step'], $state);
  header('Content-Type: application/json');
  print json_encode($response);
  exit();
}

// ?op=prepare — auto-create missing runtime directories AND non-secret
// boilerplate files (no credentials), then return the refreshed step-2 state
// so the wizard can re-render checks. This is the "run the script that
// automatically creates the required missing files" resolution path for
// directory/file precondition errors (issue #2974). Method-agnostic: works
// for both POST (wizard fetch) and GET (direct visit), always returning JSON.
if ($op === 'prepare') {
  haxcmsInstallerEnsureRuntimeDirectories($failed, $failedMessages);
  $state = haxcmsInstallerReadState();
  $response = haxcmsInstallerBuildStateResponse(2, $state);
  if ($failed) {
    $response['hasErrors'] = true;
    $response['errors'] = array_map('haxcmsInstallerLocalPaths', $failedMessages);
    // When the web server user cannot create the _config tree / copy
    // boilerplate (owner mismatch, read-only webroot), surface a single
    // command the user can run over SSH as the file owner. We deliberately
    // avoid 777: the shell installer runs as the owner and sets safe
    // 0755/0644 modes, which is the secure equivalent of the user's
    // "request write permission, do the work, revert" idea.
    $response['permissionCommand'] = 'bash scripts/haxtheweb.sh';
    $response['permissionHint'] =
      'Run that command over SSH in the HAXcms folder, as the file owner, then click "Re-check ' .
      'requirements". It creates the full _config tree and boilerplate with ' .
      'safe permissions — no 777 needed.';
  }
  header('Content-Type: application/json');
  print json_encode($response);
  exit();
}

// ?op=advance — POST: validate + persist state, run side effects, return JSON
if ($op === 'advance') {
  $rawInput = file_get_contents('php://input');
  $postData = json_decode($rawInput, true);
  if (!is_array($postData)) {
    $postData = $_POST;
  }

  $toStep = isset($postData['toStep']) ? (int) $postData['toStep'] : 1;
  if ($toStep < 1 || $toStep > 4) {
    header('HTTP/1.1 400 Bad Request');
    header('Content-Type: application/json');
    print json_encode(array('error' => 'Invalid toStep. Must be 1-4.'));
    exit();
  }

  $language = 'en';
  if (isset($postData['language']) && is_string($postData['language'])) {
    $language = haxcmsInstallerSanitizeLanguage($postData['language']);
  }

  $username = 'admin';
  if (isset($postData['username']) && is_string($postData['username'])) {
    $username = haxcmsInstallerSanitizeUsername($postData['username']);
  }

  $sites = isset($postData['sites']) && $postData['sites'] !== ''
    ? haxcmsInstallerSanitizeSites($postData['sites'])
    : haxcmsInstallerReadState()['sites'];

  $email = '';
  if (isset($postData['email']) && is_string($postData['email'])) {
    $email = trim($postData['email']);
  }

  $password = '';
  if (isset($postData['password']) && is_string($postData['password'])) {
    $password = $postData['password'];
  }

  // --- install token gating (hosting-provider direct install) ---
  // $installTokenFromFile / $installTokenEnabled are resolved by the gate
  // above, which has already rejected this request if a token is required
  // and neither the cookie nor the POSTed field matched.
  $installTokenPosted = '';
  if (isset($postData['install_token']) && is_string($postData['install_token'])) {
    $installTokenPosted = (string) $postData['install_token'];
  }

  $isDirectInstall = false;
  if ($installTokenPosted !== '') {
    if (!$installTokenEnabled || !hash_equals($installTokenFromFile, $installTokenPosted)) {
      header('HTTP/1.1 403 Forbidden');
      header('Content-Type: application/json');
      print json_encode(array(
        'error' => 'Invalid or missing install token. POST-supplied credentials were not applied.',
      ));
      exit();
    }
    $isDirectInstall = true;
    // Honor hosting-provider credential fields (user / pass)
    if (isset($postData['user']) && is_string($postData['user']) && trim($postData['user']) !== '') {
      $username = haxcmsInstallerSanitizeUsername($postData['user']);
    }
    if (isset($postData['pass']) && is_string($postData['pass']) && $postData['pass'] !== '') {
      $password = $postData['pass'];
    }
  }

  // Persist state
  $newState = array(
    'step' => $toStep,
    'language' => $language,
    'username' => $username,
    'sites' => $sites,
  );
  haxcmsInstallerWriteState($newState);

  $credentials = null;
  $runInstall = ($toStep === 4);

  if ($runInstall && !$failed) {
    // Resolve username
    $resolvedUsername = $username;

    if ($email !== '') {
      // not before here: it loads packages a server that is still missing
      // something could not, and step 2 has to work there
      include_once __DIR__ . '/system/backend/php/lib/HAXCMSAccountEmail.php';
      if (!HAXCMSMail::isEmail($email)) {
        $failed = true;
        $failedMessages[] = 'That is not an email address. Leave it empty to add one later.';
      }
    }

    // Resolve password
    if ($isDirectInstall && $password !== '') {
      $pass = $password;
      if (!haxcmsInstallerPasswordMeetsPolicy($pass)) {
        $failed = true;
        $failedMessages[] = 'POST-supplied password does not meet the minimum policy (12 or more characters, at least one uppercase letter, one lowercase letter, one number, and one symbol).';
      }
    } else if ($password !== '') {
      // Wizard-supplied optional password
      $pass = $password;
      if (!haxcmsInstallerPasswordMeetsPolicy($pass)) {
        $failed = true;
        $failedMessages[] = 'Password does not meet the minimum policy (12 or more characters, at least one uppercase letter, one lowercase letter, one number, and one symbol).';
      }
    } else {
      $pass = haxcmsInstallerGeneratePassword();
      $passwordWasGenerated = true;
    }

    if (!$failed) {
      haxcmsInstallerRunInstallBlock(
        $language,
        $resolvedUsername,
        $pass,
        $passwordWasGenerated,
        $failed,
        $failedMessages,
        $sites
      );
    }

    if (!$failed && $email !== '') {
      // suggested to them after they sign in; HAXcms works without it
      try {
        HAXCMSAccountEmail::suggest(__DIR__ . '/_config', $resolvedUsername, $email);
      } catch (Exception $e) {
        error_log('HAXcms installer: the email address was not kept: ' . $e->getMessage());
      }
    }

    // Delete install token file (one-time use), wherever it was found
    if (!$failed && $installTokenEnabled) {
      foreach (array($installTokenFilePath, $installTokenLegacyFilePath) as $tokenPath) {
        if (file_exists($tokenPath)) {
          @unlink($tokenPath);
        }
      }
    }
    if (!$failed && $installTokenCookieValue !== '') {
      haxcmsInstallerSetTokenCookie($installTokenCookieName, '', time() - 3600);
    }

    // On successful step 4, delete the state file so it doesn't linger
    if (!$failed) {
      global $stateFilePath;
      @unlink($stateFilePath);
    }

    $credentials = array(
      'username' => $resolvedUsername,
      'password' => $pass,
      'passwordWasGenerated' => $passwordWasGenerated,
    );
  }

  // If the step-4 install failed (password policy, directory creation,
  // git init, etc.), do NOT report step 4. Re-persist state at step 3
  // and return a step-3 response with the errors so the wizard stays on
  // the credential form. Without this, the state file is left at step 4
  // and the frontend renders a bogus "Installation complete" screen with
  // credentials that were never written to config.php — the user cannot
  // log in and bounces between index.php and install.php in a loop.
  if ($runInstall && $failed) {
    $newState['step'] = 3;
    haxcmsInstallerWriteState($newState);
    $response = haxcmsInstallerBuildStateResponse(3, $newState);
    $response['hasErrors'] = true;
    $response['errors'] = array_map('haxcmsInstallerLocalPaths', $failedMessages);
    header('Content-Type: application/json');
    print json_encode($response);
    exit();
  }

  $response = haxcmsInstallerBuildStateResponse($toStep, $newState, $credentials);
  if ($failed) {
    $response['hasErrors'] = true;
    $response['errors'] = array_map('haxcmsInstallerLocalPaths', $failedMessages);
  }
  header('Content-Type: application/json');
  print json_encode($response);
  exit();
}

// --- default: thin bootstrap HTML ------------------------------------------
$state = haxcmsInstallerReadState();
$htmlLang = haxcmsInstallerSanitizeLanguage($state['language']);
// Security (SEC-INSTALL): a token file is present. Opening
// install.php?install_token=<token> stores it in an HttpOnly cookie for the
// wizard's same-origin fetches; without a valid token, show instructions
// instead of a wizard whose every step would 403.
$installTokenNeedsEntry = false;
if ($installTokenEnabled && !$installTokenCookieValid) {
  $installTokenQuery = (isset($_GET['install_token']) && is_string($_GET['install_token'])) ? $_GET['install_token'] : '';
  if (haxcmsInstallerTokenMatches($installTokenFromFile, $installTokenQuery)) {
    haxcmsInstallerSetTokenCookie($installTokenCookieName, $installTokenQuery, time() + 3600);
    // Drop the token from the address bar / history. Built from SCRIPT_NAME
    // (server-controlled) rather than REQUEST_URI so the Location can never
    // become a protocol-relative //host redirect.
    $installTokenBase = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/');
    header('Location: /' . ltrim($installTokenBase . '/' . basename($_SERVER['SCRIPT_NAME']), '/'));
    exit();
  }
  $installTokenNeedsEntry = true;
}
?>
<!DOCTYPE html>
<html lang="<?php print haxcmsInstallerStatusEscape($htmlLang); ?>">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, minimum-scale=1, initial-scale=1, user-scalable=yes">
    <meta name="generator" content="HAXcms">
    <meta name="robots" content="noindex, nofollow">
    <title>HAXcms Installation</title>
    <link rel="icon" href="assets/favicon.ico">
<?php if (!$installTokenNeedsEntry) { ?>
    <!--
      Load path, as index.php does for the dashboard: the installer's
      critical modules are preloaded in parallel so the first paint is the
      form, not a waterfall of imports. HAX TV (retro-tv and its programs)
      is imported by the installer after its first render, so it never
      holds up the page.
    -->
<?php
  $installerPreloads = array(
    'lit/index.js',
    '@lit/reactive-element/reactive-element.js',
    'lit-html/lit-html.js',
    'lit-element/lit-element.js',
    '@haxtheweb/hax-app-installer/hax-app-installer.js',
    '@haxtheweb/d-d-d/lib/HaxUiAdminStyles.js',
    '@haxtheweb/d-d-d/lib/HaxUiAdminTokens.js',
    '@haxtheweb/d-d-d/lib/HaxUiDialogFrame.js',
    '@haxtheweb/i18n-manager/lib/I18NMixin.js',
    '@haxtheweb/simple-icon/lib/simple-icons.js',
    '@haxtheweb/simple-icon/lib/simple-icon-lite.js',
    '@haxtheweb/haxcms-elements/lib/core/haxcms-language-picker.js',
    '@haxtheweb/i18n-manager/lib/LanguageRegistry.js',
  );
  foreach ($installerPreloads as $installerPreload) {
    // only files this build has, so a pre-ubiquity build never 404s
    if (file_exists(__DIR__ . '/build/es6/node_modules/' . $installerPreload)) {
      print '    <link rel="modulepreload" href="./build/es6/node_modules/' . haxcmsInstallerStatusEscape($installerPreload) . '" crossorigin="anonymous">' . "\n";
    }
  }
?>
<?php } ?>
    <style>
      /*
        The installer draws itself (HAX UI, from hax-app-installer). This page
        only sets the colors behind it and fades it in once it has rendered,
        with the same loading screen as the dashboard (index.php) until then.
      */
      :root {
        color-scheme: light dark;
      }
      body {
        margin: 0;
        padding: 0;
        overflow-x: hidden;
        background-color: light-dark(#f2f2f4, #000321); /* limestoneMaxLight, potentialMidnight */
        color: light-dark(#262626, #ffffff); /* coalyGray, white */
        font-family: "Roboto", system-ui, -apple-system, "Segoe UI", Helvetica, sans-serif;
      }
      hax-app-installer {
        display: block;
        min-height: 100vh;
        opacity: 0;
      }
      hax-app-installer.ready {
        opacity: 1;
        transition: opacity 300ms cubic-bezier(0, 0, 0.2, 1); /* duration-normal, timing-enter */
      }
      @media (prefers-reduced-motion: reduce) {
        hax-app-installer.ready {
          transition-duration: 150ms;
        }
      }
      .install-token-required {
        max-width: 640px;
        margin: 40px auto;
        padding: 16px;
        line-height: 1.5;
      }
      .install-token-required img {
        display: block;
        width: 96px;
        height: auto;
        margin-bottom: 16px;
      }
    </style>
<?php if (!$installTokenNeedsEntry) { ?>
  <style id="loadingstyles">
    /* The loading screen: a page that builds itself (blocks drop onto a sheet,
       a caret blinks once), looping until the site is ready, then finishing
       and dissolving into the site. Plain CSS + the loadingscript below; no
       images, fonts or other requests. Colors follow the system light/dark
       setting. */
    #loading {
      color-scheme: inherit; /* the dashboard sets light or dark on body */
      --ld-accent: #3ea39e; /* creekTeal */
      --ld-bg: light-dark(#f2f2f4, #000321); /* limestoneMaxLight, potentialMidnight */
      --ld-ink: light-dark(#314d64, #ccdae6); /* slateGray, slateLight */
      --ld-strong: light-dark(#001e44, #ffffff); /* nittanyNavy, white */
      --ld-sheet: light-dark(#ffffff, #001e44); /* white, nittanyNavy */
      --ld-line: light-dark(#a2aaad, #314d64); /* limestoneGray, slateGray */
      --ld-faint: light-dark(#e4e5e7, #1e407c); /* limestoneLight, beaverBlue */
      --ld-bar: light-dark(#ccdae6, #314d64); /* slateLight, slateGray */
      --ld-head: light-dark(#a2aaad, #96bee6); /* limestoneGray, pughBlue */
      --ld-size: 320px;
      background-color: var(--ld-bg);
      color: var(--ld-ink);
      inset: 0;
      opacity: 1;
      position: fixed;
      z-index: 99999999;
    }
    #loading div.messaging {
      align-items: center;
      display: flex;
      flex-direction: column;
      gap: 12px;
      left: 0px;
      position: absolute;
      right: 0px;
      text-align: center;
      top: 50%;
      transform: translateY(-54%);
    }
    #loading div.messaging h1 {
      color: var(--ld-ink);
      font-family: "Roboto", system-ui, -apple-system, "Segoe UI", Helvetica, sans-serif !important;
      font-size: 14px !important;
      font-weight: 500;
      letter-spacing: 0.01em;
      line-height: 1.5;
      margin: 0;
      padding: 0;
    }
    /* the figure: positions and sizes are in a 300 x 210 grid (--x --y --w --h),
       scaled by --u so it fits narrow screens; only opacity and transform move */
    #loading .ld-fig {
      --u: calc(min(var(--ld-size), 68vw) / 300);
      flex: none;
      height: calc(210 * var(--u));
      position: relative;
      width: calc(300 * var(--u));
    }
    :where(#loading .ld-fig) > span {
      border-radius: calc(3 * var(--u));
      box-sizing: border-box;
      display: block;
      height: calc(var(--h) * var(--u));
      left: calc(var(--x) * var(--u));
      position: absolute;
      top: calc(var(--y) * var(--u));
      width: calc(var(--w) * var(--u));
    }
    #loading .ld-back {
      border: 1px solid var(--ld-faint);
    }
    #loading .ld-page {
      background: var(--ld-sheet);
      border: 1px solid var(--ld-line);
      border-radius: calc(8 * var(--u)); /* ddd-radius-sm */
      box-shadow: 0 calc(8 * var(--u)) calc(16 * var(--u)) light-dark(rgba(0, 3, 33, 0.15), rgba(150, 190, 230, 0.1)); /* ddd-boxShadow-md */
    }
    #loading .ld-l {
      animation: 3600ms linear infinite;
      background: var(--ld-bar);
      will-change: transform, opacity;
    }
    #loading .ld-h {
      background: var(--ld-head);
    }
    #loading .ld-img,
    #loading .ld-thumb {
      background: var(--ld-faint);
      border: 1px solid var(--ld-line);
      overflow: hidden;
    }
    #loading .ld-img::before {
      background: var(--ld-accent);
      border-radius: 50%;
      content: '';
      height: calc(14 * var(--u));
      position: absolute;
      right: calc(16 * var(--u));
      top: calc(9 * var(--u));
      width: calc(14 * var(--u));
    }
    #loading .ld-img::after,
    #loading .ld-thumb::after {
      background: var(--ld-line);
      clip-path: polygon(0 100%, 0 80%, 24% 44%, 44% 70%, 64% 40%, 100% 78%, 100% 100%);
      content: '';
      inset: 0;
      position: absolute;
    }
    #loading .ld-caret {
      animation: ldc 3600ms step-end infinite;
      background: var(--ld-strong);
      border-radius: 1px;
    }
    #loading .ld1 { animation-name: ld1; }
    #loading .ld2 { animation-name: ld2; }
    #loading .ld3 { animation-name: ld3; }
    #loading .ld4 { animation-name: ld4; }
    #loading .ld5 { animation-name: ld5; }
    #loading .ld6 { animation-name: ld6; }
    #loading .ld7 { animation-name: ld7; }
    #loading .ld8 { animation-name: ld8; }
    #loading .ld9 { animation-name: ld9; }
    /* one 3600ms loop: each block drops in (staggered), the caret blinks once
       and stays (built at 2850ms), everything rests, fades, and starts again.
       Keep LOOP_MS / BUILT_MS in the loadingscript in step with this. */
    @keyframes ld1 { 0%, 2.8% { opacity: 0; transform: translateY(calc(-16 * var(--u))); animation-timing-function: cubic-bezier(0.2, 0, 0, 1); } 13.3%, 91.7% { opacity: 1; transform: none; } 100% { opacity: 0; transform: none; } }
    @keyframes ld2 { 0%, 15.6% { opacity: 0; transform: translateY(calc(-16 * var(--u))); animation-timing-function: cubic-bezier(0.2, 0, 0, 1); } 26.1%, 91.7% { opacity: 1; transform: none; } 100% { opacity: 0; transform: none; } }
    @keyframes ld3 { 0%, 19.4% { opacity: 0; transform: translateY(calc(-16 * var(--u))); animation-timing-function: cubic-bezier(0.2, 0, 0, 1); } 29.9%, 91.7% { opacity: 1; transform: none; } 100% { opacity: 0; transform: none; } }
    @keyframes ld4 { 0%, 23.3% { opacity: 0; transform: translateY(calc(-16 * var(--u))); animation-timing-function: cubic-bezier(0.2, 0, 0, 1); } 33.8%, 91.7% { opacity: 1; transform: none; } 100% { opacity: 0; transform: none; } }
    @keyframes ld5 { 0%, 33.3% { opacity: 0; transform: translateY(calc(-16 * var(--u))); animation-timing-function: cubic-bezier(0.2, 0, 0, 1); } 43.8%, 91.7% { opacity: 1; transform: none; } 100% { opacity: 0; transform: none; } }
    @keyframes ld6 { 0%, 45% { opacity: 0; transform: translateY(calc(-16 * var(--u))); animation-timing-function: cubic-bezier(0.2, 0, 0, 1); } 55.5%, 91.7% { opacity: 1; transform: none; } 100% { opacity: 0; transform: none; } }
    @keyframes ld7 { 0%, 48.3% { opacity: 0; transform: translateY(calc(-16 * var(--u))); animation-timing-function: cubic-bezier(0.2, 0, 0, 1); } 58.8%, 91.7% { opacity: 1; transform: none; } 100% { opacity: 0; transform: none; } }
    @keyframes ld8 { 0%, 51.7% { opacity: 0; transform: translateY(calc(-16 * var(--u))); animation-timing-function: cubic-bezier(0.2, 0, 0, 1); } 62.2%, 91.7% { opacity: 1; transform: none; } 100% { opacity: 0; transform: none; } }
    @keyframes ld9 { 0%, 55% { opacity: 0; transform: translateY(calc(-16 * var(--u))); animation-timing-function: cubic-bezier(0.2, 0, 0, 1); } 65.5%, 91.7% { opacity: 1; transform: none; } 100% { opacity: 0; transform: none; } }
    @keyframes ldc { 0% { opacity: 0; } 68% { opacity: 1; } 73.6% { opacity: 0; } 79.2% { opacity: 1; } 91.7% { opacity: 1; animation-timing-function: linear; } 100% { opacity: 0; } }
    /* ready: the figure finishes (loadingscript), then the screen dissolves */
    #loading.loaded {
      animation: fade-out .1s ease-in-out;
      animation-fill-mode: forwards;
    }
    #loading.ld-out {
      animation: none;
      opacity: 0;
      pointer-events: none;
      transition: opacity 300ms cubic-bezier(0.4, 0, 1, 1) 50ms; /* duration-normal, timing-exit */
    }
    #loading.ld-out div.messaging {
      opacity: 0;
      transform: translateY(-54%) scale(0.985);
      transition: opacity 150ms cubic-bezier(0.4, 0, 1, 1), transform 300ms cubic-bezier(0.4, 0, 0.2, 1); /* duration-fast/normal, timing-exit/ease */
    }
    #loading.ld-out.ld-quick {
      transition: opacity 150ms linear;
    }
    #loading.ld-out.ld-quick div.messaging {
      transform: translateY(-54%);
      transition: opacity 150ms linear;
    }
    @keyframes fade-out {
      0% {
        opacity: 1;
      }
      99% {
        opacity: 0;
      }
      100% {
        opacity: 0;
      }
    }
    /* reduced motion: a still, built page and a quick fade */
    @media (prefers-reduced-motion: reduce) {
      #loading .ld-l,
      #loading .ld-caret {
        animation: none;
        opacity: 1;
        transform: none;
      }
    }
  </style>
<?php } ?>
  </head>
  <body>
<?php if ($installTokenNeedsEntry) { ?>
    <main class="install-token-required">
      <img src="./build/es6/node_modules/@haxtheweb/hax-app-installer/lib/hax.png" alt="Future Traveler, the HAX mascot" width="96" height="96">
      <h1>Install token required</h1>
      <p>This server was provisioned with an install token, so the installer is locked until you provide it.</p>
      <p>Open <code>install.php?install_token=&lt;token&gt;</code>, using the value in <code>_config/_installtoken.txt</code> on the server (your hosting provider may also have shown it to you).</p>
    </main>
<?php } else { ?>
    <section role="alert" id="loading" aria-busy="true">
    <div class="messaging">
      <div class="ld-fig" aria-hidden="true">
        <span class="ld-back" style="--x:78;--y:0;--w:168;--h:192"></span>
        <span class="ld-page" style="--x:66;--y:6;--w:168;--h:198"></span>
        <span class="ld-l ld-h ld1" style="--x:80;--y:22;--w:140;--h:16"></span>
        <span class="ld-l ld2" style="--x:80;--y:50;--w:132;--h:5"></span>
        <span class="ld-l ld3" style="--x:80;--y:61;--w:140;--h:5"></span>
        <span class="ld-l ld4" style="--x:80;--y:72;--w:96;--h:5"></span>
        <span class="ld-l ld-img ld5" style="--x:80;--y:90;--w:140;--h:56"></span>
        <span class="ld-l ld-thumb ld6" style="--x:80;--y:158;--w:42;--h:34"></span>
        <span class="ld-l ld7" style="--x:132;--y:160;--w:88;--h:5"></span>
        <span class="ld-l ld8" style="--x:132;--y:171;--w:88;--h:5"></span>
        <span class="ld-l ld9" style="--x:132;--y:182;--w:60;--h:5"></span>
        <span class="ld-caret" style="--x:196;--y:179;--w:2;--h:11"></span>
      </div>
      <h1>Loading...</h1>
    </div>
  </section>
    <hax-app-installer api-endpoint="install.php"></hax-app-installer>
    <script>
    // The same loading screen as the dashboard: the figure finishes, then the
    // screen dissolves as the installer fades in. Kept in step with index.php.
    var LOOP_MS = 3600; // one loop of the figure
    var BUILT_MS = 2850; // when, in a loop, the page is fully built
    var FINISH_MS = 400; // ready: the build wraps up in at most this long...
    var MAX_RATE = 8; // ...by playing faster, but never more than this
    var HOLD_MS = 100; // then rests on the built page this long
    var FAST_MS = 1200; // ready this soon after navigation: skip the show, fade quickly
    function finishFigure(figure, done) {
      var anims = figure.getAnimations({ subtree: true });
      if (!anims.length) {
        done();
        return;
      }
      var now = Number(anims[0].currentTime) || 0;
      var phase = now % LOOP_MS;
      // already built (resting or fading): go straight to the built page
      var left = phase >= BUILT_MS ? 0 : BUILT_MS - phase;
      var rate = Math.min(Math.max(left / FINISH_MS, 1), MAX_RATE);
      if (rate > 1) {
        anims.forEach(function (a) {
          if (a.updatePlaybackRate) {
            a.updatePlaybackRate(rate);
          } else {
            a.playbackRate = rate;
          }
        });
      }
      setTimeout(function () {
        anims.forEach(function (a) {
          a.currentTime = now - phase + BUILT_MS;
          a.pause();
        });
        setTimeout(done, HOLD_MS);
      }, left / rate);
    }
    function dissolveLoading(loadingEl, quick) {
      // .loaded is still how HAX says "ready" to themes; .ld-out is the fade
      loadingEl.classList.add('loaded', 'ld-out');
      if (quick) {
        loadingEl.classList.add('ld-quick');
      }
      loadingEl.setAttribute('aria-busy', 'false');
      setTimeout(function () {
        loadingEl.setAttribute('hidden', 'hidden');
          loadingEl.remove();
      }, quick ? 200 : 350);
    }
    function revealSite(loadingEl) {
      var figure = loadingEl.querySelector('.ld-fig');
      var quick =
        !figure ||
        !figure.getAnimations ||
        document.visibilityState === 'hidden' ||
        (globalThis.performance && globalThis.performance.now() < FAST_MS) ||
        !!(globalThis.matchMedia && globalThis.matchMedia('(prefers-reduced-motion: reduce)').matches);
      if (quick) {
        dissolveLoading(loadingEl, true);
      } else {
        finishFigure(figure, function () {
          dissolveLoading(loadingEl, false);
        });
      }
    }
    var installerRevealed = false;
    function revealInstaller() {
      if (installerRevealed) {
        return;
      }
      installerRevealed = true;
      var installer = document.querySelector('hax-app-installer');
      var loadingEl = document.querySelector('#loading');
      globalThis.requestAnimationFrame(function () {
        globalThis.requestAnimationFrame(function () {
          if (installer) {
            installer.classList.add('ready');
          }
          if (loadingEl) {
            revealSite(loadingEl);
          }
        });
      });
    }
    if (window.customElements && window.customElements.whenDefined) {
      window.customElements.whenDefined('hax-app-installer').then(function () {
        var installer = document.querySelector('hax-app-installer');
        var rendered = installer && installer.updateComplete ? installer.updateComplete : Promise.resolve();
        rendered.then(revealInstaller, revealInstaller);
      });
    }
    // never leave someone on the loading screen: a missing or broken build
    // still shows the page after a few seconds
    setTimeout(revealInstaller, 6000);
    </script>
    <script type="module">
      import "./build/es6/node_modules/@haxtheweb/hax-app-installer/hax-app-installer.js";
    </script>
<?php } ?>
  </body>
</html>
