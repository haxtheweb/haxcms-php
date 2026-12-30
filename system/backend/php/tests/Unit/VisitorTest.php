<?php
use PHPUnit\Framework\TestCase;

/**
 * Who is using a site (SEC-VISITOR, HAXCMSVisitor, spec/05 "Who is visiting").
 *
 *  - known only on a private HAXiam site whose deployment answers the event
 *  - the name is the deployment's, never the request's
 *  - a request that changes something counts only from the site's own address
 *  - anything that is not a plain name means nobody
 */
class VisitorTest extends TestCase
{
    private $haxcms;
    private $savedServer;

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 2) . '/lib/HAXCMSVisitor.php';
        $this->savedServer = $_SERVER;
        $h = (new ReflectionClass(HAXCMS::class))->newInstanceWithoutConstructor();
        $h->config = new stdClass();
        $h->config->iam = true;
        $this->haxcms = $h;
        $_SERVER['HTTP_HOST'] = 'private.example.org';
        unset($_SERVER['HTTP_ORIGIN'], $_SERVER['HTTP_REFERER'], $_SERVER['HTTP_SEC_FETCH_SITE']);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
    }

    private function site($private = true)
    {
        return json_decode(json_encode(array('manifest' => array('metadata' => array('site' => array('settings' => array('private' => $private)))))));
    }

    private function signedIn($id, $displayName = null, $available = true): void
    {
        $this->haxcms->addEventListener('haxcms-visitor', function (&$answer) use ($id, $displayName, $available) {
            $answer->available = $available;
            $answer->id = $id;
            $answer->displayName = $displayName;
        });
    }

    private function of($method = 'GET', $site = null)
    {
        return HAXCMSVisitor::of($this->haxcms, $site ?: $this->site(), $method);
    }

    public function testAVisitorIsTheIdAndNameTheDeploymentGives(): void
    {
        $this->signedIn('abc123', 'Ada Lovelace');
        $this->assertSame(array('id' => 'abc123', 'displayName' => 'Ada Lovelace'), $this->of());
        $this->assertTrue(HAXCMSVisitor::known($this->haxcms, $this->site()));
        $this->assertTrue(HAXCMSVisitor::known($this->haxcms, $this->site('true')));
    }

    public function testTheIdStandsInForAMissingName(): void
    {
        $this->signedIn('abc123', '  ');
        $this->assertSame('abc123', $this->of()['displayName']);
    }

    public function testNobodyIsKnownWithoutADeploymentThatSaysSo(): void
    {
        $this->assertNull($this->of());
        $this->assertFalse(HAXCMSVisitor::known($this->haxcms, $this->site()));
        $this->signedIn('abc123', null, false);
        $this->assertNull($this->of());
        $this->assertFalse(HAXCMSVisitor::known($this->haxcms, $this->site()));
    }

    public function testNobodyIsKnownOutsideHaxiam(): void
    {
        $this->signedIn('abc123');
        unset($this->haxcms->config->iam);
        $this->assertNull($this->of());
        $this->assertFalse(HAXCMSVisitor::known($this->haxcms, $this->site()));
    }

    public function testNobodyIsKnownOnAnOpenSite(): void
    {
        $this->signedIn('abc123');
        foreach (array(false, null, 'false', 1) as $private) {
            $this->assertNull($this->of('GET', $this->site($private)));
            $this->assertFalse(HAXCMSVisitor::known($this->haxcms, $this->site($private)));
        }
        $this->assertNull(HAXCMSVisitor::of($this->haxcms, null, 'GET'));
    }

    public function testSignedInToTheSiteWithNoNameIsStillASiteThatKnows(): void
    {
        $this->signedIn(null);
        $this->assertNull($this->of());
        $this->assertTrue(HAXCMSVisitor::known($this->haxcms, $this->site()));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('notNames')]
    public function testWhatIsNotAPlainNameIsNobody($id): void
    {
        $this->signedIn($id, 'Ada');
        $this->assertNull($this->of());
    }

    public static function notNames(): array
    {
        return array(array(''), array('../etc'), array('a b'), array("abc\n"), array('a/b'), array('<b>x</b>'), array(array('abc')), array(5), array(true), array(str_repeat('a', 129)));
    }

    public function testNothingInTheRequestNamesAVisitor(): void
    {
        $_SERVER['HTTP_REMOTE_USER'] = 'mallory';
        $_SERVER['HTTP_X_REMOTE_USER'] = 'mallory';
        $_SERVER['REMOTE_USER'] = 'mallory';
        $_GET['visitor'] = $_POST['visitor'] = array('id' => 'mallory');
        $this->assertNull($this->of());
        $this->signedIn('abc123');
        $this->assertSame('abc123', $this->of()['id']);
        unset($_GET['visitor'], $_POST['visitor']);
    }

    public function testAnotherSiteCannotSendAsAVisitor(): void
    {
        $this->signedIn('abc123');
        $_SERVER['HTTP_ORIGIN'] = 'https://evil.example.com';
        foreach (array('POST', 'PUT', 'PATCH', 'DELETE', 'post', '') as $method) {
            $this->assertNull($this->of($method), $method);
        }
        $_SERVER['HTTP_ORIGIN'] = 'https://private.example.org';
        $this->assertSame('abc123', $this->of('POST')['id']);
        $_SERVER['HTTP_SEC_FETCH_SITE'] = 'cross-site';
        $this->assertNull($this->of('POST'));
    }
}
