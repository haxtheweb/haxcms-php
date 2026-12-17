<?php
/**
 * The page cache from the command line (lib/PageCache.php).
 *
 *   php scripts/page-cache.php status [--json]
 *   php scripts/page-cache.php flush  [--json]
 *
 * flush makes every stored page of this install stop matching, for every
 * site and every HAXiam tenant on this code: the next visit to each page is
 * rendered fresh. Nothing is deleted; old entries age out on their own. It
 * works the same for disk and memory (APCu) storage, so it is safe to run
 * from a shell even when PHP-FPM keeps pages in memory.
 *
 * Run it as a user who can write the install's _config folder (the user the
 * web server writes files as, or the owner of _config):
 *   sudo -u www-data php scripts/page-cache.php flush
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require_once __DIR__ . '/../system/backend/php/lib/PageCache.php';

$args = array_slice($argv, 1);
$json = in_array('--json', $args, true);
$args = array_values(array_filter($args, function ($a) {
    return $a !== '--json';
}));
$command = isset($args[0]) ? $args[0] : '';
$code = dirname(__DIR__);

function haxcmsPageCacheOut($json, array $data, $text)
{
    if ($json) {
        print json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    }
    else {
        print $text . PHP_EOL;
    }
}

if ($command === 'status') {
    $settings = HAXCMSPageCache::settings($code, $code, getenv('HAXCMS_PAGE_CACHE'));
    $disk = HAXCMSPageCache::diskDirectory();
    $entries = 0;
    if (is_dir($disk)) {
        foreach ((array) @scandir($disk) as $shard) {
            if ($shard !== '.' && $shard !== '..' && is_dir($disk . '/' . $shard)) {
                $entries += HAXCMSPageCache::entryCount($disk . '/' . $shard);
            }
        }
    }
    $data = array(
        'enabled' => $settings['enabled'],
        'storage' => $settings['storage'],
        'diskDirectory' => $disk,
        'diskEntries' => $entries,
        'haxiam' => is_file($code . '/_config/IAM'),
    );
    haxcmsPageCacheOut($json, $data,
        'Page cache: ' . ($data['enabled'] ? 'on' : 'off') . ', storage ' . $data['storage'] . PHP_EOL
        . 'Disk folder: ' . $disk . ' (' . $entries . ' entries visible to this user)' . PHP_EOL
        . 'The web server can see a different folder if PHP-FPM sets HAXCMS_PAGE_CACHE_DIR or runs with a private /tmp.');
    exit(0);
}

if ($command === 'flush') {
    $ok = HAXCMSPageCache::flush($code);
    haxcmsPageCacheOut($json, array('flushed' => $ok), $ok
        ? 'Page cache flushed: every page is rendered fresh on its next visit.'
        : 'Could not flush: ' . $code . '/_config is missing or not writable by this user. Run as the owner of _config (e.g. sudo -u www-data).');
    exit($ok ? 0 : 1);
}

fwrite(STDERR, 'Usage: php scripts/page-cache.php status|flush [--json]' . PHP_EOL);
exit(2);
