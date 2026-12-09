<?php
use PHPUnit\Framework\TestCase;

/**
 * OpenApiSpecCache returns exactly what Yaml::parse() returns, reuses a JSON
 * copy across requests only while the spec's SHA-1 matches, and falls back
 * to parsing on any cache problem. All cache files live in a per-test temp
 * _config directory.
 */
class OpenApiSpecCacheTest extends TestCase
{
    private $tmpDir;
    private $savedHaxcms;
    private $hadHaxcms;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/haxcms_openapi_cache_' . uniqid();
        mkdir($this->tmpDir . '/_config', 0755, true);
        $this->hadHaxcms = array_key_exists('HAXCMS', $GLOBALS);
        $this->savedHaxcms = $this->hadHaxcms ? $GLOBALS['HAXCMS'] : null;
        $GLOBALS['HAXCMS'] = (object) array('configDirectory' => $this->tmpDir . '/_config');
        OpenApiSpecCache::reset();
        // these tests look at the JSON copy; APCu has its own test below
        OpenApiSpecCache::setApcuEnabled(false);
    }

    protected function tearDown(): void
    {
        OpenApiSpecCache::reset();
        OpenApiSpecCache::setApcuEnabled(null);
        if ($this->hadHaxcms) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        $this->rrmdir($this->tmpDir);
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
            is_dir($path) ? $this->rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function realSpecs(): array
    {
        $lib = dirname(__DIR__, 2) . '/lib';
        return array(
            $lib . '/siteRoutes/openapi/site-spec.yaml',
            $lib . '/systemRoutes/openapi/system-spec.yaml',
        );
    }

    private function writeSpec(string $name, string $yaml): string
    {
        $path = $this->tmpDir . '/' . $name;
        file_put_contents($path, $yaml);
        return $path;
    }

    public function testRealSpecsMatchAFreshParseFromMemoAndFromTheJsonCopy(): void
    {
        foreach ($this->realSpecs() as $specPath) {
            $expected = \Symfony\Component\Yaml\Yaml::parseFile($specPath);
            // first load parses and writes the JSON copy
            $this->assertSame($expected, OpenApiSpecCache::load($specPath));
            $cacheFile = OpenApiSpecCache::getCacheFilePath($specPath);
            $this->assertFileExists($cacheFile);
            // in-request memo
            $this->assertSame($expected, OpenApiSpecCache::load($specPath));
            // next request: served from the JSON copy, identical array
            OpenApiSpecCache::reset();
            $this->assertSame($expected, OpenApiSpecCache::load($specPath));
        }
    }

    public function testNextRequestReadsTheJsonCopyInsteadOfParsing(): void
    {
        $specPath = $this->writeSpec('spec.yaml', "paths:\n  /x/api/v1/a:\n    get:\n      operationId: a\n");
        OpenApiSpecCache::load($specPath);
        $cacheFile = OpenApiSpecCache::getCacheFilePath($specPath);
        // prove the copy is what gets used: same hash, marker content
        $copy = json_decode(file_get_contents($cacheFile), true);
        $copy['spec'] = array('marker' => true);
        file_put_contents($cacheFile, json_encode($copy));
        OpenApiSpecCache::reset();
        $this->assertSame(array('marker' => true), OpenApiSpecCache::load($specPath));
    }

    public function testAChangedSpecIsParsedAgainEvenWithTheSameMtime(): void
    {
        $specPath = $this->writeSpec('spec.yaml', "paths:\n  /x/api/v1/a:\n    get:\n      operationId: first\n");
        $mtime = filemtime($specPath);
        $this->assertSame('first', OpenApiSpecCache::load($specPath)['paths']['/x/api/v1/a']['get']['operationId']);
        file_put_contents($specPath, "paths:\n  /x/api/v1/a:\n    get:\n      operationId: second\n");
        touch($specPath, $mtime);
        clearstatcache();
        OpenApiSpecCache::reset();
        $this->assertSame('second', OpenApiSpecCache::load($specPath)['paths']['/x/api/v1/a']['get']['operationId']);
        // and the copy was refreshed to the new hash
        $copy = json_decode(file_get_contents(OpenApiSpecCache::getCacheFilePath($specPath)), true);
        $this->assertSame(sha1_file($specPath), $copy['sha1']);
    }

    public function testCorruptOrMismatchedCopiesAreIgnored(): void
    {
        $specPath = $this->writeSpec('spec.yaml', "openapi: 3.0.0\npaths: {}\n");
        $expected = \Symfony\Component\Yaml\Yaml::parseFile($specPath);
        $cacheFile = OpenApiSpecCache::getCacheFilePath($specPath);
        mkdir(dirname($cacheFile), 0755, true);
        foreach (array(
            '{ not json',
            json_encode(array('spec' => array('evil' => true))),
            json_encode(array('sha1' => str_repeat('0', 40), 'spec' => array('evil' => true))),
            json_encode(array('sha1' => sha1_file($specPath))),
            '',
        ) as $bad) {
            file_put_contents($cacheFile, $bad);
            OpenApiSpecCache::reset();
            $this->assertSame($expected, OpenApiSpecCache::load($specPath), 'bad copy: ' . $bad);
        }
    }

    public function testMissingEmptyAndInvalidSpecsBehaveLikeTheOldReaders(): void
    {
        $this->assertNull(OpenApiSpecCache::load($this->tmpDir . '/nope.yaml'));
        $this->assertNull(OpenApiSpecCache::load($this->writeSpec('empty.yaml', '')));
        $invalid = $this->writeSpec('invalid.yaml', "paths:\n  - a\n b: [\n");
        $this->expectException(\Symfony\Component\Yaml\Exception\ParseException::class);
        OpenApiSpecCache::load($invalid);
    }

    public function testNoConfigDirectoryMeansNoCacheFile(): void
    {
        $GLOBALS['HAXCMS'] = (object) array('configDirectory' => $this->tmpDir . '/missing-config');
        $specPath = $this->writeSpec('spec.yaml', "paths: {}\n");
        $this->assertSame(array('paths' => array()), OpenApiSpecCache::load($specPath));
        $this->assertDirectoryDoesNotExist($this->tmpDir . '/missing-config');
    }

    public function testAuthPolicyReadersStillResolveFromTheSpec(): void
    {
        // a secured mutation and the mutation guard, read through the cached spec
        $this->assertSame('authenticated-site', SiteRouteUtils::getSiteApiRouteAuthPolicy('v1/site/outline', 'patch'));
        $this->assertSame(array(), SiteRouteUtils::assertSiteApiMutationRoutesAreSecured(SiteRoutesMap::getRoutesMap()));
        $this->assertNotSame('', CommitContext::getOperationId('site', 'patch', 'v1/site/outline'));
    }

    public function testEntitiesYamlMatchesAFreshParseThroughTheCache(): void
    {
        $path = dirname(__DIR__, 2) . '/lib/entities.yaml';
        $expected = \Symfony\Component\Yaml\Yaml::parseFile($path);
        $this->assertSame($expected, OpenApiSpecCache::load($path));
        OpenApiSpecCache::reset();
        $this->assertSame($expected, OpenApiSpecCache::load($path));
    }

    public function testEntityRegistryReadsItsYamlThroughTheCache(): void
    {
        include_once dirname(__DIR__, 2) . '/lib/EntityRegistry.php';
        $yamlPath = $this->writeSpec('entities.yaml', "entities:\n  file:\n    scope: site\n");
        new EntityRegistry(null, $yamlPath);
        $cacheFile = OpenApiSpecCache::getCacheFilePath($yamlPath);
        $this->assertFileExists($cacheFile);
        // the next registry (same request, or the next one) uses the copy, not a parse
        $copy = json_decode(file_get_contents($cacheFile), true);
        $copy['spec'] = array('entities' => array('marker' => array('scope' => 'site')));
        file_put_contents($cacheFile, json_encode($copy));
        OpenApiSpecCache::reset();
        $registry = new EntityRegistry(null, $yamlPath);
        $this->assertNotNull($registry->getDefinition('marker'));
        $this->assertNull($registry->getDefinition('file'));
    }

    public function testPluginEngineReadAnyMatchesAParseAndStillThrowsForAMissingFile(): void
    {
        include_once dirname(__DIR__, 2) . '/lib/plugins/HAXCMSPluginEngine.php';
        $path = dirname(__DIR__, 2) . '/lib/plugins/spec/schema/core-contracts.yaml';
        $expected = \Symfony\Component\Yaml\Yaml::parseFile($path);
        $this->assertSame($expected, HAXCMSPluginEngine::readAny($path));
        OpenApiSpecCache::reset();
        $this->assertSame($expected, HAXCMSPluginEngine::readAny($path));
        $this->expectException(\Symfony\Component\Yaml\Exception\ParseException::class);
        HAXCMSPluginEngine::readAny($this->tmpDir . '/missing.yaml');
    }

    public function testDerivedKeepsAValueUnderTheFileHashAndItsDependencies(): void
    {
        $source = $this->writeSpec('source.yaml', "a: 1\n");
        $code = $this->writeSpec('code.php', "<?php // v1\n");
        $calls = 0;
        $compute = function ($path) use (&$calls) {
            $calls++;
            return array('from' => basename($path), 'n' => $calls);
        };
        $first = OpenApiSpecCache::derived($source, 'v', $compute, array($code));
        $this->assertSame(array('from' => 'source.yaml', 'n' => 1), $first);
        // same request: memo
        $this->assertSame($first, OpenApiSpecCache::derived($source, 'v', $compute, array($code)));
        // next request: the JSON copy, no recompute
        OpenApiSpecCache::reset();
        $this->assertSame($first, OpenApiSpecCache::derived($source, 'v', $compute, array($code)));
        $this->assertSame(1, $calls);
        // another variant is another value
        OpenApiSpecCache::derived($source, 'other', $compute, array($code));
        $this->assertSame(2, $calls);
        // the code that computes it changed (an upgrade): never the old value
        file_put_contents($code, "<?php // v2\n");
        OpenApiSpecCache::reset();
        $this->assertSame(3, OpenApiSpecCache::derived($source, 'v', $compute, array($code))['n']);
        // the source changed
        file_put_contents($source, "a: 2\n");
        OpenApiSpecCache::reset();
        $this->assertSame(4, OpenApiSpecCache::derived($source, 'v', $compute, array($code))['n']);
    }

    public function testDerivedNeverKeepsAValueForAMissingFileOrDependency(): void
    {
        $calls = 0;
        $compute = function () use (&$calls) {
            return ++$calls;
        };
        $missing = $this->tmpDir . '/missing.yaml';
        $this->assertSame(1, OpenApiSpecCache::derived($missing, 'v', $compute));
        $this->assertSame(2, OpenApiSpecCache::derived($missing, 'v', $compute));
        $source = $this->writeSpec('source.yaml', "a: 1\n");
        $this->assertSame(3, OpenApiSpecCache::derived($source, 'v', $compute, array($missing)));
        $this->assertSame(4, OpenApiSpecCache::derived($source, 'v', $compute, array($missing)));
    }

    public function testUnicodeSlugRulesAreTheSameFromTheCache(): void
    {
        include_once dirname(__DIR__, 2) . '/lib/UnicodeTables.php';
        $samples = array('Café Ünïcode ΣΑΣ', 'Ǆemal ⅦⅧ 东京 مرحبا', 'ÀÉÎÕÜ-ÑØ/ẞ', 'plain-ascii_Text 42');
        $runPattern = function () {
            $r = new ReflectionClass('UnicodeTables');
            foreach (array('patterns' => array(), 'lower' => null) as $name => $empty) {
                $prop = $r->getProperty($name);
                $prop->setAccessible(true);
                $prop->setValue(null, $empty);
            }
        };
        $runPattern();
        $fresh = array();
        foreach ($samples as $sample) {
            $fresh[] = array(UnicodeTables::lowerCase($sample), preg_replace(UnicodeTables::notLetterOrNumberRun('_\-\/'), '-', $sample));
        }
        // next request, served from the kept copies
        OpenApiSpecCache::reset();
        $runPattern();
        foreach ($samples as $i => $sample) {
            $this->assertSame($fresh[$i], array(UnicodeTables::lowerCase($sample), preg_replace(UnicodeTables::notLetterOrNumberRun('_\-\/'), '-', $sample)));
        }
    }

    public function testApcuServesTheNextRequestBeforeTheJsonCopy(): void
    {
        if (!function_exists('apcu_enabled') || !apcu_enabled()) {
            $this->markTestSkipped('APCu is not enabled for this SAPI (php -d apc.enable_cli=1 runs it)');
        }
        OpenApiSpecCache::setApcuEnabled(null);
        $specPath = $this->writeSpec('apcu-' . uniqid() . '.yaml', "paths:\n  /x/api/v1/a:\n    get:\n      operationId: a\n");
        $expected = \Symfony\Component\Yaml\Yaml::parseFile($specPath);
        $this->assertSame($expected, OpenApiSpecCache::load($specPath));
        // a JSON copy that says otherwise is never reached while APCu has it
        $cacheFile = OpenApiSpecCache::getCacheFilePath($specPath);
        $copy = json_decode(file_get_contents($cacheFile), true);
        $copy['spec'] = array('marker' => true);
        file_put_contents($cacheFile, json_encode($copy));
        OpenApiSpecCache::reset();
        $this->assertSame($expected, OpenApiSpecCache::load($specPath));
        // and a changed file is never answered from APCu
        file_put_contents($specPath, "paths: {}\n");
        OpenApiSpecCache::reset();
        $this->assertSame(array('paths' => array()), OpenApiSpecCache::load($specPath));
    }
}
