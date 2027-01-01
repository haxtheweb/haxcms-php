<?php

/**
 * Throwaway installs in the layouts HAXsites are deployed in, for tests that
 * run a site's real index.php and config.php in each: a site on its own,
 * multi-site HAXcms, and HAXiam (haxtheweb/haxiam IAM::liberate layout).
 * See DeploymentLayoutBaseTagTest for what each layout is.
 */
trait DeploymentLayouts
{
    private $workDir;

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir() . '/haxcms_layout_' . getmypid() . '_' . bin2hex(random_bytes(4));
        mkdir($this->workDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->workDir);
    }

    private function rrmdir($dir)
    {
        if (is_link($dir)) {
            unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            (is_dir($path) && !is_link($path)) ? $this->rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function repoRoot(): string
    {
        // __DIR__ = <repo>/system/backend/php/tests/Unit
        return dirname(__DIR__, 5);
    }

    /**
     * A HAXcms core at $dir running this checkout's code.
     */
    private function makeCore(string $dir): void
    {
        $repo = $this->repoRoot();
        mkdir($dir . '/system/backend/php', 0777, true);
        foreach (scandir($repo . '/system') as $entry) {
            if ($entry[0] !== '.' && $entry !== 'backend') {
                symlink($repo . '/system/' . $entry, $dir . '/system/' . $entry);
            }
        }
        foreach (scandir($repo . '/system/backend') as $entry) {
            if ($entry[0] !== '.' && $entry !== 'php') {
                symlink($repo . '/system/backend/' . $entry, $dir . '/system/backend/' . $entry);
            }
        }
        foreach (scandir($repo . '/system/backend/php') as $entry) {
            if ($entry[0] !== '.' && $entry !== 'bootstrapHAX.php' && $entry !== 'tests') {
                symlink($repo . '/system/backend/php/' . $entry, $dir . '/system/backend/php/' . $entry);
            }
        }
        copy($repo . '/system/backend/php/bootstrapHAX.php', $dir . '/system/backend/php/bootstrapHAX.php');
        foreach (array('BRANCH.txt', 'package.json', 'wc-registry.json') as $file) {
            copy($repo . '/' . $file, $dir . '/' . $file);
        }
        mkdir($dir . '/_config', 0777, true);
    }

    /**
     * A site folder (boilerplate index.php + config.php) with a page two
     * levels deep at "two/child".
     */
    private function makeSite(string $dir, string $domain = ''): void
    {
        $boilerplate = $this->repoRoot() . '/system/boilerplate/site';
        mkdir($dir . '/pages/two', 0777, true);
        mkdir($dir . '/pages/child', 0777, true);
        copy($boilerplate . '/config.php', $dir . '/config.php');
        copy($boilerplate . '/index.php', $dir . '/index.php');
        file_put_contents($dir . '/wc-registry.json', '{}');
        file_put_contents($dir . '/pages/two/index.html', '<p>body of two</p>');
        file_put_contents($dir . '/pages/child/index.html', '<p>body of child</p>');
        $items = array(
            array('id' => 'item-two', 'indent' => 0, 'location' => 'pages/two/index.html', 'slug' => 'two',
                'order' => 0, 'parent' => null, 'title' => 'Two', 'description' => '', 'metadata' => new stdClass()),
            array('id' => 'item-child', 'indent' => 1, 'location' => 'pages/child/index.html', 'slug' => 'two/child',
                'order' => 0, 'parent' => 'item-two', 'title' => 'Child', 'description' => '', 'metadata' => new stdClass()),
        );
        file_put_contents($dir . '/site.json', json_encode(array(
            'id' => 'site-' . basename($dir),
            'title' => 'Layout test',
            'description' => '',
            'license' => 'by',
            'metadata' => array(
                'site' => array('name' => basename($dir), 'domain' => $domain),
                'theme' => array(
                    'element' => 'clean-one',
                    'variables' => array('cssVariable' => '--simple-colors-default-theme-blue-7', 'hexCode' => '#000000'),
                ),
            ),
            'items' => $items,
        )));
    }

    private function makeMultisite(string $domain = ''): array
    {
        $root = $this->workDir . '/haxcms';
        $this->makeCore($root);
        mkdir($root . '/_sites', 0777, true);
        symlink('./_sites', $root . '/sites');
        $site = $root . '/_sites/demo';
        $this->makeSite($site, $domain);
        return array($root, $site);
    }

    /**
     * A HAXcms that holds one site, "demo", at its own address ("singleSite"
     * in config.json, haxtheweb/issues#2910).
     */
    private function makeOneSite(string $root, string $basePath): array
    {
        $repo = $this->repoRoot();
        $this->makeCore($root);
        // copies, so each finds this HAXcms and not the checkout
        unlink($root . '/system/workbench');
        mkdir($root . '/system/workbench');
        unlink($root . '/system/api.php');
        foreach (array('system/workbench/index.php', 'system/api.php', 'system/.htaccess') as $file) {
            copy($repo . '/' . $file, $root . '/' . $file);
        }
        copy($repo . '/index.php', $root . '/index.php');
        foreach (array('_sites', '_archived', '_published') as $folder) {
            mkdir($root . '/' . $folder);
        }
        symlink('./_sites', $root . '/sites');
        file_put_contents($root . '/_config/config.json', json_encode(array('singleSite' => true)));
        file_put_contents($root . '/_config/config.php', "<?php\n\$HAXCMS->basePath = " . var_export($basePath, true) . ";\n" .
            "\$HAXCMS->privateKey = 'a';\n\$HAXCMS->refreshPrivateKey = 'b';\n\$HAXCMS->superUser->name = 'jo';\n\$HAXCMS->superUser->password = 'c';\n");
        $site = $root . '/_sites/demo';
        $this->makeSite($site);
        symlink('_sites/demo', $root . '/_site');
        return array($root, $site);
    }

    /**
     * The layout haxtheweb/haxiam's IAM::liberate() creates for a user, with
     * _iamConfig/HAXcmsConfig.php reduced to the part that sets the base path
     * (from haxiam system/boilerplate/systemsetup/HAXcmsConfig.php).
     */
    private function makeHaxiam(string $user, string $domain = ''): array
    {
        $root = $this->workDir . '/iam';
        $branch = trim((string) file_get_contents($this->repoRoot() . '/BRANCH.txt'));
        $core = $root . '/cores/HAXcms-' . $branch;
        if (!is_dir($core)) {
            $this->makeCore($core);
            touch($core . '/_config/IAM');
            mkdir($root . '/_iamConfig', 0777, true);
        }
        file_put_contents($root . '/_iamConfig/HAXcmsConfig.php', <<<'PHP'
<?php
global $HAXCMS;
if (isset($_SERVER['SCRIPT_NAME'])) {
    $base = explode('/', $_SERVER['SCRIPT_NAME']);
    if (isset($base[1]) && file_exists(__DIR__ . '/../users/' . $base[1] . '/')) {
        $HAXCMS->basePath = "/" . $base[1] . '/';
    }
}
PHP
        );
        $userDir = $root . '/users/' . $user;
        $userSites = $root . '/users_sites/' . $user;
        mkdir($userDir . '/_config', 0777, true);
        mkdir($userSites . '/_sites', 0777, true);
        symlink('./_sites', $userSites . '/sites');
        foreach (array('system', 'BRANCH.txt', 'package.json', 'wc-registry.json') as $file) {
            symlink('../../cores/HAXcms-' . $branch . '/' . $file, $userSites . '/' . $file);
            symlink('../../cores/HAXcms-' . $branch . '/' . $file, $userDir . '/' . $file);
        }
        symlink('../../../_iamConfig/HAXcmsConfig.php', $userDir . '/_config/config.php');
        symlink('../../users_sites/' . $user . '/_sites', $userDir . '/sites');
        symlink('../../users_sites/' . $user . '/_sites', $userDir . '/_sites');
        $site = $userSites . '/_sites/demo';
        $this->makeSite($site, $domain);
        return array($root, $site);
    }
}
