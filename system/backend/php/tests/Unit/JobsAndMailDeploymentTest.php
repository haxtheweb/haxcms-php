<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/DeploymentServer.php';
require_once __DIR__ . '/../../lib/HAXCMSSite.php';
require_once __DIR__ . '/../../lib/HAXCMSMail.php';
require_once __DIR__ . '/../../lib/HAXCMSScheduler.php';
require_once __DIR__ . '/../../lib/plugins/HAXCMSPluginSystem.php';

/**
 * Scheduled jobs (haxtheweb/issues#3581) and mail (haxtheweb/issues#3579) in
 * each way a HAXsite is deployed (DeploymentServer). One plugin's job sends an
 * email with a link to a page in it, so what arrives shows that the job ran,
 * in which site, and that mail went out with the right address.
 *
 * Time is moved by hand: what the scheduler kept is set to be due.
 * haxcms-nodejs has the same in test/unit/jobs-and-mail-deployment.test.cjs.
 */
class JobsAndMailDeploymentTest extends TestCase
{
    use DeploymentServer {
        tearDown as stopServer;
    }

    private const PASSWORD = 'mail server word';
    private const EDITOR = "\r\nAuthorization: Bearer x";
    private $mailServer;
    private $mailPort = 0;

    protected function tearDown(): void
    {
        if (is_resource($this->mailServer)) {
            proc_terminate($this->mailServer);
            proc_close($this->mailServer);
        }
        $this->stopServer();
    }

    /** The plugin, and a mail server on this machine that keeps what it gets. */
    private function prepare(): void
    {
        $plugin = $this->workDir . '/plugins/fx-post';
        mkdir("$plugin/src/php", 0777, true);
        mkdir("$plugin/config");
        file_put_contents("$plugin/plugin.yaml", 'specVersion: "0.1.0"
id: fx-post
uuid: 6b3f7f0c-6a51-4a55-9d0e-2f3f9a7c1e01
title: fx-post
description: A plugin for the deployment tests.
version: 0.1.0
runtimes: [php]
entry: { php: src/php/Plugin.php }
settings: config/settings.schema.json
capabilities: ["mail:send"]
schedules:
  - { id: breaks, cron: "0 * * * *", handler: breaks }
  - { id: post, cron: "0 * * * *", handler: post }
  - { id: slow, cron: "0 * * * *", handler: slow, timeout: 1000 }
');
        file_put_contents("$plugin/config/settings.schema.json", '{"configure":[{"property":"notify","title":"Who","inputMethod":"textfield","x-mail-recipients":true}]}');
        file_put_contents("$plugin/src/php/Plugin.php", '<?php
class FxPostPlugin {
  public function post($ctx) {
    $ctx->mail->send(["to" => ["setting" => "notify"], "subject" => "From " . $ctx->site["id"], "text" => $ctx->mail->link("two/child")]);
  }
  public function breaks() { throw new RuntimeException("no luck"); }
  public function slow() { while (is_file(HAXCMS_ROOT . "/_config/slow")) { } }
}
');
        $this->serverEnv = array('HAXCMS_PLUGIN_DIRS' => $this->workDir . '/plugins');
        mkdir($this->workDir . '/mail');
        $this->mailServer = proc_open(
            array(PHP_BINARY, dirname(__DIR__) . '/fixtures/smtp-server.php', $this->workDir . '/mail', 'mailer', self::PASSWORD),
            array(1 => array('pipe', 'w')),
            $pipes
        );
        $this->mailPort = (int) fgets($pipes[1]);
    }

    private function mailSettings(string $address): array
    {
        return array(
            'host' => '127.0.0.1',
            'port' => $this->mailPort,
            'security' => 'none',
            'username' => 'mailer',
            'password' => self::PASSWORD,
            'fromAddress' => 'hax@example.edu',
            'fromName' => 'HAX',
            'replyTo' => '',
            'address' => $address,
        );
    }

    /**
     * Set a HAXcms up as an installed one: whom the plugin writes to, saved for
     * the site, and the mail server unless there is no address. On HAXiam that is the instance's
     * own config, and what a person saved in theirs is not used.
     */
    private function install(string $config, string $site, string $address = ''): void
    {
        if (!is_file("$config/config.php")) {
            file_put_contents("$config/config.php", '<?php $HAXCMS->basePath = "/";');
        }
        // where the site is the HAXcms folder itself, its settings are the system's
        $ref = $site === dirname($config) ? null : array('siteDirectory' => $site, 'id' => json_decode(file_get_contents("$site/site.json"), true)['id']);
        HAXCMSPluginRecords::saveSettings($config, $ref, 'fx-post', array('notify' => 'ada@example.edu'));
        if ($address !== '' && !is_link("$config/config.php")) {
            HAXCMSMail::saveSettings((object) array('configDirectory' => $config), $this->mailSettings($address));
        }
        $this->openToTheServer($this->workDir);
    }

    /** Where the web server runs as someone else, as Apache does here. */
    private function openToTheServer(string $folder): void
    {
        if (self::inApache()) {
            exec('chmod -R a+rwX ' . escapeshellarg($folder));
        }
    }

    /** The _config of the HAXcms that has this layout's site, or '' where there is none. */
    private function configOf(array $at): string
    {
        if (!$at['core']) {
            return '';
        }
        $multi = (isset($at['one']) ? $at['one'] : $this->workDir . '/haxcms') . '/_config';
        return is_dir($multi) ? $multi : $this->workDir . '/iam/users/bto108/_config';
    }

    private function jobs(string $config): array
    {
        $state = is_file("$config/schedules/state.json") ? json_decode(file_get_contents("$config/schedules/state.json"), true) : null;
        return is_array($state) ? $state['jobs'] : array();
    }

    /** Move jobs' times to long ago, as if this HAXcms had been away; the others wait. */
    private function makeDue(string $config, array $keys, array $more = array()): void
    {
        $state = json_decode(file_get_contents("$config/schedules/state.json"), true);
        foreach ($state['jobs'] as $key => &$job) {
            $job['next'] = in_array($key, $keys, true) ? 1000 : $state['plannedAt'] + 7200000;
            if (in_array($key, $keys, true)) {
                $job = $more + $job;
            }
        }
        unset($job);
        file_put_contents("$config/schedules/state.json", json_encode($state));
        $due = json_decode(file_get_contents("$config/schedules/due.json"), true);
        file_put_contents("$config/schedules/due.json", json_encode(array('at' => 1000) + $due));
        $this->openToTheServer("$config/schedules");
    }

    /** The messages that arrived so far. */
    private function mail(): array
    {
        return array_map('file_get_contents', glob($this->workDir . '/mail/message-*.txt'));
    }

    /** What a job does comes after the answer, so it can take a moment to show. */
    private function waitFor(callable $there, string $what): void
    {
        for ($i = 0; $i < 200; $i++) {
            clearstatcache();
            if ($there()) {
                return;
            }
            usleep(50000);
        }
        $this->fail("$what did not come: " . file_get_contents($this->workDir . '/server.log'));
    }

    /** Until the run that is going has ended. */
    private function waitForTheRun(string $config): void
    {
        $this->waitFor(function () use ($config) {
            $lock = @fopen("$config/schedules/run.lock", 'c');
            $free = $lock && flock($lock, LOCK_EX | LOCK_NB);
            $lock && fclose($lock);
            return $free && $this->jobs($config) !== array();
        }, 'the end of the run');
    }

    private function assertMail(array $links): void
    {
        $this->waitFor(function () use ($links) {
            return count($this->mail()) >= count($links);
        }, 'the email');
        $all = implode("\n", $this->mail());
        $this->assertCount(count($links), $this->mail(), $all);
        $plain = quoted_printable_decode($all);
        foreach ($links as $link) {
            $this->assertStringContainsString("\n" . $link . "\n", $plain);
        }
        $this->assertStringContainsString('From: HAX <hax@example.edu>', $all);
    }

    /** cron's script, as cron runs it. @return array code, what --json printed, what went to stderr */
    private function cron(string $core): array
    {
        // a file of the core's own, so it finds this core and not the checkout
        $scripts = "$core/system/backend/php/scripts";
        if (is_link($scripts)) {
            unlink($scripts);
            mkdir($scripts);
            copy($this->repoRoot() . '/system/backend/php/scripts/run-schedules.php', "$scripts/run-schedules.php");
        }
        $process = proc_open(
            array(PHP_BINARY, "$scripts/run-schedules.php", '--json'),
            array(1 => array('pipe', 'w'), 2 => array('file', $this->workDir . '/cron.log', 'w')),
            $pipes,
            $this->workDir,
            $this->serverEnv + array('PATH' => (string) getenv('PATH'), 'TMPDIR' => $this->workDir)
        );
        $out = trim(stream_get_contents($pipes[1]));
        $code = proc_close($process);
        return array($code, json_decode((string) strrchr("\n" . $out, "\n"), true) ?? $out, file_get_contents($this->workDir . '/cron.log'));
    }

    // ---------- page requests ----------

    #[DataProvider('layouts')]
    public function testAPageRequestRunsWhatIsDueWhereItMay(string $name): void
    {
        $at = $this->layout($name);
        $this->prepare();
        $config = $this->configOf($at);
        $page = $at['base'] . 'two/child';
        $iam = strpos($name, 'HAXiam') === 0;
        if ($config !== '') {
            $this->install($config, $at['site'], 'https://hax.example.edu/web/');
        }
        $this->serve($at);
        $this->assertSame(200, $this->get($at, $page, 'GET', self::EDITOR)['status']);

        if ($config === '' || $iam) {
            // a site without HAXcms has nothing that could run; on HAXiam
            // only the instance's cron runs jobs
            usleep(300000);
            clearstatcache();
            $this->assertSame(array(), glob($this->workDir . '/{www,www/odl,iam/users/*,iam/cores/*}/{_config/,}schedules', GLOB_BRACE));
            $this->assertSame(array(), $this->mail());
            return;
        }

        // the jobs are known now, and wait for their time
        $this->waitForTheRun($config);
        $keys = array('site/demo:fx-post:breaks', 'site/demo:fx-post:post', 'site/demo:fx-post:slow');
        $jobs = $this->jobs($config);
        ksort($jobs);
        $this->assertSame($keys, array_keys($jobs));
        $this->assertSame(array(), array_column($jobs, 'last'));

        // a page from the page cache starts nothing
        $this->get($at, $page);
        $this->makeDue($config, array($keys[1]));
        $this->assertSame('HIT', $this->get($at, $page)['headers']['x-haxcms-page-cache']);
        usleep(300000);
        $this->assertSame(array(), $this->mail());

        // here the page is on its way before it could be finished first, so a
        // visitor's request starts nothing, and never waits for a job
        $this->assertSame(200, $this->get($at, $at['base'] . 'two?fresh=1')['status']);
        usleep(300000);
        $this->assertSame(array(), $this->mail());

        // an editor's does; missed for years, the job runs once
        $answer = $this->get($at, $at['base'] . 'two?fresh=2', 'GET', self::EDITOR);
        $this->assertSame(200, $answer['status']);
        $this->assertStringContainsString('body of two', $answer['body']);
        $this->assertMail(array('https://hax.example.edu/web/' . (isset($at['one']) ? '' : 'sites/demo/') . 'two/child'));
        $this->waitForTheRun($config);
        $this->assertTrue($this->jobs($config)[$keys[1]]['ok']);
        $this->assertGreaterThan(microtime(true) * 1000, $this->jobs($config)[$keys[1]]['next']);
        $this->get($at, $at['base'] . 'two?fresh=3', 'GET', self::EDITOR);
        $this->waitForTheRun($config);
        $this->assertCount(1, $this->mail());

        // one job for each of an editor's requests
        $this->makeDue($config, array($keys[0], $keys[2]));
        $this->get($at, $at['base'] . 'two?fresh=4', 'GET', self::EDITOR);
        $this->waitForTheRun($config);
        $this->assertCount(2, array_column($this->jobs($config), 'last'));
    }

    public function testNothingRunsBeforeHAXcmsIsInstalled(): void
    {
        $at = $this->layout('multi-site');
        $this->prepare();
        $this->serve($at);
        $this->assertSame(200, $this->get($at, $at['base'] . 'two', 'GET', self::EDITOR)['status']);
        usleep(300000);
        $this->assertDirectoryDoesNotExist($this->workDir . '/haxcms/_config/schedules');
        list($code, , $said) = $this->cron($this->workDir . '/haxcms');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('not installed', $said);
    }

    /** No mail server set up: the job itself is fine, and nothing waits to be sent later. */
    public function testWithoutAMailServerNothingIsSentOrKept(): void
    {
        $at = $this->layout('multi-site');
        $this->prepare();
        $config = $this->configOf($at);
        $this->install($config, $at['site']);
        $core = $this->workDir . '/haxcms';
        $this->assertSame(0, $this->cron($core)[0]);
        $this->makeDue($config, array('site/demo:fx-post:post'));
        $this->assertSame(array('site/demo:fx-post:post'), $this->cron($core)[1]['ran']);
        $this->assertSame(array(), $this->mail());
        $this->assertDirectoryDoesNotExist("$config/settings/mailQueue");
        $this->assertArrayNotHasKey('core:mail', $this->jobs($config));
    }

    // ---------- cron ----------

    /**
     * The HAXcms cron runs jobs for: its core, its _config, what comes before a
     * job's key in what the script prints, and how its site's jobs start.
     */
    private function installed(string $kind): array
    {
        $this->prepare();
        if ($kind === 'HAXiam') {
            list($root) = $this->makeHaxiam('bto108');
            $this->makeHaxiam('ada@example.edu');
            // someone else's site, shared into this space
            symlink('../../bto108/_sites/demo', "$root/users_sites/ada@example.edu/_sites/theirs");
            file_put_contents("$root/_iamConfig/HAXcmsConfig.php", "\n\$HAXCMS->config->mail = " . var_export($this->mailSettings('https://iam.example.edu/'), true) . ";\n", FILE_APPEND);
            foreach (array('bto108', 'ada@example.edu') as $user) {
                $this->install("$root/users/$user/_config", "$root/users_sites/$user/_sites/demo", 'https://never-used.example.edu/');
            }
            return array('core' => glob("$root/cores/*")[0], 'config' => "$root/users/bto108/_config", 'space' => 'bto108/', 'job' => 'site/demo:fx-post:');
        }
        list($root, $site) = $this->makeMultisite();
        if ($kind === 'one site') {
            // as in a container for one site: the site is the HAXcms folder itself
            foreach (scandir($site) as $entry) {
                $entry[0] === '.' || $entry === 'wc-registry.json' || rename("$site/$entry", "$root/$entry");
            }
            $this->rrmdir($site);
        }
        $this->install("$root/_config", $kind === 'one site' ? $root : $site, 'https://hax.example.edu/courses/');
        return array('core' => $root, 'config' => "$root/_config", 'space' => '', 'job' => $kind === 'one site' ? 'site:fx-post:' : 'site/demo:fx-post:');
    }

    public static function kinds(): array
    {
        return array(
            'many sites' => array('many sites', array('https://hax.example.edu/courses/sites/demo/two/child')),
            'one site' => array('one site', array('https://hax.example.edu/courses/two/child')),
            'HAXiam' => array('HAXiam', array(
                'https://iam.example.edu/bto108/sites/demo/two/child',
                'https://iam.example.edu/ada%40example.edu/sites/demo/two/child',
            )),
        );
    }

    /** Due, missed many times, failing: with a mail server that is away, and back. */
    #[DataProvider('kinds')]
    public function testCronRunsWhatIsDue(string $kind, array $links): void
    {
        $at = $this->installed($kind);
        $spaces = $kind === 'HAXiam' ? array('bto108', 'ada@example.edu') : array('');
        list($code, $result, $said) = $this->cron($at['core']);
        $this->assertSame(array(0, array()), array($code, $result['ran']), $said);
        foreach ($spaces as $space) {
            $config = $space === '' ? $at['config'] : dirname($at['config'], 2) . "/$space/_config";
            // a site shared into a space runs in its owner's
            $this->assertCount(3, $this->jobs($config));
            $this->makeDue($config, array($at['job'] . 'post', $at['job'] . 'breaks'));
        }
        list($code, $result, $said) = $this->cron($at['core']);
        $this->assertSame(1, $code);
        $prefixed = function ($job) use ($spaces, $at) {
            return array_map(function ($space) use ($job, $at) {
                return ($space === '' ? '' : "$space/") . $at['job'] . $job;
            }, $spaces);
        };
        $this->assertEqualsCanonicalizing($prefixed('post'), $result['ran'], $said);
        $this->assertEqualsCanonicalizing($prefixed('breaks'), $result['failed']);
        $this->assertMail($links);
        $broken = $this->jobs($at['config'])[$at['job'] . 'breaks'];
        $this->assertSame(array('no luck', 1), array($broken['error'], $broken['fails']));
        // nothing is due, so nothing runs
        $this->assertSame(array(), $this->cron($at['core'])[1]['ran']);
        $this->assertCount(count($links), $this->mail());
    }

    #[DataProvider('kinds')]
    public function testMailWaitsForAServerThatIsAway(string $kind, array $links): void
    {
        $at = $this->installed($kind);
        $this->cron($at['core']);
        $this->makeDue($at['config'], array($at['job'] . 'post'));
        proc_terminate($this->mailServer);
        proc_close($this->mailServer);
        $this->assertSame(array($at['space'] . $at['job'] . 'post'), $this->cron($at['core'])[1]['ran']);
        $this->assertCount(1, glob($at['config'] . '/settings/mailQueue/*.json'));

        // back, at the same address
        $file = dirname(__DIR__) . '/fixtures/smtp-server.php';
        $this->mailServer = proc_open(array(PHP_BINARY, $file, $this->workDir . '/mail', 'mailer', self::PASSWORD, (string) $this->mailPort), array(1 => array('pipe', 'w')), $pipes);
        $this->assertSame($this->mailPort, (int) fgets($pipes[1]));
        // the job for it is there at the next check, and runs at its time
        $this->makeDue($at['config'], array());
        $this->cron($at['core']);
        $this->makeDue($at['config'], array('core:mail'));
        $this->assertSame(array($at['space'] . 'core:mail'), $this->cron($at['core'])[1]['ran']);
        $this->assertMail(array($links[0]));
        $this->assertSame(array(), glob($at['config'] . '/settings/mailQueue/*.json'));
        $this->assertArrayNotHasKey('core:mail', $this->jobs($at['config']));
    }

    /** On HAXiam the instance's server sends, whatever is on in a space. */
    #[DataProvider('kinds')]
    public function testMailGoesOutThroughThePluginAnAdministratorPicked(string $kind, array $links): void
    {
        $at = $this->installed($kind);
        // a plugin that sends: it writes what it is given to a file
        $dir = $this->workDir . '/plugins/fx-service';
        mkdir("$dir/src/php", 0777, true);
        file_put_contents("$dir/plugin.yaml", 'specVersion: "0.1.0"
id: fx-service
uuid: 2c0a3b52-52d5-4d8f-9a53-0a3f1a4c7d21
title: fx-service
description: Sends mail in the deployment tests.
version: 0.1.0
runtimes: [php]
entry: { php: src/php/Plugin.php }
implements: [mail.transport]
');
        file_put_contents("$dir/src/php/Plugin.php", '<?php
class FxServicePlugin {
  public function mailTransportSend($ctx, $message) {
    file_put_contents(getenv("HAX_TEST_SENT"), json_encode($message) . "\n", FILE_APPEND);
    return ["ok" => true];
  }
}
');
        $this->serverEnv['HAX_TEST_SENT'] = $this->workDir . '/sent';
        $haxcms = (object) array('configDirectory' => $at['config']);
        HAXCMSMail::saveSettings($haxcms, array_merge(HAXCMSMail::readSettings($haxcms), array('transport' => 'fx-service')));
        $this->cron($at['core']);
        $this->makeDue($at['config'], array($at['job'] . 'post'));
        $this->assertSame(array($at['space'] . $at['job'] . 'post'), $this->cron($at['core'])[1]['ran']);
        if ($kind === 'HAXiam') {
            $this->assertMail(array($links[0]));
            $this->assertFileDoesNotExist($this->workDir . '/sent');
            return;
        }
        $sent = file($this->workDir . '/sent', FILE_IGNORE_NEW_LINES);
        $this->assertCount(1, $sent);
        $message = json_decode($sent[0], true);
        $this->assertSame(array('ada@example.edu', $links[0]), array($message['to'], trim($message['text'])));
        $this->assertSame(array(), $this->mail());
    }

    #[DataProvider('kinds')]
    public function testARunLeavesWhileAnotherIsGoing(string $kind): void
    {
        $at = $this->installed($kind);
        $this->cron($at['core']);
        $this->makeDue($at['config'], array($at['job'] . 'post'));
        $lock = fopen($at['config'] . '/schedules/run.lock', 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        list($code, $result) = $this->cron($at['core']);
        $this->assertSame(array(0, array()), array($code, $result['ran']));
        flock($lock, LOCK_UN);
        $this->makeDue($at['config'], array($at['job'] . 'post'));
        $this->assertSame(array($at['space'] . $at['job'] . 'post'), $this->cron($at['core'])[1]['ran']);
        $this->assertCount(1, $this->mail());
    }

    /** PHP ends the whole run when a job is over its time: it counts as failed, is not tried at once, and the rest runs next time. */
    #[DataProvider('kinds')]
    public function testAJobOverItsTimeOrARunThatDiedIsAFailureAndStopsNoOther(string $kind): void
    {
        $at = $this->installed($kind);
        $this->cron($at['core']);
        touch($at['config'] . '/slow');
        $this->makeDue($at['config'], array($at['job'] . 'slow'));
        list($code, $result) = $this->cron($at['core']);
        $this->assertNotSame(0, $code);
        $kind !== 'HAXiam' || $this->assertSame(array('bto108'), $result['broken']);
        $this->assertArrayHasKey('started', $this->jobs($at['config'])[$at['job'] . 'slow']);

        $this->makeDue($at['config'], array($at['job'] . 'post'));
        list($code, $result, $said) = $this->cron($at['core']);
        $this->assertSame(array(0, array($at['space'] . $at['job'] . 'post')), array($code, $result['ran']), $said);
        $slow = $this->jobs($at['config'])[$at['job'] . 'slow'];
        $this->assertSame(array(false, 1, 'stopped before it finished'), array($slow['ok'], $slow['fails'], $slow['error']));
        $this->assertGreaterThan(microtime(true) * 1000, $slow['next']);
        $this->assertCount(1, $this->mail());
    }

    public static function kindsThatKeepAnswers(): array
    {
        // a site that is the HAXcms folder itself has nowhere private to keep
        // what people sent, so Forms and Page feedback keep nothing there
        return array_diff_key(self::kinds(), array('one site' => true));
    }

    /** Each plugin HAXcms ships with a job: what its job is there for is done. */
    #[DataProvider('kindsThatKeepAnswers')]
    public function testTheJobsOfThePluginsHAXcmsShipsDoTheirWork(string $kind): void
    {
        $at = $this->installed($kind);
        $this->serverEnv = array();
        $config = $at['config'];
        $site = realpath(dirname($config) . '/_sites/demo');
        $ref = array('siteDirectory' => $site, 'id' => json_decode(file_get_contents("$site/site.json"), true)['id']);
        foreach (array('log', 'views', 'forms', 'page-feedback', 'publish-scheduler') as $id) {
            HAXCMSPluginRecords::markEnabled($config, $ref, $id);
        }
        HAXCMSPluginRecords::saveSettings($config, $ref, 'log', array('maxEntries' => 1));
        HAXCMSPluginRecords::saveSettings($config, $ref, 'page-feedback', array('retentionDays' => 30));
        $put = function ($file, $value) {
            is_dir(dirname($file)) || mkdir(dirname($file), 0777, true);
            file_put_contents($file, json_encode($value));
            return function () use ($file) {
                return json_decode(file_get_contents($file), true);
            };
        };
        $old = time() - 40 * 86400;
        $entry = array('time' => null, 'level' => 'warn', 'plugin' => 'core', 'scope' => 'system');
        $log = $put("$config/systemData/log/entries.json", array('next' => 3, 'items' => array(
            $entry + array('id' => 1, 'message' => 'old'),
            $entry + array('id' => 2, 'message' => 'new'),
        )));
        $data = HAXCMSPluginRecords::siteDataDirectory($config, $ref);
        $this->assertStringStartsWith($config, (string) $data);
        $feedback = $put("$data/page-feedback/feedback.json", array(
            array('id' => 1, 'ts' => $old * 1000, 'page' => 'item-child', 'helpful' => true),
            array('id' => 2, 'ts' => time() * 1000, 'page' => 'item-child', 'helpful' => true),
        ));
        $form = 'aaaaaaaa-0000-4000-8000-00000000000a';
        $put("$site/_config/data/forms/forms.json", array('form' => array($form => array(
            'uuid' => $form, 'title' => 'Shirts', 'keepDays' => 30, 'next' => 2,
            'fields' => array(array('name' => 'f1', 'label' => 'Size', 'type' => 'text')),
        ))));
        $sent = array('form' => $form, 'page' => '', 'pageTitle' => '', 'values' => array('f1' => 'M'));
        $answers = $put("$data/forms/submissions.json", array(
            $sent + array('id' => 's1', 'at' => gmdate('Y-m-d\TH:i:s.000\Z', $old)),
            $sent + array('id' => 's2', 'at' => gmdate('Y-m-d\TH:i:s.000\Z')),
        ));
        $manifest = json_decode(file_get_contents("$site/site.json"), true);
        $manifest['items'][1]['metadata'] = array('published' => false, 'plugins' => array('publish-scheduler' => array('publishAt' => '2026-01-01T00:00:00Z')));
        $manifest['items'][0]['metadata'] = new stdClass();
        $saved = $put("$site/site.json", $manifest);

        list($code, , $said) = $this->cron($at['core']);
        $this->assertSame(0, $code, $said);
        $prefix = substr($at['job'], 0, -strlen('fx-post:'));
        $keys = array($prefix . 'log:rotate', $prefix . 'forms:prune', $prefix . 'page-feedback:prune', $prefix . 'publish-scheduler:publish');
        $this->makeDue($config, $keys);
        list(, $result, $said) = $this->cron($at['core']);
        $this->assertEqualsCanonicalizing(array_map(function ($key) use ($at) {
            return $at['space'] . $key;
        }, $keys), $result['ran'], $said . json_encode($this->jobs($config)));
        $this->assertSame(array('new'), array_column($log()['items'], 'message'));
        $this->assertSame(array(2), array_column($feedback(), 'id'));
        $this->assertSame(array('s2'), array_column($answers(), 'id'));
        $page = array_column($saved()['items'], null, 'id')['item-child'];
        $this->assertTrue($page['metadata']['published']);
        $this->assertTrue(empty($page['metadata']['plugins']['publish-scheduler']['publishAt']));
    }
}
