<?php
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/SiteAddress.php';

/**
 * Changing a site's address (haxtheweb/issues#3548): lib/SiteAddress.php and
 * GET / POST v1/sites/:siteName/rename. Runs the real HAXCMS and HAXCMSSite
 * against real sites. Mirrors haxcms-nodejs test/unit/site-rename.test.cjs;
 * both read fixtures/site-rename-vectors.json.
 */
class SiteRenameTest extends TestCase
{
    private $saved = array();
    private $savedServer = array();
    private $haxcms;
    private $sites;

    protected function setUp(): void
    {
        foreach (array('HAXCMS', 'fileSystem') as $key) {
            $this->saved[$key] = isset($GLOBALS[$key]) ? $GLOBALS[$key] : null;
        }
        $this->savedServer = $_SERVER;
        $suffix = bin2hex(random_bytes(5));
        $GLOBALS['fileSystem'] = new \Symfony\Component\Filesystem\Filesystem();
        $GLOBALS['HAXCMS'] = $this->haxcms = new SiteRenameTestHaxcms();
        $this->haxcms->basePath = '/';
        $this->haxcms->sitesDirectory = '_sites_' . $suffix;
        $this->haxcms->configDirectory = HAXCMS_ROOT . '/_config_' . $suffix;
        $this->haxcms->config = (object) array('themes' => new stdClass());
        $this->haxcms->privateKey = 'pk';
        $this->haxcms->refreshPrivateKey = 'rpk';
        $this->haxcms->salt = 's';
        $this->sites = HAXCMS_ROOT . '/' . $this->haxcms->sitesDirectory;
        mkdir($this->sites);
        mkdir($this->haxcms->configDirectory);
        SiteRenameTestSite::$failAt = '';
    }

    protected function tearDown(): void
    {
        $GLOBALS['fileSystem']->remove(array($this->sites, $this->haxcms->configDirectory, HAXCMS_ROOT . '/site.json'));
        foreach ($this->saved as $key => $value) {
            if ($value === null) {
                unset($GLOBALS[$key]);
            } else {
                $GLOBALS[$key] = $value;
            }
        }
        $_SERVER = $this->savedServer;
        $_GET = array();
    }

    private static function vectors()
    {
        return json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/site-rename-vectors.json'), true);
    }

    private function invoke($method, $siteName, $body = array())
    {
        $context = new stdClass();
        $context->method = $method;
        $context->params = array('siteName' => $siteName);
        $context->body = $body;
        $context->apiBasePath = '/system/api';
        $context->routeSuffix = 'v1/sites/' . $siteName . '/rename';
        $handler = include dirname(__DIR__, 2) . '/lib/systemRoutes/v1/renameSite.php';
        ob_start();
        $handler($context);
        return json_decode(ob_get_clean(), true);
    }

    private function post($siteName, $body)
    {
        return $this->invoke('POST', $siteName, $body);
    }

    private function check($siteName, $newName)
    {
        $_GET = array('newName' => $newName);
        return $this->invoke('GET', $siteName);
    }

    // a site whose page, upload index and custom code all hold the old address
    private function makeSite($name)
    {
        $site = $this->haxcms->loadSite($name, true);
        $this->assertNotFalse($site);
        $site = $this->haxcms->loadSite($name);
        $dir = $this->sites . '/' . $name;
        $page = $site->manifest->items[0]->location;
        $folder = $this->haxcms->sitesDirectory;
        file_put_contents($dir . '/' . $page, '<p><a href="/' . $folder . '/' . $name . '/about">About</a></p>');
        file_put_contents($dir . '/files/a.png', 'png');
        file_put_contents($dir . '/files/files.json', json_encode(array(
            'site' => $name,
            'data' => array('files' => array(array(
                'uuid' => '11111111-1111-4111-8111-111111111111',
                'path' => 'files/a.png',
                'fullUrl' => '/' . $folder . '/' . $name . '/files/a.png',
                'url' => 'files/a.png',
            ))),
        )));
        @mkdir($dir . '/custom/src', 0777, true);
        file_put_contents($dir . '/custom/src/mine.js', '// ' . $name);
        $site->gitCommit('Test content');
        return $dir;
    }

    // every file and its contents, links and .git left out
    private function contents($dir, $prefix = '')
    {
        $out = array();
        foreach (scandir($dir) as $entry) {
            $path = $dir . '/' . $entry;
            if ($entry === '.' || $entry === '..' || $entry === '.git' || is_link($path)) {
                continue;
            }
            if (is_dir($path)) {
                $out += $this->contents($path, $prefix . $entry . '/');
            } else {
                $out[$prefix . $entry] = file_get_contents($path);
            }
        }
        ksort($out);
        return $out;
    }

    private function git($dir, $args)
    {
        return trim((string) shell_exec('git -C ' . escapeshellarg($dir) . ' ' . $args . ' 2>&1'));
    }

    private function readJson($path)
    {
        return json_decode(file_get_contents($path), true);
    }

    private function names()
    {
        return array_values(array_diff(scandir($this->sites), array('.', '..')));
    }

    public function testNamesAreCleanedAndCheckedTheWayNodeDoesIt(): void
    {
        mkdir($this->sites . '/old-course');
        mkdir($this->sites . '/other-site');
        foreach (self::vectors()['names'] as $v) {
            $name = SiteAddress::cleanSiteName($this->haxcms, $v['typed']);
            $this->assertSame($v['name'], $name, json_encode($v['typed']));
            $this->assertSame($v['problem'], SiteAddress::nameProblem($this->sites, 'old-course', $name), json_encode($v['typed']));
            if ($name !== '') {
                // always a name loadSite finds again
                $this->assertSame($name, $this->haxcms->cleanTitle($name, false));
            }
        }
        $this->assertSame('too-long', SiteAddress::nameProblem($this->sites, 'old-course', str_repeat('a', 101)));
        $this->assertSame('', SiteAddress::cleanSiteName($this->haxcms, array('a')));
        symlink('/nowhere-at-all', $this->sites . '/dangling');
        $this->assertSame('taken', SiteAddress::nameProblem($this->sites, 'old-course', 'dangling'));
    }

    public function testOnByDefaultOffOnManagedAndSingleSiteServers(): void
    {
        $this->assertTrue(SiteAddress::isRenameEnabled($this->haxcms));
        $this->assertTrue($this->haxcms->appJWTConnectionSettings('')->siteRename);
        $this->haxcms->config->deploymentProfile = 'haxiam-managed';
        $this->assertFalse(SiteAddress::isRenameEnabled($this->haxcms));
        $this->assertFalse(isset($this->haxcms->appJWTConnectionSettings('')->siteRename));
        $this->haxcms->config->deploymentProfile = 'single-site';
        $this->haxcms->config->iam = true;
        $this->assertFalse(SiteAddress::isRenameEnabled($this->haxcms));
        $this->haxcms->config->siteRename = true;
        $this->assertTrue(SiteAddress::isRenameEnabled($this->haxcms));
        $this->haxcms->config->iam = false;
        $this->haxcms->config->siteRename = false;
        $this->assertFalse(SiteAddress::isRenameEnabled($this->haxcms));
        $this->haxcms->config->siteRename = true;
        file_put_contents(HAXCMS_ROOT . '/site.json', '{}');
        $this->assertFalse(SiteAddress::isRenameEnabled($this->haxcms));
    }

    public function testAServerWithItOffRefusesBothRoutes(): void
    {
        $this->makeSite('old-course');
        $this->haxcms->config->siteRename = false;
        foreach (array($this->post('old-course', array('newName' => 'new-course')), $this->check('old-course', 'new-course')) as $answer) {
            $this->assertSame(403, $answer['status']);
            $this->assertSame('disabled', $answer['data']['problem']);
            // coded, so the workbench does not take it for an expired sign-in
            $this->assertSame('SITE_ADDRESS_DISABLED', $answer['data']['code']);
        }
        $this->assertSame(array('old-course'), $this->names());
    }

    public function testASiteThatIsNotTheUsersIsRefused(): void
    {
        $this->makeSite('old-course');
        $this->assertSame(403, $this->post('nope', array('newName' => 'a'))['status']);
        $this->haxcms->denyAccess = true;
        $this->assertSame(403, $this->post('old-course', array('newName' => 'new-course'))['status']);
        $this->assertSame(array('old-course'), $this->names());
    }

    public function testASharedSiteCannotBeRenamed(): void
    {
        $dir = $this->makeSite('old-course');
        $owner = $this->haxcms->configDirectory . '/owner-folder';
        rename($dir, $owner);
        symlink($owner, $dir);
        $this->assertSame('not-owner', $this->check('old-course', 'new-course')['data']['problem']);
        $answer = $this->post('old-course', array('newName' => 'new-course'));
        $this->assertSame(403, $answer['status']);
        $this->assertSame('not-owner', $answer['data']['problem']);
        $this->assertTrue(is_link($dir));
        $this->assertDirectoryExists($owner);
    }

    public function testMovesTheSiteAndOnlyWhatHoldsItsAddressChanges(): void
    {
        $dir = $this->makeSite('old-course');
        $folder = $this->haxcms->sitesDirectory;
        $before = $this->contents($dir);
        $beforeSite = $this->readJson($dir . '/site.json');
        $head = $this->git($dir, 'rev-parse HEAD');
        $mode = fileperms($dir . '/site.json');
        $answer = $this->post('old-course', array('newName' => 'New Course', 'site' => array('name' => 'other')));
        $this->assertSame(200, $answer['status'], json_encode($answer));
        $this->assertSame('new-course', $answer['data']['name']);
        $this->assertSame('old-course', $answer['data']['previousName']);
        $this->assertSame('/' . $folder . '/new-course/', $answer['data']['location']);
        $this->assertTrue($answer['data']['redirect']);

        $now = $this->sites . '/new-course';
        $this->assertSame(array('new-course'), $this->names());
        $site = $this->readJson($now . '/site.json');
        $this->assertSame('new-course', $site['metadata']['site']['name']);
        $site['metadata']['site']['name'] = 'old-course';
        $this->assertSame($beforeSite, $site, 'nothing else in site.json changed');
        clearstatcache();
        $this->assertSame($mode, fileperms($now . '/site.json'));

        $manifest = $this->readJson($now . '/manifest.json');
        $this->assertSame('new-course', $manifest['short_name']);
        foreach (array('id', 'scope', 'start_url') as $key) {
            $this->assertSame('/' . $folder . '/new-course/', $manifest[$key], $key);
        }
        foreach (array('sitemap.xml', 'rss.xml', 'atom.xml', 'llms.txt', 'service-worker.js', 'index.html') as $file) {
            // the feeds quote the page, which keeps its own links
            $this->assertDoesNotMatchRegularExpression('#old-course/(?!about)#', file_get_contents($now . '/' . $file), $file);
        }
        $this->assertStringContainsString('new-course/', file_get_contents($now . '/sitemap.xml'));

        $after = $this->contents($now);
        $this->assertSame(array_keys($before), array_keys($after));
        $page = $site['items'][0]['location'];
        $this->assertSame($before[$page], $after[$page], 'page content is never rewritten');
        $this->assertSame('// old-course', $after['custom/src/mine.js']);
        $upload = $this->readJson($now . '/files/files.json');
        $this->assertSame('new-course', $upload['site']);
        $this->assertSame('/' . $folder . '/new-course/files/a.png', $upload['data']['files'][0]['fullUrl']);
        $this->assertSame('11111111-1111-4111-8111-111111111111', $upload['data']['files'][0]['uuid']);

        $this->assertSame($head, $this->git($now, 'rev-parse HEAD~1'), 'history is kept');
        $this->assertMatchesRegularExpression(
            '/renameSite.*Site address changed from old-course to new-course/',
            $this->git($now, 'log -1 --format=%s')
        );

        // it loads and saves at the new address
        $loaded = $this->haxcms->loadSite('new-course');
        $loaded->manifest->title = 'Edited';
        $loaded->manifest->save();
        $this->assertSame('Edited', $this->readJson($now . '/site.json')['title']);
        $this->assertFalse($this->haxcms->loadSite('old-course'));
    }

    public function testASiteWithItsOwnDomainKeepsServingFromTheRoot(): void
    {
        $dir = $this->makeSite('old-course');
        $site = $this->haxcms->loadSite('old-course');
        $site->manifest->metadata->site->domain = 'https://course.example.edu';
        $site->manifest->save();
        $this->git($dir, 'remote add origin https://me:secret@git.example/x.git');
        $notices = $this->check('old-course', 'new-course')['data']['notices'];
        $this->assertSame(array(
            array('type' => 'domain', 'value' => 'https://course.example.edu'),
            array('type' => 'gitRemote', 'value' => 'https://git.example/x.git'),
        ), $notices);
        $answer = $this->post('old-course', array('newName' => 'new-course'));
        $this->assertSame(200, $answer['status'], json_encode($answer));
        $this->assertSame($notices, $answer['data']['notices']);
        $this->assertSame('/', $this->readJson($this->sites . '/new-course/manifest.json')['scope']);
        // told, not changed
        $this->assertStringContainsString('git.example', $this->git($this->sites . '/new-course', 'remote get-url origin'));
    }

    public function testPrivateDataFollowsTheSiteEvenOnceTheOldNameIsReused(): void
    {
        $dir = $this->makeSite('old-course');
        $id = (string) $this->haxcms->loadSite('old-course')->manifest->id;
        $context = array('systemDirectory' => $this->haxcms->configDirectory);
        StorageResolver::claimSiteData(array('siteDirectory' => $dir, 'id' => $id), $context);
        $this->assertSame(200, $this->post('old-course', array('newName' => 'new-course'))['status']);
        $this->makeSite('old-course');
        $context['site'] = array('siteDirectory' => $this->sites . '/new-course', 'id' => $id);
        $this->assertStringContainsString($id, StorageResolver::resolve('siteData', $context)['directory']);
    }

    public function testRefusalsLeaveTheSiteAlone(): void
    {
        $dir = $this->makeSite('old-course');
        mkdir($this->sites . '/empty-folder');
        $before = $this->contents($dir);
        foreach (array(
            array(array('newName' => ''), 400, 'invalid'),
            array(array(), 400, 'invalid'),
            array(array('newName' => array('x')), 400, 'invalid'),
            array(array('newName' => 'files'), 400, 'reserved'),
            array(array('newName' => 'old-course'), 400, 'same'),
            array(array('newName' => 'empty-folder'), 409, 'taken'),
        ) as list($body, $status, $problem)) {
            $answer = $this->post('old-course', $body);
            $this->assertSame($status, $answer['status'], json_encode($body));
            $this->assertSame($problem, $answer['data']['problem']);
            $this->assertNotSame('', $answer['data']['message']);
        }
        $this->assertSame($before, $this->contents($dir));
        $this->assertSame(array('empty-folder', 'old-course'), $this->names());
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failures')]
    public function testAFailurePutsEverythingBack($step): void
    {
        $dir = $this->makeSite('old-course');
        $before = $this->contents($dir);
        if ($step === 'redirects') {
            // a folder where the redirect file goes
            mkdir($this->haxcms->configDirectory . '/settings/siteRedirects.json/x', 0777, true);
        } else {
            SiteRenameTestSite::$failAt = $step;
        }
        $answer = $this->post('old-course', array('newName' => 'new-course'));
        SiteRenameTestSite::$failAt = '';
        $this->assertSame(500, $answer['status']);
        $this->assertSame('failed', $answer['data']['problem']);
        $this->assertStringNotContainsString('disk full', $answer['data']['message']);
        $this->assertSame(array('old-course'), $this->names());
        $this->assertSame($before, $this->contents($dir));
        $this->assertNotFalse($this->haxcms->loadSite('old-course'));
        $this->assertSame(array(), SiteAddress::readRedirects($this->haxcms));
    }

    public static function failures()
    {
        return array(array('rebuild'), array('formats'), array('manifest'), array('redirects'));
    }

    public function testTheOldAddressGoesToTheSiteTheWayNodeSendsIt(): void
    {
        $this->makeSite('older-course');
        $this->makeSite('other-site');
        $this->post('older-course', array('newName' => 'old-course'));
        $this->post('old-course', array('newName' => 'new-course'));
        foreach (self::vectors()['redirects'] as $v) {
            $this->assertSame($v['to'], SiteAddress::redirectFor($this->haxcms, $this->sites, $v['request']), $v['request']);
        }
        $folder = $this->haxcms->sitesDirectory;
        $this->haxcms->basePath = '/hax/';
        $this->assertSame('./../new-course/?a=b', SiteAddress::redirectForUri($this->haxcms, '/hax/' . $folder . '/old-course/?a=b'));
        $this->assertSame('./../new-course/', SiteAddress::redirectForUri($this->haxcms, '/hax/sites/old-course/'));
        // the folder's other name, whichever this install was set up with
        $this->assertSame('./../new-course/', SiteAddress::redirectForUri($this->haxcms, '/hax/_sites/old-course/'));
        $this->assertSame('', SiteAddress::redirectForUri($this->haxcms, '/' . $folder . '/old-course/'));
        $this->assertSame('', SiteAddress::redirectForUri($this->haxcms, '/hax/'));
    }

    public function testTheOldAddressIsLetGoWhenAskedAndWhenTheNameIsUsedAgain(): void
    {
        $this->makeSite('old-course');
        $this->post('old-course', array('newName' => '101', 'redirect' => false));
        $this->assertSame('', SiteAddress::redirectFor($this->haxcms, $this->sites, '/old-course/'));
        // a name of digits only
        $this->post('101', array('newName' => '102'));
        $this->assertSame('./../102/', SiteAddress::redirectFor($this->haxcms, $this->sites, '/101/'));
        $this->post('102', array('newName' => 'third'));
        $this->assertSame('./../third/', SiteAddress::redirectFor($this->haxcms, $this->sites, '/101/'));
        $this->assertStringContainsString('"101": "third"', file_get_contents($this->haxcms->configDirectory . '/settings/siteRedirects.json'));
        mkdir($this->sites . '/101');
        $this->assertSame('', SiteAddress::redirectFor($this->haxcms, $this->sites, '/101/'));
        rmdir($this->sites . '/101');
        // back to a name it had before: that name is no longer an old one
        $this->post('third', array('newName' => '101'));
        $this->assertSame('', SiteAddress::redirectFor($this->haxcms, $this->sites, '/101/'));
        $this->assertSame('./../101/', SiteAddress::redirectFor($this->haxcms, $this->sites, '/third/'));
    }

    public function testAStoredTargetThatIsNotAMachineNameIsIgnored(): void
    {
        mkdir($this->haxcms->configDirectory . '/settings');
        file_put_contents(
            $this->haxcms->configDirectory . '/settings/siteRedirects.json',
            json_encode(array('redirects' => array('a' => '//evil.example', 'b' => '../x', 'c' => 5, 'd' => '', 'e' => "x\n")))
        );
        $this->assertSame(array(), SiteAddress::readRedirects($this->haxcms));
    }
}

class SiteRenameTestSite extends HAXCMSSite
{
    public static $failAt = '';

    public function rebuildManagedFiles($templates = array())
    {
        if (self::$failAt === 'rebuild') {
            throw new RuntimeException('disk full');
        }
        $file = $this->directory . '/' . $this->manifest->metadata->site->name . '/manifest.json';
        $old = self::$failAt === 'manifest' ? file_get_contents($file) : null;
        parent::rebuildManagedFiles($templates);
        if ($old !== null) {
            // the rebuild skips what it can't write; the rename must notice
            file_put_contents($file, $old);
        }
    }

    public function updateAlternateFormats($format = null)
    {
        if (self::$failAt === 'formats' && $format === null) {
            throw new RuntimeException('disk full');
        }
        return parent::updateAlternateFormats($format);
    }
}

class SiteRenameTestHaxcms extends HAXCMS
{
    public $denyAccess = false;

    public function userCanAccessSite($siteName)
    {
        return !$this->denyAccess && parent::userCanAccessSite($siteName);
    }

    public function loadSite($name, $create = false, $domain = null, $build = null)
    {
        $site = parent::loadSite($name, $create, $domain, $build);
        if (!$site || $create) {
            return $site;
        }
        $test = new SiteRenameTestSite();
        $test->load($site->directory, $site->basePath, $site->name);
        return $test;
    }
}
