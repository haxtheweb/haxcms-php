<?php
/**
 * Publishing settings conformance (haxtheweb/issues#3483).
 *
 * tests/conformance/entities/publishing.json is this repo's copy of
 * https://github.com/haxtheweb/json-outline-schema/blob/master/conformance/entities/publishing.json.
 * haxcms-nodejs runs the same cases (test/unit/publishing-conformance.test.cjs).
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/HAXCMSPublishing.php';

class PublishingConformanceTest extends TestCase
{
    private static function doc()
    {
        return json_decode(file_get_contents(__DIR__ . '/../conformance/entities/publishing.json'), true);
    }

    public static function publishingCases()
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

    #[\PHPUnit\Framework\Attributes\DataProvider('publishingCases')]
    public function testPublishing($case)
    {
        $doc = self::doc();
        $base = sys_get_temp_dir() . '/hax-publishing-conf-' . bin2hex(random_bytes(6));
        $siteDirectory = $base . '/sites/demo';
        $system = $base . '/_config';
        mkdir($siteDirectory, 0700, true);
        mkdir($system, 0700, true);
        $uuid = '3c2f6a1e-8b7d-4e55-9f0a-5d1b2c3e4f61';
        $site = array('siteDirectory' => $siteDirectory, 'id' => $uuid);
        // a system folder of its own: siteData lives under it
        $hadHaxcms = array_key_exists('HAXCMS', $GLOBALS);
        $savedHaxcms = $hadHaxcms ? $GLOBALS['HAXCMS'] : null;
        $GLOBALS['HAXCMS'] = (object) array('configDirectory' => $system);
        $expand = function ($path) use ($siteDirectory, $system, $uuid) {
            return str_replace(array('{site}', '{system}', '{siteUuid}'), array($siteDirectory, $system, $uuid), $path);
        };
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
                            $answer = array('matches' => self::plain($yaml['entities']['publishing']) === self::plain($doc['definition']));
                            break;
                        case 'save':
                            HAXCMSPublishing::save($site, $step['value']);
                            break;
                        case 'setLocked':
                            HAXCMSPublishing::setLocked($site, $step['locked']);
                            break;
                        case 'applyInstallLocks':
                            $file = $system . '/settings/lockedWaypoints.json';
                            if (is_file($file)) {
                                unlink($file);
                            }
                            if ($step['setting'] !== null) {
                                if (!is_dir(dirname($file))) {
                                    mkdir(dirname($file), 0700, true);
                                }
                                file_put_contents($file, json_encode($step['setting']));
                            }
                            $answer = array('warnings' => HAXCMSPublishing::applyInstallLocks($site, $GLOBALS['HAXCMS']));
                            break;
                        case 'load':
                            $answer = array('value' => HAXCMSPublishing::load($site));
                            break;
                        case 'settings':
                            $answer = array('value' => HAXCMSPublishing::settingsFor($site));
                            break;
                        case 'fileExists':
                            $answer = array('exists' => file_exists($expand($step['path'])));
                            break;
                        default:
                            $this->fail('unknown op ' . $step['op']);
                    }
                } catch (HAXCMSPublishingException $e) {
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
            if ($hadHaxcms) {
                $GLOBALS['HAXCMS'] = $savedHaxcms;
            } else {
                unset($GLOBALS['HAXCMS']);
            }
            self::removeTree($base);
        }
    }
}
