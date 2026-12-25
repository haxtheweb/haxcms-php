<?php
/**
 * No API answer says where HAXcms is installed (haxtheweb/issues#3570). haxcms-nodejs's
 * test/api-conformance/path-leaks.conformance.test.cjs asks every route of a running server, this backend included
 * (.github/workflows/path-leaks.yml); these are the two places that did.
 */
use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/../../lib/JSONOutlineSchema.php';
include_once __DIR__ . '/../../lib/SystemStatusService.php';

class ServerPathInAnswersTest extends TestCase
{
    public function testAnOutlineNeverSaysWhereItsFileIs(): void
    {
        $dir = sys_get_temp_dir() . '/haxcms-path-' . bin2hex(random_bytes(4));
        mkdir($dir);
        try {
            $outline = new JSONOutlineSchema();
            $outline->file = "$dir/site.json";
            $outline->title = 'Demo';
            $this->assertStringNotContainsString(basename($dir), json_encode(['data' => $outline]));
            // still where it saves to, and still not in what it saves
            $outline->save();
            $saved = json_decode(file_get_contents("$dir/site.json"), true);
            $this->assertSame('Demo', $saved['title']);
            $this->assertArrayNotHasKey('file', $saved);
            $answer = json_decode(json_encode($outline), true);
            $this->assertSame(array_keys($saved), array_keys($answer), 'everything else is answered as before');
        } finally {
            @unlink("$dir/site.json");
            @rmdir($dir);
        }
    }

    public function testStatusNamesFoldersFromTheHAXcmsFolder(): void
    {
        $this->assertSame('_config', HAXCMSSystemStatusService::shownFolder('/srv/www/haxcms/_config', '/srv/www/haxcms'));
        $this->assertSame('_config/user/files', HAXCMSSystemStatusService::shownFolder('/srv/www/haxcms/_config/user/files/', '/srv/www/haxcms/'));
        $this->assertSame('_config', HAXCMSSystemStatusService::shownFolder('/home/pat/.haxcms/_config', '/srv/www/haxcms'));
        $this->assertSame('_config', HAXCMSSystemStatusService::shownFolder('/srv/www/haxcms-two/_config', '/srv/www/haxcms'));
        $rows = new ReflectionMethod(HAXCMSSystemStatusService::class, 'buildDirectoryStatusRow');
        $rows->setAccessible(true);
        $row = $rows->invoke(null, ['key' => 'x', 'title' => 'X', 'path' => '/nope-3570/_sites', 'shown' => '_sites'], []);
        $this->assertStringNotContainsString('nope-3570', json_encode($row));
    }

    /**
     * A host with display_errors on (DDEV, some shared hosting) prints PHP's warnings, file paths included, into the
     * answer. The path-leaks workflow runs on such a host; this keeps the switch ahead of everything that could warn.
     */
    public function testPhpsOwnMessagesNeverReachAnAnswer(): void
    {
        $bootstrap = file_get_contents(__DIR__ . '/../../bootstrapHAX.php');
        $off = strpos($bootstrap, "ini_set('display_errors', '0');");
        $this->assertNotFalse($off);
        $this->assertLessThan(strpos($bootstrap, 'include_once'), $off, 'before anything is loaded');
    }
}
