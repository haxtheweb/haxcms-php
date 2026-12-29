<?php
/**
 * POST x/api/v1/plugins/insights.check (haxtheweb/issues#3575): the results plugins add to core's screens, asked for
 * by name. Invariants: fresh is never implied and is limited per user and site; only a result a manifest declares is
 * passed on; a plugin the site cannot turn on here is not offered. Parity: haxcms-nodejs
 * test/unit/plugin-insights-check.test.cjs.
 */
use PHPUnit\Framework\TestCase;

include_once __DIR__ . '/../../lib/plugins/HAXCMSPluginRoutes.php';
include_once __DIR__ . '/../../lib/plugins/HAXCMSPluginHost.php';
include_once __DIR__ . '/../../lib/plugins/HAXCMSInsightsCheck.php';

class PluginInsightsCheckTest extends TestCase
{
    private function entries()
    {
        return [
            ['id' => 'a', 'title' => 'A', 'status' => 'active', 'settingsEditable' => false],
            ['id' => 'key', 'title' => 'Key', 'status' => 'inactive', 'unmet' => [['key' => 'settings.apiKey']], 'settingsEditable' => true],
            ['id' => 'off', 'title' => 'Off', 'status' => 'disabled', 'offered' => true, 'unfit' => []],
            ['id' => 'hid', 'title' => 'Not offered', 'status' => 'disabled', 'offered' => false],
            ['id' => 'ban', 'title' => 'B', 'status' => 'disabled', 'offered' => true, 'blocked' => true],
            ['id' => 'cant', 'title' => 'C', 'status' => 'disabled', 'offered' => true, 'unfit' => [[]]],
            ['id' => 'bad', 'title' => 'R', 'status' => 'refused', 'offered' => true],
            ['id' => 'idle', 'title' => 'I', 'status' => 'inactive', 'unmet' => [['key' => 'x']]],
        ];
    }

    /** An engine whose every plugin provides audit.<id>, and whose plugin "a" also answers for a name not its own. */
    private function engine()
    {
        return new class {
            public $calls = [];
            public function get($id)
            {
                return (object) ['manifest' => ['implements' => ['log.sink', ['name' => 'insights.check', 'provides' => ["audit.$id"]]]]];
            }
            public function callContract($name, $op, $input)
            {
                $this->calls[] = [$name, $op, $input];
                return [
                    ['plugin' => 'a', 'result' => ['results' => ['audit.a' => ['status' => 'ok'], 'audit.key' => ['status' => 'ok']]]],
                    ['plugin' => 'a', 'result' => null],
                ];
            }
        };
    }

    public function testResultsByNameAndWhatEachPluginNeeds(): void
    {
        $h = $this->engine();
        $r = HAXCMSInsightsCheck::run($h, $this->entries(), ['url' => 'https://field-notes.example.edu/']);
        $this->assertSame(200, $r['status']);
        $this->assertEquals((object) ['audit.a' => ['plugin' => 'a', 'status' => 'ok']], $r['data']['results']);
        $this->assertSame(
            ['a:on', 'key:needs-settings', 'off:off', 'idle:inactive'],
            array_map(function ($p) {
                return $p['plugin'] . ':' . $p['state'];
            }, $r['data']['providers'])
        );
        $this->assertSame(['plugin' => 'key', 'title' => 'Key', 'provides' => ['audit.key'], 'state' => 'needs-settings', 'settingsEditable' => true], $r['data']['providers'][1]);
        // a read is a read: fresh is never passed on by itself
        $this->assertSame([['insights.check', 'check', ['url' => 'https://field-notes.example.edu/']]], $h->calls);
    }

    public function testOnlyTheNamesAskedForAndNobodyIsAskedWhenNoneIsOn(): void
    {
        $h = $this->engine();
        $r = HAXCMSInsightsCheck::run($h, $this->entries(), ['provides' => ['audit.key'], 'fresh' => true]);
        $this->assertSame('{"results":{},"providers":[{"plugin":"key","title":"Key","provides":["audit.key"],"state":"needs-settings","settingsEditable":true}]}', json_encode($r['data']));
        $this->assertSame([], $h->calls);
    }

    public function testRefusesWhatIsNotAResultNameAnAddressOrAListOfPages(): void
    {
        $refusal = function ($body) {
            $r = HAXCMSInsightsCheck::run(null, [], $body);
            return [$r['status'], $r['data']['message'] ?? null];
        };
        $this->assertSame([400, 'provides is required'], $refusal(['fresh' => true]));
        foreach (['audit.a', [], null, ['a'], ['../x'], [1], ["audit.a\n"]] as $v) {
            $this->assertSame([400, 'invalid provides value'], $refusal(['provides' => $v]));
        }
        foreach (['javascript:alert(1)', 'file:///etc/passwd', 'https://me:secret@example.edu/', 'https://example.edu/a b', "https://example.edu/\n", 'https://example.edu/' . str_repeat('a', 2000), 5] as $v) {
            $this->assertSame([400, 'invalid url value'], $refusal(['url' => $v]));
        }
        $this->assertSame([400, 'invalid pages value'], $refusal(['pages' => ['']]));
        foreach ([null, [], 'x'] as $body) {
            $this->assertSame([200, null], $refusal($body));
        }
    }

    public function testNewChecksAreLimitedPerUserAndSiteAndReadsAreNot(): void
    {
        $cache = new class {
            private $kept = [];
            public function store($key, $value, $ttl)
            {
                $this->kept[$key] = $value;
            }
            public function retrieve($key)
            {
                return $this->kept[$key] ?? null;
            }
        };
        $h = $this->engine();
        $ask = function ($who, $now, $fresh = true) use ($h, $cache) {
            return HAXCMSInsightsCheck::run($h, $this->entries(), ['provides' => ['audit.a'], 'fresh' => $fresh], ['rateKey' => $who, 'nowMs' => $now, 'cache' => $cache]);
        };
        for ($i = 0; $i < HAXCMSInsightsCheck::RATE_MAX; $i++) {
            $this->assertSame(200, $ask('u::s', 1000)['status']);
        }
        $refused = $ask('u::s', 1000);
        $this->assertSame(429, $refused['status']);
        $this->assertSame(900, $refused['data']['retryAfterSeconds']);
        $this->assertCount(HAXCMSInsightsCheck::RATE_MAX, $h->calls, 'a refused check asks nobody');
        $this->assertSame(200, $ask('u::s', 1000, false)['status']);
        $this->assertSame(200, $ask('u::other', 1000)['status']);
        $this->assertSame(200, $ask('u::s', 1000 + HAXCMSInsightsCheck::RATE_WINDOW_MS)['status']);
    }

    public function testTheRouteIsListedForSitesOnlyAndNeedsTheSitesCredentials(): void
    {
        $this->assertContains(['post', '/insights.check', true], HAXCMSPluginRoutes::SITE_PLATFORM_ROUTES);
        $this->assertNotContains(['post', '/insights.check', true], HAXCMSPluginRoutes::PLATFORM_ROUTES);
        $context = new class {
            public $routeSuffix = 'v1/plugins/insights.check';
            public $method = 'POST';
            public $auth = null;
            public function getHeader($name)
            {
                return null;
            }
        };
        $site = (object) ['manifest' => (object) ['metadata' => (object) ['site' => (object) ['name' => 'demo']]]];
        ob_start();
        $answered = HAXCMSPluginRoutes::dispatchSite($context, $site);
        $body = json_decode((string) ob_get_clean(), true);
        $this->assertTrue($answered);
        $this->assertSame(401, $body['status']);
        $this->assertArrayNotHasKey('results', $body['data']);
    }

    public function testAPluginMayAskForMoreTimeTwoMinutesAtMost(): void
    {
        foreach ([[null, null], [0, null], ['60000', null], [55000, 55000], [9000000000, 120000]] as [$asked, $given]) {
            $this->assertSame($given, HAXCMSPluginHost::fetchTimeout($asked));
        }
    }

    public function testAFetchSaysItIsHAXcmsUnlessThePluginNamesItself(): void
    {
        $ours = 'HAXcms/1.0 (+https://haxtheweb.org)';
        $this->assertSame(['user-agent' => $ours], HAXCMSPluginHost::fetchHeaders([]));
        $this->assertSame(['accept' => 'text/xml', 'user-agent' => $ours], HAXCMSPluginHost::fetchHeaders(['accept' => 'text/xml']));
        $this->assertSame(['User-Agent' => 'mine'], HAXCMSPluginHost::fetchHeaders(['User-Agent' => 'mine']));
    }
}
