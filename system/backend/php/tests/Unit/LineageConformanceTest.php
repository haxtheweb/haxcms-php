<?php
/**
 * Lineage conformance (haxtheweb/issues#2743).
 *
 * tests/conformance/entities/lineage.json is this repo's copy of
 * https://github.com/haxtheweb/json-outline-schema/blob/master/conformance/entities/lineage.json.
 * haxcms-nodejs runs the same cases (test/unit/lineage-conformance.test.cjs).
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/HAXCMSLineage.php';

class LineageConformanceTest extends TestCase
{
    private static function doc()
    {
        return json_decode(file_get_contents(__DIR__ . '/../conformance/entities/lineage.json'), true);
    }

    public static function lineageCases()
    {
        $out = array();
        foreach (self::doc()['cases'] as $case) {
            $out[$case['id'] . ' ' . $case['title']] = array($case);
        }
        return $out;
    }

    private static function plain($value)
    {
        $value = json_decode(json_encode($value), true);
        return self::sortKeys($value);
    }

    private static function sortKeys($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        if ($value !== array() && array_keys($value) !== range(0, count($value) - 1)) {
            ksort($value);
        }
        foreach ($value as $k => $v) {
            $value[$k] = self::sortKeys($v);
        }
        return $value;
    }

    private static function removeTree($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            is_dir($path) && !is_link($path) ? self::removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('lineageCases')]
    public function testLineage($case)
    {
        $doc = self::doc();
        $base = sys_get_temp_dir() . '/hax-lineage-conf-' . bin2hex(random_bytes(6));
        $siteDirectory = $base . '/sites/demo';
        mkdir($siteDirectory, 0700, true);
        $site = array('siteDirectory' => $siteDirectory, 'id' => '3c2f6a1e-8b7d-4e55-9f0a-5d1b2c3e4f60');
        try {
            foreach ($case['steps'] as $index => $step) {
                $where = $case['id'] . ' step ' . ($index + 1) . ' (' . $step['op'] . ')';
                $expect = isset($step['expect']) ? $step['expect'] : array();
                $answer = array();
                $error = null;
                try {
                    switch ($step['op']) {
                        case 'definitionMatches':
                            $yaml = \Symfony\Component\Yaml\Yaml::parse(file_get_contents(__DIR__ . '/../../lib/entities.yaml'));
                            $answer = array('matches' => self::plain($yaml['entities']['lineage']) === self::plain($doc['definition']));
                            break;
                        case 'save':
                            HAXCMSLineage::save($site, $step['value']['entries']);
                            break;
                        case 'load':
                            $answer = array('value' => HAXCMSLineage::load($site));
                            break;
                        case 'read':
                            $answer = array('entries' => HAXCMSLineage::entriesOf($site));
                            break;
                        case 'fileExists':
                            $answer = array('exists' => file_exists(str_replace('{site}', $siteDirectory, $step['path'])));
                            break;
                        case 'remixAllowed':
                            $answer = array('allowed' => HAXCMSLineage::remixAllowed($step['entries']));
                            break;
                        case 'shareAlike':
                            $answer = array('shareAlike' => HAXCMSLineage::shareAlike($step['entries']));
                            break;
                        case 'notice':
                            $answer = array('html' => HAXCMSLineage::notice($step['entries']));
                            break;
                        case 'stampNotice':
                            $answer = array('markup' => HAXCMSLineage::stampNotice($step['markup'], $step['entries']));
                            break;
                        default:
                            $this->fail('unknown op ' . $step['op']);
                    }
                } catch (HAXCMSLineageException $e) {
                    $error = $e->errorCode;
                } catch (ConfigStorageException $e) {
                    $error = $e->errorCode;
                }
                if (isset($expect['error'])) {
                    $this->assertSame($expect['error'], $error, $where);
                    continue;
                }
                $this->assertNull($error, $where . ': unexpected ' . $error);
                foreach ($expect as $key => $value) {
                    $this->assertSame(self::plain($value), self::plain($answer[$key]), $where . ': ' . $key);
                }
            }
        } finally {
            self::removeTree($base);
        }
    }
}
