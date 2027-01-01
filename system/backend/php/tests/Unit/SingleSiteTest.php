<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/DeploymentServer.php';
require_once __DIR__ . '/../../lib/SingleSite.php';

/**
 * One site at the web root (SingleSite, haxtheweb/issues#2910), over real
 * HTTP: its address is the address of HAXcms, in every file and answer, and
 * the system's screens are at system/workbench/. The other ways a site is
 * deployed never see any of it.
 */
class SingleSiteTest extends TestCase
{
    use DeploymentServer;

    public static function oneSite(): array
    {
        return array_filter(self::layouts(), function ($name) {
            return strpos($name, 'one-site') === 0;
        }, ARRAY_FILTER_USE_KEY);
    }

    private function settings(array $at, string $page): array
    {
        $answer = $this->get($at, $at['base'] . 'system/api/v1/session/connection-settings', 'GET', "\r\nReferer: http://{$at['host']}" . $page);
        $this->assertSame(1, preg_match('/window\.appSettings\s*=\s*(\{.*\});?\s*$/s', $answer['body'], $found), $answer['status'] . $answer['body'] . file_get_contents($this->workDir . '/server.log'));
        return json_decode($found[1], true);
    }

    #[DataProvider('oneSite')]
    public function testTheSiteIsWhereHaxcmsIs(string $name): void
    {
        $at = $this->layout($name);
        $this->serve($at);
        $page = $this->get($at, $at['base'] . 'two/child');
        $this->assertSame(200, $page['status'], file_get_contents($this->workDir . '/server.log'));
        $this->assertStringContainsString('<base href="' . $at['base'] . '" />', $page['body']);
        $this->assertStringContainsString('body of child', $page['body']);
        $this->assertDoesNotMatchRegularExpression('#_?sites?/demo#', $page['body']);
        $this->assertSame(404, $this->get($at, $at['base'] . 'nothing-here')['status']);
    }

    #[DataProvider('oneSite')]
    public function testItHasOneAddress(string $name): void
    {
        $at = $this->layout($name);
        $this->serve($at);
        foreach (array('_sites/demo/', 'sites/demo/') as $folder) {
            $answer = $this->get($at, $at['base'] . $folder . 'two/child?a=b');
            $this->assertSame(301, $answer['status'], $folder);
            $this->assertSame($at['base'] . 'two/child?a=b', $answer['headers']['location']);
        }
    }

    #[DataProvider('oneSite')]
    public function testTheEditorIsSentToTheSystemScreens(string $name): void
    {
        $at = $this->layout($name);
        $this->serve($at);
        $settings = $this->settings($at, $at['base'] . 'two');
        $this->assertTrue($settings['singleSite']);
        $this->assertSame($at['base'] . 'system/workbench/?admin=admin', $settings['backLink']);
        $this->assertSame($at['base'] . 'x/api', $settings['siteApiBasePath']);
        $this->assertSame('demo', $settings['appStore']['params']['siteName']);
        $this->assertArrayNotHasKey('siteRename', $settings);

        $workbench = $this->get($at, $at['base'] . 'system/workbench/');
        $this->assertSame(200, $workbench['status']);
        $this->assertStringContainsString('single-site="' . $at['base'] . '"', $workbench['body']);
        $this->assertStringContainsString("frame-ancestors 'none'", $workbench['headers']['content-security-policy']);
    }

    #[DataProvider('oneSite')]
    public function testAMissingLinkIsMadeAgain(string $name): void
    {
        $at = $this->layout($name);
        unlink($at['one'] . '/_site');
        $this->serve($at);
        $answer = $this->get($at, $at['base'] . 'two?x=1');
        $this->assertSame(302, $answer['status']);
        $this->assertSame($at['base'] . 'two?x=1', $answer['headers']['location']);
        $this->assertSame('_sites/demo', readlink($at['one'] . '/_site'));
        $this->assertSame(200, $this->get($at, $at['base'] . 'two')['status']);
    }

    #[DataProvider('oneSite')]
    public function testUntilThereIsASiteTheWorkbenchIsThere(string $name): void
    {
        $at = $this->layout($name);
        rename($at['site'], $at['one'] . '/_archived/demo');
        $this->serve($at);
        $front = $this->get($at, $at['base']);
        $this->assertSame(200, $front['status']);
        $this->assertStringContainsString('<app-hax ', $front['body']);
        $this->assertStringNotContainsString('single-site', $front['body']);
        $this->assertFalse(is_link($at['one'] . '/_site'), 'the link to no site is gone');
        $workbench = $this->get($at, $at['base'] . 'system/workbench/');
        $this->assertSame(302, $workbench['status']);
        $this->assertSame($at['base'], $workbench['headers']['location']);
    }

    #[DataProvider('layouts')]
    public function testOnlyAOneSiteHaxcmsSaysSo(string $name): void
    {
        $at = $this->layout($name);
        $this->serve($at);
        $this->assertSame(200, $this->get($at, $at['base'] . 'two/child')['status']);
        $this->assertSame(isset($at['one']), is_link((isset($at['one']) ? $at['one'] : $at['docroot']) . '/_site'));
    }

    public function testWhatTheLinkIsNotTakenFor(): void
    {
        $this->assertSame('/course', SingleSite::withoutLink('/course/_site'));
        $this->assertSame('', SingleSite::withoutLink('/_site'));
        $this->assertSame('/my_site', SingleSite::withoutLink('/my_site'));
        $this->assertSame('/_sites/demo', SingleSite::withoutLink('/_sites/demo'));
    }

    public function testOnlyASettingMakesItOneSite(): void
    {
        $haxcms = new stdClass();
        $haxcms->sitesDirectory = '_sites';
        foreach (array(null, false, 'true', 1, 'demo') as $value) {
            $haxcms->config = (object) array('deploymentProfile' => 'single-site', 'singleSite' => $value);
            $this->assertFalse(SingleSite::isOn($haxcms), var_export($value, true));
            $this->assertNull(SingleSite::refusal($haxcms));
        }
        $haxcms->config = (object) array('singleSite' => true);
        $this->assertTrue(SingleSite::isOn($haxcms));
        $haxcms->config->iam = true;
        $this->assertFalse(SingleSite::isOn($haxcms), 'never a HAXiam');
    }
}
