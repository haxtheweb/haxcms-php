<?php
use PHPUnit\Framework\TestCase;

/**
 * Records a plugin ships for another plugin's entity, and admin screens a plugin draws itself (haxcms-plugins spec/04
 * Shipped records, spec/07 7.1a; haxtheweb/issues#2958), on a real site folder. The plugins are written here, so the
 * tests do not depend on which fixtures the carried spec copy has; the spec's own cases check the rules in full.
 */
class PluginShippedRecordsTest extends TestCase
{
    const SHIPPED = '22222222-2222-4222-8222-222222222222';
    const COPY = '77777777-7777-4777-8777-777777777777';
    /** PHP loads a plugin's class once per process, so the plugins are written once and each test gets its own site. */
    private static $plugins;
    private $root;
    private $dir;

    public static function setUpBeforeClass(): void
    {
        self::$plugins = HAXCMSPluginEngine::tempDir('haxcms-shipped-plugins-');
        self::write(self::$plugins . '/cards/plugin.yaml', self::manifest('cards', '3f0f7f0a-3c1b-4c52-8f64-0c8d1f6b7a10', "runtimes: [php]\nentry:\n  php: src/php/Plugin.php\nentities: config/entities.yaml\ndatastores: config/datastores.yaml\n"));
        self::write(self::$plugins . '/cards/src/php/Plugin.php', "<?php\nclass CardsPlugin {\n}\n");
        self::write(self::$plugins . '/cards/config/datastores.yaml', "stores:\n  - { id: cards, scope: site, file: cards.json }\n");
        self::write(self::$plugins . '/cards/config/entities.yaml', "entities:\n  card:\n    store: cards\n    shippable: true\n    requiredFields: [title]\n    fields:\n      title: { type: string }\n");
        self::write(self::$plugins . '/deck/plugin.yaml', self::manifest('deck', '8a4e0c52-7b6d-4f0e-9a51-2d3c4b5a6f70', "kind: pack\ndependencies: [cards]\n"));
        self::write(self::$plugins . '/deck/registries/records/card/one.yaml', 'uuid: ' . self::SHIPPED . "\ntitle: From a pack\n");
        self::write(self::$plugins . '/deck/registries/records/card/two.yaml', "title: [not closed\n");
        self::write(self::$plugins . '/builder/plugin.yaml', self::manifest('builder', 'e1a9b8c7-5d4e-4f3a-b2c1-0a9b8c7d6e50', "kind: pack\ntagPrefix: builder-\nadmin: config/admin.yaml\n"));
        self::write(self::$plugins . '/builder/config/admin.yaml', "panel: { title: Builder }\nscreen: { element: builder-screen, html: no }\n");
        self::write(self::$plugins . '/builder/registries/elements/screen.yaml', "tag: builder-screen\npath: frontend/dist/builder.js\nrole: admin\n");
        self::write(self::$plugins . '/builder/registries/elements/helper.yaml', "tag: builder-helper\npath: frontend/dist/builder.js\nrole: admin\n");
        self::write(self::$plugins . '/builder/frontend/dist/builder.js', "export {};\n");
    }

    public static function tearDownAfterClass(): void
    {
        self::remove(self::$plugins);
    }

    protected function setUp(): void
    {
        $this->root = HAXCMSPluginEngine::tempDir('haxcms-shipped-');
        $this->dir = $this->root . '/_sites/demo';
        mkdir($this->dir . '/pages', 0775, true);
        self::write($this->dir . '/site.json', json_encode([
            'id' => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4b', 'title' => 'Demo', 'author' => '', 'description' => '',
            'license' => 'by-sa', 'metadata' => ['site' => ['name' => 'demo']], 'items' => [],
        ]));
    }

    protected function tearDown(): void
    {
        self::remove($this->root);
    }

    private static function remove($dir)
    {
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }

    private static function manifest($id, $uuid, $rest)
    {
        return "specVersion: \"0.1.0\"\nid: $id\nuuid: $uuid\ntitle: " . ucfirst($id) . "\ndescription: Test plugin.\nversion: 0.1.0\n$rest";
    }

    private static function write($full, $text)
    {
        if (!is_dir(dirname($full))) {
            mkdir(dirname($full), 0775, true);
        }
        file_put_contents($full, $text);
    }

    /** The next request's engine over the same site. */
    private function host(array $ids, array $enabled)
    {
        $m = new JSONOutlineSchema();
        $m->load($this->dir . '/site.json');
        $h = new HAXCMSPluginHost(['manifest' => $m, 'siteDirectory' => $this->dir, 'root' => $this->root, 'now' => 0]);
        $h->load(array_map(function ($id) {
            return self::$plugins . "/$id";
        }, $ids), ['enabled' => $enabled]);
        return $h;
    }

    public function testShippedRecordIsListedReadOnlyAndNeverWrittenToTheSite(): void
    {
        $h = $this->host(['cards', 'deck'], ['cards', 'deck']);
        $cards = $h->listRecords('card');
        $this->assertCount(1, $cards);
        $this->assertSame(['plugin' => 'deck', 'title' => 'Deck'], $cards[0]['shipped']);
        $this->assertSame('From a pack', $h->recordOf('card', self::SHIPPED)['title']);

        $save = $h->saveEntity('card', ['uuid' => self::SHIPPED, 'title' => 'Changed']);
        $this->assertSame(409, $save['veto']['status']);
        $delete = $h->deleteEntity('card', self::SHIPPED);
        $this->assertFalse($delete['deleted']);
        $this->assertSame(409, $delete['veto']['status']);
        $this->assertFileDoesNotExist($this->dir . '/_config/data/cards/cards.json');
        $warnings = implode("\n", array_column($h->log, 'message'));
        $this->assertStringContainsString('two.yaml: not a record with a uuid; left out', $warnings, 'a file that does not parse is a warning, never an error');
    }

    public function testCopyIsStoredAsTheSitesOwnAndOutlivesThePlugin(): void
    {
        $h = $this->host(['cards', 'deck'], ['cards', 'deck']);
        $copy = ['uuid' => self::COPY] + $h->recordOf('card', self::SHIPPED);
        $this->assertArrayNotHasKey('veto', $h->saveEntity('card', $copy));
        $stored = json_decode(file_get_contents($this->dir . '/_config/data/cards/cards.json'), true);
        $this->assertSame([self::COPY], array_keys($stored['card']), 'only the copy is stored');
        $this->assertArrayNotHasKey('shipped', $stored['card'][self::COPY]);

        $off = $this->host(['cards', 'deck'], ['cards']);
        $this->assertSame([self::COPY], array_column($off->listRecords('card'), 'uuid'));
        $this->assertNull($off->recordOf('card', self::SHIPPED));
        $by = $off->shippedBy('card', self::SHIPPED);
        $this->assertSame(['deck', 'Deck'], [$by['plugin'], $by['title']]);
        $this->assertNotSame('active', $by['status']);
        $this->assertNull($off->shippedBy('card', self::COPY));
    }

    public function testStoredRecordWithTheSameUuidWins(): void
    {
        $this->host(['cards', 'deck'], ['cards'])->saveEntity('card', ['uuid' => self::SHIPPED, 'title' => 'Mine']);
        $h = $this->host(['cards', 'deck'], ['cards', 'deck']);
        $this->assertSame(['Mine'], array_column($h->listRecords('card'), 'title'));
        $this->assertArrayNotHasKey('veto', $h->saveEntity('card', ['uuid' => self::SHIPPED, 'title' => 'Still mine']));
    }

    /** One address for each way a site is served. */
    public static function siteAddresses(): array
    {
        return [
            'single site' => ['https://example.edu/'],
            'sub-folder' => ['https://example.edu/haxcms/sites/demo/'],
            'multi-site' => ['https://example.edu/sites/demo/'],
            'vanity domain' => ['https://demo.example.edu/'],
            'HAXiam' => ['https://oer.example.edu/abc123/sites/demo/'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('siteAddresses')]
    public function testAScreenThePluginDrawsItselfIsMarked(string $base): void
    {
        $h = $this->host(['builder'], ['builder']);
        $this->assertSame(['panel' => ['title' => 'Builder'], 'screen' => ['element' => 'builder-screen']], $h->registry()[0]['admin']);
        $admin = array_column($h->frontEnd($base)['admin'], null, 'tag');
        $this->assertTrue($admin['builder-screen']['screen']);
        $this->assertArrayNotHasKey('screen', $admin['builder-helper']);
        $this->assertSame($base . 'x/api/v1/plugins/builder/assets/builder.js', $admin['builder-screen']['import']);
        $this->assertSame([], $this->host(['builder'], [])->frontEnd($base)['admin']);
    }
}
