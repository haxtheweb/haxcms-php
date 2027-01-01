<?php
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/DeploymentLayouts.php';
require_once __DIR__ . '/../../lib/HAXCMSMail.php';

/**
 * The email address asked for while installing (haxtheweb/issues#3335), over
 * real HTTP: install.php with nothing installed yet, then the first sign-in.
 *
 *  - it is optional, and a wrong one keeps the wizard where it is
 *  - it is only suggested: nothing is sent to it and no sign-in link can be,
 *    until its owner asks for a code and enters it
 *  - the workbench's bell says what is left to do, and nothing once it is done
 *  - what the installer answers names no version and no folder on the server
 */
class InstallerEmailTest extends TestCase
{
    use DeploymentLayouts {
        tearDown as removeLayout;
    }

    private const PASSWORD = 'Good-Passw0rd!x';
    private const SMTP_PASSWORD = 'mail server word';
    private $root;
    private $base;
    private $port;
    private $processes = array();
    private $session = array();

    protected function tearDown(): void
    {
        foreach ($this->processes as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        $this->removeLayout();
    }

    private function start(array $cmd): array
    {
        $log = array('file', $this->workDir . '/server.log', 'a');
        $process = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => $log), $pipes, $this->workDir, array('PATH' => (string) getenv('PATH'), 'TMPDIR' => $this->workDir));
        $this->assertIsResource($process);
        $this->processes[] = $process;
        return $pipes;
    }

    /** A checkout nobody has installed, with a web server on it. */
    private function notInstalled(string $base): void
    {
        $this->base = $base;
        $www = $this->workDir . '/www';
        $this->root = rtrim($www . $base, '/');
        $this->makeCore($this->root);
        rmdir($this->root . '/_config');
        foreach (array('install.php', 'system/api.php') as $file) {
            if (is_link("$this->root/$file")) {
                unlink("$this->root/$file");
            }
            copy($this->repoRoot() . '/' . $file, "$this->root/$file");
        }
        file_put_contents($this->workDir . '/router.php', '<?php
$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH);
$file = ' . var_export($base, true) . ' . (strpos($path, "/system/api/") !== false ? "system/api.php" : "install.php");
$_SERVER["SCRIPT_NAME"] = $_SERVER["PHP_SELF"] = $file;
$_SERVER["SCRIPT_FILENAME"] = ' . var_export($www, true) . ' . $file;
chdir(dirname($_SERVER["SCRIPT_FILENAME"]));
include $_SERVER["SCRIPT_FILENAME"];
');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->port = (int) substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $this->start(array(PHP_BINARY, '-d', 'display_errors=stderr', '-S', '127.0.0.1:' . $this->port, '-t', $www, $this->workDir . '/router.php'));
        for ($i = 0; $i < 200; $i++) {
            if ($socket = @fsockopen('127.0.0.1', $this->port, $code, $message, 0.2)) {
                fclose($socket);
                return;
            }
            usleep(50000);
        }
        $this->fail('the web server did not start');
    }

    private function request(string $path, string $method = 'GET', ?array $body = null, string $more = ''): array
    {
        $raw = file_get_contents('http://127.0.0.1:' . $this->port . $this->base . $path, false, stream_context_create(array('http' => array(
            'method' => $method,
            'ignore_errors' => true,
            'timeout' => 60,
            'header' => "Host: hax.example.test\r\nContent-Type: application/json\r\nConnection: close" . implode('', $this->session) . $more,
            'content' => $body === null ? '' : json_encode($body),
        ))));
        $answer = json_decode((string) $raw, true);
        $this->assertIsArray($answer, $path . ': ' . $raw . file_get_contents($this->workDir . '/server.log'));
        $this->assertStringNotContainsString($this->workDir, (string) $raw, $path);
        return $answer;
    }

    private function install(array $with): array
    {
        $this->request('install.php?op=prepare', 'POST', array());
        return $this->request('install.php?op=advance', 'POST', array('toStep' => 4, 'language' => 'en', 'username' => 'Jo.Owner', 'password' => self::PASSWORD) + $with);
    }

    private function signIn(): void
    {
        $said = $this->request('system/api/v1/session/login', 'POST', array('username' => 'Jo.Owner', 'password' => self::PASSWORD));
        $this->session = array("\r\nAuthorization: Bearer " . $said['jwt']);
        // a script, not JSON, as the page loads it
        $settings = file_get_contents('http://127.0.0.1:' . $this->port . $this->base . 'system/api/v1/session/connection-settings', false, stream_context_create(array('http' => array(
            'header' => "Host: hax.example.test\r\nConnection: close" . $this->session[0],
        ))));
        $this->assertSame(1, preg_match('/"userToken":"([^"]+)"/', $settings, $token), $settings);
        $this->session[] = "\r\nX-HAXCMS-User-Token: " . $token[1];
    }

    /** What the bell says about the address. */
    private function bell(): array
    {
        $items = $this->request('system/api/v1/notifications')['data']['items'];
        return array_values(array_map(function ($item) {
            return array($item['title'], $item['dismiss'], $item['action']['program'], current($item['action']['args']));
        }, array_filter($items, function ($item) {
            return $item['source'] === 'core.account-email';
        })));
    }

    private function startMailServer(): void
    {
        mkdir($this->workDir . '/mail');
        $pipes = $this->start(array(PHP_BINARY, dirname(__DIR__) . '/fixtures/smtp-server.php', $this->workDir . '/mail', 'mailer', self::SMTP_PASSWORD));
        HAXCMSMail::saveSettings((object) array('configDirectory' => $this->root . '/_config'), array(
            'host' => '127.0.0.1',
            'port' => (int) fgets($pipes[1]),
            'security' => 'none',
            'username' => 'mailer',
            'password' => self::SMTP_PASSWORD,
            'fromAddress' => 'hax@example.test',
            'fromName' => 'HAX',
            'replyTo' => '',
            'address' => 'https://hax.example.test' . $this->base,
        ));
    }

    private function mail(): array
    {
        clearstatcache();
        return array_map('file_get_contents', glob($this->workDir . '/mail/message-*.txt'));
    }

    /** One step that asks for the password first, as My Settings does. */
    private function withPassword(string $method, string $path, array $body, string $scope): array
    {
        $nonce = $this->request('system/api/v1/session/reauthenticate', 'POST', array('scope' => $scope, 'password' => self::PASSWORD));
        return $this->request($path, $method, $body, "\r\nX-HAXCMS-Reauthentication: " . $nonce['data']['nonce']);
    }

    public static function places(): array
    {
        return array('at the web root' => array('/'), 'in a sub-folder' => array('/courses/hax/'));
    }

    #[DataProvider('places')]
    public function testFromTheInstallersFieldToASignInLink(string $base): void
    {
        $this->notInstalled($base);
        $wrong = $this->install(array('email' => 'jo at example'));
        $this->assertSame(3, $wrong['step']);
        $this->assertStringContainsString('not an email address', $wrong['errors'][0]);
        $this->assertFileDoesNotExist($this->root . '/_config/settings/accountEmail.json');

        $done = $this->install(array('email' => ' jo@example.test '));
        $this->assertSame(4, $done['step'], json_encode($done));
        $this->assertArrayNotHasKey('status', $done);
        $file = $this->root . '/_config/settings/accountEmail.json';
        $this->assertSame(0, fileperms($file) & 0077);

        // no mail server yet: only what is left to do
        $this->signIn();
        $this->assertSame(array(array('Set up email', 'snooze', 'systemSettings', 'mail')), $this->bell());
        $state = $this->request('system/api/v1/user/email')['data'];
        $this->assertSame(array('', '', 'jo@example.test', false), array($state['email'], $state['pending'], $state['suggested'], $state['mailReady']));

        // with one, the address is suggested, and still gets nothing by itself
        $this->startMailServer();
        $this->assertSame(array(array('Confirm your email address', 'snooze', 'mySettings', 'signin')), $this->bell());
        $this->request('system/api/v1/session/magic-link/request', 'POST', array('username' => 'Jo.Owner'));
        $this->request('system/api/v1/session/magic-link/request', 'POST', array('username' => 'jo@example.test'));
        usleep(500000);
        $this->assertSame(array(), $this->mail(), 'an address nobody confirmed gets no link');

        $sent = $this->withPassword('POST', 'system/api/v1/user/email', array('email' => 'jo@example.test'), 'user.email');
        $this->assertSame('jo@example.test', $sent['data']['pending'], json_encode($sent));
        $this->assertSame('Confirm your email address', $this->bell()[0][0]);
        preg_match('/^[0-9]{6}\r?$/m', $this->mail()[0], $code);
        $confirmed = $this->request('system/api/v1/user/email/verify', 'POST', array('code' => trim($code[0])));
        $this->assertSame(array('jo@example.test', ''), array($confirmed['data']['email'], $confirmed['data']['suggested']));
        $this->assertSame(array(), $this->bell());

        $this->request('system/api/v1/session/magic-link/request', 'POST', array('username' => 'jo@example.test'));
        for ($i = 0; $i < 100 && count($this->mail()) < 2; $i++) {
            usleep(50000);
        }
        $this->assertStringContainsString('https://hax.example.test' . $base . 'system/api/v1/session/magic-link?token=', str_replace(array("=\r\n", "=\n", '=3D'), array('', '', '='), $this->mail()[1]));
    }

    public function testWithoutAnAddressNothingIsSaidUntilMailWorks(): void
    {
        $this->notInstalled('/');
        $this->assertSame(4, $this->install(array())['step']);
        $this->signIn();
        $this->assertSame(array(), $this->bell());
        $this->startMailServer();
        $this->assertSame(array(array('Add your email address', 'forever', 'mySettings', 'signin')), $this->bell());
    }

    public function testTheInstallerNamesNoVersionAndNoFolder(): void
    {
        $this->notInstalled('/');
        // request() also checks each answer for where HAXcms is
        $this->request('install.php?op=prepare', 'POST', array());
        $this->request('install.php?op=advance', 'POST', array('toStep' => 2, 'language' => 'en'));
        $state = $this->request('install.php?op=state');
        $rows = array_merge($state['allPassed'], $state['needsConfiguration']);
        $this->assertContains('_config', array_map(function ($row) {
            return str_replace('Path: ', '', $row['description']);
        }, $rows));
        $this->assertNotContains('haxcms-version', array_column($rows, 'key'));
        $said = json_encode($state);
        $this->assertStringNotContainsString('git version', $said);
        $this->assertStringNotContainsString(trim((string) shell_exec('git --version')), $said);
        $this->assertStringNotContainsString(json_decode(file_get_contents($this->repoRoot() . '/package.json'), true)['version'], $said);
    }

    public function testTheCommandLineInstallerKeepsAnAddressToo(): void
    {
        $this->notInstalled('/');
        $this->request('install.php?op=prepare', 'POST', array());
        $run = function ($email) {
            exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->repoRoot() . '/scripts/configure-install.php') . ' --user jo --pass ' . escapeshellarg(self::PASSWORD) . ' --email ' . escapeshellarg($email) . ' --root ' . escapeshellarg($this->root) . ' 2>&1', $out, $code);
            return $code;
        };
        $this->assertSame(1, $run('nope'));
        $this->assertSame(0, $run(''));
        $this->assertFileDoesNotExist($this->root . '/_config/settings/accountEmail.json');
        $this->assertSame(0, $run('jo@example.test'));
        $kept = json_decode(file_get_contents($this->root . '/_config/settings/accountEmail.json'), true);
        $this->assertSame(array('jo' => array('suggested' => 'jo@example.test')), $kept['accounts']);
    }

    // ---------- one site, or many (haxtheweb/issues#2910) ----------

    public function testOneSiteIsChosenHere(): void
    {
        $this->notInstalled('/');
        // what was picked is there again after a reload
        $this->request('install.php?op=advance', 'POST', array('toStep' => 3, 'language' => 'en', 'username' => 'jo', 'sites' => 'one'));
        $this->assertSame('one', $this->request('install.php?op=state')['sites']);

        $this->assertSame(4, $this->install(array('sites' => 'one'))['step']);
        $config = json_decode(file_get_contents($this->root . '/_config/config.json'));
        $this->assertTrue($config->singleSite);
        $this->assertSame('single-site', $config->deploymentProfile);
    }

    public function testManySitesUnlessSaidOtherwise(): void
    {
        $this->notInstalled('/');
        $this->assertSame(4, $this->install(array('sites' => 'something'))['step']);
        $config = json_decode(file_get_contents($this->root . '/_config/config.json'));
        $this->assertObjectNotHasProperty('singleSite', $config);
        $this->assertSame('self-hosted-multi-site', $config->deploymentProfile);
    }
}
