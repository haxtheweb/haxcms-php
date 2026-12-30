<?php
use PHPUnit\Framework\TestCase;

/**
 * The fresh sign-in check (haxtheweb/issues#3505): HAXCMSReauthentication
 * (the nonces) and the session/assurance and session/reauthenticate routes.
 * Parity with haxcms-nodejs test/unit/reauthentication.test.cjs.
 *
 *  - a nonce is accepted once, only for the user and the scope it was made
 *    for, and only for 60 seconds
 *  - a changed, cut or made-up nonce is refused and never reaches the store
 *  - used ids are kept in private system config, and a store that cannot be
 *    read accepts nothing
 *  - the routes want a real access token and that user's request token,
 *    share the sign-in rate limit, and do not exist on HAXiam
 *
 * The routes run with HAXCMS_REAUTHENTICATION_TEST_CAPTURE set so they return
 * their response instead of printing + exit().
 */
class ReauthenticationTest extends TestCase
{
    private $haxcms;
    private $tmp;
    private $savedServer;
    private $savedGlobal;
    private $savedSleep;

    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
        $this->savedGlobal = $GLOBALS['HAXCMS'] ?? null;
        $this->tmp = sys_get_temp_dir() . '/haxcms_reauth_' . uniqid();
        mkdir($this->tmp . '/cache', 0777, true);
        $this->savedSleep = HAXCMS::$loginThrottleFallbackSleepUs;
        HAXCMS::$loginThrottleFallbackSleepUs = 1000;
        $this->resetRequestAttempts();
        $h = (new ReflectionClass(HAXCMS::class))->newInstanceWithoutConstructor();
        $h->privateKey = 'pk';
        $h->refreshPrivateKey = 'rpk';
        $h->salt = 's';
        $h->config = new stdClass();
        $h->config->security = new stdClass();
        $h->config->security->loginRateLimit = (object) array(
            'enabled' => true,
            'windowMs' => 60000,
            'maxAttempts' => 3,
            'blockMs' => 60000,
        );
        $h->user = new stdClass();
        $h->user->name = 'alice';
        $h->user->password = password_hash('correct-horse', PASSWORD_DEFAULT);
        $h->superUser = new stdClass();
        $h->superUser->name = 'alice';
        $h->superUser->password = $h->user->password;
        $h->configDirectory = $this->tmp;
        $h->basePath = '/';
        $cacheProp = new ReflectionProperty(HAXCMS::class, 'cache');
        $cacheProp->setValue($h, new Cache(array('name' => 'haxcms', 'path' => $this->tmp . '/cache/', 'extension' => '.cache')));
        $this->haxcms = $h;
        $GLOBALS['HAXCMS'] = $h;
        $GLOBALS['HAXCMS_REAUTHENTICATION_TEST_CAPTURE'] = true;
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        $_SERVER['HTTP_HOST'] = 'cms.example.org';
        $_SERVER['REMOTE_ADDR'] = '198.51.100.' . random_int(1, 250);
        unset(
            $_SERVER['HTTP_AUTHORIZATION'],
            $_SERVER['REDIRECT_HTTP_AUTHORIZATION'],
            $_SERVER['HTTP_X_HAXCMS_USER_TOKEN'],
            $_SERVER['HTTP_X_HAXCMS_REAUTHENTICATION']
        );
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
        if ($this->savedGlobal !== null) {
            $GLOBALS['HAXCMS'] = $this->savedGlobal;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        unset($GLOBALS['HAXCMS_REAUTHENTICATION_TEST_CAPTURE']);
        HAXCMS::$loginThrottleFallbackSleepUs = $this->savedSleep;
        $this->resetRequestAttempts();
        $this->rrmdir($this->tmp);
    }

    private function resetRequestAttempts(): void
    {
        $p = new ReflectionProperty(HAXCMS::class, 'loginThrottleRequestAttempts');
        $p->setValue(null, 0);
        $w = new ReflectionProperty(HAXCMS::class, 'loginThrottleBackendWarned');
        $w->setValue(null, true);
    }

    private function rrmdir($dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: array() as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->rrmdir($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function signIn($user = 'alice', $userToken = null): void
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $this->haxcms->getJWT($user);
        $_SERVER['HTTP_X_HAXCMS_USER_TOKEN'] = $userToken === null ? $this->haxcms->getRequestToken($user) : $userToken;
    }

    private function route($route, $method, $body = array())
    {
        $handler = include dirname(__DIR__, 2) . '/lib/systemRoutes/v1/reauthentication.php';
        $context = new stdClass();
        $context->method = $method;
        $context->body = $body;
        $context->rawBody = '';
        $context->routeSuffix = $route;
        $context->apiBasePath = '/system/api/v1';
        return $handler($context);
    }

    // ---------- a nonce ----------

    public function testIsAcceptedOnceForItsOwnUserAndScope(): void
    {
        $made = HAXCMSReauthentication::issue($this->haxcms, 'alice', 'custom-code.save');
        $this->assertSame('custom-code.save', $made['scope']);
        $this->assertSame(60, $made['expiresInSeconds']);
        $this->assertMatchesRegularExpression('/^v1\.[A-Za-z0-9_-]{22}\.[0-9]+\.[A-Za-z0-9_-]{43}$/', $made['nonce']);
        $this->assertTrue(HAXCMSReauthentication::consume($this->haxcms, 'alice', 'custom-code.save', $made['nonce']));
        $this->assertFalse(
            HAXCMSReauthentication::consume($this->haxcms, 'alice', 'custom-code.save', $made['nonce']),
            'the second use is refused'
        );
    }

    public function testIsRefusedForAnotherScopeAndStillGoodForItsOwn(): void
    {
        $made = HAXCMSReauthentication::issue($this->haxcms, 'alice', 'custom-code.save');
        $this->assertFalse(HAXCMSReauthentication::consume($this->haxcms, 'alice', 'user.password', $made['nonce']));
        $this->assertTrue(
            HAXCMSReauthentication::consume($this->haxcms, 'alice', 'custom-code.save', $made['nonce']),
            'a refusal for the wrong scope does not use it up'
        );
    }

    public function testIsRefusedForAnotherUser(): void
    {
        $made = HAXCMSReauthentication::issue($this->haxcms, 'alice', 'custom-code.save');
        $this->assertFalse(HAXCMSReauthentication::consume($this->haxcms, 'someone-else', 'custom-code.save', $made['nonce']));
    }

    public function testIsRefusedAfter60SecondsAndBeforeItWasMade(): void
    {
        $start = (int) floor(microtime(true) * 1000);
        $made = HAXCMSReauthentication::issue($this->haxcms, 'alice', 'custom-code.save', $start);
        $this->assertFalse(HAXCMSReauthentication::consume($this->haxcms, 'alice', 'custom-code.save', $made['nonce'], $start + 60000), 'expired');
        $this->assertFalse(HAXCMSReauthentication::consume($this->haxcms, 'alice', 'custom-code.save', $made['nonce'], $start - 5000), 'from the future');
        $this->assertTrue(HAXCMSReauthentication::consume($this->haxcms, 'alice', 'custom-code.save', $made['nonce'], $start + 59000), 'still good in its last second');
    }

    public function testIsRefusedWhenChangedCutOrMadeUpWithoutTouchingTheStore(): void
    {
        $made = HAXCMSReauthentication::issue($this->haxcms, 'alice', 'custom-code.save');
        $parts = explode('.', $made['nonce']);
        $b64 = function ($bytes) {
            return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
        };
        $bad = array(
            '',
            'v1',
            implode('.', array_slice($parts, 0, 3)),
            'v2.' . implode('.', array_slice($parts, 1)),
            implode('.', array($parts[0], $parts[1], (string) (((int) $parts[2]) + 1), $parts[3])),
            implode('.', array('v1', $b64(random_bytes(16)), $parts[2], $b64(random_bytes(32)))),
            $made['nonce'] . 'x',
            str_repeat('a', 200),
            null,
            array(),
        );
        foreach ($bad as $value) {
            $this->assertFalse(HAXCMSReauthentication::consume($this->haxcms, 'alice', 'custom-code.save', $value));
        }
        $this->assertFileDoesNotExist(
            HAXCMSReauthentication::getStorePath($this->haxcms),
            'nothing that failed its check was written down'
        );
        $this->assertStringStartsWith($this->tmp, HAXCMSReauthentication::getStorePath($this->haxcms));
    }

    public function testKeepsUsedIdsInPrivateSystemConfigAndForgetsExpiredOnes(): void
    {
        $start = (int) floor(microtime(true) * 1000);
        $first = HAXCMSReauthentication::issue($this->haxcms, 'alice', 'a.b', $start);
        $this->assertTrue(HAXCMSReauthentication::consume($this->haxcms, 'alice', 'a.b', $first['nonce'], $start));
        $path = HAXCMSReauthentication::getStorePath($this->haxcms);
        $this->assertSame('settings', basename(dirname($path)));
        if (DIRECTORY_SEPARATOR === '/') {
            $this->assertSame(0, fileperms($path) & 0077, 'owner only');
        }
        $this->assertCount(1, json_decode(file_get_contents($path), true)['used']);
        $later = $start + 120000;
        $second = HAXCMSReauthentication::issue($this->haxcms, 'alice', 'a.b', $later);
        $this->assertTrue(HAXCMSReauthentication::consume($this->haxcms, 'alice', 'a.b', $second['nonce'], $later));
        $this->assertCount(1, json_decode(file_get_contents($path), true)['used'], 'the first id expired and was dropped');
    }

    public function testIsRefusedWhenTheStoreCannotBeRead(): void
    {
        $path = HAXCMSReauthentication::getStorePath($this->haxcms);
        mkdir(dirname($path), 0700, true);
        file_put_contents($path, 'not json');
        $made = HAXCMSReauthentication::issue($this->haxcms, 'alice', 'a.b');
        $this->assertFalse(HAXCMSReauthentication::consume($this->haxcms, 'alice', 'a.b', $made['nonce']));
    }

    public function testOnlyTakesScopesShapedOwnerDotAction(): void
    {
        foreach (array('user.password', 'custom-code.save', 'a.b.c') as $scope) {
            $this->assertTrue(HAXCMSReauthentication::isScope($scope), $scope);
        }
        foreach (array('', 'save', 'Custom.Save', 'a..b', '.a', 'a.', 'a b.c', "a.b\n", 'a/b.c', 'a.' . str_repeat('b', 200), null, 7) as $scope) {
            $this->assertFalse(HAXCMSReauthentication::isScope($scope), var_export($scope, true));
        }
    }

    public function testCheckReadsTheUserFromTheAccessTokenAndTheNonceFromTheHeader(): void
    {
        $made = HAXCMSReauthentication::issue($this->haxcms, 'alice', 'custom-code.save');
        $_SERVER['HTTP_X_HAXCMS_REAUTHENTICATION'] = $made['nonce'];
        $this->assertFalse(HAXCMSReauthentication::check($this->haxcms, 'custom-code.save'), 'no access token, no check');
        $this->signIn();
        unset($_SERVER['HTTP_X_HAXCMS_REAUTHENTICATION']);
        $this->assertFalse(HAXCMSReauthentication::check($this->haxcms, 'custom-code.save'));
        $_SERVER['HTTP_X_HAXCMS_REAUTHENTICATION'] = $made['nonce'];
        $this->assertTrue(HAXCMSReauthentication::check($this->haxcms, 'custom-code.save'));
        $this->assertFalse(HAXCMSReauthentication::check($this->haxcms, 'custom-code.save'));
        $this->assertSame(array(
            'status' => 403,
            'data' => array(
                'message' => 'A fresh sign-in check is required',
                'code' => 'REAUTH_REQUIRED',
                'scope' => 'custom-code.save',
            ),
        ), HAXCMSReauthentication::requiredResponse('custom-code.save'));
    }

    // ---------- a plugin route or enable that asks for the check ----------

    public function testAPluginRouteAsksNothingWhenNoScopeIsNamed(): void
    {
        $this->signIn();
        foreach (array(null, '') as $scope) {
            $this->assertSame(array('scope' => null, 'refused' => null), HAXCMSPluginRoutes::presentedReauth($scope));
        }
    }

    public function testAPluginRouteIsRefusedWith403AndTheScopeWhenNoGoodNonceComesWithIt(): void
    {
        $this->signIn();
        $answer = HAXCMSPluginRoutes::presentedReauth('custom-code.save');
        $this->assertNull($answer['scope']);
        $this->assertSame(array(
            'status' => 403,
            'data' => array(
                'message' => 'A fresh sign-in check is required',
                'code' => 'REAUTH_REQUIRED',
                'scope' => 'custom-code.save',
            ),
        ), $answer['refused']);
    }

    public function testAPluginRoutePassesTheProvedScopeOnOnceAndRefusesTheSameNonceAgain(): void
    {
        $this->signIn();
        $made = HAXCMSReauthentication::issue($this->haxcms, 'alice', 'custom-code.save');
        $_SERVER['HTTP_X_HAXCMS_REAUTHENTICATION'] = $made['nonce'];
        $this->assertSame(array('scope' => 'custom-code.save', 'refused' => null), HAXCMSPluginRoutes::presentedReauth('custom-code.save'));
        $this->assertNull(HAXCMSPluginRoutes::presentedReauth('custom-code.save')['scope']);
    }

    public function testANonceForTurningAPluginOnDoesNotOpenItsRoutes(): void
    {
        $this->signIn();
        $made = HAXCMSReauthentication::issue($this->haxcms, 'alice', 'custom-code.enable');
        $_SERVER['HTTP_X_HAXCMS_REAUTHENTICATION'] = $made['nonce'];
        $this->assertNull(HAXCMSPluginRoutes::presentedReauth('custom-code.save')['scope']);
        $this->assertSame('custom-code.enable', HAXCMSPluginRoutes::presentedReauth('custom-code.enable')['scope']);
    }

    public function testTheEngineRefusesACallOrAnEnableWithoutTheProvedScope(): void
    {
        $this->assertSame('fx-reauth.enable', HAXCMSPluginEngine::enableReauthOf(array('id' => 'fx-reauth', 'reauthentication' => array('save' => 'password-or-passkey', 'enable' => 'password-or-passkey'))));
        $this->assertNull(HAXCMSPluginEngine::enableReauthOf(array('id' => 'fx-reauth', 'reauthentication' => array('save' => 'password-or-passkey'))));
        $this->assertNull(HAXCMSPluginEngine::enableReauthOf(array('id' => 'fx-routes')));
        $this->assertSame(array(
            'status' => 403,
            'body' => array('error' => 'A fresh sign-in check is required', 'code' => 'REAUTH_REQUIRED', 'scope' => 'fx-reauth.save'),
        ), HAXCMSPluginEngine::reauthRefusal('fx-reauth.save'));
    }

    // ---------- GET session/assurance ----------

    public function testAssuranceSaysAPasswordIsTheProofThisAccountCanGive(): void
    {
        $this->signIn();
        $res = $this->route('v1/session/assurance', 'GET');
        $this->assertSame(200, $res['status']);
        $this->assertSame(array(
            'methods' => array('password'),
            'passkeyCount' => 0,
            'passkeysAvailable' => true,
            // this install has no config.php to write to
            'passwordChangeable' => false,
            'passwordMinLength' => 12,
            'expiresInSeconds' => 60,
        ), $res['body']['data']);
    }

    public function testAssuranceWantsARealAccessTokenAndThatUsersRequestToken(): void
    {
        $res = $this->route('v1/session/assurance', 'GET');
        $this->assertSame(401, $res['status']);
        $this->assertSame('AUTH_REQUIRED', $res['body']['data']['code']);
        $this->signIn('alice', $this->haxcms->getRequestToken('someone-else'));
        $res = $this->route('v1/session/assurance', 'GET');
        $this->assertSame(403, $res['status']);
        $this->assertSame('USER_TOKEN_INVALID', $res['body']['data']['code']);
    }

    public function testTheRoutesDoNotExistOnHaxiam(): void
    {
        $this->haxcms->config->iam = true;
        $this->signIn();
        foreach (array(array('v1/session/assurance', 'GET'), array('v1/session/reauthenticate', 'POST')) as $r) {
            $res = $this->route($r[0], $r[1], array('scope' => 'custom-code.save', 'password' => 'correct-horse'));
            $this->assertSame(404, $res['status']);
            $this->assertTrue($res['unknownRoute']);
            $this->assertSame('Unknown system API route', $res['body']['message']);
        }
        // and nothing made elsewhere is accepted there
        $made = HAXCMSReauthentication::issue($this->haxcms, 'alice', 'custom-code.save');
        $this->assertFalse(HAXCMSReauthentication::consume($this->haxcms, 'alice', 'custom-code.save', $made['nonce']));
    }

    public function testBothRoutesAskForBothCredentialsInTheSpec(): void
    {
        $this->assertNotSame('public', SiteRouteUtils::getSystemApiRouteAuthPolicy('v1/session/assurance', 'GET'));
        $this->assertNotSame('public', SiteRouteUtils::getSystemApiRouteAuthPolicy('v1/session/reauthenticate', 'POST'));
    }

    // ---------- POST session/reauthenticate ----------

    public function testAnswersANonceForTheScopeWhenThePasswordIsRight(): void
    {
        $this->signIn();
        $res = $this->route('v1/session/reauthenticate', 'POST', array('scope' => 'custom-code.save', 'password' => 'correct-horse'));
        $this->assertSame(200, $res['status']);
        $this->assertSame('no-store', $res['headers']['Cache-Control']);
        $this->assertSame('custom-code.save', $res['body']['data']['scope']);
        $this->assertGreaterThan((int) floor(microtime(true) * 1000), $res['body']['data']['expiresAt']);
        $_SERVER['HTTP_X_HAXCMS_REAUTHENTICATION'] = $res['body']['data']['nonce'];
        $this->assertTrue(HAXCMSReauthentication::check($this->haxcms, 'custom-code.save'));
    }

    public function testRefusesABodyWithoutAWellFormedScopeAndAPassword(): void
    {
        $this->signIn();
        $bodies = array(
            null,
            array(),
            array('scope' => 'custom-code.save'),
            array('password' => 'correct-horse'),
            array('scope' => 'save', 'password' => 'correct-horse'),
            array('scope' => 'custom-code.save', 'password' => ''),
            array('scope' => 'custom-code.save', 'password' => 7),
            array('scope' => 'custom-code.save', 'password' => str_repeat('x', 1025)),
        );
        foreach ($bodies as $body) {
            $res = $this->route('v1/session/reauthenticate', 'POST', $body);
            $this->assertSame(400, $res['status'], json_encode($body));
            $this->assertSame('REAUTH_INPUT_INVALID', $res['body']['data']['code']);
        }
    }

    public function testAWrongPasswordIsRefusedCountedAndLocksOutLikeSignIn(): void
    {
        $this->signIn();
        for ($i = 0; $i < 3; $i++) {
            $res = $this->route('v1/session/reauthenticate', 'POST', array('scope' => 'custom-code.save', 'password' => 'wrong-' . $i));
            $this->assertSame(401, $res['status']);
            $this->assertSame('That password is not correct', $res['body']['data']['message']);
            $this->assertSame('REAUTH_PASSWORD_INVALID', $res['body']['data']['code']);
        }
        $blocked = $this->route('v1/session/reauthenticate', 'POST', array('scope' => 'custom-code.save', 'password' => 'correct-horse'));
        $this->assertSame(429, $blocked['status'], 'the right password does not get through');
        $this->assertGreaterThan(0, (int) $blocked['headers']['Retry-After']);
        $this->assertSame('AUTH_RATE_LIMITED', $blocked['body']['data']['code']);
        // the same counter as session/login: that door is shut too
        $this->assertGreaterThan(0, $this->haxcms->loginThrottleRetryAfter('alice'));
    }

    public function testReauthenticateWantsARealAccessTokenAndThatUsersRequestToken(): void
    {
        $body = array('scope' => 'custom-code.save', 'password' => 'correct-horse');
        $res = $this->route('v1/session/reauthenticate', 'POST', $body);
        $this->assertSame(401, $res['status']);
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer not-a-token';
        $_SERVER['HTTP_X_HAXCMS_USER_TOKEN'] = $this->haxcms->getRequestToken('alice');
        $res = $this->route('v1/session/reauthenticate', 'POST', $body);
        $this->assertSame(401, $res['status']);
        $this->signIn('alice', '');
        $res = $this->route('v1/session/reauthenticate', 'POST', $body);
        $this->assertSame(403, $res['status']);
    }
}
