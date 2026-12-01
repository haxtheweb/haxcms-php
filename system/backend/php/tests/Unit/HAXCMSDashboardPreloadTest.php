<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/HAXCMSDashboardPreload.php';

/**
 * lib/HAXCMSDashboardPreload.php: the dashboard page lists every module
 * app-hax loads before its first paint, read from wc-registry-graph.json, so
 * the browser fetches them in parallel instead of one import level at a time.
 * haxcms-nodejs does the same (src/lib/dashboardIndex.js); the cases here
 * match its test/unit/dashboard-preload.test.cjs.
 */
class HAXCMSDashboardPreloadTest extends TestCase
{
    private function rootPath($file)
    {
        return dirname(__DIR__, 5) . '/' . $file;
    }

    public function testTheShippedGraphIsFound()
    {
        $this->assertSame(
            realpath($this->rootPath('wc-registry-graph.json')),
            realpath(HAXCMSDashboardPreload::defaultGraphPath())
        );
    }

    public function testWithTheShippedGraphEveryModuleAppHaxImportsIsListed()
    {
        $graph = HAXCMSDashboardPreload::loadGraph(HAXCMSDashboardPreload::defaultGraphPath());
        $this->assertArrayHasKey('paths', $graph);
        $paths = HAXCMSDashboardPreload::buildPaths($graph);
        foreach (HAXCMSDashboardPreload::ENTRIES as $entry) {
            $this->assertContains($entry, $paths, $entry . ' is listed');
        }
        $this->assertSame(HAXCMSDashboardPreload::ENTRIES[0], $paths[0], 'app-hax first');
        $this->assertSame(count($paths), count(array_unique($paths)), 'no module twice');
        // the list is closed under the graph's imports
        $listed = array_flip($paths);
        foreach ($paths as $modulePath) {
            $idx = array_search($modulePath, $graph['paths'], true);
            if ($idx === false || !isset($graph['adj'][(string) $idx])) {
                continue;
            }
            foreach ($graph['adj'][(string) $idx] as $importIdx) {
                $this->assertArrayHasKey(
                    $graph['paths'][$importIdx],
                    $listed,
                    $graph['paths'][$importIdx] . ' (imported by ' . $modulePath . ')'
                );
            }
        }
        foreach (array(
            'lit/index.js',
            'mobx/dist/mobx.esm.js',
            '@haxtheweb/d-d-d/d-d-d.js',
            '@haxtheweb/app-hax/lib/v2/AppHaxStore.js',
        ) as $core) {
            $this->assertArrayHasKey($core, $listed, $core . ' is listed');
        }
        $this->assertGreaterThan(count(HAXCMSDashboardPreload::FALLBACK), count($paths));
    }

    public function testWithoutAUsableGraphThePagesOwnListIsUsed()
    {
        $this->assertSame(HAXCMSDashboardPreload::FALLBACK, HAXCMSDashboardPreload::buildPaths(null));
        $this->assertSame(HAXCMSDashboardPreload::FALLBACK, HAXCMSDashboardPreload::buildPaths(array()));
        $this->assertSame(
            HAXCMSDashboardPreload::FALLBACK,
            HAXCMSDashboardPreload::buildPaths(array('paths' => 'x', 'adj' => array()))
        );
        // a graph that does not know app-hax
        $this->assertSame(
            HAXCMSDashboardPreload::FALLBACK,
            HAXCMSDashboardPreload::buildPaths(array('paths' => array('lit/index.js'), 'adj' => array('0' => array())))
        );
        // a missing file, and a remote location, are never read
        $this->assertSame(array(), HAXCMSDashboardPreload::loadGraph('/nonexistent/wc-registry-graph.json'));
        $this->assertSame(array(), HAXCMSDashboardPreload::loadGraph('https://example.com/wc-registry-graph.json'));
    }

    public function testAGraphPathThatIsNotAPlainModulePathIsNeverWrittenIntoThePage()
    {
        $graph = array(
            'paths' => array(
                '@haxtheweb/app-hax/app-hax.js',
                '"><script>alert(1)</script>.js',
                '../../etc/passwd.js',
                'https://evil.example/x.js',
                '/abs/path.js',
                'lit/index.js',
            ),
            'adj' => array('0' => array(1, 2, 3, 4, 5)),
        );
        $paths = HAXCMSDashboardPreload::buildPaths($graph);
        $this->assertContains('lit/index.js', $paths);
        foreach ($paths as $p) {
            $this->assertTrue(HAXCMSDashboardPreload::isSafeModulePath($p), $p);
        }
        $markup = HAXCMSDashboardPreload::render(
            array('lit/index.js', '"><script>x</script>.js', 'a/../b.js'),
            './'
        );
        $this->assertStringNotContainsString('<script', $markup);
        $this->assertStringNotContainsString('..', $markup);
        $this->assertSame(1, substr_count($markup, '<link '));
    }

    public function testLinksUseTheCdnAndTheModuleLoadersCredentialsMode()
    {
        $markup = HAXCMSDashboardPreload::render(array('lit/index.js'), 'https://cdn.example/');
        $this->assertSame(
            '    <link rel="modulepreload" href="https://cdn.example/build/es6/node_modules/lit/index.js" crossorigin="anonymous" />' . "\n",
            $markup
        );
        // the base cannot break out of the attribute either
        $markup = HAXCMSDashboardPreload::render(array('lit/index.js'), '"><script>');
        $this->assertStringNotContainsString('<script>', $markup);
    }

    public function testTheDashboardPageNoLongerPreloadsAModuleAsAClassicScript()
    {
        foreach (array('index.php', 'index.html') as $file) {
            $page = file_get_contents($this->rootPath($file));
            $this->assertSame(
                0,
                preg_match('/<link rel="preload"[^>]*as="script"[^>]*>/', $page),
                $file
            );
            $this->assertSame(1, substr_count($page, '<!-- haxcms:dashboard-modulepreload -->'), $file);
            $this->assertSame(1, substr_count($page, '<!-- /haxcms:dashboard-modulepreload -->'), $file);
        }
    }

    public function testTheInlinedSettingsCannotEndTheirScriptElement()
    {
        // index.php writes appSettings with JSON_HEX_TAG
        $page = file_get_contents($this->rootPath('index.php'));
        $this->assertMatchesRegularExpression('/json_encode\(\s*\$appSettings,\s*JSON_HEX_TAG\s*\)/', $page);
        $encoded = json_encode(array('redirectUrl' => '/a</script><!--'), JSON_HEX_TAG);
        $this->assertStringNotContainsString('<', $encoded);
        $this->assertSame('/a</script><!--', json_decode($encoded, true)['redirectUrl']);
    }
}
