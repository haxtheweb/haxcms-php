<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/OperationsTestHaxcms.php';
require_once __DIR__ . '/OperationsSaveOutlineBatchingTest.php';

/**
 * haxtheweb/issues#3293: saveOutline looks pages up by id and checks slug
 * uniqueness from an OutlineIndex instead of scanning the whole outline. The
 * index must never change what is saved. Each case replays one seeded, messy
 * outline edit twice from the same starting site, once with the index and
 * once with HAXCMS_OUTLINE_INDEX=off (every lookup a scan), and requires
 * site.json and the response to come out the same.
 * Mirrors haxcms-nodejs test/unit/outline-index-equivalence.test.cjs.
 *
 * The edits aim at slugs: many pages share a title, renames land on titles
 * other pages already use, pages move between parents, new pages (some under
 * new pages) take taken titles, some pages carry custom slugs that collide
 * (numeric ones included, which PHP's == compares as numbers), pathauto is on
 * or off, and some pages are deleted. Under PHPUnit the index also runs in
 * check mode (HAXCMS_OUTLINE_INDEX_CHECK): every answer it gives is compared
 * with the scan's, and a difference throws.
 *
 * HAX_FUZZ_SEED (integer or "random") and HAX_FUZZ_RUNS widen the hunt.
 */
class OutlineIndexEquivalenceTest extends TestCase
{
    private $savedHaxcms;
    private $savedServerSoftware;
    private $savedIndexFlag;
    private $tmpRoot;
    private $fixtureDirName;
    private $siteName = 'my-site';

    const TITLES = array('Intro', 'Lesson', 'Quiz', 'Intro 2', 'Lesson-1', 'x', 'Wrap', '10', '1e1');

    protected function setUp(): void
    {
        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        if (isset($_SERVER['SERVER_SOFTWARE'])) {
            $this->savedServerSoftware = $_SERVER['SERVER_SOFTWARE'];
        }
        $this->savedIndexFlag = getenv('HAXCMS_OUTLINE_INDEX');
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        $boilerplateDir = HAXCMS_ROOT . '/system/boilerplate/page/default';
        if (!is_dir($boilerplateDir)) {
            mkdir($boilerplateDir, 0777, true);
        }
        if (!file_exists($boilerplateDir . '/index.html')) {
            file_put_contents($boilerplateDir . '/index.html', '<p>Default page content</p>');
        }
        $this->fixtureDirName = 'fixtures_outline_index_' . uniqid();
        $this->tmpRoot = HAXCMS_ROOT . '/' . $this->fixtureDirName;
    }

    protected function tearDown(): void
    {
        if (isset($this->savedHaxcms)) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
            $this->savedHaxcms = null;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        if (isset($this->savedServerSoftware)) {
            $_SERVER['SERVER_SOFTWARE'] = $this->savedServerSoftware;
            $this->savedServerSoftware = null;
        } else {
            unset($_SERVER['SERVER_SOFTWARE']);
        }
        if ($this->savedIndexFlag === false) {
            putenv('HAXCMS_OUTLINE_INDEX');
        } else {
            putenv('HAXCMS_OUTLINE_INDEX=' . $this->savedIndexFlag);
        }
        $this->rrmdir($this->tmpRoot);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_link($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function copyDir(string $from, string $to): void
    {
        @mkdir($to, 0777, true);
        foreach (scandir($from) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            if (is_dir($from . '/' . $entry)) {
                $this->copyDir($from . '/' . $entry, $to . '/' . $entry);
            } else {
                copy($from . '/' . $entry, $to . '/' . $entry);
            }
        }
    }

    private static function prng(int $seed): callable
    {
        $state = $seed & 0x7fffffff;
        if ($state === 0) {
            $state = 1;
        }
        return function () use (&$state) {
            $state = ($state * 1103515245 + 12345) & 0x7fffffff;
            return $state / 0x7fffffff;
        };
    }

    private static function pick(callable $random, array $list)
    {
        return $list[(int) floor($random() * count($list))];
    }

    /** pages on disk sharing a few titles, nested up to five levels deep */
    private function buildSite(callable $random, int $count, bool $pathauto): void
    {
        $this->rrmdir($this->tmpRoot);
        $siteDir = $this->tmpRoot . '/' . $this->siteName;
        $items = array();
        $used = array();
        for ($i = 0; $i < $count; $i++) {
            $parent = null;
            $indent = 0;
            if ($i > 0 && $random() < 0.6) {
                $candidate = $items[(int) floor($random() * count($items))];
                if ($candidate->indent < 4) {
                    $parent = $candidate->id;
                    $indent = $candidate->indent + 1;
                }
            }
            $siblings = 0;
            foreach ($items as $existing) {
                if ($existing->parent === $parent) {
                    $siblings++;
                }
            }
            $title = self::pick($random, self::TITLES);
            $base = strtolower(str_replace(' ', '-', $title));
            $slug = $base;
            $n = 0;
            while (isset($used[$slug])) {
                $slug = $base . '-' . (++$n);
            }
            $used[$slug] = true;
            $id = 'page-' . $i;
            mkdir($siteDir . '/pages/' . $id, 0777, true);
            file_put_contents($siteDir . '/pages/' . $id . '/index.html', '<p>Page ' . $i . ' body</p>');
            $items[] = (object) array(
                'id' => $id,
                'indent' => $indent,
                'location' => 'pages/' . $id . '/index.html',
                'slug' => $slug,
                'order' => $siblings,
                'parent' => $parent,
                'title' => $title,
                'description' => '',
                'metadata' => (object) array('created' => 1000000, 'updated' => 1000000),
            );
        }
        file_put_contents($siteDir . '/site.json', json_encode((object) array(
            'id' => 'site-uuid',
            'title' => 'Test Site',
            'author' => '',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => (object) array(
                'site' => (object) array(
                    'name' => $this->siteName,
                    'settings' => (object) array('pathauto' => $pathauto),
                ),
                'platform' => (object) array('features' => (object) array()),
            ),
            'items' => $items,
        ), JSON_PRETTY_PRINT));
    }

    private function loadSite(): BatchingTestSite
    {
        $haxcms = new BatchingTestHaxcms();
        $haxcms->configDirectory = $this->tmpRoot . '/_config';
        @mkdir($haxcms->configDirectory, 0777, true);
        $haxcms->validRequestToken = true;
        $haxcms->sitesDirectory = $this->fixtureDirName;
        $GLOBALS['HAXCMS'] = $haxcms;
        $site = new BatchingTestSite();
        $site->load($this->tmpRoot, '/', $this->siteName);
        $haxcms->loadedSite = $site;
        return $site;
    }

    /** the outline designer's request for a messy, slug-heavy edit */
    private function slugHeavyRequest(array $manifestItems, callable $random, bool $pathauto): array
    {
        $items = array();
        foreach ($manifestItems as $m) {
            $items[] = array('id' => $m->id, 'title' => $m->title, 'parent' => $m->parent,
                'indent' => (int) $m->indent, 'order' => (int) $m->order, 'slug' => $m->slug,
                'metadata' => array());
        }
        $index = array();
        foreach ($items as $k => $item) {
            $index[$item['id']] = $k;
        }
        $isDescendant = function ($ancestor, $id) use (&$items, &$index) {
            $current = isset($index[$id]) ? $items[$index[$id]] : null;
            $seen = array();
            while ($current && $current['parent'] && !isset($seen[$current['id']])) {
                $seen[$current['id']] = true;
                if ($current['parent'] === $ancestor) {
                    return true;
                }
                $current = isset($index[$current['parent']]) ? $items[$index[$current['parent']]] : null;
            }
            return false;
        };
        foreach ($items as $k => $item) {
            if ($random() < 0.35) {
                $items[$k]['title'] = self::pick($random, self::TITLES);
            }
            if ($random() < 0.2) {
                $target = self::pick($random, $items);
                if ($target['id'] !== $item['id'] && !$isDescendant($item['id'], $target['id'])) {
                    $items[$k]['parent'] = $random() < 0.3 ? null : $target['id'];
                }
            }
            if ($random() < 0.15) {
                // custom slugs that collide with each other and with
                // generated ones; "10" and "010" are equal to PHP's ==
                $items[$k]['slug'] = self::pick($random, array('intro', 'lesson', 'quiz-1', 'custom', 'x', '10', '010', '1e1'));
                if ($pathauto) {
                    $items[$k]['metadata']['overridePathauto'] = true;
                }
            }
            if ($random() < 0.08) {
                $items[$k]['delete'] = true;
            }
        }
        $added = array();
        for ($k = 0; $k < 8; $k++) {
            $parent = null;
            if ($k % 3 === 2 && count($added)) {
                $parent = $added[count($added) - 1]['id'];
            } elseif ($random() < 0.5) {
                $parent = self::pick($random, $items)['id'];
            }
            $added[] = array('id' => 'client-new-' . $k, 'title' => self::pick($random, self::TITLES),
                'parent' => $parent, 'indent' => 0, 'order' => 0, 'metadata' => array(),
                'contents' => ($k % 2) ? '<p>new ' . $k . '</p>' : '', 'new' => true);
        }
        $all = array_merge($items, $added);
        $allIndex = array();
        foreach ($all as $k => $item) {
            $allIndex[$item['id']] = $k;
        }
        // outlines past the menu depth cap are refused (400): a page that
        // would sit too deep moves to the top level instead
        $depthOf = function ($k) use (&$all, &$allIndex) {
            $depth = 0;
            $current = $all[$k];
            $seen = array();
            while ($current['parent'] && isset($allIndex[$current['parent']]) && !isset($seen[$current['id']])) {
                $seen[$current['id']] = true;
                $depth++;
                $current = $all[$allIndex[$current['parent']]];
            }
            return $depth;
        };
        foreach ($all as $k => $item) {
            if ($depthOf($k) > 6) {
                $all[$k]['parent'] = null;
            }
        }
        foreach ($all as $k => $item) {
            $all[$k]['indent'] = $depthOf($k);
        }
        $groups = array();
        foreach ($all as $k => $item) {
            $groups[$item['parent'] === null ? 'ROOT' : $item['parent']][] = $k;
        }
        foreach ($groups as $group) {
            usort($group, function () use ($random) {
                return $random() < 0.5 ? -1 : 1;
            });
            foreach ($group as $position => $k) {
                $all[$k]['order'] = $position;
            }
        }
        // sometimes tree order (as the designer sends it), sometimes children
        // before their parents, so the re-slug pass after the loop runs too
        $sent = array();
        $walk = function ($parent) use (&$walk, &$sent, $all) {
            $kids = array();
            foreach ($all as $item) {
                if ($item['parent'] === $parent) {
                    $kids[] = $item;
                }
            }
            usort($kids, function ($a, $b) {
                return $a['order'] <=> $b['order'];
            });
            foreach ($kids as $item) {
                $sent[] = $item;
                $walk($item['id']);
            }
        };
        $walk(null);
        if ($random() < 0.4) {
            $sent = array_reverse($sent);
        }
        return $sent;
    }

    private function runOutline(array $items, bool $indexOn): array
    {
        putenv('HAXCMS_OUTLINE_INDEX=' . ($indexOn ? 'on' : 'off'));
        $ops = new Operations();
        $ops->params = array('site_token' => 'good', 'site' => array('name' => $this->siteName));
        $ops->rawParams = array('items' => $items);
        return $ops->saveOutline();
    }

    /**
     * site.json and the response's pages with wall-clock fields blanked and
     * every page id replaced by its position, so new pages (fresh server ids
     * on each replay) compare equal
     */
    private function normalized(array $result): string
    {
        $raw = file_get_contents($this->tmpRoot . '/' . $this->siteName . '/site.json');
        $decoded = json_decode($raw, true);
        $replacements = array();
        foreach ($decoded['items'] as $k => $item) {
            $replacements[$item['id']] = 'ID{' . $k . '}';
        }
        uksort($replacements, function ($a, $b) {
            return strlen($b) - strlen($a);
        });
        $response = json_decode(json_encode($result), true);
        $both = array('site' => $decoded, 'response' => array(
            'items' => isset($response['items']) ? $response['items'] : null,
            'mapped' => isset($response['idMap']) ? array_keys((array) $response['idMap']) : null,
            'trashed' => isset($response['trashed']) ? array_keys((array) $response['trashed']) : null,
            'failed' => isset($response['__failed']) ? $response['__failed'] : null,
        ));
        array_walk_recursive($both, function (&$v, $k) {
            if ($k === 'updated' || $k === 'created') {
                $v = 0;
            }
        });
        return strtr(json_encode($both, JSON_PRETTY_PRINT), $replacements);
    }

    public function testCheckModeIsOnUnderPhpunit(): void
    {
        $this->assertTrue(OutlineIndex::checking());
    }

    public static function seeds(): array
    {
        $flag = getenv('HAX_FUZZ_SEED');
        $base = $flag === 'random' ? random_int(1, 1000000000) : (int) ($flag !== false && $flag !== '' ? $flag : 3293);
        $runs = (int) (getenv('HAX_FUZZ_RUNS') ?: 8);
        $out = array();
        for ($run = 0; $run < $runs; $run++) {
            $out['seed ' . ($base + $run)] = array($base + $run, $run % 2 === 0);
        }
        return $out;
    }

    #[DataProvider('seeds')]
    public function testSaveOutlineWithAndWithoutTheIndexWritesTheSameSite(int $seed, bool $pathauto): void
    {
        $random = self::prng($seed);
        $this->buildSite($random, 40 + (int) floor($random() * 40), $pathauto);
        $siteDir = $this->tmpRoot . '/' . $this->siteName;
        $before = $this->tmpRoot . '/before';
        $this->copyDir($siteDir, $before);
        $site = $this->loadSite();
        $items = $this->slugHeavyRequest(array_values($site->manifest->items), $random, $pathauto);

        $withIndex = $this->runOutline($items, true);
        $indexed = $this->normalized($withIndex);

        $this->rrmdir($siteDir);
        $this->copyDir($before, $siteDir);
        $this->loadSite();
        $scanned = $this->runOutline($items, false);
        $plain = $this->normalized($scanned);

        $this->assertSame($plain, $indexed, 'replay: HAX_FUZZ_SEED=' . $seed . ' HAX_FUZZ_RUNS=1');
        $this->assertArrayNotHasKey('__failed', $withIndex, 'replay: HAX_FUZZ_SEED=' . $seed . ' HAX_FUZZ_RUNS=1: ' . json_encode(isset($withIndex['__failed']) ? $withIndex['__failed'] : null));
        $slugs = array_column(json_decode(file_get_contents($siteDir . '/site.json'), true)['items'], 'slug');
        $numbered = array_filter($slugs, function ($s) {
            return preg_match('/-\d+$/', (string) $s) === 1;
        });
        $this->assertNotEmpty($numbered, 'the edit produced numbered slugs');
    }
}
