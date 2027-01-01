<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/DeploymentServer.php';

/**
 * A site's "Log in" link (haxtheweb/issues#2345): what a page tells the front
 * end about signing in, in each way a HAXsite is deployed (DeploymentServer).
 *
 *  - on HAXiam, people sign in on campus: the page names that address, with
 *    the way back to this site, on the tenant's path and on a vanity domain
 *  - everywhere else the page says nothing: the front end asks this backend,
 *    and a site without one has no link
 */
class LoginLinkTest extends TestCase
{
    use DeploymentServer;

    private const CAMPUS = 'https://hax.example.edu/login.php';

    private function page(string $name, string $address): string
    {
        $at = $this->layout($name);
        foreach (array('haxcms/_config/config.php', 'iam/_iamConfig/HAXcmsConfig.php') as $file) {
            $file = $this->workDir . '/' . $file;
            if (is_dir(dirname($file))) {
                $was = is_file($file) ? file_get_contents($file) : "<?php\n\$HAXCMS->basePath = '/';\n";
                file_put_contents($file, $was . "\n\$HAXCMS->signInAddress = " . var_export($address, true) . ";\n");
            }
        }
        $this->serve($at);
        $answer = $this->get($at, $at['base'] . 'two/child');
        $this->assertSame(200, $answer['status'], file_get_contents($this->workDir . '/server.log'));
        return $answer['body'];
    }

    #[DataProvider('layouts')]
    public function testOnlyHaxiamNamesAPlaceToSignIn(string $name): void
    {
        $page = $this->page($name, self::CAMPUS);
        if (strpos($name, 'HAXiam') === 0) {
            $this->assertStringContainsString('globalThis.HAXCMSSignIn="' . self::CAMPUS . '?return=%2Fbto108%2Fsites%2Fdemo%2F";', $page);
        } else {
            $this->assertStringNotContainsString('HAXCMSSignIn', $page);
        }
    }

    public static function notAddresses(): array
    {
        return array(
            'none' => array(''),
            'a script' => array('javascript:alert(1)'),
            'markup' => array('https://x.example/"></script><script>alert(1)</script>'),
            'no host' => array('/login.php'),
            'a question already' => array('https://x.example/login.php?a=1'),
        );
    }

    #[DataProvider('notAddresses')]
    public function testWhatIsNoAddressIsNotPrinted(string $address): void
    {
        $page = $this->page('HAXiam', $address);
        $this->assertStringNotContainsString('HAXCMSSignIn', $page);
        $this->assertStringNotContainsString('alert(1)', $page);
    }
}
