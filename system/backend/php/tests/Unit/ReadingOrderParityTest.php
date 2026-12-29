<?php
use PHPUnit\Framework\TestCase;

/**
 * The order a reader meets pages in: top-level pages by order, each followed
 * by its sub-pages. haxcms-nodejs reads the same vectors
 * (test/fixtures/reading-order-vectors.json, test/unit/reading-order-parity.test.cjs).
 */
class ReadingOrderParityTest extends TestCase
{
    private function items(array $rows): array
    {
        $items = array();
        foreach ($rows as $row) {
            $items[] = (object) $row;
        }
        return $items;
    }

    private function ids(array $items): array
    {
        return array_map(function ($item) {
            return (string) $item->id;
        }, $items);
    }

    public function testReadingOrderMatchesTheSharedVectors(): void
    {
        $data = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/reading-order-vectors.json'), true);
        $this->assertGreaterThanOrEqual(10, count($data['vectors']));
        foreach ($data['vectors'] as $vector) {
            $sorted = JSONOutlineSchema::readingOrder($this->items($vector['items']));
            $this->assertSame($vector['expected'], $this->ids($sorted), $vector['name']);
        }
    }

    public function testReadingOrderLeavesTheStoredItemsAsTheyWere(): void
    {
        $items = $this->items(array(
            array('id' => 'b', 'parent' => null, 'order' => 1),
            array('id' => 'kid', 'parent' => 'b', 'order' => 0),
            array('id' => 'a', 'parent' => null, 'order' => 0),
        ));
        $this->assertSame(array('a', 'b', 'kid'), $this->ids(JSONOutlineSchema::readingOrder($items)));
        $this->assertSame(array('b', 'kid', 'a'), $this->ids($items));
    }

    public function testReadingOrderTakesADeepOutlineAndOddInput(): void
    {
        $rows = array();
        for ($i = 0; $i < 20000; $i++) {
            $rows[] = array('id' => 'p' . $i, 'parent' => $i === 0 ? null : 'p' . ($i - 1), 'order' => 0);
        }
        $sorted = JSONOutlineSchema::readingOrder($this->items($rows));
        $this->assertCount(20000, $sorted);
        $this->assertSame('p19999', $sorted[19999]->id);
        $this->assertSame(array(), JSONOutlineSchema::readingOrder(null));
        $this->assertSame(array(), JSONOutlineSchema::readingOrder(array('not a page', 5, null)));
    }
}
