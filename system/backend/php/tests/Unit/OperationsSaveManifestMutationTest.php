<?php
use PHPUnit\Framework\TestCase;
require_once __DIR__ . '/OperationsTestHaxcms.php';

/**
 * Happy-path characterization test for Operations::saveManifest.
 *
 * Slice: a scoped Details payload (title present, no haxcms_form_id/token)
 * bypasses the form-token check, so with a valid site_token + platform
 * allowed the method mutates the manifest and persists it. The git/twig
 * collaborators (gitCommit, rebuildManagedFiles, updateAlternateFormats) are
 * stubbed via a HAXCMSSite test subclass so the REAL mutation logic in
 * Operations::saveManifest + the REAL JSONOutlineSchema::save run against a
 * temp site.json fixture. This pins the actual persistence behavior, not a
 * simulation.
 *
 * Expected: the returned manifest carries the new title AND the on-disk
 * site.json reflects the new title (independent source of truth: read the
 * file back and decode it).
 */
class OperationsSaveManifestMutationTest extends TestCase
{
    private $haxcms;
    private $ops;
    private $savedHaxcms;
    private $tmpRoot;
    private $siteName = 'my-site';

    protected function setUp(): void
    {
        if (isset($GLOBALS['HAXCMS'])) {
            $this->savedHaxcms = $GLOBALS['HAXCMS'];
        }
        $this->tmpRoot = sys_get_temp_dir() . '/haxcms_ops_manifest_' . uniqid();
        $this->buildMinimalSiteFixture();
        $this->haxcms = new OperationsTestHaxcms();
        $this->haxcms->configDirectory = $this->tmpRoot . '/_config';
        mkdir($this->haxcms->configDirectory, 0777, true);
        // install the mock as $GLOBALS['HAXCMS'] BEFORE loading the site,
        // because HAXCMSSite::load() calls $GLOBALS['HAXCMS']->cleanTitle().
        $GLOBALS['HAXCMS'] = $this->haxcms;
        $site = new OperationsTestSite();
        $site->load($this->tmpRoot, '/', $this->siteName);
        $this->haxcms->loadedSite = $site;
        $this->ops = new Operations();
        $this->ops->params = array();
        $this->ops->rawParams = array();
    }

    protected function tearDown(): void
    {
        if (isset($this->savedHaxcms)) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
            $this->savedHaxcms = null;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        $this->rrmdir($this->tmpRoot);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            // is_link BEFORE is_dir: is_dir() follows symlinks, so checking it
            // first would recurse INTO the symlink target and delete real repo
            // dirs (e.g. <repoRoot>/build via a newSite ../../build symlink).
            if (is_link($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function buildMinimalSiteFixture(): void
    {
        $siteDir = $this->tmpRoot . '/' . $this->siteName;
        mkdir($siteDir . '/pages', 0777, true);
        $manifest = (object)array(
            'id' => 'site-uuid',
            'title' => 'Old Title',
            'author' => '',
            'description' => '',
            'license' => 'by-sa',
            'metadata' => (object)array(
                'site' => (object)array('name' => $this->siteName),
                // PHP 8.3 refuses to auto-vivify through an UNDEFINED
                // metadata->theme ("Attempt to assign property on null"), so
                // the legacy branch ships an empty theme object for
                // saveManifest to create variables on.
                'theme' => (object)array(),
            ),
            // one valid item so the homePageId validation can pass
            'items' => array(
                (object)array(
                    'id' => 'item-uuid-1',
                    'indent' => 0,
                    'location' => 'pages/item-uuid-1/index.html',
                    'slug' => 'item-uuid-1',
                    'order' => 0,
                    'parent' => null,
                    'title' => 'Home Page',
                    'description' => '',
                    'metadata' => (object)array('created' => 1000000, 'updated' => 1000000),
                ),
            ),
        );
        file_put_contents($siteDir . '/site.json', json_encode($manifest, JSON_PRETTY_PRINT));
    }

    private function siteJsonPath(): string
    {
        return $this->tmpRoot . '/' . $this->siteName . '/site.json';
    }

    public function testSaveManifestScopedPayloadUpdatesTitleAndPersists(): void
    {
        $this->haxcms->validRequestToken = true;
        // scoped Details payload: manifest array present + title (details
        // field) + no form tokens -> bypasses the form-token check.
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'manifest' => array('site' => array()),
            'title' => 'New Title',
        );
        $result = $this->ops->saveManifest();
        // success returns the manifest object
        $this->assertTrue(property_exists($result, 'title'));
        $this->assertSame('New Title', $result->title);
        // independent source of truth: read the persisted file back
        $persisted = json_decode(file_get_contents($this->siteJsonPath()));
        $this->assertSame('New Title', $persisted->title);
        // updated timestamp was set
        $this->assertTrue(isset($persisted->metadata->site->updated));
        $this->assertIsInt($persisted->metadata->site->updated);
    }

    public function testSaveManifestScopedPayloadStripsTagsFromTitle(): void
    {
        // strip_tags removes the <script> tags but keeps their text content
        // ("alert(1)") — that is correct PHP strip_tags behavior, not a bug:
        // the title is a plain string escaped on render, so retained text is
        // not an XSS vector. Characterized here as the actual behavior.
        $this->haxcms->validRequestToken = true;
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'manifest' => array('site' => array()),
            'title' => '<script>alert(1)</script>Safe',
        );
        $result = $this->ops->saveManifest();
        $this->assertSame('alert(1)Safe', $result->title);
        $persisted = json_decode(file_get_contents($this->siteJsonPath()));
        $this->assertSame('alert(1)Safe', $persisted->title);
        // the script TAG never reaches the persisted file (only its text)
        $this->assertStringNotContainsString('<script', file_get_contents($this->siteJsonPath()));
    }
    public function testSaveManifestLegacyFormPayloadAppliesFullManifestAndPersists(): void
    {
        $this->haxcms->validRequestToken = true;
        // Legacy form payload: haxcms_form_id + haxcms_form_token are present
        // so isScopedDetailsManifestPayload() returns false even though details
        // fields like manifest-title are included (the scoped detector refuses
        // anything carrying form tokens). validateRequestToken is the mock
        // (always true), so the NON-scoped else-branch runs and applies the
        // full legacy manifest schema.
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'haxcms_form_id' => 'site-manifest',
            'haxcms_form_token' => 'form-token',
            'manifest' => array(
                'site' => array(
                    'manifest-title' => 'Legacy Form Title',
                    'manifest-description' => 'Legacy description',
                    'manifest-metadata-site-domain' => 'https://new.example.com',
                    'manifest-metadata-site-logo' => 'files/logo.png',
                    'manifest-metadata-site-tags' => 'hax,test',
                    'manifest-metadata-site-homePageId' => 'item-uuid-1',
                ),
                // deliberately NO manifest-metadata-theme-element: with an
                // empty themes registry the match loop is skipped entirely
                'theme' => array(
                    'manifest-metadata-theme-variables-cssVariable' => 'grey',
                    'manifest-metadata-theme-variables-icon' => 'icons:save',
                    'manifest-metadata-theme-variables-image' => 'files/banner.jpg',
                    'manifest-metadata-theme-variables-imageAlt' => 'A banner',
                    'manifest-metadata-theme-variables-imageLink' => 'https://example.com',
                    'manifest-metadata-theme-variables-hexCode' => '#aa8833',
                    'manifest-metadata-theme-variables-palette' => 'grey',
                    'manifest-metadata-theme-designSystem' => 'Carbon',
                    'manifest-metadata-theme-regions-header' => array('block-1'),
                ),
                'author' => array(
                    'manifest-license' => 'cc-by',
                    'manifest-metadata-author-name' => 'Test Author',
                    'manifest-metadata-author-email' => 'author@example.com',
                    'manifest-metadata-author-image' => 'https://example.com/a.png',
                    'manifest-metadata-author-socialLink' => 'https://example.com/',
                ),
                'seo' => array(
                    'manifest-metadata-site-settings-private' => '1',
                    'manifest-metadata-site-settings-canonical' => '1',
                    'manifest-metadata-site-settings-lang' => 'fr',
                    'manifest-metadata-site-settings-pathauto' => 'false',
                    'manifest-metadata-site-settings-publishPagesOn' => '1',
                    'manifest-metadata-site-settings-sw' => '1',
                    'manifest-metadata-site-settings-forceUpgrade' => '0',
                    'manifest-metadata-site-settings-gaID' => 'UA-XYZ',
                ),
            ),
        );
        $result = $this->ops->saveManifest();

        // success returns the mutated manifest object
        $this->assertSame('Legacy Form Title', $result->title);
        $this->assertSame('Legacy description', $result->description);
        $this->assertSame('cc-by', $result->license);
        // the HAXcms version is never written to the public site.json
        $this->assertFalse(property_exists($result->metadata->site, 'version'));
        $this->assertSame('https://new.example.com', $result->metadata->site->domain);
        // scheme-less values pass through sanitizeURLValue unchanged
        $this->assertSame('files/logo.png', $result->metadata->site->logo);
        // comma-separated input is canonicalized to a list per
        // haxtheweb/json-outline-schema
        $this->assertSame(array('hax', 'test'), $result->metadata->site->tags);
        // homePageId validated against the fixture item before being set
        $this->assertSame('item-uuid-1', $result->metadata->site->homePageId);

        // theme block: variables auto-created on the empty theme object
        $this->assertSame('--simple-colors-default-theme-grey-7', $result->metadata->theme->variables->cssVariable);
        $this->assertSame('icons:save', $result->metadata->theme->variables->icon);
        $this->assertSame('files/banner.jpg', $result->metadata->theme->variables->image);
        $this->assertSame('A banner', $result->metadata->theme->variables->imageAlt);
        $this->assertSame('#aa8833', $result->metadata->theme->variables->hexCode);
        $this->assertSame('grey', $result->metadata->theme->variables->palette);
        // the design system sits on the theme, lowercased
        $this->assertSame('carbon', $result->metadata->theme->designSystem);
        // the old page-per-region fields are ignored (haxtheweb/issues#3408)
        $this->assertFalse(isset($result->metadata->theme->regions));

        // seo settings parsed through their filters
        $this->assertTrue($result->metadata->site->settings->private);
        $this->assertTrue($result->metadata->site->settings->canonical);
        $this->assertSame('fr', $result->metadata->site->settings->lang);
        $this->assertFalse($result->metadata->site->settings->pathauto);
        $this->assertTrue($result->metadata->site->settings->publishPagesOn);
        $this->assertTrue($result->metadata->site->settings->sw);
        $this->assertFalse($result->metadata->site->settings->forceUpgrade);
        $this->assertSame('UA-XYZ', $result->metadata->site->settings->gaID);

        // author block + license
        $this->assertSame('Test Author', $result->metadata->author->name);
        $this->assertSame('author@example.com', $result->metadata->author->email);
        $this->assertSame('https://example.com/a.png', $result->metadata->author->image);

        // platform defaults created because the fixture had none
        $this->assertSame('expert', $result->metadata->platform->audience);
        $this->assertInstanceOf(stdClass::class, $result->metadata->platform->features);
        $this->assertSame(array(), $result->metadata->platform->allowedBlocks);

        // collaborator recording: two commits, both rebuild hooks fired
        $site = $this->haxcms->loadedSite;
        $this->assertSame(array('Manifest updated', 'Managed files updated'), $site->gitCommits);
        $this->assertTrue($site->rebuiltManagedFiles);
        $this->assertTrue($site->updatedAlternateFormats);

        // independent source of truth: the persisted site.json
        $persisted = json_decode(file_get_contents($this->siteJsonPath()));
        $this->assertSame('Legacy Form Title', $persisted->title);
        $this->assertSame('Legacy description', $persisted->description);
        $this->assertSame('cc-by', $persisted->license);
        $this->assertFalse(property_exists($persisted->metadata->site, 'version'));
        $this->assertSame('https://new.example.com', $persisted->metadata->site->domain);
        $this->assertSame(array('hax', 'test'), $persisted->metadata->site->tags);
        $this->assertSame('item-uuid-1', $persisted->metadata->site->homePageId);
        $this->assertSame('--simple-colors-default-theme-grey-7', $persisted->metadata->theme->variables->cssVariable);
        $this->assertSame('expert', $persisted->metadata->platform->audience);
        $this->assertSame('Test Author', $persisted->metadata->author->name);
    }

    // the legacy form payload, with the given changes merged in per block
    private function legacyPayload(array $changes): array
    {
        $manifest = array(
            'site' => array(
                'manifest-title' => 'Legacy Form Title',
                'manifest-description' => 'Legacy description',
                'manifest-metadata-site-domain' => '',
                'manifest-metadata-site-logo' => '',
                'manifest-metadata-site-tags' => '',
                'manifest-metadata-site-homePageId' => 'item-uuid-1',
            ),
            'theme' => array(
                'manifest-metadata-theme-variables-cssVariable' => 'grey',
                'manifest-metadata-theme-variables-icon' => 'icons:save',
            ),
            'author' => array(
                'manifest-license' => 'by-sa',
                'manifest-metadata-author-name' => '',
                'manifest-metadata-author-email' => '',
                'manifest-metadata-author-image' => '',
                'manifest-metadata-author-socialLink' => '',
            ),
            'seo' => array(),
        );
        foreach ($changes as $block => $fields) {
            $manifest[$block] = array_merge($manifest[$block], $fields);
        }
        return array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'haxcms_form_id' => 'site-manifest',
            'haxcms_form_token' => 'form-token',
            'manifest' => $manifest,
        );
    }

    // a new domain goes in the site's own CNAME, as haxcms-nodejs writes it;
    // it used to land in the shared sites folder
    public function testSaveManifestWritesANewDomainToTheSitesOwnCname(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = $this->legacyPayload(array(
            'site' => array('manifest-domain' => 'https://course.example.org'),
        ));
        $result = $this->ops->saveManifest();
        $this->assertSame('https://course.example.org', $result->metadata->site->domain);
        $this->assertSame(
            'https://course.example.org',
            file_get_contents($this->tmpRoot . '/' . $this->siteName . '/CNAME')
        );
        $this->assertFileDoesNotExist($this->tmpRoot . '/CNAME');
        $this->assertFileDoesNotExist($this->tmpRoot . '//CNAME');
    }

    public function testSaveManifestKeepsTheOptionalAuthorFields(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->ops->params = $this->legacyPayload(array(
            'author' => array(
                'manifest-metadata-author-socialLink2' => 'https://social.example.org/me',
                'manifest-metadata-author-phone' => '555-0100',
                'manifest-metadata-author-location' => 'State College, PA',
                'manifest-metadata-author-website' => 'https://example.org',
                'manifest-metadata-author-website2' => 'javascript:alert(1)',
            ),
        ));
        $result = $this->ops->saveManifest();
        $author = $result->metadata->author;
        $this->assertSame('https://social.example.org/me', $author->socialLink2);
        $this->assertSame('555-0100', $author->phone);
        $this->assertSame('State College, PA', $author->location);
        $this->assertSame('https://example.org', $author->website);
        // a script URL is never kept
        $this->assertSame('', $author->website2);
    }

    // a home page that is not a page of the site clears the setting, in both
    // places older saves wrote it
    public function testSaveManifestClearsAHomePageThatIsNotAPage(): void
    {
        $this->haxcms->validRequestToken = true;
        $site = $this->haxcms->loadedSite;
        $site->manifest->metadata->site->homePageId = 'item-uuid-1';
        $site->manifest->metadata->site->settings = (object) array('homePageId' => 'item-uuid-1');
        $site->manifest->save(false);
        $this->ops->params = $this->legacyPayload(array(
            'site' => array('manifest-metadata-site-homePageId' => 'no-such-page'),
        ));
        $result = $this->ops->saveManifest();
        $this->assertFalse(property_exists($result->metadata->site, 'homePageId'));
        $this->assertFalse(property_exists($result->metadata->site->settings, 'homePageId'));
        $persisted = json_decode(file_get_contents($this->siteJsonPath()));
        $this->assertFalse(property_exists($persisted->metadata->site, 'homePageId'));
    }

    // haxtheweb/issues#3535: the HAX network bar is one site setting, which
    // a deployment has to turn on (config.json networkBar.enabled)
    private function networkBarPayload($value): array
    {
        return array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'manifest' => array(
                'site' => array('manifest-title' => 'Network site'),
                'seo' => array('manifest-metadata-site-settings-networkBar' => $value),
            ),
        );
    }

    public function testNetworkBarSettingIsRefusedWithNothingWrittenWhenTheDeploymentHasNotTurnedItOn(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->haxcms->networkBarEnabled = false;
        $before = file_get_contents($this->siteJsonPath());
        $this->ops->params = $this->networkBarPayload(true);
        $result = $this->ops->saveManifest();
        $this->assertSame(403, $result['__failed']['status']);
        $this->assertSame('The HAX network bar setting is disabled for this site', $result['__failed']['message']);
        $this->assertSame($before, file_get_contents($this->siteJsonPath()));
    }

    public function testNetworkBarSettingIsStoredAsASiteSetting(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->haxcms->networkBarEnabled = true;
        $this->ops->params = $this->networkBarPayload(true);
        $result = $this->ops->saveManifest();
        $this->assertTrue($result->metadata->site->settings->networkBar);
        $persisted = json_decode(file_get_contents($this->siteJsonPath()));
        $this->assertTrue($persisted->metadata->site->settings->networkBar);
    }

    public function testTurningTheNetworkBarOffAlsoRemovesTheOlderThemeVariable(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->haxcms->networkBarEnabled = true;
        $site = $this->haxcms->loadedSite;
        $site->manifest->metadata->theme = (object) array(
            'element' => 'ecosystem-theme',
            'variables' => (object) array('network' => 'hax', 'networkCurrent' => 'cloud', 'palette' => 2),
        );
        $site->manifest->save(false);
        $this->ops->params = $this->networkBarPayload(false);
        $result = $this->ops->saveManifest();
        $this->assertFalse($result->metadata->site->settings->networkBar);
        $persisted = json_decode(file_get_contents($this->siteJsonPath()));
        $this->assertFalse($persisted->metadata->site->settings->networkBar);
        $this->assertEquals(
            (object) array('networkCurrent' => 'cloud', 'palette' => 2),
            $persisted->metadata->theme->variables
        );
    }

    public function testADetailsSaveWithoutTheNetworkBarFieldNeverNeedsTheDeploymentSwitch(): void
    {
        $this->haxcms->validRequestToken = true;
        $this->haxcms->networkBarEnabled = false;
        $site = $this->haxcms->loadedSite;
        $site->manifest->metadata->theme = (object) array('variables' => (object) array('network' => 'hax'));
        $site->manifest->save(false);
        $this->ops->params = array(
            'site_token' => 'good',
            'site' => array('name' => $this->siteName),
            'manifest' => array('site' => array('manifest-title' => 'Just a title')),
        );
        $result = $this->ops->saveManifest();
        $this->assertSame('Just a title', $result->title);
        $persisted = json_decode(file_get_contents($this->siteJsonPath()));
        $this->assertSame('hax', $persisted->metadata->theme->variables->network);
    }

    public function testStripPublicVersionRemovesVersionsOlderSavesWrote(): void
    {
        $manifest = json_decode('{"metadata":{"site":{"name":"s","version":"26.8.1"},"build":{"structure":"course","type":"docx import","version":"26.8.1"}}}');
        Operations::stripPublicVersion($manifest);
        $this->assertFalse(property_exists($manifest->metadata->site, 'version'));
        $this->assertFalse(property_exists($manifest->metadata->build, 'version'));
        // provenance the editor still uses is kept
        $this->assertSame('docx import', $manifest->metadata->build->type);
        $this->assertSame('s', $manifest->metadata->site->name);
        // tolerates manifests without those blocks
        Operations::stripPublicVersion(json_decode('{"metadata":{}}'));
        Operations::stripPublicVersion(null);
    }
}

/**
 * HAXCMSSite test subclass that no-ops the git/twig collaborators while
 * keeping the real manifest load + JSONOutlineSchema::save. This lets
 * Operations::saveManifest's mutation+persistence logic run for real against
 * a temp fixture without a git binary or twig template tree.
 */
class OperationsTestSite extends HAXCMSSite
{
    public $gitCommits = array();
    public $rebuiltManagedFiles = false;
    public $updatedAlternateFormats = false;

    public function gitCommit($msg = 'Committed changes')
    {
        $this->gitCommits[] = $msg;
        return true;
    }

    public function rebuildManagedFiles($templates = array())
    {
        $this->rebuiltManagedFiles = true;
        return null;
    }

    public function updateAlternateFormats($format = null)
    {
        $this->updatedAlternateFormats = true;
        return null;
    }
}
