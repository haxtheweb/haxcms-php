<?php
/**
 * Job routes and running a job without PHP-FPM (haxtheweb/issues#3460).
 * Mirrors haxcms-nodejs test/unit/jobs-routes.test.cjs.
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/HAXCMSJobs.php';
require_once __DIR__ . '/../../lib/systemRoutes/SystemApiRequestContext.php';

class JobsRoutesFakeHaxcms
{
    public $configDirectory;
    public $user = '';

    public function getActiveUserName()
    {
        return $this->user;
    }
}

class JobsRoutesTest extends TestCase
{
    private $configDir;
    private $savedHaxcms;
    private $savedServer;
    private $routePath;

    protected function setUp(): void
    {
        $this->routePath = dirname(__DIR__, 2) . '/lib/systemRoutes/v1/jobs.php';
        $this->savedHaxcms = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        $this->savedServer = $_SERVER;
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        http_response_code(200);
        $this->configDir = sys_get_temp_dir() . '/haxcms_jobs_route_' . bin2hex(random_bytes(6));
        @mkdir($this->configDir, 0700, true);
        $GLOBALS['HAXCMS'] = new JobsRoutesFakeHaxcms();
        $GLOBALS['HAXCMS']->configDirectory = $this->configDir;
        HAXCMSJobs::registerKind('route-test', array(
            'steps' => array('one', 'two'),
            'run' => function ($input, $ctx) {
                $ctx->step('one', array('done' => 1, 'total' => 2));
                $ctx->step('two', array('done' => 2, 'total' => 2));
                return array('url' => 'files/out.zip');
            },
        ));
        HAXCMSJobs::registerKind('route-fail', array(
            'steps' => array('one'),
            'run' => function () {
                throw new RuntimeException('EACCES /srv/private/thing');
            },
        ));
    }

    protected function tearDown(): void
    {
        HAXCMSJobs::unregisterKind('route-test');
        HAXCMSJobs::unregisterKind('route-fail');
        if ($this->savedHaxcms !== null) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        $_SERVER = $this->savedServer;
        $this->removeTree($this->configDir);
    }

    private function removeTree($dir)
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            $path = $dir . '/' . $name;
            is_dir($path) && !is_link($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function call($user, $routeSuffix, $method = 'GET', $params = array())
    {
        $GLOBALS['HAXCMS']->user = $user;
        $_SERVER['REQUEST_METHOD'] = $method;
        $context = (new ReflectionClass('SystemApiRequestContext'))->newInstanceWithoutConstructor();
        $context->apiBasePath = '/system/api';
        $context->routeSuffix = $routeSuffix;
        $context->method = $method;
        $context->body = array();
        $context->params = $params;
        $handler = require $this->routePath;
        ob_start();
        $handler($context);
        $raw = ob_get_clean();
        return array('data' => json_decode($raw, true), 'code' => http_response_code());
    }

    public function testWithoutFpmAJobRunsInsideTheRequestThatStartsIt()
    {
        $this->assertFalse(function_exists('fastcgi_finish_request'));
        $job = HAXCMSJobs::startJob($GLOBALS['HAXCMS'], 'route-test', array(), 'ada');
        $this->assertSame('done', $job['state']);
        $this->assertSame(array('url' => 'files/out.zip'), $job['result']);
        $this->assertSame(array('done' => 2, 'total' => 2), $job['progress']);
        $read = $this->call('ada', 'v1/jobs/' . $job['id'], 'GET', array('jobId' => $job['id']));
        $this->assertSame(200, $read['code']);
        $this->assertSame('done', $read['data']['data']['job']['state']);
    }

    public function testAnUnexpectedErrorReachesTheClientAsTheGeneralMessage()
    {
        $job = HAXCMSJobs::startJob($GLOBALS['HAXCMS'], 'route-fail', array(), 'ada');
        $this->assertSame('failed', $job['state']);
        $this->assertSame(HAXCMSJobs::GENERAL_ERROR, $job['error']);
        $this->assertStringNotContainsString('/srv/private', json_encode($job));
    }

    public function testListIsThePersonsOwnJobsAndAnotherPersonsJobIs404()
    {
        $job = HAXCMSJobs::startJob($GLOBALS['HAXCMS'], 'route-test', array(), 'ada');
        $mine = $this->call('ada', 'v1/jobs');
        $this->assertSame(200, $mine['code']);
        $this->assertSame($job['id'], $mine['data']['data']['jobs'][0]['id']);
        $theirs = $this->call('grace', 'v1/jobs');
        $this->assertSame(array(), $theirs['data']['data']['jobs']);
        $peek = $this->call('grace', 'v1/jobs/' . $job['id'], 'GET', array('jobId' => $job['id']));
        $this->assertSame(404, $peek['code']);
        $cancel = $this->call('grace', 'v1/jobs/' . $job['id'] . '/cancel', 'POST', array('jobId' => $job['id']));
        $this->assertSame(404, $cancel['code']);
        $bad = $this->call('ada', 'v1/jobs/x', 'GET', array('jobId' => '../plugins/logging'));
        $this->assertSame(404, $bad['code']);
    }

    public function testCancellingAFinishedJobIs409()
    {
        $job = HAXCMSJobs::startJob($GLOBALS['HAXCMS'], 'route-test', array(), 'ada');
        $again = $this->call('ada', 'v1/jobs/' . $job['id'] . '/cancel', 'POST', array('jobId' => $job['id']));
        $this->assertSame(409, $again['code']);
    }
}
