<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/HAXCMSSite.php';
require_once __DIR__ . '/../../lib/HAXCMSScheduler.php';
require_once __DIR__ . '/../../lib/HAXCMSSchedulerSpaces.php';
require_once __DIR__ . '/../../lib/plugins/HAXCMSPluginSystem.php';

/**
 * The scheduler (haxtheweb/issues#3581), with a clock of our own and real plugins on real site folders. Scenario ids
 * match haxcms-nodejs test/unit/scheduler.test.cjs.
 */
class SchedulerTest extends TestCase
{
    const MINUTE = 60000;
    const HOUR = 3600000;
    /** @var string[] what the jobs of the test's plugins did */
    public static $runs = [];
    public static $fixed = false;
    private $root;
    private $haxcms;
    private $before;
    private $timezone;
    private $coreJobs;
    private $now;
    private $noon;

    protected function setUp(): void
    {
        $this->timezone = date_default_timezone_get();
        date_default_timezone_set('America/New_York');
        $this->noon = $this->now = strtotime('2026-06-01T12:00:00-04:00') * 1000;
        HAXCMSScheduler::$clock = function () {
            return $this->now;
        };
        $this->coreJobs = HAXCMSScheduler::$coreJobs;
        HAXCMSScheduler::$coreJobs = [];
        self::$runs = [];
        self::$fixed = false;
        $this->root = realpath(HAXCMSPluginEngine::tempDir('haxcms-scheduler-'));
        mkdir($this->root . '/_sites');
        mkdir($this->root . '/_config');
        mkdir($this->root . '/dev-plugins');
        putenv('HAXCMS_PLUGIN_DIRS=' . $this->root . '/dev-plugins');
        putenv('HAXCMS_PLUGINS');
        $this->before = $GLOBALS['HAXCMS'] ?? null;
        $this->haxcms = $GLOBALS['HAXCMS'] = new class($this->root) {
            public $config;
            public $configDirectory;
            public $sitesDirectory = '_sites';
            public $basePath = '/';
            private $root;
            public function __construct($root)
            {
                $this->root = $root;
                $this->configDirectory = "$root/_config";
                $this->config = (object) [];
            }
            public function getDeploymentProfile()
            {
                return 'self-hosted-multi-site';
            }
            public function cleanTitle($value)
            {
                return $value;
            }
            public function loadSite($name)
            {
                $site = new HAXCMSSite();
                $site->load($this->root . '/_sites', '/_sites/', $name);
                return $site;
            }
            public function loadSiteFromConfig($dir)
            {
                $site = new HAXCMSSite();
                $site->load(dirname($dir), '/', basename($dir));
                return $site;
            }
        };
        HAXCMSPluginSystem::configure(['root' => $this->root]);
    }

    protected function tearDown(): void
    {
        $GLOBALS['HAXCMS'] = $this->before;
        HAXCMSScheduler::$clock = null;
        HAXCMSScheduler::$coreJobs = $this->coreJobs;
        date_default_timezone_set($this->timezone);
        putenv('HAXCMS_PLUGIN_DIRS');
        HAXCMSPluginSystem::configure([]);
        self::removeTree($this->root);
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

    private function site($name, $root = null)
    {
        $dir = $root ?? $this->root . "/_sites/$name";
        mkdir("$dir/pages/p1", 0775, true);
        file_put_contents("$dir/pages/p1/index.html", '<p>Hi</p>');
        file_put_contents("$dir/site.json", json_encode([
            'id' => "id-$name", 'title' => $name, 'metadata' => ['site' => ['name' => basename($dir)], 'theme' => ['element' => 'clean-one']],
            'items' => [['id' => 'p1', 'title' => 'Home', 'slug' => 'home', 'location' => 'pages/p1/index.html', 'order' => 0, 'parent' => null, 'indent' => 0, 'metadata' => (object) []]],
        ]));
        return $dir;
    }

    private function plugin($id, array $schedules, $body)
    {
        $dir = $this->root . "/dev-plugins/$id";
        mkdir("$dir/src/php", 0775, true);
        $uuid = '8d0f2b3c-5e7a-4c9d-8f2b-3c5e7a9d1f' . str_pad(dechex(strlen($id)), 2, '0', STR_PAD_LEFT);
        file_put_contents("$dir/plugin.yaml", "specVersion: \"0.1.0\"\nid: $id\nuuid: $uuid\ntitle: $id\ndescription: A plugin for the scheduler test.\nversion: 0.1.0\nruntimes: [php]\nentry: { php: src/php/Plugin.php }\nschedules:\n  - " . implode("\n  - ", $schedules) . "\n");
        $class = str_replace(' ', '', ucwords(str_replace('-', ' ', $id))) . 'Plugin';
        file_put_contents("$dir/src/php/Plugin.php", "<?php\nclass $class {\n  private function note(\$name, \$ctx) { SchedulerTest::\$runs[] = \$name . '@' . (\$ctx->site ? \$ctx->site['id'] : 'system'); }\n  $body\n}\n");
    }

    private function run_(array $opts = [])
    {
        // each run is a request of its own
        HAXCMSPluginSystem::reset();
        return HAXCMSScheduler::runDue($this->haxcms, $opts);
    }

    private function kept($file)
    {
        return json_decode(file_get_contents($this->root . "/_config/schedules/$file"), true);
    }

    private function job($key)
    {
        return $this->kept('state.json')['jobs'][$key];
    }

    public static function vectors()
    {
        $out = [];
        foreach (json_decode(file_get_contents(__DIR__ . '/../fixtures/scheduler/cron-vectors.json'), true)['cases'] as $c) {
            $out[$c['name']] = [$c];
        }
        return $out;
    }

    #[DataProvider('vectors')]
    public function testCronTimes($c)
    {
        $this->assertSame($c['next'] === null ? null : strtotime($c['next']) * 1000, HAXCMSCron::next($c['cron'], strtotime($c['after']) * 1000));
    }

    /** SCH-01 */
    public function testANewJobWaitsForItsTimeThenRunsInEachSite()
    {
        $this->site('one');
        $this->site('two');
        $this->plugin('sch-quarter', ['{ id: tick, cron: "*/15 * * * *", handler: tick }'], 'public function tick($ctx) { $this->note("tick", $ctx); }');
        $this->assertTrue(HAXCMSScheduler::isDue($this->haxcms), 'nothing is planned yet');
        $r = $this->run_();
        $this->assertSame([[], false], [$r['ran'], $r['busy']]);
        $this->assertSame($this->noon + 15 * self::MINUTE, $this->kept('due.json')['at']);
        $this->assertFalse(HAXCMSScheduler::isDue($this->haxcms));
        $this->now = $this->noon + 15 * self::MINUTE;
        $this->assertTrue(HAXCMSScheduler::isDue($this->haxcms));
        $r = $this->run_();
        $this->assertEqualsCanonicalizing(['site/one:sch-quarter:tick', 'site/two:sch-quarter:tick'], $r['ran'], (string) json_encode($this->kept('state.json')));
        $this->assertEqualsCanonicalizing(['tick@id-one', 'tick@id-two'], self::$runs);
        $one = $this->job('site/one:sch-quarter:tick');
        $this->assertSame([true, $this->now, $this->noon + 30 * self::MINUTE], [$one['ok'], $one['last'], $one['next']]);
        // nothing about it is in the site's folder
        $this->assertSame([], preg_grep('/sched/i', scandir($this->root . '/_sites/one')));
        $this->assertSame(0600, fileperms($this->root . '/_config/schedules/state.json') & 0777);
    }

    /** SCH-02 */
    public function testAJobThatMissedManyTimesRunsOnce()
    {
        $this->site('one');
        $this->plugin('sch-missed', ['{ id: tick, cron: "*/15 * * * *", handler: tick }'], 'public function tick($ctx) { $this->note("tick", $ctx); }');
        $this->run_();
        $this->now = $this->noon + 30 * self::HOUR + 2 * self::MINUTE;
        $this->run_();
        $this->now += self::MINUTE;
        $this->run_();
        $this->assertCount(1, self::$runs);
        $this->assertSame($this->noon + 30 * self::HOUR + 15 * self::MINUTE, $this->job('site/one:sch-missed:tick')['next']);
    }

    /** SCH-03 */
    public function testAFailingJobIsTriedAgainLaterEachTimeAndStopsNothing()
    {
        $this->site('one');
        $this->plugin('sch-mixed', ['{ id: broken, cron: "0 * * * *", handler: broken }', '{ id: fine, cron: "0 * * * *", handler: fine }'],
            'public function broken($ctx) { if (!SchedulerTest::$fixed) { throw new RuntimeException("job exploded"); } } public function fine($ctx) { $this->note("fine", $ctx); }');
        $this->run_();
        $this->now = $this->noon + self::HOUR;
        $r = $this->run_();
        $this->assertSame([['site/one:sch-mixed:broken'], ['site/one:sch-mixed:fine']], [$r['failed'], $r['ran']]);
        $broken = $this->job('site/one:sch-mixed:broken');
        $this->assertSame([false, 'job exploded', 1, 5 * self::MINUTE], [$broken['ok'], $broken['error'], $broken['fails'], $broken['next'] - $this->now]);
        foreach ([15, 45, 135] as $wait) {
            $this->now = $broken['next'];
            $this->run_();
            $broken = $this->job('site/one:sch-mixed:broken');
            $this->assertSame($wait * self::MINUTE, $broken['next'] - $this->now);
        }
        self::$fixed = true;
        $this->now = $broken['next'];
        $this->run_();
        $broken = $this->job('site/one:sch-mixed:broken');
        $this->assertTrue($broken['ok']);
        $this->assertArrayNotHasKey('error', $broken);
        $this->assertArrayNotHasKey('fails', $broken);
    }

    /** SCH-04 */
    public function testASecondRunLeavesWhileOneIsGoing()
    {
        $second = null;
        HAXCMSScheduler::registerJob('slow', '0 * * * *', function () use (&$second) {
            $second = HAXCMSScheduler::runDue($this->haxcms);
        });
        $this->run_();
        $this->now = $this->noon + self::HOUR;
        $this->assertSame(['core:slow'], $this->run_()['ran']);
        $this->assertTrue($second['busy']);
        $this->assertFalse($this->run_()['busy']);
    }

    /** SCH-05 */
    public function testARunThatDiedCountsAsAFailureAndIsNotStartedAtOnce()
    {
        $runs = 0;
        HAXCMSScheduler::registerJob('fatal', '0 * * * *', function () use (&$runs) {
            $runs++;
        });
        $this->run_();
        $this->now = $this->noon + self::HOUR;
        $state = $this->kept('state.json');
        $state['jobs']['core:fatal']['started'] = $this->now - self::MINUTE;
        file_put_contents($this->root . '/_config/schedules/state.json', json_encode($state));
        $this->run_();
        $this->assertSame(0, $runs);
        $this->assertSame('stopped before it finished', $this->job('core:fatal')['error']);
        $this->now += 5 * self::MINUTE;
        $this->run_();
        $this->assertSame(1, $runs);
    }

    /** SCH-06 */
    public function testNoJobStartsAfterTheRunsTimeIsUp()
    {
        $order = [];
        foreach (['a', 'b', 'c'] as $id) {
            HAXCMSScheduler::registerJob($id, '0 * * * *', function () use ($id, &$order) {
                $order[] = $id;
                $this->now += 30000;
            });
        }
        $this->run_();
        $this->now = $this->noon + self::HOUR;
        $r = $this->run_(['budget' => 45000]);
        $this->assertSame([['a', 'b'], 1], [$order, $r['left']]);
        $this->assertSame($this->noon + self::HOUR + self::MINUTE, $this->kept('due.json')['at']);
        $this->now = $this->noon + self::HOUR + self::MINUTE;
        $this->run_(['most' => 1]);
        $this->assertSame(['a', 'b', 'c'], $order);
    }

    /** SCH-08 */
    public function testAJobWaitsWhileSomeoneIsSavingTheSite()
    {
        $dir = $this->site('one');
        $this->plugin('sch-busy', ['{ id: tick, cron: "*/15 * * * *", handler: tick }'], 'public function tick($ctx) { $this->note("tick", $ctx); }');
        $this->run_();
        $this->now = $this->noon + 15 * self::MINUTE;
        $saving = SiteWriteLock::acquire($this->haxcms->loadSite('one'));
        $this->assertIsResource($saving);
        $r = $this->run_();
        $this->assertSame([[], [], 1], [$r['ran'], $r['failed'], $r['left']]);
        $this->assertArrayNotHasKey('fails', $this->job('site/one:sch-busy:tick'));
        SiteWriteLock::release($saving);
        $this->now += self::MINUTE;
        $this->assertCount(1, $this->run_()['ran']);
    }

    /** SCH-09 */
    public function testWhichJobsExistIsReadAfterAPluginIsTurnedOnOrOff()
    {
        $this->site('one');
        $this->site('two');
        putenv('HAXCMS_PLUGIN_DIRS');
        $this->run_();
        $this->assertSame([], $this->kept('state.json')['jobs']);
        $this->assertSame($this->noon + self::HOUR, $this->kept('due.json')['at'], 'read again every hour');
        $on = HAXCMSPluginSystem::enable($this->haxcms->loadSite('one'), 'page-feedback');
        $this->assertSame(200, $on['status'], json_encode($on['body']));
        $this->assertTrue(HAXCMSScheduler::isDue($this->haxcms));
        $this->run_();
        $at = strtotime('2026-06-02T03:17:00-04:00') * 1000;
        $this->assertSame(['site/one:page-feedback:prune'], array_keys($this->kept('state.json')['jobs']));
        $this->assertSame($at, $this->job('site/one:page-feedback:prune')['next']);
        // shipped jobs really run
        $this->now = $at;
        $this->assertSame(['site/one:page-feedback:prune'], $this->run_()['ran']);
        HAXCMSPluginSystem::disable($this->haxcms->loadSite('one'), 'page-feedback');
        $this->run_();
        $this->assertSame([], $this->kept('state.json')['jobs']);
    }

    /** SCH-10 */
    public function testASystemJobRunsOnceNotInEachSite()
    {
        $this->site('one');
        $this->site('two');
        $this->plugin('sch-wide', ['{ id: all, cron: "0 * * * *", handler: all, scope: system }'], 'public function all($ctx) { $this->note("all", $ctx); }');
        $this->run_();
        $this->now = $this->noon + self::HOUR;
        $this->assertSame(['system:sch-wide:all'], $this->run_()['ran']);
        $this->assertSame(['all@system'], self::$runs);
    }

    /** SCH-11 */
    public function testAutomaticRunsCanBeLeftToCronAndAreOnHAXiam()
    {
        $at = function (array $config) {
            return HAXCMSScheduler::isAutomatic((object) ['config' => json_decode(json_encode((object) $config))]);
        };
        $this->assertTrue($at([]));
        $this->assertFalse($at(['scheduler' => ['automatic' => false]]));
        $this->assertFalse($at(['iam' => true]));
        $this->assertTrue($at(['iam' => true, 'scheduler' => ['automatic' => true]]));
    }

    /** SCH-12 */
    public function testJobsThatFallOverAnHourBehindAreSaidToBe()
    {
        HAXCMSScheduler::registerJob('late', '0 * * * *', function () {});
        $this->run_();
        $this->assertFalse(HAXCMSScheduler::status($this->haxcms)['behind']);
        $this->now = $this->noon + 3 * self::HOUR;
        $this->assertTrue(HAXCMSScheduler::status($this->haxcms)['behind']);
    }

    /** SCH-13: one site that is its own HAXcms */
    public function testASingleSiteRunsItsOwnJobs()
    {
        rmdir($this->root . '/_sites');
        $this->site('alone', $this->root);
        $this->plugin('sch-alone', ['{ id: tick, cron: "0 * * * *", handler: tick }'], 'public function tick($ctx) { $this->note("tick", $ctx); }');
        $this->run_();
        $this->now = $this->noon + self::HOUR;
        $this->assertSame(['site:sch-alone:tick'], $this->run_()['ran']);
        $this->assertSame(['tick@id-alone'], self::$runs);
    }

    /** SCH-14: on HAXiam someone else's site is a link, and runs in their space */
    public function testAHAXiamSpaceLeavesSharedSitesToTheirOwner()
    {
        $this->haxcms->config->iam = true;
        $this->site('mine');
        $theirs = $this->site('theirs', $this->root . '/elsewhere');
        symlink($theirs, $this->root . '/_sites/shared');
        $this->plugin('sch-iam', ['{ id: tick, cron: "0 * * * *", handler: tick }'], 'public function tick($ctx) { $this->note("tick", $ctx); }');
        $this->run_();
        $this->assertSame(['site/mine:sch-iam:tick'], array_keys($this->kept('state.json')['jobs']));
    }

    /** SCH-15: with a plan that is still good nothing has loaded the plugins yet; the run does */
    public function testARunWithAGoodPlanLoadsThePlugins()
    {
        $folder = $this->root . '/_config/schedules';
        mkdir($folder);
        $now = (int) (microtime(true) * 1000);
        file_put_contents("$folder/due.json", '{"at":1}');
        file_put_contents("$folder/state.json", json_encode(['plannedAt' => $now, 'jobs' => ['site:x:y' => ['scope' => 'site', 'site' => '', 'plugin' => 'x', 'job' => 'y', 'cron' => '0 * * * *', 'next' => 1]]]));
        $code = 'define("HAXCMS_ROOT", ' . var_export($this->root, true) . '); require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . '; require ' . var_export(dirname(__DIR__, 2) . '/lib/HAXCMSScheduler.php', true) . ';'
            . '$h = new class { public $configDirectory = HAXCMS_ROOT . "/_config"; public $config; public function loadSiteFromConfig($d) { throw new RuntimeException("asked for " . $d); } };'
            . 'HAXCMSScheduler::runDue($h);';
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $out);
        $this->assertSame('asked for ' . $this->root, $this->job('site:x:y')['error'], implode("\n", $out));
    }

    private function ask($method, $body = [], $lang = 'de')
    {
        HAXCMSPluginSystem::reset();
        $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $lang;
        $before = $GLOBALS['HAXCMS_REAUTHENTICATION_TEST_CAPTURE'] ?? null;
        $GLOBALS['HAXCMS_REAUTHENTICATION_TEST_CAPTURE'] = true;
        try {
            $handler = include dirname(__DIR__, 2) . '/lib/systemRoutes/v1/schedules.php';
            $context = (object) ['method' => $method, 'body' => $body, 'routeSuffix' => 'v1/configuration/schedules', 'apiBasePath' => '/system/api/v1'];
            $res = $handler($context);
        } finally {
            $GLOBALS['HAXCMS_REAUTHENTICATION_TEST_CAPTURE'] = $before;
            unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);
        }
        return [$res['status'], $res['body']['data'] ?? null];
    }

    private function named($id, $title = '')
    {
        $this->plugin($id, ['{ id: tidy, cron: "0 4 * * *", handler: tidy' . $title . ' }', '{ id: breaks, cron: "0 5 * * *", handler: breaks }'],
            'public function tidy($ctx) { $this->note("tidy", $ctx); } public function breaks($ctx) { throw new RuntimeException("no luck in /srv/hax/x.json"); }');
        mkdir($this->root . "/dev-plugins/$id/registries/locales", 0775, true);
        file_put_contents($this->root . "/dev-plugins/$id/registries/locales/de.json", json_encode(['plugin.title' => 'Benannt', 'plugin.schedules.0.title' => 'Altes löschen']));
    }

    /** SCH-16 */
    public function testTheListPlansRunsNothingAndNamesJobsInTheReadersLanguage()
    {
        $this->site('one');
        $this->named('sch-named', ', title: Delete old things');
        [$status, $data] = $this->ask('GET');
        $this->assertSame(200, $status);
        // no way to finish an answer first on the command line
        $this->assertSame(['signed-in', false, 'America/New_York'], [$data['start'], $data['behind'], $data['timeZone']]);
        $this->assertStringStartsWith('*/5 * * * * php /path/to/haxcms/', $data['cronLine']);
        $this->assertStringNotContainsString($this->root, json_encode($data, JSON_UNESCAPED_SLASHES));
        $this->assertSame([], self::$runs);
        [$tidy, $breaks] = $data['jobs'];
        $this->assertSame(['site/one:sch-named:tidy', 'one', 'Benannt', 'Altes löschen'], [$tidy['key'], $tidy['siteTitle'], $tidy['pluginTitle'], $tidy['title']]);
        $this->assertSame([null, null, 0], [$tidy['last'], $tidy['ok'], $tidy['fails']]);
        $this->assertSame('breaks', $breaks['title']);
        $this->assertStringNotContainsString('dev-plugins', json_encode($data));
        $this->assertSame('Delete old things', $this->ask('GET', [], 'en')[1]['jobs'][0]['title']);
        $this->assertSame('Delete old things', $this->ask('GET', [], '../../x')[1]['jobs'][0]['title']);
    }

    /** SCH-17 */
    public function testOneJobRunsWhenAskedDueOrNotAndNoOther()
    {
        $this->site('one');
        $this->named('sch-asked');
        [$status, $data] = $this->ask('POST', ['job' => 'site/one:sch-asked:tidy']);
        $this->assertSame([200, 'ran'], [$status, $data['outcome']]);
        $this->assertSame(['tidy@id-one'], self::$runs);
        $this->assertTrue($data['jobs'][0]['ok']);
        $this->assertGreaterThan($data['jobs'][0]['last'], $data['jobs'][0]['next']);
        $this->assertNull($data['jobs'][1]['last']);
        [$status, $data] = $this->ask('POST', ['job' => 'site/one:sch-asked:breaks']);
        $this->assertSame([200, 'failed', 'no luck in [path]', 1], [$status, $data['outcome'], $data['jobs'][1]['error'], $data['jobs'][1]['fails']]);
        foreach (['site/one:sch-asked:other', '', 7, null] as $job) {
            $this->assertSame(404, $this->ask('POST', ['job' => $job])[0]);
        }
        // someone is saving the site
        $lock = SiteWriteLock::acquire($this->haxcms->loadSite('one'), 1);
        $this->assertSame(409, $this->ask('POST', ['job' => 'site/one:sch-asked:tidy'])[0]);
        SiteWriteLock::release($lock);
    }

    /** SCH-18 */
    public function testARunThatIsGoingAnswersBusyAndHAXiamHasNoSuchRoutes()
    {
        $inside = null;
        HAXCMSScheduler::registerJob('slow', '0 * * * *', function () use (&$inside) {
            $inside = $this->ask('POST', ['job' => 'core:slow'])[0];
        });
        $this->assertSame('ran', $this->ask('POST', ['job' => 'core:slow'])[1]['outcome']);
        $this->assertSame(409, $inside);
        $this->haxcms->config->iam = true;
        $this->assertSame(404, $this->ask('GET')[0]);
        $this->assertSame(404, $this->ask('POST', ['job' => 'core:slow'])[0]);
    }

    /** SCH-19: only the superUser reads or runs them */
    public function testTheRoutesAreForTheSuperUser()
    {
        require_once dirname(__DIR__, 2) . '/lib/systemRoutes/SystemRoutesMap.php';
        $this->assertContains('v1/configuration/schedules', SystemRoutesMap::getSystemV1SuperUserReadRoutes());
        $this->assertContains('v1/configuration/schedules/run', SystemRoutesMap::getSystemV1SuperUserRoutes());
    }

    /** SCH-20: a HAXiam space reads its sites again once a day, or when one came or went */
    public function testAHAXiamSpaceOpensItsSitesOnlyWhenOneCameOrWent()
    {
        $this->haxcms->config->iam = true;
        $this->site('one');
        touch($this->root . '/_sites', 1000);
        $this->plugin('sch-space', ['{ id: tick, cron: "0 0 1 * *", handler: tick }'], 'public function tick($ctx) {}');
        $this->run_();
        $planned = $this->noon;
        $this->assertSame($planned, $this->kept('state.json')['plannedAt']);
        $this->now += 23 * self::HOUR;
        $this->assertFalse(HAXCMSScheduler::isDue($this->haxcms));
        // a new site is seen at the next run
        $this->site('two');
        touch($this->root . '/_sites', 2000);
        $this->assertTrue(HAXCMSScheduler::isDue($this->haxcms));
        $this->run_();
        $this->assertSame(['site/one:sch-space:tick', 'site/two:sch-space:tick'], array_keys($this->kept('state.json')['jobs']));
        $this->assertFalse(HAXCMSScheduler::isDue($this->haxcms));
        $this->now += 24 * self::HOUR;
        $this->assertTrue(HAXCMSScheduler::isDue($this->haxcms));
        // anywhere else the hourly plan sees to it
        $this->haxcms->config->iam = false;
        $this->run_();
        $this->assertArrayNotHasKey('sites', $this->kept('due.json'));
        touch($this->root . '/_sites', 3000);
        $this->assertFalse(HAXCMSScheduler::isDue($this->haxcms));
        $this->now += self::HOUR;
        $this->assertTrue(HAXCMSScheduler::isDue($this->haxcms));
    }

    private function space($name, $at)
    {
        $dir = $this->root . "/users/$name";
        mkdir("$dir/_config/schedules", 0775, true);
        mkdir("$dir/_sites");
        file_put_contents("$dir/_config/config.php", '<?php');
        if ($at !== null) {
            clearstatcache();
            file_put_contents("$dir/_config/schedules/due.json", json_encode(['at' => $at, 'sites' => filemtime("$dir/_sites")]));
        }
        return $dir;
    }

    /** SCH-21: one run for everyone, only where something is due */
    public function testAHAXiamRunOpensOnlyTheSpacesWithSomethingDue()
    {
        $users = $this->root . '/users';
        $this->space('later', $this->noon + self::HOUR);
        $this->space('due', $this->noon - 1000);
        $this->space('longest', $this->noon - 5000);
        $this->space('new', null);
        $this->space('123', $this->noon - 500);
        $this->space('bad name', $this->noon - 1000);
        mkdir("$users/nothing-here");
        symlink("$users/due", "$users/alias");
        $asked = [];
        $run = function ($name) use (&$asked, $users) {
            $asked[] = $name;
            if ($name === 'longest') {
                return null;
            }
            // another run finds this one going
            if ($name === 'due') {
                $this->assertTrue(HAXCMSSchedulerSpaces::runAll($users, function () {
                    $this->fail('two runs at a time');
                })['busy']);
            }
            return ['ran' => ["site/a:log:rotate"], 'failed' => $name === 'due' ? ['site/b:log:rotate'] : []];
        };
        $r = HAXCMSSchedulerSpaces::runAll($users, $run);
        $this->assertSame(['new', 'longest', 'due', '123'], $asked);
        $this->assertSame(['longest'], $r['broken']);
        $this->assertSame(['new/site/a:log:rotate', 'due/site/a:log:rotate', '123/site/a:log:rotate'], $r['ran']);
        $this->assertSame(['due/site/b:log:rotate'], $r['failed']);
        $this->assertSame([0, false], [$r['left'], $r['busy']]);
        // out of time: the rest wait
        $asked = [];
        $r = HAXCMSSchedulerSpaces::runAll($users, $run, 0);
        $this->assertSame([[], 4], [$asked, $r['left']]);
    }

    /** SCH-22: only a core that serves a HAXiam has spaces */
    public function testOnlyAHAXiamCoreHasSpaces()
    {
        $core = $this->root . '/iam/cores/HAXcms-1.x.x';
        mkdir("$core/_config", 0775, true);
        mkdir($this->root . '/iam/users');
        $this->assertSame('', HAXCMSSchedulerSpaces::usersDirectory($core));
        touch("$core/_config/IAM");
        $this->assertSame($this->root . '/iam/users', HAXCMSSchedulerSpaces::usersDirectory($core));
    }

    /** SCH-23: a space's process that hangs up or talks nonsense is not taken for a run */
    public function testASpacesAnswerIsReadFromItsLastLine()
    {
        $script = $this->root . '/fake.php';
        file_put_contents($script, '<?php echo "Warning: something\n", $argv[1] === "--iamUser=ok" ? json_encode(["ran" => [$argv[2]]]) : "no", "\n";');
        $this->assertSame(['ran' => ['--json']], HAXCMSSchedulerSpaces::runSpace($script, 'ok'));
        $this->assertNull(HAXCMSSchedulerSpaces::runSpace($script, 'other'));
    }

    /** SCH-24 */
    public function testACoreJobIsThereOnlyWhileItHasSomethingToDoAndAChangeDuringARunIsNotLost()
    {
        $work = false;
        $ran = 0;
        HAXCMSScheduler::registerJob('sweep', '*/5 * * * *', function () use (&$work, &$ran) {
            $ran++;
            $work = false;
            if ($ran === 1) {
                // more to do turns up while the run is going
                $work = true;
                HAXCMSScheduler::changed($this->haxcms->configDirectory);
            }
        }, ['title' => 'Sweep up', 'when' => function () use (&$work) {
            return $work;
        }]);
        $this->run_();
        $this->assertSame([], $this->kept('state.json')['jobs']);
        $this->now += 6 * self::MINUTE;
        $this->assertFalse(HAXCMSScheduler::isDue($this->haxcms), 'it wakes nobody up');
        $work = true;
        HAXCMSScheduler::changed($this->haxcms->configDirectory);
        $this->assertTrue(HAXCMSScheduler::isDue($this->haxcms));
        $this->run_();
        $this->assertSame(0, $ran, 'it waits for its time');
        $this->now = $this->job('core:sweep')['next'];
        $this->assertSame('Sweep up', HAXCMSScheduler::describe($this->haxcms)['jobs'][0]['title']);
        $this->run_();
        $this->assertSame(1, $ran);
        $this->assertTrue(HAXCMSScheduler::isDue($this->haxcms), 'the change was seen');
        $this->run_();
        $this->now = $this->job('core:sweep')['next'];
        $this->run_();
        $this->assertSame([2, []], [$ran, $this->kept('state.json')['jobs']]);
        // asked for although nothing is left to do
        $this->assertTrue($this->run_(['only' => 'core:sweep'])['unknown']);
    }
}
