<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/DeploymentLayouts.php';

/**
 * scripts/docker/first-start.php: a container given an account in its
 * environment sets HAXcms up once (haxtheweb/issues#2910), with _config
 * outside the web root as the image has it.
 */
class FirstStartTest extends TestCase
{
    use DeploymentLayouts;

    private const PASSWORD = 'Good-Passw0rd!x';
    private $root;

    private function notInstalled(): void
    {
        $this->root = $this->workDir . '/html';
        $this->makeCore($this->root);
        rmdir($this->root . '/_config');
        mkdir($this->workDir . '/outside');
        symlink($this->workDir . '/outside', $this->root . '/_config');
        mkdir($this->root . '/scripts/docker', 0777, true);
        foreach (array('install.php', 'scripts/docker/first-start.php') as $file) {
            copy($this->repoRoot() . '/' . $file, $this->root . '/' . $file);
        }
    }

    /** @return array exit code, what it said */
    private function start(array $env): array
    {
        $process = proc_open(
            array(PHP_BINARY, $this->root . '/scripts/docker/first-start.php'),
            array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')),
            $pipes,
            '/',
            array('PATH' => (string) getenv('PATH'), 'TMPDIR' => $this->workDir, 'HOME' => $this->workDir) + $env
        );
        $out = stream_get_contents($pipes[1]);
        $said = stream_get_contents($pipes[2]);
        $this->assertSame('', $out);
        $this->assertStringNotContainsString(self::PASSWORD, $said);
        return array(proc_close($process), $said);
    }

    private function account(): array
    {
        $config = (string) file_get_contents($this->workDir . '/outside/config.php');
        preg_match('/superUser->name = \'(.*)\';/', $config, $name);
        preg_match('/superUser->password = \'(.*)\';/', $config, $password);
        return array($name[1], $password[1]);
    }

    public function testTheAccountIsSetOnce(): void
    {
        $this->notInstalled();
        list($code, $said) = $this->start(array(
            'HAXCMS_INSTALL_USERNAME' => 'jo',
            'HAXCMS_INSTALL_PASSWORD' => self::PASSWORD,
            'HAXCMS_INSTALL_EMAIL' => 'jo@example.test',
            'HAXCMS_INSTALL_SITES' => 'one',
        ));
        $this->assertSame(0, $code, $said);
        $this->assertStringContainsString('with the account jo.', $said);
        list($name, $hash) = $this->account();
        $this->assertSame('jo', $name);
        $this->assertTrue(password_verify(self::PASSWORD, $hash));
        $this->assertTrue(json_decode(file_get_contents($this->workDir . '/outside/config.json'))->singleSite);
        $this->assertStringContainsString('jo@example.test', file_get_contents($this->workDir . '/outside/settings/accountEmail.json'));

        // the next start, whatever the environment says by then
        $this->assertSame(array(0, ''), $this->start(array('HAXCMS_INSTALL_USERNAME' => 'eve', 'HAXCMS_INSTALL_PASSWORD' => 'Other-Passw0rd!x')));
        $this->assertSame(array($name, $hash), $this->account());
    }

    public function testThePasswordCanBeInAFile(): void
    {
        $this->notInstalled();
        file_put_contents($this->workDir . '/secret', self::PASSWORD . "\n");
        list($code, $said) = $this->start(array('HAXCMS_INSTALL_PASSWORD_FILE' => $this->workDir . '/secret'));
        $this->assertSame(0, $code, $said);
        list($name, $hash) = $this->account();
        $this->assertSame('admin', $name);
        $this->assertTrue(password_verify(self::PASSWORD, $hash));
        $this->assertObjectNotHasProperty('singleSite', json_decode(file_get_contents($this->workDir . '/outside/config.json')));
    }

    public function testItNeverStartsOpenWhenItWasToldToSetUp(): void
    {
        $this->notInstalled();
        foreach (array(
            array('HAXCMS_INSTALL_PASSWORD' => 'short'),
            array('HAXCMS_INSTALL_PASSWORD_FILE' => '/no/such/file'),
            array('HAXCMS_INSTALL_PASSWORD' => self::PASSWORD, 'HAXCMS_INSTALL_EMAIL' => 'not an address'),
        ) as $env) {
            list($code, $said) = $this->start($env);
            $this->assertSame(1, $code, $said);
            $this->assertStringStartsWith('HAXcms: ', $said);
        }
    }

    public function testWithoutAPasswordTheInstallerWaitsInTheBrowser(): void
    {
        $this->notInstalled();
        $this->assertSame(array(0, ''), $this->start(array('HAXCMS_INSTALL_SITES' => 'one')));
        $this->assertFileDoesNotExist($this->workDir . '/outside/config.php');
    }
}
