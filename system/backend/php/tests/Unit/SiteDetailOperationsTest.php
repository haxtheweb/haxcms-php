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
            public $id;
            public $items;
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
            public $siteDirectory;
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
            public $managed = 0;
            public function rebuildManagedFiles($templates = array())
            {
                $this->managed++;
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

    public function testSetIconSavedAgainIsNotEncodedTwice()
    {
        $site = $this->fakeSite();
        SiteDetailOperations::apply($site, array('operation' => 'setIcon', 'icon' => 'a & "b"'));
        $stored = $site->manifest->metadata->theme->variables->icon;
        $this->assertSame('a &amp; &quot;b&quot;', $stored);
        SiteDetailOperations::apply($site, array('operation' => 'setIcon', 'icon' => $stored));
        $this->assertSame($stored, $site->manifest->metadata->theme->variables->icon);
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

    // haxtheweb/issues#3593 T6: manifest.json names the site by its title
    public function testANewTitleOrDescriptionRebuildsTheGeneratedFiles()
    {
        foreach (array(
            array('operation' => 'setTitle', 'title' => 'New title'),
            array('operation' => 'setDescription', 'description' => 'New description'),
        ) as $change) {
            $site = $this->fakeSite();
            SiteDetailOperations::apply($site, $change);
            $this->assertSame(1, $site->managed, $change['operation']);
        }
        // a value the generated files don't carry leaves them alone
        $site = $this->fakeSite();
        SiteDetailOperations::apply($site, array('operation' => 'setIcon', 'icon' => 'av:mic'));
        $this->assertSame(0, $site->managed);
    }

    public function testSetLogoKeepsASiteFileRefusesPathsOutOfTheSiteRebuildsGeneratedFiles()
    {
        $site = $this->fakeSite();
        $result = SiteDetailOperations::apply($site, array('operation' => 'setLogo', 'logo' => ' files/logo.png '));
        $this->assertSame('files/logo.png', $site->manifest->metadata->site->logo);
        $this->assertSame('files/logo.png', $result['data']['logo']);
        $this->assertSame(1, $site->managed);
        foreach (array('files/../../etc/passwd', '../secret.png', '/etc/passwd', 'javascript:alert(1)', 'data:image/png;base64,AA') as $logo) {
            $saves = $site->manifest->saves;
            $result = SiteDetailOperations::apply($site, array('operation' => 'setLogo', 'logo' => $logo));
            $this->assertSame(400, $result['__failed']['status'], $logo);
            $this->assertSame('files/logo.png', $site->manifest->metadata->site->logo);
            $this->assertSame($saves, $site->manifest->saves);
        }
        SiteDetailOperations::apply($site, array('operation' => 'setLogo', 'logo' => ''));
        $this->assertFalse(isset($site->manifest->metadata->site->logo));
    }

    public function testSetLicenseTakesOnlyACodeOnTheLicenseList()
    {
        $site = $this->fakeSite();
        $result = SiteDetailOperations::apply($site, array('operation' => 'setLicense', 'license' => 'CC0'));
        $this->assertSame('cc0', $site->manifest->license);
        $this->assertSame('cc0', $result['data']['license']);
        $this->assertSame(1, $site->managed);
        foreach (array('', 'not-a-license', '<b>by</b>x', null) as $license) {
            $result = SiteDetailOperations::apply($site, array('operation' => 'setLicense', 'license' => $license));
            $this->assertSame(400, $result['__failed']['status'], var_export($license, true));
        }
        $this->assertSame('cc0', $site->manifest->license);
    }

    public function testSetAuthorEmailStoresAPlainAddressRefusesAnythingElseEmptyRemovesIt()
    {
        $site = $this->fakeSite();
        $result = SiteDetailOperations::apply($site, array('operation' => 'setAuthorEmail', 'authorEmail' => ' jane@example.com '));
        $this->assertSame('jane@example.com', $site->manifest->metadata->author->email);
        $this->assertSame('jane@example.com', $result['data']['authorEmail']);
        $this->assertSame('Keep Me', $site->manifest->metadata->author->name);
        foreach (array('jane', 'jane@', 'a b@c.d', '"x"@y.z', 7) as $email) {
            $result = SiteDetailOperations::apply($site, array('operation' => 'setAuthorEmail', 'authorEmail' => $email));
            $this->assertSame(400, $result['__failed']['status'], var_export($email, true));
        }
        SiteDetailOperations::apply($site, array('operation' => 'setAuthorEmail', 'authorEmail' => ''));
        $this->assertFalse(isset($site->manifest->metadata->author->email));
    }

    public function testSetAuthorSocialLinksPassTheUrlFilter()
    {
        $site = $this->fakeSite();
        SiteDetailOperations::apply($site, array('operation' => 'setAuthorSocialLink', 'authorSocialLink' => 'https://example.social/@jane'));
        $result = SiteDetailOperations::apply($site, array('operation' => 'setAuthorSocialLink2', 'authorSocialLink2' => 'https://example.org/jane'));
        $this->assertSame('https://example.social/@jane', $site->manifest->metadata->author->socialLink);
        $this->assertSame('https://example.org/jane', $result['data']['authorSocialLink2']);
        $result = SiteDetailOperations::apply($site, array('operation' => 'setAuthorSocialLink', 'authorSocialLink' => 'javascript:alert(1)'));
        $this->assertSame(400, $result['__failed']['status']);
        $this->assertSame('https://example.social/@jane', $site->manifest->metadata->author->socialLink);
        SiteDetailOperations::apply($site, array('operation' => 'setAuthorSocialLink', 'authorSocialLink' => null));
        $this->assertFalse(isset($site->manifest->metadata->author->socialLink));
        $this->assertSame('https://example.org/jane', $site->manifest->metadata->author->socialLink2);
    }

    public function testEachNewOperationFollowsItsSettingsPlatformSwitch()
    {
        $cases = array(
            array('seoManifest', array('operation' => 'setLogo', 'logo' => 'files/l.png')),
            array('authorManifest', array('operation' => 'setLicense', 'license' => 'by')),
            array('authorManifest', array('operation' => 'setAuthorEmail', 'authorEmail' => 'a@b.co')),
            array('authorManifest', array('operation' => 'setAuthorSocialLink', 'authorSocialLink' => 'https://a.b')),
            array('authorManifest', array('operation' => 'setAuthorSocialLink2', 'authorSocialLink2' => 'https://a.b')),
        );
        foreach ($cases as $case) {
            list($capability, $details) = $case;
            $site = $this->fakeSite();
            $site->manifest->metadata->platform = json_decode(json_encode(array('features' => array($capability => false))));
            $result = SiteDetailOperations::apply($site, $details);
            $this->assertSame(403, $result['__failed']['status'], $details['operation']);
            $this->assertSame(0, $site->manifest->saves);
            $other = $this->fakeSite();
            $other->manifest->metadata->platform = json_decode(json_encode(array('features' => array(
                ($capability === 'seoManifest' ? 'authorManifest' : 'seoManifest') => false,
            ))));
            $result = SiteDetailOperations::apply($other, $details);
            $this->assertSame(200, $result['status'], $details['operation']);
        }
    }

    // attribution is opt in (haxtheweb/issues#2743). Parity: haxcms-nodejs
    // test/unit/attribution-opt-in.test.cjs.
    // folders the tests below made: the site and its lock record in siteData
    private $made = array();

    protected function tearDown(): void
    {
        foreach ($this->made as $dir) {
            $this->removeTree($dir);
        }
        $this->made = array();
    }

    private function removeTree($dir)
    {
        if (!is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) as $name) {
            if ($name !== '.' && $name !== '..') {
                $path = $dir . '/' . $name;
                is_dir($path) && !is_link($path) ? $this->removeTree($path) : @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function siteOnDisk()
    {
        $site = $this->fakeSite();
        $dir = sys_get_temp_dir() . '/hax-attribution-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $site->siteDirectory = $dir;
        $site->manifest->id = bin2hex(random_bytes(8));
        $site->manifest->items = array();
        $this->made[] = $dir;
        $this->made[] = dirname(__DIR__, 2) . '/_config/siteData/' . $site->manifest->id;
        return $site;
    }

    private static function lineageEntry()
    {
        return array(
            'title' => 'Intro to the Web',
            'source' => 'https://course.example.edu/intro/',
            'author' => array('name' => 'Example University'),
            'license' => array('id' => 'CC-BY-SA-4.0', 'url' => 'https://creativecommons.org/licenses/by-sa/4.0/'),
            'modified' => false,
            'date' => '2026-09-01',
        );
    }

    public function testSetAttributionTurnsItOnAndOffOnASiteWithNoLineage()
    {
        $site = $this->siteOnDisk();
        $result = SiteDetailOperations::apply($site, array('operation' => 'setAttribution', 'attribution' => true));
        $this->assertSame(200, $result['status']);
        $this->assertTrue($site->manifest->metadata->site->settings->attribution);
        $this->assertTrue($result['data']['attribution']);
        $result = SiteDetailOperations::apply($site, array('operation' => 'setAttribution', 'attribution' => false));
        $this->assertFalse($site->manifest->metadata->site->settings->attribution);
        $this->assertFalse($result['data']['attribution']);
    }

    public function testSetAttributionTakesOnlyTrueOrFalse()
    {
        $result = SiteDetailOperations::apply($this->siteOnDisk(), array('operation' => 'setAttribution', 'attribution' => 'yes'));
        $this->assertSame(400, $result['__failed']['status']);
    }

    public function testSavingALineageTurnsAttributionOnAndItCantBeTurnedOff()
    {
        $site = $this->siteOnDisk();
        $this->assertFalse(HAXCMSLineage::attributionOn($site));
        HAXCMSLineage::save($site, array(self::lineageEntry()));
        $this->assertTrue($site->manifest->metadata->site->settings->attribution);
        $this->assertSame(1, $site->manifest->saves);
        // already on: extending it does not save site.json again
        $remix = self::lineageEntry();
        $remix['source'] = 'https://remix.example.com/';
        $remix['modified'] = true;
        HAXCMSLineage::save($site, array(self::lineageEntry(), $remix));
        $this->assertSame(1, $site->manifest->saves);
        $result = SiteDetailOperations::apply($site, array('operation' => 'setAttribution', 'attribution' => false));
        $this->assertSame(409, $result['__failed']['status']);
        $this->assertTrue($site->manifest->metadata->site->settings->attribution);
    }

    public function testARefusedLineageLeavesAttributionOff()
    {
        $site = $this->siteOnDisk();
        $entry = self::lineageEntry();
        $entry['modified'] = true;
        try {
            HAXCMSLineage::save($site, array($entry));
            $this->fail('a modified first entry is refused');
        } catch (HAXCMSLineageException $e) {
            $this->assertSame('invalid-lineage', $e->errorCode);
        }
        $this->assertFalse(HAXCMSLineage::attributionOn($site));
        $this->assertSame(0, $site->manifest->saves);
    }

    public function testSetAttributionIsRefusedWhenAuthorSettingsAreOff()
    {
        $site = $this->siteOnDisk();
        $site->manifest->metadata->platform = json_decode(json_encode(array('features' => array('authorManifest' => false))));
        $result = SiteDetailOperations::apply($site, array('operation' => 'setAttribution', 'attribution' => true));
        $this->assertSame(403, $result['__failed']['status']);
    }
}
