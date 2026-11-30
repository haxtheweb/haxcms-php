<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SiteRoutesTestHelpers.php';
require_once dirname(__DIR__, 2) . '/lib/siteRoutes/SiteApiSecurity.php';

/**
 * On a HAXiam deployment a site API credential only works inside the tenant
 * the request is rooted in (users/<name>), compared exactly as written. All
 * tenants share one signing key, so without this a token issued to one user
 * would verify inside another user's sites. Outside HAXiam nothing changes.
 * A bearer whose user is not a user of this deployment is refused too.
 */
class SiteApiIamTenantGateTest extends TestCase
{
    private $savedServer = array();
    private $savedPolicies = null;
    private $policyProperty = null;
    private $hadHaxcms = false;
    private $savedHaxcms = null;
    private $key;

    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        $_SERVER['REMOTE_ADDR'] = '192.0.2.44';
        putenv('HTTP_AUTHORIZATION');
        $this->hadHaxcms = array_key_exists('HAXCMS', $GLOBALS);
        if ($this->hadHaxcms) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        $this->policyProperty = new ReflectionProperty('SiteRouteUtils', 'siteApiAuthPolicies');
        $this->savedPolicies = $this->policyProperty->getValue();
        $this->policyProperty->setValue(null, null);
        $policies = SiteRouteUtils::readSiteApiAuthPoliciesFromOpenApiSpec();
        $policies['post:v1/phpunit-tenant-probe'] = 'authenticated';
        $policies['get:v1/phpunit-tenant-public-probe'] = 'public';
        $this->policyProperty->setValue(null, $policies);
        $this->key = bin2hex(random_bytes(16));
        // the fallback throttle notice is not what these tests are about
        (new ReflectionProperty(HAXCMS::class, 'loginThrottleBackendWarned'))->setValue(null, true);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
        $this->policyProperty->setValue(null, $this->savedPolicies);
        if ($this->hadHaxcms) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
    }

    /**
     * $sessionUser plays HAXiam's signed-in account (IAM::validateUser and
     * IAM::loginTest accept only that name).
     */
    private function haxcms($iam, $tenant, $sessionUser)
    {
        $h = (new ReflectionClass(SiteApiTenantGateHaxcms::class))->newInstanceWithoutConstructor();
        $h->privateKey = $this->key;
        $h->salt = 'salt';
        $h->config = new stdClass();
        $h->config->iam = $iam;
        $h->user = new stdClass();
        $h->user->name = $sessionUser;
        $h->user->password = password_hash('pw-' . $this->key, PASSWORD_DEFAULT);
        $h->superUser = new stdClass();
        $h->superUser->name = 'admin-' . $this->key;
        $h->superUser->password = password_hash('admin-pw-' . $this->key, PASSWORD_DEFAULT);
        $h->tenant = $tenant;
        $cacheProp = new ReflectionProperty(HAXCMS::class, 'cache');
        $cacheProp->setValue($h, null);
        $GLOBALS['HAXCMS'] = $h;
        return $h;
    }

    private function bearerFor($user)
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . JWT::encode(
            array('user' => $user, 'iat' => time(), 'exp' => time() + 600),
            $this->key . 'salt'
        );
    }

    private function access($route = 'v1/phpunit-tenant-probe', $method = 'POST')
    {
        $context = makeSiteRouteContext(new SiteRoutesFakeSite(), array(), $route);
        return SiteApiSecurity::validateSiteApiAccess($context, $route, $method);
    }

    public function testOwnTenantBearerIsAllowed(): void
    {
        $this->haxcms(true, 'jane.doe', 'jane.doe');
        $this->bearerFor('jane.doe');
        $result = $this->access();
        $this->assertTrue($result['allowed']);
        $this->assertSame('jane-doe', $result['userName']);
    }

    public function testOtherTenantsBearerIsRefused(): void
    {
        // mallory is signed in (so the token validates) but the request is
        // rooted in jane.doe's tenant
        $this->haxcms(true, 'jane.doe', 'mallory');
        $this->bearerFor('mallory');
        $result = $this->access();
        $this->assertFalse($result['allowed']);
        $this->assertSame(403, $result['status']);
        $this->assertSame('Access denied', $result['message']);
    }

    public function testNamesThatNormalizeAlikeAreDifferentTenants(): void
    {
        // jane-doe, jane.doe and jane@doe all become "jane-doe" as machine
        // names; the tenant check must not treat them as one account
        foreach (array('jane-doe', 'jane@doe', 'Jane.Doe') as $other) {
            $this->haxcms(true, 'jane.doe', $other);
            $this->bearerFor($other);
            $result = $this->access();
            $this->assertFalse($result['allowed'], $other);
            $this->assertSame(403, $result['status'], $other);
        }
    }

    public function testRequestOutsideAnyTenantIsRefusedOnHaxiam(): void
    {
        $this->haxcms(true, null, 'jane.doe');
        $this->bearerFor('jane.doe');
        $this->assertFalse($this->access()['allowed']);
    }

    public function testBearerForAUserThisDeploymentDoesNotAcceptIsInvalid(): void
    {
        // a token for jane.doe presented where no one (or someone else) is
        // signed in: signature valid, user not valid here
        $this->haxcms(true, 'jane.doe', null);
        $this->bearerFor('jane.doe');
        $result = $this->access();
        $this->assertFalse($result['allowed']);
        $this->assertSame(403, $result['status']);
        $this->assertSame('Invalid bearer token', $result['message']);
    }

    public function testOtherTenantsBasicCredentialsAreRefused(): void
    {
        $this->haxcms(true, 'jane.doe', 'mallory');
        $_SERVER['HTTP_AUTHORIZATION'] = 'Basic ' . base64_encode('mallory:pw-' . $this->key);
        $result = $this->access();
        $this->assertFalse($result['allowed']);
        $this->assertSame(403, $result['status']);
    }

    public function testOtherTenantsBearerIsAnonymousOnPublicRoutes(): void
    {
        $this->haxcms(true, 'jane.doe', 'mallory');
        $this->bearerFor('mallory');
        $result = $this->access('v1/phpunit-tenant-public-probe', 'GET');
        $this->assertTrue($result['allowed']);
        $this->assertFalse($result['authenticated']);
        $this->assertNull($result['userName']);
    }

    public function testOwnTenantBearerIsAnIdentityOnPublicRoutes(): void
    {
        $this->haxcms(true, 'jane.doe', 'jane.doe');
        $this->bearerFor('jane.doe');
        $result = $this->access('v1/phpunit-tenant-public-probe', 'GET');
        $this->assertTrue($result['authenticated']);
    }

    public function testSingleTenantInstallsAreUnchanged(): void
    {
        $this->haxcms(false, null, 'alice');
        $this->bearerFor('alice');
        $result = $this->access();
        $this->assertTrue($result['allowed']);
        $this->assertSame('alice', $result['userName']);
    }

    public function testAuthenticatedUserNameKeepsTheWrittenFormWhenAsked(): void
    {
        // the reissued token after a JWT revalidate (login.php) and the
        // tenant checks use the written form; request tokens keep the
        // machine-name form they have always been bound to
        $h = $this->haxcms(true, 'jane.doe', 'jane.doe');
        $h->sessionJwt = JWT::encode(
            array('id' => $h->getRequestToken('user'), 'user' => 'jane.doe', 'iat' => time(), 'exp' => time() + 600),
            $this->key . 'salt'
        );
        $this->assertSame('jane.doe', $h->getAuthenticatedUserName(TRUE));
        $this->assertSame('jane-doe', $h->getAuthenticatedUserName());
    }

    public function testSystemRouteTenantCheckComparesExactNames(): void
    {
        $h = $this->haxcms(true, 'jane.doe', 'jane-doe');
        $h->sessionJwt = JWT::encode(
            array('id' => $h->getRequestToken('user'), 'user' => 'jane-doe', 'iat' => time(), 'exp' => time() + 600),
            $this->key . 'salt'
        );
        $_SERVER['REQUEST_URI'] = '/system/api/v1/sites';
        $result = $h->validateIAMRouteAuthorization(true);
        $this->assertFalse($result['allowed']);
        $h->user->name = 'jane.doe';
        $h->sessionJwt = JWT::encode(
            array('id' => $h->getRequestToken('user'), 'user' => 'jane.doe', 'iat' => time(), 'exp' => time() + 600),
            $this->key . 'salt'
        );
        $this->assertTrue($h->validateIAMRouteAuthorization(true)['allowed']);
    }
}

/**
 * The real HAXCMS with the HAXiam tenant root supplied by the test
 * (HAXCMS_ROOT is a constant) and HAXiam's validate-user rule: only the
 * signed-in account (user->name) is a valid user.
 */
class SiteApiTenantGateHaxcms extends HAXCMS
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

    public function testLogin($name, $pass, $adminFallback = false)
    {
        return $this->safeStringCompare((string) $this->user->name, $name) && password_verify($pass, $this->user->password);
    }
}
