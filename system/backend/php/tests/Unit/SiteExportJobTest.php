<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SiteRoutesTestHelpers.php';
include_once __DIR__ . '/../../lib/HAXCMSJobKinds.php';

/**
 * A HAXCMS stand-in with what the export route and the site-export job read:
 * where jobs live, the published directory and loadSite.
 */
class SiteExportJobFakeHaxcms
{
    public $systemRequestBase = 'system/api';
    public $configDirectory = '';
    public $publishedDirectory = '_published';
    public $basePath = '/';
    public $sites = array();

    public function loadSite($name)
    {
        return isset($this->sites[$name]) ? $this->sites[$name] : null;
    }

    public function getActiveUserName()
    {
        return '';
    }
}

/**
 * Site export (pdf, docx, epub) as a job (haxtheweb/issues#3460, step 3).
 * Parity: haxcms-nodejs test/unit/site-export-job.test.cjs.
 * PHPUnit runs without PHP-FPM, so a job runs inside the request that
 * started it and the start answer already holds the finished job.
 */
class SiteExportJobTest extends TestCase
{
    private $haxcms;
    private $configDir;
    private $originalErrorLog = '';

    protected function setUp(): void
    {
        $_GET = array();
        $this->configDir = sys_get_temp_dir() . '/haxcms-export-job-' . bin2hex(random_bytes(6));
        @mkdir($this->configDir, 0777, true);
        @mkdir(HAXCMS_ROOT . '/_published', 0777, true);
        $this->haxcms = new SiteExportJobFakeHaxcms();
        $this->haxcms->configDirectory = $this->configDir;
        $this->haxcms->sites['testsite'] = $this->buildSite();
        $GLOBALS['HAXCMS'] = $this->haxcms;
        $this->originalErrorLog = (string) ini_get('error_log');
        ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['HAXCMS']);
        $_GET = array();
        ini_set('error_log', $this->originalErrorLog);
        $this->removeTree($this->configDir);
    }

    private function removeTree($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) && !is_link($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function buildSite(): SiteRoutesFakeSite
    {
        $site = new SiteRoutesFakeSite();
        $site->manifest->title = 'Demo Course';
        $site->manifest->items = array(
            makeSiteRouteItem('a', 'page-a', 'Page A', '', 1),
            makeSiteRouteItem('b', 'page-b', 'Page B', '', 2),
            makeSiteRouteItem('c', 'page-c', 'Page C', '', 3),
        );
        $site->pageContentMap = array(
            'a' => '<p>Page A content</p>',
            'b' => '<p>Page B content</p>',
            'c' => '<p>Page C content</p>',
        );
        return $site;
    }

    private function export($format, $query = array(), $authenticated = true)
    {
        $_GET = $query;
        $context = makeSiteRouteContext(
            $this->haxcms->sites['testsite'],
            array('format' => $format),
            'v1/site/export/' . $format,
            '/x/api',
            $authenticated
        );
        return invokeSiteRouteHandler('exports.php', $context);
    }

    private function runKind(array $input, array &$steps)
    {
        $kinds = new ReflectionProperty('HAXCMSJobs', 'kinds');
        $all = $kinds->getValue();
        $kind = $all['site-export'];
        $ctx = new class ($steps) {
            public $owner = 'ada';
            private $steps;
            public function __construct(array &$steps)
            {
                $this->steps = &$steps;
            }
            public function step($name, $progress = null)
            {
                $this->steps[] = is_array($progress)
                    ? $name . ' ' . $progress['done'] . '/' . ($progress['total'] === null ? 'null' : $progress['total'])
                    : $name;
            }
        };
        return array(call_user_func($kind['run'], $input, $ctx), $kind);
    }

    public function testWithoutJobTheAnswerIsTheFileAsBefore(): void
    {
        $result = $this->export('epub');
        $this->assertNull($result['data'], 'the file, not JSON');
        $this->assertSame('PK', substr($result['raw'], 0, 2));
    }

    public function testAnEpubJobRunsToDoneWithTheFile(): void
    {
        $result = $this->export('epub', array('job' => 'true'));
        $this->assertSame(200, $result['data']['status'], $result['raw']);
        $job = $result['data']['data']['job'];
        $this->assertSame('site-export', $job['kind']);
        $this->assertMatchesRegularExpression('/^job-[0-9a-f]{20}$/', $job['id']);
        $this->assertSame(array('collect', 'pages', 'convert', 'save'), $job['steps']);
        $this->assertArrayNotHasKey('input', $job, 'the client never sees the input');
        $this->assertSame('done', $job['state'], json_encode($job));
        $this->assertSame('save', $job['step']);
        $this->assertSame('epub', $job['result']['format']);
        $this->assertSame('testsite.epub', $job['result']['name']);
        $this->assertMatchesRegularExpression('/_published\/testsite-[0-9a-f]{32}\.epub$/', $job['result']['link']);
        $file = HAXCMSJobKinds::archivePathFromLink($job['result']['link']);
        $this->assertFileExists($file);
        $this->assertSame('PK', substr(file_get_contents($file), 0, 2), 'an epub container');
        @unlink($file);

        // only the person who started it can read it
        $jobs = HAXCMSJobs::forHAXCMS($this->haxcms);
        $this->assertSame('done', $jobs->get($job['id'], 'test-user')['job']['state']);
        try {
            $jobs->get($job['id'], 'bob');
            $this->fail('another person read the job');
        } catch (HAXCMSJobsException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    public function testProgressCountsEveryPageBeforeConvert(): void
    {
        $steps = array();
        list($result, $kind) = $this->runKind(array('siteName' => 'testsite', 'format' => 'epub'), $steps);
        $this->assertSame(array(
            'collect',
            'pages 0/null',
            'pages 1/3',
            'pages 2/3',
            'pages 3/3',
            'convert',
            'save',
        ), $steps);
        $this->assertSame('testsite.epub', $result['name']);
        $file = HAXCMSJobKinds::archivePathFromLink($result['link']);
        $this->assertFileExists($file);
        call_user_func($kind['cleanup'], array('result' => $result));
        $this->assertFileDoesNotExist($file, 'cleanup removes the file');
    }

    public function testAnonymousCallersStillGet401JobOrNot(): void
    {
        $result = $this->export('pdf', array('job' => 'true'), false);
        $this->assertSame(401, $result['data']['status']);
    }

    public function testAnUnknownFormatOrASiteThatIsGoneFailsForPeople(): void
    {
        $jobs = HAXCMSJobs::forHAXCMS($this->haxcms);
        $a = $jobs->start('site-export', array('siteName' => 'testsite', 'format' => 'rtf'), 'ada');
        HAXCMSJobs::runLater($jobs, $a['next']);
        // with the code and params every language's text is found by
        $unknown = $jobs->get($a['job']['id'], 'ada')['job'];
        $this->assertSame('Unsupported export format "rtf"', $unknown['error']);
        $this->assertSame('EXPORT_FORMAT_UNSUPPORTED', $unknown['errorCode']);
        $this->assertEquals((object) array('format' => 'rtf'), $unknown['errorParams']);
        $b = $jobs->start('site-export', array('siteName' => 'gone', 'format' => 'pdf'), 'ada');
        HAXCMSJobs::runLater($jobs, $b['next']);
        $this->assertSame('This site could not be found.', $jobs->get($b['job']['id'], 'ada')['job']['error']);
    }

    public function testAPublishedExportNameIsSweptAndTurnedIntoAPath(): void
    {
        $this->assertNotNull(HAXCMSJobKinds::archivePathFromLink('_published/x-0123456789abcdef0123456789abcdef.pdf'));
        $this->assertNull(HAXCMSJobKinds::archivePathFromLink('_published/x-0123456789abcdef0123456789abcdef.php'));
        $dir = HAXCMS_ROOT . '/_published';
        $old = $dir . '/sweep-0123456789abcdef0123456789abcdef.docx';
        $keep = $dir . '/notes.docx';
        file_put_contents($old, 'x');
        file_put_contents($keep, 'x');
        touch($old, time() - 3600);
        touch($keep, time() - 3600);
        SiteExport::sweepStale($dir, 900);
        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($keep, 'anything not named like an export stays');
        @unlink($keep);
    }
}
