<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/FaultInjectionTestSupport.php';

/**
 * An outline save lets go of the copies of the pages it does not need
 * (haxtheweb/issues#3261). What it must never do is let go of the outline it
 * is saving, or read a request differently because it was read more cheaply.
 */
final class OutlineSaveMemoryTest extends FaultInjectionTestCase
{
    private function save($routed): array
    {
        $items = array();
        foreach (array('a' => 'A renamed', 'b' => 'B', 'c' => 'C') as $id => $title) {
            $items[] = array('id' => $id, 'title' => $title, 'parent' => null, 'indent' => 0, 'order' => count($items), 'metadata' => array());
        }
        $this->haxcms->safePost = array('items' => $items, 'kept' => 'yes');
        $_POST = array('items' => $items, 'kept' => 'yes');
        $context = $this->context(array('items' => $items), 'PATCH', 'site/outline');
        $context->site = $routed;
        return $this->request('siteMutation.php', $context);
    }

    private function savedTitles(): array
    {
        return array_column(json_decode($this->siteJsonBytes(), true)['items'], 'title', 'id');
    }

    public function testTheRoutersCopyIsLetGoAndTheSaveIsComplete(): void
    {
        $routed = $this->loadSite();
        $this->loadSite();
        $res = $this->save($routed);
        $this->assertSame(200, $res['status'], $res['raw']);
        $this->assertSame(array('a' => 'A renamed', 'b' => 'B', 'c' => 'C'), $this->savedTitles());
        $this->assertSame(array(), $routed->manifest->items);
        $this->assertSame(array('kept' => 'yes'), $_POST);
        $this->assertSame(array('kept' => 'yes'), $this->haxcms->safePost);
    }

    /** the outline being saved is the one the router loaded: nothing is let go */
    public function testTheOutlineBeingSavedIsNeverEmptied(): void
    {
        $res = $this->save($this->haxcms->loadedSite);
        $this->assertSame(200, $res['status'], $res['raw']);
        $this->assertSame(array('a' => 'A renamed', 'b' => 'B', 'c' => 'C'), $this->savedTitles());
    }

    protected function tearDown(): void
    {
        $_POST = array();
        parent::tearDown();
    }

    public static function objectItems(): array
    {
        return array(
            'an object' => array('{"items":{"0":{"id":"a"}}}', true),
            'an empty object' => array('{"items":{}}', true),
            'with white space' => array("{\"items\" :\n\t{}}", true),
            'escaped key' => array('{"\\u0069tems":{}}', true),
            'escaped key, upper case hex' => array('{"ite\\u006Ds":{}}', true),
            'sent twice, the object last' => array('{"items":[],"items":{}}', true),
            'a list' => array('{"items":[{"id":"a","title":"x"}]}', false),
            'other escapes' => array('{"items":[{"title":"caf\\u00e9 \\n"}]}', false),
        );
    }

    #[DataProvider('objectItems')]
    public function testItemsSentAsAnObjectAreNeverMissed(string $raw, bool $expected): void
    {
        $this->assertSame($expected, SiteRouteUtils::itemsMayBeObject($raw));
    }

    public function testAPageIsReadWithoutBeingKept(): void
    {
        $site = $this->loadSite();
        $page = $site->manifest->items[0];
        $file = $this->siteDir() . '/' . $page->location;
        $this->assertSame(file_get_contents($file), $site->readPageContent($page));
        file_put_contents($file, '<p>changed since</p>');
        $this->assertSame('<p>changed since</p>', $site->readPageContent($page));
        $this->assertSame('', $site->readPageContent((object) array('location' => '../site.json')));
        $this->assertSame('', $site->readPageContent((object) array('location' => 'pages/none/index.html')));
        $this->assertSame('', $site->readPageContent((object) array()));
    }
}
