<?php
// Security (SEC-DEPLOY): CLI only; never executable over HTTP against live config.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/**
 * PHPUnit bootstrap for haxcms-php backend.
 *
 * The application loads lib/ classes via include_once (composer.json has no
 * PSR-4 autoload mapping for lib/), so we require the classes under test
 * explicitly here, mirroring how the standalone test scripts work. composer's
 * autoloader is also loaded for any third-party dependencies a class may need.
 */
$base = dirname(__DIR__);
require_once $base . '/vendor/autoload.php';
// per-test reset of request-scoped statics (registered in phpunit.xml)
require_once __DIR__ . '/ResetRequestStateExtension.php';

// Define HAXCMS_ROOT ONCE (process-global) at a TEMP root so no test ever
// points it at the real repo root. Several HAXCMSSite/Operations methods read
// HAXCMS_ROOT (newSite recurseCopies from HAXCMS_ROOT/system/boilerplate,
// cacheBusterHash reads HAXCMS_ROOT/.git, etc.) and some create symlinks
// relative to it (newSite symlinks ../../build, ../../dist, ../../node_modules
// into a site dir). If HAXCMS_ROOT were the real repo root, a test's rrmdir
// that followed those symlinks could delete the real build/dist/node_modules
// dirs. The temp root removes that risk entirely. The real boilerplate tree is
// symlinked in so newSite/addPage recurseCopy still finds the templates.
if (!defined('HAXCMS_ROOT')) {
    $haxcmsTestRoot = sys_get_temp_dir() . '/haxcms_phpunit_root_' . getmypid();
    if (!is_dir($haxcmsTestRoot)) {
        @mkdir($haxcmsTestRoot, 0777, true);
    }
    // Provision the boilerplate the production newSite/addPage code copies from.
    // $base = <repoRoot>/system/backend/php, so dirname($base, 3) = <repoRoot>,
    // and the real boilerplate lives at <repoRoot>/system/boilerplate.
    $systemLink = $haxcmsTestRoot . '/system';
    $realSystem = dirname($base, 3) . '/system';
    // Self-heal: a stale/broken symlink from a prior run must be replaced.
    if (is_link($systemLink)) {
        @unlink($systemLink);
    }
    if (!is_dir($systemLink)) {
        @symlink($realSystem, $systemLink);
    }
    define('HAXCMS_ROOT', $haxcmsTestRoot);
}

// Recursively include_once every PHP file under lib/ so any test can exercise
// any class without touching this shared bootstrap (avoids file contention
// across parallel test authors). include_once makes this idempotent; the
// procedural route handlers under */v1/ are function_exists-guarded so loading
// them at bootstrap is safe. HAXCMS.php's top-level $fileSystem global is
// benign. Operations.php loads the operations/*.php traits itself, but
// include_once keeps that idempotent.
$libDir = $base . '/lib';
$rit = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($libDir, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::LEAVES_ONLY
);
foreach ($rit as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $path = $file->getPathname();
    // lib/plugins/spec is a copy of haxtheweb/haxcms-plugins (haxtheweb/issues#3450): the spec's harness scripts and
    // its test plugins, loaded by the plugin engine when a case needs them, never as HAXcms code
    if (strpos($path, '/lib/plugins/spec/') !== false) {
        continue;
    }
    // Skip the operations/ traits and Operations.php itself: Operations.php
    // loads the traits in a specific order (MethodMap -> foreach trait file ->
    // OperationsMethods which `use`s them) that the alphabetical glob would
    // violate (OperationsMethods would load before its traits). Require
    // Operations.php last so its own ordering holds.
    if (strpos($path, '/operations/') !== false || substr($path, -strlen('Operations.php')) === 'Operations.php') {
        continue;
    }
    // Skip the procedural route-handler dirs (siteRoutes/v1, systemRoutes/v1):
    // several define the SAME function without a function_exists guard (e.g.
    // haxcmsSystemConvertDocxXmlToHtml in both convertDocxToHtml.php and
    // importDocx.php), so loading them all triggers a redeclare fatal. Pull in
    // the one class-based file we test (ExportConverters) explicitly below.
    if (strpos($path, '/siteRoutes/v1/') !== false || strpos($path, '/systemRoutes/v1/') !== false) {
        continue;
    }
    require_once $path;
}
// Load Operations.php last so it pulls in the operations/ traits in order.
require_once $base . '/lib/Operations.php';
// Class-based file that lives under a skipped procedural dir.
require_once $base . '/lib/siteRoutes/v1/ExportConverters.php';

// Route tests run with no HAXcms cache and count link-check / block-change
// budgets within this one process (production refuses instead, SEC-RATELIMIT).
if (class_exists('LinkChecker', false)) {
    LinkChecker::$noStoreBudgetMode = 'memory';
}
