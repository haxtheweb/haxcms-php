<?php
/**
 * Saving one page by its values (haxtheweb/issues#3483).
 *
 * tests/conformance/entities/item-save.json is this repo's copy of
 * https://github.com/haxtheweb/json-outline-schema/blob/master/conformance/entities/item-save.json.
 * haxcms-nodejs runs the same cases (test/unit/item-save-conformance.test.cjs).
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/OperationsTestHaxcms.php';

class ItemSaveConformanceTestSite extends HAXCMSSite
{
    public $messages = array();

    public function updateAlternateFormats($format = null)
    {
    }

    public function gitCommit($msg = 'Committed changes', $operation = null)
    {
        $this->messages[] = $msg;
        return true;
    }
}

class ItemSaveConformanceTest extends TestCase
{
    private $root;
    private $savedHaxcms;
    private $savedServer;
    private $site;
    private $ops;

    private static function doc()
    {
        return json_decode(file_get_contents(__DIR__ . '/../conformance/entities/item-save.json'));
    }

    public static function itemSaveCases()
    {
        $out = array();
        foreach (self::doc()->cases as $case) {
            $out[$case->id . ' ' . $case->title] = array($case);
        }
        return $out;
    }

    protected function setUp(): void
    {
        $this->savedHaxcms = isset($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        $this->savedServer = isset($_SERVER['SERVER_SOFTWARE']) ? $_SERVER['SERVER_SOFTWARE'] : null;
        $_SERVER['SERVER_SOFTWARE'] = 'phpunit-test';
        $this->root = sys_get_temp_dir() . '/hax-item-save-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/demo', 0700, true);
        mkdir($this->root . '/_config', 0700, true);
    }

    protected function tearDown(): void
    {
        if ($this->savedHaxcms === null) {
            unset($GLOBALS['HAXCMS']);
        } else {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        }
        if ($this->savedServer === null) {
            unset($_SERVER['SERVER_SOFTWARE']);
        } else {
            $_SERVER['SERVER_SOFTWARE'] = $this->savedServer;
        }
        $this->removeTree($this->root);
    }

    private function removeTree($dir)
    {
        foreach (array_diff(scandir($dir), array('.', '..')) as $name) {
            $path = $dir . '/' . $name;
            is_dir($path) && !is_link($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }

    private function start($platform)
    {
        file_put_contents($this->root . '/demo/site.json', json_encode(array(
            'id' => 'site-uuid',
            'title' => 'Demo',
            'author' => '',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => array(
                'site' => array('name' => 'demo', 'settings' => array('pathauto' => true)),
                'platform' => array('features' => $platform),
            ),
            'items' => self::doc()->items,
        )));
        $haxcms = new OperationsTestHaxcms();
        $haxcms->configDirectory = $this->root . '/_config';
        $haxcms->validRequestToken = true;
        $GLOBALS['HAXCMS'] = $haxcms;
        $this->site = new ItemSaveConformanceTestSite();
        $this->site->load($this->root, '/', 'demo');
        $haxcms->loadedSite = $this->site;
        $this->ops = new Operations();
    }

    private function save($page, $changes)
    {
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => 'demo'),
            'node' => array('id' => $page),
            'item' => json_decode(json_encode($changes), true),
        );
        return $this->ops->saveItemValues();
    }

    private function assertHolds($expected, $actual, $where)
    {
        foreach (get_object_vars($expected) as $key => $value) {
            $held = is_object($actual) && isset($actual->{$key}) ? $actual->{$key} : null;
            if (is_object($value)) {
                $this->assertHolds($value, $held, $where . '.' . $key);
            } else {
                // tags are kept as a list in site.json
                $this->assertSame($value, is_array($held) ? implode(',', $held) : $held, $where . '.' . $key);
            }
        }
    }

    /**
     * @dataProvider itemSaveCases
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('itemSaveCases')]
    public function testCase($case): void
    {
        $this->start(isset($case->platform) ? $case->platform : new stdClass());
        $before = file_get_contents($this->root . '/demo/site.json');
        if (isset($case->expect->error)) {
            $result = $this->save($case->page, $case->changes);
            $this->assertArrayHasKey('__failed', $result);
            $failed = $result['__failed'];
            $this->assertSame($case->expect->error->status, $failed['status']);
            $this->assertSame($case->expect->error->field, isset($failed['field']) ? $failed['field'] : '');
            $this->assertSame($case->expect->error->reason, isset($failed['reason']) ? $failed['reason'] : '');
            $this->assertSame($before, file_get_contents($this->root . '/demo/site.json'));
            $this->assertSame(array(), $this->site->messages);
            return;
        }
        $plan = ItemSave::plan(
            $this->site->manifest->items,
            $this->site->loadNode($case->page),
            json_decode(json_encode($case->changes), true),
            function ($slug) {
                return $slug;
            }
        );
        $this->assertSame($case->expect->operations, array_column($plan, 'operation'));
        $result = $this->save($case->page, $case->changes);
        $this->assertSame(200, isset($result['status']) ? $result['status'] : $result);
        // one write and one commit, however many values changed
        $this->assertCount(count($case->expect->operations) > 0 ? 1 : 0, $this->site->messages);
        $saved = array_column(json_decode(file_get_contents($this->root . '/demo/site.json'))->items, null, 'id');
        foreach (get_object_vars($case->expect->pages) as $id => $expected) {
            $this->assertHolds($expected, $saved[$id], $id);
        }
        // saving it again changes nothing more
        $this->site->messages = array();
        $this->save($case->page, $case->changes);
        $this->assertSame(array(), $this->site->messages);
    }

    public function testHistoryNamesOneChangeAndCallsSeveralPageDetails(): void
    {
        $this->start(new stdClass());
        $this->save('b', array('title' => 'New'));
        $this->save('b', array('title' => 'Newer', 'tags' => 'x'));
        $this->assertSame(array('Page renamed: New', 'Page details updated: Newer'), $this->site->messages);
    }

    public function testABadSiteTokenIsRefused(): void
    {
        $this->start(new stdClass());
        $GLOBALS['HAXCMS']->validRequestToken = false;
        $result = $this->save('b', array('title' => 'New'));
        $this->assertSame(403, $result['__failed']['status']);
    }
}
