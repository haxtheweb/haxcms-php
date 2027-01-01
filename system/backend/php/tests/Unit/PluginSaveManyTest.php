<?php
/**
 * ctx->entities->saveMany (haxcms-plugins spec/13; haxtheweb/issues#3600) on a real site folder: one write of the
 * store for the whole list, while each record keeps the hooks, veto and conflict check a single save has. The plugin is
 * written here, so the tests do not depend on which fixtures the carried spec copy has.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../../test/plugins/host-factory.php';

class PluginSaveManyTest extends TestCase
{
    private static $plugins;
    private $host;
    private $ctx;
    private $file;

    public static function setUpBeforeClass(): void
    {
        // PHP loads a plugin's class once per process, so it is written once and each test gets its own site
        self::$plugins = HAXCMSPluginEngine::tempDir('haxcms-save-many-plugins-');
        $files = [
            'plugin.yaml' => "specVersion: \"0.1.0\"\nid: save-many-lines\nuuid: 7f6d8f0e-52a7-4c0b-8f1b-6a2c7f9e1d01\ntitle: Lines\ndescription: Test plugin.\nversion: 0.1.0\nruntimes: [php]\nentry:\n  php: src/php/Plugin.php\n"
                . "entities: config/entities.yaml\ndatastores: config/datastores.yaml\nhooks:\n  - { name: entity.before.create, entities: [line] }\n  - { name: entity.after.create, entities: [line] }\n  - { name: entity.after.update, entities: [line] }\n",
            'config/datastores.yaml' => "stores:\n  - { id: lines, scope: site, file: lines.json }\n",
            'config/entities.yaml' => "entities:\n  line:\n    store: lines\n    requiredFields: [title]\n    fields:\n      title: { type: string }\n",
            'src/php/Plugin.php' => <<<'PHP'
<?php
class SaveManyLinesPlugin {
  public static $seen = [];
  private function note($ctx, $hook) {
    self::$seen[] = "$hook {$ctx->subject['title']}: " . count($ctx->storage->read('lines')['line'] ?? []);
  }
  public function entityBeforeCreate($ctx) {
    $this->note($ctx, 'before');
    return $ctx->subject['title'] === 'No' ? $ctx->veto('not this one', 422) : $ctx->subject;
  }
  public function entityAfterCreate($ctx) { $this->note($ctx, 'created'); }
  public function entityAfterUpdate($ctx) { $this->note($ctx, 'updated'); }
}
PHP,
        ];
        foreach ($files as $path => $text) {
            $full = self::$plugins . "/save-many-lines/$path";
            if (!is_dir(dirname($full))) {
                mkdir(dirname($full), 0775, true);
            }
            file_put_contents($full, $text);
        }
    }

    protected function setUp(): void
    {
        $this->host = haxcms_plugin_test_host([]);
        $this->host->load([self::$plugins . '/save-many-lines']);
        $this->ctx = $this->host->makeCtx($this->host->get('save-many-lines'));
        $this->file = $this->host->siteDirectory . '/_config/data/save-many-lines/lines.json';
        SaveManyLinesPlugin::$seen = [];
    }

    private function stored(): array
    {
        return json_decode(file_get_contents($this->file), true)['line'];
    }

    public function testAListIsWrittenOnceAndEachRecordKeepsItsHooksAndItsAnswer(): void
    {
        $r = $this->ctx->entities->saveMany('line', [['uuid' => 'a', 'title' => 'A'], ['uuid' => 'n', 'title' => 'No'], ['uuid' => 'b', 'title' => 'B'], ['uuid' => 'a', 'title' => 'A2']]);
        $this->assertSame(['A', null, 'B', 'A2'], array_map(fn ($x) => $x['record']['title'] ?? null, $r));
        $this->assertSame(['not this one', 422], [$r[1]['veto']['message'], $r[1]['veto']['status']]);
        // nothing is stored while the before hooks run, and everything is when the after hooks do
        $this->assertSame(['before A: 0', 'before No: 0', 'before B: 0', 'created A: 2', 'created B: 2', 'updated A2: 2'], SaveManyLinesPlugin::$seen);
        $this->assertSame(['a' => 'A2', 'b' => 'B'], array_column($this->stored(), 'title', 'uuid'));
    }

    public function testSavingOneIsAsItWas(): void
    {
        $this->ctx->entities->save('line', ['uuid' => 'a', 'title' => 'A']);
        $this->ctx->entities->save('line', ['uuid' => 'b', 'title' => 'B']);
        $this->assertSame(['before A: 0', 'created A: 1', 'before B: 1', 'created B: 2'], SaveManyLinesPlugin::$seen);
    }

    public function testACopySomeoneElseChangedIsRefusedAndTheRestAreSaved(): void
    {
        $this->ctx->entities->save('line', ['uuid' => 'a', 'title' => 'A']);
        $mine = $this->ctx->entities->get('line', 'a');
        $this->host->makeCtx($this->host->get('save-many-lines'))->entities->save('line', ['uuid' => 'a', 'title' => 'Theirs']);
        $r = $this->ctx->entities->saveMany('line', [array_merge($mine, ['title' => 'Mine']), ['uuid' => 'b', 'title' => 'B']]);
        $this->assertTrue($r[0]['conflict']);
        $this->assertSame('Theirs', $r[0]['record']['title']);
        $this->assertSame(['a' => 'Theirs', 'b' => 'B'], array_column($this->stored(), 'title', 'uuid'));
    }

    public function testOneThatThrowsEndsTheListAndTheOnesBeforeItAreKept(): void
    {
        try {
            $this->ctx->entities->saveMany('line', [['uuid' => 'a', 'title' => 'A'], null, ['uuid' => 'b', 'title' => 'B']]);
            $this->fail('a record that is no record was taken');
        } catch (\TypeError $e) {
            $this->assertSame(['a' => 'A'], array_column($this->stored(), 'title', 'uuid'));
            $this->assertContains('created A: 1', SaveManyLinesPlugin::$seen);
        }
    }

    public function testAnEmptyOrRefusedListWritesNothing(): void
    {
        $this->assertSame([], $this->ctx->entities->saveMany('line', []));
        $this->ctx->entities->saveMany('line', [['uuid' => 'n', 'title' => 'No']]);
        $this->assertFileDoesNotExist($this->file);
        $this->expectExceptionMessage('takes a list of records');
        $this->ctx->entities->saveMany('line', 'A');
    }

    public function testAnAtomicTransactionPutsTheWholeListBack(): void
    {
        $this->ctx->entities->save('line', ['uuid' => 'a', 'title' => 'A']);
        try {
            $this->host->transaction(function () {
                $this->ctx->entities->saveMany('line', [['uuid' => 'b', 'title' => 'B'], ['uuid' => 'c', 'title' => 'C']]);
                throw new RuntimeException('stop');
            }, ['atomic' => true]);
        } catch (RuntimeException $e) {
            $this->assertSame('stop', $e->getMessage());
        }
        $this->assertSame(['a' => 'A'], array_column($this->stored(), 'title', 'uuid'));
    }
}
