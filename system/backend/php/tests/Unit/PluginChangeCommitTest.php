<?php

use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/lib/plugins/HAXCMSPluginRoutes.php';

/**
 * A change to a site's plugins is committed to the site's history with the
 * change that made it (haxtheweb/issues#3593 T7). The same rule as
 * haxcms-nodejs test/unit/plugin-change-commit.test.cjs.
 */
class PluginChangeCommitTest extends TestCase
{
    private function commit($site, $what, $plugin)
    {
        $method = new ReflectionMethod('HAXCMSPluginRoutes', 'commitSiteConfig');
        $method->setAccessible(true);
        return $method->invoke(null, $site, $what, $plugin);
    }

    private function fakeSite()
    {
        return new class {
            public $commits = array();
            public function gitCommit($message)
            {
                $this->commits[] = $message;
            }
        };
    }

    public function testAChangeToASitesPluginsCommitsTheSite()
    {
        $site = $this->fakeSite();
        $this->commit($site, 'Plugin turned on', 'log');
        $this->commit($site, 'Plugin turned off', 'log');
        $this->commit($site, 'Plugin settings saved', 'media-youtube2');
        $this->assertSame(array(
            'Plugin turned on: log',
            'Plugin turned off: log',
            'Plugin settings saved: media-youtube2',
        ), $site->commits);
    }

    public function testAnIdThatIsNotAPluginIdIsLeftOutOfTheMessage()
    {
        $site = $this->fakeSite();
        foreach (array('x" --amend "', '../up', 'Log', '', null, 'a b') as $plugin) {
            $this->commit($site, 'Plugin turned on', $plugin);
        }
        $this->assertSame(array_fill(0, 6, 'Plugin turned on'), $site->commits);
    }

    public function testASystemWideChangeHasNoSiteToCommit()
    {
        $this->assertNull($this->commit(null, 'Plugin turned on', 'log'));
        $this->assertNull($this->commit(new stdClass(), 'Plugin turned on', 'log'));
    }

    public function testACommitThatFailsDoesNotFailTheChange()
    {
        $site = new class {
            public function gitCommit($message)
            {
                throw new RuntimeException('git is not here');
            }
        };
        $log = ini_get('error_log');
        ini_set('error_log', '/dev/null');
        try {
            $this->assertNull($this->commit($site, 'Plugin turned on', 'log'));
        } finally {
            ini_set('error_log', $log === false ? '' : $log);
        }
    }

    public function testEveryPluginChangeRouteCommits()
    {
        // the three places a site's plugin config is written from a request
        $source = file_get_contents(dirname(__DIR__, 2) . '/lib/plugins/HAXCMSPluginRoutes.php');
        $this->assertSame(1, substr_count($source, "self::commitSiteConfig(\$site, \$m[2] === 'enable' ? 'Plugin turned on' : 'Plugin turned off', \$m[1]);"));
        $this->assertSame(1, substr_count($source, "self::commitSiteConfig(\$site, 'Plugin settings saved', \$m[1]);"));
    }
}
