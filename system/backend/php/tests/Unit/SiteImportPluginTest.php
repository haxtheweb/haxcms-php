<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/systemRoutes/v1/imports/convertPluginToSite.php';

/**
 * POST /system/api/v1/site/import/:platform runs an enabled import.platform plugin (haxtheweb/issues#3364): the
 * platform is the plugin's id or the id without "importer-". Uses importer-hugo from the plugin spec this backend
 * carries and the synthetic zip from its own executable case. Mirrors haxcms-nodejs test/unit/site-import-plugin.test.cjs.
 */
class SiteImportPluginTest extends TestCase
{
    private $spec;
    private $root;
    private $savedHaxcms;
    private $hadHaxcms;

    protected function setUp(): void
    {
        $this->spec = HAXCMSPluginEngine::defaultSpecDir();
        if (!is_file($this->spec . '/optional-plugins/importer-hugo/plugin.yaml')) {
            $this->markTestSkipped('the plugin spec this backend carries has no importer-hugo');
        }
        $this->root = HAXCMSPluginEngine::tempDir('haxcms-site-import-plugin-');
        mkdir($this->root . '/_config', 0775, true);
        HAXCMSPluginSystem::configure(['root' => $this->root]);
        putenv('HAXCMS_PLUGIN_DIRS');
        // the bulk-import staging root is under HAXcms's config folder
        $this->hadHaxcms = array_key_exists('HAXCMS', $GLOBALS);
        $this->savedHaxcms = $this->hadHaxcms ? $GLOBALS['HAXCMS'] : null;
        $GLOBALS['HAXCMS'] = (object) ['configDirectory' => $this->root . '/_config'];
        $_FILES = [];
    }

    protected function tearDown(): void
    {
        putenv('HAXCMS_PLUGIN_DIRS');
        HAXCMSPluginSystem::configure([]);
        if ($this->hadHaxcms) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        $_FILES = [];
        if ($this->root) {
            $this->rrmdir($this->root);
        }
    }

    private function rrmdir($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $n) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            $p = "$dir/$n";
            is_dir($p) && !is_link($p) ? $this->rrmdir($p) : @unlink($p);
        }
        @rmdir($dir);
    }

    /** importer-hugo and the helpers it depends on, on as development folders */
    private function enableHugo(): void
    {
        $core = $this->spec . '/optional-plugins';
        putenv('HAXCMS_PLUGIN_DIRS=' . implode(PATH_SEPARATOR, ["$core/import-frontmatter", "$core/import-source", "$core/importer-hugo"]));
        HAXCMSPluginSystem::reset();
    }

    /** the field-notes.zip fixture from importer-hugo's own executable case */
    private function hugoZip(): string
    {
        $yaml = (string) file_get_contents($this->spec . '/optional-plugins/importer-hugo/tests/cases/hugo.yaml');
        $this->assertSame(1, preg_match('/name: field-notes\.zip, data: "([^"]+)"/', $yaml, $m));
        return base64_decode($m[1]);
    }

    private function upload(string $name, string $bytes): void
    {
        $file = $this->root . '/upload-' . $name;
        file_put_contents($file, $bytes);
        $_FILES = ['upload' => ['name' => $name, 'tmp_name' => $file, 'size' => strlen($bytes), 'error' => UPLOAD_ERR_OK]];
    }

    private function import(string $platform, array $body = []): array
    {
        $context = new PluginImportDispatcherContext($platform, $body);
        $dispatcher = include __DIR__ . '/../../lib/systemRoutes/v1/siteImport.php';
        ob_start();
        try {
            $dispatcher($context);
        } finally {
            $printed = ob_get_clean();
        }
        $response = json_decode($printed, true);
        $this->assertIsArray($response, $printed);
        return $response;
    }

    public function testAnImporterThatIsNotEnabledIsNotAPlatform(): void
    {
        $this->upload('field-notes.zip', $this->hugoZip());
        $response = $this->import('hugo');
        $this->assertSame(400, $response['status']);
        $this->assertSame('Unsupported import platform "hugo"', $response['data']['error']);
    }

    public function testEnabledItImportsAnUploadedZipByItsIdOrItsShortName(): void
    {
        $this->enableHugo();
        foreach (['hugo', 'importer-hugo'] as $platform) {
            $this->upload('field-notes.zip', $this->hugoZip());
            $response = $this->import($platform);
            $this->assertSame(200, $response['status'], json_encode($response));
            $data = $response['data'];
            $this->assertSame('importer-hugo', $data['importer']);
            // a site from an uploaded file is named after the file; the source's title comes back as site.title
            $this->assertSame('field-notes', $data['filename']);
            $this->assertSame('Field Notes', $data['site']['title']);
            $this->assertGreaterThan(3, count($data['items']));
            $this->assertSame('Welcome', $data['items'][0]['title']);
            // files the plugin hands over as data are staged for createSite
            $this->assertGreaterThanOrEqual(3, count($data['files']), json_encode($data['files']));
            foreach ($data['files'] as $staged) {
                $this->assertFileExists($staged);
            }
        }
    }

    public function testAHiddenHelperNeverAnswersAndTheDeclaredInputsAreTheOnlyOnesTaken(): void
    {
        $this->enableHugo();
        $hidden = $this->import('import-source', ['url' => 'https://github.com/haxtheweb/haxcms-plugins']);
        $this->assertSame(400, $hidden['status']);
        $this->assertSame('Unsupported import platform "import-source"', $hidden['data']['error']);
        $this->upload('notes.txt', 'hello');
        $wrongType = $this->import('hugo');
        $this->assertSame(400, $wrongType['status']);
        $this->assertSame('INPUT', $wrongType['data']['reason']);
        $_FILES = [];
        $nothing = $this->import('hugo');
        $this->assertSame(400, $nothing['status']);
        $this->assertSame('INPUT', $nothing['data']['reason']);
    }

    public function testWhatTheImporterSaysIsWrongComesBackAsA422WithItsMessage(): void
    {
        $this->enableHugo();
        $this->upload('empty.zip', 'not a zip');
        $response = $this->import('hugo');
        $this->assertSame(422, $response['status']);
        $this->assertNotEmpty($response['data']['error']);
    }

    private function inspect(string $platform, array $body = []): array
    {
        $context = new PluginImportDispatcherContext($platform, $body);
        $route = include __DIR__ . '/../../lib/systemRoutes/v1/siteImportInspect.php';
        ob_start();
        try {
            $route($context);
        } finally {
            $printed = ob_get_clean();
        }
        $response = json_decode($printed, true);
        $this->assertIsArray($response, $printed);
        return $response;
    }

    private function stagedCount(): int
    {
        $root = haxcms_import_get_staging_root();
        return is_dir($root) ? count(array_diff(scandir($root), ['.', '..'])) : 0;
    }

    public function testInspectCountsWhatAnImporterWouldBringOverWithNoContentAndNothingStaged(): void
    {
        $this->enableHugo();
        $before = $this->stagedCount();
        $this->upload('field-notes.zip', $this->hugoZip());
        $response = $this->inspect('hugo');
        $this->assertSame(200, $response['status'], json_encode($response));
        $data = $response['data'];
        $this->assertTrue($data['counted']);
        $this->assertSame('importer-hugo', $data['importer']);
        $this->assertSame('field-notes', $data['filename']);
        $this->assertSame('Field Notes', $data['title']);
        $this->assertSame(['pages' => 9, 'files' => 3], $data['kinds']);
        $this->assertSame('Welcome', $data['outline'][0]['title']);
        $this->assertSame(['Second Walk', 'First Walk'], array_column($data['outline'][1]['children'], 'title'));
        $this->assertContains('not converted: shortcode:notice (1)', $data['warnings']);
        $this->assertStringNotContainsString('<p>', json_encode($response));
        $this->assertArrayNotHasKey('items', $data);
        $this->assertArrayNotHasKey('files', $data);
        $this->assertSame($before, $this->stagedCount(), 'nothing staged');
    }

    public function testInspectCorePlatformsDoNotCountAheadAndUnknownNamesAndRefusedInputAnswerAsTheImportDoes(): void
    {
        $this->enableHugo();
        $core = $this->inspect('wordpress', ['url' => 'https://example.org']);
        $this->assertSame(['status' => 200, 'data' => ['importer' => null, 'filename' => null, 'counted' => false]], $core);
        $unknown = $this->inspect('myspace');
        $this->assertSame(400, $unknown['status']);
        $this->assertSame('Unsupported import platform "myspace"', $unknown['data']['error']);
        $this->upload('notes.txt', 'hello');
        $wrongType = $this->inspect('hugo');
        $this->assertSame(400, $wrongType['status']);
        $this->assertSame('INPUT', $wrongType['data']['reason']);
    }

    public function testInspectWhatTheImporterSaysIsWrongComesBackAsA422(): void
    {
        $this->enableHugo();
        $this->upload('empty.zip', 'not a zip');
        $response = $this->inspect('hugo');
        $this->assertSame(422, $response['status']);
        $this->assertNotEmpty($response['data']['error']);
    }

    /** a zip written the way any zip tool does: [name => bytes], deflated */
    private function zip(array $entries): string
    {
        $local = ''; $central = '';
        foreach ($entries as $name => $data) {
            $comp = gzdeflate($data);
            $off = strlen($local);
            $crc = crc32($data);
            $local .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 8, 0, 0, $crc, strlen($comp), strlen($data), strlen($name), 0) . $name . $comp;
            $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 8, 0, 0, $crc, strlen($comp), strlen($data), strlen($name), 0, 0, 0, 0, 0, $off) . $name;
        }
        return $local . $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), strlen($central), strlen($local), 0);
    }

    /**
     * ctx->archive->extract (spec/13): a package written under a site folder, entry by entry under the per-entry
     * guards. Invariant: an entry that is absolute, uses a backslash, climbs out, has a dot part, carries an
     * extension a server may run or a character a site file may not is left out (never renamed) and nothing is
     * written for it; it needs files:write; the folder follows the site file rules. Parity: the reference engine's
     * tests/check-zip.mjs (haxcms-plugins).
     */
    public function testArchiveExtractWritesAPackageUnderASiteFolderAndLeavesOutWhatASiteFileMayNotBe(): void
    {
        $photo = random_bytes(700 * 1024);
        $zip = $this->zip([
            'imsmanifest.xml' => '<manifest/>',
            'content/index.html' => '<p>hi</p>',
            'content/img/photo.jpg' => $photo,
            '../escape.html' => 'x',
            '/abs.html' => 'x',
            'content/.htaccess' => 'x',
            '__MACOSX/._index.html' => 'x',
            'content/run.php' => 'x',
            'content/shell.php.jpg' => 'x',
            'content/My Image.png' => 'x',
            "content\\win.html" => 'x',
        ]);
        $path = tempnam(sys_get_temp_dir(), 'hxz');
        file_put_contents($path, $zip);
        $siteDir = sys_get_temp_dir() . '/hax-extract-' . bin2hex(random_bytes(4));
        mkdir($siteDir);
        try {
            $plan = HAXCMSPluginEngine::planZipExtract(['path' => $path], 'files/scorm/abc');
            $this->assertSame(['files/scorm/abc/imsmanifest.xml', 'files/scorm/abc/content/index.html', 'files/scorm/abc/content/img/photo.jpg'], array_column($plan['write'], 'path'));
            $why = array_column($plan['skipped'], 'reason', 'entry');
            $this->assertMatchesRegularExpression('/leaves the folder/', $why['../escape.html']);
            $this->assertMatchesRegularExpression('/absolute/', $why['/abs.html']);
            $this->assertMatchesRegularExpression('/dot/', $why['content/.htaccess']);
            $this->assertMatchesRegularExpression('/dot/', $why['__MACOSX/._index.html']);
            $this->assertMatchesRegularExpression('/server may run/', $why['content/run.php']);
            $this->assertMatchesRegularExpression('/server may run/', $why['content/shell.php.jpg']);
            $this->assertMatchesRegularExpression('/character/', $why['content/My Image.png']);
            $this->assertMatchesRegularExpression('/backslash/', $why["content\\win.html"]);
            try {
                HAXCMSPluginEngine::planZipExtract(['path' => $path], 'files/scorm/abc', ['maxTotalBytes' => 1024]);
                $this->fail('a package past maxTotalBytes is refused');
            } catch (RuntimeException $e) {
                $this->assertMatchesRegularExpression('/expands beyond 1024 bytes/', $e->getMessage());
            }

            $engine = (new ReflectionClass(HAXCMSPluginEngine::class))->newInstanceWithoutConstructor();
            $engine->site = ['path' => $siteDir];
            $writer = (object) ['id' => 'fx', 'manifest' => ['capabilities' => ['files:write']]];
            $out = $engine->extractToSite($writer, ['path' => $path], ['to' => 'files/scorm/abc']);
            $this->assertSame(strlen($photo), $out['files']['files/scorm/abc/content/img/photo.jpg']);
            $this->assertSame($photo, file_get_contents("$siteDir/files/scorm/abc/content/img/photo.jpg"));
            $this->assertCount(8, $out['skipped']);
            $this->assertFileDoesNotExist("$siteDir/files/escape.html");
            $this->assertFileDoesNotExist("$siteDir/files/scorm/abc/content/run.php");

            // a zip already in the site is an archive source, read in place with files:read and the path rules
            copy($path, "$siteDir/files/pkg.zip");
            $this->assertSame(['path' => "$siteDir/files/pkg.zip"], $engine->archiveSource($writer, ['file' => 'files/pkg.zip']));
            $this->assertCount(11, HAXCMSPluginEngine::listZip($engine->archiveSource($writer, ['file' => 'files/pkg.zip'])));
            try {
                $engine->archiveSource($writer, ['file' => '../outside.zip']);
                $this->fail('a site file source outside files/ is refused');
            } catch (RuntimeException $e) {
                $this->assertMatchesRegularExpression('/files\//', $e->getMessage());
            }
            $reader = (object) ['id' => 'fx', 'manifest' => ['capabilities' => []]];
            foreach ([[$reader, 'files/scorm/x', '/files:write/'], [$writer, 'files/../x', '/files\//'], [$writer, 'files/.hidden', '/dot/']] as [$p, $to, $re]) {
                try {
                    $engine->extractToSite($p, ['path' => $path], ['to' => $to]);
                    $this->fail("extract to $to is refused");
                } catch (RuntimeException $e) {
                    $this->assertMatchesRegularExpression($re, $e->getMessage());
                }
            }
        } finally {
            @unlink($path);
            exec('rm -rf ' . escapeshellarg($siteDir));
        }
    }

    public function testTheEngineReadsListsAndCopiesOutOfAnArchiveByHandleUnderThePerEntryGuards(): void
    {
        $photo = random_bytes(700 * 1024);
        $zip = $this->zip(['site/index.md' => "# Hello\n", 'site/img/photo.jpg' => $photo]);
        $path = tempnam(sys_get_temp_dir(), 'hxz');
        file_put_contents($path, $zip);
        $handle = HAXCMSPluginEngine::registerUpload($path);
        try {
            // an upload handle, a [data] file entry and base64 read the same
            $byHandle = HAXCMSPluginEngine::readZip(['name' => 'site.zip', 'upload' => $handle], ['match' => '\.md$']);
            $this->assertSame(['site/index.md' => "# Hello\n"], $byHandle);
            $this->assertSame($byHandle, HAXCMSPluginEngine::readZip(['name' => 'site.zip', 'data' => base64_encode($zip)], ['match' => '\.md$']));
            $this->assertSame($byHandle, HAXCMSPluginEngine::readZip(base64_encode($zip), ['match' => '\.md$']));
            // list names and sizes, nothing decompressed
            $this->assertSame(['site/index.md' => 8, 'site/img/photo.jpg' => strlen($photo)], HAXCMSPluginEngine::listZip(['upload' => $handle]));
            // one entry copied out a part at a time, byte for byte
            $dest = tempnam(sys_get_temp_dir(), 'hxo');
            $this->assertSame(strlen($photo), HAXCMSPluginEngine::extractZipEntry(['path' => $path], 'site/img/photo.jpg', $dest));
            $this->assertSame($photo, file_get_contents($dest));
            @unlink($dest);
        } finally {
            HAXCMSPluginEngine::forgetUpload($handle);
            @unlink($path);
        }
        $this->assertSame(0, HAXCMSPluginEngine::uploadCount());
        // a zip bomb is refused on the entry; listing it is harmless
        $bomb = $this->zip(['bomb.bin' => str_repeat("\0", 8 * 1024 * 1024)]);
        $this->assertSame(['bomb.bin' => 8 * 1024 * 1024], HAXCMSPluginEngine::listZip(base64_encode($bomb)));
        try {
            HAXCMSPluginEngine::readZip(base64_encode($bomb));
            $this->fail('a zip bomb was read');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('zip bomb', $e->getMessage());
        }
        try {
            HAXCMSPluginEngine::readZip(['upload' => 'gone']);
            $this->fail('an unknown handle was read');
        } catch (RuntimeException $e) {
            $this->assertSame('the uploaded file is no longer available', $e->getMessage());
        }
    }

    private function bigFilesSite(string $big): string
    {
        return $this->zip([
            'site/hugo.toml' => "title = \"Big Files\"\n",
            'site/content/_index.md' => "---\ntitle: Home\n---\n[The handbook](/handbook.pdf) and [the bomb](/bomb.pdf)\n",
            'site/static/handbook.pdf' => $big,
            'site/static/bomb.pdf' => "%PDF-1.4\n" . str_repeat("\0", 8 * 1024 * 1024),
        ]);
    }

    /** A gzipped tar of [name => bytes], as Moodle and tar write one; a value of null is a link. */
    private function tarGz(array $entries): string
    {
        $tar = '';
        foreach ($entries as $name => $bytes) {
            $h = str_pad((string) $name, 100, "\0") . "0000644\0" . "0000000\0" . "0000000\0" . sprintf("%011o\0", strlen((string) $bytes)) . "00000000000\0" . '        ' . ($bytes === null ? '2' : '0') . str_repeat("\0", 100) . "ustar\0" . '00';
            $h = str_pad($h, 512, "\0");
            $h = substr_replace($h, sprintf("%06o\0 ", array_sum(unpack('C*', $h))), 148, 8);
            $tar .= $h . $bytes . str_repeat("\0", (512 - strlen((string) $bytes) % 512) % 512);
        }
        return gzencode($tar . str_repeat("\0", 1024));
    }

    /** @param array<string, string> $entries */
    private function zipOf(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'hxz');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($entries as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);
        return $bytes;
    }

    /** haxtheweb/issues#3585: a Notion export is a zip of zips, and core copies files out of the inner ones */
    public function testAnArchiveInTheArchiveIsReadAndCopiedOutOfLikeOne(): void
    {
        $left = function () {
            return count((array) glob(sys_get_temp_dir() . '/hax-archive-*'));
        };
        $before = $left();
        $photo = random_bytes(300 * 1024);
        $path = tempnam(sys_get_temp_dir(), 'hxz');
        file_put_contents($path, $this->zipOf(['Part-1.zip' => $this->zipOf(['a.md' => '# A', 'a.jpg' => $photo]), 'in.tgz' => $this->tarGz(['b.jpg' => 'two']), 'top.jpg' => 'top', 'bad.zip' => 'no']));
        $handle = HAXCMSPluginEngine::registerUpload($path);
        try {
            $ctx = new HAXCMSPluginCtxArchive();
            $file = ['name' => 'a.zip', 'upload' => $handle];
            $this->assertSame(['a.md' => '# A'], $ctx->read($file + ['inside' => 'Part-1.zip'], ['match' => '\.md$']));
            $this->assertSame(['b.jpg' => 3], $ctx->list($file + ['inside' => 'in.tgz']));
            $this->assertCount(4, $ctx->list($file));
            $staged = haxcmsImportStageArchiveEntries($path, [['entry' => 'b.jpg', 'inside' => 'in.tgz', 'name' => 'b.jpg'], ['entry' => 'top.jpg', 'name' => 't.jpg'], ['entry' => 'a.jpg', 'inside' => 'Part-1.zip', 'name' => 'a.jpg'], ['entry' => 'gone.jpg', 'inside' => 'Part-1.zip', 'name' => 'g.jpg'], ['entry' => 'x.jpg', 'inside' => 'bad.zip', 'name' => 'x.jpg'], ['entry' => 'x.jpg', 'inside' => 'none.zip', 'name' => 'y.jpg']]);
            $this->assertSame(['two', 'top', $photo], array_map(function ($i) use ($staged) {
                return file_get_contents($staged[$i]['path']);
            }, [0, 1, 2]));
            $this->assertSame([['problem' => 'the archive has no entry gone.jpg'], ['problem' => 'not a zip archive'], ['problem' => 'the archive has no entry none.zip']], array_slice($staged, 3));
            foreach ([0, 1, 2] as $i) {
                unlink($staged[$i]['path']);
            }
            // an importer's answer as core takes it
            [$files, $warnings] = haxcmsImportPluginFiles([['path' => 'files/a.jpg', 'entry' => 'a.jpg', 'inside' => 'Part-1.zip'], ['path' => 'files/n.jpg', 'entry' => 'a.jpg']], $path);
            $this->assertSame(['a.jpg'], array_keys($files));
            $this->assertSame('n.jpg', $warnings[0]['file']);
            unlink($files['a.jpg']);
        } finally {
            HAXCMSPluginEngine::forgetUpload($handle);
            @unlink($path);
        }
        $this->assertSame($before, $left(), 'no temporary copy is left behind');
    }

    /** haxtheweb/issues#3585: a Moodle backup is one of these, and core copies its files out in one pass */
    public function testAGzippedTarIsReadListedAndCopiedOutOfLikeAZip(): void
    {
        $photo = random_bytes(700 * 1024);
        $path = tempnam(sys_get_temp_dir(), 'hxt');
        file_put_contents($path, $this->tarGz(['./course.xml' => '<course/>', 'files/photo.jpg' => $photo, 'files/link' => null, '../up.txt' => 'no', 'files/x.php' => 'no']));
        $handle = HAXCMSPluginEngine::registerUpload($path);
        try {
            $this->assertSame(['course.xml' => '<course/>'], HAXCMSPluginEngine::readArchive(['name' => 'a.mbz', 'upload' => $handle], ['match' => '\.xml$']));
            $this->assertSame(['course.xml' => 9, 'files/photo.jpg' => strlen($photo)], HAXCMSPluginEngine::listArchive(['upload' => $handle], ['match' => '(xml|jpg|link)$']));
            $plan = HAXCMSPluginEngine::planArchiveExtract(['path' => $path], 'files/x');
            $this->assertSame(['files/x/course.xml', 'files/x/files/photo.jpg'], array_column($plan['write'], 'path'));
            $this->assertSame(['../up.txt', 'files/x.php'], array_column($plan['skipped'], 'entry'));
            // what core does with an importer's files: every one of them staged, the missing one named
            $staged = haxcmsImportStageArchiveEntries($path, [['entry' => 'files/photo.jpg', 'name' => 'a.jpg'], ['entry' => 'files/gone.jpg', 'name' => 'b.jpg'], ['entry' => 'files/photo.jpg', 'name' => 'c.jpg']]);
            $this->assertSame($photo, file_get_contents($staged[0]['path']));
            $this->assertSame($photo, file_get_contents($staged[2]['path']));
            $this->assertNotSame($staged[0]['path'], $staged[2]['path']);
            $this->assertSame(0600, fileperms($staged[0]['path']) & 0777);
            $this->assertSame(['problem' => 'the archive has no entry files/gone.jpg'], $staged[1]);
            unlink($staged[0]['path']);
            unlink($staged[2]['path']);
            $this->assertSame([['problem' => 'no uploaded archive to copy it from']], haxcmsImportStageArchiveEntries(null, [['entry' => 'a', 'name' => 'a.jpg']]));
        } finally {
            HAXCMSPluginEngine::forgetUpload($handle);
            @unlink($path);
        }
        // the whole stream is held to the limits, whatever was asked for
        $whole = $this->tarGz(['zeros' => str_repeat("\0", 8 * 1024 * 1024)]);
        $small = $this->tarGz(['a' => 'one', 'b' => 'two']);
        foreach ([[$whole, ['match' => '^none$'], 'zip bomb'], [substr($small, 0, 40), [], 'damaged or cut short'], [gzencode('no tar'), [], 'not a tar archive'], [$small, ['maxEntries' => 1], 'more than 1 entries'], [$small, ['maxBytes' => 4], 'beyond 4 bytes'], [$small, ['maxEntryBytes' => 2], 'larger than 2 bytes']] as [$bytes, $opts, $says]) {
            try {
                HAXCMSPluginEngine::readArchive(base64_encode($bytes), $opts);
                $this->fail("read, not refused: $says");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($says, $e->getMessage());
            }
        }
    }

    public function testAnUploadIsHandedOverByHandleAndMediaIsCopiedOutOfTheArchive(): void
    {
        $this->enableHugo();
        $big = '%PDF-1.4' . "\n" . random_bytes(6 * 1024 * 1024);
        $this->upload('big-files.zip', $this->bigFilesSite($big));
        $response = $this->import('hugo');
        $this->assertSame(200, $response['status'], json_encode($response));
        $data = $response['data'];
        // the entry, byte for byte, staged where createSite takes it from
        $this->assertArrayHasKey('handbook.pdf', $data['files']);
        $this->assertSame(hash('sha256', $big), hash_file('sha256', $data['files']['handbook.pdf']));
        // a zip bomb entry is refused and reported, never written; no server path in the message
        $this->assertArrayNotHasKey('bomb.pdf', $data['files']);
        $bomb = array_values(array_filter($data['warnings'] ?? [], function ($w) { return strpos($w['message'], 'bomb.pdf') === 0; }));
        $this->assertCount(1, $bomb, json_encode($data['warnings'] ?? null));
        $this->assertStringContainsString('zip bomb', $bomb[0]['message']);
        $this->assertStringNotContainsString($this->root, $bomb[0]['message']);
        // the handle is forgotten once the plugin has answered
        $this->assertSame(0, HAXCMSPluginEngine::uploadCount());
    }

    public function testThePluginIsGivenAHandleNotTheBytes(): void
    {
        $this->enableHugo();
        $this->upload('big-files.zip', $this->bigFilesSite('%PDF-1.4' . "\n"));
        list($h, $importer, $title, $input) = haxcmsImportPluginRequest(new PluginImportDispatcherContext('hugo', []), 'hugo');
        $this->assertSame('importer-hugo', $importer['id']);
        $this->assertSame('big-files.zip', $input['files'][0]['name']);
        $this->assertIsString($input['files'][0]['upload']);
        $this->assertSame(filesize($_FILES['upload']['tmp_name']), $input['files'][0]['size']);
        $this->assertArrayNotHasKey('data', $input['files'][0]);
        haxcmsImportForgetUploads($input);
        $this->assertSame(0, HAXCMSPluginEngine::uploadCount());
    }

    public function testElmslnIsThePluginOffUntilEnabledThenImportsAndCounts(): void
    {
        $off = $this->import('elmsln', ['repoUrl' => 'https://courses.example.edu/sites/bio101']);
        $this->assertSame(400, $off['status']);
        $this->assertSame('Unsupported import platform "elmsln"', $off['data']['error']);
        $core = $this->spec . '/optional-plugins';
        putenv('HAXCMS_PLUGIN_DIRS=' . "$core/importer-elmsln");
        HAXCMSPluginSystem::reset();
        $h = HAXCMSPluginSystem::systemHost(['user' => HAXCMSPluginSystem::activeUser()]);
        // the network stays shut: the plugin's guarded fetch is answered here
        $h->liveNetwork = false;
        $site = 'https://courses.example.edu/sites/bio101';
        $h->fetchFakes = [
            "$site/site.json" => ['status' => 200, 'body' => [
                'title' => 'Biology 101', 'metadata' => ['site' => ['name' => 'bio101']],
                'items' => [
                    ['id' => 'a', 'title' => 'Welcome', 'location' => 'pages/welcome/index.html'],
                    ['id' => 'b', 'title' => 'Lab', 'location' => 'pages/lab/index.html', 'parent' => 'a', 'metadata' => ['files' => [['url' => 'files/lab.pdf']]]],
                ],
            ]],
            "$site/pages/welcome/index.html" => ['status' => 200, 'body' => '<p>Hello.</p>'],
            "$site/pages/lab/index.html" => ['status' => 200, 'body' => '<p>Lab day.</p>'],
        ];
        $res = $this->import('elmsln', ['repoUrl' => $site]);
        $this->assertSame(200, $res['status'], json_encode($res));
        $this->assertSame('importer-elmsln', $res['data']['importer']);
        $this->assertSame([['Welcome', null, '<p>Hello.</p>'], ['Lab', 'item-1', '<p>Lab day.</p>']], array_map(function ($i) { return [$i['title'], $i['parent'], $i['content']]; }, $res['data']['items']));
        $this->assertSame(['lab.pdf' => "$site/files/lab.pdf"], $res['data']['files']);
        $counted = $this->inspect('elmsln', ['url' => $site]);
        $this->assertSame(['pages' => 2, 'files' => 1], $counted['data']['kinds']);
        $this->assertSame([['title' => 'Welcome', 'children' => [['title' => 'Lab']]]], $counted['data']['outline']);
    }

    // ---- choosing what an import brings over (include, haxtheweb/issues#3585) ----

    /** An importer that says which kinds can be chosen, and answers with the include it was given; and importer-cartridge. */
    private function enableChoosers(): void
    {
        $dir = __DIR__ . '/../fixtures/importer-chooser';
        putenv('HAXCMS_PLUGIN_DIRS=' . implode(PATH_SEPARATOR, [$this->spec . '/optional-plugins/importer-cartridge', $dir]));
        HAXCMSPluginSystem::reset();
    }

    private function titles(array $response): array
    {
        $this->assertSame(200, $response['status'], json_encode($response));
        return array_column($response['data']['items'], 'title');
    }

    public function testOnlyTheKindsNamedComeOverFromAListOrFromFormText(): void
    {
        $this->enableChoosers();
        $cartridge = (string) file_get_contents($this->spec . '/optional-plugins/importer-cartridge/tests/fixtures/canvas-no-modules.imscc');
        $this->upload('course.imscc', $cartridge);
        $this->assertContains('Introduce yourself', $this->titles($this->import('cartridge')));
        foreach ([['syllabus', 'assignment'], 'syllabus, assignment', 'syllabus,assignment,syllabus'] as $include) {
            $this->upload('course.imscc', $cartridge);
            $this->assertSame(['Syllabus', 'Assignments', 'Lab report', 'Essay'], $this->titles($this->import('cartridge', ['include' => $include])));
        }
    }

    public function testNothingNamedIsEverythingAndTheImporterIsNotHandedAnInclude(): void
    {
        $this->enableChoosers();
        foreach ([[], ['include' => ''], ['include' => null]] as $body) {
            $this->assertSame(['null'], $this->titles($this->import('chooser', ['url' => 'https://example.org'] + $body)));
        }
    }

    public function testAnIncludeThatIsNotAListOfKindsIsRefusedForTheImportAndTheCount(): void
    {
        $this->enableChoosers();
        $tooMany = array_map(function ($i) { return 'k' . $i; }, range(0, 50));
        foreach (['quiz,', '../quiz', ['quiz', 7], ['quiz' => true], 7, $tooMany] as $include) {
            foreach (['import', 'inspect'] as $run) {
                $response = $this->$run('chooser', ['url' => 'https://example.org', 'include' => $include]);
                $this->assertSame(400, $response['status'], json_encode($include));
                $this->assertStringContainsString('`include` must be a list', $response['data']['error']);
            }
        }
    }

    public function testTheCountSaysWhichKindsCanBeChosenOnlyOnesThatWereCounted(): void
    {
        $this->enableChoosers();
        $data = $this->inspect('chooser', ['url' => 'https://example.org'])['data'];
        $this->assertSame(['page' => 3, 'quiz' => 2, 'files' => 1], $data['kinds']);
        $this->assertSame(['page', 'quiz'], $data['selectable']);
    }

    public function testAnImporterWithNothingToChooseFromHasNoSelectable(): void
    {
        $this->enableHugo();
        $this->upload('field-notes.zip', $this->hugoZip());
        $data = $this->inspect('hugo')['data'];
        $this->assertTrue($data['counted']);
        $this->assertArrayNotHasKey('selectable', $data);
    }

    /** haxtheweb/issues#3585: an upload that is no archive, by the plugin's full id ("wordpress" is core's own importer) */
    public function testAWordpressExportIsReadFromTheSavedUpload(): void
    {
        putenv('HAXCMS_PLUGIN_DIRS=' . $this->spec . '/optional-plugins/importer-wordpress');
        HAXCMSPluginSystem::reset();
        $xml = (string) file_get_contents($this->spec . '/optional-plugins/importer-wordpress/tests/fixtures/garden.xml');
        $this->upload('garden.xml', $xml);
        $count = $this->inspect('importer-wordpress');
        $this->assertSame(['pages' => 8, 'posts' => 4, 'files' => 5], $count['data']['kinds'], json_encode($count));
        $this->assertSame(['pages', 'posts'], $count['data']['selectable']);
        $this->upload('garden.xml', $xml);
        $data = $this->import('importer-wordpress', ['include' => 'pages'])['data'];
        $this->assertSame('garden', $data['filename']);
        $this->assertSame(['Welcome', 'Visit', 'Contact', 'About us', 'The team', 'Members only', 'Next year', 'Blog'], array_column($data['items'], 'title'));
        // images are left as addresses for createSite to fetch
        $this->assertSame('https://www.garden.example/wp-content/uploads/2024/05/gate.jpg', $data['files']['2024/05/gate.jpg']);
        $this->assertSame(0, HAXCMSPluginEngine::uploadCount(), 'the upload handles are forgotten');
    }

    /** haxtheweb/issues#3585: a gzipped tar as an upload, its files copied out of it */
    public function testAMoodleBackupIsReadFromTheSavedUploadAndItsFilesCopiedOutOfIt(): void
    {
        putenv('HAXCMS_PLUGIN_DIRS=' . $this->spec . '/optional-plugins/importer-moodle');
        HAXCMSPluginSystem::reset();
        $mbz = (string) file_get_contents($this->spec . '/optional-plugins/importer-moodle/tests/fixtures/water-and-rock.mbz');
        $this->upload('backup-moodle2-course-3.mbz', $mbz);
        $count = $this->inspect('moodle');
        $this->assertSame(['page' => 5, 'assignment' => 1, 'discussion' => 1, 'quiz' => 1, 'link' => 2, 'files' => 7], $count['data']['kinds'], json_encode($count));
        $this->upload('backup-moodle2-course-3.mbz', $mbz);
        $data = $this->import('moodle', [])['data'];
        $this->assertSame(['Water & Rock', 'Rivers', 'Draw a river'], array_slice(array_column($data['items'], 'title'), 0, 3), json_encode($data));
        $this->assertCount(7, $data['files']);
        $this->assertSame("day,level\n1,2\n", file_get_contents($data['files']['data/levels.csv']));
        $this->assertSame(0, HAXCMSPluginEngine::uploadCount(), 'the upload handles are forgotten');
        foreach ($data['files'] as $staged) {
            unlink($staged);
        }
    }

    /** haxtheweb/issues#3585: a zip of zips as an upload, its files copied out of the inner ones */
    public function testANotionExportIsReadAsOneAndItsFilesCopiedOutOfTheZipsInIt(): void
    {
        putenv('HAXCMS_PLUGIN_DIRS=' . $this->spec . '/optional-plugins/importer-notion-export');
        HAXCMSPluginSystem::reset();
        $zip = (string) file_get_contents($this->spec . '/optional-plugins/importer-notion-export/tests/fixtures/garden.zip');
        $this->upload('Export-0f0f0f0f.zip', $zip);
        $count = $this->inspect('notion-export');
        $this->assertSame(['pages' => 6, 'files' => 4], $count['data']['kinds'], json_encode($count));
        $this->upload('Export-0f0f0f0f.zip', $zip);
        $data = $this->import('notion-export', [])['data'];
        $this->assertSame(['garden-handbook', 'watering', 'blocks-bits', 'plants', 'plants/bean', 'plants/sage'], array_column($data['items'], 'slug'), json_encode($data));
        $names = array_keys($data['files']);
        sort($names);
        $this->assertSame(['50-25-plan.pdf', 'can.png', 'cover-photo.png', 'rain.mp3'], $names);
        $this->assertSame('ID3 made up', file_get_contents($data['files']['rain.mp3']));
        $this->assertSame(0, HAXCMSPluginEngine::uploadCount(), 'the upload handles are forgotten');
        foreach ($data['files'] as $staged) {
            unlink($staged);
        }
    }

    public function testTheSiteNameAnUploadGives(): void
    {
        $this->assertSame('field-notes', haxcmsImportNameFromUpload('field-notes.zip'));
        $this->assertSame('course.v2', haxcmsImportNameFromUpload('course.v2.imscc'));
        $this->assertSame('notes', haxcmsImportNameFromUpload('../../notes.zip'));
        $this->assertNull(haxcmsImportNameFromUpload(''));
    }
}

/** The bit of request context the site import dispatcher reads. */
class PluginImportDispatcherContext
{
    public $apiBasePath = '/system/api';
    public $routeSuffix = '';
    public $body;
    private $platform;

    public function __construct($platform, $body)
    {
        $this->platform = $platform;
        $this->body = $body;
    }

    public function getParam($name, $fallback = '')
    {
        return $name === 'platform' ? $this->platform : $fallback;
    }
}
