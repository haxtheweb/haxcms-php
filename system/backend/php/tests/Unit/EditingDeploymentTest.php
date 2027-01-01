<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/DeploymentServer.php';

/**
 * Reading and editing a site over real HTTP, in each way a HAXsite is deployed
 * on PHP (DeploymentServer): a site on its own, the one site of a HAXcms, one
 * of many, and one tenant's in HAXiam, each at a web root, in a folder or on a
 * vanity domain. What someone saves shows where visitors are, stays in that
 * site, and is all there in a copy of the site's folder put on a server with
 * no HAXcms. haxcms-nodejs has the same in
 * test/unit/editing-deployment.test.cjs.
 *
 * HAX_TEST_APACHE=1 runs it in Apache (see DeploymentServer).
 */
class EditingDeploymentTest extends TestCase
{
    use DeploymentServer;

    public static function withHaxcms(): array
    {
        return array_filter(self::layouts(), function ($name) {
            return strpos($name, 'single site') !== 0;
        }, ARRAY_FILTER_USE_KEY);
    }

    /** Keys to sign with, a person who may sign in, a page nobody may see, and a neighbor. */
    private function install(array $at): array
    {
        $json = json_decode(file_get_contents($at['site'] . '/site.json'));
        $json->items[] = (object) (array('id' => 'item-draft', 'slug' => 'draft', 'title' => 'Secret plan', 'location' => 'pages/draft/index.html', 'metadata' => array('published' => false)) + (array) $json->items[0]);
        file_put_contents($at['site'] . '/site.json', json_encode($json));
        mkdir($at['site'] . '/pages/draft');
        file_put_contents($at['site'] . '/pages/draft/index.html', '<p>body of draft</p>');
        if (is_dir($this->workDir . '/iam')) {
            // HAXiam takes the name of whoever its sign-in let in
            file_put_contents($this->workDir . '/iam/_iamConfig/HAXcmsConfig.php', '
$HAXCMS->privateKey = "a";
$HAXCMS->refreshPrivateKey = "b";
$HAXCMS->superUser->name = "iam-admin";
$HAXCMS->superUser->password = "c";
if (isset($_SERVER["HTTP_X_SIGNED_IN"])) { $HAXCMS->user->name = $_SERVER["HTTP_X_SIGNED_IN"]; }
', FILE_APPEND);
            $at['user'] = 'bto108';
        } elseif (!isset($at['one']) && $at['core']) {
            file_put_contents($this->workDir . '/haxcms/_config/config.php', '<?php
$HAXCMS->basePath = "/";
$HAXCMS->privateKey = "a";
$HAXCMS->refreshPrivateKey = "b";
$HAXCMS->superUser->name = "jo";
$HAXCMS->superUser->password = "c";
');
            $this->makeSite($this->workDir . '/haxcms/_sites/neighbor');
        }
        return $at + array('user' => 'jo');
    }

    /** What the front end sends once someone signed in, made by this HAXcms itself. */
    private function signIn(array $at, string $user, string $site = 'demo'): string
    {
        $code = '$_SERVER += array("REQUEST_URI" => ' . var_export($at['base'], true) . ', "SCRIPT_NAME" => ' . var_export($at['base'] . 'index.php', true) . ', "HTTP_X_SIGNED_IN" => ' . var_export($user, true) . ');'
            . ($at['env'] === '' ? '' : '$_SERVER["HAXSITE_BASE_URL"] = "/"; $_SERVER["DOCUMENT_ROOT"] = ' . var_export($at['docroot'], true) . ';')
            . 'ob_start(); include "config.php"; ob_end_clean();'
            . 'echo json_encode(array($HAXCMS->getJWT(' . var_export($user, true) . '), $HAXCMS->getRequestToken(' . var_export($user . ':' . $site, true) . '), $HAXCMS->getRequestToken(' . var_export($user, true) . ')));';
        $process = proc_open(array(PHP_BINARY, '-r', $code), array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes, $at['site']);
        $out = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        proc_close($process);
        $tokens = json_decode($out, true);
        $this->assertIsArray($tokens, $out . $errors);
        return "\r\nAuthorization: Bearer $tokens[0]\r\nX-HAXCMS-Site-Token: $tokens[1]\r\nX-HAXCMS-User-Token: $tokens[2]\r\nX-Signed-In: $user";
    }

    private function api(array $at, string $method, string $path, string $header = '', array $send = array(), string $base = ''): array
    {
        $answer = $this->get($at, ($base === '' ? $at['base'] : $base) . 'x/api/v1/' . $path, $method, "\r\nContent-Type: application/json" . $header, $send ? json_encode($send) : '');
        $answer['json'] = json_decode($answer['body'], true);
        return $answer;
    }

    private function assertSaysNothingOfTheDraft(array $at): void
    {
        $page = $this->get($at, $at['base'] . 'draft');
        $this->assertStringNotContainsString('body of draft', $page['body']);
        $this->assertStringNotContainsString('Secret plan', $page['body']);
    }

    private function why(array $answer): string
    {
        return $answer['status'] . ' ' . substr($answer['body'], 0, 500) . "\n" . substr((string) file_get_contents($this->workDir . '/server.log'), -2000);
    }

    #[DataProvider('layouts')]
    public function testAVisitorReadsTheSiteAndNothingElse(string $name): void
    {
        $at = $this->install($this->layout($name));
        $this->serve($at);
        foreach (array('' => 'body of two', 'two' => 'body of two', 'two/child' => 'body of child') as $path => $words) {
            $page = $this->get($at, $at['base'] . $path);
            $this->assertSame(200, $page['status'], $this->why($page));
            $this->assertStringContainsString('<base href="' . $at['base'] . '" />', $page['body']);
            $this->assertStringContainsString($words, $page['body']);
            $this->assertStringNotContainsString('Secret plan', $page['body']);
            $this->assertStringNotContainsString($this->workDir, $page['body'], 'a folder of the server');
        }
        foreach (array('nothing-here', 'two/nothing') as $path) {
            $this->assertSame(404, $this->get($at, $at['base'] . $path)['status'], $path);
        }
        $this->assertSaysNothingOfTheDraft($at);
        if ($at['core']) {
            $items = $this->api($at, 'GET', 'items');
            $this->assertSame(200, $items['status'], $this->why($items));
            $this->assertContains('two/child', array_column($items['json']['data']['items'] ?? $items['json']['data'], 'slug'));
            $this->assertStringNotContainsString('Secret plan', $items['body']);
            $this->assertStringNotContainsString(json_encode($this->workDir), $items['body']);
        }
    }

    #[DataProvider('withHaxcms')]
    public function testWhatIsSavedShowsWhereVisitorsAreAndStaysInThatSite(string $name): void
    {
        $at = $this->install($this->layout($name));
        $this->serve($at);
        // the page a visitor saw before is not what they see after
        $this->assertStringContainsString('body of child', $this->get($at, $at['base'] . 'two/child')['body']);
        $before = $this->others($at);
        $me = $this->signIn($at, $at['user']);

        $saved = $this->api($at, 'PATCH', 'content/item-child', $me, array('content' => '<page-break title="Child" slug="two/child" published="published"></page-break><p>written anew</p>'));
        $this->assertSame(200, $saved['status'], $this->why($saved));
        $made = $this->api($at, 'POST', 'items', $me, array('node' => array('title' => 'Third', 'location' => 'third')));
        $this->assertContains($made['status'], array(200, 201), $this->why($made));
        $renamed = $this->api($at, 'PATCH', 'site/settings', $me, array('settings' => array('title' => 'Renamed')));
        $this->assertSame(200, $renamed['status'], $this->why($renamed));

        $page = $this->get($at, $at['base'] . 'two/child');
        $this->assertSame(200, $page['status'], $this->why($page));
        $this->assertStringContainsString('written anew', $page['body']);
        $this->assertStringContainsString('<title>Renamed | Child</title>', $page['body']);
        $this->assertStringContainsString('<base href="' . $at['base'] . '" />', $page['body']);
        $json = json_decode(file_get_contents($at['site'] . '/site.json'), true);
        $this->assertSame('Renamed', $json['title']);
        $this->assertContains('Third', array_column($json['items'], 'title'));
        $this->assertSame($before, $this->others($at), 'a site nobody edited changed');

        // the site's folder is the whole site: on a server with no HAXcms it
        // reads the same, and says nothing of where it was made
        $copy = $this->workDir . '/elsewhere';
        $this->copyFolder($at['site'], $copy);
        $this->stop();
        $alone = array('site' => $copy, 'docroot' => $copy, 'base' => '/', 'script' => '/', 'env' => '', 'core' => false, 'host' => 'alone.example.edu');
        $this->serve($alone);
        $page = $this->get($alone, '/two/child');
        $this->assertSame(200, $page['status'], $this->why($page));
        $this->assertStringContainsString('written anew', $page['body']);
        $this->assertStringContainsString('<base href="/" />', $page['body']);
        $this->assertStringNotContainsString('sites/demo', $page['body']);
        $this->assertSaysNothingOfTheDraft($alone);
    }

    #[DataProvider('withHaxcms')]
    public function testNobodyElseSaves(string $name): void
    {
        $at = $this->install($this->layout($name));
        $this->serve($at);
        $before = file_get_contents($at['site'] . '/site.json');
        $write = array('content' => '<page-break title="Child" slug="two/child" published="published"></page-break><p>not theirs</p>');
        $me = $this->signIn($at, $at['user']);
        $tries = array(
            'a visitor' => '',
            'no site token' => preg_replace('/\r\nX-HAXCMS-Site-Token: \S+/', '', $me),
            'a token for another site' => $this->signIn($at, $at['user'], 'neighbor'),
            'someone with no account' => $this->signIn(array('user' => 'mallory') + $at, 'mallory'),
        );
        if (is_dir($this->workDir . '/iam')) {
            // signed in, but it is not their space
            $tries['another tenant'] = $this->signIn($at, 'other');
        } else {
            $tries['someone with no account'] = str_replace('X-Signed-In', 'X-Nobody', $tries['someone with no account']);
        }
        foreach ($tries as $who => $header) {
            $answer = $this->api($at, 'PATCH', 'content/item-child', $header, $write);
            $this->assertContains($answer['status'], array(401, 403), $who . ': ' . $this->why($answer));
        }
        $this->assertSame('<p>body of child</p>', file_get_contents($at['site'] . '/pages/child/index.html'));
        $this->assertSame($before, file_get_contents($at['site'] . '/site.json'));
        // and the same request, from the person it is for
        $mine = $this->api($at, 'PATCH', 'content/item-child', $me, $write);
        $this->assertSame(200, $mine['status'], $this->why($mine));
    }

    /** The other sites of this HAXcms or HAXiam, as they are on disk. */
    private function others(array $at): array
    {
        $files = array();
        foreach (glob($this->workDir . '/{haxcms,iam/users_sites/*}/_sites/*/{site.json,pages/*/index.html}', GLOB_BRACE) as $file) {
            if (strpos(realpath($file), realpath($at['site']) . '/') !== 0) {
                $files[$file] = md5_file($file);
            }
        }
        return $files;
    }

    private function copyFolder(string $from, string $to): void
    {
        mkdir($to);
        foreach (array_diff(scandir($from), array('.', '..', '.git')) as $entry) {
            if (is_dir("$from/$entry")) {
                $this->copyFolder("$from/$entry", "$to/$entry");
            } elseif (is_file("$from/$entry")) {
                // not the links to the HAXcms it was in
                copy("$from/$entry", "$to/$entry");
            }
        }
    }

    private function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        $this->process = null;
    }
}
