<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/PageSaveSummary.php';

/**
 * The summary a content save (saveNode) commits with names what changed
 * (haxtheweb/issues#3542 B3): "Page content updated", "Page details
 * updated" or "Page content and details updated", then ": <title> (<id>)".
 * Same rule as haxcms-nodejs page-save-summary.test.cjs; the saveNode
 * route itself is covered in OperationsNodeOpsTest.
 */
class PageSaveSummaryTest extends TestCase
{
    public function testMissingAndEmptyFlagsReadAsNotSetAndPublishedReadsAsOn(): void
    {
        $bare = (object) array('title' => 'A', 'slug' => 'a', 'metadata' => new stdClass());
        $explicit = (object) array('title' => 'A', 'slug' => 'a', 'metadata' => (object) array(
            'published' => true, 'hideInMenu' => false, 'locked' => false, 'tags' => array(), 'overridePathauto' => false,
        ));
        $this->assertSame(PageSaveSummary::detailsSnapshot($bare, false), PageSaveSummary::detailsSnapshot($explicit, false));
        $this->assertNotSame(
            PageSaveSummary::detailsSnapshot($bare, false),
            PageSaveSummary::detailsSnapshot((object) array('title' => 'A', 'slug' => 'a', 'metadata' => (object) array('published' => false)), false)
        );
    }

    public function testTheDescriptionCountsOnlyWhenTheSaveSendsOne(): void
    {
        $x = (object) array('title' => 'A', 'description' => 'x');
        $y = (object) array('title' => 'A', 'description' => 'y');
        $this->assertSame(PageSaveSummary::detailsSnapshot($x, false), PageSaveSummary::detailsSnapshot($y, false));
        $this->assertNotSame(PageSaveSummary::detailsSnapshot($x, true), PageSaveSummary::detailsSnapshot($y, true));
    }

    public function testTheSummaryNamesWhatChanged(): void
    {
        $page = (object) array('title' => 'T', 'id' => 'i');
        $this->assertSame('Page content updated: T (i)', PageSaveSummary::summary($page, 'a', 'a', true));
        $this->assertSame('Page content updated: T (i)', PageSaveSummary::summary($page, 'a', 'a', false));
        $this->assertSame('Page details updated: T (i)', PageSaveSummary::summary($page, 'a', 'b', false));
        $this->assertSame('Page content and details updated: T (i)', PageSaveSummary::summary($page, 'a', 'b', true));
    }
}
