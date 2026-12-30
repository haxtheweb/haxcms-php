<?php
use PHPUnit\Framework\TestCase;

/**
 * Changing the account's password and its passkeys (haxtheweb/issues#3505):
 * HAXCMSAccountPassword, HAXCMSPasskeys and the user/... routes.
 * Parity with haxcms-nodejs test/unit/account-password-passkeys.test.cjs.
 *
 *  - a new password has 12 or more characters, needs a nonce for
 *    user.password, is stored hashed, and signs every other session out
 *  - only the password lines of config.php change, and one that takes its
 *    password from somewhere else is not changed here
 *  - a passkey is added only after a fresh sign-in check, for this server's
 *    own host, by a verified person, with a challenge that works once
 *  - an account with a passkey can't confirm with its password
 *  - a session that started with a one-time link needs no other proof for 15
 *    minutes, and only that session
 *  - none of it exists on HAXiam
 *
 * The authenticator here is software: real keys and signatures, made fresh.
 */
class AccountPasswordPasskeysTest extends TestCase
{
    const HOST = 'hax.example.test';
    const OLD = 'shorter1';
    private $haxcms;
    private $tmp;
    private $savedServer;
    private $savedCookie;
    private $savedGlobal;

    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
        $this->savedCookie = $_COOKIE;
        $this->savedGlobal = $GLOBALS['HAXCMS'] ?? null;
        $this->tmp = sys_get_temp_dir() . '/haxcms_account_' . uniqid();
        mkdir($this->tmp . '/cache', 0777, true);
        $attempts = new ReflectionProperty(HAXCMS::class, 'loginThrottleRequestAttempts');
        $attempts->setValue(null, 0);
        $h = (new ReflectionClass(HAXCMS::class))->newInstanceWithoutConstructor();
        $h->privateKey = 'pk';
        $h->refreshPrivateKey = 'rpk';
        $h->salt = 's';
        $h->config = new stdClass();
        $h->config->security = new stdClass();
        $h->config->security->magicLink = (object) array('enabled' => true);
        $h->user = (object) array('name' => 'the owner', 'password' => password_hash(self::OLD, PASSWORD_DEFAULT));
        $h->superUser = clone $h->user;
        $h->configDirectory = $this->tmp;
        $h->basePath = '/';
        $cacheProp = new ReflectionProperty(HAXCMS::class, 'cache');
        $cacheProp->setValue($h, new Cache(array('name' => 'haxcms', 'path' => $this->tmp . '/cache/', 'extension' => '.cache')));
        $this->haxcms = $h;
        $GLOBALS['HAXCMS'] = $h;
        $GLOBALS['HAXCMS_REAUTHENTICATION_TEST_CAPTURE'] = true;
        $_COOKIE = array();
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        $_SERVER['HTTP_HOST'] = self::HOST;
        $_SERVER['REMOTE_ADDR'] = '198.51.100.7';
        unset($_SERVER['HTTP_X_HAXCMS_REAUTHENTICATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $h->getJWT('the owner');
        $_SERVER['HTTP_X_HAXCMS_USER_TOKEN'] = $h->getRequestToken('the-owner');
        $this->writeConfig("\$HAXCMS->superUser->password = '" . $h->user->password . "';");
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
        $_COOKIE = $this->savedCookie;
        if ($this->savedGlobal !== null) {
            $GLOBALS['HAXCMS'] = $this->savedGlobal;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        unset($GLOBALS['HAXCMS_REAUTHENTICATION_TEST_CAPTURE'], $GLOBALS['HAXCMS_REAUTHENTICATION_TEST_COOKIE']);
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->tmp, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->tmp);
    }

    private function writeConfig($passwordLine): void
    {
        file_put_contents(
            $this->tmp . '/config.php',
            "<?php\n// keep \$this comment\n\$HAXCMS->privateKey = 'pk';\n\$HAXCMS->superUser->name = 'the owner';\n" .
            $passwordLine . "\n\$HAXCMS->basePath = '/';\n"
        );
    }

    /** One request: $nonce goes in the header. */
    private function call($route, $method, $body = array(), $nonce = null)
    {
        if ($nonce === null) {
            unset($_SERVER['HTTP_X_HAXCMS_REAUTHENTICATION']);
        } else {
            $_SERVER['HTTP_X_HAXCMS_REAUTHENTICATION'] = $nonce;
        }
        $file = strpos($route, 'v1/user/') === 0 ? 'account' : 'reauthentication';
        $handler = include dirname(__DIR__, 2) . '/lib/systemRoutes/v1/' . $file . '.php';
        $context = new stdClass();
        $context->method = $method;
        // as it arrives: nothing but what JSON can carry
        $context->body = json_decode(json_encode($body), true);
        $context->rawBody = '';
        $context->routeSuffix = $route;
        $context->apiBasePath = '/system/api/v1';
        return $handler($context);
    }

    private function nonceFor($scope, $proof)
    {
        $res = $this->call('v1/session/reauthenticate', 'POST', array('scope' => $scope) + $proof);
        $this->assertSame(200, $res['status'], json_encode($res['body']));
        return $res['body']['data']['nonce'];
    }

    private function methods()
    {
        return $this->call('v1/session/assurance', 'GET')['body']['data']['methods'];
    }

    private static function b64($bytes)
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** A software authenticator with one key. */
    private function authenticator($kind = 'ec')
    {
        $key = openssl_pkey_new($kind === 'ec'
            ? array('private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1')
            : array('private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048));
        return array('kind' => $kind, 'key' => $key, 'details' => openssl_pkey_get_details($key), 'id' => random_bytes(32));
    }

    private function clientData($type, $challenge, $change)
    {
        return json_encode(array_merge(array(
            'type' => $type,
            'challenge' => $challenge,
            'origin' => 'https://' . self::HOST,
            'crossOrigin' => false,
        ), $change['client'] ?? array()), JSON_UNESCAPED_SLASHES);
    }

    private function head($flags, $change)
    {
        return hash('sha256', $change['rpId'] ?? self::HOST, true) . chr($change['flags'] ?? $flags) . pack('N', $change['count'] ?? 0);
    }

    private function registration($device, $options, $change = array())
    {
        $d = $device['details'];
        $parts = $change['reported'] ?? ($device['kind'] === 'ec' ? $d['ec']['x'] . $d['ec']['y'] : $d['rsa']['n']);
        $der = base64_decode(preg_replace('/-----[^-]+-----|\s/', '', $d['key']));
        return array(
            'id' => self::b64($device['id']),
            'response' => array(
                'clientDataJSON' => self::b64($this->clientData('webauthn.create', $options['challenge'], $change)),
                'authenticatorData' => self::b64($this->head(0x45, $change) . str_repeat("\0", 16) . pack('n', 32) . $device['id'] . $parts),
                'publicKey' => self::b64($der),
                'publicKeyAlgorithm' => $device['kind'] === 'ec' ? -7 : -257,
                'transports' => array('internal', 'made-up'),
            ),
        );
    }

    private function answer($device, $options, $change = array())
    {
        $client = $this->clientData('webauthn.get', $options['challenge'], $change);
        $auth = $this->head(0x05, $change);
        openssl_sign($auth . hash('sha256', $client, true), $signature, $device['key'], OPENSSL_ALGO_SHA256);
        return array(
            'id' => self::b64($device['id']),
            'response' => array(
                'clientDataJSON' => self::b64($client),
                'authenticatorData' => self::b64($auth),
                'signature' => self::b64($signature),
            ),
        );
    }

    private function addPasskey($device)
    {
        $options = $this->call('v1/user/passkeys/options', 'POST', array(), $this->nonceFor('user.passkeys', array('password' => self::OLD)));
        $this->assertSame(200, $options['status'], json_encode($options['body']));
        $added = $this->call('v1/user/passkeys', 'POST', array(
            'name' => 'Laptop',
            'credential' => $this->registration($device, $options['body']['data']),
        ));
        $this->assertSame(200, $added['status'], json_encode($added['body']));
        return $added['body']['data']['passkey'];
    }

    private function challengeFor($scope)
    {
        $res = $this->call('v1/session/reauthenticate/options', 'POST', array('scope' => $scope));
        $this->assertSame(200, $res['status'], json_encode($res['body']));
        return $res['body']['data'];
    }

    // a session as magicLink.php starts it; the cookie can't be sent here
    private function signInWithLink($channel): void
    {
        $link = MagicLinkService::issue($this->haxcms, array('user' => 'the owner', 'channel' => $channel));
        $result = MagicLinkService::consume($this->haxcms, $link['token']);
        $this->assertTrue($result['ok']);
        $token = $this->haxcms->getRefreshToken($result['user']);
        HAXCMSReauthentication::startRecovery($this->haxcms, $token);
        $_COOKIE['haxcms_refresh_token'] = $token;
    }

    // ---------- the password ----------

    public function testNeedsANonceAnd12CharactersAndStoresOnlyAHash(): void
    {
        $next = bin2hex(random_bytes(6));
        $before = file_get_contents($this->tmp . '/config.php');
        $none = $this->call('v1/user/password', 'POST', array('newPassword' => $next));
        $this->assertSame(403, $none['status']);
        $this->assertSame('REAUTH_REQUIRED', $none['body']['data']['code']);
        $nonce = $this->nonceFor('user.password', array('password' => self::OLD));
        $short = $this->call('v1/user/password', 'POST', array('newPassword' => substr($next, 1)), $nonce);
        $this->assertSame(400, $short['status']);
        $this->assertSame($before, file_get_contents($this->tmp . '/config.php'));
        $done = $this->call('v1/user/password', 'POST', array('newPassword' => $next), $nonce);
        $this->assertSame(200, $done['status'], 'a short one did not use the nonce up');
        $after = file_get_contents($this->tmp . '/config.php');
        $this->assertStringNotContainsString($next, $after);
        $hash = $this->haxcms->user->password;
        $this->assertTrue(password_verify($next, $hash));
        $this->assertSame(
            preg_replace('/(superUser->password = ).*/', '$1', $before),
            preg_replace('/(superUser->password = ).*/', '$1', $after),
            'nothing else in config.php changed'
        );
        $this->assertStringContainsString("superUser->password = '" . $hash . "';", $after);
        $this->assertTrue($this->haxcms->testLogin('the owner', $next, true));
        $this->assertFalse($this->haxcms->testLogin('the owner', self::OLD, true));
        $again = $this->call('v1/user/password', 'POST', array('newPassword' => $next . 'x'), $nonce);
        $this->assertSame(403, $again['status'], 'the nonce worked once');
    }

    public function testSignsOtherSessionsOutAndKeepsThisOne(): void
    {
        $other = $this->haxcms->decodeRefreshToken($this->haxcms->getRefreshToken('the owner'));
        $link = MagicLinkService::issue($this->haxcms, array('user' => 'the owner'));
        $this->assertTrue($this->haxcms->checkRefreshSession($other)['ok']);
        $done = $this->call('v1/user/password', 'POST', array('newPassword' => 'a long enough one'), $this->nonceFor('user.password', array('password' => self::OLD)));
        $this->assertSame(200, $done['status']);
        $this->assertFalse($this->haxcms->checkRefreshSession($other)['ok']);
        $mine = $this->haxcms->decodeRefreshToken($GLOBALS['HAXCMS_REAUTHENTICATION_TEST_COOKIE']);
        $this->assertTrue($this->haxcms->checkRefreshSession($mine)['ok']);
        $this->assertSame('the owner', $this->haxcms->decodeJWT($done['body']['jwt'])->user);
        $this->assertFalse(MagicLinkService::consume($this->haxcms, $link['token'])['ok']);
    }

    public function testLeavesAPasswordFromSomewhereElseAlone(): void
    {
        $hash = $this->haxcms->user->password;
        $plain = array(
            "\$HAXCMS->superUser->password = getenv('HAX_PASSWORD');",
            "\$HAXCMS->superUser->password = '" . $hash . "';\n\$HAXCMS->superUser->password = getenv('HAX_PASSWORD') ?: \$HAXCMS->superUser->password;",
            "\$HAXCMS->superUser->password = '" . password_hash('another', PASSWORD_DEFAULT) . "';",
            '// nothing here',
        );
        foreach ($plain as $line) {
            $this->writeConfig($line);
            $before = file_get_contents($this->tmp . '/config.php');
            $this->assertFalse($this->call('v1/session/assurance', 'GET')['body']['data']['passwordChangeable'], $line);
            $res = $this->call('v1/user/password', 'POST', array('newPassword' => 'a long enough one'), $this->nonceFor('user.password', array('password' => self::OLD)));
            $this->assertSame(409, $res['status'], $line);
            $this->assertSame($before, file_get_contents($this->tmp . '/config.php'));
        }
    }

    public function testAnOlderPlainTextPasswordWithQuotesCanBeReplaced(): void
    {
        $this->haxcms->user->password = $this->haxcms->superUser->password = "it's\\old";
        $this->writeConfig("\$HAXCMS->user->password = 'it\\'s\\\\old';\n  \$HAXCMS->superUser->password = \"it's\\\\old\"; // set by hand");
        $this->assertTrue(HAXCMSAccountPassword::isChangeable($this->haxcms, 'the owner'));
        HAXCMSAccountPassword::change($this->haxcms, 'the owner', 'a long enough one');
        $after = file_get_contents($this->tmp . '/config.php');
        $this->assertSame(2, substr_count($after, $this->haxcms->user->password));
        $this->assertStringContainsString('// set by hand', $after);
        $HAXCMS = (object) array('user' => new stdClass(), 'superUser' => new stdClass());
        include $this->tmp . '/config.php';
        $this->assertTrue(password_verify('a long enough one', $HAXCMS->superUser->password), 'config.php still runs');
    }

    public function testALongPasswordCountsToItsLastCharacter(): void
    {
        if (!defined('PASSWORD_ARGON2ID')) {
            $this->markTestSkipped('PHP without Argon2');
        }
        $long = str_repeat('a', 80);
        HAXCMSAccountPassword::change($this->haxcms, 'the owner', $long);
        $this->assertTrue($this->haxcms->testLogin('the owner', $long));
        $this->assertFalse($this->haxcms->testLogin('the owner', substr($long, 1) . 'b'));
    }

    public function testCountsCharactersNotBytes(): void
    {
        $this->assertSame('short', HAXCMSAccountPassword::problemWith(str_repeat('é', 11)));
        $this->assertSame('', HAXCMSAccountPassword::problemWith(str_repeat('é', 12)));
        foreach (array(null, array(), "a long\0enough one", str_repeat('a', 1025)) as $bad) {
            $this->assertSame('invalid', HAXCMSAccountPassword::problemWith($bad));
        }
    }

    // ---------- passkeys ----------

    public static function keyKinds(): array
    {
        return array(array('ec'), array('rsa'));
    }

    /** @dataProvider keyKinds */
    #[PHPUnit\Framework\Attributes\DataProvider('keyKinds')]
    public function testOneIsAddedAndThenConfirmsItsYou($kind): void
    {
        $device = $this->authenticator($kind);
        $kept = $this->addPasskey($device);
        $this->assertSame('Laptop', $kept['name']);
        $this->assertTrue($kept['worksHere']);
        $this->assertSame(array('passkey'), $this->methods());
        $nonce = $this->nonceFor('custom-code.save', array('assertion' => $this->answer($device, $this->challengeFor('custom-code.save'))));
        $this->assertTrue(HAXCMSReauthentication::consume($this->haxcms, 'the-owner', 'custom-code.save', $nonce));
        $store = HAXCMSPasskeys::getStorePath($this->haxcms);
        $this->assertStringNotContainsString('made-up', file_get_contents($store));
        $this->assertSame(0, fileperms($store) & 0077);
    }

    public function testAddingOneNeedsAFreshSignInCheckOnce(): void
    {
        $none = $this->call('v1/user/passkeys/options', 'POST');
        $this->assertSame(403, $none['status']);
        $this->assertSame('user.passkeys', $none['body']['data']['scope']);
        $options = $this->call('v1/user/passkeys/options', 'POST', array(), $this->nonceFor('user.passkeys', array('password' => self::OLD)))['body']['data'];
        $first = $this->call('v1/user/passkeys', 'POST', array('credential' => $this->registration($this->authenticator(), $options)));
        $this->assertSame(200, $first['status']);
        $second = $this->call('v1/user/passkeys', 'POST', array('credential' => $this->registration($this->authenticator(), $options)));
        $this->assertSame(400, $second['status'], 'the challenge worked once');
    }

    public function testANewOneIsRefusedWhenAnythingAboutItIsOff(): void
    {
        $options = $this->call('v1/user/passkeys/options', 'POST', array(), $this->nonceFor('user.passkeys', array('password' => self::OLD)))['body']['data'];
        $device = $this->authenticator();
        $wrong = array(
            'another origin' => array('client' => array('origin' => 'https://evil.example')),
            'a look-alike origin' => array('client' => array('origin' => 'https://' . self::HOST . '.evil.example')),
            'plain http' => array('client' => array('origin' => 'http://' . self::HOST)),
            'another port' => array('client' => array('origin' => 'https://' . self::HOST . ':8443')),
            'another type' => array('client' => array('type' => 'webauthn.get')),
            'a cross-origin frame' => array('client' => array('crossOrigin' => true)),
            'a made-up challenge' => array('client' => array('challenge' => self::b64('v1.made.up.x'))),
            "another host's hash" => array('rpId' => 'evil.example'),
            'nobody verified' => array('flags' => 0x41),
            'nobody present' => array('flags' => 0x44),
            'no credential' => array('flags' => 0x05),
            'another key than reported' => array('reported' => str_repeat("\1", 64)),
        );
        foreach ($wrong as $what => $change) {
            $res = $this->call('v1/user/passkeys', 'POST', array('credential' => $this->registration($device, $options, $change)));
            $this->assertSame(400, $res['status'], $what);
        }
        foreach (array(null, 'x', array(), array('id' => 'x', 'response' => array('clientDataJSON' => array()))) as $credential) {
            $this->assertSame(400, $this->call('v1/user/passkeys', 'POST', array('credential' => $credential))['status']);
        }
        $this->assertSame(array(), HAXCMSPasskeys::listFor($this->haxcms, 'the owner'));
        $good = $this->call('v1/user/passkeys', 'POST', array('credential' => $this->registration($device, $options)));
        $this->assertSame(200, $good['status'], 'refusals did not use it up');
    }

    public function testAnAnswerCountsOnceForItsOwnScopeHostAndKey(): void
    {
        $device = $this->authenticator();
        $this->addPasskey($device);
        $options = $this->challengeFor('a.b');
        $try = function ($scope, $assertion) {
            return $this->call('v1/session/reauthenticate', 'POST', array('scope' => $scope, 'assertion' => $assertion))['status'];
        };
        $other = $this->authenticator();
        $this->assertSame(401, $try('a.b', array('id' => self::b64($device['id'])) + $this->answer($other, $options)), 'another key');
        $this->assertSame(401, $try('a.b', $this->answer($other, $options)), 'an unknown passkey');
        $this->assertSame(401, $try('a.b', $this->answer($device, $options, array('client' => array('origin' => 'https://evil.example')))));
        $this->assertSame(401, $try('a.b', $this->answer($device, $options, array('flags' => 0x01))), 'nobody verified');
        $this->assertSame(401, $try('a.b', $this->answer($device, $options, array('rpId' => 'evil.example'))));
        $answer = $this->answer($device, $options);
        $this->assertSame(401, $try('a.c', $answer), 'another scope');
        $this->assertSame(200, $try('a.b', $answer));
        $this->assertSame(401, $try('a.b', $answer), 'replayed');
    }

    public function testACounterThatDoesNotGoUpIsRefused(): void
    {
        $device = $this->authenticator();
        $this->addPasskey($device);
        foreach (array(array(5, 200), array(5, 401), array(4, 401), array(6, 200)) as $step) {
            $res = $this->call('v1/session/reauthenticate', 'POST', array(
                'scope' => 'a.b',
                'assertion' => $this->answer($device, $this->challengeFor('a.b'), array('count' => $step[0])),
            ));
            $this->assertSame($step[1], $res['status']);
        }
    }

    public function testThePasswordIsNoProofOnceThereIsOne(): void
    {
        $device = $this->authenticator();
        $kept = $this->addPasskey($device);
        foreach (array(self::OLD, 'wrong') as $password) {
            $res = $this->call('v1/session/reauthenticate', 'POST', array('scope' => 'a.b', 'password' => $password));
            $this->assertSame(403, $res['status']);
            $this->assertSame('PASSKEY_REQUIRED', $res['body']['data']['code'] ?? $res['body']['code']);
        }
        $_SERVER['HTTP_HOST'] = 'other.example.test';
        $this->assertSame(array(), $this->methods(), 'nor at another address of the same server');
        $_SERVER['HTTP_HOST'] = self::HOST;
        $this->assertTrue($this->haxcms->testLogin('the owner', self::OLD, true), 'it still signs in');
        $nonce = $this->nonceFor('user.passkeys', array('assertion' => $this->answer($device, $this->challengeFor('user.passkeys'))));
        $removed = $this->call('v1/user/passkeys/' . $kept['id'], 'DELETE', array(), $nonce);
        $this->assertSame(array(), $removed['body']['data']['passkeys']);
        $this->nonceFor('a.b', array('password' => self::OLD));
    }

    public function testAreRenamedAndRemovedOnlyByTheirOwner(): void
    {
        $kept = $this->addPasskey($this->authenticator());
        $path = 'v1/user/passkeys/' . $kept['id'];
        $this->assertSame('Desk key', $this->call($path, 'PATCH', array('name' => "  Desk\0 key "))['body']['data']['passkey']['name']);
        $this->assertSame(400, $this->call($path, 'PATCH', array('name' => ' '))['status']);
        $this->assertNull(HAXCMSPasskeys::rename($this->haxcms, 'someone-else', $kept['id'], 'x'));
        $this->assertFalse(HAXCMSPasskeys::remove($this->haxcms, 'someone-else', $kept['id']));
        $this->assertSame(403, $this->call($path, 'DELETE')['status']);
        $this->assertCount(1, $this->call('v1/user/passkeys', 'GET')['body']['data']['passkeys']);
    }

    public function testAnIpAddressHasNoneAndLocalhostDoes(): void
    {
        foreach (array('192.168.1.4:3000', '[::1]:3000') as $host) {
            $_SERVER['HTTP_HOST'] = $host;
            $this->assertNull(HAXCMSPasskeys::relyingParty($this->haxcms));
        }
        $_SERVER['HTTP_HOST'] = 'localhost:3000';
        $this->assertSame(array('host' => 'localhost:3000', 'rpId' => 'localhost'), HAXCMSPasskeys::relyingParty($this->haxcms));
        $_SERVER['HTTP_HOST'] = 'HAX.example.test:443';
        $this->assertSame(array('host' => self::HOST, 'rpId' => self::HOST), HAXCMSPasskeys::relyingParty($this->haxcms));
    }

    public function testAStoreThatCantBeReadIsNotNoPasskeys(): void
    {
        $this->addPasskey($this->authenticator());
        file_put_contents(HAXCMSPasskeys::getStorePath($this->haxcms), '{');
        $res = $this->call('v1/session/reauthenticate', 'POST', array('scope' => 'a.b', 'password' => self::OLD));
        $this->assertSame(500, $res['status']);
    }

    // ---------- the way back in ----------

    public function testAOneTimeLinkGetsBackInWithoutThePassword(): void
    {
        $this->signInWithLink('cli');
        $this->assertSame(array('recovery', 'password'), $this->methods());
        $done = $this->call('v1/user/password', 'POST', array('newPassword' => 'a long enough one'), $this->nonceFor('user.password', array('recovery' => true)));
        $this->assertSame(200, $done['status']);
        // what is left of the 15 minutes follows into the new session
        $_COOKIE['haxcms_refresh_token'] = $GLOBALS['HAXCMS_REAUTHENTICATION_TEST_COOKIE'];
        $this->nonceFor('user.passkeys', array('recovery' => true));
    }

    public function testAOneTimeLinkGetsBackInAwayFromThePasskey(): void
    {
        $kept = $this->addPasskey($this->authenticator());
        $this->signInWithLink('email');
        $removed = $this->call('v1/user/passkeys/' . $kept['id'], 'DELETE', array(), $this->nonceFor('user.passkeys', array('recovery' => true)));
        $this->assertSame(200, $removed['status']);
    }

    public function testOnlyThatSessionAndOnlyFor15Minutes(): void
    {
        $this->signInWithLink('cli');
        $mine = $_COOKIE['haxcms_refresh_token'];
        $ask = function () {
            return $this->call('v1/session/reauthenticate', 'POST', array('scope' => 'a.b', 'recovery' => true))['status'];
        };
        $_COOKIE = array();
        $this->assertSame(403, $ask());
        $_COOKIE['haxcms_refresh_token'] = $this->haxcms->getRefreshToken('the owner');
        $this->assertSame(403, $ask());
        $_COOKIE['haxcms_refresh_token'] = $mine;
        $at = function ($minutes) {
            return HAXCMSReauthentication::recoveryUntil($this->haxcms, 'the owner', microtime(true) * 1000 + $minutes * 60000);
        };
        $this->assertGreaterThan(0, $at(14));
        $this->assertSame(0, $at(15.1));
        $this->haxcms->revokeAllRefreshSessions('the owner');
        $this->assertSame(403, $ask(), 'a signed-out session');
    }

    // ---------- where nothing changes ----------

    public function testNoSuchRoutesOnHaxiam(): void
    {
        $this->haxcms->config->iam = true;
        foreach (array(
            array('v1/user/password', 'POST'),
            array('v1/user/passkeys', 'GET'),
            array('v1/user/passkeys', 'POST'),
            array('v1/user/passkeys/options', 'POST'),
            array('v1/user/passkeys/x', 'PATCH'),
            array('v1/user/passkeys/x', 'DELETE'),
            array('v1/session/reauthenticate/options', 'POST'),
        ) as $route) {
            $res = $this->call($route[0], $route[1]);
            $this->assertSame(404, $res['status']);
            $this->assertTrue($res['unknownRoute']);
        }
    }

    public function testAnAccountWithoutAPasskeyConfirmsWithItsPassword(): void
    {
        $this->assertSame(array('password'), $this->methods());
        $this->nonceFor('custom-code.save', array('password' => self::OLD));
        $this->assertFileDoesNotExist(HAXCMSPasskeys::getStorePath($this->haxcms));
    }

    public function testAChallengeIsNeverAcceptedAsANonce(): void
    {
        $made = HAXCMSReauthentication::issue($this->haxcms, 'the-owner', 'webauthn.register');
        $_SERVER['HTTP_X_HAXCMS_REAUTHENTICATION'] = $made['nonce'];
        $this->assertFalse(HAXCMSReauthentication::check($this->haxcms, 'webauthn.register'));
        $res = $this->call('v1/session/reauthenticate', 'POST', array('scope' => 'webauthn.register', 'password' => 'x'));
        $this->assertSame(400, $res['status']);
    }
}
