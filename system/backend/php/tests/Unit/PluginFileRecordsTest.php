<?php
/**
 * What a plugin reads as `file` records (haxcms-plugins spec/13, entities.list; haxtheweb/issues#3595) is the site's own
 * file index: only the fields the spec names, followed when the index changes, and never written.
 * The same for `template` records: the index of the templates saved with the site.
 * Mirrors haxcms-nodejs test/unit/plugin-file-records.test.cjs.
 */

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../../../test/plugins/host-factory.php';

class PluginFileRecordsTest extends TestCase
{
    private const A = 'f0000000-0000-4000-8000-000000000001';
    private const B = 'f0000000-0000-4000-8000-000000000002';

    private function record($uuid, $name)
    {
        return ['uuid' => $uuid, 'path' => "files/$name", 'name' => $name, 'mimetype' => 'image/png', 'size' => 10, 'dateCreated' => 1767225600, 'width' => null, 'fullUrl' => "/var/www/sites/x/files/$name"];
    }

    private function write($index, array $files)
    {
        if (!is_dir(dirname($index))) {
            mkdir(dirname($index), 0775, true);
        }
        file_put_contents($index, json_encode(['schema' => 'HAXCMS-FILE-SCHEMA-V1', 'data' => ['files' => $files]]));
    }

    public function testFileRecordsAreTheIndexWithOnlyTheFieldsTheSpecNames(): void
    {
        $host = haxcms_plugin_test_host([]);
        $index = $host->siteDirectory . '/files/files.json';
        $this->write($index, [$this->record(self::A, 'a.png'), ['name' => 'no uuid'], null]);
        $this->assertSame([['uuid' => self::A, 'path' => 'files/a.png', 'name' => 'a.png', 'mimetype' => 'image/png', 'size' => 10, 'dateCreated' => 1767225600]], $host->listRecords('file'));
        $this->assertSame('a.png', $host->recordOf('file', self::A)['name']);
        $this->assertNull($host->recordOf('file', self::B));

        // the same engine follows an upload
        $this->write($index, [$this->record(self::A, 'a.png'), $this->record(self::B, 'b.png')]);
        $this->assertSame(['a.png', 'b.png'], array_column($host->listRecords('file'), 'name'));
    }

    public function testAMissingOrBrokenIndexListsNothingAndIsLeftAsItIs(): void
    {
        $host = haxcms_plugin_test_host([]);
        $index = $host->siteDirectory . '/files/files.json';
        $this->assertSame([], $host->listRecords('file'));
        $this->assertFileDoesNotExist($index);
        $this->write($index, []);
        file_put_contents($index, '{ not json');
        $this->assertSame([], $host->listRecords('file'));
        $this->assertSame('{ not json', file_get_contents($index));
    }

    public function testTemplateRecordsAreTheSitesOwnReadOnlyAndWithoutContent(): void
    {
        $host = haxcms_plugin_test_host([]);
        $this->assertSame([], $host->listRecords('template'));
        $index = $host->siteDirectory . '/_config/entities/templates.json';
        if (!is_dir(dirname($index))) {
            mkdir(dirname($index), 0775, true);
        }
        $id = 'a0000000-0000-4000-8000-000000000001';
        $metadata = ['templateType' => 'page', 'tags' => ['Lab']];
        file_put_contents($index, json_encode(['items' => [['id' => $id, 'title' => 'Lesson', 'metadata' => $metadata, 'content' => 'x']]]));
        $this->assertEquals([['id' => $id, 'title' => 'Lesson', 'metadata' => $metadata]], $host->listRecords('template'));
        $this->assertSame('Lesson', $host->recordOf('template', $id)['title']);
        $this->expectExceptionMessage('read only');
        $host->requireCap((object) ['id' => 'x', 'manifest' => ['capabilities' => ['site:write']]], 'template', 'write');
    }
}
