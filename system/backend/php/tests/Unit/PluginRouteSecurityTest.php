<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SiteRoutesTestHelpers.php';
require_once dirname(__DIR__, 2) . '/lib/siteRoutes/SiteApiSecurity.php';
require_once dirname(__DIR__, 2) . '/lib/plugins/HAXCMSPluginRoutes.php';

/**
 * The plugin routes (system/api/v1/plugins, x/api/v1/plugins) answer before
 * the system and site routers apply their route policy, so they keep the same
 * rules themselves:
 *  - on HAXiam a credential is an identity only in its own tenant;
 *  - an operation's declared security decides who may call it, and an
 *    operation that declares none fails closed;
 *  - a site token is asked for by name and a user token never stands in;
 *  - what is on for the whole system changes only for the superUser;
 *  - the session cookie is never handed to a plugin;
 *  - a plugin folder is never served as static files.
 */
class PluginRouteSecurityTest extends TestCase
{
    private $savedServer = array();
    private $hadHaxcms = false;
    private $savedHaxcms = null;
    private $key;

    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION'], $_SERVER['HTTP_COOKIE']);
        // not the CLI: the CLI holds every credential
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        $_SERVER['REMOTE_ADDR'] = '192.0.2.44';
        putenv('HTTP_AUTHORIZATION');
        $this->hadHaxcms = array_key_exists('HAXCMS', $GLOBALS);
        if ($this->hadHaxcms) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        $this->key = bin2hex(random_bytes(16));
        (new ReflectionProperty(HAXCMS::class, 'loginThrottleBackendWarned'))->setValue(null, true);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
        if ($this->hadHaxcms) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
    }

    /** $sessionUser plays the signed-in account; on HAXiam only that name is a valid user. */
    private function haxcms($iam, $tenant, $sessionUser)
    {
        $h = (new ReflectionClass(PluginRouteSecurityHaxcms::class))->newInstanceWithoutConstructor();
        $h->privateKey = $this->key;
        $h->salt = 'salt';
        $h->config = new stdClass();
        $h->config->iam = $iam;
        $h->user = new stdClass();
        $h->user->name = $sessionUser;
        $h->user->password = password_hash('pw-' . $this->key, PASSWORD_DEFAULT);
        $h->superUser = new stdClass();
        $h->superUser->name = 'root.admin';
        $h->superUser->password = password_hash('admin-pw-' . $this->key, PASSWORD_DEFAULT);
        $h->tenant = $tenant;
        (new ReflectionProperty(HAXCMS::class, 'cache'))->setValue($h, null);
        $GLOBALS['HAXCMS'] = $h;
        return $h;
    }

    /** Signs $user in the way a request does: the bearer token and, for the system router's check, the session. */
    private function signIn($h, $user)
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . JWT::encode(
            array('user' => $user, 'iat' => time(), 'exp' => time() + 600),
            $this->key . 'salt'
        );
        $h->sessionJwt = JWT::encode(
            array('id' => $h->getRequestToken('user'), 'user' => $user, 'iat' => time(), 'exp' => time() + 600),
            $this->key . 'salt'
        );
    }

    private function site($name = 'course')
    {
        $site = new SiteRoutesFakeSite();
        $site->manifest->metadata->site->name = $name;
        return $site;
    }

    private function siteContext($site, $suffix = 'v1/plugins')
    {
        return makeSiteRouteContext($site, array(), $suffix);
    }

    private function systemContext($method, $suffix)
    {
        return new PluginRouteSecurityContext($method, $suffix);
    }

    // ---- HAXiam: a credential is an identity only in its own tenant ----

    public function testAnotherTenantsCredentialIsAnonymousOnSitePluginRoutes(): void
    {
        // mallory is signed in and holds the tokens of her own account and of her own site, which is also named
        // "course"; the request is rooted in jane.doe's tenant
        $h = $this->haxcms(true, 'jane.doe', 'mallory');
        $this->signIn($h, 'mallory');
        $_SERVER['HTTP_X_HAXCMS_USER_TOKEN'] = $h->getRequestToken('mallory');
        $_SERVER['HTTP_X_HAXCMS_SITE_TOKEN'] = $h->getRequestToken('mallory:course');
        $site = $this->site();
        $auth = HAXCMSPluginRoutes::resolveAuth($this->siteContext($site), $site);
        $this->assertSame('', $auth['userName']);
        $this->assertFalse($auth['jwt']);
        $this->assertFalse($auth['userToken']);
        $this->assertFalse($auth['siteToken']);
        $this->assertFalse($auth['admin']);
        $this->assertSame('none', HAXCMSPluginRoutes::credentialsOf($auth));
    }

    public function testOwnTenantCredentialIsAnIdentityOnSitePluginRoutes(): void
    {
        $h = $this->haxcms(true, 'jane.doe', 'jane.doe');
        $this->signIn($h, 'jane.doe');
        $_SERVER['HTTP_X_HAXCMS_SITE_TOKEN'] = $h->getSiteTokenForSiteName('course');
        $site = $this->site();
        $auth = HAXCMSPluginRoutes::resolveAuth($this->siteContext($site), $site);
        $this->assertSame('jane-doe', $auth['userName']);
        $this->assertTrue($auth['jwt']);
        $this->assertTrue($auth['siteToken']);
    }

    public function testNamesThatNormalizeAlikeAreDifferentTenantsOnPluginRoutes(): void
    {
        foreach (array('jane-doe', 'jane@doe', 'Jane.Doe') as $other) {
            $h = $this->haxcms(true, 'jane.doe', $other);
            $this->signIn($h, $other);
            $site = $this->site();
            $auth = HAXCMSPluginRoutes::resolveAuth($this->siteContext($site), $site);
            $this->assertFalse($auth['jwt'], $other);
        }
    }

    public function testAnotherTenantsCredentialIsAnonymousOnSystemPluginRoutes(): void
    {
        $h = $this->haxcms(true, 'jane.doe', 'mallory');
        $this->signIn($h, 'mallory');
        $_SERVER['REQUEST_URI'] = '/system/api/v1/plugins';
        $_SERVER['HTTP_X_HAXCMS_USER_TOKEN'] = $h->getRequestToken('mallory');
        $auth = HAXCMSPluginRoutes::resolveAuth($this->systemContext('GET', 'v1/plugins'), null);
        $this->assertFalse($auth['jwt']);
        $this->assertFalse($auth['userToken']);

        $h = $this->haxcms(true, 'jane.doe', 'jane.doe');
        $this->signIn($h, 'jane.doe');
        $auth = HAXCMSPluginRoutes::resolveAuth($this->systemContext('GET', 'v1/plugins'), null);
        $this->assertTrue($auth['jwt']);
    }

    public function testSingleTenantInstallsAreUnchanged(): void
    {
        $h = $this->haxcms(false, null, 'alice');
        $this->signIn($h, 'alice');
        $_SERVER['HTTP_X_HAXCMS_USER_TOKEN'] = $h->getRequestToken('alice');
        $_SERVER['HTTP_X_HAXCMS_SITE_TOKEN'] = $h->getSiteTokenForSiteName('course');
        $site = $this->site();
        $auth = HAXCMSPluginRoutes::resolveAuth($this->siteContext($site), $site);
        $this->assertSame('alice', $auth['userName']);
        $this->assertTrue($auth['jwt']);
        $this->assertTrue($auth['userToken']);
        $this->assertTrue($auth['siteToken']);
        $this->assertFalse($auth['admin']);
        $this->assertSame('both', HAXCMSPluginRoutes::credentialsOf($auth));
    }

    // ---- an operation's declared security ----

    private function op(?array $security = null, $public = false)
    {
        return array('operationId' => 'x', 'public' => $public, 'security' => $security === null ? array() : $security);
    }

    public function testAnOperationThatDeclaresNoSecurityFailsClosed(): void
    {
        $nobody = array('jwt' => false, 'userToken' => false, 'siteToken' => false);
        $jwtOnly = array('jwt' => true, 'userToken' => false, 'siteToken' => false);
        $user = array('jwt' => true, 'userToken' => true, 'siteToken' => false);
        $siteHolder = array('jwt' => true, 'userToken' => false, 'siteToken' => true);
        foreach (array($this->op(), $this->op(array(array()))) as $op) {
            $this->assertSame(array('error' => 'unauthorized'), HAXCMSPluginRoutes::operationAccess($op, $nobody, 'site'));
            $this->assertIsArray(HAXCMSPluginRoutes::operationAccess($op, $jwtOnly, 'site'));
            $this->assertIsArray(HAXCMSPluginRoutes::operationAccess($op, $user, 'site'), 'a site operation asks for the site token');
            $this->assertNull(HAXCMSPluginRoutes::operationAccess($op, $siteHolder, 'site'));
            $this->assertIsArray(HAXCMSPluginRoutes::operationAccess($op, $jwtOnly, 'system'));
            $this->assertNull(HAXCMSPluginRoutes::operationAccess($op, $user, 'system'));
        }
        // the spec fixture that declares none reaches the engine only with the scope's full credentials
        $engine = new HAXCMSPluginEngine(array('specDir' => HAXCMSPluginEngine::defaultSpecDir()));
        $fixture = HAXCMSPluginEngine::defaultSpecDir() . '/conformance/fixtures/fx-no-security';
        if (is_dir($fixture)) {
            $engine->load(array($fixture));
            $ops = $engine->get('fx-no-security')->ops;
            $this->assertIsArray(HAXCMSPluginRoutes::operationAccess($ops['fxNoSecurityOpen'], $nobody, 'site'));
        }
    }

    public function testASiteTokenIsAskedForByNameAndAUserTokenNeverStandsIn(): void
    {
        $op = $this->op(array(array('bearerAuth' => array(), 'siteTokenHeader' => array())));
        $user = array('jwt' => true, 'userToken' => true, 'siteToken' => false);
        $siteHolder = array('jwt' => true, 'userToken' => false, 'siteToken' => true);
        $this->assertSame(
            array('error' => 'X-HAXCMS-Site-Token header is required for this endpoint'),
            HAXCMSPluginRoutes::operationAccess($op, $user, 'site')
        );
        $this->assertNull(HAXCMSPluginRoutes::operationAccess($op, $siteHolder, 'site'));
        // tokens without the access token are nothing
        $this->assertSame(
            array('error' => 'unauthorized'),
            HAXCMSPluginRoutes::operationAccess($op, array('jwt' => false, 'userToken' => true, 'siteToken' => true), 'site')
        );
    }

    public function testAUserTokenRequirementIsMetByTheUserTokenOrOnASiteRouteThatSitesToken(): void
    {
        $op = $this->op(array(array('bearerAuth' => array(), 'userTokenHeader' => array())));
        $jwtOnly = array('jwt' => true, 'userToken' => false, 'siteToken' => false);
        $user = array('jwt' => true, 'userToken' => true, 'siteToken' => false);
        $siteHolder = array('jwt' => true, 'userToken' => false, 'siteToken' => true);
        $this->assertSame(array('error' => HAXCMSPluginEngine::USER_TOKEN_REQUIRED), HAXCMSPluginRoutes::operationAccess($op, $jwtOnly, 'system'));
        $this->assertNull(HAXCMSPluginRoutes::operationAccess($op, $user, 'system'));
        $this->assertNull(HAXCMSPluginRoutes::operationAccess($op, $siteHolder, 'site'));
        $this->assertIsArray(HAXCMSPluginRoutes::operationAccess($op, $siteHolder, 'system'));
    }

    public function testOptionalAndPublicOperations(): void
    {
        $nobody = array('jwt' => false, 'userToken' => false, 'siteToken' => false);
        $jwtOnly = array('jwt' => true, 'userToken' => false, 'siteToken' => false);
        $optional = $this->op(array(array(), array('bearerAuth' => array())));
        $this->assertSame('none', HAXCMSPluginRoutes::operationAccess($optional, $nobody, 'site'));
        $this->assertNull(HAXCMSPluginRoutes::operationAccess($optional, $jwtOnly, 'site'));
        // optional with a stronger requirement: a caller who does not meet it is anonymous, not half signed in
        $optionalSite = $this->op(array(array(), array('bearerAuth' => array(), 'siteTokenHeader' => array())));
        $this->assertSame('none', HAXCMSPluginRoutes::operationAccess($optionalSite, $jwtOnly, 'site'));
        $this->assertNull(HAXCMSPluginRoutes::operationAccess($this->op(null, true), $nobody, 'site'));
        // a scheme this backend does not know is never met
        $unknown = $this->op(array(array('apiKeyHeader' => array())));
        $this->assertIsArray(HAXCMSPluginRoutes::operationAccess($unknown, array('jwt' => true, 'userToken' => true, 'siteToken' => true), 'site'));
    }

    // ---- the engine holds the same line for a caller that does not come through the routes ----

    public function testTheEngineKeepsAnUndeclaredOperationClosed(): void
    {
        $spec = HAXCMSPluginEngine::defaultSpecDir();
        $fixture = $spec . '/conformance/fixtures/fx-no-security';
        if (!is_dir($fixture)) {
            $this->markTestSkipped('the spec copy has no fx-no-security fixture');
        }
        $engine = new HAXCMSPluginEngine(array('specDir' => $spec));
        $engine->load(array($fixture));
        $this->assertSame('active', $engine->get('fx-no-security')->status);
        $none = $engine->call('fxNoSecurityOpen', array(), 'none', '192.0.2.44');
        $this->assertSame(401, $none['status']);
        $jwt = $engine->call('fxNoSecurityOpen', array(), 'jwt');
        $this->assertSame(401, $jwt['status']);
        $this->assertSame(HAXCMSPluginEngine::USER_TOKEN_REQUIRED, $jwt['body']['error']);
        $this->assertNotSame(401, $engine->call('fxNoSecurityOpen', array(), 'both')['status']);
    }

    public function testPluginSiteFilesAreNeverServerFiles(): void
    {
        $engine = new HAXCMSPluginEngine(array('specDir' => HAXCMSPluginEngine::defaultSpecDir()));
        $plugin = new stdClass();
        $plugin->id = 'probe';
        $refused = array(
            'files/.htaccess', 'files/media/.user.ini', 'files/.hidden/photo.jpg',
            'files/shell.php', 'files/shell.PHP.jpg', 'files/deep/run.phtml', 'files/a.phar', '/files/x.cgi',
            'files/../site.json', 'pages/x.html',
        );
        foreach ($refused as $path) {
            try {
                $engine->sitePath($plugin, $path);
                $this->fail($path . ' must be refused');
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('probe', $e->getMessage(), $path);
                $this->assertStringNotContainsString('needs a site', $e->getMessage(), $path);
            }
        }
        // an ordinary name gets past the name rules (and stops only because this engine has no site)
        foreach (array('files/notes.v2.txt', 'files/media/photo.jpg', 'files/phpinfo-notes.md') as $path) {
            try {
                $engine->sitePath($plugin, $path);
            } catch (RuntimeException $e) {
                $this->assertStringNotContainsString('starts with a dot', $e->getMessage(), $path);
                $this->assertStringNotContainsString('never a script', $e->getMessage(), $path);
                $this->assertStringNotContainsString('live under files/', $e->getMessage(), $path);
            }
        }
    }

    // ---- what is on for the whole system changes only for the superUser ----

    private function dispatchSystem($method, $suffix)
    {
        putenv('HAXCMS_PLUGINS');
        ob_start();
        try {
            $answered = HAXCMSPluginRoutes::dispatchSystem($this->systemContext($method, $suffix));
        } finally {
            $raw = ob_get_clean();
        }
        $this->assertTrue($answered);
        return json_decode((string) $raw, true);
    }

    public function testSystemPluginChangesNeedTheSuperUser(): void
    {
        $h = $this->haxcms(false, null, 'alice');
        $this->signIn($h, 'alice');
        $_SERVER['HTTP_X_HAXCMS_USER_TOKEN'] = $h->getRequestToken('alice');
        foreach (array('v1/plugins/log/enable', 'v1/plugins/log/disable', 'v1/plugins/log/settings') as $suffix) {
            $answer = $this->dispatchSystem('POST', $suffix);
            $this->assertSame(403, $answer['status'], $suffix);
            $this->assertSame('Admin access required', $answer['data']['message'], $suffix);
        }
        // no credentials at all is still 401
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTP_X_HAXCMS_USER_TOKEN']);
        $this->assertSame(401, $this->dispatchSystem('POST', 'v1/plugins/log/enable')['status']);
    }

    public function testTheSuperUserIsNamedExactlyAsWritten(): void
    {
        $h = $this->haxcms(false, null, 'alice');
        $this->signIn($h, 'root.admin');
        $auth = HAXCMSPluginRoutes::resolveAuth($this->systemContext('POST', 'v1/plugins/log/enable'), null);
        $this->assertTrue($auth['admin']);
        // root-admin has the same machine name as root.admin and is not the superUser
        $h->user->name = 'root-admin';
        $this->signIn($h, 'root-admin');
        $auth = HAXCMSPluginRoutes::resolveAuth($this->systemContext('POST', 'v1/plugins/log/enable'), null);
        $this->assertTrue($auth['jwt']);
        $this->assertFalse($auth['admin']);
    }

    // ---- what a plugin is handed ----

    public function testTheSessionCookieIsNeverHandedToAPlugin(): void
    {
        $_SERVER['HTTP_COOKIE'] = 'haxcms_refresh_token=secret-value';
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer abc';
        $_SERVER['HTTP_X_PROBE'] = 'kept';
        $headers = HAXCMSPluginRoutes::requestHeaders();
        $this->assertArrayNotHasKey('cookie', $headers);
        $this->assertStringNotContainsString('secret-value', json_encode($headers));
        $this->assertSame('Bearer abc', $headers['authorization']);
        $this->assertSame('kept', $headers['x-probe']);
    }

    // ---- SEC-DEPLOY: a plugin folder is never served as static files ----

    public function testPluginFoldersAreNotServedAsStaticFiles(): void
    {
        $repoRoot = dirname(__DIR__, 5);
        $pattern = '#(^|/)_plugins(/|$)#';
        foreach (array('_plugins/demo/plugin.yaml', '_sites/blog/_plugins/demo/src/php/Plugin.php', '_plugins') as $denied) {
            $this->assertSame(1, preg_match($pattern, $denied), $denied . ' must be refused');
        }
        foreach (array('system/api/v1/plugins/log/assets/screen.js', '_sites/blog/my_plugins/a.js', '_sites/blog/files/_plugins.txt') as $allowed) {
            $this->assertSame(0, preg_match($pattern, $allowed), $allowed . ' must stay reachable');
        }
        $this->assertStringContainsString(
            'RewriteRule "(^|/)_plugins(/|$)" - [F]',
            (string) file_get_contents($repoRoot . '/.htaccess')
        );
        $this->assertStringContainsString(
            'RewriteRule "(^|/)_plugins(/|$)" - [R=404,L]',
            (string) file_get_contents($repoRoot . '/system/boilerplate/site/.htaccess')
        );
        $this->assertStringContainsString(
            "location ~ (^|/)_plugins(/|$) {\n    deny all;\n    return 404;\n}",
            (string) file_get_contents($repoRoot . '/scripts/nginx/haxcms-nginx.conf')
        );
    }

    // ---- SEC-UPLOAD: an unpacked package is only served by its own route ----

    public function testUnpackedPackagesAreNotServedAsStaticFiles(): void
    {
        $repoRoot = dirname(__DIR__, 5);
        // the rule goes by the folder, never by the file's type
        $denied = array(
            '/_sites/blog/files/haxcms-managed/packages/scorm/a1/index.html',
            '/_sites/blog/files/haxcms-managed/packages/scorm/a1/page.xht',
            '/_sites/blog/files/haxcms-managed/packages/scorm/a1/page.shtml',
            '/_sites/blog/FILES/haxcms-managed/Packages/scorm/a1/schema.xsd',
            '/files/haxcms-managed/packages/scorm/a1/run.js',
            '/files/haxcms-managed/packages',
        );
        $allowed = array(
            '/_sites/blog/x/api/v1/plugins/scorm/unpacked/a1/index.html',
            '/_sites/blog/files/haxcms-managed/packages-list/a.png',
            '/_sites/blog/files/haxcms-managed/plugins/scorm/scorm-player.js',
            '/_sites/blog/files/packages/a.png',
        );
        $configs = array(
            '.htaccess' => '/RedirectMatch 404 "(\(\?i\)[^"]*packages[^"]*)"/',
            'system/boilerplate/site/.htaccess' => '/RedirectMatch 404 "(\(\?i\)[^"]*packages[^"]*)"/',
            'scripts/nginx/haxcms-nginx.conf' => '/location ~\* (\S*packages\S*) \{\s+deny all;\s+return 404;\s+\}/',
            '.ddev/nginx-site.conf' => '/location ~\* (\S*packages\S*) \{\s+deny all;\s+return 404;\s+\}/',
        );
        foreach ($configs as $file => $find) {
            $conf = (string) file_get_contents("$repoRoot/$file");
            $this->assertSame(1, preg_match($find, $conf, $m, PREG_OFFSET_CAPTURE), "$file must refuse the packages folder");
            foreach ($denied as $path) {
                $this->assertSame(1, preg_match("#{$m[1][0]}#i", $path), "$file must refuse $path");
            }
            foreach ($allowed as $path) {
                $this->assertSame(0, preg_match("#{$m[1][0]}#i", $path), "$file must leave $path alone");
            }
            if (strpos($file, 'nginx') !== false) {
                // the first regex location that matches wins
                $this->assertLessThan(strpos($conf, 'location ~* /files/.*'), $m[0][1], "$file: the rule comes first");
            }
        }
    }
}

/** What the plugin routes read from a system request. */
class PluginRouteSecurityContext
{
    public $method;
    public $routeSuffix;

    public function __construct($method, $routeSuffix)
    {
        $this->method = $method;
        $this->routeSuffix = $routeSuffix;
    }

    public function getHeader($name)
    {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', (string) $name));
        return isset($_SERVER[$key]) ? $_SERVER[$key] : null;
    }
}

/**
 * The real HAXCMS with the HAXiam tenant root supplied by the test
 * (HAXCMS_ROOT is a constant) and HAXiam's validate-user rule: only the
 * signed-in account (user->name) is a valid user.
 */
class PluginRouteSecurityHaxcms extends HAXCMS
{
    public $tenant = null;

    public function getIAMRootTenantUserName()
    {
        return $this->tenant;
    }

    public function getIAMTenantUserName($raw = FALSE)
    {
        if (is_null($this->tenant)) {
            return null;
        }
        return $raw ? $this->tenant : $this->generateMachineName($this->tenant);
    }

    public function validateUser($name)
    {
        if (isset($this->config->iam) && $this->config->iam) {
            return is_string($this->user->name) && $this->user->name !== '' && $this->user->name === $name;
        }
        return parent::validateUser($name);
    }
}
