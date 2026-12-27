<?php
use PHPUnit\Framework\TestCase;

/**
 * Files a plugin wrote into a site (HAXCMSPluginFiles): written when it is turned on, gone when it is turned off, and
 * nothing else touched, whatever its manifest declares. Mirrors haxcms-nodejs test/unit/plugin-files.test.cjs.
 */
class PluginFilesTest extends TestCase
{
    private $haxcms;
    private $root;

    protected function setUp(): void
    {
        if (!is_file(HAXCMSPluginEngine::defaultSpecDir() . '/schema/plugin.schema.json')) {
            $this->markTestSkipped('plugin spec not found (set HAXCMS_PLUGIN_SPEC_DIR)');
        }
        putenv('HAXCMS_PLUGIN_DIRS');
        $this->haxcms = $GLOBALS['HAXCMS'] ?? null;
        $this->root = HAXCMSPluginEngine::tempDir('haxcms-plugin-files-');
    }

    protected function tearDown(): void
    {
        $GLOBALS['HAXCMS'] = $this->haxcms;
        HAXCMSPluginSystem::configure([]);
        HAXCMSPluginSystem::reset();
        if ($this->root) {
            $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($all as $f) {
                $f->isDir() && !$f->isLink() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($this->root);
        }
    }

    private function put($path, $content)
    {
        @mkdir(dirname($path), 0775, true);
        file_put_contents($path, $content);
    }

    public function testAPluginsFilesComeWithItAndGoWithItAndNothingElseDoes(): void
    {
        $plugin = $this->root . '/_plugins/day-feed';
        $this->put("$plugin/plugin.yaml", implode("\n", [
            'specVersion: "0.1.0"',
            'id: day-feed',
            'uuid: 5c2e9f10-7b3a-4d58-9e61-2a7c4b8d0f13',
            'title: Day feed',
            'description: Writes a calendar file.',
            'version: 0.1.0',
            'category: content',
            'icon: icons:event',
            'license: Apache-2.0',
            'runtimes: [nodejs, php]',
            'entry:',
            '  nodejs: src/nodejs/index.js',
            '  php: src/php/Plugin.php',
            'staticCapable: true',
            'capabilities: ["output:managedFiles"]',
            'managedFiles:',
            '  - { path: day.ics, title: Days, type: text/calendar }',
            '  - day-*.json',
            '  - feeds/week.ics',
            '  - "rss.xml"',
            '  - "site.json"',
            '  - "page.html"',
            '  - "_config/*.json"',
            '  - "files/*.txt"',
            '  - ".git/config"',
            'hooks:',
            '  - name: rebuild.after',
            '',
        ]));
        $this->put("$plugin/src/nodejs/index.js", 'export default {};');
        $this->put("$plugin/src/php/Plugin.php", '<?php class DayFeedPlugin { public function rebuildAfter($ctx) {'
            . ' $ctx->files->writeManaged("day.ics", "BEGIN:VCALENDAR\nEND:VCALENDAR\n"); $ctx->files->writeManaged("day-1.json", "{}");'
            . ' $ctx->files->writeManaged("feeds/week.ics", "WEEK"); return $ctx->subject; } }');
        $dir = $this->root . '/_sites/demo';
        $this->put("$dir/site.json", json_encode([
            'id' => '7a2d3b4c-5e6f-4a70-8b9c-000000000077', 'title' => 'Demo', 'author' => '', 'description' => '',
            'license' => 'by-sa', 'metadata' => ['site' => ['name' => 'demo'], 'theme' => ['element' => 'clean-one']], 'items' => [],
        ]));
        $m = new JSONOutlineSchema();
        $m->load("$dir/site.json");
        $site = new stdClass();
        $site->directory = $this->root . '/_sites';
        $site->manifest = $m;
        $GLOBALS['HAXCMS'] = new class () {
            public $config = null;
            public function getDeploymentProfile()
            {
                return 'self-hosted-multi-site';
            }
        };
        HAXCMSPluginSystem::configure(['root' => $this->root]);
        $o = ['root' => $this->root, 'user' => HAXCMSPluginSystem::userRecord('admin')];
        // files that are not the plugin's, though its manifest names them
        $kept = ['rss.xml', 'page.html', '_config/mine.json', 'files/upload.txt', '.git/config', 'other.ics', 'day-notes.txt'];
        foreach ($kept as $file) {
            $this->put("$dir/$file", 'mine');
        }
        $this->put($this->root . '/outside.json', 'mine');
        symlink($this->root . '/outside.json', "$dir/day-link.json");

        $r = HAXCMSPluginSystem::enable($site, 'day-feed', $o);
        $this->assertSame(200, $r['status'], json_encode($r));
        foreach (['day.ics', 'day-1.json', 'feeds/week.ics'] as $file) {
            $this->assertFileExists("$dir/$file", 'written when it is turned on');
        }
        $this->put("$dir/day-old.json", 'from an earlier day');

        $r = HAXCMSPluginSystem::disable($site, 'day-feed', $o);
        $this->assertSame(200, $r['status'], json_encode($r));
        foreach (['day.ics', 'day-1.json', 'day-old.json', 'feeds/week.ics'] as $file) {
            $this->assertFileDoesNotExist("$dir/$file", 'gone when it is turned off');
        }
        foreach (array_merge($kept, ['site.json', 'day-link.json']) as $file) {
            $this->assertFileExists("$dir/$file");
        }
        $this->assertSame('mine', file_get_contents($this->root . '/outside.json'));

        $this->assertSame(200, HAXCMSPluginSystem::enable($site, 'day-feed', $o)['status']);
        $this->assertFileExists("$dir/day.ics", 'back when it is turned on again');
    }

    public function testWhatAPluginMayOwn(): void
    {
        foreach (['events.ics', 'data/list.json', 'a.b.csv'] as $file) {
            $this->assertTrue((bool) HAXCMSPluginFiles::pluginMayOwn($file), $file);
        }
        $never = [
            '', 'events', '.env', '_config/a.json', 'a/.git/x.json', '../a.json', 'a//b.json', 'a\\b.json', "a\0.json",
            'files/a.txt', 'Files/a.txt', 'pages/a/b.json', 'custom/a.js', 'x/a.json', 'site.json', 'RSS.xml',
            'index.html', 'a.php', 'a.PHP', 'a.phtml', "a.php\n",
        ];
        foreach ($never as $file) {
            $this->assertFalse((bool) HAXCMSPluginFiles::pluginMayOwn($file), json_encode($file));
        }
    }

    // ---- a package a plugin unpacked in the site (haxtheweb/issues#1611) ----

    private function packager(array $manifest = [], $status = 'active')
    {
        return (object) ['id' => 'scorm', 'status' => $status, 'manifest' => $manifest + ['id' => 'scorm', 'unpacksPackages' => true]];
    }

    public function testAPackageFileIsFoundOnlyInThePluginsOwnPackageFolder(): void
    {
        $at = "{$this->root}/files/haxcms-managed/packages";
        foreach (['scorm/a1/index.html', 'scorm/a1/media/clip.mp4', 'scorm/a1/data.bin', 'scorm/.hidden/x.js', 'other/index.html', 'scormy/index.html'] as $f) {
            $this->put("$at/$f", 'x');
        }
        $this->put("{$this->root}/files/loose.html", 'x');
        $this->put("{$this->root}/site.json", '{}');
        $p = $this->packager();
        $found = HAXCMSPluginFiles::packageFile($this->root, $p, 'a1/index.html');
        $this->assertSame(realpath("$at/scorm/a1/index.html"), $found['file']);
        $this->assertSame('text/html', $found['type']);
        $this->assertSame('video/mp4', HAXCMSPluginFiles::packageFile($this->root, $p, 'a1/media/clip.mp4')['type']);
        $this->assertSame('application/octet-stream', HAXCMSPluginFiles::packageFile($this->root, $p, 'a1/data.bin')['type']);
        foreach (['', 'a1', 'a1/', 'a1/none.html', '../other/index.html', '../scormy/index.html', 'a1/../../other/index.html', '../../../loose.html', '../../../../site.json', 'a1//index.html', '.hidden/x.js', 'a1\\index.html', '/a1/index.html'] as $bad) {
            $this->assertNull(HAXCMSPluginFiles::packageFile($this->root, $p, $bad), $bad);
        }
        foreach (['off' => $this->packager([], 'available'), 'inactive' => $this->packager([], 'inactive'), 'not said' => $this->packager(['unpacksPackages' => null]), 'another plugin' => $this->packager(['id' => 'log']), 'no id of its own' => $this->packager(['id' => '../packages/scorm']), 'none' => null] as $why => $plugin) {
            $this->assertNull(HAXCMSPluginFiles::packageFile($this->root, $plugin, 'a1/index.html'), $why);
        }
    }

    public function testALinkNeverLeadsOutOfThePackageFolder(): void
    {
        $at = "{$this->root}/files/haxcms-managed/packages/scorm";
        $this->put("$at/a/index.html", 'x');
        $this->put("{$this->root}/secret/key.txt", 'x');
        symlink("{$this->root}/secret", "$at/out");
        $this->assertNull(HAXCMSPluginFiles::packageFile($this->root, $this->packager(), 'out/key.txt'));
    }

    public function testAPackageAlwaysRunsInAnOriginOfItsOwn(): void
    {
        $headers = HAXCMSPluginFiles::packageHeaders('text/html');
        $this->assertStringStartsWith('sandbox allow-scripts ', $headers['Content-Security-Policy']);
        $this->assertStringNotContainsString('allow-same-origin', $headers['Content-Security-Policy']);
        $this->assertStringNotContainsString('allow-top-navigation', $headers['Content-Security-Policy']);
        $this->assertSame('nosniff', $headers['X-Content-Type-Options']);
        $this->assertSame('cross-origin', $headers['Cross-Origin-Resource-Policy']);
    }

    public function testAVideoIsSentInThePartsAsked(): void
    {
        $r = [HAXCMSPluginFiles::class, 'byteRange'];
        $this->assertNull($r(null, 100));
        $this->assertSame([0, 99], $r('bytes=0-', 100));
        $this->assertSame([10, 19], $r('bytes=10-19', 100));
        $this->assertSame([90, 99], $r('bytes=90-500', 100));
        $this->assertSame([95, 99], $r('bytes=-5', 100));
        $this->assertFalse($r('bytes=100-', 100));
        $this->assertNull($r('bytes=5-1', 100));
        $this->assertNull($r('bytes=0-1,5-6', 100));
        $this->assertNull($r('items=0-1', 100));
    }
}
