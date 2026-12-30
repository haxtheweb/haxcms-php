<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../../lib/JSONOutlineSchema.php';
require_once __DIR__ . '/../../lib/SiteRedirects.php';

/**
 * Answers for old page addresses (haxtheweb/issues#3580): the Location of a
 * request, and what a save of site.json records. haxcms-nodejs runs the same
 * fixture in test/unit/redirects-requests.test.cjs.
 */
class RedirectsRequestsTest extends TestCase
{
    private $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/haxcms_moves_' . uniqid();
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        $all = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($all as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->dir);
    }

    private static function fixture($assoc)
    {
        return json_decode(file_get_contents(__DIR__ . '/../fixtures/redirect-requests.json'), $assoc);
    }

    public static function requests(): array
    {
        $out = array();
        foreach (self::fixture(true)['requests'] as $case) {
            $out[$case['title']] = array($case);
        }
        return $out;
    }

    #[DataProvider('requests')]
    public function testRequest(array $case): void
    {
        $this->assertSame($case['location'], SiteRedirects::locationFor(
            self::fixture(false)->items,
            self::fixture(true)['redirects'],
            $case['path'],
            $case['query']
        ));
    }

    private static function page($id, $slug, $metadata = array())
    {
        return (object) array(
            'id' => $id, 'slug' => $slug, 'title' => $id, 'location' => "pages/$id/index.html", 'order' => 0,
            'parent' => null, 'indent' => 0, 'description' => '', 'metadata' => (object) $metadata,
        );
    }

    private function siteWith(array $items)
    {
        file_put_contents($this->dir . '/site.json', json_encode(array('id' => 's', 'title' => 'S', 'metadata' => new stdClass(), 'items' => $items)));
        $site = (object) array('name' => 's', 'siteDirectory' => $this->dir, 'manifest' => new JSONOutlineSchema());
        $site->manifest->onPagesMoved(function ($before, $after) use ($site) {
            SiteRedirects::remember($site, $before, $after);
        });
        $site->manifest->load($this->dir . '/site.json');
        return $site;
    }

    public function testASaveThatMovesAPageKeepsItsOldAddress(): void
    {
        $site = $this->siteWith(array(self::page('a', 'one'), self::page('b', 'two')));
        $site->manifest->items[0]->slug = 'uno';
        $site->manifest->save(false);
        $this->assertSame(array(array('from' => 'one', 'item' => 'a', 'source' => 'auto')), SiteRedirects::redirectsOf($site));
        // moved again by the same outline: both old addresses lead to the page
        $site->manifest->items[0]->slug = 'eins';
        $site->manifest->save(false);
        $this->assertSame(array('one', 'uno'), array_column(SiteRedirects::redirectsOf($site), 'from'));
        // and nothing of it is in site.json
        $keys = array_keys(json_decode(file_get_contents($this->dir . '/site.json'), true));
        $this->assertSame(array(), array_diff($keys, array('id', 'title', 'author', 'description', 'license', 'metadata', 'items', 'location')));
    }

    public function testNothingIsMadeWhenNoVisitorCouldHaveAnOldAddress(): void
    {
        $site = $this->siteWith(array(self::page('a', 'one'), self::page('b', 'two'), self::page('c', 'draft', array('published' => false))));
        $site->manifest->save(false);
        $site->manifest->items[] = self::page('n', 'brand-new');
        $site->manifest->save(false);
        unset($site->manifest->items[1]);
        $site->manifest->save(false);
        foreach ($site->manifest->items as $item) {
            if ($item->id === 'c') {
                $item->slug = 'draft-two';
            }
        }
        $site->manifest->save(false);
        $this->assertFileDoesNotExist($this->dir . '/_config/settings/redirects.json');
    }

    public static function privateSettings(): array
    {
        return array('boolean' => array(true), 'text' => array('true'));
    }

    #[DataProvider('privateSettings')]
    public function testAPrivateSiteRecordsNothingUntilItIsPublic($setting): void
    {
        $site = $this->siteWith(array(self::page('a', 'one')));
        $move = function ($slug) use ($site) {
            $site->manifest->items[0]->slug = $slug;
            $site->manifest->save(false);
            return array_column(SiteRedirects::redirectsOf($site), 'from');
        };
        $site->manifest->metadata->site = (object) array('settings' => (object) array('private' => $setting));
        $this->assertSame(array(), $move('two'));
        $this->assertFileDoesNotExist($this->dir . '/_config/settings/redirects.json');
        // public: from here on, and nothing from before
        $site->manifest->metadata->site->settings->private = false;
        $this->assertSame(array('two'), $move('three'));
        // private again: what is kept stays, nothing is added
        $site->manifest->metadata->site->settings->private = $setting;
        $this->assertSame(array('two'), $move('four'));
    }

    public function testSiteJsonThatCouldNotBeWrittenRecordsNothing(): void
    {
        $site = $this->siteWith(array(self::page('a', 'one')));
        $site->manifest->items[0]->slug = 'uno';
        $title = $site->manifest->title;
        // cannot be encoded, so save() throws before anything is written
        $site->manifest->title = "\xB1\x31";
        try {
            $site->manifest->save(false);
            $this->fail('the save should have failed');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('site.json', $e->getMessage());
        }
        $this->assertFileDoesNotExist($this->dir . '/_config/settings/redirects.json');
        // the move is still known, so the save that works records it
        $site->manifest->title = $title;
        $site->manifest->save(false);
        $this->assertCount(1, SiteRedirects::redirectsOf($site));
    }

    public function testARedirectThatCannotBeKeptNeverFailsTheSave(): void
    {
        $site = $this->siteWith(array(self::page('a', 'one')));
        // a file where the folder should be
        mkdir($this->dir . '/_config');
        file_put_contents($this->dir . '/_config/settings', '');
        $site->manifest->items[0]->slug = 'uno';
        $site->manifest->save(false);
        $this->assertSame('uno', json_decode(file_get_contents($this->dir . '/site.json'))->items[0]->slug);
    }

    public function testAnOutlineReadAgainForTheSameSiteReportsItsMovesToo(): void
    {
        $site = $this->siteWith(array(self::page('a', 'one')));
        $again = new JSONOutlineSchema();
        $again->reportMovesLike($site->manifest);
        $again->load($this->dir . '/site.json');
        $again->items[0]->slug = 'uno';
        $again->save(false);
        $this->assertCount(1, SiteRedirects::redirectsOf($site));
    }

    public function testASiteWithRecordingOffRecordsNoMoveAndKeepsWhatItHas(): void
    {
        $site = $this->siteWith(array(self::page('a', 'one')));
        $site->manifest->items[0]->slug = 'uno';
        $site->manifest->save(false);
        $site->manifest->metadata->site = (object) array('settings' => (object) array('recordRedirects' => false));
        $site->manifest->items[0]->slug = 'eins';
        $site->manifest->save(false);
        $this->assertSame(array('one'), array_column(SiteRedirects::redirectsOf($site), 'from'));
        // on again: only moves from now on
        $site->manifest->metadata->site->settings->recordRedirects = true;
        $site->manifest->items[0]->slug = 'un';
        $site->manifest->save(false);
        $this->assertSame(array('one', 'eins'), array_column(SiteRedirects::redirectsOf($site), 'from'));
    }
}
