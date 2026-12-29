<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/plugins/HAXCMSPluginSystem.php';
require_once __DIR__ . '/../../lib/plugins/HAXCMSPluginSites.php';

/**
 * What ctx->sites reads (haxcms-plugins spec/13 section 4a; haxtheweb/issues#1210): which sites a system plugin sees
 * for the person asking, in every deployment, and which page files it can reach. Scenario ids match haxcms-nodejs
 * test/unit/plugin-sites.test.cjs.
 */
class PluginSitesTest extends TestCase
{
    const ADA = ['id' => 'ada', 'name' => 'ada'];
    private $haxcms;
    private $temp = [];

    protected function setUp(): void
    {
        $this->haxcms = $GLOBALS['HAXCMS'] ?? null;
        putenv('HAXCMS_PUBLIC_URL');
        putenv('HAXCMS_PLUGIN_DIRS');
        HAXCMSPluginSystem::reset();
    }

    protected function tearDown(): void
    {
        $GLOBALS['HAXCMS'] = $this->haxcms;
        putenv('HAXCMS_PUBLIC_URL');
        putenv('HAXCMS_PLUGIN_DIRS');
        HAXCMSPluginSystem::reset();
        array_map([self::class, 'removeTree'], $this->temp);
    }

    private static function removeTree($dir)
    {
        if (!is_dir($dir) || is_link($dir)) {
            @unlink($dir);
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $e) {
            self::removeTree("$dir/$e");
        }
        @rmdir($dir);
    }

    /** A new HAXcms root, at $under inside a new folder. */
    private function root($under = '')
    {
        $base = HAXCMSPluginEngine::tempDir('haxcms-plugin-sites-');
        $this->temp[] = $base;
        $root = rtrim("$base/$under", '/');
        @mkdir($root, 0775, true);
        return $root;
    }

    private function haxcms($iam = false)
    {
        return new class($iam) {
            public $config;
            public $sitesDirectory = '_sites';
            public $basePath = '/';
            public function __construct($iam)
            {
                $this->config = (object) ['iam' => $iam];
            }
        };
    }

    private function addSite($root, $name, array $extra = [])
    {
        $dir = "$root/_sites/$name";
        mkdir("$dir/pages/p1", 0775, true);
        file_put_contents("$dir/pages/p1/index.html", "<p>$name</p>");
        file_put_contents("$dir/site.json", json_encode([
            'id' => 'same-id', 'title' => $name, 'metadata' => ['site' => ['name' => $name] + $extra],
            'items' => [['id' => 'p1', 'title' => 'Home', 'location' => 'pages/p1/index.html']],
        ]));
        return $dir;
    }

    private static function names(array $list)
    {
        $names = array_column($list, 'name');
        sort($names);
        return $names;
    }

    /** SIT-01 */
    public function testASignedInPersonSeesEverySiteByFolderName()
    {
        $h = $this->haxcms();
        $root = $this->root();
        $this->addSite($root, 'biology');
        $this->addSite($root, 'biology-copy', ['domain' => 'https://bio.example.org']);
        mkdir("$root/_sites/not-a-site");
        $this->addSite($root, '.hidden');
        $this->assertSame(['biology', 'biology-copy'], self::names(HAXCMSPluginSites::openableSites($h, self::ADA, null, $root)));
        $copy = HAXCMSPluginSites::openableSites($h, self::ADA, 'biology-copy', $root)[0];
        $this->assertSame('/_sites/biology-copy/', $copy['path']);
        $this->assertSame('https://bio.example.org/', $copy['url']);
        $this->assertNull($copy['remixedFrom']);
        $this->assertNull(HAXCMSPluginSites::openableSites($h, self::ADA, 'biology', $root)[0]['url']);
        putenv('HAXCMS_PUBLIC_URL=https://hax.example.org/');
        $this->assertSame('https://hax.example.org/sites/biology/', HAXCMSPluginSites::openableSites($h, self::ADA, 'biology', $root)[0]['url']);
    }

    /** SIT-02 */
    public function testAVisitorSeesNone()
    {
        $root = $this->root();
        $this->addSite($root, 'biology');
        $this->assertSame([], HAXCMSPluginSites::openableSites($this->haxcms(), null, null, $root));
        $this->assertSame([], HAXCMSPluginSites::openableSites($this->haxcms(), ['id' => ''], 'biology', $root));
    }

    /** SIT-03 */
    public function testASingleSiteHasNothingToReadAcrossAndNoFolderIsMade()
    {
        $root = $this->root();
        $this->assertSame([], HAXCMSPluginSites::openableSites($this->haxcms(), self::ADA, null, $root));
        $this->assertSame([], HAXCMSPluginSites::openableSites($this->haxcms(), self::ADA, 'biology', $root));
        $this->assertDirectoryDoesNotExist("$root/_sites");
    }

    /** SIT-04 */
    public function testOnHaxiamAPersonSeesTheirOwnAndSharedSitesInTheirOwnFolderOnly()
    {
        $h = $this->haxcms(true);
        $theirs = $this->root('users/ada');
        $this->addSite($theirs, 'mine');
        $other = $this->root('users/grace');
        $shared = $this->addSite($other, 'shared');
        $this->addSite($other, 'private');
        symlink($shared, "$theirs/_sites/shared");
        $this->assertSame(['mine', 'shared'], self::names(HAXCMSPluginSites::openableSites($h, self::ADA, null, $theirs)));
        $s = HAXCMSPluginSites::openableSites($h, self::ADA, 'shared', $theirs)[0];
        $this->assertSame('<p>shared</p>', HAXCMSPluginSites::siteContent($s, $s['site']['items'][0]));
        $this->assertSame([], HAXCMSPluginSites::openableSites($h, self::ADA, 'private', $theirs));
        // someone else's folder, and a root that is nobody's
        $this->assertSame([], HAXCMSPluginSites::openableSites($h, self::ADA, null, $other));
        $this->assertSame([], HAXCMSPluginSites::openableSites($h, self::ADA, 'shared', $other));
        $nobody = $this->root();
        $this->addSite($nobody, 'mine');
        $this->assertSame([], HAXCMSPluginSites::openableSites($h, self::ADA, null, $nobody));
    }

    /** SIT-05 */
    public function testANameIsOneFolderNeverAPath()
    {
        $root = $this->root();
        $this->addSite($root, 'biology');
        file_put_contents("$root/site.json", json_encode(['title' => 'outside', 'items' => []]));
        foreach (['..', '.', '', '../_sites/biology', 'a\\b', "a\0b"] as $name) {
            $this->assertSame([], HAXCMSPluginSites::openableSites($this->haxcms(), self::ADA, $name, $root), json_encode($name));
        }
    }

    /** SIT-06 */
    public function testOnlyPageFilesInsideTheSitesPagesFolderAreRead()
    {
        $root = $this->root();
        $dir = $this->addSite($root, 'biology');
        mkdir("$dir/files");
        file_put_contents("$dir/files/a.html", 'not a page');
        file_put_contents("$dir/pages/p1/notes.txt", 'not a page');
        file_put_contents("$root/secret.html", 'secret');
        symlink("$root/secret.html", "$dir/pages/link.html");
        $s = HAXCMSPluginSites::openableSites($this->haxcms(), self::ADA, 'biology', $root)[0];
        $this->assertSame('<p>biology</p>', HAXCMSPluginSites::siteContent($s, $s['site']['items'][0]));
        foreach (['files/a.html', 'pages/p1/notes.txt', 'pages/../files/a.html', '../../secret.html', 'pages/link.html', 'pages/missing.html', '', null] as $location) {
            $this->assertNull(HAXCMSPluginSites::siteContent($s, ['location' => $location]), json_encode($location));
        }
    }

    /** SIT-07 */
    public function testTheSystemEngineAnswersAPluginFromTheRealSitesFolder()
    {
        $plugin = HAXCMSPluginEngine::defaultSpecDir() . '/optional-plugins/compare-sites';
        if (!is_dir($plugin)) {
            $this->markTestSkipped('the spec copy does not carry compare-sites yet');
        }
        $root = $this->root();
        $this->addSite($root, 'one', ['created' => 1700000000]);
        $this->addSite($root, 'two', ['created' => 1710000000]);
        $GLOBALS['HAXCMS'] = $this->haxcms();
        putenv("HAXCMS_PLUGIN_DIRS=$plugin");
        $engine = HAXCMSPluginSystem::systemHost(['root' => $root, 'user' => self::ADA]);
        $r = $engine->call('compareSitesScreen', ['query' => ['sites' => 'one,two', 'show' => 'all']], 'both');
        $this->assertSame(200, $r['status'], json_encode($r['body']));
        $table = $r['body']['blocks'][count($r['body']['blocks']) - 1];
        $this->assertCount(1, $table['rows']);
        $this->assertSame('Changed', $table['rows'][0]['status']);
        $this->assertSame('Content', $table['rows'][0]['differences']);
    }
}
