<?php
/**
 * Job conformance (haxtheweb/issues#3460).
 *
 * tests/conformance/entities/jobs.json is this repo's copy of
 * https://github.com/haxtheweb/json-outline-schema/blob/master/conformance/entities/jobs.json.
 * haxcms-nodejs runs the same cases (test/unit/jobs-conformance.test.cjs); a
 * case id names the same behavior in both backends. A kind in the file is a
 * script of step reports, run here by a runner that reads the script.
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/HAXCMSJobs.php';

class JobsConformanceTest extends TestCase
{
    private static function doc()
    {
        return json_decode(file_get_contents(__DIR__ . '/../conformance/entities/jobs.json'), true);
    }

    public static function jobCases()
    {
        $out = array();
        foreach (self::doc()['cases'] as $case) {
            $out[$case['id'] . ' ' . $case['title']] = array($case);
        }
        return $out;
    }

    // plain arrays all the way down, keys sorted, so stdClass and arrays compare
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

    private function assertSubset($actual, $expected, $where)
    {
        $actual = self::plain($actual);
        foreach ($expected as $key => $value) {
            $this->assertArrayHasKey($key, is_array($actual) ? $actual : array(), $where . ': ' . $key);
            $this->assertSame(self::plain($value), $actual[$key], $where . ': ' . $key);
        }
    }

    public function testLimitsMatchTheCases()
    {
        $this->assertSame(self::doc()['limits'], HAXCMSJobs::limits());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('jobCases')]
    public function testJobs($case)
    {
        $doc = self::doc();
        $system = sys_get_temp_dir() . '/hax-jobs-conf-' . bin2hex(random_bytes(6));
        mkdir($system, 0700, true);
        $clock = HAXCMSJobs::ms($doc['start']);
        $jobs = new HAXCMSJobs(array(
            'systemDirectory' => $system,
            'now' => function () use (&$clock) {
                return $clock;
            },
            'log' => function () {
            },
        ));
        foreach ($doc['kinds'] as $name => $kind) {
            $spec = array(
                'steps' => $kind['steps'],
                'run' => function ($input, $ctx) use ($kind, &$clock) {
                    foreach ($kind['script'] as $line) {
                        if (isset($line['step'])) {
                            $ctx->step($line['step'], isset($line['progress']) ? $line['progress'] : null);
                        } elseif (isset($line['elapse'])) {
                            $clock += $line['elapse'] * 1000;
                        } elseif (isset($line['fail'])) {
                            throw new HAXCMSJobError($line['fail']);
                        } elseif (isset($line['crash'])) {
                            throw new RuntimeException($line['crash']);
                        } elseif (array_key_exists('result', $line)) {
                            return $line['result'] === array() ? new stdClass() : $line['result'];
                        }
                    }
                    return new stdClass();
                },
            );
            if (isset($kind['timeLimitSeconds'])) {
                $spec['timeLimitSeconds'] = $kind['timeLimitSeconds'];
            }
            HAXCMSJobs::registerKind($name, $spec);
        }
        $ids = array();
        $aliasOf = function ($id) use (&$ids) {
            $alias = array_search($id, $ids, true);
            return $alias === false ? $id : $alias;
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
                            $answer = array('matches' => self::plain($yaml['entities']['job']) === self::plain($doc['definition']));
                            break;
                        case 'start':
                            $answer = $jobs->start($step['kind'], isset($step['input']) ? $step['input'] : array(), $step['owner']);
                            if (isset($step['as'])) {
                                $ids[$step['as']] = $answer['job']['id'];
                            }
                            break;
                        case 'run':
                            $answer = $jobs->run($ids[$step['job']]);
                            break;
                        case 'step':
                            try {
                                $jobs->step($ids[$step['job']], $step['step'], isset($step['progress']) ? $step['progress'] : null);
                            } catch (HAXCMSJobStopped $e) {
                                // stopped: nothing to report
                            }
                            break;
                        case 'get':
                            $answer = $jobs->get($ids[$step['job']], $step['owner']);
                            break;
                        case 'getId':
                            $answer = $jobs->get($step['id'], $step['owner']);
                            break;
                        case 'list':
                            $answer = $jobs->listJobs($step['owner']);
                            break;
                        case 'cancel':
                            $answer = $jobs->cancel($ids[$step['job']], $step['owner']);
                            break;
                        case 'clock':
                            $clock += $step['advanceSeconds'] * 1000;
                            break;
                        case 'readRecord':
                            $answer = array('record' => $jobs->readRecord($ids[$step['job']]));
                            break;
                        case 'listDir':
                            $path = str_replace('{system}', $system, $step['path']);
                            $names = is_dir($path) ? array_values(array_filter(scandir($path), function ($n) {
                                return $n[0] !== '.';
                            })) : array();
                            sort($names);
                            $answer = array('names' => $names);
                            break;
                        default:
                            $this->fail('unknown op ' . $step['op']);
                    }
                } catch (HAXCMSJobsException $e) {
                    $error = $e->errorCode;
                }
                if (isset($expect['error'])) {
                    $this->assertSame($expect['error'], $error, $where);
                    continue;
                }
                $this->assertNull($error, $where . ': unexpected ' . $error);
                if (isset($expect['idPattern'])) {
                    $this->assertMatchesRegularExpression('/' . $expect['idPattern'] . '/', $answer['job']['id'], $where);
                }
                if (isset($expect['job'])) {
                    $this->assertSubset($answer['job'], $expect['job'], $where);
                }
                if (isset($expect['record'])) {
                    $this->assertSubset($answer['record'], $expect['record'], $where);
                }
                if (isset($expect['keys'])) {
                    $keys = array_keys($answer['job']);
                    sort($keys);
                    $this->assertSame($expect['keys'], $keys, $where);
                }
                if (isset($expect['next'])) {
                    $this->assertSame($expect['next'], array_map($aliasOf, $answer['next']), $where);
                }
                if (isset($expect['jobs'])) {
                    $this->assertSame($expect['jobs'], array_map(function ($job) use ($aliasOf) {
                        return $aliasOf($job['id']);
                    }, $answer['jobs']), $where);
                }
                if (isset($expect['names'])) {
                    $this->assertSame($expect['names'], $answer['names'], $where);
                }
                if (array_key_exists('matches', $expect)) {
                    $this->assertSame($expect['matches'], $answer['matches'], $where);
                }
            }
        } finally {
            foreach (array_keys($doc['kinds']) as $name) {
                HAXCMSJobs::unregisterKind($name);
            }
            self::removeTree($system);
        }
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
}
