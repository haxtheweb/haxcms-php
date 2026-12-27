<?php
use PHPUnit\Framework\TestCase;

/**
 * haxtheweb/issues#3293: CanonicalFormat writes JSON with json_encode when
 * the value holds no float and no array-index key, and with its own encoder
 * otherwise. This holds the two to the same bytes on random values, seeded
 * (HAX_FUZZ_SEED / HAX_FUZZ_RUNS; default seed 3293, 2000 values), on top of
 * the shared vectors in CanonicalFormatTest.
 */
class CanonicalFormatFastPathTest extends TestCase
{
    /** what the encoder alone writes for the same value */
    private function slow($value, bool $pretty): string
    {
        $text = json_encode($value, CanonicalFormat::JSON_FLAGS | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        $encode = new ReflectionMethod(CanonicalFormat::class, 'encode');
        return $encode->invoke(null, json_decode($text), $pretty, 0);
    }

    private function randomString(): string
    {
        $pieces = array(
            'a', 'Z', ' ', '/', '\\', '"', "'", ':', ',', '{', '}', '[', ']',
            '12', '0', '1.5', 'e5', 'é', '日本', "\u{2028}", "\u{2029}", "\n", "\t", '😀',
            '"12":', '1.0e-5', '\\"', '<p>', '&amp;',
        );
        $out = '';
        $n = mt_rand(0, 6);
        for ($i = 0; $i < $n; $i++) {
            $out .= $pieces[mt_rand(0, count($pieces) - 1)];
        }
        return $out;
    }

    private function randomKey(): string
    {
        $keys = array('id', 'title', 'metadata', '0', '1', '7', '10', '01', '-1', '4294967295', '4294967294', 'é', '', '1.5', 'a b', $this->randomString());
        return $keys[mt_rand(0, count($keys) - 1)];
    }

    private function randomValue(int $depth)
    {
        $kind = mt_rand(0, $depth > 3 ? 6 : 9);
        switch ($kind) {
            case 0: return null;
            case 1: return mt_rand(0, 1) === 1;
            case 2: return mt_rand(-1000000, 1000000);
            case 3:
                $floats = array(0.5, 1.0, -2.0, 1e-5, 1e-7, 1.5e21, 1e21, 123456789012.5, 0.1 + 0.2, -0.0, 3.14159);
                return $floats[mt_rand(0, count($floats) - 1)];
            case 4: case 5: case 6: return $this->randomString();
            case 7:
                $list = array();
                $n = mt_rand(0, 4);
                for ($i = 0; $i < $n; $i++) {
                    $list[] = $this->randomValue($depth + 1);
                }
                return $list;
            default:
                $map = new stdClass();
                $n = mt_rand(0, 4);
                for ($i = 0; $i < $n; $i++) {
                    $map->{$this->randomKey()} = $this->randomValue($depth + 1);
                }
                return $map;
        }
    }

    public function testFastPathWritesWhatTheEncoderWrites(): void
    {
        $seedEnv = getenv('HAX_FUZZ_SEED');
        $seed = ($seedEnv === false || $seedEnv === '') ? 3293
            : ($seedEnv === 'random' ? random_int(1, PHP_INT_MAX >> 1) : (int) $seedEnv);
        $runsEnv = getenv('HAX_FUZZ_RUNS');
        $runs = ($runsEnv === false || $runsEnv === '') ? 2000 : (int) $runsEnv;
        mt_srand($seed);
        for ($run = 0; $run < $runs; $run++) {
            $value = $this->randomValue(0);
            $context = 'seed ' . $seed . ', run ' . $run . ': ' . json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            $this->assertSame($this->slow($value, false), CanonicalFormat::json($value), 'compact; ' . $context);
            $this->assertSame($this->slow($value, true), CanonicalFormat::prettyJson($value), 'pretty; ' . $context);
            $this->assertSame($this->slow($value, true), CanonicalFormat::prettyJsonOrFalse($value), 'pretty or false; ' . $context);
        }
    }

    public function testASiteOutlineTakesTheFastPathAndMatches(): void
    {
        $items = array();
        for ($i = 0; $i < 50; $i++) {
            $items[] = (object) array(
                'id' => 'item-' . $i, 'indent' => 0, 'location' => 'pages/item-' . $i . '/index.html',
                'slug' => 'page-' . $i, 'order' => $i, 'parent' => null, 'title' => "Page \"$i\" / é",
                'description' => "Line one\nline two \u{2028}", 'metadata' => (object) array(
                    'created' => 1760000000, 'updated' => 1760000000, 'files' => array(), 'images' => array(),
                    'published' => true, 'readtime' => 3, 'theme' => new stdClass(),
                ),
            );
        }
        $site = (object) array('id' => 'site', 'title' => 'T', 'items' => $items, 'metadata' => (object) array('site' => (object) array('name' => 'x')));
        $text = json_encode($site, CanonicalFormat::JSON_FLAGS);
        $this->assertSame(0, preg_match(CanonicalFormat::NEEDS_ENCODE, $text), 'a typical outline takes the fast path');
        $this->assertSame($this->slow($site, true), CanonicalFormat::prettyJsonOrFalse($site));
    }

    public function testFloatsAndIndexKeysTakeTheEncoder(): void
    {
        foreach (array('{"a":1.5}', '{"a":[1e-7]}', '{"12":"x","a":1}', '{"0":true}', '{"a":-0}') as $text) {
            $this->assertSame(1, preg_match(CanonicalFormat::NEEDS_ENCODE, $text), $text);
        }
        foreach (array('{"a":"1.5"}', '{"a":"12\":"}', '{"x12":1}', '{"a":[1,2,3]}', '{"a":"\\\\"}') as $text) {
            $this->assertSame(0, preg_match(CanonicalFormat::NEEDS_ENCODE, $text), $text);
        }
        $this->assertSame('{"1":"b","a":"x"}', CanonicalFormat::json((object) array('a' => 'x', '1' => 'b')));
        $this->assertSame("{\n    \"n\": 1\n}", CanonicalFormat::prettyJson(array('n' => 1.0)));
    }

    // haxtheweb/issues#3261: writing a large outline must not build a second
    // copy of it; decoding this one again takes several times its text
    public function testWritingALargeOutlineDoesNotCopyIt(): void
    {
        $items = array();
        for ($i = 0; $i < 4000; $i++) {
            $items[] = (object) array('id' => 'item-' . $i, 'title' => 'Page ' . $i, 'metadata' => (object) array('created' => 1, 'updated' => 2, 'files' => array(), 'published' => true));
        }
        $expected = $this->slow($items, true);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $written = CanonicalFormat::prettyJsonOrFalse($items);
        $extra = memory_get_peak_usage() - $before;
        $this->assertSame($expected, $written);
        $this->assertLessThan(3 * strlen($written), $extra);
    }
}
