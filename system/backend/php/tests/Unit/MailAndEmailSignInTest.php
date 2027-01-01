<?php
use PHPUnit\Framework\TestCase;

/**
 * Mail: the SMTP server, an account's email address, and sign-in links sent
 * to it (haxtheweb/issues#3579, haxtheweb/issues#3335).
 * Parity with haxcms-nodejs test/unit/mail-and-email-sign-in.test.cjs.
 *
 *  - nothing is sent until it is set up; setting it up needs a fresh sign-in
 *    check; the password is never sent back and never follows to another
 *    server or over a connection that is not encrypted
 *  - no header can be added; links start with the saved address
 *  - an address counts only once its code came back, within five tries
 *  - asking for a link always gets the same answer, never the link, and is
 *    limited; the link signs in and lets a new password be set
 *  - what plugins send goes out after the answer, is limited apart from
 *    HAXcms's own mail, and links to the site on this install
 *  - none of it exists on HAXiam
 */
class MailAndEmailSignInTest extends TestCase
{
    const SECRET = 'mail server word';
    private $haxcms;
    private $tmp;
    private $saved;
    private $sent = array();
    private $server = null;

    protected function setUp(): void
    {
        $this->saved = array($_SERVER, $_COOKIE, $GLOBALS['HAXCMS'] ?? null, ini_get('error_log'));
        $this->tmp = sys_get_temp_dir() . '/haxcms_mail_' . uniqid();
        mkdir($this->tmp . '/cache', 0777, true);
        ini_set('error_log', $this->tmp . '/error.log');
        $h = (new ReflectionClass(HAXCMS::class))->newInstanceWithoutConstructor();
        $h->privateKey = 'pk';
        $h->refreshPrivateKey = 'rpk';
        $h->salt = 's';
        $h->config = new stdClass();
        $h->config->security = new stdClass();
        $h->config->security->magicLink = (object) array('enabled' => true);
        $h->user = (object) array('name' => 'the owner', 'password' => password_hash('x', PASSWORD_DEFAULT));
        $h->superUser = clone $h->user;
        $h->configDirectory = $this->tmp;
        $h->basePath = '/';
        $this->haxcms = $h;
        $GLOBALS['HAXCMS'] = $h;
        $GLOBALS['HAXCMS_REAUTHENTICATION_TEST_CAPTURE'] = true;
        $_COOKIE = array();
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        $_SERVER['HTTP_HOST'] = 'evil.example.test';
        $_SERVER['REMOTE_ADDR'] = '198.51.100.7';
        unset($_SERVER['HTTP_ACCEPT_LANGUAGE'], $_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_SEC_FETCH_SITE'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $h->getJWT('the owner');
        $_SERVER['HTTP_X_HAXCMS_USER_TOKEN'] = $h->getRequestToken('the-owner');
        $this->sent = array();
        HAXCMSMail::$capture = function ($message) {
            $this->sent[] = $message;
        };
    }

    protected function tearDown(): void
    {
        HAXCMSMail::$capture = null;
        HAXCMSScheduler::$clock = null;
        if ($this->server) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        list($_SERVER, $_COOKIE, $haxcms, $log) = $this->saved;
        ini_set('error_log', (string) $log);
        if ($haxcms !== null) {
            $GLOBALS['HAXCMS'] = $haxcms;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        unset($GLOBALS['HAXCMS_REAUTHENTICATION_TEST_CAPTURE']);
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tmp, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->tmp);
    }

    private static function settings($change = array())
    {
        return array_merge(array(
            'host' => 'smtp.example.test',
            'port' => 587,
            'security' => 'starttls',
            'username' => 'mailer',
            'password' => self::SECRET,
            'fromAddress' => 'hax@example.test',
            'fromName' => 'Our HAX',
            'address' => 'https://hax.example.test/web/',
        ), $change);
    }

    /** One request; with a scope it carries a fresh nonce for it. */
    private function call($route, $method, $body = array(), $scope = '')
    {
        unset($_SERVER['HTTP_X_HAXCMS_REAUTHENTICATION']);
        if ($scope !== '') {
            $made = HAXCMSReauthentication::issue($this->haxcms, 'the-owner', $scope);
            $_SERVER['HTTP_X_HAXCMS_REAUTHENTICATION'] = $made['nonce'];
        }
        $file = strpos($route, 'v1/user/') === 0 ? 'account' : 'mail';
        $handler = include dirname(__DIR__, 2) . '/lib/systemRoutes/v1/' . $file . '.php';
        $context = new stdClass();
        $context->method = $method;
        $context->body = json_decode(json_encode($body), true);
        $context->rawBody = '';
        $context->routeSuffix = $route;
        $context->apiBasePath = '/system/api/v1';
        return $handler($context);
    }

    private function save($change = array(), $scope = 'system.mail')
    {
        return $this->call('v1/configuration/mail', 'PATCH', array('mailSettings' => self::settings($change)), $scope);
    }

    private function codeIn($message)
    {
        preg_match('/^[0-9]{6}$/m', $message['text'], $m);
        return $m[0];
    }

    private function confirmEmail($email = 'me@example.test')
    {
        $asked = $this->call('v1/user/email', 'POST', array('email' => $email), 'user.email');
        $this->assertSame(200, $asked['status'], json_encode($asked['body']));
        $done = $this->call('v1/user/email/verify', 'POST', array('code' => $this->codeIn(end($this->sent))));
        $this->assertSame(200, $done['status'], json_encode($done['body']));
    }

    private function ask($username)
    {
        return $this->call('v1/session/magic-link/request', 'POST', array('username' => $username));
    }

    // ---------- settings ----------

    public function testSettingsNeedAFreshSignInCheckAndNeverGiveThePasswordBack(): void
    {
        $this->assertFalse($this->call('v1/configuration/mail', 'GET')['body']['data']['ready']);
        $none = $this->save(array(), '');
        $this->assertSame(403, $none['status']);
        $this->assertSame('system.mail', $none['body']['data']['scope']);
        $done = $this->save();
        $this->assertSame(200, $done['status'], json_encode($done['body']));
        $this->assertTrue($done['body']['data']['ready']);
        $this->assertTrue($done['body']['data']['hasPassword']);
        $this->assertStringNotContainsString(self::SECRET, json_encode($done['body']));
        $file = $this->tmp . '/settings/mailKeys.json';
        $this->assertStringContainsString(self::SECRET, file_get_contents($file));
        $this->assertSame(0, fileperms($file) & 0077);
        $off = $this->call('v1/configuration/mail', 'DELETE', array(), 'system.mail');
        $this->assertFalse($off['body']['data']['ready']);
        $this->assertStringNotContainsString(self::SECRET, file_get_contents($file));
    }

    public function testThePasswordStaysWithTheServerItWasEnteredFor(): void
    {
        $this->save();
        $this->assertSame(200, $this->save(array('password' => '', 'fromName' => 'New'))['status']);
        $this->assertSame(self::SECRET, HAXCMSMail::readSettings($this->haxcms)['password']);
        foreach (array(array('host' => 'evil.example.test'), array('port' => 2525), array('username' => 'someone')) as $change) {
            $res = $this->save($change + array('password' => ''));
            $this->assertSame(400, $res['status']);
            $this->assertSame('password', $res['body']['data']['field']);
        }
    }

    public function testSayWhichFieldIsWrong(): void
    {
        $wrong = array(
            'host' => array('', 'a b', 'http://x', "x\r\ny", '-x'),
            'port' => array(0, 70000, 'x'),
            'security' => array('', 'ssl'),
            'fromAddress' => array('', 'x', 'a@b', "a@b.test\nBcc: c@d.test", 'A <a@b.test>'),
            'fromName' => array("x\r\nBcc: c@d.test", str_repeat('a', 121), 5),
            'replyTo' => array('x'),
            'address' => array('', 'x', 'ftp://a.test', 'https://a:b@c.test', 'https://a.test/?x'),
        );
        foreach ($wrong as $field => $values) {
            foreach ($values as $value) {
                $res = $this->save(array($field => $value));
                $this->assertSame(400, $res['status'], $field . ': ' . $value);
                $this->assertSame($field, $res['body']['data']['field'], $field . ': ' . $value);
            }
        }
        $this->assertSame('security', $this->save(array('security' => 'none'))['body']['data']['field'], 'no password in the clear');
        $this->assertSame(200, $this->save(array('security' => 'none', 'username' => ''))['status'], 'a relay that asks for none');
    }

    public function testATestGoesToASavedAddressWhateverTheRequestSays(): void
    {
        $this->assertSame(409, $this->call('v1/configuration/mail/test', 'POST')['status']);
        $this->save();
        $done = $this->call('v1/configuration/mail/test', 'POST', array('to' => 'x@example.test'));
        $this->assertSame('hax@example.test', $done['body']['data']['sentTo']);
        $this->assertSame('hax@example.test', $this->sent[0]['to']);
        $this->assertSame('Test message from hax.example.test/web', $this->sent[0]['subject']);
    }

    public function testSendingIsLimitedPerRecipientAndTheLogNamesNobody(): void
    {
        $this->save();
        foreach (array(200, 200, 200, 429) as $status) {
            $this->assertSame($status, $this->call('v1/configuration/mail/test', 'POST')['status']);
        }
        $this->assertCount(3, $this->sent);
        $this->assertStringNotContainsString('example', file_get_contents(HAXCMSMail::getLogPath($this->haxcms)));
        file_put_contents(HAXCMSMail::getLogPath($this->haxcms), '{');
        $this->assertSame('limit', HAXCMSMail::send($this->haxcms, 'test', 'z@z.test')['reason']);
    }

    // ---------- a real connection ----------

    private function startServer()
    {
        HAXCMSMail::$capture = null;
        $this->server = proc_open(
            array(PHP_BINARY, dirname(__DIR__) . '/fixtures/smtp-server.php', $this->tmp, 'mailer', self::SECRET),
            array(1 => array('pipe', 'w')),
            $pipes
        );
        return (int) fgets($pipes[1]);
    }

    private static function note($change = array())
    {
        return array_merge(array(
            'plugin' => 'forms',
            'to' => 'ada@example.test',
            'subject' => 'New submission: <Contact>',
            'text' => "Someone sent \"Contact\".\nhttps://hax.example.test/a?b=1&c=2\n\nTo read it:\n\nSee https://hax.example.test",
            'replyTo' => '',
        ), $change);
    }

    public function testAPluginsMessageGoesOutAfterTheAnswerAsTextAndAsEscapedHtml(): void
    {
        $this->save();
        HAXCMSMail::sendLater($this->haxcms, self::note());
        HAXCMSMail::sendLater($this->haxcms, self::note(array('replyTo' => 'ann@example.test')));
        $this->assertCount(0, $this->sent);
        HAXCMSMail::sendWaiting();
        $this->assertCount(2, $this->sent);
        $this->assertSame(array('name' => 'Our HAX', 'address' => 'hax@example.test'), $this->sent[0]['from']);
        $this->assertSame('ada@example.test', $this->sent[0]['to']);
        $this->assertSame('', $this->sent[0]['replyTo']);
        $this->assertSame('ann@example.test', $this->sent[1]['replyTo']);
        $this->assertSame(self::note()['text'] . "\n", $this->sent[0]['text']);
        $this->assertStringContainsString('<title>New submission: &lt;Contact&gt;<', $this->sent[0]['html']);
        $this->assertStringContainsString(
            '<p>Someone sent &quot;Contact&quot;.<br><a href="https://hax.example.test/a?b=1&amp;c=2">https://hax.example.test/a?b=1&amp;c=2</a></p><p>To read it:</p><p>See https://hax.example.test</p>',
            $this->sent[0]['html']
        );
    }

    public function testPluginMailIsCountedApart(): void
    {
        $this->save();
        for ($i = 0; $i < 11; $i++) {
            HAXCMSMail::sendLater($this->haxcms, self::note());
        }
        HAXCMSMail::sendWaiting();
        $this->assertCount(10, $this->sent);
        for ($i = 0; $i < 51; $i++) {
            HAXCMSMail::sendLater($this->haxcms, self::note(array('to' => "p$i@example.test")));
        }
        HAXCMSMail::sendWaiting();
        $this->assertCount(60, $this->sent);
        $this->assertSame(array('ok' => true, 'reason' => ''), HAXCMSMail::send($this->haxcms, 'test', 'ada@example.test'));
        $this->assertStringNotContainsString('example', file_get_contents(HAXCMSMail::getLogPath($this->haxcms)));
    }

    public function testAServerThatIsNotThereIsTriedOnceForWhatIsWaiting(): void
    {
        $this->save();
        $tries = 0;
        HAXCMSMail::$capture = function () use (&$tries) {
            $tries++;
            throw new RuntimeException('no');
        };
        HAXCMSMail::sendLater($this->haxcms, self::note());
        HAXCMSMail::sendLater($this->haxcms, self::note(array('to' => 'b@example.test')));
        HAXCMSMail::sendWaiting();
        $this->assertSame(1, $tries);
        HAXCMSMail::sendLater($this->haxcms, self::note());
        HAXCMSMail::sendWaiting();
        $this->assertSame(2, $tries);
    }

    private function waiting()
    {
        return array_values(preg_grep('/json$/', is_dir($this->tmp . '/settings/mailQueue') ? scandir($this->tmp . '/settings/mailQueue') : array()));
    }

    private $now = 0;

    private function runAt($now)
    {
        $this->now = $now;
        HAXCMSScheduler::$clock = function () {
            return $this->now;
        };
        $root = $this->tmp . '/hax';
        @mkdir($root . '/_sites', 0777, true);
        HAXCMSPluginSystem::configure(array('root' => $root));
        try {
            return HAXCMSScheduler::runDue($this->haxcms, array('plan' => true));
        } finally {
            HAXCMSPluginSystem::configure(array());
        }
    }

    private function mailJob()
    {
        foreach (HAXCMSScheduler::status($this->haxcms)['jobs'] as $job) {
            if ($job['key'] === 'core:mail') {
                return $job;
            }
        }
        return null;
    }

    public function testAServerThatIsNotThereIsAskedAgainUntilItIsAndNothingIsLost(): void
    {
        $minute = 60000;
        $this->save();
        $down = true;
        $tries = 0;
        HAXCMSMail::$capture = function ($message) use (&$tries, &$down) {
            $tries++;
            if ($down) {
                throw new RuntimeException('no');
            }
            $this->sent[] = $message;
        };
        $this->assertFalse(HAXCMSMail::hasQueued($this->haxcms));
        HAXCMSMail::sendLater($this->haxcms, self::note());
        HAXCMSMail::sendLater($this->haxcms, self::note(array('to' => 'b@example.test', 'language' => 'de')));
        HAXCMSMail::sendWaiting();
        $start = (int) (microtime(true) * 1000);
        $this->assertCount(2, $this->waiting());
        $file = $this->tmp . '/settings/mailQueue/' . $this->waiting()[0];
        $this->assertSame(0600, fileperms($file) & 0777);
        $this->assertSame(0700, fileperms(dirname($file)) & 0777);
        $this->runAt($start);
        $at = $this->mailJob()['next'];
        $this->assertLessThanOrEqual(5 * $minute, $at - $start);
        $this->assertSame(array('core:mail'), $this->runAt($at)['failed']);
        $this->assertSame(2, $tries, 'once for all that wait');
        $this->assertSame('the mail server could not be reached', $this->mailJob()['error']);
        $this->assertSame($at + 5 * $minute, $this->mailJob()['next']);
        $at = $this->mailJob()['next'];
        $this->runAt($at);
        $this->assertSame($at + 15 * $minute, $this->mailJob()['next']);
        $down = false;
        $this->assertSame(array('core:mail'), $this->runAt($this->mailJob()['next'])['ran']);
        $this->assertSame(array('ada@example.test', 'b@example.test'), array_column($this->sent, 'to'));
        $this->assertStringContainsString('lang="de"', implode('', array_column($this->sent, 'html')));
        // nothing waits, so there is no job either
        $this->assertSame(array(), $this->waiting());
        $this->assertNull($this->mailJob());
    }

    public function testWhatWaitsIsOverAfterThreeDaysAndGoneWhenMailIsTurnedOff(): void
    {
        $hour = 3600000;
        $this->save();
        HAXCMSMail::$capture = function () {
            throw new RuntimeException('Failed to authenticate');
        };
        HAXCMSMail::sendLater($this->haxcms, self::note());
        HAXCMSMail::sendWaiting();
        $start = (int) (microtime(true) * 1000);
        $this->now = $start + 71 * $hour;
        HAXCMSScheduler::$clock = function () {
            return $this->now;
        };
        try {
            HAXCMSMail::sendQueued($this->haxcms);
            $this->fail('it says so');
        } catch (RuntimeException $e) {
            $this->assertSame('the mail server refused the user name or password', $e->getMessage());
        }
        $this->assertCount(1, $this->waiting());
        $this->now = $start + 73 * $hour;
        HAXCMSMail::sendQueued($this->haxcms);
        $this->assertSame(array(), $this->waiting());
        HAXCMSMail::sendLater($this->haxcms, self::note());
        HAXCMSMail::sendWaiting();
        $this->assertCount(1, $this->waiting());
        $this->call('v1/configuration/mail', 'DELETE', array(), 'system.mail');
        $this->assertSame(array(), $this->waiting());
    }

    public function testAMailboxThatSaysNotNowWaitsOnItsOwnAndOneThatSaysNoDoesNot(): void
    {
        $this->save();
        $full = true;
        $sent = array();
        HAXCMSMail::$capture = function ($message) use (&$full, &$sent) {
            if ($message['to'] === 'gone@example.test' || ($full && $message['to'] === 'full@example.test')) {
                throw new \Symfony\Component\Mailer\Exception\UnexpectedResponseException('no', $message['to'] === 'gone@example.test' ? 550 : 452);
            }
            $sent[] = $message['to'];
        };
        foreach (array('full', 'gone', 'ada') as $to) {
            HAXCMSMail::sendLater($this->haxcms, self::note(array('to' => "$to@example.test")));
        }
        HAXCMSMail::sendWaiting();
        $this->assertSame(array('ada@example.test'), $sent);
        $this->assertCount(1, $this->waiting());
        $start = $this->now = (int) (microtime(true) * 1000);
        HAXCMSScheduler::$clock = function () {
            return $this->now;
        };
        HAXCMSMail::sendQueued($this->haxcms);
        $full = false;
        $this->now = $start + 240000;
        HAXCMSMail::sendQueued($this->haxcms);
        $this->assertCount(1, $sent, 'it is not asked before its time');
        $this->now = $start + 300000;
        HAXCMSMail::sendQueued($this->haxcms);
        $this->assertSame(array('ada@example.test', 'full@example.test'), $sent);
        $this->assertSame(array(), $this->waiting());
    }

    public function testWhatIsOverTheLimitWaitsForItsTurnUpTo200Messages(): void
    {
        $this->save();
        for ($i = 0; $i < 12; $i++) {
            HAXCMSMail::sendLater($this->haxcms, self::note());
        }
        HAXCMSMail::sendWaiting();
        $this->assertCount(10, $this->sent);
        $this->assertCount(2, $this->waiting());
        HAXCMSMail::sendQueued($this->haxcms);
        $this->assertCount(2, $this->waiting());
        unlink(HAXCMSMail::getLogPath($this->haxcms));
        HAXCMSMail::sendQueued($this->haxcms);
        $this->assertCount(12, $this->sent);
        $this->assertCount(0, $this->waiting());
        HAXCMSMail::$capture = function () {
            throw new RuntimeException('no');
        };
        for ($i = 0; $i < 205; $i++) {
            HAXCMSMail::sendLater($this->haxcms, self::note());
        }
        HAXCMSMail::sendWaiting();
        $this->assertCount(200, $this->waiting());
    }

    public function testAPluginsWrongAddressOrLineBreakIsNeverSent(): void
    {
        $this->save();
        HAXCMSMail::sendLater($this->haxcms, self::note(array('to' => "ada@example.test\nBcc: e@e.test")));
        HAXCMSMail::sendLater($this->haxcms, self::note(array('replyTo' => "a@b.test\r\nBcc: e@e.test")));
        HAXCMSMail::sendLater($this->haxcms, self::note(array('subject' => "Hi\r\nBcc: e@e.test")));
        HAXCMSMail::sendWaiting();
        $this->assertCount(0, $this->sent);
    }

    public function testLinksStartWithTheSavedAddressAndTheSitesFolder(): void
    {
        $this->haxcms->sitesDirectory = 'sites';
        $this->assertSame('', HAXCMSMail::siteAddress($this->haxcms, 'club'));
        $this->save();
        $this->assertSame('https://hax.example.test/web/sites/club/', HAXCMSMail::siteAddress($this->haxcms, 'club'));
        $this->assertSame('https://hax.example.test/web/', HAXCMSMail::siteAddress($this->haxcms));
        // one site at the web root
        $GLOBALS['HAXcmsInDocker'] = true;
        try {
            $this->assertSame('https://hax.example.test/web/', HAXCMSMail::siteAddress($this->haxcms, 'club'));
        } finally {
            unset($GLOBALS['HAXcmsInDocker']);
        }
    }

    public function testAPluginSendsThroughTheInstallsServerAndOnHaxiamTheInstances(): void
    {
        require_once dirname(__DIR__, 2) . '/lib/plugins/HAXCMSPluginSystem.php';
        $this->save();
        $dir = $this->tmp . '/fx-mail';
        mkdir($dir . '/config', 0777, true);
        mkdir($dir . '/src/php', 0777, true);
        file_put_contents($dir . '/plugin.yaml', "specVersion: \"0.1.0\"\nid: fx-mail\nuuid: 2c0a3b52-52d5-4d8f-9a53-0a3f1a4c7d11\ntitle: fx-mail\ndescription: Test.\nversion: 0.1.0\nruntimes: [php]\nentry:\n  php: src/php/Plugin.php\nsettings: config/settings.schema.json\ncapabilities: [\"mail:send\"]\n");
        file_put_contents($dir . '/config/settings.schema.json', '{"configure":[{"property":"notify","title":"Who","inputMethod":"textfield","x-mail-recipients":true}]}');
        file_put_contents($dir . '/src/php/Plugin.php', '<?php if (!class_exists("FxMailPlugin")) { class FxMailPlugin {} }');
        $service = (new ReflectionMethod(HAXCMSPluginSystem::class, 'mailService'))->invoke(null);
        $host = new HAXCMSPluginHost(array('manifest' => null, 'root' => $this->tmp, 'configDir' => $this->tmp, 'version' => '26.10.1', 'mail' => $service));
        $host->load(array($dir), array('settings' => array('fx-mail' => array('notify' => 'ada@example.test'))));
        $message = array('to' => array('setting' => 'notify'), 'subject' => 'Hi', 'text' => 'Hi');
        $this->assertSame(array('queued' => 1), $host->sendMailFor($host->get('fx-mail'), $message));
        HAXCMSMail::sendWaiting();
        $this->assertCount(1, $this->sent);
        $this->haxcms->config->iam = true;
        $this->assertSame(array('queued' => 0, 'reason' => 'off'), $host->sendMailFor($host->get('fx-mail'), $message));
        // the instance's own config is what turns it on
        $this->haxcms->config->mail = self::instance();
        $this->assertSame(array('queued' => 1), $host->sendMailFor($host->get('fx-mail'), $message));
        HAXCMSMail::sendWaiting();
        $this->assertCount(2, $this->sent);
        $this->assertSame(array('name' => 'Campus HAX', 'address' => 'hax@campus.example'), $this->sent[1]['from']);
    }

    private static function instance($change = array())
    {
        return array_merge(array(
            'host' => 'smtp.campus.example',
            'username' => 'hax',
            'password' => 'instance-secret',
            'fromAddress' => 'hax@campus.example',
            'fromName' => 'Campus HAX',
            'address' => 'https://iam.campus.example/',
        ), $change);
    }

    public function testOnHaxiamOnlyTheInstanceSetsMailAndOnlyForPlugins(): void
    {
        // a server someone saved in their own _config is never used there
        $this->save();
        $this->haxcms->config->iam = true;
        $this->assertFalse(HAXCMSMail::isAvailableToPlugins($this->haxcms));
        $this->haxcms->config->mail = self::instance();
        $this->assertTrue(HAXCMSMail::isAvailableToPlugins($this->haxcms));
        $note = self::note();
        $this->assertSame(array('ok' => true, 'reason' => ''), HAXCMSMail::sendForPlugin($this->haxcms, $note));
        $this->assertSame('hax@campus.example', $this->sent[0]['from']['address']);
        // HAXcms's own mail, its settings and sign-in links stay off
        $this->assertFalse(HAXCMSMail::isAvailable($this->haxcms));
        $this->assertSame('off', HAXCMSMail::send($this->haxcms, 'test', 'ada@example.test')['reason']);
        $this->assertFalse(HAXCMSAccountEmail::canSendLinks($this->haxcms));
        $this->assertStringNotContainsString('campus', (string) json_encode(HAXCMSMail::describe($this->haxcms)));
        // and nothing of the instance's is written into a person's _config
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->haxcms->configDirectory, FilesystemIterator::SKIP_DOTS)) as $file) {
            $this->assertDoesNotMatchRegularExpression('/campus|instance-secret/', (string) file_get_contents($file->getPathname()));
        }
    }

    public function testAWrongInstanceSettingTurnsMailOff(): void
    {
        $this->haxcms->config->iam = true;
        $log = ini_set('error_log', $this->tmp . '/php.log');
        try {
            foreach (array(
                array('host' => ''),
                array('password' => ''),
                array('security' => 'none'),
                array('fromAddress' => "hax@campus.example\nBcc: e@e.test"),
                array('address' => 'iam.campus.example'),
            ) as $change) {
                $this->haxcms->config->mail = (object) self::instance($change);
                $this->assertFalse(HAXCMSMail::isAvailableToPlugins($this->haxcms), (string) json_encode($change));
            }
            $this->haxcms->config->mail = (object) self::instance();
            $this->assertTrue(HAXCMSMail::isAvailableToPlugins($this->haxcms));
        } finally {
            ini_set('error_log', (string) $log);
        }
        $this->assertStringNotContainsString('instance-secret', (string) @file_get_contents($this->tmp . '/php.log'));
    }

    public function testTheInstancesMailIsNotReadOutsideHaxiam(): void
    {
        $this->haxcms->config->mail = self::instance();
        $this->assertFalse(HAXCMSMail::isAvailableToPlugins($this->haxcms));
    }

    /** In a process of its own, as a person's space is known by the folder HAXcms runs in. */
    public function testOnHaxiamALinkHasThePersonsNameAndTheEditingHost(): void
    {
        $config = self::instance();
        unset($config['address']);
        $code = 'define("HAXCMS_ROOT", "/srv/haxiam/users/ada@campus.example");'
            . 'define("IAM_PROTOCOL", "https://"); define("IAM_EMPOWERED", "iam"); define("IAM_BASE_DOMAIN", "hax.campus.example");'
            . 'require ' . var_export(dirname(__DIR__, 2) . '/lib/HAXCMSMail.php', true) . ';'
            . '$h = (object) array("sitesDirectory" => "sites", "configDirectory" => "/none", "config" => (object) array("iam" => true, "mail" => ' . var_export($config, true) . '));'
            . 'echo HAXCMSMail::siteAddress($h, "club");';
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $out);
        $this->assertSame('https://iam.hax.campus.example/ada%40campus.example/sites/club/', implode("\n", $out));
    }

    /** In a process of its own: here the mail class is loaded already, on a server the plugin system loads it. */
    public function testThePluginSystemLoadsTheMailServiceItself(): void
    {
        $code = 'define("HAXCMS_ROOT", ' . var_export($this->tmp, true) . ');'
            . 'require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';'
            . 'require ' . var_export(dirname(__DIR__, 2) . '/lib/plugins/HAXCMSPluginSystem.php', true) . ';'
            . '$m = (new ReflectionMethod("HAXCMSPluginSystem", "mailService"))->invoke(null);'
            . 'echo json_encode([$m["ready"](), $m["base"]("club")]);';
        exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code) . ' 2>&1', $out, $status);
        $this->assertSame('[false,""]', implode("\n", $out));
        $this->assertSame(0, $status);
    }

    public function testAMessageArrivesWithBothParts(): void
    {
        $port = $this->startServer();
        $this->save(array('host' => '127.0.0.1', 'port' => $port, 'security' => 'none'));
        $res = $this->call('v1/configuration/mail/test', 'POST');
        $this->assertSame(200, $res['status'], json_encode($res['body']));
        $raw = file_get_contents($this->tmp . '/message-1.txt');
        $this->assertMatchesRegularExpression('/^From: Our HAX <hax@example\.test>$/m', $raw);
        $this->assertStringContainsString('text/plain', $raw);
        $this->assertStringContainsString('text/html', $raw);
        $this->save(array('host' => '127.0.0.1', 'port' => $port, 'security' => 'none', 'password' => 'wrong'));
        $no = $this->call('v1/configuration/mail/test', 'POST');
        $this->assertSame('The mail server refused the user name or password', $no['body']['data']['message']);
    }

    public function testAServerThatOffersNoEncryptionGetsNothing(): void
    {
        $port = $this->startServer();
        $this->save(array('host' => '127.0.0.1', 'port' => $port));
        $res = $this->call('v1/configuration/mail/test', 'POST');
        $this->assertSame(502, $res['status']);
        $this->assertStringContainsString('secure connection', $res['body']['data']['message']);
        $this->assertFileDoesNotExist($this->tmp . '/message-1.txt');
    }

    public function testAServerThatIsNotThere(): void
    {
        HAXCMSMail::$capture = null;
        $this->save(array('host' => '127.0.0.1', 'port' => 1, 'security' => 'none'));
        $res = $this->call('v1/configuration/mail/test', 'POST');
        $this->assertSame('The mail server could not be reached', $res['body']['data']['message']);
    }

    // ---------- the address ----------

    public function testAnAddressCountsOnceItsCodeCameBack(): void
    {
        $body = array('email' => 'me@example.test');
        $this->assertSame(409, $this->call('v1/user/email', 'POST', $body, 'user.email')['status'], 'mail is not set up');
        $this->save();
        $this->assertSame('user.email', $this->call('v1/user/email', 'POST', $body)['body']['data']['scope']);
        $this->assertCount(0, $this->sent);
        $this->assertSame(400, $this->call('v1/user/email', 'POST', array('email' => 'me'), 'user.email')['status']);
        $asked = $this->call('v1/user/email', 'POST', $body, 'user.email');
        $this->assertSame(array('email' => '', 'pending' => 'me@example.test', 'suggested' => '', 'mailReady' => true), $asked['body']['data']);
        $code = $this->codeIn($this->sent[0]);
        $this->assertStringNotContainsString($code, json_encode(json_decode(file_get_contents(HAXCMSAccountEmail::getStorePath($this->haxcms)), true)['accounts']['the owner']['pending']['email']));
        $this->assertFalse(HAXCMSAccountEmail::canSendLinks($this->haxcms));
        $done = $this->call('v1/user/email/verify', 'POST', array('code' => substr($code, 0, 3) . ' ' . substr($code, 3)));
        $this->assertSame('me@example.test', $done['body']['data']['email']);
        $this->assertTrue(HAXCMSAccountEmail::canSendLinks($this->haxcms));
        $this->assertSame('', $this->call('v1/user/email', 'DELETE', array(), 'user.email')['body']['data']['email']);
        $this->assertFalse(HAXCMSAccountEmail::canSendLinks($this->haxcms));
    }

    public function testACodeTakesFiveTriesAnd15MinutesAndTheOldAddressStaysUntilThen(): void
    {
        $this->save();
        $this->confirmEmail('old@example.test');
        $this->call('v1/user/email', 'POST', array('email' => 'new@example.test'), 'user.email');
        $code = $this->codeIn(end($this->sent));
        $this->assertFalse(HAXCMSAccountEmail::confirm($this->haxcms, 'the owner', $code, time() + 960));
        $wrong = $code === '000000' ? '000001' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse(HAXCMSAccountEmail::confirm($this->haxcms, 'the owner', $wrong));
        }
        $this->assertFalse(HAXCMSAccountEmail::confirm($this->haxcms, 'the owner', $code));
        $this->assertSame('old@example.test', HAXCMSAccountEmail::describe($this->haxcms, 'the owner')['email']);
    }

    // ---------- the link ----------

    public function testALinkStartsWithTheSavedAddressAndSignsIn(): void
    {
        $this->save();
        $this->confirmEmail();
        $res = $this->ask('the owner');
        $this->assertSame(202, $res['status']);
        $message = end($this->sent);
        $this->assertSame('me@example.test', $message['to']);
        $this->assertSame(1, preg_match('#^https://hax\.example\.test/web/system/api/v1/session/magic-link\?token=(\S+)$#m', $message['text'], $m));
        $this->assertStringNotContainsString($m[1], json_encode($res['body']));
        $used = MagicLinkService::consume($this->haxcms, $m[1]);
        $this->assertTrue($used['ok']);
        $this->assertSame('the owner', $used['user']);
    }

    public function testMessagesAreInTheLanguageOfWhoeverAskedElseEnglish(): void
    {
        $this->save();
        $test = function ($language) {
            $_SERVER['HTTP_ACCEPT_LANGUAGE'] = $language;
            $this->call('v1/configuration/mail/test', 'POST');
        };
        $test('fr-CA,fr;q=0.9,en;q=0.8');
        $this->assertSame('Message de test de hax.example.test/web', $this->sent[0]['subject']);
        $this->assertStringContainsString('<html lang="fr" dir="ltr">', $this->sent[0]['html']);
        // the first one HAXcms has; a name that is no language is never a path
        $test('../en, xx-YY, ' . str_repeat('a', 40) . ', he;q=0.1');
        $this->assertStringContainsString('<html lang="he" dir="rtl">', $this->sent[1]['html']);
        $test('*');
        $this->assertStringContainsString('<html lang="en" dir="ltr">', $this->sent[2]['html']);
        $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'de';
        $this->confirmEmail();
        $this->assertSame(1, preg_match('/^[0-9]{6} ist Ihr Code/', $this->sent[3]['subject']));
        $_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'ja';
        $this->ask('the owner');
        $this->assertStringContainsString('サインイン', $this->sent[4]['text']);
        $this->assertSame(1, preg_match('#^https:\S+magic-link\?token=\S+$#m', $this->sent[4]['text']));
    }

    public function testEveryLanguageHasEveryMessageWithTheSameBlanks(): void
    {
        $blanks = function ($text) {
            preg_match_all('/\{\w+\}/', $text, $m);
            sort($m[0]);
            return $m[0];
        };
        $shape = function ($file) use ($blanks) {
            return array_map(function ($m) use ($blanks) {
                return array($blanks($m['subject']), array_map(function ($line) use ($blanks) {
                    return in_array($line, array('{link}', '{code}'), true) ? $line : $blanks($line);
                }, $m['lines']));
            }, json_decode(file_get_contents($file), true));
        };
        $files = glob(dirname(__DIR__, 2) . '/lib/mail-messages/*.json');
        $this->assertCount(103, $files);
        $english = $shape(dirname($files[0]) . '/en.json');
        foreach ($files as $file) {
            $this->assertSame($english, $shape($file), basename($file));
        }
    }

    public function testTheAnswerIsTheSameForAnyone(): void
    {
        $this->save();
        $this->confirmEmail();
        $count = count($this->sent);
        $known = $this->ask('ME@example.test');
        $this->assertCount($count + 1, $this->sent, 'the address works as well');
        foreach (array('nobody', '', null, array(), 'x@example.test') as $who) {
            $this->assertSame($known, $this->ask($who));
        }
        $this->assertCount($count + 1, $this->sent);
        $_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
        $this->assertSame(403, $this->ask('the owner')['status']);
    }

    public function testAskingAgainAndAgainCancelsNoLinkAndSendsOnlyThree(): void
    {
        $this->save();
        $this->confirmEmail();
        $count = count($this->sent);
        for ($i = 0; $i < 6; $i++) {
            $this->ask('the owner');
        }
        $this->assertCount($count + 3, $this->sent);
        preg_match('/token=(\S+)/', $this->sent[$count]['text'], $m);
        $this->assertTrue(MagicLinkService::consume($this->haxcms, $m[1])['ok']);
    }

    // ---------- where nothing changes ----------

    public function testNoSuchRoutesOnHaxiamNorALinkBeforeMailIsSetUp(): void
    {
        $this->assertSame(404, $this->ask('the owner')['status']);
        $this->haxcms->config->iam = true;
        foreach (array(
            array('v1/configuration/mail', 'GET'),
            array('v1/configuration/mail', 'PATCH'),
            array('v1/configuration/mail', 'DELETE'),
            array('v1/configuration/mail/test', 'POST'),
            array('v1/user/email', 'GET'),
            array('v1/user/email', 'POST'),
            array('v1/user/email', 'DELETE'),
            array('v1/user/email/verify', 'POST'),
            array('v1/session/magic-link/request', 'POST'),
        ) as $route) {
            $this->assertTrue($this->call($route[0], $route[1])['unknownRoute'], $route[0]);
        }
        $this->assertSame('off', HAXCMSMail::send($this->haxcms, 'test', 'a@b.test')['reason']);
    }

    // ---------- through a plugin (mail.transport) ----------

    /** @var array what the transport plugin was handed, what it answers, what the hooks heard and do */
    public static $service = array();

    /** Two plugins on for the whole HAXcms: one that sends, one that listens. */
    private static $pluginDir = '';

    private function withPlugins(): void
    {
        require_once dirname(__DIR__, 2) . '/lib/plugins/HAXCMSPluginSystem.php';
        self::$service = array('got' => array(), 'answer' => array('ok' => true), 'heard' => array(), 'before' => null);
        // one folder for all tests: a process loads a plugin's class from one file only
        $isNew = self::$pluginDir === '';
        self::$pluginDir = $isNew ? sys_get_temp_dir() . '/haxcms_mail_plugins_' . uniqid() : self::$pluginDir;
        $make = function ($id, $uuid, $more, $class, $body) use ($isNew) {
            $dir = self::$pluginDir . "/$id";
            if (!$isNew) {
                return;
            }
            mkdir("$dir/src/php", 0777, true);
            file_put_contents("$dir/plugin.yaml", "specVersion: \"0.1.0\"\nid: $id\nuuid: $uuid\ntitle: The $id\ndescription: Test.\nversion: 0.1.0\nruntimes: [php]\nentry: { php: src/php/Plugin.php }\n$more");
            file_put_contents("$dir/src/php/Plugin.php", "<?php class $class { $body }");
        };
        $make('fx-service', '2c0a3b52-52d5-4d8f-9a53-0a3f1a4c7d21', "implements: [mail.transport]\n", 'FxServicePlugin', 'public function mailTransportSend($ctx, $m) {
            MailAndEmailSignInTest::$service["got"][] = $m;
            if (MailAndEmailSignInTest::$service["answer"] === "throws") { throw new RuntimeException("no"); }
            return MailAndEmailSignInTest::$service["answer"];
        }');
        $make('fx-ears', '2c0a3b52-52d5-4d8f-9a53-0a3f1a4c7d22', "hooks:\n  - { name: mail.before.send }\n  - { name: mail.after.send }\n", 'FxEarsPlugin', 'public function mailBeforeSend($ctx) {
            MailAndEmailSignInTest::$service["heard"][] = array("before", $ctx->subject);
            $do = MailAndEmailSignInTest::$service["before"];
            return $do === "veto" ? $ctx->veto("no") : ($do ? $do + $ctx->subject : null);
        }
        public function mailAfterSend($ctx) { MailAndEmailSignInTest::$service["heard"][] = array("after", $ctx->subject); }');
        putenv('HAXCMS_PLUGIN_DIRS=' . self::$pluginDir);
        HAXCMSPluginSystem::configure(array('root' => $this->tmp . '/root', 'configDirectory' => $this->tmp));
        HAXCMSPluginSystem::reset();
    }

    public static function tearDownAfterClass(): void
    {
        foreach (array('fx-service', 'fx-ears') as $id) {
            $dir = self::$pluginDir . "/$id";
            if (self::$pluginDir !== '' && is_dir($dir)) {
                array_map('unlink', array("$dir/src/php/Plugin.php", "$dir/plugin.yaml"));
                array_map('rmdir', array("$dir/src/php", "$dir/src", $dir));
            }
        }
        self::$pluginDir === '' || rmdir(self::$pluginDir);
    }

    private function heard($which): array
    {
        return array_values(array_column(array_filter(self::$service['heard'], function ($one) use ($which) {
            return $one[0] === $which;
        }), 1));
    }

    private function withoutPlugins(): void
    {
        putenv('HAXCMS_PLUGIN_DIRS');
        HAXCMSPluginSystem::configure(array());
        HAXCMSPluginSystem::reset();
    }

    public function testAnAdministratorPicksThePluginThatSends(): void
    {
        $this->withPlugins();
        try {
            $this->save();
            $data = $this->call('v1/configuration/mail', 'GET')['body']['data'];
            $this->assertSame('', $data['transport']);
            $this->assertSame(array(array('id' => 'fx-service', 'title' => 'The fx-service')), $data['transports']);
            // only one that is offered, and only with a fresh sign-in check
            foreach (array('fx-ears', 'nobody', '../x', 7) as $wrong) {
                $no = $this->save(array('transport' => $wrong));
                $this->assertSame(array(400, 'transport'), array($no['status'], $no['body']['data']['field']));
            }
            $this->assertSame(403, $this->call('v1/configuration/mail', 'PATCH', array('mailSettings' => array('transport' => 'fx-service')))['status']);
            // the server's fields are not looked at, and stay
            $yes = $this->save(array('transport' => 'fx-service', 'host' => '', 'port' => 0, 'password' => ''));
            $this->assertSame(200, $yes['status'], (string) json_encode($yes['body']));
            $this->assertSame(array('fx-service', 'smtp.example.test', true, true), array($yes['body']['data']['transport'], $yes['body']['data']['host'], $yes['body']['data']['hasPassword'], $yes['body']['data']['ready']));

            // core's own message goes through it, and no hook hears of it
            $this->assertSame(200, $this->call('v1/configuration/mail/test', 'POST')['status']);
            $this->assertSame(array(), $this->sent);
            $got = self::$service['got'][0];
            ksort($got);
            $this->assertSame(array('from', 'headers', 'html', 'id', 'replyTo', 'subject', 'text', 'to'), array_keys($got));
            $this->assertSame(array('hax@example.test', array('name' => 'Our HAX', 'address' => 'hax@example.test'), '', array('Auto-Submitted' => 'auto-generated')), array($got['to'], $got['from'], $got['replyTo'], $got['headers']));
            $this->assertStringNotContainsString(self::SECRET, (string) json_encode($got));
            $this->assertSame(array(), self::$service['heard']);
            self::$service['answer'] = array('error' => 'auth');
            $this->assertSame('The plugin that sends mail could not send it', $this->call('v1/configuration/mail/test', 'POST')['body']['data']['message']);

            // with the plugin off nothing is sent, not even over the server saved before
            putenv('HAXCMS_PLUGIN_DIRS');
            HAXCMSPluginSystem::reset();
            $this->assertFalse($this->call('v1/configuration/mail', 'GET')['body']['data']['ready']);
            $this->assertSame('off', HAXCMSMail::send($this->haxcms, 'test', 'ada@example.test')['reason']);
            $this->assertSame(array(), $this->sent);
            // back to the server
            $back = $this->save(array('transport' => '', 'password' => ''));
            $this->assertSame(array(200, true), array($back['status'], $back['body']['data']['ready']));
        } finally {
            $this->withoutPlugins();
        }
    }

    public function testAMessageThatWaitsIsHandedOverAgainWithTheSameId(): void
    {
        $this->withPlugins();
        try {
            $this->save();
            $this->save(array('transport' => 'fx-service'));
            self::$service['before'] = array('text' => 'Hi from the hook');
            foreach (array('throws', array('error' => 'connect'), null, array('error' => 'what')) as $answer) {
                self::$service['answer'] = $answer;
                HAXCMSMail::sendLater($this->haxcms, self::note());
                HAXCMSMail::sendWaiting();
            }
            $this->assertCount(4, self::$service['got']);
            $this->assertCount(4, glob($this->tmp . '/settings/mailQueue/*.json'));
            $this->assertSame(array(), $this->heard('after'), 'it still waits');
            self::$service['answer'] = array('ok' => true);
            HAXCMSMail::sendQueued($this->haxcms);
            $this->assertCount(8, self::$service['got']);
            $ids = array_column(self::$service['got'], 'id');
            $this->assertSame(array_slice($ids, 0, 4), array_slice($ids, 4));
            $this->assertCount(4, array_unique($ids));
            $this->assertCount(4, $this->heard('before'), 'heard once, before the first try');
            $this->assertSame("Hi from the hook\n", self::$service['got'][7]['text']);
            $this->assertSame(array(true, true, true, true), array_column($this->heard('after'), 'sent'));
            $this->assertFalse(HAXCMSMail::hasQueued($this->haxcms));
        } finally {
            $this->withoutPlugins();
        }
    }

    public function testPluginsCanChangeOrStopAPluginsMessageButNotWhoGetsIt(): void
    {
        $this->withPlugins();
        try {
            $this->save();
            $note = self::note();
            $send = function ($before) use ($note) {
                self::$service['before'] = $before;
                $this->sent = array();
                HAXCMSMail::sendLater($this->haxcms, $note);
                HAXCMSMail::sendWaiting();
                return $this->sent;
            };
            $sent = $send(array('subject' => 'New words', 'to' => 'eve@example.test', 'plugin' => 'other', 'replyTo' => 'bo@example.test'));
            $this->assertSame(array('New words', $note['to'], 'bo@example.test'), array($sent[0]['subject'], $sent[0]['to'], $sent[0]['replyTo']));
            $this->assertStringNotContainsString($note['to'], (string) json_encode(self::$service['heard']));
            $this->assertSame(array('plugin' => $note['plugin'], 'subject' => 'New words', 'sent' => true, 'reason' => ''), $this->heard('after')[0]);
            // what can't be sent changes nothing
            foreach (array(array('subject' => "a\nBcc: eve@example.test"), array('subject' => ' '), array('text' => array('x')), array('replyTo' => 'nobody'), array('text' => str_repeat('x', 50001))) as $wrong) {
                $this->assertSame($note['subject'], $send($wrong)[0]['subject']);
            }
            self::$service['heard'] = array();
            $this->assertSame(array(), $send('veto'));
            $this->assertSame(array(false, 'vetoed'), array($this->heard('after')[0]['sent'], $this->heard('after')[0]['reason']));
            $this->assertFalse(HAXCMSMail::hasQueued($this->haxcms));
        } finally {
            $this->withoutPlugins();
        }
    }

    public function testOnHaxiamNoPluginTakesTheInstancesMailOver(): void
    {
        $this->withPlugins();
        try {
            $this->haxcms->config->iam = true;
            $this->haxcms->config->mail = self::instance(array('transport' => 'fx-service'));
            $note = self::note();
            $this->assertTrue(HAXCMSMail::sendForPlugin($this->haxcms, $note)['ok']);
            $this->assertSame(array(1, 0), array(count($this->sent), count(self::$service['got'])));
        } finally {
            $this->withoutPlugins();
        }
    }
}
