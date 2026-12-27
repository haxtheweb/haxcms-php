<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SiteRoutesTestHelpers.php';
require_once dirname(__DIR__, 2) . '/lib/LinkRecord.php';

/**
 * The stored answer for each outside link (haxtheweb/issues#3574):
 * lib/LinkRecord.php. The route is covered in SiteRoutesCheckLinksTest.
 * Mirrors haxcms-nodejs test/unit/link-record.test.cjs.
 */
class LinkRecordTest extends TestCase
{
    const SITE_ID = '8f1c2a3b-0000-4000-8000-123456789abc';
    const NOON = 1764633600;
    const A = 'https://example.org/a';
    const B = 'https://example.org/b';

    private $config = '';

    protected function setUp(): void
    {
        $this->config = sys_get_temp_dir() . '/haxcms-links-' . bin2hex(random_bytes(6));
        mkdir($this->config);
    }

    protected function tearDown(): void
    {
        @unlink($this->config . '/siteData/' . self::SITE_ID . '/links.json');
        @rmdir($this->config . '/siteData/' . self::SITE_ID);
        @rmdir($this->config . '/siteData');
        @rmdir($this->config);
    }

    private function row($href, $state, $seconds, $reason = '')
    {
        return array(
            'href' => $href,
            'state' => $state,
            'reason' => $reason,
            'status' => $state === 'broken' ? 404 : 200,
            'finalUrl' => '',
            'cached' => false,
            'checkedAt' => $seconds ? gmdate('Y-m-d\TH:i:s.000\Z', $seconds) : null,
        );
    }

    private function merge($links, $rows, $hrefs = array(self::A, self::B))
    {
        return LinkRecord::mergeRows($links, $rows, array_fill_keys($hrefs, 'x'));
    }

    public function testRecordPathStaysUnderSiteDataForAUsableUuidOnly(): void
    {
        $this->assertSame('/c/siteData/' . self::SITE_ID . '/links.json', LinkRecord::recordPath('/c', self::SITE_ID));
        foreach (array('', '../x', 'a/b', null, array()) as $id) {
            $this->assertNull(LinkRecord::recordPath('/c', $id));
        }
    }

    public function testALinkThatWorkedAndStoppedKeepsTheTimeItStopped(): void
    {
        $links = $this->merge(array(), array($this->row(self::A, 'ok', self::NOON)));
        $this->assertArrayNotHasKey('brokeAt', $links[0]);
        $links = $this->merge($links, array($this->row(self::A, 'broken', self::NOON + 100, 'http')));
        $this->assertSame(self::NOON + 100, $links[0]['brokeAt']);
        // still broken a week later: the same time
        $links = $this->merge($links, array($this->row(self::A, 'broken', self::NOON + 700000, 'http')));
        $this->assertSame(self::NOON + 100, $links[0]['brokeAt']);
        $this->assertSame(self::NOON + 700000, $links[0]['checked']);
        $this->assertSame(array('count' => 1, 'newest' => self::NOON + 100), LinkRecord::stoppedWorking($links));
        $this->assertSame('2025-12-02T00:01:40.000Z', LinkRecord::toRow($links[0])['brokeAt']);
        // works again
        $links = $this->merge($links, array($this->row(self::A, 'ok', self::NOON + 800000)));
        $this->assertArrayNotHasKey('brokeAt', $links[0]);
        $this->assertSame(0, LinkRecord::stoppedWorking($links)['count']);
    }

    public function testALinkThatNeverWorkedDidNotStopWorking(): void
    {
        $links = $this->merge(array(), array($this->row(self::A, 'broken', self::NOON, 'http')));
        $links = $this->merge($links, array($this->row(self::A, 'broken', self::NOON + 10, 'http')));
        $this->assertSame('broken', $links[0]['state']);
        $this->assertSame(0, LinkRecord::stoppedWorking($links)['count']);
    }

    public function testNothingAnsweringOverSeveralHostsIsThisServerOffline(): void
    {
        $other = 'https://example.com/';
        $both = array(self::A, $other);
        $links = $this->merge(array(), array($this->row(self::A, 'ok', self::NOON), $this->row($other, 'ok', self::NOON)), $both);
        $lost = function ($href) {
            return array('status' => null) + $this->row($href, 'broken', self::NOON + 10, 'dns');
        };
        $after = $this->merge($links, array($lost(self::A), $lost($other)), $both);
        $this->assertSame(array('broken', 'broken'), array_column($after, 'state'));
        $this->assertSame(array(), array_column($after, 'brokeAt'));
        // one host gone while another answers is that host
        $after = $this->merge($links, array($lost(self::A), $this->row($other, 'ok', self::NOON + 10)), $both);
        $this->assertSame(self::NOON + 10, $after[0]['brokeAt']);
        // and so is a site with links to one host only
        $this->assertSame(self::NOON + 10, $this->merge($links, array($lost(self::A)), $both)[0]['brokeAt']);
    }

    public function testNoRealAnswerAndAnOlderOneChangeNothing(): void
    {
        $links = $this->merge(array(), array($this->row(self::A, 'ok', self::NOON)));
        $this->assertSame($links, $this->merge($links, array(
            $this->row(self::A, 'skipped', 0, 'deferred'),
            $this->row(self::B, 'skipped', 0, 'not-in-site'),
            $this->row(self::A, 'broken', self::NOON - 60, 'http'),
        )));
    }

    public function testALinkNoPageHasAnyMoreIsDropped(): void
    {
        $links = $this->merge(array(), array($this->row(self::A, 'ok', self::NOON), $this->row(self::B, 'ok', self::NOON)));
        $this->assertSame(array(self::B), array_column($this->merge($links, array(), array(self::B)), 'href'));
    }

    public function testStoredOldestFirstCappedAndOnlyWhatIsValidIsRead(): void
    {
        $many = array();
        for ($i = 0; $i < LinkRecord::MAX_LINKS + 5; $i++) {
            $many[] = array('href' => self::A . '/' . $i, 'state' => 'ok', 'checked' => self::NOON - $i);
        }
        LinkRecord::writeLinks($this->config, self::SITE_ID, $many);
        $read = LinkRecord::readLinks($this->config, self::SITE_ID);
        $this->assertCount(LinkRecord::MAX_LINKS, $read);
        $this->assertSame(self::NOON, end($read)['checked']);
        $file = LinkRecord::recordPath($this->config, self::SITE_ID);
        file_put_contents($file, json_encode(array('links' => array(
            array('href' => self::A, 'state' => 'nope', 'checked' => 1),
            array('href' => '', 'state' => 'ok', 'checked' => 1),
            array('href' => self::B, 'state' => 'ok', 'checked' => 5, 'brokeAt' => 3),
            null,
        ))));
        $this->assertSame(array(array(
            'href' => self::B, 'state' => 'ok', 'reason' => '', 'status' => null, 'finalUrl' => '', 'checked' => 5,
        )), LinkRecord::readLinks($this->config, self::SITE_ID));
        file_put_contents($file, '{');
        $this->assertSame(array(), LinkRecord::readLinks($this->config, self::SITE_ID));
    }
}
