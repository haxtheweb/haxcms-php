<?php
/**
 * JOS index entities and the shared query (haxtheweb/issues#3055 Phase 3).
 *
 * Runs tests/conformance/entities/jos-index.json and query.json, this repo's
 * copies of the cases in
 * https://github.com/haxtheweb/json-outline-schema/tree/master/conformance/entities
 * haxcms-nodejs runs the same cases (test/unit/entity-conformance.test.cjs);
 * a case id names the same behavior in both backends.
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/EntityRegistry.php';
require_once __DIR__ . '/../../lib/JosIndexStorage.php';
require_once __DIR__ . '/../../lib/EntityQuery.php';
require_once __DIR__ . '/../../lib/ReadOnlyStorage.php';

class EntityJosIndexConformanceTest extends TestCase
{
    const SITE_UUID = '3c2f6a1e-8b7d-4e55-9f0a-5d1b2c3e4f60';

    private $base;

    protected function tearDown(): void
    {
        if ($this->base && is_dir($this->base)) {
            self::rrmdir($this->base);
        }
        $this->base = null;
    }

    private static function cases($name)
    {
        return json_decode(file_get_contents(__DIR__ . '/../conformance/entities/' . $name . '.json'), true);
    }

    private static function rrmdir($dir)
    {
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                self::rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function roots()
    {
        $this->base = sys_get_temp_dir() . '/hax-josindex-conf-' . bin2hex(random_bytes(6));
        $siteDirectory = $this->base . '/sites/demo';
        mkdir($siteDirectory, 0777, true);
        $system = $this->base . '/_config';
        mkdir($system, 0777, true);
        $fill = function ($template) use ($system, $siteDirectory) {
            return str_replace(array('{system}', '{site}', '{siteUuid}'), array($system, $siteDirectory, self::SITE_UUID), $template);
        };
        return array(
            'system' => $system,
            'siteDirectory' => $siteDirectory,
            'site' => array('siteDirectory' => $siteDirectory, 'id' => self::SITE_UUID),
            'fill' => $fill,
        );
    }

    private static function siteFiles($dir, $prefix = '')
    {
        $out = array();
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (is_dir($dir . '/' . $entry)) {
                $out = array_merge($out, self::siteFiles($dir . '/' . $entry, $prefix . $entry . '/'));
            } else {
                $out[] = $prefix . $entry;
            }
        }
        return $out;
    }

    // a value as plain JSON arrays, so {} and an empty array compare alike
    private static function plain($value)
    {
        return json_decode(json_encode($value), true);
    }

    private static function errorCodeOf($e)
    {
        return isset($e->errorCode) ? $e->errorCode : null;
    }

    public static function josIndexCases()
    {
        $out = array();
        foreach (self::cases('jos-index')['cases'] as $case) {
            $out[$case['id'] . ' ' . $case['title']] = array($case);
        }
        return $out;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('josIndexCases')]
    public function testJosIndex($case)
    {
        $doc = self::cases('jos-index');
        if (!empty($case['links']) && DIRECTORY_SEPARATOR === '\\') {
            $this->markTestSkipped('making a link needs a privilege on Windows');
        }
        $roots = $this->roots();
        $fill = $roots['fill'];
        $storage = new JosIndexStorage(
            new EntityDefinition($doc['definition']),
            array('systemDirectory' => $roots['system'], 'site' => $roots['site'])
        );
        foreach ($case['steps'] as $step) {
            $expect = isset($step['expect']) ? $step['expect'] : array();
            $scoped = isset($step['scope']) ? array('scope' => $step['scope']) : array();
            $run = function () use ($storage, $step, $scoped) {
                switch ($step['op']) {
                    case 'save':
                        $record = $step['record'];
                        if (isset($step['fillContent'])) {
                            $record['content'] = str_repeat('x', $step['fillContent']);
                        }
                        return $storage->put($record, $scoped);
                    case 'load':
                        return $storage->get($step['key'], $scoped);
                    case 'delete':
                        $storage->remove($step['key'], $scoped);
                        return null;
                    case 'list':
                        $answer = $storage->query(array('limit' => 500), $scoped);
                        return $answer['items'];
                    case 'listRecords':
                        $answer = $storage->query(array(), $scoped);
                        return $answer['items'];
                }
                return null;
            };
            if (isset($expect['error']) || !empty($expect['errorAny'])) {
                $code = null;
                try {
                    $run();
                } catch (Throwable $e) {
                    $code = self::errorCodeOf($e);
                    if ($code === null) {
                        $code = '*';
                    }
                }
                $this->assertNotNull($code, $case['id'] . ': expected a refusal');
                if (isset($expect['error'])) {
                    $this->assertSame($expect['error'], $code, $case['id']);
                }
                continue;
            }
            switch ($step['op']) {
                case 'armFailure':
                    // the next index write fails, after the HTML is written
                    $storage->indexWriter = function () {
                        throw new RuntimeException('injected');
                    };
                    break;
                case 'readFile':
                    $this->assertSame($expect['bytes'], file_get_contents($fill($step['path'])), $case['id']);
                    break;
                case 'writeFile':
                    @mkdir(dirname($fill($step['path'])), 0777, true);
                    file_put_contents($fill($step['path']), $step['bytes']);
                    break;
                case 'removeFile':
                    unlink($fill($step['path']));
                    break;
                case 'symlink':
                    @mkdir(dirname($fill($step['path'])), 0777, true);
                    symlink($fill($step['target']), $fill($step['path']));
                    break;
                case 'fileExists':
                    $this->assertSame($expect['exists'], file_exists($fill($step['path'])), $case['id'] . ' ' . $step['path']);
                    break;
                case 'listDir':
                    $names = array_values(array_diff(scandir($fill($step['path'])), array('.', '..')));
                    sort($names);
                    $this->assertSame($expect['names'], $names, $case['id']);
                    break;
                case 'siteFolderHasNo':
                    foreach (self::siteFiles($roots['siteDirectory']) as $file) {
                        $this->assertFalse(substr($file, -strlen($step['path'])) === $step['path'], $step['path'] . ' is under the site folder');
                    }
                    break;
                case 'indexIds':
                    $file = isset($step['scope']) && $step['scope'] === 'user'
                        ? $fill('{system}/user/entities/conformance-indexs.json')
                        : $fill('{site}/_config/entities/conformance-indexs.json');
                    $parsed = json_decode(file_get_contents($file), true);
                    $this->assertSame($expect['keys'], array_map(function ($item) {
                        return $item['id'];
                    }, $parsed['items']), $case['id']);
                    break;
                default:
                    $result = self::plain($run());
                    if (array_key_exists('value', $expect)) {
                        $this->assertSame($expect['value'], $result, $case['id']);
                    }
                    if (isset($expect['record'])) {
                        $this->assertEquals($expect['record'], $result, $case['id']);
                    }
                    if (isset($expect['keys'])) {
                        $this->assertSame($expect['keys'], array_map(function ($r) {
                            return $r['id'];
                        }, $result), $case['id']);
                    }
                    if (isset($expect['count'])) {
                        $this->assertCount($expect['count'], $result, $case['id']);
                    }
                    if (isset($expect['records'])) {
                        $this->assertEquals($expect['records'], $result, $case['id']);
                    }
                    if (isset($expect['idPattern'])) {
                        $this->assertMatchesRegularExpression('/' . $expect['idPattern'] . '/', $result['id'], $case['id']);
                    }
                    foreach (array('title', 'content') as $field) {
                        if (array_key_exists($field, $expect)) {
                            $this->assertSame($expect[$field], $result[$field], $case['id']);
                        }
                    }
                    foreach (isset($expect['contentHas']) ? $expect['contentHas'] : array() as $text) {
                        $this->assertStringContainsString($text, $result['content'], $case['id']);
                    }
                    foreach (isset($expect['contentHasNo']) ? $expect['contentHasNo'] : array() as $text) {
                        $this->assertStringNotContainsString($text, $result['content'], $case['id']);
                    }
            }
        }
    }

    public static function queryCases()
    {
        $out = array();
        foreach (array('function', 'jos.index', 'item') as $via) {
            foreach (self::cases('query')['cases'] as $case) {
                $out[$case['id'] . ' (' . $via . ') ' . $case['title']] = array($case, $via);
            }
        }
        return $out;
    }

    private static function queryDefinition($doc, $storageType)
    {
        return new EntityDefinition(array(
            'type' => 'conformance-query',
            'scope' => 'site',
            'description' => 'query cases',
            'primaryKey' => $doc['fields']['primaryKey'],
            'storage' => $storageType === 'jos.index'
                ? array('type' => 'jos.index', 'enabled' => true, 'scope' => 'site', 'location' => 'q/{key}.html')
                : array('type' => 'jos.items', 'enabled' => true, 'scope' => 'site'),
            'supportedOperations' => array('load', 'list'),
            'filterableFields' => $doc['fields']['filterableFields'],
            'sortableFields' => $doc['fields']['sortableFields'],
            'selectableFields' => $doc['fields']['selectableFields'],
            'auth' => 'internal',
            'enabled' => true,
        ));
    }

    // the same cases through the query function, a jos.index list and the
    // item list, so the three answer alike
    #[\PHPUnit\Framework\Attributes\DataProvider('queryCases')]
    public function testQuery($case, $via)
    {
        $doc = self::cases('query');
        if (isset($case['records']) && $case['records'] === 'many') {
            $records = array();
            for ($i = 0; $i < $doc['manyRecords']['count']; $i++) {
                $records[] = array(
                    'id' => $doc['manyRecords']['idPrefix'] . str_pad((string) $i, 2, '0', STR_PAD_LEFT),
                    'title' => 'Many ' . $i,
                    'order' => 0,
                    'metadata' => array(),
                );
            }
        } else {
            $records = $doc['records'];
        }
        $roots = $this->roots();
        $ask = function () use ($via, $records, $case, $doc, $roots) {
            if ($via === 'function') {
                return EntityQuery::records($records, $case['query'], $doc['fields']);
            }
            if ($via === 'item') {
                $storage = new ItemStorage(self::queryDefinition($doc, 'jos.items'), array(
                    'site' => array('manifest' => array('items' => $records)),
                ));
                return $storage->query($case['query']);
            }
            $storage = new JosIndexStorage(self::queryDefinition($doc, 'jos.index'), array(
                'systemDirectory' => $roots['system'],
                'site' => $roots['site'],
            ));
            foreach ($records as $record) {
                $storage->put(array(
                    'id' => $record['id'],
                    'title' => $record['title'],
                    'order' => $record['order'],
                    'metadata' => $record['metadata'],
                ));
            }
            return $storage->query($case['query']);
        };
        if (isset($case['expect']['error'])) {
            $code = null;
            try {
                $ask();
            } catch (Throwable $e) {
                $code = self::errorCodeOf($e);
            }
            $this->assertSame($case['expect']['error'], $code, $case['id']);
            return;
        }
        $answer = self::plain($ask());
        if (isset($case['expect']['ids'])) {
            $this->assertSame($case['expect']['ids'], array_map(function ($r) {
                return $r['id'];
            }, $answer['items']), $case['id']);
        }
        if (isset($case['expect']['total'])) {
            $this->assertSame($case['expect']['total'], $answer['total'], $case['id']);
        }
        if (isset($case['expect']['count'])) {
            $this->assertCount($case['expect']['count'], $answer['items'], $case['id']);
        }
        if (isset($case['expect']['first'])) {
            $this->assertSame($case['expect']['first'], $answer['items'][0], $case['id']);
        }
    }
}
