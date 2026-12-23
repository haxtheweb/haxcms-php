<?php
use PHPUnit\Framework\TestCase;

/**
 * DRAFT plugin platform (haxtheweb/issues#3356): haxcms-php's native plugin engine.
 *
 * The full contract is checked by the plugin spec's own runners through test/plugins/haxcms-php-adapter.mjs (every
 * conformance case and every plugin's executable cases, the same ones haxcms-nodejs runs). These tests cover what
 * only PHP can check: the JSON Schema subset, the real-storage host (site.json, page files, store files, rollback on
 * disk), the core hook points, route matching and the SSRF-guarded single hop.
 *
 * They need the spec (haxtheweb/haxcms-plugins) on disk: HAXCMS_PLUGIN_SPEC_DIR, or
 * node_modules/@haxtheweb/haxcms-plugin-spec. Without it they are skipped.
 */
class PluginPlatformTest extends TestCase
{
    private $spec;
    private $tmp = [];

    protected function setUp(): void
    {
        $this->spec = HAXCMSPluginEngine::defaultSpecDir();
        if (!is_file($this->spec . '/schema/plugin.schema.json')) {
            $this->markTestSkipped('plugin spec not found (set HAXCMS_PLUGIN_SPEC_DIR)');
        }
        putenv('HAXCMS_PLUGIN_DIRS');
        HAXCMSPluginSystem::reset();
    }

    protected function tearDown(): void
    {
        putenv('HAXCMS_PLUGIN_DIRS');
        putenv('HAXCMS_PLUGINS');
        HAXCMSPluginSystem::reset();
        foreach ($this->tmp as $d) {
            $this->rrmdir($d);
        }
    }

    private function rrmdir($dir)
    {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);
            return;
        }
        foreach (scandir($dir) as $e) {
            if ($e !== '.' && $e !== '..') {
                $this->rrmdir("$dir/$e");
            }
        }
        @rmdir($dir);
    }

    private function fx($name)
    {
        return $this->spec . '/conformance/fixtures/' . $name;
    }

    /** A real site folder with a site.json, loaded through JSONOutlineSchema. */
    private function site()
    {
        $root = HAXCMSPluginEngine::tempDir('haxcms-plugin-test-');
        $this->tmp[] = $root;
        $dir = "$root/_sites/demo";
        mkdir("$dir/pages", 0775, true);
        file_put_contents("$dir/site.json", json_encode([
            'id' => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b', 'title' => 'Demo', 'author' => '', 'description' => '',
            'license' => 'by-sa', 'metadata' => ['site' => ['name' => 'demo']], 'items' => [],
        ]));
        $m = new JSONOutlineSchema();
        $m->load("$dir/site.json");
        $site = new stdClass();
        $site->directory = "$root/_sites";
        $site->manifest = $m;
        return ['root' => $root, 'dir' => $dir, 'manifest' => $m, 'site' => $site];
    }

    private function host(array $s)
    {
        return new HAXCMSPluginHost(['manifest' => $s['manifest'], 'siteDirectory' => $s['dir'], 'root' => $s['root'], 'now' => 0]);
    }

    private function onDisk($dir)
    {
        return array_map(function ($i) {
            return $i['id'];
        }, json_decode(file_get_contents("$dir/site.json"), true)['items']);
    }

    public function testSchemaSubsetReportsWhatAjvReports(): void
    {
        $v = new HAXCMSPluginSchema(json_decode(file_get_contents($this->spec . '/schema/plugin.schema.json')));
        $read = function ($dir) {
            return \Symfony\Component\Yaml\Yaml::parseFile("$dir/plugin.yaml", \Symfony\Component\Yaml\Yaml::PARSE_OBJECT_FOR_MAP);
        };
        $this->assertSame(['/ must NOT have additional properties (surprise)'], $v->validate($read($this->fx('fx-bad-manifest'))));
        $this->assertContains("/ must have required property 'core'", $v->validate($read($this->fx('fx-contrib-required'))));
        $this->assertNotEmpty($v->validate($read($this->fx('fx-pack-code'))));
        // every shipped plugin is valid
        foreach (['core-plugins', 'optional-plugins', 'conformance/reference'] as $tier) {
            foreach (glob($this->spec . "/$tier/*/plugin.yaml") as $f) {
                $this->assertSame([], $v->validate($read(dirname($f))), $f);
            }
        }
    }

    public function testHookMethodNamesCamelCaseAcrossDashes(): void
    {
        $this->assertSame('pageBeforeSave', HAXCMSPluginEngine::camelHook('page.before.save'));
        $this->assertSame('fxDefinerAfterPing', HAXCMSPluginEngine::camelHook('fx-definer.after.ping'));
        $this->assertSame('importFileConvert', HAXCMSPluginEngine::contractMethod('import.file', 'convert'));
        $this->assertSame('DataStorePlugin', HAXCMSPluginEngine::studly('data-store'));
    }

    public function testPageSavesGoToSiteJsonAndPageFiles(): void
    {
        $s = $this->site();
        $h = $this->host($s);
        $h->load([$this->fx('fx-vetoer')]);
        $r = $h->saveEntity('page', ['id' => 'p1', 'title' => 'Hello world', 'content' => '<p>hi</p>']);
        $this->assertArrayNotHasKey('veto', $r);
        $this->assertSame(['p1'], $this->onDisk($s['dir']));
        $this->assertSame('<p>hi</p>', file_get_contents($s['dir'] . '/pages/hello-world-p1/index.html'));
        // a veto writes nothing
        $r = $h->saveEntity('page', ['id' => 'p2', 'title' => 'forbidden', 'content' => '']);
        $this->assertSame('fx-vetoer: forbidden', $r['veto']['message']);
        $this->assertSame(['p1'], $this->onDisk($s['dir']));
        // records are what is on disk
        $h->reload();
        $this->assertSame('Hello world', $h->records['page']['p1']['title']);
        $this->assertTrue($h->deleteEntity('page', 'p1')['deleted']);
        $this->assertSame([], $this->onDisk($s['dir']));
        $this->assertFileDoesNotExist($s['dir'] . '/pages/hello-world-p1/index.html');
    }

    public function testFailedAtomicOperationPutsBackWhatItWroteOnDisk(): void
    {
        $s = $this->site();
        $h = $this->host($s);
        $h->load([$this->fx('fx-atomic')]);
        $pages = [['id' => 'p1', 'title' => 'One', 'content' => 'a'], ['id' => 'p2', 'title' => 'Two', 'content' => 'b'], ['id' => 'p3', 'title' => 'Three', 'content' => 'c']];
        $r = $h->call('fxAtomicSaveAll', ['body' => ['failAt' => 2, 'file' => 'files/x.txt', 'pages' => $pages]]);
        $this->assertSame(500, $r['status']);
        $this->assertTrue($r['body']['rolledBack']);
        $this->assertSame([], $this->onDisk($s['dir']));
        $this->assertFileDoesNotExist($s['dir'] . '/pages/one-p1/index.html');
        $this->assertFileDoesNotExist($s['dir'] . '/files/x.txt');
        $h->reload();
        $this->assertSame([], $h->records['page']);
        // the same operation without the failure keeps all three
        $r = $h->call('fxAtomicSaveAll', ['body' => ['pages' => $pages]]);
        $this->assertSame(200, $r['status']);
        $this->assertSame(['p1', 'p2', 'p3'], $this->onDisk($s['dir']));
    }

    public function testStoresLiveWhereSpec04PutsThem(): void
    {
        $s = $this->site();
        $h = $this->host($s);
        $h->load([$this->fx('fx-scheduled')]);
        $this->assertSame(200, $h->runSchedule('fx-scheduled', 'tick')['status']);
        $p = $h->get('fx-scheduled');
        $file = $h->storeFile($p, $p->stores['ticks']);
        $this->assertFileExists($file);
        $this->assertSame('1', trim(file_get_contents($file)));
        // a site-scope store lives in the site folder (spec/04)
        $this->assertSame($s['dir'] . '/_config/data/fx-scheduled/ticks.json', $file);
    }

    public function testSettingsAreSavedInThePluginRecord(): void
    {
        $s = $this->site();
        $h = $this->host($s);
        $h->load([$this->fx('fx-needs-token')]);
        $this->assertSame('inactive', $h->get('fx-needs-token')->status);
        $r = $h->saveConfig('fx-needs-token', ['token' => 'abc']);
        $this->assertSame('active', $r['body']['status']);
        // the plugin's record on the plugin entity, at system scope
        $this->assertSame(['settings' => ['token' => 'abc']], json_decode(file_get_contents($s['root'] . '/_config/plugins/fx-needs-token.json'), true));
    }

    public function testPluginSystemFiresEntityHooksAroundCoreSaves(): void
    {
        $s = $this->site();
        putenv('HAXCMS_PLUGIN_DIRS=' . $this->fx('fx-vetoer'));
        $pre = HAXCMSPluginSystem::before($s['site'], 'page', ['id' => 'p1', 'title' => 'forbidden'], ['id' => 'p1', 'title' => 'old'], ['root' => $s['root']]);
        $this->assertSame('fx-vetoer: forbidden', $pre['veto']['message']);
        $this->assertSame(['__failed' => ['status' => 409, 'message' => 'fx-vetoer: forbidden', 'data' => ['plugin' => 'fx-vetoer']]], HAXCMSPluginSystem::vetoFailure($pre['veto']));
        $ok = HAXCMSPluginSystem::before($s['site'], 'page', ['id' => 'p1', 'title' => 'fine'], ['id' => 'p1', 'title' => 'old'], ['root' => $s['root']]);
        $this->assertNull($ok['veto']);
        $this->assertSame('fine', $ok['record']['title']);
        putenv('HAXCMS_PLUGINS=off');
        HAXCMSPluginSystem::reset();
        $off = HAXCMSPluginSystem::before($s['site'], 'page', ['id' => 'p1', 'title' => 'forbidden'], null, ['root' => $s['root']]);
        $this->assertNull($off['veto']);
    }

    public function testDeploymentConfigBlocksAPlugin(): void
    {
        $s = $this->site();
        mkdir($s['root'] . '/_config/plugins', 0775, true);
        file_put_contents($s['root'] . '/_config/plugins/plugins.yaml', "version: 1\nblocked: [fx-vetoer]\n");
        putenv('HAXCMS_PLUGIN_DIRS=' . $this->fx('fx-vetoer'));
        $h = HAXCMSPluginSystem::host($s['site'], ['root' => $s['root']]);
        $this->assertSame('refused', $h->get('fx-vetoer')->status);
        $this->assertSame('system-contrib', $h->get('fx-vetoer')->tier);
    }

    /** The system engine (spec/13 section 8b): no site, system stores only; anything site-bound refuses. */
    public function testSystemEngineHasNoSite(): void
    {
        $root = HAXCMSPluginEngine::tempDir('haxcms-plugin-test-');
        $this->tmp[] = $root;
        putenv('HAXCMS_PLUGIN_DIRS=' . $this->fx('fx-scheduled'));
        $h = HAXCMSPluginSystem::systemHost(['root' => $root]);
        $this->assertNotNull($h);
        $this->assertSame($h, HAXCMSPluginSystem::systemHost(['root' => $root]), 'cached per HAXcms root');
        $this->assertNull($h->site);
        $this->assertNull($h->siteInfo());
        $this->assertSame('active', $h->get('fx-scheduled')->status);
        // fx-scheduled keeps its ticks in a site store, so the job is refused rather than run against some site
        $r = $h->runSchedule('fx-scheduled', 'tick');
        $this->assertSame(500, $r['status']);
        $this->assertStringContainsString('needs a site; this is the system engine', $r['body']['error']);
        try {
            $h->render(['id' => 'p1', 'content' => 'x']);
            $this->fail('rendering needs a site');
        } catch (RuntimeException $e) {
            $this->assertSame('rendering: needs a site; this is the system engine', $e->getMessage());
        }
        try {
            $h->saveEntity('page', ['id' => 'p1', 'title' => 'x']);
            $this->fail('page records need a site');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('page records: needs a site', $e->getMessage());
        }
    }

    /**
     * Choices (spec/07): the dashboard's contributions carry the importers offered on admin screens; a hidden plugin is
     * never offered, and with nothing on nothing is. The inputs each importer declares are checked by the spec's
     * conformance cases on this engine (plat-017). (Mirrors haxcms-nodejs test/unit/plugin-platform.test.cjs.)
     */
    public function testSystemEngineOffersImporterChoices(): void
    {
        $root = HAXCMSPluginEngine::tempDir('haxcms-plugin-test-');
        $this->tmp[] = $root;
        $dirs = [];
        foreach (['fx-pick' => false, 'fx-pick-hidden' => true] as $id => $hidden) {
            $dir = "$root/plugins/$id";
            mkdir("$dir/src/php", 0775, true);
            $class = str_replace(' ', '', ucwords(str_replace('-', ' ', $id))) . 'Plugin';
            file_put_contents("$dir/plugin.yaml", "specVersion: \"0.1.0\"\nid: $id\nuuid: " . ($hidden ? 'b6c2f1d4-7a39-4e58-9c01-3d5e8f2a6b70' : 'a5b1e0c3-6928-4d47-8bf0-2c4d7e1f5a69') . "\ntitle: Pick $id\ndescription: An importer to choose.\nversion: 0.1.0\nruntimes: [php]\nentry: { php: src/php/Plugin.php }\n" . ($hidden ? "hidden: true\n" : '') . "implements: [import.platform]\n");
            file_put_contents("$dir/src/php/Plugin.php", "<?php\nclass $class {\n  public function importPlatformConvert(\$ctx, \$input) {\n    return ['title' => 'x', 'items' => []];\n  }\n}\n");
            $dirs[] = $dir;
        }
        $this->assertSame([], HAXCMSPluginSystem::systemHost(['root' => $root])->contractChoices('admin'), 'nothing on, nothing offered');
        HAXCMSPluginSystem::reset();
        putenv('HAXCMS_PLUGIN_DIRS=' . implode(PATH_SEPARATOR, $dirs));
        $h = HAXCMSPluginSystem::systemHost(['root' => $root]);
        $this->assertSame('active', $h->get('fx-pick-hidden')->status);
        $choices = $h->contractChoices('admin');
        $this->assertSame([['id' => 'fx-pick', 'title' => 'Pick fx-pick', 'description' => 'An importer to choose.']], $choices['import.platform'] ?? null, json_encode($choices));
        $this->assertSame(['fx-pick'], array_column($h->contractImplementers('import.platform', ['surface' => 'cli']), 'id'));
    }

    /** /.well-known/<reserved name> is answered by the plugin that declares it, on the system engine (spec/05). */
    public function testWellKnownServesADeclaredReservedName(): void
    {
        $root = HAXCMSPluginEngine::tempDir('haxcms-plugin-test-');
        $this->tmp[] = $root;
        // its settings are part of its record on the plugin entity
        mkdir("$root/_config/plugins", 0775, true);
        file_put_contents("$root/_config/plugins/fx-well-known.json", json_encode(['settings' => ['issuer' => 'https://cms.example.edu']]));
        putenv('HAXCMS_PLUGIN_DIRS=' . $this->fx('fx-well-known'));
        $this->assertSame('active', HAXCMSPluginSystem::systemHost(['root' => $root])->get('fx-well-known')->status);
        // not reserved, another base path, or not a GET: never a plugin's
        $this->assertFalse(HAXCMSPluginRoutes::dispatchWellKnown('/.well-known/security.txt', '/', 'GET', ['root' => $root]));
        $this->assertFalse(HAXCMSPluginRoutes::dispatchWellKnown('/other/.well-known/oauth-authorization-server', '/', 'GET', ['root' => $root]));
        $this->assertFalse(HAXCMSPluginRoutes::dispatchWellKnown('/.well-known/oauth-authorization-server', '/', 'POST', ['root' => $root]));
        $this->assertFalse(HAXCMSPluginRoutes::dispatchWellKnown('/.well-known/openid-configuration', '/', 'GET', ['root' => $root]), 'nothing declares it');
        ob_start();
        $served = HAXCMSPluginRoutes::dispatchWellKnown('/.well-known/oauth-authorization-server', '/', 'GET', ['root' => $root]);
        $body = json_decode((string) ob_get_clean(), true);
        $this->assertTrue($served);
        $this->assertSame('https://cms.example.edu', $body['issuer'] ?? null, json_encode($body));
    }

    /**
     * Both API routers hand a request to the plugin routes when this says so. The site router used to look only
     * for v1/plugins/, so the registry itself (GET x/api/v1/plugins) answered 404 on PHP and 200 on haxcms-nodejs.
     */
    public function testThePluginsRegistryAndEverythingUnderItArePluginPaths(): void
    {
        include_once dirname(__DIR__, 2) . '/lib/plugins/HAXCMSPluginRoutes.php';
        foreach (['v1/plugins', 'v1/plugins/', 'v1/plugins/example/enable', 'v1/plugins/example/notes/1'] as $p) {
            $this->assertTrue(HAXCMSPluginRoutes::isPluginPath($p), $p);
        }
        foreach (['v1/pluginsx', 'v1/plugin', 'v1/items', '', 'x/api/v1/plugins', null, 7] as $p) {
            $this->assertFalse(HAXCMSPluginRoutes::isPluginPath($p), var_export($p, true));
        }
    }

    public function testRoutesMatchPathTemplatesAndScope(): void
    {
        $p = new HAXCMSPluginRecord();
        $p->ops = [
            'aGet' => ['verb' => 'get', 'path' => '/items/{id}', 'scope' => 'site'],
            'aSys' => ['verb' => 'get', 'path' => '/items/{id}', 'scope' => 'system'],
            'aDot' => ['verb' => 'get', 'path' => '/feed.xml', 'scope' => 'site'],
        ];
        $this->assertSame(['operationId' => 'aGet', 'params' => ['id' => 'a b']], HAXCMSPluginRoutes::matchOperation($p, 'GET', '/items/a%20b', 'site'));
        $this->assertSame('aSys', HAXCMSPluginRoutes::matchOperation($p, 'GET', '/items/1', 'system')['operationId']);
        $this->assertNull(HAXCMSPluginRoutes::matchOperation($p, 'POST', '/items/1', 'site'));
        $this->assertNull(HAXCMSPluginRoutes::matchOperation($p, 'GET', '/feedxxml', 'site'));
        $this->assertNull(HAXCMSPluginRoutes::matchOperation($p, 'GET', '/items/1/2', 'site'));
        $this->assertSame('both', HAXCMSPluginRoutes::credentialsOf(['jwt' => true, 'userToken' => false, 'siteToken' => true]));
        $this->assertSame('jwt', HAXCMSPluginRoutes::credentialsOf(['jwt' => true, 'userToken' => false, 'siteToken' => false]));
        $this->assertSame('none', HAXCMSPluginRoutes::credentialsOf(['jwt' => false, 'userToken' => true, 'siteToken' => true]));
    }

    public function testFetchRefusesPrivateTargetsOnEveryHop(): void
    {
        $e = new HAXCMSPluginEngine(['specDir' => $this->spec]);
        $p = new HAXCMSPluginRecord();
        $p->id = 'x';
        $p->manifest = ['capabilities' => ['network:egress'], 'egress' => ['a.example', 'b.example']];
        $e->fetchFakes = ['https://a.example/go' => ['status' => 302, 'headers' => ['Location' => 'http://127.0.0.1/admin']]];
        try {
            $e->fetchFor($p, 'https://a.example/go');
            $this->fail('redirect to a private address was followed');
        } catch (RuntimeException $ex) {
            $this->assertStringContainsString('private address', $ex->getMessage());
        }
        $e->fetchFakes = ['https://a.example/go' => ['status' => 302, 'headers' => ['Location' => 'https://c.example/']]];
        try {
            $e->fetchFor($p, 'https://a.example/go');
            $this->fail('redirect outside the egress list was followed');
        } catch (RuntimeException $ex) {
            $this->assertSame('fetch to c.example not allowed (redirected)', $ex->getMessage());
        }
        // the live single hop rejects private targets before connecting
        $this->expectException(SsrfGuardException::class);
        SsrfGuard::safeFetchOnce('http://127.0.0.1/');
    }

    public function testArchiveReaderMatchesTheReference(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'zip');
        $z = new ZipArchive();
        $z->open($tmp, ZipArchive::OVERWRITE);
        $z->addFromString('word/document.xml', str_repeat('<w:p>hi</w:p>', 50));
        $z->addFromString('other.txt', 'x');
        $z->close();
        $b64 = base64_encode(file_get_contents($tmp));
        unlink($tmp);
        $this->assertSame(['word/document.xml' => str_repeat('<w:p>hi</w:p>', 50)], HAXCMSPluginEngine::readZip($b64, ['match' => '^word/']));
        $this->expectExceptionMessage('zip archive has 2 entries (limit 1)');
        HAXCMSPluginEngine::readZip($b64, ['maxEntries' => 1]);
    }

    /**
     * A Zip64 entry the way Canvas writes it, even for small files: 0xffffffff in the 32-bit sizes and offset, the
     * real values in extra field 0x0001. Before, the reader took the entry for 4 GB and refused the archive.
     */
    /**
     * Core answers import.file for the extensions the contract lists as core (Markdown) with its own MarkdownImport,
     * the same steps as the importMd route: front matter title off, markdown-it HTML, empty and binary refused.
     */
    public function testCoreImportFileUsesCoreMarkdownImport(): void
    {
        $e = new HAXCMSPluginEngine(['specDir' => $this->spec]);
        $md = "---\ntitle: \"Field notes\"\n---\nHello *there*.\n\n# Part two\n\nMore `code` here.\n";
        $this->assertSame(
            ['html' => "<p>Hello <em>there</em>.</p>\n<h1>Part two</h1>\n<p>More <code>code</code> here.</p>\n", 'title' => 'Field notes'],
            $e->coreImportFile(['name' => 'notes.md', 'data' => base64_encode($md)])
        );
        $this->assertSame(['html' => "<p>No front matter.</p>\n"], $e->coreImportFile(['name' => 'a.markdown', 'data' => base64_encode("No front matter.\n")]));
        $this->assertSame(['error' => 'Uploaded file is empty'], $e->coreImportFile(['name' => 'empty.md', 'data' => '']));
        $this->assertSame(['error' => 'Uploaded file is not a valid text file.'], $e->coreImportFile(['name' => 'bin.md', 'data' => base64_encode("a\0b")]));
    }

    /**
     * A plugin's contracts.call for a file type import.file lists as `core` is answered by core, with no plugin
     * implementing it. The contract list is set here as the spec gives it (haxtheweb/haxcms-plugins#38), so the
     * dispatch is tested whichever spec copy is carried.
     */
    public function testCoreAnswersImportFileForMarkdown(): void
    {
        $e = new HAXCMSPluginEngine(['specDir' => $this->spec]);
        $prop = new ReflectionProperty(HAXCMSPluginEngine::class, 'coreContracts');
        $contracts = $prop->getValue($e);
        $contracts['import.file']['core'] = ['.md', '.markdown'];
        $prop->setValue($e, $contracts);
        $r = $e->callContract('import.file', 'convert', ['name' => 'page.md', 'data' => base64_encode("\nHello *there*.\n")]);
        $this->assertSame([['plugin' => 'core', 'result' => ['html' => "<p>Hello <em>there</em>.</p>\n"]]], $r);
    }

    public function testArchiveReaderTakesZip64SizesFromTheExtraField(): void
    {
        $build = function (array $files) {
            $local = '';
            $central = '';
            foreach ($files as $name => $data) {
                $off = strlen($local);
                $crc = crc32($data);
                $size = strlen($data);
                $zip64 = pack('vv', 0x0001, 24) . pack('PPP', $size, $size, $off);
                $local .= pack('VvvvvvVVVvv', 0x04034b50, 45, 0, 0, 0, 0, $crc, 0xffffffff, 0xffffffff, strlen($name), strlen($zip64)) . $name . $zip64 . $data;
                $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 45, 45, 0, 0, 0, 0, $crc, 0xffffffff, 0xffffffff, strlen($name), strlen($zip64), 0, 0, 0, 0, 0xffffffff) . $name . $zip64;
            }
            $eocd = pack('VvvvvVVv', 0x06054b50, 0, 0, count($files), count($files), strlen($central), strlen($local), 0);
            return base64_encode($local . $central . $eocd);
        };
        $b64 = $build(['course/syllabus.html' => '<p>Room 12</p>', 'web_resources/cell.png' => "\x89PNG"]);
        $this->assertSame(['course/syllabus.html' => '<p>Room 12</p>'], HAXCMSPluginEngine::readZip($b64, ['match' => '^course/']));
        $this->assertSame(
            ['course/syllabus.html' => '<p>Room 12</p>', 'web_resources/cell.png' => "\x89PNG"],
            HAXCMSPluginEngine::readZip($b64)
        );
    }

    public function testOutlineFromHtmlSplitsLikeCore(): void
    {
        $items = HAXCMSPluginEngine::outlineFromHtml('<p>lead</p><h2>One</h2><p>a</p><h3>Sub</h3><p>b</p><h2>Two</h2>', ['titleValue' => 'Doc']);
        $this->assertSame([['Doc', null, 'doc'], ['One', null, 'one'], ['Sub', 'item-2', 'one/sub'], ['Two', null, 'two']], array_map(function ($i) {
            return [$i['title'], $i['parent'], $i['slug']];
        }, $items));
    }

    /** ctx->exec on a real HAXcms: the same rules haxcms-nodejs's host runs (plugin-platform.test.cjs). */
    private function execHost()
    {
        $s = $this->site();
        $h = new HAXCMSPluginHost(['manifest' => $s['manifest'], 'siteDirectory' => $s['dir'], 'root' => $s['root'], 'now' => 0, 'liveExec' => true]);
        $p = new HAXCMSPluginRecord();
        $p->id = 'fx-exec-live';
        $p->manifest = ['capabilities' => ['exec:run'], 'exec' => [PHP_BINARY]];
        return [$h, $p, $s];
    }

    public function testExecRunsListedCommandsWithFilesInAPrivateTmp(): void
    {
        [$h, $p, $s] = $this->execHost();
        putenv('HAX_SECRET_TEST=leak');
        $script = '$t=$argv[1];echo json_encode(["key"=>file_get_contents("$t/id"),"mode"=>decoct(fileperms("$t/id")&0777),"home"=>getenv("HOME")===$t,"cwd"=>getcwd(),"secret"=>getenv("HAX_SECRET_TEST")?:null,"input"=>stream_get_contents(STDIN),"tmp"=>$t]);fwrite(STDERR,"warn");';
        try {
            $r = $h->execFor($p, PHP_BINARY, ['-r', $script, '{tmp}'], ['files' => ['id' => ['content' => 'KEY']], 'input' => 'hello']);
        } finally {
            putenv('HAX_SECRET_TEST');
        }
        $this->assertSame(0, $r['code']);
        $this->assertSame('warn', $r['stderr']);
        $out = json_decode($r['stdout'], true);
        $this->assertSame(['KEY', '600', true, null, 'hello'], [$out['key'], $out['mode'], $out['home'], $out['secret'], $out['input']]);
        $this->assertSame(realpath($s['dir']), realpath($out['cwd']));
        $this->assertDirectoryDoesNotExist($out['tmp']);
        $this->assertSame(['<tmp>'], array_slice(end($h->execCalls)['args'], -1));
    }

    public function testExecReturnsExitCodesAndRefusesTimeoutsAndEscapes(): void
    {
        [$h, $p] = $this->execHost();
        $this->assertSame(3, $h->execFor($p, PHP_BINARY, ['-r', 'exit(3);'])['code']);
        foreach ([
            [['-r', 'sleep(10);'], ['timeout' => 200], 'timed out after 200 ms'],
            [['-r', '1;'], ['cwd' => '..'], 'cwd must be inside the site folder'],
            [['-r', '1;'], ['files' => ['../x' => ['content' => '']]], 'not a plain file name'],
        ] as [$args, $opts, $message]) {
            try {
                $h->execFor($p, PHP_BINARY, $args, $opts);
                $this->fail("expected: $message");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($message, $e->getMessage());
            }
        }
        $this->expectExceptionMessage('may not run "sh"');
        $h->execFor($p, 'sh', ['-c', 'id']);
    }

    /**
     * Install a fixture the way a deployment installs a plugin, as a folder under _plugins. A link, not a copy: PHP
     * has one class table per process, so a second copy of the same plugin class could not load in this test run.
     */
    private function install($from, $to)
    {
        if (!is_dir(dirname($to))) {
            mkdir(dirname($to), 0775, true);
        }
        symlink($from, $to);
    }

    /** With no plugin enabled, core's save points do no engine work and the site's pages are never read. */
    public function testNothingEnabledMeansNothingIsReadOrFired(): void
    {
        $s = $this->site();
        $this->install($this->fx('fx-vetoer'), $s['root'] . '/_plugins/fx-vetoer');
        $record = ['id' => 'p1', 'title' => 'forbidden'];
        $pre = HAXCMSPluginSystem::before($s['site'], 'page', $record, ['id' => 'p1', 'title' => 'old'], ['root' => $s['root']]);
        $this->assertNull($pre['veto'], 'an available plugin vetoed');
        $this->assertSame($record, $pre['record']);
        $this->assertSame([], HAXCMSPluginSystem::after($s['site'], 'page', $record, null, ['root' => $s['root']])['warnings']);
        $this->assertNull(HAXCMSPluginSystem::rebuild($s['site'], 'save', ['root' => $s['root']]));
        $h = HAXCMSPluginSystem::host($s['site'], ['root' => $s['root']]);
        $this->assertSame('available', $h->get('fx-vetoer')->status);
        $this->assertNull($h->get('fx-vetoer')->instance, 'the code of a plugin that is not enabled was loaded');
        $this->assertSame([], $h->records['page'] ?? [], 'pages were read with nothing listening');
    }

    /** The registry (spec/03): installed is not enabled; enable and disable write the plugin's record per scope. */
    public function testRegistryEnableAndDisablePerScope(): void
    {
        $s = $this->site();
        $o = ['root' => $s['root'], 'user' => HAXCMSPluginSystem::userRecord('admin')];
        foreach (['fx-exec', 'fx-optional'] as $id) {
            $this->install($this->fx($id), $s['root'] . "/_plugins/$id");
        }
        $entry = function ($list, $id) {
            foreach ($list as $e) {
                if ($e['id'] === $id) {
                    return $e;
                }
            }
            return null;
        };
        $e = $entry(HAXCMSPluginSystem::registry(null, $o), 'fx-exec');
        // the Plugins screen reads the manifest's description and suggests from each entry (spec/03)
        $this->assertArrayHasKey('description', $e);
        $this->assertIsArray($e['suggests']);
        // hidden is the manifest's hidden: true (a helper the plugin list leaves out); conformance load-123 covers true
        $this->assertFalse($e['hidden']);
        $this->assertSame('available', $e['status']);
        $this->assertFalse($e['enabled']);
        $this->assertSame(['backend', 'process'], $e['needs']);
        $this->assertSame(['server' => 'full', 'desktop' => 'full', 'cli' => 'full', 'browser' => 'no'], $e['targets']);

        // for the system: its record on the plugin entity, on in every site, a site cannot turn it off
        $config = $s['root'] . '/_config';
        $on = HAXCMSPluginSystem::enable(null, 'fx-exec', $o);
        $this->assertSame(200, $on['status'], json_encode($on));
        $this->assertSame('active', $on['body']['status']);
        $this->assertSame('system', $on['body']['scope']);
        $record = json_decode(file_get_contents("$config/plugins/fx-exec.json"), true);
        $this->assertTrue($record['enabled']);
        $this->assertSame('admin', $record['by']);
        $this->assertSame(['fx-exec'], HAXCMSPluginRecords::enabledIds($config, null));
        $this->assertSame('active', $entry(HAXCMSPluginSystem::registry($s['site'], $o), 'fx-exec')['status']);
        $this->assertSame(409, HAXCMSPluginSystem::disable($s['site'], 'fx-exec', $o)['status']);

        // for one site: its record is private (siteData), never in the site folder, and counted by the system
        $site = HAXCMSPluginSystem::enable($s['site'], 'fx-optional', $o);
        $this->assertSame(200, $site['status'], json_encode($site));
        $this->assertSame('site', $site['body']['scope']);
        $this->assertSame(['fx-optional'], HAXCMSPluginRecords::enabledIds($config, $s['site']));
        $this->assertFileExists("$config/siteData/" . $s['site']->manifest->id . '/plugins/fx-optional.json');
        $this->assertDirectoryDoesNotExist($s['dir'] . '/_config/plugins', 'nothing about the site\'s plugins is in the site folder');
        $system = $entry(HAXCMSPluginSystem::registry(null, $o), 'fx-optional');
        $this->assertSame('available', $system['status']);
        $this->assertSame(['demo'], $system['sites']);

        // disable removes it again; ids that are not plugin ids are not found
        $off = HAXCMSPluginSystem::disable(null, 'fx-exec', $o);
        $this->assertSame(200, $off['status'], json_encode($off));
        $this->assertFalse($off['body']['enabled']);
        $this->assertSame([], HAXCMSPluginRecords::enabledIds($config, null));
        $this->assertFalse(HAXCMSPluginRecords::read($config, null, 'fx-exec')['enabled']);
        $this->assertSame(200, HAXCMSPluginSystem::disable($s['site'], 'fx-optional', $o)['status']);
        $this->assertSame([], HAXCMSPluginRecords::enabledIds($config, $s['site']));
        $this->assertSame(404, HAXCMSPluginSystem::enable(null, 'no-such-plugin', $o)['status']);
        $this->assertSame(404, HAXCMSPluginSystem::enable(null, '../etc', $o)['status']);

        // a blocked plugin cannot be enabled
        file_put_contents($s['root'] . '/_config/plugins/plugins.yaml', "version: 1\nblocked: [fx-exec]\n");
        HAXCMSPluginSystem::reset();
        $this->assertSame(409, HAXCMSPluginSystem::enable(null, 'fx-exec', $o)['status']);
    }

    /** The engine knows which deployment target it is (spec/14); haxcms-php itself is always a server. */
    public function testTargetDecidesWhatAnEnabledPluginCanDo(): void
    {
        $s = $this->site();
        $browser = new HAXCMSPluginHost(['manifest' => $s['manifest'], 'siteDirectory' => $s['dir'], 'root' => $s['root'], 'now' => 0, 'target' => 'browser']);
        $browser->load([$this->fx('fx-exec'), $this->fx('fx-optional')]);
        $this->assertSame('inactive', $browser->get('fx-exec')->status);
        $this->assertSame('backend.process', $browser->get('fx-exec')->unmet[0]['key']);
        $this->assertSame('active', $browser->get('fx-optional')->status);
        $this->assertSame('backend.visitors', $browser->get('fx-optional')->limited[0]['key']);
        $server = $this->host($s);
        $server->load([$this->fx('fx-exec'), $this->fx('fx-optional')]);
        $this->assertSame('server', $server->haxcms['target']);
        $this->assertSame('active', $server->get('fx-exec')->status);
        $this->assertSame([], $server->get('fx-optional')->limited);
    }

    /** Settings (spec/13 section 7): a secret is saved outside the config file, never handed back, kept when empty. */
    public function testSecretSettingsAreWriteOnlyAndKeptOutsideConfig(): void
    {
        $s = $this->site();
        putenv('HAXCMS_PLUGIN_DIRS=' . $this->spec . '/conformance/reference/example');
        $o = ['root' => $s['root'], 'user' => HAXCMSPluginSystem::userRecord('admin')];
        $before = HAXCMSPluginSystem::settings(null, 'example', $o);
        $this->assertSame(200, $before['status']);
        $this->assertSame(['secret' => true, 'set' => false], $before['body']['values']->apiKey);
        $saved = HAXCMSPluginSystem::saveSettings(null, 'example', ['apiKey' => 'k-12345-secret'], $o);
        $this->assertSame(200, $saved['status'], json_encode($saved));
        $this->assertSame(['secret' => true, 'set' => true], $saved['body']['values']->apiKey);
        $this->assertStringNotContainsString('k-12345-secret', json_encode($saved));
        $secrets = $s['root'] . '/_config/plugins/secrets/example.json';
        $this->assertSame('k-12345-secret', json_decode(file_get_contents($secrets), true)['apiKey']);
        $this->assertSame(0, fileperms($secrets) & 0077, 'the secrets file is readable by others');
        // the record keeps the plain settings and never the secret
        $this->assertFileExists($s['root'] . '/_config/plugins/example.json');
        $this->assertStringNotContainsString('k-12345-secret', file_get_contents($s['root'] . '/_config/plugins/example.json'));
        // a new request reads the secret back from its own file; sending it empty keeps it
        HAXCMSPluginSystem::reset();
        $again = HAXCMSPluginSystem::saveSettings(null, 'example', ['apiKey' => ''], $o);
        $this->assertSame(['secret' => true, 'set' => true], $again['body']['values']->apiKey);
        $this->assertSame('k-12345-secret', json_decode(file_get_contents($secrets), true)['apiKey']);
        $this->assertSame(404, HAXCMSPluginSystem::settings(null, 'no-such-plugin', $o)['status']);
    }

    /** Front-end files, store updates under a lock, and anonymous limits kept where every request sees them. */
    public function testAssetsStoreUpdatesAndAnonymousLimits(): void
    {
        $s = $this->site();
        putenv('HAXCMS_PLUGIN_DIRS=' . $this->fx('fx-tally'));
        $h = HAXCMSPluginSystem::host($s['site'], ['root' => $s['root'], 'user' => null]);
        $ok = $h->asset('fx-tally', 'fx-tally-board.js');
        $this->assertSame(200, $ok['status']);
        $this->assertSame('text/javascript', $ok['type']);
        foreach (['unlisted.js', 'edited.js', '../config/openapi.yaml', 'img/../../src/php/Plugin.php', 'sneaky.php', '.env'] as $bad) {
            $this->assertSame(404, $h->asset('fx-tally', $bad)['status'], $bad);
        }
        $this->assertSame(404, $h->asset('../fx-tally', 'fx-tally-board.js')['status']);

        // three anonymous votes from one address count, the fourth waits; the counts are in a file, so the next
        // request (a new engine) still knows
        $vote = function ($ip) use ($s) {
            HAXCMSPluginSystem::reset();
            $h = HAXCMSPluginSystem::host($s['site'], ['root' => $s['root'], 'user' => null]);
            return $h->call('fxTallyVote', [], 'none', $ip);
        };
        foreach ([1, 2, 3] as $n) {
            $this->assertSame(200, $vote('203.0.113.5')['status'], "vote $n");
        }
        $over = $vote('203.0.113.5');
        $this->assertSame(429, $over['status']);
        $this->assertGreaterThan(0, (int) $over['headers']['retry-after']);
        $this->assertSame(200, $vote('203.0.113.9')['status']);
        $dir = $s['root'] . '/_config/siteData/' . $s['manifest']->id . '/fx-tally';
        $this->assertSame(['n' => 4], json_decode(file_get_contents("$dir/tally.json"), true));
        $left = array_values(array_filter(scandir($dir), function ($f) {
            return substr($f, -4) === '.tmp';
        }));
        $this->assertSame([], $left, 'a temp file was left behind');
        $this->assertFileExists("$dir/tally.json.lock");
    }

    public function testTheContractIsWrittenWithMapsAsMaps(): void
    {
        $s = $this->site();
        putenv('HAXCMS_PLUGIN_DIRS=' . $this->fx('fx-tally'));
        $h = HAXCMSPluginSystem::host($s['site'], ['root' => $s['root'], 'user' => null]);
        $one = $h->unifiedContract(['scope' => 'site', 'plugin' => 'fx-tally']);
        $this->assertSame('HAXcms plugin fx-tally', $one['info']['title']);
        $this->assertSame(
            ['/x/api/v1/plugins/fx-tally/burst', '/x/api/v1/plugins/fx-tally/careless', '/x/api/v1/plugins/fx-tally/vote'],
            array_keys($one['paths'])
        );
        // nothing at system scope, and nothing for a plugin that is not on
        $this->assertSame([], $h->unifiedContract(['scope' => 'system', 'plugin' => 'fx-tally'])['paths']);
        $this->assertSame([], $h->unifiedContract(['scope' => 'site', 'plugin' => 'fx-absent'])['paths']);

        // YAML read into arrays cannot tell {} from []: what is sent keeps maps as maps
        $json = json_encode(HAXCMSPluginRoutes::contractForOutput([
            'openapi' => '3.1.0',
            'paths' => ['/x/api/v1/plugins/p/a' => ['get' => ['operationId' => 'a', 'security' => [[], ['bearerAuth' => []]], 'responses' => []]]],
        ]), JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('"security":[{},{"bearerAuth":[]}]', $json);
        $this->assertStringContainsString('"responses":{}', $json);
        $this->assertSame('{"openapi":"3.1.0","paths":{}}', json_encode(HAXCMSPluginRoutes::contractForOutput(['openapi' => '3.1.0', 'paths' => []])));
        $sent = json_decode(json_encode(HAXCMSPluginRoutes::contractForOutput($one), JSON_UNESCAPED_SLASHES), true);
        $this->assertSame('fxTallyVote', $sent['paths']['/x/api/v1/plugins/fx-tally/vote']['post']['operationId']);
    }

    /** A plugin that logs where its lifecycle hooks run and, on a site, places one region record (spec/03, spec/06 Scopes). */
    private static $regionSetupDir = null;
    private function regionSetupPlugin()
    {
        // one copy per run: PHP declares the plugin's class once, from one file
        if (self::$regionSetupDir !== null) {
            return self::$regionSetupDir;
        }
        $dir = HAXCMSPluginEngine::tempDir('haxcms-plugin-test-') . '/fx-region-setup';
        self::$regionSetupDir = $dir;
        mkdir("$dir/src/php", 0775, true);
        file_put_contents("$dir/plugin.yaml", "specVersion: \"0.1.0\"\nid: fx-region-setup\nuuid: c7d3e2f5-8b4a-4f69-9d12-4e6f9a3b7c81\ntitle: Region setup\ndescription: Places a region on each site.\nversion: 0.1.0\nruntimes: [php]\nentry: { php: src/php/Plugin.php }\ncapabilities: [site:write]\nhooks:\n  - name: plugin.after.enable\n  - name: plugin.after.disable\n");
        file_put_contents("$dir/src/php/Plugin.php", <<<'PHP'
<?php
class FxRegionSetupPlugin {
  public function pluginAfterEnable($ctx) {
    $s = $ctx->subject;
    $ctx->log->info('enabled scope=' . $s['scope'] . ' site=' . (($s['siteId'] ?? '') ?: '-') . ' region=' . ($s['options']['region'] ?? '-'));
    if ($s['scope'] === 'site') {
      $ctx->entities->save('region', ['id' => 'fx-region', 'title' => 'Fixture', 'metadata' => ['region' => $s['options']['region'] ?? 'footerPrimary', 'visibility' => 'everywhere', 'page' => null], 'content' => '<p>hi</p><script>alert(1)</script>']);
    }
    return null;
  }
  public function pluginAfterDisable($ctx) {
    $ctx->log->info('disabled scope=' . $ctx->subject['scope']);
    if ($ctx->subject['scope'] === 'site') {
      $ctx->entities->delete('region', 'fx-region');
    }
    return null;
  }
}
PHP
        );
        return $dir;
    }

    private function logged($h, $needle)
    {
        return count(array_filter($h->log, function ($l) use ($needle) {
            return strpos((string) ($l['message'] ?? ''), $needle) !== false;
        })) > 0;
    }

    /**
     * Lifecycle hooks know where they run (spec/06, Scopes): a site's engine says scope site and its id, and install
     * hooks run once per site, not once for every site. A region record a plugin saves goes through core's region
     * storage (checked and sanitized like the region editor's), and its disable hook can take it away again.
     * (Conformance hooks-024 to hooks-028 run the same through the spec's runners.)
     */
    public function testSiteLifecycleHooksRunWithSiteScopeAndStoreRegionRecords(): void
    {
        $s = $this->site();
        $h = $this->host($s);
        $h->load([$this->regionSetupPlugin()]);
        $this->assertSame(200, $h->disable('fx-region-setup')['status']);
        $this->assertTrue($this->logged($h, 'disabled scope=site'));
        $this->assertSame(200, $h->enable('fx-region-setup')['status']);
        $this->assertTrue($this->logged($h, 'enabled scope=site site=6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b'));
        $this->assertFalse($this->logged($h, 'scope=system'));
        $this->assertTrue(isset($h->installed['fx-region-setup:6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b']), 'install is recorded for this site');
        // on disk in core's region storage, content sanitized like page content; a fresh engine reads it back
        $index = json_decode(file_get_contents($s['dir'] . '/_config/entities/regions.json'), true);
        $this->assertSame(['fx-region'], array_column($index['items'], 'id'));
        $content = file_get_contents($s['dir'] . '/_config/regions/fx-region.html');
        $this->assertStringContainsString('<p>hi</p>', $content);
        $this->assertStringNotContainsString('<script', $content);
        $again = $this->host($s);
        $this->assertSame('footerPrimary', $again->records['region']['fx-region']['metadata']['region'] ?? null);
        // disable takes it away
        $this->assertSame(200, $h->disable('fx-region-setup')['status']);
        $this->assertSame([], array_column(json_decode(file_get_contents($s['dir'] . '/_config/entities/regions.json'), true)['items'], 'id'));
        $this->assertFileDoesNotExist($s['dir'] . '/_config/regions/fx-region.html');
        // a record core's region storage would refuse is refused before anything is written
        $this->expectExceptionMessage('region record: metadata.visibility is one of everywhere, page, pageAndChildren');
        $h->saveEntity('region', ['id' => 'bad', 'title' => 'Bad', 'metadata' => ['region' => 'header', 'visibility' => 'nowhere']]);
    }

    /**
     * Enable choices (spec/03): defaults fill in, unknown choices and wrong values answer 400 and run nothing, the
     * choices reach the hooks as subject.options; a subscription scoped to site does not run on the system engine,
     * where choices scoped to site are not asked. Registry entries list the choices for that scope and everySite.
     */
    public function testEnableChoicesAndSubscriptionScopes(): void
    {
        $s = $this->site();
        $h = $this->host($s);
        $h->load([$this->regionSetupPlugin()]);
        $choices = [
            ['property' => 'region', 'title' => 'Which region', 'inputMethod' => 'select', 'options' => ['footerPrimary' => 'Footer', 'header' => 'Header'], 'default' => 'footerPrimary', 'scopes' => ['site']],
            ['property' => 'note', 'title' => 'Note', 'inputMethod' => 'textfield'],
        ];
        $h->get('fx-region-setup')->manifest['enableOptions'] = $choices;
        $h->get('fx-region-setup')->manifest['everySite'] = true;
        $h->disable('fx-region-setup');
        $count = count($h->log);
        $this->assertSame(['status' => 400, 'body' => ['error' => 'unknown enable choice: colour']], $h->enable('fx-region-setup', ['options' => ['colour' => 'red']]));
        $this->assertSame(['status' => 400, 'body' => ['error' => 'enable choice region has the wrong kind of value']], $h->enable('fx-region-setup', ['options' => ['region' => 'sidebar']]));
        $this->assertSame(400, $h->enable('fx-region-setup', ['options' => ['note' => str_repeat('x', 1001)]])['status']);
        $this->assertCount($count, $h->log, 'a refused enable runs nothing');
        $r = $h->enable('fx-region-setup', ['options' => ['region' => 'header']]);
        $this->assertSame(['region' => 'header'], $r['body']['options'] ?? null, json_encode($r));
        $this->assertTrue($this->logged($h, 'region=header'));
        $entry = array_values(array_filter($h->registry(), function ($e) {
            return $e['id'] === 'fx-region-setup';
        }))[0];
        $this->assertTrue($entry['everySite']);
        $this->assertSame(['region', 'note'], array_column($entry['enableOptions'], 'property'));
        $this->assertArrayNotHasKey('scopes', $entry['enableOptions'][0]);

        // the system engine: the site-only choice is not asked, a subscription scoped to site does not run
        $root = HAXCMSPluginEngine::tempDir('haxcms-plugin-test-');
        $this->tmp[] = $root;
        $sys = new HAXCMSPluginHost(['manifest' => null, 'root' => $root, 'now' => 0]);
        $sys->load([$this->regionSetupPlugin()]);
        $p = $sys->get('fx-region-setup');
        $p->manifest['enableOptions'] = [$choices[0]];
        $p->manifest['hooks'][1]['scopes'] = ['site'];
        $this->assertSame(['status' => 400, 'body' => ['error' => 'this plugin has no enable choices here']], $sys->enable('fx-region-setup', ['options' => ['region' => 'header']]));
        $sys->disable('fx-region-setup');
        $this->assertFalse($this->logged($sys, 'disabled scope='), 'the site-scoped disable subscription does not run on the system engine');
        $r = $sys->enable('fx-region-setup');
        $this->assertSame(200, $r['status']);
        $this->assertArrayNotHasKey('options', $r['body']);
        $this->assertTrue($this->logged($sys, 'enabled scope=system site=- region=-'));
    }

    /** Another site folder in the same HAXcms root as $s, as HAXCMSSite-like objects the plugin system takes. */
    private function siteIn(array $s, $name)
    {
        $dir = $s['root'] . "/_sites/$name";
        mkdir("$dir/pages", 0775, true);
        file_put_contents("$dir/site.json", json_encode([
            'id' => sprintf('%08x-0000-4000-8000-%012x', crc32($name), crc32(strrev($name))), 'title' => $name, 'author' => '',
            'description' => '', 'license' => 'by-sa', 'metadata' => ['site' => ['name' => $name]], 'items' => [],
        ]));
        $m = new JSONOutlineSchema();
        $m->load("$dir/site.json");
        $site = new stdClass();
        $site->directory = $s['root'] . '/_sites';
        $site->manifest = $m;
        return $site;
    }

    /**
     * The enable route's layer (spec/03): a site enable checks its choices (400 runs nothing), keeps them on the
     * plugin's record and hands them back to its disable hooks; everySite on a system enable turns it on site by site,
     * and a plugin without everySite is refused. Mirrors haxcms-nodejs test/unit/plugin-region-records.test.cjs.
     */
    public function testEnableChoicesOnTheRecordAndEverySite(): void
    {
        $s = $this->site();
        $o = ['root' => $s['root'], 'user' => HAXCMSPluginSystem::userRecord('admin')];
        $config = $s['root'] . '/_config';
        $regions = function ($site) {
            $f = StorageResolver::siteDirectoryOf($site) . '/_config/entities/regions.json';
            return is_file($f) ? json_decode(file_get_contents($f), true)['items'] : [];
        };
        $refused = HAXCMSPluginSystem::enable($s['site'], 'remix-button', $o + ['options' => ['colour' => 'red']]);
        $this->assertSame(400, $refused['status'], json_encode($refused));
        $this->assertSame('unknown enable choice: colour', $refused['body']['error']);
        $this->assertSame([], $regions($s['site']), 'a refused enable runs nothing');

        $on = HAXCMSPluginSystem::enable($s['site'], 'remix-button', $o + ['options' => ['region' => 'footerSecondary']]);
        $this->assertSame(200, $on['status'], json_encode($on));
        $this->assertSame(['region' => 'footerSecondary'], $on['body']['options']);
        $this->assertSame(['region' => 'footerSecondary'], HAXCMSPluginRecords::optionsOf($config, $s['site'], 'remix-button'));
        $this->assertSame('footerSecondary', $regions($s['site'])[0]['metadata']['region'] ?? null);

        $off = HAXCMSPluginSystem::disable($s['site'], 'remix-button', $o);
        $this->assertSame(200, $off['status'], json_encode($off));
        $this->assertSame([], $regions($s['site']));
        $this->assertNull(HAXCMSPluginRecords::optionsOf($config, $s['site'], 'remix-button'));

        // every site: site by site, not for the system
        HAXCMSPluginSystem::reset();
        $other = $this->siteIn($s, 'other');
        $sites = ['demo' => $s['site'], 'other' => $other];
        $every = HAXCMSPluginSystem::enable(null, 'remix-button', $o + ['everySite' => true, 'loadSite' => function ($name) use ($sites) {
            return $sites[$name] ?? null;
        }]);
        $this->assertSame(200, $every['status'], json_encode($every));
        $this->assertSame([['site' => 'demo', 'status' => 200], ['site' => 'other', 'status' => 200]], $every['body']['siteResults']);
        $this->assertSame(['demo', 'other'], $every['body']['sites'], 'the entry lists the sites it is on for');
        foreach ($sites as $site) {
            $this->assertSame(['remix-with-hax'], array_column($regions($site), 'id'));
        }
        $this->assertSame([], HAXCMSPluginRecords::enabledIds($config, null));
        $this->assertSame(['remix-button'], HAXCMSPluginRecords::enabledIds($config, $other));
        $notEvery = HAXCMSPluginSystem::enable(null, 'glossary', $o + ['everySite' => true]);
        $this->assertSame(409, $notEvery['status']);
        $this->assertSame('this plugin is not turned on site by site', $notEvery['body']['error']);
    }

    /** Turning on a plugin the target cannot run is refused (spec/14). Mirrors haxcms-nodejs plugin-platform-idle.test.cjs. */
    public function testAPluginTheTargetCannotRunIsNotTurnedOn(): void
    {
        $spec = HAXCMSPluginEngine::defaultSpecDir();
        $entry = static function ($engine) {
            return $engine->registry()[0];
        };
        $browser = new HAXCMSPluginEngine(['specDir' => $spec, 'target' => 'browser']);
        $browser->load([$spec . '/conformance/fixtures/fx-exec'], ['enabled' => []]);
        $before = $entry($browser);
        $this->assertSame('available', $before['status']);
        $this->assertSame(['backend.process'], array_column($before['unfit'], 'key'));

        $refused = $browser->enable('fx-exec');
        $this->assertSame(409, $refused['status']);
        $this->assertSame('this plugin cannot run here: Needs running commands on the machine, which the browser does not have', $refused['body']['error']);
        $this->assertSame($before['unfit'], $refused['body']['unmet']);
        $this->assertSame('available', $entry($browser)['status'], 'a refused enable changes nothing');

        // what is limited is said before it is turned on, and it does not stop it
        $visitors = new HAXCMSPluginEngine(['specDir' => $spec, 'target' => 'browser']);
        $visitors->load([$spec . '/conformance/fixtures/fx-routes'], ['enabled' => []]);
        $this->assertSame(['backend.visitors'], array_column($entry($visitors)['limited'], 'key'));
        $this->assertSame([], $entry($visitors)['unfit']);
        $this->assertSame(200, $visitors->enable('fx-routes')['status']);

        // one that was on where its site came from stays inactive and can be turned off
        $moved = new HAXCMSPluginEngine(['specDir' => $spec, 'target' => 'browser']);
        $moved->load([$spec . '/conformance/fixtures/fx-exec'], ['enabled' => ['fx-exec']]);
        $this->assertSame('inactive', $entry($moved)['status']);
        $this->assertSame(200, $moved->disable('fx-exec')['status']);

        $server = new HAXCMSPluginEngine(['specDir' => $spec]);
        $server->load([$spec . '/conformance/fixtures/fx-exec'], ['enabled' => []]);
        $this->assertSame([], $entry($server)['unfit']);
        $this->assertSame(200, $server->enable('fx-exec')['status']);
    }
}
