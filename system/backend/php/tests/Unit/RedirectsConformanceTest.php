<?php
/**
 * Redirects conformance (haxtheweb/issues#3580).
 *
 * tests/conformance/entities/redirects.json is this repo's copy of
 * https://github.com/haxtheweb/json-outline-schema/blob/master/conformance/entities/redirects.json.
 * haxcms-nodejs runs the same cases (test/unit/redirects-conformance.test.cjs).
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/SiteRedirects.php';

class RedirectsConformanceTest extends TestCase
{
    private static function doc()
    {
        return json_decode(file_get_contents(__DIR__ . '/../conformance/entities/redirects.json'), true);
    }

    public static function redirectsCases()
    {
        $out = array();
        foreach (self::doc()['cases'] as $case) {
            $out[$case['id'] . ' ' . $case['title']] = array($case);
        }
        return $out;
    }

    private static function removeTree($dir)
    {
        foreach (is_dir($dir) ? scandir($dir) : array() as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            is_dir($path) && !is_link($path) ? self::removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    // a list with this many redirects set by hand and this many automatic ones
    private static function filledList($step)
    {
        $pad = str_repeat('a', $step['length'] ?? 0);
        $list = array();
        for ($i = 1; $i <= $step['manual']; $i++) {
            $list[] = array('from' => 'by-hand-' . $i, 'item' => 'item-0', 'source' => 'manual');
        }
        for ($i = 1; $i <= $step['automatic']; $i++) {
            $list[] = array('from' => 'old-' . $i . $pad, 'item' => 'item-' . $i, 'source' => 'auto');
        }
        return $list;
    }

    // that list, then this many pages that move
    private static function recordAtCap($site, $step)
    {
        $list = self::filledList($step);
        $before = $after = array();
        for ($i = 1; $i <= $step['moved']; $i++) {
            $before['page-' . $i] = array('slug' => 'moved-' . $i);
            $after['page-' . $i] = array('slug' => 'now-' . $i);
        }
        $out = SiteRedirects::recordMoves($list, $before, $after);
        $automatic = array_values(array_filter($out, function ($r) {
            return $r['source'] === 'auto';
        }));
        $answer = array(
            'count' => count($out),
            'manual' => count($out) - count($automatic),
            'firstAutomatic' => $automatic ? $automatic[0]['from'] : null,
            'last' => $out[count($out) - 1]['from'],
        );
        if (!empty($step['save'])) {
            SiteRedirects::save($site, $out);
            $answer['saved'] = count(SiteRedirects::redirectsOf($site)) === count($out);
        }
        return $answer;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('redirectsCases')]
    public function testRedirects($case)
    {
        $base = sys_get_temp_dir() . '/hax-redirects-conf-' . bin2hex(random_bytes(6));
        $siteDirectory = $base . '/sites/demo';
        mkdir($siteDirectory, 0700, true);
        $site = array('siteDirectory' => $siteDirectory, 'id' => '7b0f4c1d-2a6e-4d8f-9c35-1e2d3c4b5a69');
        try {
            foreach ($case['steps'] as $index => $step) {
                $where = $case['id'] . ' step ' . ($index + 1) . ' (' . $step['op'] . ' ' . json_encode($step['note'] ?? $step['path'] ?? '') . ')';
                $expect = $step['expect'] ?? array();
                $answer = array();
                $error = null;
                try {
                    switch ($step['op']) {
                        case 'definitionMatches':
                            $yaml = \Symfony\Component\Yaml\Yaml::parse(file_get_contents(__DIR__ . '/../../lib/entities.yaml'));
                            $this->assertEquals(self::doc()['definition'], $yaml['entities']['redirects']);
                            $answer = array('matches' => true);
                            break;
                        case 'save':
                            SiteRedirects::save($site, $step['redirects']);
                            break;
                        case 'read':
                            $answer = array('redirects' => SiteRedirects::redirectsOf($site));
                            break;
                        case 'fileExists':
                            $answer = array('exists' => file_exists(str_replace('{site}', $siteDirectory, $step['path'])));
                            break;
                        case 'writeFile':
                            $file = str_replace('{site}', $siteDirectory, $step['path']);
                            is_dir(dirname($file)) || mkdir(dirname($file), 0700, true);
                            file_put_contents($file, $step['text']);
                            break;
                        case 'normalize':
                            $answer = array('path' => SiteRedirects::normalizePath($step['path']));
                            break;
                        case 'fromRequest':
                            $answer = array('path' => SiteRedirects::pathFromRequest($step['path']));
                            break;
                        case 'resolve':
                            // pages are objects, as site.json loads them
                            $items = json_decode(json_encode($step['items']));
                            $answer = array('target' => SiteRedirects::resolve($items, $step['redirects'], $step['path']));
                            break;
                        case 'record':
                            $answer = array('redirects' => SiteRedirects::recordMoves($step['redirects'], $step['before'], $step['after']));
                            break;
                        case 'recordAtCap':
                            $answer = self::recordAtCap($site, $step);
                            break;
                        case 'add':
                            $items = json_decode(json_encode($step['items']));
                            $answer = array('redirects' => SiteRedirects::add($step['redirects'], $items, $step['entry'], $step['domain']));
                            break;
                        case 'addAtCap':
                            $list = SiteRedirects::add(self::filledList($step), array((object) array('id' => 'item-0', 'slug' => 'here')), array('from' => 'one-more', 'item' => 'item-0'));
                            $answer = array(
                                'count' => count($list),
                                'automatic' => count(array_keys(array_column($list, 'source'), 'auto', true)),
                                'last' => $list[count($list) - 1]['from'],
                            );
                            break;
                        case 'remove':
                            $answer = array('redirects' => SiteRedirects::remove($step['redirects'], $step['from']));
                            break;
                        case 'clearAutomatic':
                            $answer = array('redirects' => SiteRedirects::clearAutomatic($step['redirects']));
                            break;
                        case 'recording':
                            $manifest = array('metadata' => array('site' => array('settings' => (object) $step['settings'])));
                            $answer = array('recording' => SiteRedirects::isRecording(json_decode(json_encode(array('manifest' => $manifest)))));
                            break;
                        default:
                            $this->fail('unknown op ' . $step['op']);
                    }
                } catch (SiteRedirectsException $e) {
                    $error = $e->errorCode;
                } catch (ConfigStorageException $e) {
                    $error = $e->errorCode;
                }
                $this->assertSame($expect['error'] ?? null, $error, $where);
                unset($expect['error']);
                foreach ($expect as $key => $value) {
                    // the order of a list counts, the order of an entry's fields does not
                    $this->assertSame(
                        json_encode(self::sorted($value)),
                        json_encode(self::sorted($answer[$key])),
                        $where . ': ' . $key
                    );
                }
            }
        } finally {
            self::removeTree($base);
        }
    }

    private static function sorted($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value);
        }
        return array_map(array(self::class, 'sorted'), $value);
    }
}
