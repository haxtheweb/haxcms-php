<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/systemRoutes/v1/imports/importUtils.php';
require_once __DIR__ . '/../../lib/SiteRedirects.php';

/**
 * The addresses imported pages had (haxtheweb/issues#3580): the same tables as
 * haxcms-nodejs test/unit/old-addresses.test.cjs, and the shared cases of
 * https://github.com/haxtheweb/json-outline-schema/blob/master/conformance/entities/redirects-import.json.
 */
class OldAddressesTest extends TestCase
{
    public function testAPagesAddressAsAPathFromTheRootOfItsWebsite(): void
    {
        $rows = array(array('https://example.com/blog/about/', 'https://example.com/blog', 'about'),
            array('http://www.example.com/blog/a%20b/', 'https://example.com/blog/', 'a b'),
            array('https://example.com/blog/', 'https://example.com/blog', ''),
            array('https://other.org/about', 'https://example.com', ''),
            array('https://example.com/?p=12', 'https://example.com', ''),
            array('/caf%C3%A9', 'https://example.com', 'café'),
            array('https://example.com/blogs/x', 'https://example.com/blog', 'blogs/x'),
            array('https://example.com/a%FF', 'https://example.com', 'a%FF'),
            array('', 'https://example.com', ''));
        foreach ($rows as list($address, $root, $expected)) {
            $this->assertSame($expected, haxcmsImportPathOnSite($address, $root), $address);
        }
        $this->assertSame('', haxcmsImportPathOnSite(array('a'), 'https://example.com'));
    }

    public function testWhereASiteBuilderPublishesAFile(): void
    {
        $rows = array(array('guide/intro.md', false, array('guide/intro.html', 'guide/intro')),
            array('guide/intro.md', true, array('guide/intro', 'guide/intro.html')),
            array('/guide/', false, array('guide')),
            array('guide/index.qmd', false, array('guide')),
            array('README.md', true, array('')),
            array('/', false, array('')),
            array('https://example.org/a.md', false, array()),
            array('./a.md#b?c', false, array('a.html', 'a')),
            array(null, false, array()));
        foreach ($rows as list($file, $clean, $expected)) {
            $this->assertSame($expected, haxcmsImportBuiltPageAddresses($file, $clean), (string) $file);
        }
    }

    public function testAPageWithoutOldAddressesGetsNothing(): void
    {
        $this->assertSame(array(), haxcmsImportKeepOldAddresses(array(), array('', null)));
        $this->assertSame(array('oldAddresses' => array('a', 'b')), haxcmsImportKeepOldAddresses(array(), array('a', '', 'a', 'b')));
    }

    public function testTheSharedCases(): void
    {
        $doc = json_decode(file_get_contents(__DIR__ . '/../conformance/entities/redirects-import.json'), true);
        foreach ($doc['cases'] as $case) {
            foreach ($case['steps'] as $step) {
                $answer = $step['op'] === 'importAtCap'
                    ? $this->importAtCap($step)
                    : array('redirects' => SiteRedirects::imported(json_decode(json_encode($step['items'])), $step['pages']));
                foreach ($step['expect'] as $key => $value) {
                    $this->assertSame($value, $answer[$key], $case['id'] . ' ' . $case['title'] . ': ' . $key);
                }
            }
        }
    }

    private function importAtCap(array $step): array
    {
        $items = array();
        $brought = array();
        for ($i = 1; $i <= $step['pages']; $i++) {
            $items[] = (object) array('id' => 'item-' . $i, 'slug' => 'page-' . $i);
            $addresses = array();
            for ($n = 1; $n <= $step['each']; $n++) {
                $addresses[] = 'old-' . $n . '-' . $i . str_repeat('a', $step['length']);
            }
            $brought[] = array('item' => 'item-' . $i, 'addresses' => $addresses);
        }
        $directory = sys_get_temp_dir() . '/hax-redirects-import-' . bin2hex(random_bytes(6));
        mkdir($directory);
        $site = (object) array(
            'siteDirectory' => $directory,
            'manifest' => (object) array('id' => 'cap', 'items' => $items),
        );
        try {
            $list = SiteRedirects::imported($items, $brought);
            SiteRedirects::rememberImported($site, $brought);
            return array(
                'count' => count($list),
                'first' => $list[0]['from'],
                'last' => $list[count($list) - 1]['from'],
                'fits' => count($list) < $step['pages'] * $step['each'],
                'saved' => count(SiteRedirects::redirectsOf($site)) === count($list),
            );
        } finally {
            exec('rm -rf ' . escapeshellarg($directory));
        }
    }
}
