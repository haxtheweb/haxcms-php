<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/OperationsTestHaxcms.php';

/**
 * haxtheweb/issues#3293: the search index and llms.txt take each page's
 * derived text (search words, summary text, its leading sentences) from
 * ContentDerivedCache instead of deriving it again for every page on every
 * save. Mirrors haxcms-nodejs test/unit/generated-files-derived-cache.test.cjs:
 *   1. a seeded property test: random edits to a site (page bodies, edits
 *      that keep a file's size, descriptions, titles, publishing, missing
 *      markdown files), then after every edit lunrSearchIndex.json and
 *      llms.txt as written with a warm cache must be byte-identical to a
 *      rebuild with an empty cache, and the search index to a verbatim copy
 *      of the code before the cache (read and clean every page in turn)
 *   2. the cache itself: one derivation per distinct content, kind and code
 * Fuzz convention (haxtheweb/issues#3272): HAX_FUZZ_SEED (integer or
 * random) and HAX_FUZZ_RUNS; the default is the fixed seed 3293.
 */
class ContentDerivedCacheTest extends TestCase
{
    const PAGES = 8;
    const WORDS = array(
        'atom', 'Brücke', 'café', 'cell', 'δέλτα', 'energy', 'force',
        'gravity', '日本語', 'lesson', 'mass', 'of', 'photosynthesis',
        'Quantum', 'rate', 'система', 'vector', '42',
    );

    private $savedHaxcms;
    private $tmpRoot;
    private $siteName = 'derivedsite';
    private $site;

    protected function setUp(): void
    {
        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        $GLOBALS['HAXCMS'] = new ContentDerivedCacheTestHaxcms();
        $this->tmpRoot = sys_get_temp_dir() . '/haxcms_derived_cache_' . uniqid();
        ContentDerivedCache::reset();
        ContentDerivedCache::setApcuEnabled(false);
    }

    protected function tearDown(): void
    {
        if (isset($this->savedHaxcms)) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
            $this->savedHaxcms = null;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        ContentDerivedCache::reset();
        ContentDerivedCache::setApcuEnabled(null);
        $this->rrmdir($this->tmpRoot);
    }

    private function rrmdir($dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                $this->rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function copyTree($from, $to): void
    {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (is_dir($from . '/' . $entry)) {
                $this->copyTree($from . '/' . $entry, $to . '/' . $entry);
            } else {
                copy($from . '/' . $entry, $to . '/' . $entry);
            }
        }
    }

    private function siteDir(): string
    {
        return $this->tmpRoot . '/' . $this->siteName;
    }

    private function pageBody(array $words): string
    {
        return '<h2>' . implode(' ', array_slice($words, 0, 2)) . '</h2><p>'
            . implode(' ', $words) . '.</p><ul><li>'
            . implode(', ', array_slice($words, -3)) . '</li></ul>';
    }

    private function buildSite(): void
    {
        $items = array();
        for ($i = 0; $i < self::PAGES; $i++) {
            $id = 'item-derived-' . $i;
            mkdir($this->siteDir() . '/pages/' . $id, 0777, true);
            file_put_contents(
                $this->siteDir() . '/pages/' . $id . '/index.html',
                $this->pageBody(array_slice(self::WORDS, $i, 6))
            );
            $items[] = (object) array(
                'id' => $id,
                'title' => 'Page ' . $i,
                'slug' => 'page-' . $i,
                'location' => 'pages/' . $id . '/index.html',
                'order' => $i,
                'parent' => $i % 3 === 2 ? 'item-derived-' . ($i - 1) : null,
                'indent' => $i % 3 === 2 ? 1 : 0,
                'description' => '',
                'metadata' => (object) array('created' => 1760000000, 'updated' => 1760000000),
            );
        }
        $manifest = (object) array(
            'id' => 'site-derived-uuid',
            'title' => 'Derived Cache Site',
            'author' => 'Tester',
            'description' => 'Search and llms.txt from cached derived text',
            'license' => 'by-sa',
            'metadata' => (object) array(
                'site' => (object) array(
                    'name' => $this->siteName,
                    'domain' => 'https://derived.example.com',
                ),
            ),
            'items' => $items,
        );
        file_put_contents($this->siteDir() . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
        $this->site = new ContentDerivedCacheTestSite();
        $this->site->load($this->tmpRoot, '/', $this->siteName);
        // the markdown files llms.txt summaries are read from
        foreach ($this->site->manifest->items as $i => $item) {
            file_put_contents(
                $this->siteDir() . '/' . $this->site->getPageAlternateLocation($item->location, 'md'),
                "## " . self::WORDS[$i] . "\n\nAbout " . implode(' ', array_slice(self::WORDS, $i, 6)) . ". More text here\n"
            );
        }
    }

    private function resolve($location)
    {
        $ref = new ReflectionMethod(HAXCMSSite::class, 'resolvePageLocationRealPath');
        return $ref->invoke($this->site, $location);
    }

    /** the search index exactly as lunrSearchIndex built it before the cache */
    private function referenceLunrSearchIndex($items): array
    {
        include_once __DIR__ . '/../../lib/siteRoutes/SiteRouteUtils.php';
        $data = array();
        foreach ($items as $item) {
            if (!is_object($item)) {
                continue;
            }
            if (!SiteRouteUtils::isItemPublished($item)) {
                continue;
            }
            $created = time();
            if (isset($item->metadata) && isset($item->metadata->created)) {
                $created = $item->metadata->created;
            }
            $location = isset($item->location) ? (string) $item->location : '';
            $slug = str_replace('pages/', '', str_replace('/index.html', '', $location));
            if (isset($item->slug)) {
                $slug = $item->slug;
            }
            $lunrSearchItem = array(
                "id" => substr(str_replace('-', '', str_replace('item-', '', isset($item->id) ? (string) $item->id : '')), 0, 29),
                "title" => isset($item->title) ? $item->title : null,
                "created" => $created,
                "location" => $slug,
                "description" => (isset($item->description) && is_string($item->description)) ? HAXCMSSite::stripAngleTags($item->description, '') : '',
                "text" => '',
            );
            $resolvedLocation = $this->resolve($location);
            if ($resolvedLocation !== false) {
                $contents = @file_get_contents($resolvedLocation);
                if (is_string($contents)) {
                    $lunrSearchItem['text'] = $this->site->cleanSearchData($contents);
                }
            }
            $data[] = $lunrSearchItem;
        }
        return $data;
    }

    private function readGenerated(): array
    {
        clearstatcache();
        return array(
            'lunr' => file_get_contents($this->siteDir() . '/lunrSearchIndex.json'),
            'llms' => file_get_contents($this->siteDir() . '/llms.txt'),
        );
    }

    private function applyEdit(array $edit): void
    {
        $item = $this->site->manifest->items[$edit['page']];
        $file = $this->resolve($item->location);
        switch ($edit['kind']) {
            case 'body':
                file_put_contents($file, $this->pageBody($edit['words']));
                break;
            case 'sameSizeBody':
                // same length, different words: a cache keyed on size or
                // time would hand back the old words
                $before = file_get_contents($file);
                file_put_contents($file, preg_replace_callback('/[a-z]/', function ($m) {
                    return $m[0] === 'z' ? 'a' : chr(ord($m[0]) + 1);
                }, $before));
                break;
            case 'description':
                $item->description = implode(' ', $edit['words']);
                break;
            case 'sentenceDescription':
                $item->description = implode(' ', $edit['words']) . '.';
                break;
            case 'title':
                $item->title = implode(' ', array_slice($edit['words'], 0, 3));
                break;
            case 'unpublish':
                $item->metadata->published = false;
                break;
            case 'publish':
                $item->metadata->published = true;
                break;
            case 'dropMarkdown':
                @unlink($this->siteDir() . '/' . $this->site->getPageAlternateLocation($item->location, 'md'));
                break;
            case 'sameContentAsOtherPage':
                $other = $this->site->manifest->items[($edit['page'] + 1) % self::PAGES];
                copy($this->resolve($other->location), $file);
                break;
        }
    }

    private function randomEdit(): array
    {
        $kinds = array(
            'body', 'sameSizeBody', 'description', 'sentenceDescription',
            'title', 'unpublish', 'publish', 'dropMarkdown', 'sameContentAsOtherPage',
        );
        $words = array();
        $count = mt_rand(1, 12);
        for ($i = 0; $i < $count; $i++) {
            $words[] = self::WORDS[mt_rand(0, count(self::WORDS) - 1)];
        }
        return array(
            'page' => mt_rand(0, self::PAGES - 1),
            'kind' => $kinds[mt_rand(0, count($kinds) - 1)],
            'words' => $words,
        );
    }

    public function testGeneratedFilesMatchAFreshDerivationAfterAnyEdits(): void
    {
        $seedEnv = getenv('HAX_FUZZ_SEED');
        $seed = ($seedEnv === false || $seedEnv === '') ? 3293
            : ($seedEnv === 'random' ? random_int(1, PHP_INT_MAX >> 1) : (int) $seedEnv);
        $runsEnv = getenv('HAX_FUZZ_RUNS');
        $runs = ($runsEnv === false || $runsEnv === '') ? 40 : (int) $runsEnv;
        mt_srand($seed);

        $this->buildSite();
        $snapshot = $this->tmpRoot . '/snapshot';
        $this->copyTree($this->siteDir(), $snapshot);
        for ($run = 0; $run < $runs; $run++) {
            // every run starts from the same site
            $this->rrmdir($this->siteDir());
            $this->copyTree($snapshot, $this->siteDir());
            $this->site->load($this->tmpRoot, '/', $this->siteName);
            $edits = array();
            $count = mt_rand(1, 6);
            for ($e = 0; $e < $count; $e++) {
                $edits[] = $this->randomEdit();
            }
            foreach ($edits as $edit) {
                $this->applyEdit($edit);
                $context = 'seed ' . $seed . ', run ' . $run . ', edits ' . json_encode($edits, JSON_UNESCAPED_UNICODE);
                // warm: whatever earlier rebuilds left in the cache
                $this->site->updateAlternateFormats();
                $warm = $this->readGenerated();
                $this->assertSame(
                    CanonicalFormat::json($this->referenceLunrSearchIndex($this->site->manifest->items)),
                    $warm['lunr'],
                    'search index matches reading and cleaning every page; ' . $context
                );
                // cold: nothing derived yet
                ContentDerivedCache::reset();
                $this->site->updateAlternateFormats();
                $cold = $this->readGenerated();
                $this->assertSame($cold['lunr'], $warm['lunr'], 'search index; ' . $context);
                $this->assertSame($cold['llms'], $warm['llms'], 'llms.txt; ' . $context);
            }
        }
    }

    public function testEachDistinctContentIsDerivedOncePerKind(): void
    {
        $calls = 0;
        $compute = function ($content) use (&$calls) {
            $calls++;
            return strtoupper($content);
        };
        $this->assertSame('ABC', ContentDerivedCache::derive('search', 'abc', $compute));
        $this->assertSame('ABC', ContentDerivedCache::derive('search', 'abc', $compute));
        $this->assertSame(1, $calls);
        // another kind of value from the same content is its own entry
        ContentDerivedCache::derive('llms-md', 'abc', $compute);
        $this->assertSame(2, $calls);
        // a one-letter change is a different content
        $this->assertSame('ABD', ContentDerivedCache::derive('search', 'abd', $compute));
        $this->assertSame(3, $calls);
    }

    public function testTheSameContentFromAnotherFileIsItsOwnEntry(): void
    {
        $calls = 0;
        $compute = function ($content) use (&$calls) {
            $calls++;
            return $content . $calls;
        };
        $this->assertSame('x1', ContentDerivedCache::derive('search', 'x', $compute, array(), '/sites/a/pages/1/index.html'));
        $this->assertSame('x1', ContentDerivedCache::derive('search', 'x', $compute, array(), '/sites/a/pages/1/index.html'));
        // same bytes in another site's page at the same location
        $this->assertSame('x2', ContentDerivedCache::derive('search', 'x', $compute, array(), '/sites/b/pages/1/index.html'));
        $this->assertSame(2, $calls);
    }

    public function testOnlyStringsAreKept(): void
    {
        $calls = 0;
        $compute = function () use (&$calls) {
            $calls++;
            return null;
        };
        ContentDerivedCache::derive('search', 'x', $compute);
        ContentDerivedCache::derive('search', 'x', $compute);
        $this->assertSame(2, $calls);
        $this->assertSame(0, ContentDerivedCache::stats()['entries']);
    }

    // haxtheweb/issues#3261: what is kept never takes the memory a save needs
    public function testTheRequestKeepsNoMoreOnceItUsesHalfItsMemory(): void
    {
        $limit = 128 * 1024 * 1024;
        $this->assertTrue(ContentDerivedCache::roomToRemember($limit / 2 - 1, $limit));
        $this->assertFalse(ContentDerivedCache::roomToRemember($limit / 2, $limit));
        $this->assertTrue(ContentDerivedCache::roomToRemember(PHP_INT_MAX, -1), 'no limit');
    }

    public function testChangedCodeNeverReusesWhatOldCodeDerived(): void
    {
        @mkdir($this->tmpRoot, 0777, true);
        $code = $this->tmpRoot . '/code.php';
        file_put_contents($code, '<?php // version 1');
        $calls = 0;
        $compute = function ($content) use (&$calls) {
            $calls++;
            return $content . $calls;
        };
        $this->assertSame('a1', ContentDerivedCache::derive('search', 'a', $compute, array($code)));
        $this->assertSame('a1', ContentDerivedCache::derive('search', 'a', $compute, array($code)));
        // an upgrade: a new request sees the new code
        file_put_contents($code, '<?php // version 2');
        ContentDerivedCache::reset();
        $this->assertSame('a2', ContentDerivedCache::derive('search', 'a', $compute, array($code)));
        // code that cannot be read is never cached against
        $this->assertSame('a3', ContentDerivedCache::derive('search', 'a', $compute, array($code . '.missing')));
        $this->assertSame('a4', ContentDerivedCache::derive('search', 'a', $compute, array($code . '.missing')));
    }
}

/** the service worker rebuild is not what these tests are about */
class ContentDerivedCacheTestSite extends HAXCMSSite
{
    public function rebuildManagedFiles($templates = array())
    {
        return null;
    }
}

class ContentDerivedCacheTestHaxcms extends OperationsTestHaxcms
{
    public function getURI()
    {
        return 'https://derived.example.com';
    }
}
