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

    public function testSetImageChangesOnlyTheBannerThroughTheUrlFilter()
    {
        $site = $this->fakeSite();
        $site->manifest->metadata->theme->variables->imageAlt = 'Old alt';
        $before = json_decode(json_encode($site->manifest->metadata), true);
        $result = SiteDetailOperations::apply($site, array('operation' => 'setImage', 'image' => '  files/banner-2.jpg '));
        $vars = $site->manifest->metadata->theme->variables;
        $this->assertSame('files/banner-2.jpg', $vars->image);
        $this->assertSame('Old alt', $vars->imageAlt);
        $this->assertSame('files/banner-2.jpg', $result['data']['image']);
        $after = json_decode(json_encode($site->manifest->metadata), true);
        unset($after['theme']['variables']['image'], $before['theme']['variables']['image']);
        unset($after['site']['updated'], $before['site']['updated']);
        $this->assertSame($before, $after);
        $this->assertSame(array('Site operation: setImage'), $site->commits);
    }

    public function testSetImageRefusesScriptAndDataAddressesInsteadOfStoringThem()
    {
        foreach (array('javascript:alert(1)', 'data:text/html;base64,AA', '<img src=x>') as $image) {
            $site = $this->fakeSite();
            $result = SiteDetailOperations::apply($site, array('operation' => 'setImage', 'image' => $image));
            $this->assertSame(400, $result['__failed']['status']);
            $this->assertSame('x.jpg', $site->manifest->metadata->theme->variables->image);
            $this->assertSame(0, $site->manifest->saves);
        }
        $result = SiteDetailOperations::apply($this->fakeSite(), array('operation' => 'setImage'));
        $this->assertSame(400, $result['__failed']['status']);
    }

    public function testEmptySetImageRemovesTheBannerAndItsAltText()
    {
        $site = $this->fakeSite();
        $site->manifest->metadata->theme->variables->imageAlt = 'Old alt';
        SiteDetailOperations::apply($site, array('operation' => 'setImage', 'image' => ''));
        $vars = $site->manifest->metadata->theme->variables;
        $this->assertFalse(isset($vars->image));
        $this->assertFalse(isset($vars->imageAlt));
        $this->assertSame('av:album', $vars->icon);
    }

    public function testSetImageAltStoresPlainTextAndAllowsEmpty()
    {
        $site = $this->fakeSite();
        SiteDetailOperations::apply($site, array('operation' => 'setImageAlt', 'imageAlt' => '  Sunset & <b>hills</b> '));
        $this->assertSame('Sunset & hills', $site->manifest->metadata->theme->variables->imageAlt);
        $this->assertSame('x.jpg', $site->manifest->metadata->theme->variables->image);
        SiteDetailOperations::apply($site, array('operation' => 'setImageAlt', 'imageAlt' => ''));
        $this->assertSame('', $site->manifest->metadata->theme->variables->imageAlt);
        $result = SiteDetailOperations::apply($site, array('operation' => 'setImageAlt'));
        $this->assertSame(400, $result['__failed']['status']);
    }

    public function testSetAuthorNameStoresPlainTextKeepsTheRestAndEmptyRemovesIt()
    {
        $site = $this->fakeSite();
        $site->manifest->metadata->author->email = 'keep@example.com';
        $result = SiteDetailOperations::apply($site, array('operation' => 'setAuthorName', 'authorName' => '  Jane <b>Doe</b> '));
        $this->assertSame('Jane Doe', $site->manifest->metadata->author->name);
        $this->assertSame('keep@example.com', $site->manifest->metadata->author->email);
        $this->assertSame('Old title', $site->manifest->title);
        $this->assertSame('Jane Doe', $result['data']['authorName']);
        $this->assertSame(array('Site operation: setAuthorName'), $site->commits);
        SiteDetailOperations::apply($site, array('operation' => 'setAuthorName', 'authorName' => ''));
        $this->assertFalse(isset($site->manifest->metadata->author->name));
        $this->assertSame('keep@example.com', $site->manifest->metadata->author->email);
        $result = SiteDetailOperations::apply($site, array('operation' => 'setAuthorName'));
        $this->assertSame(400, $result['__failed']['status']);
    }

    public function testSetAuthorImagePassesTheUrlFilterRefusesScriptAndDataAndEmptyRemovesIt()
    {
        $site = $this->fakeSite();
        unset($site->manifest->metadata->author);
        $result = SiteDetailOperations::apply($site, array('operation' => 'setAuthorImage', 'authorImage' => ' files/me.png '));
        $this->assertSame('files/me.png', $site->manifest->metadata->author->image);
        $this->assertSame('files/me.png', $result['data']['authorImage']);
        $this->assertSame('x.jpg', $site->manifest->metadata->theme->variables->image);
        foreach (array('javascript:alert(1)', 'data:text/html;base64,AA', '<img src=x>') as $image) {
            $saves = $site->manifest->saves;
            $result = SiteDetailOperations::apply($site, array('operation' => 'setAuthorImage', 'authorImage' => $image));
            $this->assertSame(400, $result['__failed']['status']);
            $this->assertSame('files/me.png', $site->manifest->metadata->author->image);
            $this->assertSame($saves, $site->manifest->saves);
        }
        SiteDetailOperations::apply($site, array('operation' => 'setAuthorImage', 'authorImage' => ''));
        $this->assertFalse(isset($site->manifest->metadata->author->image));
    }

    public function testAuthorOperationsAreRefusedWherePlatformTurnsAuthorSettingsOff()
    {
        foreach (array(
            array('authorManifest' => false),
            array('features' => array('authorManifest' => false)),
        ) as $platform) {
            $site = $this->fakeSite();
            $site->manifest->metadata->platform = json_decode(json_encode($platform));
            $result = SiteDetailOperations::apply($site, array('operation' => 'setAuthorName', 'authorName' => 'Someone'));
            $this->assertSame(403, $result['__failed']['status']);
            $this->assertSame('Keep Me', $site->manifest->metadata->author->name);
            $this->assertSame(0, $site->manifest->saves);
            // the other site fields are not author settings
            SiteDetailOperations::apply($site, array('operation' => 'setTitle', 'title' => 'T'));
            $this->assertSame('T', $site->manifest->title);
        }
    }
}
