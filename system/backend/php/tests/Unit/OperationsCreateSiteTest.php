<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/OperationsTestHaxcms.php';

/**
 * Characterization tests for createSite (lib/operations/createSite.php).
 *
 * The route is gated on the request targeting /system/api/v1/ (both token
 * helpers check isSystemV1Request), so $_SERVER['REQUEST_URI'] is pinned in
 * setUp and restored in tearDown. Everything past the gate runs the REAL
 * logic against a temp site fixture with a REAL git collaborator (mirroring
 * GitWrapperTest: repo-local identity via GitRepo config so commits succeed
 * on identity-less CI runners, git-binary skip guard, Git::set_bin pin).
 *
 * Slices pinned here:
 *   - non-v1 request -> 403 'invalid request token'
 *   - happy path: theme from the registry, description strip_tags, license
 *     normalization, platform scaffold, settings defaults, real manifest
 *     save + first git commit, response shape
 *   - build object passthrough (structure/type, no version, items stripped) and
 *     site.domain forwarded to loadSite
 *   - from-skeleton: unresolved machine name -> 400; resolved skeleton ->
 *     trusted platform/theme/settings/license/description/logo applied
 *   - license normalization: Creative Commons URL form vs unrecognized value
 *   - system default language from config; git vendor config mirrored into
 *     the site manifest (minus keySet/email/user) + static branch created
 *   - build.files best-effort warnings surfaced on the 200 response
 *   - build.siteFiles: unsafe entries (path traversal, empty URL, loopback
 *     SSRF target) skipped without writes
 */
class OperationsCreateSiteTest extends TestCase
{
    private $haxcms;
    private $ops;
    private $savedHaxcms;
    private $savedServer = array();
    private $tmpRoot;
    private $siteName = 'my-site';

    protected function setUp(): void
    {
        $gitBin = trim((string) shell_exec('which git 2>/dev/null'));
        if ($gitBin === '') {
            $this->markTestSkipped('git binary not available');
        }
        Git::set_bin($gitBin);

        // HAXCMS_ROOT is process-global; define once at a stable temp base so
        // skeleton-directory discovery never touches a real install.
        if (!defined('HAXCMS_ROOT')) {
            define('HAXCMS_ROOT', sys_get_temp_dir() . '/haxcms_ops_createsite_root');
        }
        if (!is_dir(HAXCMS_ROOT)) {
            mkdir(HAXCMS_ROOT, 0777, true);
        }

        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        foreach (array('SERVER_SOFTWARE', 'REQUEST_URI') as $key) {
            if (isset($_SERVER[$key])) {
                $this->savedServer[$key] = $_SERVER[$key];
            }
        }
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        // The route's token helpers accept system/api/v1 requests.
        $_SERVER['REQUEST_URI'] = '/system/api/v1/createSite';

        $this->tmpRoot = sys_get_temp_dir() . '/haxcms_ops_createsite_' . uniqid();
        $this->buildSiteFixture();

        $this->haxcms = new CreateSiteTestHaxcms();
        $this->haxcms->configDirectory = $this->tmpRoot . '/_config';
        mkdir($this->haxcms->configDirectory, 0777, true);
        $this->haxcms->coreConfigPath = $this->tmpRoot . '/_core/';
        $this->haxcms->themes = array(
            'my-theme' => array(
                'element' => 'my-theme',
                'name' => 'My Theme',
                'path' => 'elements/my-theme/my-theme.js',
                'variables' => array(
                    'hexCode' => '#0055cc',
                    'cssVariable' => '--ddd-theme-primary-blue-7',
                ),
            ),
        );

        // Install the mock BEFORE loading the site (HAXCMSSite::load calls
        // $GLOBALS['HAXCMS']->cleanTitle).
        $GLOBALS['HAXCMS'] = $this->haxcms;

        $site = new CreateSiteTestSite();
        $site->load($this->tmpRoot, '/', $this->siteName);
        $this->haxcms->loadedSite = $site;

        // Repo-local identity so the real commit (and branch creation below)
        // succeeds regardless of the host's global git config.
        $siteDir = $this->tmpRoot . '/' . $this->siteName;
        $repo = Git::open($siteDir, true);
        $repo->run('config user.name haxcmstest');
        $repo->run('config user.email haxcmstest@example.com');

        $this->ops = new Operations();
        $this->ops->params = array();
        $this->ops->rawParams = array();
    }

    protected function tearDown(): void
    {
        if (isset($this->savedHaxcms)) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
            $this->savedHaxcms = null;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        foreach ($this->savedServer as $key => $value) {
            $_SERVER[$key] = $value;
        }
        foreach (array('SERVER_SOFTWARE', 'REQUEST_URI') as $key) {
            if (!array_key_exists($key, $this->savedServer)) {
                unset($_SERVER[$key]);
            }
        }
        $this->savedServer = array();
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

    private function siteDir(): string
    {
        return $this->tmpRoot . '/' . $this->siteName;
    }

    /**
     * Minimal real site fixture: one page on disk so getPageContent works for
     * the build.files link pass.
     */
    private function buildSiteFixture(): void
    {
        $siteDir = $this->siteDir();
        mkdir($siteDir . '/pages/item-a', 0777, true);
        file_put_contents($siteDir . '/pages/item-a/index.html', '<p>Content item-a</p>');
        $manifest = (object)array(
            'id' => 'site-uuid',
            'title' => 'Test Site',
            'author' => '',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => (object)array('site' => (object)array('name' => $this->siteName)),
            'items' => array(
                (object)array(
                    'id' => 'item-a',
                    'indent' => 0,
                    'location' => 'pages/item-a/index.html',
                    'slug' => 'item-a',
                    'order' => 0,
                    'parent' => null,
                    'title' => 'Item A',
                    'description' => '',
                    'metadata' => (object)array('created' => 1000000, 'updated' => 1000000),
                ),
            ),
        );
        file_put_contents($siteDir . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
    }

    private function persistedSite(): stdClass
    {
        return json_decode(file_get_contents($this->siteDir() . '/site.json'));
    }

    private function runCreateSite(array $site, array $build = null): array
    {
        $this->ops->params = array('site' => $site);
        if ($build !== null) {
            $this->ops->params['build'] = $build;
        }
        return $this->ops->createSite();
    }

    // =========================================================================
    // Gate
    // =========================================================================

    public function testNonSystemV1RequestFailsWith403(): void
    {
        $_SERVER['REQUEST_URI'] = '/some/other/route';
        $result = $this->runCreateSite(array('name' => 'New Site', 'theme' => 'my-theme'));
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testASiteOrBuildThatIsNotAnObjectFailsWith400(): void
    {
        $sitesBefore = scandir($this->tmpRoot);
        // same answers as haxcms-nodejs createSite
        $cases = array(
            array(array(), 'Invalid site payload'),
            array(array('site' => null), 'Invalid site payload'),
            array(array('site' => 'a-site'), 'Invalid site payload'),
            array(array('site' => array('a', 1)), 'Invalid site payload'),
            array(array('site' => array('name' => 'Shape'), 'build' => 'course'), 'Invalid build payload'),
            array(array('site' => array('name' => 'Shape'), 'build' => 5), 'Invalid build payload'),
            array(array('site' => array('name' => 'Shape'), 'build' => array('x')), 'Invalid build payload'),
        );
        foreach ($cases as $case) {
            $this->ops->params = $case[0];
            $result = $this->ops->createSite();
            $this->assertSame(400, $result['__failed']['status'], json_encode($case[0]));
            $this->assertSame($case[1], $result['__failed']['message'], json_encode($case[0]));
        }
        $this->assertSame($sitesBefore, scandir($this->tmpRoot));
    }

    // =========================================================================
    // Happy path (no build object)
    // =========================================================================

    public function testHappyPathBuildsSiteResponseAndCommits(): void
    {
        $result = $this->runCreateSite(array(
            'name' => 'New Site',
            'theme' => 'my-theme',
            'description' => 'My <b>desc</b>',
            'license' => 'by-nc',
        ));

        $this->assertSame(200, $result['status']);
        $schema = $result['data'];

        // schema identity: site name from the (already existing) manifest
        $this->assertSame($this->siteName, $schema->title);
        $this->assertSame('/_sites/' . $this->siteName . '/index.html', $schema->location);
        $this->assertSame($schema->location, $schema->slug);
        // description is tag-stripped
        $this->assertSame('My desc', $schema->description);

        // theme resolved from the registry, variables defaulted from it
        $this->assertSame('my-theme', $schema->metadata->theme->element);
        $this->assertSame('#0055cc', $schema->metadata->theme->variables->hexCode);
        $this->assertSame('--ddd-theme-primary-blue-7', $schema->metadata->theme->variables->cssVariable);
        $this->assertSame('icons:record-voice-over', $schema->metadata->theme->variables->icon);

        // platform scaffold
        $this->assertSame('expert', $schema->metadata->platform->audience);
        $this->assertInstanceOf(stdClass::class, $schema->metadata->platform->features);

        // site settings defaults + license mirrored
        $this->assertSame('en-US', $schema->metadata->site->settings->lang);
        $this->assertTrue($schema->metadata->site->settings->publishPagesOn);
        $this->assertTrue($schema->metadata->site->settings->canonical);
        $this->assertTrue($schema->metadata->site->settings->pathauto);
        $this->assertSame('assets/future-traveler.png', $schema->metadata->site->logo);
        $this->assertSame('by-nc', $schema->metadata->site->license);
        // no build object supplied -> no build metadata, no git block on schema
        $this->assertFalse(isset($schema->metadata->build));
        $this->assertFalse(isset($schema->metadata->site->git));

        // loadSite received the machine name + create flag
        $calls = $this->haxcms->loadSiteCalls;
        $this->assertCount(1, $calls);
        $this->assertSame('new-site', $calls[0]['name']);
        $this->assertTrue($calls[0]['create']);
        $this->assertNull($calls[0]['domain']);

        // real git: repo initialized + first commit with the canonical message
        $this->assertTrue(is_dir($this->siteDir() . '/.git'));
        $log = shell_exec('git -C ' . escapeshellarg($this->siteDir()) . ' log --pretty=format:%s 2>&1');
        $this->assertStringContainsString('A new journey begins: Test Site (site-uuid)', (string) $log);

        // persisted site.json: license + description + mirrored metadata
        $persisted = $this->persistedSite();
        $this->assertSame('by-nc', $persisted->license);
        $this->assertSame('My desc', $persisted->description);
        $this->assertSame('by-nc', $persisted->metadata->site->license);
        $this->assertTrue($persisted->metadata->site->settings->publishPagesOn);
        $this->assertInstanceOf(stdClass::class, $persisted->metadata->node->fields);
    }

    public function testTheAnswerCarriesTheNewSitesTokenWhichIsStoredNowhere(): void
    {
        $result = $this->runCreateSite(array('name' => 'New Site', 'theme' => 'my-theme'));
        $this->assertSame(200, $result['status']);
        $this->assertSame(
            'token-for-' . $this->haxcms->getActiveUserName() . ':' . $this->siteName,
            $result['data']->siteToken
        );
        $this->assertStringNotContainsString('token-for-', file_get_contents($this->siteDir() . '/site.json'));
        // no locked Waypoints setting: no warnings and no record
        $this->assertFalse(isset($result['data']->warnings));
        $this->assertFileDoesNotExist($this->haxcms->configDirectory . '/siteData/' . $result['data']->id . '/publishing.json');
    }

    public function testTheWaypointsTheInstallLocksAreSetOnANewSite(): void
    {
        $settings = $this->haxcms->configDirectory . '/settings';
        if (!is_dir($settings)) {
            mkdir($settings, 0777, true);
        }
        file_put_contents($settings . '/lockedWaypoints.json', json_encode(array(
            'lockedWaypoints' => array('gitlab.example.edu#backup', 'Not A Name'),
        )));
        $result = $this->runCreateSite(array('name' => 'New Site', 'theme' => 'my-theme'));
        $this->assertSame(200, $result['status']);
        $this->assertSame(
            array(array('type' => 'waypoint', 'id' => 'Not A Name', 'reason' => 'invalid-name')),
            $result['data']->warnings
        );
        $stored = json_decode(file_get_contents(
            $this->haxcms->configDirectory . '/siteData/' . $result['data']->id . '/publishing.json'
        ), true);
        $this->assertCount(1, $stored['waypoints']);
        $this->assertSame('gitlab.example.edu#backup', $stored['waypoints'][0]['waypoint']);
        $this->assertSame('locked', $stored['waypoints'][0]['mode']);
        $this->assertSame('install', $stored['waypoints'][0]['setBy']);
    }

    public function testSiteTitleSetsTitleWithMarkupRemoved(): void
    {
        $result = $this->runCreateSite(array(
            'name' => 'night-draft',
            'theme' => 'my-theme',
            'title' => 'Night <b>Draft</b>',
        ));
        $this->assertSame(200, $result['status']);
        $this->assertSame('Night Draft', $result['data']->title);
        $this->assertSame('Night Draft', $this->persistedSite()->title);
    }

    public function testBlankOrNonTextSiteTitleKeepsName(): void
    {
        foreach (array('  <i></i> ', 'null', array('text' => 'x')) as $title) {
            $result = $this->runCreateSite(array(
                'name' => 'New Site',
                'theme' => 'my-theme',
                'title' => $title,
            ));
            $this->assertSame(200, $result['status']);
            $this->assertSame($this->siteName, $result['data']->title);
        }
    }

    // =========================================================================
    // Build object passthrough + domain
    // =========================================================================

    public function testBuildObjectStoredMinusItemsAndDomainForwarded(): void
    {
        $result = $this->runCreateSite(
            array('name' => 'New Site', 'theme' => 'my-theme', 'domain' => 'www.example.com'),
            array(
                'structure' => 'course',
                'type' => 'test',
                'items' => array(array('id' => 'x', 'title' => 'X')),
                'files' => array(),
            )
        );
        $this->assertSame(200, $result['status']);
        $schema = $result['data'];

        // build metadata stored on the schema item, item replication stripped
        $this->assertSame('course', $schema->metadata->build->structure);
        $this->assertSame('test', $schema->metadata->build->type);
        // the platform version is not recorded in the public site.json
        $this->assertFalse(property_exists($schema->metadata->build, 'version'));
        $this->assertFalse(isset($schema->metadata->build->items));

        // domain + build forwarded to loadSite
        $calls = $this->haxcms->loadSiteCalls;
        $this->assertSame('www.example.com', $calls[0]['domain']);
        $this->assertSame('course', $calls[0]['build']->structure);
    }

    // =========================================================================
    // from-skeleton resolution
    // =========================================================================

    public function testFromSkeletonUnresolvedMachineNameFailsWith400(): void
    {
        $result = $this->runCreateSite(
            array('name' => 'New Site', 'theme' => 'my-theme'),
            array(
                'structure' => 'from-skeleton',
                'type' => 'skeleton',
                'skeletonMachineName' => 'ghost-skeleton',
                'items' => array(),
                'files' => array(),
            )
        );
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame(
            'Unable to resolve skeletonMachineName for from-skeleton build',
            $result['__failed']['message']
        );
        $this->assertSame('ghost-skeleton', $result['__failed']['skeletonMachineName']);
    }

    public function testFromSkeletonAppliesTrustedSkeletonValues(): void
    {
        // resolvable user skeleton in the config skeleton directory
        $skeletonDir = $this->haxcms->configDirectory . '/user/skeletons';
        if (!is_dir($skeletonDir)) {
            mkdir($skeletonDir, 0777, true);
        }
        file_put_contents($skeletonDir . '/my-skel.json', json_encode(array(
            'meta' => array('machineName' => 'my-skel', 'name' => 'My Skel'),
            'site' => array(
                'theme' => 'my-theme',
                'license' => 'by-nc-sa',
                'description' => 'Skel <em>desc</em>',
                'logo' => 'files/skel-logo.jpg',
                'settings' => array('lang' => 'fr-FR', 'publishPagesOn' => false),
                'platform' => array('audience' => 'novice', 'features' => array('addPage' => true)),
            ),
            'build' => array(
                'type' => 'skeleton',
                'structure' => 'from-skeleton',
                'items' => array(),
                'files' => array(),
            ),
        )));

        $result = $this->runCreateSite(
            array('name' => 'Skeleton Site', 'theme' => 'my-theme'),
            array(
                'structure' => 'from-skeleton',
                'type' => 'test',
                'skeletonMachineName' => 'my-skel',
                'items' => array(),
                'files' => array(),
            )
        );
        $this->assertSame(200, $result['status']);
        $schema = $result['data'];

        // trusted platform + theme + settings from the skeleton
        $this->assertSame('novice', $schema->metadata->platform->audience);
        $this->assertSame('my-theme', $schema->metadata->theme->element);
        $this->assertSame('fr-FR', $schema->metadata->site->settings->lang);
        $this->assertFalse($schema->metadata->site->settings->publishPagesOn);
        // trusted site license + description + logo (request supplied none)
        $this->assertSame('by-nc-sa', $schema->metadata->site->license);
        $this->assertSame('Skel desc', $schema->description);
        $this->assertSame('files/skel-logo.jpg', $schema->metadata->site->logo);
        // trusted skeleton build data: no build metadata block on the schema
        $this->assertFalse(isset($schema->metadata->build));

        // persisted manifest carries the trusted license
        $this->assertSame('by-nc-sa', $this->persistedSite()->license);
    }

    // Kits carry site config (haxtheweb/issues#3465 Phase 4); the rules are
    // the KIT-* cases (KitConfigConformanceTest)
    public function testAKitsSiteConfigLandsAndSkippedRecordsAreReported(): void
    {
        $skeletonDir = $this->haxcms->configDirectory . '/user/skeletons';
        if (!is_dir($skeletonDir)) {
            mkdir($skeletonDir, 0777, true);
        }
        $region = function ($id, $visibility, $page) {
            return array('id' => $id, 'title' => $id, 'order' => 0,
                'metadata' => array('region' => 'footerPrimary', 'visibility' => $visibility, 'page' => $page),
                'content' => '<p>' . $id . '</p>');
        };
        file_put_contents($skeletonDir . '/config-kit.json', json_encode(array(
            'meta' => array('machineName' => 'config-kit', 'name' => 'Config Kit'),
            'site' => array('theme' => 'my-theme'),
            'build' => array(
                'type' => 'skeleton',
                'structure' => 'from-skeleton',
                'items' => array(),
                'files' => array(),
                'config' => array(
                    'regions' => array(
                        $region('r-footer', 'everywhere', null),
                        $region('r-page', 'page', 'item-a'),
                        $region('r-gone', 'page', 'not-here'),
                    ),
                    'templates' => array(array('id' => 't-intro', 'title' => 'Intro', 'order' => 0,
                        'metadata' => array('templateType' => 'area'), 'content' => '<h2>Intro</h2>')),
                ),
            ),
        )));
        $result = $this->runCreateSite(
            array('name' => 'Config Kit Site', 'theme' => 'my-theme'),
            array(
                'structure' => 'from-skeleton',
                'skeletonMachineName' => 'config-kit',
                'items' => array(),
                // what the request says is never the Kit's config
                'config' => array('templates' => array(array('id' => 't-forged', 'title' => 'Forged', 'content' => '<p>no</p>'))),
            )
        );
        $this->assertSame(200, $result['status']);
        $this->assertEquals(
            array(array('type' => 'region', 'id' => 'r-gone', 'reason' => 'page-not-in-site')),
            $result['data']->warnings
        );
        $regions = json_decode(file_get_contents($this->siteDir() . '/_config/entities/regions.json'), true);
        $this->assertSame(array('r-footer', 'r-page'), array_column($regions['items'], 'id'));
        $templates = json_decode(file_get_contents($this->siteDir() . '/_config/entities/templates.json'), true);
        $this->assertSame(array('t-intro'), array_column($templates['items'], 'id'));
        $this->assertSame('<h2>Intro</h2>', file_get_contents($this->siteDir() . '/_config/templates/t-intro.html'));
    }

    // An import's own config and lineage (haxtheweb/issues#2743). Parity:
    // haxcms-nodejs test/unit/site-zip-config-import.test.cjs.
    private function importLineage(): array
    {
        return array(array(
            'title' => 'Intro to the Web',
            'source' => 'https://course.example.edu/intro-to-the-web/',
            'author' => array('name' => 'Example University'),
            'license' => array('id' => 'CC-BY-SA-4.0', 'url' => 'https://creativecommons.org/licenses/by-sa/4.0/'),
            'modified' => false,
            'date' => '2026-09-01',
        ));
    }

    public function testAnImportsConfigAndLineageAreSavedThroughTheEntityLayer(): void
    {
        $result = $this->runCreateSite(
            array('name' => 'Imported Site', 'theme' => 'my-theme'),
            array(
                'structure' => 'import',
                'items' => array(),
                'config' => array(
                    'regions' => array(array('id' => 'r-footer', 'title' => 'r-footer', 'order' => 0,
                        'metadata' => array('region' => 'footerPrimary', 'visibility' => 'everywhere', 'page' => null),
                        'content' => '<p>Footer</p><script>alert(1)</script>')),
                    'templates' => array(array('id' => 't-intro', 'title' => 'Intro', 'order' => 0,
                        'metadata' => array('templateType' => 'area'), 'content' => '<h2>Intro</h2>')),
                ),
                'lineage' => $this->importLineage(),
            )
        );
        $this->assertSame(200, $result['status']);
        $regions = json_decode(file_get_contents($this->siteDir() . '/_config/entities/regions.json'), true);
        $this->assertSame(array('r-footer'), array_column($regions['items'], 'id'));
        $this->assertStringNotContainsString('<script', file_get_contents($this->siteDir() . '/_config/regions/r-footer.html'));
        $templates = json_decode(file_get_contents($this->siteDir() . '/_config/entities/templates.json'), true);
        $this->assertSame(array('t-intro'), array_column($templates['items'], 'id'));
        $lineage = json_decode(file_get_contents($this->siteDir() . '/_config/lineage.json'), true);
        $this->assertSame($this->importLineage(), $lineage['entries']);
    }

    public function testAnImportedLineageThatBreaksTheRulesIsReportedAndTheSiteStillMade(): void
    {
        $lineage = $this->importLineage();
        $lineage[0]['source'] = 'javascript:alert(1)';
        $result = $this->runCreateSite(
            array('name' => 'Imported Site', 'theme' => 'my-theme'),
            array('structure' => 'import', 'items' => array(), 'lineage' => $lineage)
        );
        $this->assertSame(200, $result['status']);
        $this->assertEquals(
            array(array('type' => 'lineage', 'id' => 'lineage', 'reason' => 'invalid-lineage')),
            $result['data']->warnings
        );
        $this->assertFileDoesNotExist($this->siteDir() . '/_config/lineage.json');
    }

    public function testAnImportTurnsOnOnlyThePluginsItIsSent(): void
    {
        $none = $this->runCreateSite(
            array('name' => 'Imported Site', 'theme' => 'my-theme'),
            array('structure' => 'import', 'items' => array())
        );
        $this->assertSame(200, $none['status']);
        $this->assertFalse(isset($none['data']->plugins), 'importing alone asks for no plugin');
        $asked = $this->runCreateSite(
            array('name' => 'Imported Site Two', 'theme' => 'my-theme'),
            array('structure' => 'import', 'items' => array(), 'plugins' => array('not-a-real-plugin'))
        );
        $this->assertSame(200, $asked['status']);
        $plugins = json_decode(json_encode($asked['data']->plugins), true);
        $this->assertSame(array(), $plugins['enabled']);
        $this->assertSame('not-a-real-plugin', $plugins['skipped'][0]['id']);
    }

    public function testConfigAndLineageAreIgnoredForAnyStructureButImport(): void
    {
        $result = $this->runCreateSite(
            array('name' => 'Course Site', 'theme' => 'my-theme'),
            array(
                'structure' => 'course',
                'config' => array('templates' => array(array('id' => 't-forged', 'title' => 'Forged', 'content' => '<p>no</p>'))),
                'lineage' => $this->importLineage(),
            )
        );
        $this->assertSame(200, $result['status']);
        $this->assertFileDoesNotExist($this->siteDir() . '/_config/entities/templates.json');
        $this->assertFileDoesNotExist($this->siteDir() . '/_config/lineage.json');
    }

    // Kit answers (haxtheweb/issues#3434)
    private function writeKitSkeleton(): void
    {
        $skeletonDir = $this->haxcms->configDirectory . '/user/skeletons';
        if (!is_dir($skeletonDir)) {
            mkdir($skeletonDir, 0777, true);
        }
        file_put_contents($skeletonDir . '/kit-start.json', json_encode(array(
            'meta' => array('machineName' => 'kit-start', 'name' => 'Kit Start'),
            'site' => array('theme' => 'my-theme', 'description' => 'A site for {{choices.team}}'),
            'build' => array(
                'type' => 'skeleton',
                'structure' => 'from-skeleton',
                'items' => array(),
                'files' => array(),
            ),
            'choices' => array(
                array('id' => 'team', 'label' => 'Team name', 'type' => 'text', 'required' => true),
            ),
        )));
    }

    public function testKitAnswersFillTheSkeleton(): void
    {
        $this->writeKitSkeleton();
        $result = $this->runCreateSite(
            array('name' => 'Kit Site', 'theme' => 'my-theme'),
            array(
                'structure' => 'from-skeleton',
                'skeletonMachineName' => 'kit-start',
                'items' => array(),
                'choices' => array('team' => 'R&D <Lab>'),
            )
        );
        $this->assertSame(200, $result['status']);
        // the description keeps its usual tag stripping
        $this->assertSame('A site for R&D', trim($result['data']->description));
    }

    public function testMissingRequiredKitAnswerFailsWith400(): void
    {
        $this->writeKitSkeleton();
        $result = $this->runCreateSite(
            array('name' => 'Kit Site', 'theme' => 'my-theme'),
            array('structure' => 'from-skeleton', 'skeletonMachineName' => 'kit-start', 'items' => array())
        );
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('Choice "team" is required', $result['__failed']['message']);
        $this->assertSame('team', $result['__failed']['choice']);
    }

    public function testFromSkeletonEmptyThemeRegionsPersistAsJsonObject(): void
    {
        // a trimmed skeleton (no fullThemeConfig.settings) carries the theme
        // registry entry with "regions": {}; json_decode(..., true) turns that
        // into an empty PHP array, which used to be written as "regions": []
        // while haxcms-nodejs writes {} (haxtheweb/issues#3292)
        $skeletonDir = $this->haxcms->configDirectory . '/user/skeletons';
        if (!is_dir($skeletonDir)) {
            mkdir($skeletonDir, 0777, true);
        }
        file_put_contents($skeletonDir . '/regions-skel.json', json_encode((object) array(
            'meta' => (object) array('machineName' => 'regions-skel', 'name' => 'Regions Skel'),
            'site' => (object) array('theme' => 'my-theme'),
            'theme' => (object) array(
                'element' => 'my-theme',
                'name' => 'My Theme',
                'regions' => new stdClass(),
            ),
            '_skeleton' => (object) array(
                'fullThemeConfig' => (object) array(
                    'element' => 'my-theme',
                    'variables' => (object) array('hexCode' => '#0055cc'),
                ),
            ),
            'build' => (object) array(
                'type' => 'skeleton',
                'structure' => 'from-skeleton',
                'items' => array(),
                'files' => new stdClass(),
            ),
        )));

        $result = $this->runCreateSite(
            array('name' => 'Regions Site'),
            array(
                'structure' => 'from-skeleton',
                'type' => 'skeleton',
                'skeletonMachineName' => 'regions-skel',
                'items' => array(),
                'files' => array(),
            )
        );
        $this->assertSame(200, $result['status']);
        $this->assertInstanceOf(stdClass::class, $result['data']->metadata->theme->regions);

        $raw = file_get_contents($this->siteDir() . '/site.json');
        $this->assertMatchesRegularExpression('/"regions":\s*\{\s*\}/', $raw);
        $this->assertStringNotContainsString('"regions": []', $raw);
        $this->assertInstanceOf(stdClass::class, $this->persistedSite()->metadata->theme->regions);
    }

    public function testThemeWithoutRegionsGetsNoRegionsKey(): void
    {
        // the registry theme has no regions; nodejs writes none either
        $result = $this->runCreateSite(array('name' => 'No Regions', 'theme' => 'my-theme'));
        $this->assertSame(200, $result['status']);
        $this->assertFalse(isset($this->persistedSite()->metadata->theme->regions));
    }

    // =========================================================================
    // License normalization
    // =========================================================================

    public function testCreativeCommonsUrlLicenseNormalizesToCode(): void
    {
        $result = $this->runCreateSite(array(
            'name' => 'New Site',
            'theme' => 'my-theme',
            'license' => 'https://creativecommons.org/licenses/by-nc/4.0/',
        ));
        $this->assertSame(200, $result['status']);
        // longest code wins, so a by-nc URL no longer collapses to 'by'
        $this->assertSame('by-nc', $result['data']->metadata->site->license);
        $this->assertSame('by-nc', $this->persistedSite()->license);
    }

    public function testSpdxStyleSoftwareLicenseNormalizesToCode(): void
    {
        $result = $this->runCreateSite(array(
            'name' => 'New Site',
            'theme' => 'my-theme',
            'license' => 'GPL-3.0-or-later',
        ));
        $this->assertSame(200, $result['status']);
        $this->assertSame('gpl-3.0', $result['data']->metadata->site->license);
        $this->assertSame('gpl-3.0', $this->persistedSite()->license);
    }

    public function testUnrecognizedLicenseLeavesManifestLicenseAlone(): void
    {
        $result = $this->runCreateSite(array(
            'name' => 'New Site',
            'theme' => 'my-theme',
            'license' => 'not-a-license',
        ));
        $this->assertSame(200, $result['status']);
        // fixture license untouched when normalization fails
        $this->assertSame('by-sa', $this->persistedSite()->license);
    }

    // =========================================================================
    // Config-driven defaults
    // =========================================================================

    public function testConfiguredDefaultLanguageUsedForSiteSettings(): void
    {
        $this->haxcms->config->localization = (object)array('defaultLanguage' => 'es-ES');
        $result = $this->runCreateSite(array('name' => 'New Site', 'theme' => 'my-theme'));
        $this->assertSame(200, $result['status']);
        $this->assertSame('es-ES', $result['data']->metadata->site->settings->lang);
    }

    public function testGitVendorConfigMirroredAndStaticBranchCreated(): void
    {
        $gitConfig = (object)array(
            'vendor' => 'gitlab',
            'staticBranch' => 'static-site',
            'branch' => 'main',
            'keySet' => 'secret-keyset',
            'email' => 'bot@example.com',
            'user' => 'bot',
        );
        $this->haxcms->config->site = (object)array('git' => $gitConfig);

        $result = $this->runCreateSite(array('name' => 'New Site', 'theme' => 'my-theme'));
        $this->assertSame(200, $result['status']);
        // git block is response-stripped from the schema item
        $this->assertFalse(isset($result['data']->metadata->site->git));

        // persisted manifest carries the vendor config minus identity secrets
        $persistedGit = $this->persistedSite()->metadata->site->git;
        $this->assertSame('gitlab', $persistedGit->vendor);
        $this->assertSame('static-site', $persistedGit->staticBranch);
        $this->assertSame('main', $persistedGit->branch);
        $this->assertFalse(isset($persistedGit->keySet));
        $this->assertFalse(isset($persistedGit->email));
        $this->assertFalse(isset($persistedGit->user));

        // NOTE: the repo-level create_branch(staticBranch/branch) checks in
        // createSite are unreachable under this flow. The 419-421 mirror
        // assigns the schema's metadata->site OBJECT (shared reference) into
        // the site manifest, so the unset($schema->metadata->site->git)
        // before the branch section also removes the git block from the site
        // manifest's in-memory copy; the isset checks then fail. The persisted
        // site.json above still carries the git block because manifest->save
        // ran before that unset. Pin the observable contract only: no extra
        // branches are created.
        $branches = shell_exec('git -C ' . escapeshellarg($this->siteDir()) . ' branch --list 2>&1');
        $this->assertStringNotContainsString('static-site', (string) $branches);
    }

    // =========================================================================
    // build.files best-effort warnings
    // =========================================================================

    public function testBuildFilesWarningsSurfaceOnSuccessResponse(): void
    {
        $result = $this->runCreateSite(
            array('name' => 'New Site', 'theme' => 'my-theme'),
            array(
                'structure' => 'course',
                'type' => 'test',
                'files' => array(
                    // extension outside the bulk-import allow list
                    'evil.php' => '/tmp/never-used',
                    // not a URL and not a staged bulk-import tmp path
                    'note.txt' => '/not/a/staged/path',
                ),
            )
        );
        // best-effort: the site is still created, warnings ride the response
        $this->assertSame(200, $result['status']);
        // warnings live on data (like Node), not on the envelope
        $this->assertArrayNotHasKey('warnings', $result);
        $this->assertTrue(isset($result['data']->warnings));
        $warnings = $result['data']->warnings;
        $this->assertSame('evil.php', $warnings[0]['file']);
        $this->assertSame('Disallowed file extension in build.files', $warnings[0]['reason']);
        $this->assertSame('note.txt', $warnings[1]['file']);
        $this->assertSame('Invalid bulk import source path in build.files', $warnings[1]['reason']);
        // the normal data fields are still present alongside warnings
        $this->assertNotEmpty($result['data']->id);
        $this->assertNotEmpty($result['data']->slug);
        // nothing leaked into site.json
        $this->assertStringNotContainsString('warnings', file_get_contents($this->siteDir() . '/site.json'));
        // and the JSON response body carries data.warnings
        $encoded = json_decode(json_encode($result), true);
        $this->assertCount(2, $encoded['data']['warnings']);
    }

    public function testNoWarningsWhenNoBuildFileIsSkipped(): void
    {
        $result = $this->runCreateSite(
            array('name' => 'New Site', 'theme' => 'my-theme'),
            array(
                'structure' => 'course',
                'type' => 'own',
                'files' => array(),
            )
        );
        $this->assertSame(200, $result['status']);
        $this->assertArrayNotHasKey('warnings', $result);
        $this->assertFalse(isset($result['data']->warnings));
        $encoded = json_decode(json_encode($result), true);
        $this->assertArrayNotHasKey('warnings', $encoded['data']);
        $this->assertArrayHasKey('slug', $encoded['data']);
        $this->assertStringNotContainsString('warnings', file_get_contents($this->siteDir() . '/site.json'));
    }

    // =========================================================================
    // build.siteFiles safety skips
    // =========================================================================

    public function testSiteFilesUnsafeEntriesSkippedWithoutWrites(): void
    {
        $result = $this->runCreateSite(
            array('name' => 'New Site', 'theme' => 'my-theme'),
            array(
                'structure' => 'course',
                'type' => 'test',
                'siteFiles' => array(
                    // path traversal -> normalizeSiteFilePath refuses
                    '../evil.txt' => 'http://example.com/x',
                    // valid custom path but empty URL -> skipped
                    'custom/style.css' => '',
                    // loopback target -> SSRF guard throws, skipped
                    'custom/loop.css' => 'http://127.0.0.1/evil.css',
                    // theme/ is not a siteFiles target -> refused before fetch
                    'theme/theme.css' => 'http://127.0.0.1/theme.css',
                    // markup is never fetched into the site tree
                    'custom/page.html' => 'http://127.0.0.1/page.html',
                ),
            )
        );
        $this->assertSame(200, $result['status']);
        // nothing was fetched or written into the site tree
        $this->assertFalse(is_dir($this->siteDir() . '/theme'));
        $this->assertFileDoesNotExist($this->siteDir() . '/custom/style.css');
        $this->assertFileDoesNotExist($this->siteDir() . '/custom/loop.css');
        $this->assertFileDoesNotExist($this->siteDir() . '/custom/page.html');
    }

    public function testStagedCustomBuildIsWrittenOnlyWhileSiteZipImportIsOn(): void
    {
        $before = getenv('HAXCMS_SITE_ZIP_IMPORT');
        try {
            // off: the staged file is not written
            putenv('HAXCMS_SITE_ZIP_IMPORT');
            $off = haxcms_import_stage_bytes('export class GeoTheme {}', 'custom.es6.js');
            $this->assertIsString($off);
            $result = $this->runCreateSite(
                array('name' => 'New Site', 'theme' => 'my-theme'),
                array('structure' => 'course', 'type' => 'test', 'siteFiles' => array('custom/build/custom.es6.js' => $off))
            );
            $this->assertSame(200, $result['status']);
            $written = $this->siteDir() . '/custom/build/custom.es6.js';
            $this->assertFalse(is_file($written) && trim((string) file_get_contents($written)) === 'export class GeoTheme {}');
        } finally {
            putenv($before === false ? 'HAXCMS_SITE_ZIP_IMPORT' : 'HAXCMS_SITE_ZIP_IMPORT=' . $before);
        }
    }

    public function testStagedCustomBuildIsWrittenAndRemovedWhileSiteZipImportIsOn(): void
    {
        $before = getenv('HAXCMS_SITE_ZIP_IMPORT');
        try {
            putenv('HAXCMS_SITE_ZIP_IMPORT=true');
            $staged = haxcms_import_stage_bytes('export class GeoTheme {}', 'custom.es6.js');
            $this->assertIsString($staged);
            $outside = $this->tmpRoot . '/not-staged.js';
            file_put_contents($outside, 'nope');
            $result = $this->runCreateSite(
                array('name' => 'New Site', 'theme' => 'my-theme'),
                array('structure' => 'course', 'type' => 'test', 'siteFiles' => array(
                    'custom/build/custom.es6.js' => $staged,
                    // a path outside the staging root is never read
                    'custom/build/other.js' => $outside,
                ))
            );
            $this->assertSame(200, $result['status']);
            $this->assertSame('export class GeoTheme {}', file_get_contents($this->siteDir() . '/custom/build/custom.es6.js'));
            $this->assertFileDoesNotExist($staged);
            $this->assertFileDoesNotExist($this->siteDir() . '/custom/build/other.js');
        } finally {
            putenv($before === false ? 'HAXCMS_SITE_ZIP_IMPORT' : 'HAXCMS_SITE_ZIP_IMPORT=' . $before);
        }
    }

    // =========================================================================
    // a theme in the site's custom build (site zip handoff)
    // =========================================================================

    public function testCustomThemeInWrittenCustomBuildIsSelected(): void
    {
        $before = getenv('HAXCMS_SITE_ZIP_IMPORT');
        try {
            putenv('HAXCMS_SITE_ZIP_IMPORT=true');
            $staged = haxcms_import_stage_bytes('export class GeoTheme {}', 'custom.es6.js');
            $this->assertIsString($staged);
            $result = $this->runCreateSite(
                array('name' => 'New Site', 'theme' => 'custom-geocities-theme'),
                array('structure' => 'course', 'type' => 'test', 'siteFiles' => array('custom/build/custom.es6.js' => $staged))
            );
            $this->assertSame(200, $result['status']);
            $theme = $this->persistedSite()->metadata->theme;
            // what `hax site --theme custom-geocities-theme` writes
            $this->assertSame('custom-geocities-theme', $theme->element);
            $this->assertSame('./custom/build/custom.es6.js', $theme->path);
            $this->assertSame('CustomGeocitiesTheme', $theme->name);
            $this->assertIsString($theme->variables->hexCode);
        } finally {
            putenv($before === false ? 'HAXCMS_SITE_ZIP_IMPORT' : 'HAXCMS_SITE_ZIP_IMPORT=' . $before);
        }
    }

    public function testCustomThemeWhoseBuildIsNotWrittenFallsBackToDefaultTheme(): void
    {
        $this->haxcms->themes['clean-two'] = array(
            'element' => 'clean-two',
            'name' => 'Clean Two',
            'path' => '@haxtheweb/clean-two/clean-two.js',
            'variables' => array('hexCode' => '#112233'),
        );
        $before = getenv('HAXCMS_SITE_ZIP_IMPORT');
        try {
            // site zip import off: the staged build is never written
            putenv('HAXCMS_SITE_ZIP_IMPORT');
            $staged = haxcms_import_stage_bytes('export class GeoTheme {}', 'custom.es6.js');
            $this->assertIsString($staged);
            $result = $this->runCreateSite(
                array('name' => 'New Site', 'theme' => 'custom-geocities-theme'),
                array('structure' => 'course', 'type' => 'test', 'siteFiles' => array('custom/build/custom.es6.js' => $staged))
            );
            $this->assertSame(200, $result['status']);
            $theme = $this->persistedSite()->metadata->theme;
            $this->assertSame('clean-two', $theme->element);
            $this->assertSame('#112233', $theme->variables->hexCode);
        } finally {
            putenv($before === false ? 'HAXCMS_SITE_ZIP_IMPORT' : 'HAXCMS_SITE_ZIP_IMPORT=' . $before);
        }
    }

    /**
     * A site zip of a site with its own theme carries the theme's settings
     * form; createSite writes it, the theme names it and the values are
     * saved through it (haxtheweb/issues#3467). Mirrors haxcms-nodejs
     * site-zip-config-import.test.cjs.
     */
    private function ownThemeBuild(bool $withForm): array
    {
        $siteFiles = array(
            'custom/build/custom.es6.js' => haxcms_import_stage_bytes('export class GeoTheme {}', 'custom.es6.js'),
            'custom/geo-settings/settings.defaults.json' => haxcms_import_stage_bytes('{"tagline":"Hello"}', 'settings.defaults.json'),
        );
        if ($withForm) {
            $siteFiles['custom/geo-settings/settings.json'] = haxcms_import_stage_bytes(
                json_encode(array('configure' => array(array('property' => 'tagline', 'inputMethod' => 'textfield')))),
                'settings.json'
            );
        }
        return array(
            'structure' => 'import',
            'items' => array(),
            'siteFiles' => $siteFiles,
            'config' => array('themeSettings' => array('custom-geo-theme' => array(
                'values' => array('tagline' => 'Howdy'),
                'form' => 'custom/geo-settings/settings.json',
            ))),
        );
    }

    public function testASitesOwnThemeKeepsItsSettingsAndTheFormToChangeThem(): void
    {
        $before = getenv('HAXCMS_SITE_ZIP_IMPORT');
        try {
            putenv('HAXCMS_SITE_ZIP_IMPORT=true');
            $result = $this->runCreateSite(
                array('name' => 'New Site', 'theme' => 'custom-geo-theme'),
                $this->ownThemeBuild(true)
            );
            $this->assertSame(200, $result['status']);
            $theme = $this->persistedSite()->metadata->theme;
            $this->assertSame('custom-geo-theme', $theme->element);
            $this->assertSame('custom/geo-settings/settings.json', $theme->settings);
            $saved = json_decode(file_get_contents($this->siteDir() . '/_config/themes/custom-geo-theme.json'), true);
            $this->assertSame(array('tagline' => 'Howdy'), $saved['values']);
            $this->assertFalse(isset($result['data']->warnings));
        } finally {
            putenv($before === false ? 'HAXCMS_SITE_ZIP_IMPORT' : 'HAXCMS_SITE_ZIP_IMPORT=' . $before);
        }
    }

    public function testAFormNamedInConfigThatWasNotWrittenIsNotNamedAndIsReported(): void
    {
        $before = getenv('HAXCMS_SITE_ZIP_IMPORT');
        try {
            putenv('HAXCMS_SITE_ZIP_IMPORT=true');
            $result = $this->runCreateSite(
                array('name' => 'New Site', 'theme' => 'custom-geo-theme'),
                $this->ownThemeBuild(false)
            );
            $this->assertSame(200, $result['status']);
            $this->assertFalse(isset($this->persistedSite()->metadata->theme->settings));
            $this->assertEquals(
                array(array('type' => 'themeSettings', 'id' => 'custom-geo-theme', 'reason' => 'no-form')),
                $result['data']->warnings
            );
        } finally {
            putenv($before === false ? 'HAXCMS_SITE_ZIP_IMPORT' : 'HAXCMS_SITE_ZIP_IMPORT=' . $before);
        }
    }

    public function testARegistryThemeNeverTakesAFormPathFromConfig(): void
    {
        $result = $this->runCreateSite(
            array('name' => 'New Site', 'theme' => 'my-theme'),
            array('structure' => 'import', 'items' => array(), 'config' => array('themeSettings' => array(
                'my-theme' => array('values' => array(), 'form' => 'custom/geo-settings/settings.json'),
            )))
        );
        $this->assertSame(200, $result['status']);
        $this->assertFalse(isset($this->persistedSite()->metadata->theme->settings));
        $this->assertEquals(
            array(array('type' => 'themeSettings', 'id' => 'my-theme', 'reason' => 'no-form')),
            $result['data']->warnings
        );
    }

    public function testUnknownThemeWithoutCustomBuildOrValidElementNameFailsWith400(): void
    {
        $cases = array(
            array('notadash', array('custom/build/custom.es6.js' => 'https://example.com/c.js')),
            array('"><script>', array('custom/build/custom.es6.js' => 'https://example.com/c.js')),
            array('geo-theme', array('custom/build/other.js' => 'https://example.com/c.js')),
        );
        foreach ($cases as $case) {
            $result = $this->runCreateSite(
                array('name' => 'New Site', 'theme' => $case[0]),
                array('structure' => 'course', 'type' => 'test', 'siteFiles' => $case[1])
            );
            $this->assertSame(400, $result['__failed']['status'], $case[0]);
            $this->assertSame('Invalid theme supplied for site creation', $result['__failed']['message']);
        }
    }
}

/**
 * OperationsTestHaxcms subclass with what createSite needs: a real
 * JSONOutlineSchema (outlineSchema->newItem), generateMachineName, a
 * configurable themes registry, and a loadSite call recorder.
 */
class CreateSiteTestHaxcms extends OperationsTestHaxcms
{
    public $coreConfigPath = '';
    public $themes = array();
    public $outlineSchema;
    public $loadSiteCalls = array();

    public function __construct()
    {
        parent::__construct();
        $this->outlineSchema = new JSONOutlineSchema();
    }

    public function getThemes()
    {
        return $this->themes;
    }

    // a recognizable stand-in: the real token is an HMAC of the same value
    public function getRequestToken($value = '')
    {
        return 'token-for-' . $value;
    }

    public $dispatchedEvents = array();

    /**
     * getSkeletonDirectories() dispatches 'haxcms-skeleton-dirs'; record it
     * and leave the directory list untouched (no integrations in these
     * tests), mirroring the OperationsSkeletonTestHaxcms seam.
     */
    public function dispatchEvent($event, &$value = null)
    {
        $this->dispatchedEvents[] = $event;
        return null;
    }

    public function generateMachineName($name)
    {
        $name = str_replace(chr(0), '', (string) $name);
        $name = urldecode($name);
        $name = preg_replace('/\.{2,}/', '', $name);
        $name = str_replace(array('\\\\', '/'), '', $name);
        $name = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $name);
        $name = preg_replace('/[-_]{2,}/', '-', $name);
        $name = trim($name, '-_');
        $name = strtolower($name);
        return $name === '' ? 'default' : $name;
    }

    public function loadSite($name, $create = false, $domain = null, $build = null)
    {
        $this->loadSiteCalls[] = array(
            'name' => $name,
            'create' => $create,
            'domain' => $domain,
            'build' => $build,
        );
        return $this->loadedSite;
    }
}

/**
 * HAXCMSSite subclass that keeps EVERYTHING real for createSite: the real
 * manifest load/save and the real gitCommit wrapper (repo pre-initialized
 * with a repo-local identity in setUp so commits succeed on CI).
 */
class CreateSiteTestSite extends HAXCMSSite
{
}
