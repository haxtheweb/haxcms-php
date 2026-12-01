<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/../../lib/SiteDetailOperations.php';

/**
 * SiteDetailOperations: the single-field site operations behind
 * PATCH /x/api/v1/site/details (updateSiteDetails). Same cases as
 * haxcms-nodejs test/unit/site-detail-operations.test.cjs: one operation
 * changes one value (plus the updated timestamp), a blank title and an
 * unknown operation write nothing.
 */
class SiteDetailOperationsTest extends TestCase
{
    private function fakeSite()
    {
        $manifest = new class {
            public $title = 'Old title';
            public $description = 'Old description';
            public $license = 'by-nc';
            public $metadata;
            public $saves = 0;
            public function save($reload = true)
            {
                $this->saves++;
            }
        };
        $manifest->metadata = json_decode(json_encode(array(
            'author' => array('name' => 'Keep Me'),
            'site' => array('name' => 's', 'updated' => 1),
            'theme' => array(
                'element' => 'journey-theme',
                'variables' => array('icon' => 'av:album', 'image' => 'x.jpg'),
            ),
        )));
        return new class($manifest) {
            public $manifest;
            public $commits = array();
            public $alternateFormats = 0;
            public function __construct($manifest)
            {
                $this->manifest = $manifest;
            }
            public function updateAlternateFormats($format = null)
            {
                $this->alternateFormats++;
            }
            public function gitCommit($message)
            {
                $this->commits[] = $message;
            }
        };
    }

    // everything the operations must leave alone
    private function untouched($site)
    {
        $m = json_decode(json_encode($site->manifest->metadata), true);
        unset($m['site']['updated'], $m['theme']['variables']['icon']);
        return array($site->manifest->license, $m);
    }

    public function testSetTitleChangesOnlyTheTitleTrimmedAndTagFree()
    {
        $site = $this->fakeSite();
        $before = $this->untouched($site);
        $result = SiteDetailOperations::apply($site, array('operation' => 'setTitle', 'title' => '  <b>New</b> title '));
        $this->assertSame(200, $result['status']);
        $this->assertSame('New title', $site->manifest->title);
        $this->assertSame('Old description', $site->manifest->description);
        $this->assertSame('av:album', $site->manifest->metadata->theme->variables->icon);
        $this->assertSame($before, $this->untouched($site));
        $this->assertSame('New title', $result['data']['title']);
        $this->assertSame('setTitle', $result['data']['operation']);
        $this->assertSame(1, $site->manifest->saves);
        $this->assertSame(array('Site operation: setTitle'), $site->commits);
    }

    public function testSetTitleRefusesBlankOrNullAndWritesNothing()
    {
        foreach (array('', '   ', 'null', null) as $title) {
            $site = $this->fakeSite();
            $result = SiteDetailOperations::apply($site, array('operation' => 'setTitle', 'title' => $title));
            $this->assertSame(400, $result['__failed']['status']);
            $this->assertSame('Old title', $site->manifest->title);
            $this->assertSame(0, $site->manifest->saves);
        }
    }

    public function testSetDescriptionAllowsEmptyAndChangesOnlyTheDescription()
    {
        $site = $this->fakeSite();
        $before = $this->untouched($site);
        SiteDetailOperations::apply($site, array('operation' => 'setDescription', 'description' => ''));
        $this->assertSame('', $site->manifest->description);
        $this->assertSame('Old title', $site->manifest->title);
        $this->assertSame($before, $this->untouched($site));
    }

    public function testSetIconSetsAndClearsThemeVariablesIconOnly()
    {
        $site = $this->fakeSite();
        SiteDetailOperations::apply($site, array('operation' => 'setIcon', 'icon' => 'icons:star'));
        $this->assertSame('icons:star', $site->manifest->metadata->theme->variables->icon);
        $this->assertSame('x.jpg', $site->manifest->metadata->theme->variables->image);
        SiteDetailOperations::apply($site, array('operation' => 'setIcon', 'icon' => ''));
        $this->assertFalse(isset($site->manifest->metadata->theme->variables->icon));
        $this->assertSame('x.jpg', $site->manifest->metadata->theme->variables->image);
    }

    public function testUnknownOrMissingOperationsAreRefused()
    {
        foreach (array('', 'setLicense', null) as $operation) {
            $site = $this->fakeSite();
            $result = SiteDetailOperations::apply($site, array('operation' => $operation));
            $this->assertSame(400, $result['__failed']['status']);
            $this->assertSame(0, $site->manifest->saves);
        }
    }
}
