<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/siteRoutes/SiteRouteUtils.php';
require_once __DIR__ . '/../../lib/RequestBodyGuard.php';
require_once __DIR__ . '/../../lib/systemRoutes/SystemApiRouter.php';
require_once __DIR__ . '/SystemApiRouterDispatchTest.php';

/**
 * haxtheweb/issues#3542 V11: JSON bodies the API cannot use are refused with
 * the same status and message haxcms-nodejs's body parser answers
 * (test/unit/app-server-multisite.test.cjs "malformed JSON bodies reach the
 * error middleware as a 400 JSON envelope" and request-error-handler.test.cjs):
 * null, a scalar or JSON that does not parse is 400 "Malformed request body",
 * a body over 10 MB (or over post_max_size, which PHP drops) is 413 "Request
 * body too large". Before, PHP read them as an empty body and went on (a
 * clone even made a site).
 */
final class RequestBodyGuardTest extends TestCase
{
    private $haxcmsBackup;
    private $serverBackup;

    protected function setUp(): void
    {
        $this->haxcmsBackup = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void
    {
        $GLOBALS['HAXCMS'] = $this->haxcmsBackup;
        $_SERVER = $this->serverBackup;
    }

    private function failure($raw, $method = 'POST', $type = 'application/json', $length = null, $postMax = '64M')
    {
        if ($length === null && is_string($raw)) {
            $length = (string) strlen($raw);
        }
        return HAXCMSRequestBodyGuard::failure($method, $type, $length, $raw, $postMax);
    }

    public static function malformedBodies(): array
    {
        return array(
            'null' => array('null'),
            'string' => array('"hello"'),
            'number' => array('1'),
            'boolean' => array('true'),
            'cut off' => array('{"a":'),
            'not json' => array('site=demo'),
            'whitespace only' => array("  \n"),
            'trailing garbage' => array('{"a":1} x'),
        );
    }

    /**
     * @dataProvider malformedBodies
     */
    public function testMalformedJsonIs400($raw): void
    {
        $this->assertSame(
            array('status' => 400, 'message' => 'Malformed request body'),
            $this->failure($raw)
        );
    }

    public static function usableBodies(): array
    {
        return array(
            'object' => array('{"site":{"name":"demo"}}'),
            'empty object' => array('{}'),
            'array' => array('[1,2,3]'),
            'leading whitespace' => array("\n\t {\"a\":1}"),
            'empty body' => array(''),
            // JSON.parse has no depth limit
            'deep' => array(str_repeat('[', 3000) . str_repeat(']', 3000)),
            // body-parser decodes invalid UTF-8 with replacement characters
            'invalid utf-8' => array("{\"a\":\"\xff\"}"),
        );
    }

    /**
     * @dataProvider usableBodies
     */
    public function testUsableJsonPasses($raw): void
    {
        $this->assertNull($this->failure($raw));
    }

    public function testOnlyJsonWritesAreChecked(): void
    {
        foreach (array('GET', 'HEAD', 'OPTIONS') as $method) {
            $this->assertNull($this->failure('null', $method), $method);
        }
        foreach (array('POST', 'PUT', 'PATCH', 'DELETE') as $method) {
            $this->assertNotNull($this->failure('null', $method), $method);
        }
        $this->assertNotNull($this->failure('null', 'POST', 'application/json; charset=utf-8'));
        $this->assertNotNull($this->failure('null', 'POST', 'application/vnd.api+json'));
        $this->assertNull($this->failure('null', 'POST', 'text/plain'));
        $this->assertNull($this->failure('null', 'POST', 'multipart/form-data; boundary=x'));
        $this->assertNull($this->failure('null', 'POST', 'application/x-www-form-urlencoded'));
        $this->assertNull($this->failure('null', 'POST', ''));
    }

    public function testOversizedBodiesAre413(): void
    {
        $tooLarge = array('status' => 413, 'message' => 'Request body too large');
        // over the 10 MB limit haxcms-nodejs sets, by the declared length
        $this->assertSame($tooLarge, $this->failure('', 'POST', 'application/json', '10485761', '64M'));
        $this->assertNull($this->failure('{}', 'POST', 'application/json', '10485760', '64M'));
        // over post_max_size: PHP dropped the body, so it would read as empty
        $this->assertSame($tooLarge, $this->failure('', 'POST', 'application/json', '9000000', '8M'));
        $this->assertNull($this->failure('{}', 'POST', 'application/json', '2', '8M'));
    }

    public function testSystemApiRefusesBeforeAnyCheckOrAction(): void
    {
        // no credentials at all: the 413 comes before the auth check, as in
        // haxcms-nodejs, and the clone route never runs
        $fake = new RouterDispatchFakeHaxcms();
        $fake->basicAuthResult = array('authenticated' => false);
        $GLOBALS['HAXCMS'] = $fake;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/system/api/v1/sites/demo/clone';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        $_SERVER['CONTENT_LENGTH'] = '12582912';
        ob_start();
        $handled = SystemApiRouter::dispatch();
        $output = ob_get_clean();
        $this->assertTrue($handled);
        $this->assertSame(
            array('status' => 413, 'message' => 'Request body too large'),
            json_decode($output, true)
        );
        $this->assertSame(array(), $fake->tokenCalls);
    }

    public function testUnknownRoutesStay404(): void
    {
        $GLOBALS['HAXCMS'] = new RouterDispatchFakeHaxcms();
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['REQUEST_URI'] = '/system/api/v1/no-such-route';
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['CONTENT_TYPE'] = 'application/json';
        $_SERVER['CONTENT_LENGTH'] = '12582912';
        ob_start();
        SystemApiRouter::dispatch();
        $output = ob_get_clean();
        $this->assertSame(404, json_decode($output, true)['status']);
    }
}
