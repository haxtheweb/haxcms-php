<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/DeploymentServer.php';
require_once __DIR__ . '/../../lib/JSONOutlineSchema.php';
require_once __DIR__ . '/../../lib/SiteRedirects.php';

/**
 * Old page addresses (haxtheweb/issues#3580) over real HTTP, in each way a
 * HAXsite is deployed on PHP: on its own at the web root, in a sub-folder and
 * behind a proxy's path prefix; in a multi-site HAXcms, through /sites/ and on
 * a vanity domain; and in HAXiam, through the tenant's path and on a vanity
 * domain. The answers must be the same in all of them, and lead to the page in
 * the place the visitor came through.
 *
 * PHP's own web server runs them, with the one rewrite a site's .htaccess has.
 * HAX_TEST_APACHE=1 runs the same tests in Apache with mod_php, with the
 * .htaccess files HAXcms ships (Debian and Ubuntu packages: apache2,
 * libapache2-mod-php; run as root or any user).
 */
class RedirectsDeploymentTest extends TestCase
{
    use DeploymentServer;

    /** Where a Location leads from an address: the path and query a browser asks for next. */
    private static function follow(string $from, string $location): string
    {
        if ($location === '' || $location[0] === '/' || strpos($location, '://') !== false) {
            return $location;
        }
        $parts = explode('/', substr($from, 0, strrpos(strtok($from, '?'), '/')));
        foreach (explode('/', strtok($location, '?')) as $part) {
            if ($part === '..') {
                array_pop($parts);
            } elseif ($part !== '.') {
                $parts[] = $part;
            }
        }
        $query = strstr($location, '?');
        return implode('/', $parts) . ($query === false ? '' : $query);
    }

    private function keep(string $site, array $redirects): void
    {
        is_dir($site . '/_config/settings') || mkdir($site . '/_config/settings', 0777, true);
        file_put_contents($site . '/_config/settings/redirects.json', json_encode(array('redirects' => $redirects)));
    }

    private function assertLeadsTo(string $expected, array $at, string $from, string $note = ''): void
    {
        $answer = $this->get($at, $from);
        $this->assertSame(301, $answer['status'], "$from $note\n" . substr($answer['body'], 0, 300) . "\n" . file_get_contents($this->workDir . '/server.log'));
        $this->assertStringContainsString('no-cache', $answer['headers']['cache-control'], $from);
        $this->assertSame($expected, self::follow($from, $answer['headers']['location']), "$from $note");
    }

    #[DataProvider('layouts')]
    public function testAnOldAddressLeadsToThePageWhereverTheSiteIsServed(string $name): void
    {
        $at = $this->layout($name);
        $base = $at['base'];
        $json = json_decode(file_get_contents($at['site'] . '/site.json'), true);
        $json['items'][] = array('id' => 'item-draft', 'slug' => 'draft', 'title' => 'Draft', 'metadata' => array('published' => false)) + $json['items'][0];
        file_put_contents($at['site'] . '/site.json', json_encode($json));
        $this->keep($at['site'], array(
            array('from' => 'old', 'item' => 'item-child', 'source' => 'auto'),
            array('from' => 'a/much/older place', 'item' => 'item-child', 'source' => 'auto'),
            array('from' => '2019/page.html', 'item' => 'item-two', 'source' => 'import'),
            array('from' => 'apply', 'url' => 'https://example.org/apply?x=1', 'source' => 'manual'),
            array('from' => 'was-draft', 'item' => 'item-draft', 'source' => 'auto'),
            // a page has this address, so the redirect never answers
            array('from' => 'two', 'item' => 'item-child', 'source' => 'manual'),
        ));
        $this->serve($at);

        $this->assertLeadsTo($base . 'two/child', $at, $base . 'old');
        $this->assertLeadsTo($base . 'two/child?a=1&b=2', $at, $base . 'old?a=1&b=2');
        $this->assertLeadsTo($base . 'two/child', $at, $base . 'old/');
        $this->assertLeadsTo($base . 'two/child', $at, $base . 'a/much/older%20place');
        $this->assertLeadsTo($base . 'two', $at, $base . '2019/page.html');
        $this->assertLeadsTo('https://example.org/apply?x=1', $at, $base . 'apply');

        // the page is there, and a page always wins
        foreach (array('two/child' => 'Child', 'two' => 'Two', '' => 'Two') as $path => $title) {
            $page = $this->get($at, $base . $path);
            $this->assertSame(200, $page['status'], $base . $path);
            $this->assertStringContainsString('<title>Layout test | ' . $title . '</title>', $page['body']);
        }

        // an unpublished page's old address says no more than any lost address
        foreach (array('was-draft', 'never-a-page') as $path) {
            $lost = $this->get($at, $base . $path);
            $this->assertSame(404, $lost['status'], $path);
            $this->assertArrayNotHasKey('location', $lost['headers'], $path);
        }

        $head = $this->get($at, $base . 'old', 'HEAD');
        $this->assertSame(301, $head['status']);
        $this->assertSame('', $head['body']);

        if (isset($at['other'])) {
            // another tenant's site of the same name knows nothing of it
            $this->assertSame(200, $this->get($at, $at['other'] . 'two')['status']);
            $this->assertSame(404, $this->get($at, $at['other'] . 'old')['status']);
        }
        if (self::inApache()) {
            // the list itself is never served by a live site
            $this->assertSame(404, $this->get($at, $base . '_config/settings/redirects.json')['status']);
        }
    }

    /**
     * The page cache answers before most code runs: neither the page it kept
     * from before a move nor a lost address may hide the redirect.
     */
    #[DataProvider('layouts')]
    public function testAMoveAnswersAtOnceEvenWhenTheOldAddressWasCached(string $name): void
    {
        $at = $this->layout($name);
        $base = $at['base'];
        $this->serve($at);
        $first = $this->get($at, $base . 'two/child');
        $this->assertSame(200, $first['status']);
        $again = $this->get($at, $base . 'two/child');
        $this->assertSame($first['body'], $again['body']);
        if ($at['core']) {
            $this->assertSame('MISS', $first['headers']['x-haxcms-page-cache']);
            $this->assertSame('HIT', $again['headers']['x-haxcms-page-cache']);
        }
        $this->assertSame(404, $this->get($at, $base . 'by-hand')['status']);

        $site = (object) array('siteDirectory' => $at['site'], 'manifest' => new JSONOutlineSchema());
        $site->manifest->onPagesMoved(function ($before, $after) use ($site) {
            SiteRedirects::remember($site, $before, $after);
        });
        $site->manifest->load($at['site'] . '/site.json');
        foreach ($site->manifest->items as $item) {
            if ($item->id === 'item-child') {
                $item->slug = 'moved/here';
            }
        }
        $site->manifest->save(false);
        if (self::inApache()) {
            exec('chmod -R a+rwX ' . escapeshellarg($at['site']));
        }
        $this->assertLeadsTo($base . 'moved/here', $at, $base . 'two/child', 'after the move');
        $this->assertSame(200, $this->get($at, $base . 'moved/here')['status']);

        // one added by hand changes nothing in site.json, and answers at once too
        $this->keep($at['site'], array_merge(SiteRedirects::redirectsOf($site), array(
            array('from' => 'by-hand', 'item' => 'item-two', 'source' => 'manual'),
        )));
        $this->assertLeadsTo($base . 'two', $at, $base . 'by-hand', 'added by hand');

        // moved back: the page is served there again, and nothing goes round
        foreach ($site->manifest->items as $item) {
            if ($item->id === 'item-child') {
                $item->slug = 'two/child';
            }
        }
        $site->manifest->save(false);
        if (self::inApache()) {
            exec('chmod -R a+rwX ' . escapeshellarg($at['site']));
        }
        $this->assertSame(200, $this->get($at, $base . 'two/child')['status']);
        $this->assertLeadsTo($base . 'two/child', $at, $base . 'moved/here', 'after moving back');
    }
}
