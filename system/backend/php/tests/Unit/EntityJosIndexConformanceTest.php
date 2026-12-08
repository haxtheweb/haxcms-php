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
require_once __DIR__ . '/../../lib/EntityRecordsRequest.php';
require_once __DIR__ . '/../../lib/Regions.php';

class EntityJosIndexConformanceTest extends TestCase
{
    const SITE_UUID = '3c2f6a1e-8b7d-4e55-9f0a-5d1b2c3e4f60';

    private $base;
    private $held = array();

    protected function tearDown(): void
    {
        foreach ($this->held as $handle) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
        $this->held = array();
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
                        return $storage->put($record, !empty($step['create']) ? array_merge(array('create' => true), $scoped) : $scoped);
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

    public static function routeCases()
    {
        $out = array();
        foreach (self::cases('routes')['cases'] as $case) {
            $out[$case['id'] . ' ' . $case['title']] = array($case);
        }
        return $out;
    }

    // the definition for one step: definitionChanges merged in, storage one
    // level down
    private static function changedDefinition($base, $changes)
    {
        foreach ($changes as $name => $value) {
            if ($name === 'storage') {
                $base['storage'] = array_merge($base['storage'], $value);
            } else {
                $base[$name] = $value;
            }
        }
        return $base;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('routeCases')]
    public function testRoutes($case)
    {
        $doc = self::cases('routes');
        // the definition as a JSON object, so an empty {} stays one
        $rawDoc = json_decode(file_get_contents(__DIR__ . '/../conformance/entities/routes.json'));
        $roots = $this->roots();
        $fill = $roots['fill'];
        $context = array('site' => $roots['site'], 'systemDirectory' => $roots['system']);
        if (!empty($case['holdLock'])) {
            // a second open file description: its flock conflicts with the
            // one the save takes, as another process's would
            $options = array('systemDirectory' => $roots['system']);
            $lockPath = $case['holdLock'] === 'system'
                ? SiteWriteLock::systemLockPathFor($options)
                : SiteWriteLock::lockPathFor($roots['site'], $options);
            @mkdir(dirname($lockPath), 0700, true);
            $handle = fopen($lockPath, 'c');
            $this->assertTrue(flock($handle, LOCK_EX | LOCK_NB));
            $this->held[] = $handle;
            $context['lockTimeoutMs'] = 300;
        }
        if (isset($case['context']) && is_array($case['context'])) {
            $context = array_merge($context, $case['context']);
        }
        $rawCase = null;
        foreach ($rawDoc->cases as $candidate) {
            if ($candidate->id === $case['id']) {
                $rawCase = $candidate;
            }
        }
        foreach ($case['steps'] as $index => $step) {
            $expect = isset($step['expect']) ? $step['expect'] : array();
            if ($step['op'] === 'fileExists') {
                $this->assertSame($expect['exists'], file_exists($fill($step['path'])), $case['id'] . ' ' . $step['path']);
                continue;
            }
            if ($step['op'] === 'readFile') {
                $bytes = file_get_contents($fill($step['path']));
                foreach (isset($expect['hasNo']) ? $expect['hasNo'] : array() as $text) {
                    $this->assertFalse(strpos($bytes, $text) !== false, 'file has no ' . $text);
                }
                continue;
            }
            $definition = new EntityDefinition(self::changedDefinition(
                $doc['definition'],
                isset($step['definitionChanges']) ? $step['definitionChanges'] : array()
            ));
            // the body decoded as the route decodes it (objects as stdClass)
            $rawStep = $rawCase->steps[$index];
            $body = property_exists($rawStep, 'body') ? $rawStep->body : null;
            if (isset($step['fillContent'])) {
                $body = $body instanceof stdClass ? clone $body : new stdClass();
                $body->content = str_repeat('x', $step['fillContent']);
            }
            // the address query, parsed as PHP parses a request's
            $query = array();
            if (isset($step['query'])) {
                parse_str($step['query'], $query);
            }
            $result = EntityRecordsRequest::answer(
                $definition,
                array(
                    'method' => $step['method'],
                    'key' => isset($step['key']) ? $step['key'] : null,
                    'query' => $query,
                    'body' => $body,
                    'caller' => isset($step['caller']) ? $step['caller'] : null,
                ),
                $context
            );
            $label = $case['id'] . ' ' . $step['method'] . ' ' . (isset($step['key']) ? $step['key'] : '');
            $data = self::plain($result['data']);
            $this->assertSame($expect['status'], $result['status'], $label . ': ' . json_encode($result['data']));
            if (isset($expect['data'])) {
                $this->assertEquals($expect['data'], $data, $label);
                // the bytes too: an empty metadata object is {}
                $this->assertSame(json_encode($rawStep->expect->data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), json_encode($result['data'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $label . ' as JSON');
            }
            if (isset($expect['dataHas'])) {
                foreach ($expect['dataHas'] as $name => $value) {
                    $this->assertEquals($value, $data[$name], $label . '.' . $name);
                }
            }
            if (isset($expect['reason'])) {
                $this->assertSame($expect['reason'], $data['reason'], $label);
            }
            if (isset($expect['idPattern'])) {
                $this->assertMatchesRegularExpression('/' . $expect['idPattern'] . '/', $data['id'], $label);
            }
            if (isset($expect['retryAfter'])) {
                $this->assertSame($expect['retryAfter'], $result['retryAfter'], $label);
            }
            foreach (isset($expect['contentHas']) ? $expect['contentHas'] : array() as $text) {
                $this->assertTrue(strpos($data['content'], $text) !== false, 'content has ' . $text);
            }
            foreach (isset($expect['contentHasNo']) ? $expect['contentHasNo'] : array() as $text) {
                $this->assertFalse(strpos($data['content'], $text) !== false, 'content has no ' . $text);
            }
        }
    }

    public static function regionCases()
    {
        $out = array();
        foreach (self::cases('regions')['cases'] as $case) {
            $out[$case['id'] . ' ' . $case['title']] = array($case);
        }
        return $out;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('regionCases')]
    public function testRegions($case)
    {
        $doc = self::cases('regions');
        if ($case['kind'] === 'resolve') {
            $ids = array();
            foreach (Regions::forPage($doc['records'], $doc['items'], $case['page']) as $name => $records) {
                $ids[$name] = array_map(function ($record) {
                    return $record['id'];
                }, $records);
            }
            ksort($ids);
            $expect = $case['expect'];
            ksort($expect);
            $this->assertSame($expect, $ids, $case['id']);
            return;
        }
        if ($case['kind'] === 'orphans') {
            $this->assertSame($case['expect'], Regions::orphans($doc['records'], $doc['items']), $case['id']);
            return;
        }
        $roots = $this->roots();
        $raw = json_decode(file_get_contents(__DIR__ . '/../conformance/entities/regions.json'));
        $rawCase = null;
        foreach ($raw->cases as $candidate) {
            if ($candidate->id === $case['id']) {
                $rawCase = $candidate;
            }
        }
        $manifest = new stdClass();
        $manifest->metadata = new stdClass();
        $manifest->metadata->theme = new stdClass();
        $manifest->items = $raw->migrateItems;
        if ($rawCase->themeRegions !== null) {
            $manifest->metadata->theme->regions = $rawCase->themeRegions;
        }
        $siteJson = $roots['siteDirectory'] . '/site.json';
        $encode = function () use ($manifest) {
            return json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
        };
        $before = $encode();
        file_put_contents($siteJson, $before);
        foreach ($doc['migratePages'] as $id => $html) {
            foreach ($doc['migrateItems'] as $item) {
                if ($item['id'] === $id) {
                    @mkdir(dirname($roots['siteDirectory'] . '/' . $item['location']), 0777, true);
                    file_put_contents($roots['siteDirectory'] . '/' . $item['location'], $html);
                }
            }
        }
        $registry = new EntityRegistry($roots['site']);
        $storage = new JosIndexStorage(
            $registry->getDefinition('region'),
            array('site' => $roots['site'], 'systemDirectory' => $roots['system'])
        );
        if (!empty($case['failIndexWrite'])) {
            $storage->indexWriter = function () {
                throw new RuntimeException('injected');
            };
        }
        $readPage = function ($item) use ($roots) {
            return file_get_contents($roots['siteDirectory'] . '/' . $item->location);
        };
        $saveManifest = function () use ($siteJson, $encode) {
            file_put_contents($siteJson, $encode());
        };
        if (!empty($case['expect']['error'])) {
            $threw = false;
            try {
                Regions::movePageRegions($manifest, $readPage, $saveManifest, $storage);
            } catch (Throwable $e) {
                $threw = true;
            }
            $this->assertTrue($threw, $case['id'] . ': expected a failure');
            $this->assertSame($before, file_get_contents($siteJson), $case['id']);
            return;
        }
        Regions::movePageRegions($manifest, $readPage, $saveManifest, $storage);
        if (!empty($case['expect']['untouched'])) {
            $this->assertSame($before, file_get_contents($siteJson), $case['id']);
            $this->assertFalse(file_exists($roots['siteDirectory'] . '/_config'), $case['id']);
            return;
        }
        $stored = array();
        foreach ($storage->readIndex('site') as $record) {
            $stored[] = self::plain($storage->get($record['id'], array('scope' => 'site')));
        }
        $this->assertEquals($case['expect']['records'], $stored, $case['id']);
        $saved = json_decode(file_get_contents($siteJson), true);
        foreach ($case['expect']['itemMetadata'] as $id => $metadata) {
            foreach ($saved['items'] as $item) {
                if ($item['id'] === $id) {
                    $this->assertEquals($metadata, $item['metadata'], $case['id'] . ' ' . $id);
                }
            }
        }
        $this->assertEquals($case['expect']['themeRegions'], $saved['metadata']['theme']['regions'], $case['id']);
    }
}
