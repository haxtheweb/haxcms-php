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
        unset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_SEC_FETCH_SITE'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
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
        $this->assertSame(array('email' => '', 'pending' => 'me@example.test', 'mailReady' => true), $asked['body']['data']);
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
}
