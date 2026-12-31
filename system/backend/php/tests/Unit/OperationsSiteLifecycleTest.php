<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/OperationsTestHaxcms.php';
require_once __DIR__ . '/../../lib/StorageResolver.php';

/**
 * Characterization tests for the Operations site-lifecycle route seam:
 * createSite, cloneSite, archiveSite, downloadSite, downloadSiteSkeleton,
 * saveSiteAsTemplate.
 *
 * The user_token + IDOR gate contract is pinned via the shared
 * OperationsTestHaxcms collaborator, which we subclass (OperationsLifecycle
 * TestHaxcms) to override loadSite so it returns a REAL HAXCMSSite (test
 * subclass) loaded from a per-test temp sites tree under HAXCMS_ROOT.
 * Observable mutations (cloned directory created + manifest rewritten, site
 * dir moved into _archived with collision suffixing, zip written, skeleton
 * json written) are verified by reading the filesystem back independently of
 * the production return value.
 *
 * cloneSite uses $GLOBALS['fileSystem'] (Symfony Filesystem) for the mirror;
 * downloadSite uses ZipArchive. git/twig collaborators (gitCommit,
 * rebuildManagedFiles, updateAlternateFormats) are no-op'd via the
 * HAXCMSSite test subclass so no git binary is required.
 *
 * HAXCMS_ROOT is define()'d once (process-global) at a stable temp base; each
 * test uses a unique site name and cleans _sites/_archived/_published in
 * tearDown so sequential tests stay isolated.
 */
class OperationsSiteLifecycleTest extends TestCase
{
    private $haxcms;
    private $ops;
    private $savedHaxcms;
    private $savedFileSystem;
    private $savedServerSoftware;
    private $savedRequestUri;
    private $savedScriptName;
    private $savedErrorLog;
    private $siteName;
    private $configDir;

    protected function setUp(): void
    {
        if (!defined('HAXCMS_ROOT')) {
            define('HAXCMS_ROOT', sys_get_temp_dir() . '/haxcms_lifecycle_root');
        }
        if (!is_dir(HAXCMS_ROOT)) {
            @mkdir(HAXCMS_ROOT, 0777, true);
        }

        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        if (isset($GLOBALS['fileSystem'])) {
            $this->savedFileSystem = $GLOBALS['fileSystem'];
        }
        $this->savedServerSoftware = isset($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : null;
        $this->savedRequestUri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : null;
        $this->savedScriptName = isset($_SERVER['SCRIPT_NAME']) ? $_SERVER['SCRIPT_NAME'] : null;
        $this->savedErrorLog = @ini_get('error_log');

        // Force isCLI() false so any auth path that checks it runs for real.
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        // Redirect production error_log() calls (createSite emits debug logs)
        // into a file under the per-test config dir so they don't hit stderr.
        $this->configDir = HAXCMS_ROOT . '/_config_' . substr(uniqid(), -8);
        @mkdir($this->configDir . '/settings', 0777, true);
        @ini_set('error_log', $this->configDir . '/php-error.log');

        // Per-test site name: cleanTitle-idempotent (lowercase + hyphen + hex).
        $this->siteName = 'lc-' . substr(uniqid(), -8);

        $this->haxcms = new OperationsLifecycleTestHaxcms();
        $this->haxcms->sitesDirectory = '_sites';
        $this->haxcms->archivedDirectory = '_archived';
        $this->haxcms->publishedDirectory = '_published';
        $this->haxcms->systemRequestBase = 'system/api';
        $this->haxcms->basePath = '/';
        $this->haxcms->configDirectory = $this->configDir;
        $GLOBALS['HAXCMS'] = $this->haxcms;
        $GLOBALS['fileSystem'] = new \Symfony\Component\Filesystem\Filesystem();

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
        if (isset($this->savedFileSystem)) {
            $GLOBALS['fileSystem'] = $this->savedFileSystem;
            $this->savedFileSystem = null;
        } else {
            unset($GLOBALS['fileSystem']);
        }
        if ($this->savedServerSoftware !== null) {
            $_SERVER['SERVER_SOFTWARE'] = $this->savedServerSoftware;
        } else {
            unset($_SERVER['SERVER_SOFTWARE']);
        }
        if ($this->savedRequestUri !== null) {
            $_SERVER['REQUEST_URI'] = $this->savedRequestUri;
        } else {
            unset($_SERVER['REQUEST_URI']);
        }
        if ($this->savedScriptName !== null) {
            $_SERVER['SCRIPT_NAME'] = $this->savedScriptName;
        } else {
            unset($_SERVER['SCRIPT_NAME']);
        }
        @ini_set('error_log', $this->savedErrorLog);

        // Clean per-test filesystem artifacts under the shared HAXCMS_ROOT.
        $this->rrmdir(HAXCMS_ROOT . '/_sites');
        $this->rrmdir(HAXCMS_ROOT . '/_archived');
        $this->rrmdir(HAXCMS_ROOT . '/_published');
        $this->rrmdir($this->configDir);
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
            // is_link BEFORE is_dir: is_dir() follows symlinks, so checking it
            // first would recurse INTO the symlink target and delete real repo
            // dirs (e.g. <repoRoot>/build via a newSite ../../build symlink).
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

    private function buildMinimalSiteFixture(string $name): string
    {
        $siteDir = HAXCMS_ROOT . '/_sites/' . $name;
        @mkdir($siteDir . '/pages', 0777, true);
        $manifest = (object)array(
            'id' => 'orig-' . $name,
            'title' => 'Title for ' . $name,
            'author' => '',
            'description' => 'A test site',
            'license' => 'by-sa',
            'metadata' => (object)array('site' => (object)array('name' => $name)),
            'items' => array(),
        );
        file_put_contents($siteDir . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
        return $siteDir;
    }

    private function siteJsonPath(string $name): string
    {
        return HAXCMS_ROOT . '/_sites/' . $name . '/site.json';
    }

    private function cloneName(): string
    {
        // OperationsTestHaxcms::getUniqueName appends '-copy'.
        return $this->siteName . '-copy';
    }

    // =========================================================================
    // Site _config travels with the site; the private scopes never do
    // (haxtheweb/issues#3447, json-outline-schema ENTITIES.md "The rule").
    // Parity: haxcms-nodejs test/unit/site-config-travels.test.cjs.
    // =========================================================================

    private const PRIVATE_MARKER = 'private-record-never-published';

    private function publicConfigFiles(): array
    {
        return array(
            '_config/entities/regions.json' => json_encode(array(
                'items' => array(array('id' => 'footer-note', 'location' => '_config/regions/footer-note.html')),
            )),
            '_config/regions/footer-note.html' => '<p>Made with HAX</p>',
        );
    }

    /**
     * A site with public region records in its _config and a private record
     * in its siteData folder (in the HAXcms-level config, outside the site).
     * Returns the siteData folder.
     */
    private function seedConfigAndPrivateData(string $name): string
    {
        $siteDir = $this->buildMinimalSiteFixture($name);
        foreach ($this->publicConfigFiles() as $rel => $body) {
            @mkdir(dirname($siteDir . '/' . $rel), 0777, true);
            file_put_contents($siteDir . '/' . $rel, $body);
        }
        $resolved = StorageResolver::resolve('siteData', array(
            'site' => array('siteDirectory' => $siteDir, 'id' => 'orig-' . $name),
            'systemDirectory' => $this->configDir,
        ));
        @mkdir($resolved['directory'] . '/plugins', 0777, true);
        file_put_contents(
            $resolved['directory'] . '/plugins/example.json',
            json_encode(array('secret' => self::PRIVATE_MARKER))
        );
        return $resolved['directory'];
    }

    private function assertPublicConfig(string $folder, string $label): void
    {
        foreach ($this->publicConfigFiles() as $rel => $body) {
            $this->assertSame($body, @file_get_contents($folder . '/' . $rel), $label . ' keeps ' . $rel);
        }
    }

    private function assertNoPrivateData(string $folder, string $label): void
    {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)
        );
        foreach ($it as $file) {
            if ($file->isLink() || !$file->isFile()) {
                continue;
            }
            $rel = substr($file->getPathname(), strlen($folder) + 1);
            $this->assertStringNotContainsString('siteData/', $rel, $label . ' holds no private scope folder');
            $this->assertStringEndsNotWith('.haxcms-owner.json', $rel, $label . ' holds no owner record');
            $this->assertStringNotContainsString(
                self::PRIVATE_MARKER,
                (string) file_get_contents($file->getPathname()),
                $label . ' holds no private record (' . $rel . ')'
            );
        }
    }

    private function assertPrivateDataKept(string $siteData): void
    {
        $record = json_decode((string) @file_get_contents($siteData . '/plugins/example.json'), true);
        $this->assertSame(self::PRIVATE_MARKER, $record['secret'] ?? null, 'the private data stays where it was');
    }

    // =========================================================================
    // Site download as a job (haxtheweb/issues#3460, step 2).
    // Parity: haxcms-nodejs test/unit/site-download-job.test.cjs.
    // PHPUnit runs without PHP-FPM, so a job runs inside the request that
    // started it and the start answer already holds the finished job.
    // =========================================================================

    private function startDownloadJob(): array
    {
        include_once __DIR__ . '/../../lib/HAXCMSJobKinds.php';
        $this->buildMinimalSiteFixture($this->siteName);
        @mkdir(HAXCMS_ROOT . '/_published', 0777, true);
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->haxcms->activeUserName = 'ada';
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName), 'job' => true);
        return $this->ops->downloadSite();
    }

    public function testDownloadSiteAsJobRunsToDoneWithTheArchive(): void
    {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('ZipArchive extension not available');
        }
        $result = $this->startDownloadJob();

        $this->assertSame(200, $result['status']);
        $this->assertArrayNotHasKey('link', $result['data'], 'no archive in the start answer');
        $job = $result['data']['job'];
        $this->assertSame('site-download', $job['kind']);
        $this->assertMatchesRegularExpression('/^job-[0-9a-f]{20}$/', $job['id']);
        $this->assertSame(array('collect', 'zip'), $job['steps']);
        $this->assertArrayNotHasKey('input', $job, 'the client never sees the input');
        $this->assertSame('done', $job['state'], json_encode($job));
        $this->assertSame('zip', $job['step']);
        $this->assertSame($this->siteName . '.zip', $job['result']['name']);
        $file = HAXCMSJobKinds::archivePathFromLink($job['result']['link']);
        $this->assertNotNull($file);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($file) === true);
        $names = array();
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        $this->assertNotEmpty(preg_grep('/(^|\/)site\.json$/', $names), 'the zip holds the site');

        // only the person who started it can read it
        $jobs = HAXCMSJobs::forHAXCMS($this->haxcms);
        $mine = $jobs->get($job['id'], 'ada');
        $this->assertSame('done', $mine['job']['state']);
        try {
            $jobs->get($job['id'], 'bob');
            $this->fail('another person read the job');
        } catch (HAXCMSJobsException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    public function testDownloadJobForASiteThatIsGoneFailsWithAMessageForPeople(): void
    {
        include_once __DIR__ . '/../../lib/HAXCMSJobKinds.php';
        $jobs = HAXCMSJobs::forHAXCMS($this->haxcms);
        $started = $jobs->start('site-download', array('siteName' => 'no-such-site'), 'ada');
        HAXCMSJobs::runLater($jobs, $started['next']);
        $job = $jobs->get($started['job']['id'], 'ada')['job'];
        $this->assertSame('failed', $job['state']);
        $this->assertSame('This site could not be found.', $job['error']);
    }

    public function testRetentionSweepRemovesADownloadJobAndItsArchive(): void
    {
        $result = $this->startDownloadJob();
        $job = $result['data']['job'];
        $this->assertSame('done', $job['state'], json_encode($job));
        $file = HAXCMSJobKinds::archivePathFromLink($job['result']['link']);
        $this->assertFileExists($file);
        $later = new HAXCMSJobs(array(
            'systemDirectory' => $this->configDir,
            'now' => function () {
                return (int) floor(microtime(true) * 1000) + 25 * 3600 * 1000;
            },
        ));
        $left = $later->listJobs('ada');
        $ids = array_map(function ($j) {
            return $j['id'];
        }, $left['jobs']);
        $this->assertNotContains($job['id'], $ids, 'the job record is gone');
        $this->assertFileDoesNotExist($file, 'the archive is gone with it');
    }

    public function testOnlyAPublishedArchiveNameIsEverTurnedIntoAPath(): void
    {
        include_once __DIR__ . '/../../lib/HAXCMSJobKinds.php';
        $this->assertNull(HAXCMSJobKinds::archivePathFromLink('../../etc/passwd'));
        $this->assertNull(HAXCMSJobKinds::archivePathFromLink('_published/site.json'));
        $this->assertNull(HAXCMSJobKinds::archivePathFromLink(''));
        $this->assertNotNull(HAXCMSJobKinds::archivePathFromLink('_published/x-0123456789abcdef0123456789abcdef.zip'));
    }

    public function testCloneKeepsSiteConfigAndCarriesNoPrivateData(): void
    {
        $siteData = $this->seedConfigAndPrivateData($this->siteName);
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));

        $result = $this->ops->cloneSite();

        $this->assertSame(200, $result['status']);
        $cloneDir = HAXCMS_ROOT . '/_sites/' . $this->cloneName();
        $this->assertPublicConfig($cloneDir, 'the clone');
        $this->assertNoPrivateData($cloneDir, 'the clone');
        $cloned = json_decode(file_get_contents($this->siteJsonPath($this->cloneName())));
        $this->assertNotSame('orig-' . $this->siteName, $cloned->id, 'the clone has a new id');
        $cloneSiteData = StorageResolver::resolve('siteData', array(
            'site' => array('siteDirectory' => $cloneDir, 'id' => (string) $cloned->id),
            'systemDirectory' => $this->configDir,
        ));
        $this->assertDirectoryDoesNotExist($cloneSiteData['directory'], 'the clone starts with no private data');
        $this->assertPrivateDataKept($siteData);
    }

    /** The copy never claims the source's address (haxtheweb/issues#1210; Node: site-config-travels). */
    public function testCloneStartsWithoutTheSourcesCustomDomain(): void
    {
        $domain = 'https://canonical.example.com';
        $sourceDir = $this->buildMinimalSiteFixture($this->siteName);
        $manifest = json_decode(file_get_contents($this->siteJsonPath($this->siteName)));
        $manifest->metadata->site->domain = $domain;
        file_put_contents($this->siteJsonPath($this->siteName), json_encode($manifest));
        file_put_contents($sourceDir . '/CNAME', $domain);
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));

        $result = $this->ops->cloneSite();

        $this->assertSame(200, $result['status']);
        $cloned = json_decode(file_get_contents($this->siteJsonPath($this->cloneName())));
        $this->assertSame('', $cloned->metadata->site->domain);
        $this->assertFileDoesNotExist(HAXCMS_ROOT . '/_sites/' . $this->cloneName() . '/CNAME');
        $this->assertTrue($this->haxcms->lastSite->rebuiltManagedFiles, 'managed files are rebuilt without the domain');
        $this->assertTrue($this->haxcms->lastSite->updatedAlternateFormats, 'feeds and sitemap are rebuilt without the domain');
        $source = json_decode(file_get_contents($this->siteJsonPath($this->siteName)));
        $this->assertSame($domain, $source->metadata->site->domain, 'the source keeps its domain');
        $this->assertSame($domain, file_get_contents($sourceDir . '/CNAME'));
    }

    public function testExportZipHoldsSiteConfigAndNothingPrivate(): void
    {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('ZipArchive extension not available');
        }
        $this->seedConfigAndPrivateData($this->siteName);
        @mkdir(HAXCMS_ROOT . '/_published', 0777, true);
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));

        $result = $this->ops->downloadSite();

        $this->assertSame(200, $result['status']);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open(HAXCMS_ROOT . '/_published/' . basename($result['data']['link'])) === true);
        // the zip's entries are relative to the site folder, with or without a
        // leading folder name; match on the end of the entry name
        $found = array();
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $this->assertStringNotContainsString('siteData/', $name, 'the zip holds no private scope folder');
            $this->assertStringEndsNotWith('.haxcms-owner.json', $name);
            $body = $zip->getFromIndex($i);
            if (is_string($body)) {
                $this->assertStringNotContainsString(self::PRIVATE_MARKER, $body, 'the zip holds no private record (' . $name . ')');
            }
            foreach ($this->publicConfigFiles() as $rel => $expected) {
                if ($name === $rel || substr($name, -strlen('/' . $rel)) === '/' . $rel) {
                    $found[$rel] = $body;
                }
            }
        }
        $zip->close();
        foreach ($this->publicConfigFiles() as $rel => $expected) {
            $this->assertSame($expected, $found[$rel] ?? null, 'the zip has ' . $rel);
        }
    }

    public function testArchiveKeepsSiteConfigAndLeavesPrivateDataBehind(): void
    {
        $siteData = $this->seedConfigAndPrivateData($this->siteName);
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));

        $result = $this->ops->archiveSite();

        $this->assertSame(200, $result['status']);
        $archived = HAXCMS_ROOT . '/_archived/' . $result['data']['archivedName'];
        $this->assertPublicConfig($archived, 'the archive');
        $this->assertNoPrivateData($archived, 'the archive');
        $this->assertPrivateDataKept($siteData);
    }

    // =========================================================================
    // createSite
    // =========================================================================

    public function testCreateSiteFailsWhenNotSystemV1Request(): void
    {
        // Gate: hasValidCreateSiteRequestToken()/hasValidCreateSiteUserToken()
        // both delegate to isSystemV1Request(), which requires the request URI
        // to contain '/system/api/v1/'. A normal site request must be rejected
        // with 403 'invalid request token' before any site work happens.
        $_SERVER['REQUEST_URI'] = '/sites/' . $this->siteName;
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $this->ops->params = array(
            'user_token' => 'good',
            'site' => array('name' => $this->siteName),
        );
        $result = $this->ops->createSite();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testCreateSiteFailsWhenNoRequestUriAndNoSystemV1ScriptName(): void
    {
        // isSystemV1Request falls back to SCRIPT_NAME when REQUEST_URI is
        // absent; neither containing '/system/api/v1/' -> 403.
        unset($_SERVER['REQUEST_URI']);
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $this->ops->params = array(
            'user_token' => 'good',
            'site' => array('name' => $this->siteName),
        );
        $result = $this->ops->createSite();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testCreateSiteGatePassesButRejectsUnknownTheme(): void
    {
        // When the request IS a system v1 request, the gate passes and the
        // method proceeds into site creation. With no theme supplied and an
        // empty theme registry, it must reject with 400 'Invalid theme
        // supplied' (HAXCMS_DEFAULT_THEME = 'clean-two'). Reaching this 400
        // proves the 403 gate opened; the deep creation flow (git, boilerplate
        // copy, branch creation) is out of scope and not exercised here.
        $_SERVER['REQUEST_URI'] = '/system/api/v1/createSite';
        $_SERVER['SCRIPT_NAME'] = '/system/api/v1/index.php';
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'user_token' => 'good',
            'site' => array('name' => $this->siteName),
        );
        $result = $this->ops->createSite();
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('Invalid theme supplied for site creation', $result['__failed']['message']);
        $this->assertSame('clean-two', $result['__failed']['theme']);
    }

    // =========================================================================
    // cloneSite
    // =========================================================================

    public function testCloneSiteFailsWithInvalidToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad', 'site' => array('name' => $this->siteName));
        $result = $this->ops->cloneSite();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testCloneSiteFailsWhenUserCannotAccessSite(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = false;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));
        $result = $this->ops->cloneSite();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('Access denied to site', $result['__failed']['message']);
    }

    public function testCloneSiteHappyPathClonesDirectoryAndRewritesManifest(): void
    {
        $this->buildMinimalSiteFixture($this->siteName);
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));

        $result = $this->ops->cloneSite();

        $this->assertSame(200, $result['status']);
        $this->assertSame($this->cloneName(), $result['data']['name']);
        $this->assertSame('/_sites/' . $this->cloneName(), $result['data']['detail']);

        // Observable mutation: a real cloned directory exists under _sites/,
        // and the original source directory is preserved (clone copies, does
        // not move).
        $this->assertTrue(is_dir(HAXCMS_ROOT . '/_sites/' . $this->cloneName()));
        $this->assertTrue(is_dir(HAXCMS_ROOT . '/_sites/' . $this->siteName));

        // Independent source of truth: read the cloned site.json back from
        // disk and verify the manifest was rewritten to the clone name with a
        // fresh id (distinct from the original).
        $cloned = json_decode(file_get_contents($this->siteJsonPath($this->cloneName())));
        $this->assertSame($this->cloneName(), $cloned->metadata->site->name);
        $this->assertNotSame('orig-' . $this->siteName, $cloned->id);
    }

    // =========================================================================
    // archiveSite
    // =========================================================================

    public function testArchiveSiteFailsWithInvalidToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad', 'site' => array('name' => $this->siteName));
        $result = $this->ops->archiveSite();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testArchiveSiteFailsWhenUserCannotAccessSite(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = false;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));
        $result = $this->ops->archiveSite();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('Access denied to site', $result['__failed']['message']);
    }

    public function testArchiveSiteHappyPathMovesSiteDirToArchived(): void
    {
        $this->buildMinimalSiteFixture($this->siteName);
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));

        $result = $this->ops->archiveSite();

        $this->assertSame(200, $result['status']);
        $this->assertSame($this->siteName, $result['data']['name']);
        $this->assertSame($this->siteName, $result['data']['archivedName']);
        $this->assertSame('Site archived', $result['data']['detail']);

        // Observable mutation: the site directory was MOVED (renamed) out of
        // _sites/ into _archived/, carrying its site.json with it.
        $this->assertFalse(is_dir(HAXCMS_ROOT . '/_sites/' . $this->siteName));
        $this->assertTrue(is_dir(HAXCMS_ROOT . '/_archived/' . $this->siteName));
        $this->assertTrue(file_exists(HAXCMS_ROOT . '/_archived/' . $this->siteName . '/site.json'));
    }

    // _sites and _archived are volumes of their own in the Docker image, where
    // rename() refuses to take the folder across (lib/MoveFolder.php)
    public function testArchiveSiteWorksWhenTheArchiveIsOnAnotherFilesystem(): void
    {
        require_once __DIR__ . '/FaultInjectionFileWrapper.php';
        $this->buildMinimalSiteFixture($this->siteName);
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));
        $calls = 0;
        FaultInjectionFileWrapper::install(array(array(
            'op' => 'rename',
            'errno' => 'EXDEV',
            'match' => function () use (&$calls) {
                return $calls++ === 0;
            },
        )));
        try {
            $result = $this->ops->archiveSite();
        }
        finally {
            FaultInjectionFileWrapper::uninstall();
        }
        clearstatcache();
        $this->assertSame(200, $result['status'] ?? null, json_encode($result));
        $this->assertDirectoryDoesNotExist(HAXCMS_ROOT . '/_sites/' . $this->siteName);
        $this->assertFileExists(HAXCMS_ROOT . '/_archived/' . $this->siteName . '/site.json');
    }

    public function testASiteOnItsWayInOrOutIsNotListed(): void
    {
        $this->buildMinimalSiteFixture($this->siteName);
        $this->assertNotNull($this->ops->siteEntityRecord($this->siteName));
        $hidden = HAXCMS_ROOT . '/_sites/.moving-0123';
        mkdir($hidden);
        copy(HAXCMS_ROOT . '/_sites/' . $this->siteName . '/site.json', $hidden . '/site.json');
        try {
            $this->assertNull($this->ops->siteEntityRecord('.moving-0123'));
        }
        finally {
            unlink($hidden . '/site.json');
            rmdir($hidden);
        }
    }

    public function testArchiveSiteCollisionSuffixesArchiveName(): void
    {
        $this->buildMinimalSiteFixture($this->siteName);
        // Pre-seed an existing archived copy so the move must find a new slot.
        $existingArchive = HAXCMS_ROOT . '/_archived/' . $this->siteName;
        @mkdir($existingArchive, 0777, true);
        file_put_contents($existingArchive . '/marker.txt', 'pre-existing archive');

        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));

        $result = $this->ops->archiveSite();

        $this->assertSame(200, $result['status']);
        $this->assertSame($this->siteName, $result['data']['name']);
        $this->assertSame($this->siteName . '-1', $result['data']['archivedName']);
        $this->assertSame(
            'Site archived as ' . $this->siteName . '-1 because an archived copy already existed',
            $result['data']['detail']
        );

        // The live site moved to the suffixed slot; the pre-existing archive
        // is left untouched.
        $this->assertFalse(is_dir(HAXCMS_ROOT . '/_sites/' . $this->siteName));
        $this->assertTrue(is_dir(HAXCMS_ROOT . '/_archived/' . $this->siteName . '-1'));
        $this->assertTrue(file_exists(HAXCMS_ROOT . '/_archived/' . $this->siteName . '-1/site.json'));
        $this->assertSame('pre-existing archive', file_get_contents($existingArchive . '/marker.txt'));
    }

    public function testArchiveSiteFindsTheNextFreeSlotPastSeveralCopies(): void
    {
        $this->buildMinimalSiteFixture($this->siteName);
        foreach (array('', '-1') as $suffix) {
            @mkdir(HAXCMS_ROOT . '/_archived/' . $this->siteName . $suffix, 0777, true);
        }
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));

        $result = $this->ops->archiveSite();

        $this->assertSame(200, $result['status']);
        $this->assertSame($this->siteName . '-2', $result['data']['archivedName']);
        $this->assertTrue(is_dir(HAXCMS_ROOT . '/_archived/' . $this->siteName . '-2'));
    }

    // same status and message as haxcms-nodejs archiveSite.js, with no PHP
    // warning on the way (the site lookup answered false)
    public function testArchiveSiteOfASiteThatIsGoneIs500(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->haxcms->siteMissing = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));
        $warnings = array();
        set_error_handler(function ($errno, $errstr) use (&$warnings) {
            $warnings[] = $errstr;
            return true;
        });
        try {
            $result = $this->ops->archiveSite();
        } finally {
            restore_error_handler();
        }
        $this->assertSame(500, $result['__failed']['status']);
        $this->assertSame('Site does not exist', $result['__failed']['message']);
        $this->assertSame(array(), $warnings);
    }

    // =========================================================================
    // downloadSite
    // =========================================================================

    public function testDownloadSiteFailsWithInvalidToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad', 'site' => array('name' => $this->siteName));
        $result = $this->ops->downloadSite();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testDownloadSiteFailsWhenUserCannotAccessSite(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = false;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));
        $result = $this->ops->downloadSite();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('Access denied to site', $result['__failed']['message']);
    }

    public function testDownloadSiteHappyPathWritesZip(): void
    {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('ZipArchive extension not available');
        }
        $siteDir = $this->buildMinimalSiteFixture($this->siteName);
        file_put_contents($siteDir . '/index.html', '<html><body>hello</body></html>');
        @mkdir(HAXCMS_ROOT . '/_published', 0777, true);

        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));

        $result = $this->ops->downloadSite();

        $this->assertSame(200, $result['status']);
        // Security (SEC-EXPORT): the stored archive is <site>-<32 hex>.zip,
        // not the guessable <site>.zip, and the link points at it. The
        // download filename (name) stays <site>.zip, same as haxcms-nodejs.
        $this->assertMatchesRegularExpression(
            '/^' . preg_quote($this->siteName, '/') . '-[0-9a-f]{32}\\.zip$/',
            basename($result['data']['link'])
        );
        $this->assertStringContainsString('_published/', $result['data']['link']);
        $this->assertSame($this->siteName . '.zip', $result['data']['name']);
        $this->assertFileDoesNotExist(HAXCMS_ROOT . '/_published/' . $this->siteName . '.zip');
        // Observable mutation: a real zip archive was written to the
        // published directory and is non-empty.
        $zipPath = HAXCMS_ROOT . '/_published/' . basename($result['data']['link']);
        $this->assertTrue(file_exists($zipPath));
        $this->assertGreaterThan(0, filesize($zipPath));
    }

    public function testDownloadSiteUsesFreshRandomNameEachCall(): void
    {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('ZipArchive extension not available');
        }
        $this->buildMinimalSiteFixture($this->siteName);
        @mkdir(HAXCMS_ROOT . '/_published', 0777, true);
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));

        $first = $this->ops->downloadSite();
        $second = $this->ops->downloadSite();
        $this->assertNotSame(basename($first['data']['link']), basename($second['data']['link']));
        // a fresh (not yet stale) export is left in place by the sweep
        $this->assertFileExists(HAXCMS_ROOT . '/_published/' . basename($first['data']['link']));
    }

    public function testDownloadSiteZipLeavesGitHistoryOut(): void
    {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('ZipArchive extension not available');
        }
        $siteDir = $this->buildMinimalSiteFixture($this->siteName);
        @mkdir($siteDir . '/.git/objects', 0777, true);
        file_put_contents($siteDir . '/.git/HEAD', 'ref: refs/heads/master');
        file_put_contents($siteDir . '/.git/objects/x', 'blob');
        @mkdir(HAXCMS_ROOT . '/_published', 0777, true);
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));

        $result = $this->ops->downloadSite();
        $this->assertSame(200, $result['status']);
        $zip = new ZipArchive();
        $this->assertTrue($zip->open(HAXCMS_ROOT . '/_published/' . basename($result['data']['link'])) === true);
        $names = array();
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }
        $zip->close();
        $this->assertSame(array('site.json'), $names);
    }

    public function testDownloadSiteSweepsStaleZipsOnly(): void
    {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('ZipArchive extension not available');
        }
        $this->buildMinimalSiteFixture($this->siteName);
        $published = HAXCMS_ROOT . '/_published';
        @mkdir($published, 0777, true);
        // legacy guessable export from before random names, long stale
        $stale = $published . '/' . $this->siteName . '.zip';
        file_put_contents($stale, 'old');
        touch($stale, time() - 3600);
        // another stale random-named export
        $staleRandom = $published . '/other-' . str_repeat('a', 32) . '.zip';
        file_put_contents($staleRandom, 'old');
        touch($staleRandom, time() - 3600);
        // fresh export, and a non-zip file the sweep must never touch
        $fresh = $published . '/fresh-' . str_repeat('b', 32) . '.zip';
        file_put_contents($fresh, 'new');
        $other = $published . '/.htaccess';
        file_put_contents($other, 'Options -Indexes');
        touch($other, time() - 86400);

        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));
        $result = $this->ops->downloadSite();
        $this->assertSame(200, $result['status']);

        $this->assertFileDoesNotExist($stale);
        $this->assertFileDoesNotExist($staleRandom);
        $this->assertFileExists($fresh);
        $this->assertFileExists($other);
        $this->assertFileExists($published . '/' . basename($result['data']['link']));
    }

    public function testDownloadSiteZipLeavesSymlinksOut(): void
    {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('ZipArchive extension not available');
        }
        $siteDir = $this->buildMinimalSiteFixture($this->siteName);
        file_put_contents($siteDir . '/index.html', '<html><body>hello</body></html>');
        @mkdir($siteDir . '/assets', 0777, true);
        file_put_contents($siteDir . '/assets/logo.svg', '<svg/>');
        @mkdir(HAXCMS_ROOT . '/_published', 0777, true);
        // multi-site layout: shared assets live above the site directory and a
        // scaffolded site links to them (HAXCMS::createSite)
        @mkdir(HAXCMS_ROOT . '/build/es6', 0777, true);
        file_put_contents(HAXCMS_ROOT . '/build/es6/x.js', 'x');
        file_put_contents(HAXCMS_ROOT . '/wc-registry.json', '{}');
        symlink('../../build', $siteDir . '/build');
        symlink('../../dist', $siteDir . '/dist');
        symlink('../../wc-registry.json', $siteDir . '/wc-registry.json');
        // a link to a file whose real path is longer than the site's own path
        // (the relative name in the zip is cut from that real path)
        @mkdir(HAXCMS_ROOT . '/shared-assets-with-a-long-directory-name/babel', 0777, true);
        file_put_contents(HAXCMS_ROOT . '/shared-assets-with-a-long-directory-name/babel/babel-top.js', 'bt');
        symlink(
            HAXCMS_ROOT . '/shared-assets-with-a-long-directory-name/babel/babel-top.js',
            $siteDir . '/assets/babel-top.js'
        );
        // and one whose target sits outside this layout, so it dangles
        symlink('../../../babel/babel-bottom.js', $siteDir . '/assets/babel-bottom.js');

        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));

        try {
            $result = $this->ops->downloadSite();
            $this->assertSame(200, $result['status']);
            $zip = new ZipArchive();
            $this->assertTrue(
                $zip->open(HAXCMS_ROOT . '/_published/' . basename($result['data']['link'])) === true
            );
            $names = array();
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $names[] = $zip->getNameIndex($i);
            }
            $zip->close();
            sort($names);
            // only the real files, under their real names: a linked file used
            // to be added from its resolved path, which gave it a mangled name
            $this->assertSame(array('assets/logo.svg', 'index.html', 'site.json'), $names);
        } finally {
            // these sit outside _sites, so tearDown does not remove them
            @unlink(HAXCMS_ROOT . '/wc-registry.json');
            $this->rrmdir(HAXCMS_ROOT . '/build');
            $this->rrmdir(HAXCMS_ROOT . '/shared-assets-with-a-long-directory-name');
        }
    }

    // =========================================================================
    // downloadSiteSkeleton
    // =========================================================================

    public function testDownloadSiteSkeletonFailsWithInvalidToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad', 'site' => array('name' => $this->siteName));
        $result = $this->ops->downloadSiteSkeleton();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testDownloadSiteSkeletonFailsWithMissingSiteName(): void
    {
        // This route validates site.name presence/format (400) BEFORE the IDOR
        // gate, a stricter pre-check than cloneSite/archiveSite/downloadSite.
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('user_token' => 'good');
        $result = $this->ops->downloadSiteSkeleton();
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('invalid site name', $result['__failed']['message']);
    }

    public function testDownloadSiteSkeletonFailsWhenUserCannotAccessSite(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = false;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));
        $result = $this->ops->downloadSiteSkeleton();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('Access denied to site', $result['__failed']['message']);
    }

    public function testDownloadSiteSkeletonFailsWhenSiteNotFound(): void
    {
        // loadSite returning false (no manifest) -> 404 'Site does not exist'.
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->haxcms->siteMissing = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));
        $result = $this->ops->downloadSiteSkeleton();
        $this->assertSame(404, $result['__failed']['status']);
        $this->assertSame('Site does not exist', $result['__failed']['message']);
    }

    public function testDownloadSiteSkeletonHappyPathReturnsSkeleton(): void
    {
        $this->buildMinimalSiteFixture($this->siteName);
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));

        $result = $this->ops->downloadSiteSkeleton();

        $this->assertSame(200, $result['status']);
        $this->assertIsArray($result['data']['skeleton']);
        $this->assertSame($this->siteName . '.json', $result['data']['filename']);
        // The skeleton's machineName is derived from the site's manifest
        // metadata.site.name (normalized), an independent structural property.
        $this->assertSame($this->siteName, $result['data']['skeleton']['meta']['machineName']);
        // build.type tags the payload as a skeleton; build.structure is
        // 'from-skeleton' so the payload can round-trip through the
        // from-skeleton creation path on re-import.
        $this->assertSame('skeleton', $result['data']['skeleton']['build']['type']);
        $this->assertSame('from-skeleton', $result['data']['skeleton']['build']['structure']);
    }

    // =========================================================================
    // saveSiteAsTemplate
    // =========================================================================

    public function testSaveSiteAsTemplateFailsWithInvalidToken(): void
    {
        $this->haxcms->validRequestToken = false;
        $this->ops->params = array('user_token' => 'bad', 'site' => array('name' => $this->siteName));
        $result = $this->ops->saveSiteAsTemplate();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('invalid request token', $result['__failed']['message']);
    }

    public function testSaveSiteAsTemplateFailsWithMissingSiteName(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array('user_token' => 'good');
        $result = $this->ops->saveSiteAsTemplate();
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('invalid site name', $result['__failed']['message']);
    }

    public function testSaveSiteAsTemplateFailsWhenUserCannotAccessSite(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = false;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));
        $result = $this->ops->saveSiteAsTemplate();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('Access denied to site', $result['__failed']['message']);
    }

    public function testSaveSiteAsTemplateFailsWhenSiteNotFound(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->haxcms->siteMissing = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));
        $result = $this->ops->saveSiteAsTemplate();
        $this->assertSame(404, $result['__failed']['status']);
        $this->assertSame('Site does not exist', $result['__failed']['message']);
    }

    public function testSaveSiteAsTemplateHappyPathWritesSkeletonJson(): void
    {
        $this->buildMinimalSiteFixture($this->siteName);
        $this->haxcms->validRequestToken = true;
        $this->haxcms->canAccessSite = true;
        $this->ops->params = array('user_token' => 'good', 'site' => array('name' => $this->siteName));

        $result = $this->ops->saveSiteAsTemplate();

        $this->assertSame(200, $result['status']);
        $this->assertTrue($result['data']['saved']);
        $this->assertSame($this->siteName, $result['data']['name']);
        $this->assertSame($this->siteName . '.json', $result['data']['filename']);
        // no field carries a path on the server
        $this->assertArrayNotHasKey('path', $result['data']);
        $this->assertStringNotContainsString($this->configDir, json_encode($result, JSON_UNESCAPED_SLASHES));
        $this->assertSame(
            '/system/api/v1/skeletons/' . rawurlencode($this->siteName),
            $result['data']['link']
        );

        // Observable mutation: a real skeleton json file was written under
        // configDirectory/user/skeletons/. Independent read-back verifies the
        // persisted machineName.
        $targetPath = $this->configDir . '/user/skeletons/' . $this->siteName . '.json';
        $this->assertTrue(file_exists($targetPath));
        $written = json_decode(file_get_contents($targetPath), true);
        $this->assertIsArray($written);
        $this->assertSame($this->siteName, $written['meta']['machineName']);
    }
}

/**
 * HAXCMS collaborator mock subclass that returns a REAL HAXCMSSite (test
 * subclass) from loadSite, loaded from the temp sites tree under HAXCMS_ROOT.
 * Adds generateMachineName (needed by normalizeTemplateMachineName /
 * buildSiteTemplateSkeleton) and an outlineSchema + the published/system
 * request base properties the parent mock does not declare.
 */
class OperationsLifecycleTestHaxcms extends OperationsTestHaxcms
{
    public $publishedDirectory = '_published';
    public $systemRequestBase = 'system/api';
    public $outlineSchema;
    public $siteMissing = false;
    public $lastSite = null;

    public function __construct()
    {
        parent::__construct();
        $this->outlineSchema = new JSONOutlineSchema();
    }

    public function generateMachineName($name)
    {
        // Mirrors HAXCMS::generateMachineName exactly so machineName-derived
        // assertions reflect the real production normalization contract.
        $name = str_replace(chr(0), '', (string) $name);
        $name = urldecode($name);
        $name = preg_replace('/\.{2,}/', '', $name);
        $name = preg_replace('/[\\\\\/]/', '', $name);
        $name = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $name);
        $name = preg_replace('/[-_]{2,}/', '-', $name);
        $name = trim($name, '-_');
        $name = strtolower($name);
        if (empty($name)) {
            $name = 'default';
        }
        return $name;
    }

    public function loadSite($name, $create = false, $domain = null, $build = null)
    {
        if ($this->siteMissing) {
            return false;
        }
        $tmpname = $this->cleanTitle(urldecode((string) $name), false);
        $siteDir = HAXCMS_ROOT . '/' . $this->sitesDirectory . '/' . $tmpname;
        if ($create && !is_dir($siteDir)) {
            @mkdir($siteDir . '/pages', 0777, true);
            $manifest = (object)array(
                'id' => $this->generateUUID(),
                'title' => (string) $name,
                'author' => '',
                'description' => '',
                'license' => 'by-sa',
                'metadata' => (object)array('site' => (object)array('name' => $tmpname)),
                'items' => array(),
            );
            file_put_contents($siteDir . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
        }
        $site = new OperationsLifecycleTestSite();
        $site->load(
            HAXCMS_ROOT . '/' . $this->sitesDirectory,
            $this->basePath . $this->sitesDirectory . '/',
            $tmpname
        );
        $this->lastSite = $site;
        return $site;
    }
}

/**
 * HAXCMSSite test subclass that no-ops the git/twig collaborators while
 * keeping the real manifest load + JSONOutlineSchema::save. This lets the
 * lifecycle route mutation+persistence logic run for real against a temp
 * fixture without a git binary or twig template tree.
 */
class OperationsLifecycleTestSite extends HAXCMSSite
{
    public $gitCommits = array();
    public $rebuiltManagedFiles = false;
    public $updatedAlternateFormats = false;

    public function gitCommit($msg = 'Committed changes')
    {
        $this->gitCommits[] = $msg;
        return true;
    }

    public function rebuildManagedFiles($templates = array())
    {
        $this->rebuiltManagedFiles = true;
        return null;
    }

    public function updateAlternateFormats($format = null)
    {
        $this->updatedAlternateFormats = true;
        return null;
    }
}
