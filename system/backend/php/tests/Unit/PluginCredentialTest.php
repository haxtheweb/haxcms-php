<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/SiteRoutesTestHelpers.php';
require_once dirname(__DIR__, 2) . '/lib/siteRoutes/SiteApiSecurity.php';
require_once dirname(__DIR__, 2) . '/lib/plugins/HAXCMSPluginRoutes.php';
require_once dirname(__DIR__, 2) . '/lib/plugins/HAXCMSPluginCredential.php';

/**
 * A bearer token a plugin issued is accepted as the person who approved it,
 * for this one request. The same rules as haxcms-nodejs
 * test/unit/plugin-credential.test.cjs.
 */
class PluginCredentialTest extends TestCase
{
    private const TOKEN = 'hax_at_00ff';
    private $savedServer = array();
    private $savedCookie = array();
    private $haxcms;

    protected function setUp(): void
    {
        $this->savedServer = $_SERVER;
        $this->savedCookie = $_COOKIE;
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . self::TOKEN;
        $_SERVER['HTTP_COOKIE'] = 'session=1';
        $_COOKIE = array('session' => '1');
        HAXCMSPluginCredential::$presented = null;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
        $_COOKIE = $this->savedCookie;
        HAXCMSPluginCredential::$presented = null;
        http_response_code(200);
    }

    private function send($method, $suffix, $answer = null, $scope = 'system')
    {
        $this->haxcms = new PluginCredentialHaxcms();
        $h = new PluginCredentialHost($answer ?? function ($subject) {
            return array('subject' => array('user' => array('id' => 'root_admin')) + $subject);
        });
        ob_start();
        try {
            $answered = HAXCMSPluginCredential::offer($h, $this->haxcms, self::TOKEN, $method, $scope, $suffix);
        } finally {
            $body = ob_get_clean();
        }
        return array('answered' => $answered, 'body' => json_decode((string) $body, true), 'asked' => $h->asked);
    }

    public function testAnAcceptedTokenBecomesThePersonWithoutTheCookie(): void
    {
        $r = $this->send('GET', 'v1/sites');
        $this->assertFalse($r['answered']);
        $this->assertSame('Bearer a.root.admin.c', $_SERVER['HTTP_AUTHORIZATION']);
        $this->assertSame('a.root.admin.c', $this->haxcms->sessionJwt);
        $this->assertSame(self::TOKEN, HAXCMSPluginCredential::$presented);
        $this->assertArrayNotHasKey('HTTP_COOKIE', $_SERVER);
        $this->assertSame(array(), $_COOKIE);
        $this->assertSame('rest.before.request', $r['asked'][0]);
        $this->assertSame('/system/api/v1/sites', $r['asked'][1]['path']);
        $this->assertArrayNotHasKey('cookie', $r['asked'][1]['headers']);
    }

    public function testARefusalByThePluginEndsTheRequest(): void
    {
        $r = $this->send('POST', 'v1/sites', function () { return array('veto' => array('status' => 403, 'message' => 'read-only')); });
        $this->assertTrue($r['answered']);
        $this->assertSame(403, $r['body']['status']);
        $this->assertSame('read-only', $r['body']['data']['message']);
        $this->assertNull(HAXCMSPluginCredential::$presented);
    }

    public function testATokenNobodyKnowsIsLeftAsItWas(): void
    {
        foreach (array(null, array(), array('id' => ''), array('id' => 'nobody')) as $user) {
            $r = $this->send('GET', 'v1/sites', function ($subject) use ($user) { return array('subject' => array('user' => $user) + $subject); });
            $this->assertFalse($r['answered']);
            $this->assertSame('Bearer ' . self::TOKEN, $_SERVER['HTTP_AUTHORIZATION']);
            $this->assertNull(HAXCMSPluginCredential::$presented);
        }
    }

    public function testSignInSignOutAndTokenRoutesAreRefusedInAnySpelling(): void
    {
        foreach (array(array('POST', 'v1/session/refresh'), array('GET', 'v1/session/refresh'), array('POST', 'v1/Session/Login/'), array('DELETE', 'v1/session'), array('POST', 'v1/session/connection-settings')) as $r) {
            $out = $this->send($r[0], $r[1]);
            $this->assertTrue($out['answered'], $r[1]);
            $this->assertSame(403, $out['body']['status'], $r[1]);
        }
        foreach (array('v1/session', 'v1/session/user', 'v1/session/connection-settings') as $suffix) {
            $this->assertFalse($this->send('GET', $suffix)['answered'], $suffix);
        }
    }

    public function testAPathIsDecidedOnInOneSpellingAndAPluginsRouteIsNamed(): void
    {
        $r = $this->send('GET', 'v1/Configuration/API-Keys/');
        $this->assertSame('/system/api/v1/configuration/api-keys', $r['asked'][1]['path']);
        $this->assertNull($r['asked'][1]['plugin']);
        $r = $this->send('POST', 'v1/Plugins/demo/settings');
        $this->assertSame('demo', $r['asked'][1]['plugin']);
        $this->assertNull($r['asked'][1]['operationId']);
        $this->assertNull($this->send('GET', 'v1/plugins/contributions')['asked'][1]['plugin']);
    }

    public function testAnAddressThatNamesBothApisIsRefusedBeforeAnyPluginIsAsked(): void
    {
        foreach ([
            ['GET', 'site', 'z/system/api/v1/configuration/api-keys'],
            ['POST', 'site', 'z/system/api/v1/session/refresh'],
            ['GET', 'site', 'z/System/Api/v1/session'],
            ['GET', 'system', 'v1/sites/x/api/v1/items'],
            ['GET', 'site', 'system/api'],
        ] as $case) {
            $r = $this->send($case[0], $case[2], null, $case[1]);
            $this->assertTrue($r['answered'], $case[2]);
            $this->assertSame(400, http_response_code(), $case[2]);
            $this->assertSame(400, $r['body']['status'], $case[2]);
            $this->assertCount(0, array_filter($r['asked'], function ($a) { return ($a['hook'] ?? null) === 'rest.before.request' || isset($a['path']); }), $case[2]);
        }
        // a path that only looks alike is one API's
        $r = $this->send('GET', 'v1/items', null, 'site');
        $this->assertFalse($r['answered']);
    }

    public function testTheShippedMcpPluginKeepsASiteBoundTokenToItsOwnSite(): void
    {
        require_once dirname(__DIR__, 2) . '/lib/plugins/spec/optional-plugins/mcp/src/php/Plugin.php';
        $mcp = new McpPlugin();
        $ctx = (object) array(
            'settings' => array('readOnly' => false, 'serverUrl' => 'https://mcp.example'),
            'site' => null,
            'plugins' => new class { public function operations($q = array()) { return array(); } },
        );
        $grant = array('scopes' => array('mcp:read', 'mcp:write'), 'site' => 'site-a');
        // what this backend hands a plugin for an address its router resolved, decided by the plugin it ships
        $ask = function ($method, $scope, $suffix, $siteName = null) use ($mcp, $ctx, $grant) {
            $site = $siteName === null ? null : (object) array('manifest' => (object) array('metadata' => (object) array('site' => (object) array('name' => $siteName))));
            $h = new PluginCredentialHost(function ($subject) { return array('subject' => $subject); });
            ob_start();
            try {
                HAXCMSPluginCredential::offer($h, new PluginCredentialHaxcms(), self::TOKEN, $method, $scope, $suffix, $site);
            } finally {
                ob_end_clean();
            }
            $this->assertSame('rest.before.request', $h->asked[0] ?? null, "$method $scope $suffix");
            $r = $h->asked[1];
            $out = $mcp->oauthResourceCheck($ctx, array('grant' => $grant, 'request' => array(
                'method' => $r['method'], 'path' => $r['path'], 'plugin' => null, 'operationId' => null, 'site' => $r['site'],
            )));
            return ($out['allow'] ?? true) !== false;
        };
        // its own site, and who it is
        $this->assertTrue($ask('GET', 'site', 'v1/items', 'site-a'));
        $this->assertTrue($ask('POST', 'site', 'v1/items', 'site-a'));
        $this->assertTrue($ask('GET', 'site', 'v1/items', 'Site-A'));
        $this->assertTrue($ask('GET', 'system', 'v1/session'));
        $this->assertTrue($ask('GET', 'system', 'v1/sites/site-a'));
        // every other site, the list of sites, and anything that writes to the system
        $this->assertFalse($ask('GET', 'site', 'v1/items', 'site-b'));
        $this->assertFalse($ask('GET', 'system', 'v1/sites'));
        $this->assertFalse($ask('GET', 'system', 'v1/sites/site-b'));
        $this->assertFalse($ask('GET', 'system', 'v1/sites/site-ab'));
        $this->assertFalse($ask('GET', 'system', 'v1/sites/site-b/download'));
        $this->assertFalse($ask('POST', 'system', 'v1/sites/site-a/archive'));
        $this->assertFalse($ask('GET', 'system', 'v1/users'));
        // a request that names no site cannot be the token's site
        $this->assertFalse($ask('GET', 'site', 'v1/items'));
    }

    public function testAPluginsOwnPageShowsOnlyWhatCoreWrote(): void
    {
        $html = HAXCMSPluginRoutes::pluginPage('demo-page', '<b>"x"', '/system/api/v1/plugins/demo/assets/a.js');
        $this->assertStringContainsString('<main><demo-page></demo-page></main>', $html);
        $this->assertStringContainsString('<title>&lt;b&gt;&quot;x&quot;</title>', $html);
    }
}

class PluginCredentialHaxcms
{
    public $superUser;
    public $sessionJwt;
    public function __construct() { $this->superUser = (object) array('name' => 'root.admin'); }
    public function generateMachineName($name) { return str_replace('.', '_', $name); }
    public function validateUser($name) { return $name === 'root.admin'; }
    public function getJWT($name) { return "a.$name.c"; }
}

class PluginCredentialHost
{
    public $asked = array();
    private $answer;
    public function __construct($answer) { $this->answer = $answer; }
    public function get($id) { return null; }
    public function flushLog() {}
    public function fire($hook, $subject) { $this->asked = array($hook, $subject); return ($this->answer)($subject); }
}
