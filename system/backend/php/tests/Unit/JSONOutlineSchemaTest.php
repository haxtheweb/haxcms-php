<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Characterization tests for the JSONOutlineSchema outline data-model seam.
 *
 * Expected values come from the JSON Outline Schema spec: items carry id,
 * indent, location, slug, order, parent, title, description, metadata; add /
 * remove / update operate by id; orderTree produces parent-grouped, order-
 * sorted tree sequence; save/load round-trip through the filesystem.
 */
class JSONOutlineSchemaTest extends TestCase
{
    public function testNewItemHasSpecDefaults(): void
    {
        $jos = new JSONOutlineSchema();
        $item = $jos->newItem();
        $this->assertStringStartsWith('item-', $item->id);
        $this->assertSame(0, $item->indent);
        $this->assertSame('', $item->location);
        $this->assertSame('', $item->slug);
        $this->assertSame(0, $item->order);
        $this->assertNull($item->parent);
        $this->assertSame('New item', $item->title);
        $this->assertSame('', $item->description);
        $this->assertEquals(new stdClass(), $item->metadata);
    }

    /**
     * Loading again into the same outline gives exactly the file's pages.
     * The site API refreshes the outline this way after waiting for the
     * site write lock; a page another write removed must not linger (a
     * later save would write it back, duplicated).
     */
    public function testLoadingAgainKeepsOnlyThePagesTheFileLists(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'jos-reload-');
        $page = function ($id) {
            return array('id' => $id, 'indent' => 0, 'location' => 'pages/' . $id . '/index.html',
                'slug' => $id, 'order' => 0, 'parent' => null, 'title' => $id, 'description' => '',
                'metadata' => new stdClass());
        };
        try {
            file_put_contents($file, json_encode(array('id' => 's', 'title' => 'S',
                'items' => array($page('a'), $page('b'), $page('c')))));
            $jos = new JSONOutlineSchema();
            $jos->load($file);
            $this->assertCount(3, $jos->items);
            // another write deleted "b"
            file_put_contents($file, json_encode(array('id' => 's', 'title' => 'S',
                'items' => array($page('a'), $page('c')))));
            $jos->load($file);
            $ids = array();
            foreach ($jos->items as $item) {
                $ids[] = $item->id;
            }
            $this->assertSame(array('a', 'c'), $ids);
        } finally {
            @unlink($file);
        }
    }

    public function testConstructorHasSpecDefaults(): void
    {
        $jos = new JSONOutlineSchema();
        $this->assertNull($jos->file);
        $this->assertSame('New site', $jos->title);
        $this->assertSame('', $jos->author);
        $this->assertSame('by-sa', $jos->license);
        $this->assertSame([], $jos->items);
        $this->assertEquals(new stdClass(), $jos->metadata);
    }

    public function testAddItemReturnsCountAndIsRetrievableById(): void
    {
        $jos = new JSONOutlineSchema();
        $item = $jos->newItem();
        $item->id = 'abc';
        $item->title = 'First';
        $this->assertSame(1, $jos->addItem($item));
        $this->assertSame(1, count($jos->items));

        $item2 = $jos->newItem();
        $item2->id = 'def';
        $item2->title = 'Second';
        $this->assertSame(2, $jos->addItem($item2));

        $found = $jos->getItemById('abc');
        $this->assertNotFalse($found);
        $this->assertSame('First', $found->title);
        $this->assertFalse($jos->getItemById('missing'));
    }

    public function testRemoveItemReturnsItemAndRemovesIt(): void
    {
        $jos = new JSONOutlineSchema();
        $item = $jos->newItem();
        $item->id = 'x';
        $item->title = 'Remove me';
        $jos->addItem($item);

        $removed = $jos->removeItem('x');
        $this->assertNotFalse($removed);
        $this->assertSame('Remove me', $removed->title);
        $this->assertFalse($jos->getItemById('x'));
        $this->assertFalse($jos->removeItem('not-there'));
    }

    public function testUpdateItemOverwritesMatchingId(): void
    {
        $jos = new JSONOutlineSchema();
        $item = $jos->newItem();
        $item->id = 'y';
        $item->title = 'old';
        $jos->addItem($item);

        $updated = $jos->newItem();
        $updated->id = 'y';
        $updated->title = 'new';
        $this->assertTrue($jos->updateItem($updated));
        $this->assertSame('new', $jos->getItemById('y')->title);

        $ghost = $jos->newItem();
        $ghost->id = 'missing';
        $ghost->title = 'nope';
        $this->assertFalse($jos->updateItem($ghost));
    }

    public function testOrderTreeProducesParentGroupedOrderSequence(): void
    {
        // root: A(order=1), C(order=3); A has children D(order=1), B(order=2)
        // expected tree order: A, D, B, C
        $jos = new JSONOutlineSchema();
        $a = $jos->newItem(); $a->id = 'a'; $a->parent = ''; $a->order = 1; $a->title = 'A';
        $b = $jos->newItem(); $b->id = 'b'; $b->parent = 'a'; $b->order = 2; $b->title = 'B';
        $c = $jos->newItem(); $c->id = 'c'; $c->parent = ''; $c->order = 3; $c->title = 'C';
        $d = $jos->newItem(); $d->id = 'd'; $d->parent = 'a'; $d->order = 1; $d->title = 'D';
        $jos->addItem($a); $jos->addItem($b); $jos->addItem($c); $jos->addItem($d);

        $ordered = $jos->orderTree($jos->items);
        $ids = array_map(function ($i) { return $i->id; }, $ordered);
        $this->assertSame(['a', 'd', 'b', 'c'], $ids);
    }

    public function testSaveAndLoadRoundTripThroughFilesystem(): void
    {
        $tmp = sys_get_temp_dir() . '/jos_test_' . uniqid() . '.json';
        $jos = new JSONOutlineSchema();
        $jos->title = 'Round trip';
        $jos->author = 'tester';
        $item = $jos->newItem();
        $item->id = 'page-1';
        $item->title = 'Page One';
        $item->slug = 'page-1';
        $item->location = 'pages/page-1/index.html';
        $item->order = 1;
        $jos->addItem($item);
        $jos->file = $tmp;

        $written = $jos->save();
        $this->assertNotFalse($written);
        $this->assertFileExists($tmp);

        $reloaded = new JSONOutlineSchema();
        $this->assertTrue($reloaded->load($tmp));
        $this->assertSame('Round trip', $reloaded->title);
        $this->assertSame('tester', $reloaded->author);
        $this->assertSame(1, count($reloaded->items));
        $found = $reloaded->getItemById('page-1');
        $this->assertNotFalse($found);
        $this->assertSame('Page One', $found->title);
        $this->assertSame('page-1', $found->slug);
        $this->assertSame('pages/page-1/index.html', $found->location);

        unlink($tmp);
    }

    public function testAddItemKeepsNullParent(): void
    {
        $jos = new JSONOutlineSchema();
        $item = $jos->newItem();
        $item->id = 'root';
        $item->parent = null;
        $jos->addItem($item);
        $this->assertNull($jos->getItemById('root')->parent);
        $child = $jos->newItem();
        $child->id = 'child';
        $child->parent = 'root';
        $jos->addItem($child);
        $this->assertSame('root', $jos->getItemById('child')->parent);
    }

    public function testNormalizeItemValuesWritesCanonicalTypes(): void
    {
        $item = new JSONOutlineSchemaItem();
        $item->parent = '';
        $item->indent = '2';
        $item->order = '3';
        $item->metadata = (object) array(
            'published' => '1',
            'hideInMenu' => '',
            'locked' => '0',
            'created' => '1422799200',
            'updated' => 1422799201,
            'tags' => 'intro, welcome,,intro',
            'relatedItems' => 'item-b',
            'icon' => 'icons:book',
        );
        $out = JSONOutlineSchema::normalizeItemValues($item);
        $this->assertNull($out->parent);
        $this->assertSame(2, $out->indent);
        $this->assertSame(3, $out->order);
        $this->assertTrue($out->metadata->published);
        $this->assertFalse($out->metadata->hideInMenu);
        $this->assertFalse($out->metadata->locked);
        $this->assertSame(1422799200, $out->metadata->created);
        $this->assertSame(1422799201, $out->metadata->updated);
        $this->assertSame(array('intro', 'welcome'), $out->metadata->tags);
        $this->assertSame(array('item-b'), $out->metadata->relatedItems);
        $this->assertSame('icons:book', $out->metadata->icon);
    }

    public function testNormalizeItemValuesPreservesFlagMeaning(): void
    {
        $cases = array(
            // value => [published, hideInMenu]
            array('', true, false),
            array('0', false, false),
            array('false', false, false),
            array(0, false, false),
            array(1, true, true),
            array('true', true, true),
            array(null, true, false),
            array(false, false, false),
            array(true, true, true),
        );
        foreach ($cases as $case) {
            $item = new JSONOutlineSchemaItem();
            $item->metadata = (object) array('published' => $case[0], 'hideInMenu' => $case[0]);
            $out = JSONOutlineSchema::normalizeItemValues($item);
            $this->assertSame($case[1], $out->metadata->published, 'published for ' . var_export($case[0], true));
            $this->assertSame($case[2], $out->metadata->hideInMenu, 'hideInMenu for ' . var_export($case[0], true));
        }
        // absent flags stay absent
        $item = new JSONOutlineSchemaItem();
        $out = JSONOutlineSchema::normalizeItemValues($item);
        $this->assertFalse(property_exists($out->metadata, 'published'));
    }

    public function testSaveWritesCanonicalTypes(): void
    {
        $tmp = sys_get_temp_dir() . '/jos_canon_' . uniqid() . '.json';
        $jos = new JSONOutlineSchema();
        $jos->metadata = (object) array('site' => (object) array('tags' => 'a, b', 'created' => '1422799200'));
        $item = $jos->newItem();
        $item->id = 'p1';
        $item->parent = '';
        $item->order = '0';
        $item->indent = '0';
        $item->metadata = (object) array('published' => '1', 'tags' => 'x');
        $jos->addItem($item);
        $jos->file = $tmp;
        $this->assertNotFalse($jos->save());
        $raw = json_decode(file_get_contents($tmp), true);
        $this->assertNull($raw['items'][0]['parent']);
        $this->assertSame(0, $raw['items'][0]['order']);
        $this->assertSame(0, $raw['items'][0]['indent']);
        $this->assertTrue($raw['items'][0]['metadata']['published']);
        $this->assertSame(array('x'), $raw['items'][0]['metadata']['tags']);
        $this->assertSame(array('a', 'b'), $raw['metadata']['site']['tags']);
        $this->assertSame(1422799200, $raw['metadata']['site']['created']);
        unlink($tmp);
    }

    public function testLoadReturnsFalseForMissingFile(): void
    {
        $jos = new JSONOutlineSchema();
        $this->assertFalse($jos->load('/nonexistent/path/site.json'));
    }

    public function testGetItemKeyByIdReturnsArrayKey(): void
    {
        $jos = new JSONOutlineSchema();
        $item = $jos->newItem();
        $item->id = 'k';
        $jos->addItem($item);
        $this->assertSame(0, $jos->getItemKeyById('k'));
        $this->assertFalse($jos->getItemKeyById('nope'));
    }

    public static function licenseProvider(): array
    {
        return [
            'by-sa default' => ['by-sa', 'Creative Commons: Attribution Share a like'],
            'by' => ['by', 'Creative Commons: Attribution'],
            'cc0' => ['cc0', 'Public domain: CC0 1.0 Universal'],
            'mit' => ['mit', 'Software: MIT License'],
            'unknown license empty' => ['not-a-license', []],
        ];
    }

    #[DataProvider('licenseProvider')]
    public function testGetLicenseDetails(string $license, $expectedNameOrEmpty): void
    {
        $jos = new JSONOutlineSchema();
        $jos->license = $license;
        $details = $jos->getLicenseDetails();
        if ($expectedNameOrEmpty === []) {
            $this->assertSame([], $details);
        } else {
            $this->assertSame($expectedNameOrEmpty, $details['name']);
        }
    }

    public function testGetLicenseDetailsAllReturnsFullMap(): void
    {
        $jos = new JSONOutlineSchema();
        $all = $jos->getLicenseDetails(true);
        $this->assertArrayHasKey('by', $all);
        $this->assertArrayHasKey('by-sa', $all);
        $this->assertArrayHasKey('by-nc-nd', $all);
        $this->assertCount(20, $all);
        $this->assertSame('public-domain', $all['cc0']['group']);
    }

    /**
     * When the page with the lowest order is a sub-page, orderTree() used to
     * place it twice (!array_search() read its index 0 as "not placed"),
     * fail its own count check and return the items sorted only by order.
     * It returns the tree order, the same as the NodeJS backend for the same
     * items (haxcms-nodejs test/unit/json-outline-schema-order-tree.test.cjs).
     */
    /**
     * A page whose order is missing or not a number sorts as order 0, the same
     * as in haxcms-nodejs: both read tests/fixtures/outline-order-vectors.json.
     */
    public function testOrderValueAndOrderTreeMatchTheSharedVectors(): void
    {
        $vectors = json_decode(file_get_contents(dirname(__DIR__) . '/fixtures/outline-order-vectors.json'), true);
        foreach ($vectors['orderValues'] as $case) {
            $this->assertEquals($case['value'], JSONOutlineSchema::orderValue($case['input']), json_encode($case['input']));
        }
        $this->assertGreaterThanOrEqual(100, count($vectors['trees']));
        foreach ($vectors['trees'] as $tree) {
            $jos = new JSONOutlineSchema();
            foreach ($tree['items'] as $row) {
                $item = $jos->newItem();
                $item->id = $row['id'];
                $item->parent = $row['parent'];
                if (array_key_exists('order', $row)) {
                    $item->order = $row['order'];
                } else {
                    unset($item->order);
                }
                $jos->addItem($item);
            }
            $ids = array_map(function ($i) { return $i->id; }, $jos->orderTree($jos->items));
            $this->assertSame($tree['orderedIds'], $ids, json_encode($tree['items']));
        }
    }

    public function testOrderTreeWhenTheFirstPageIsASubPage(): void
    {
        $jos = new JSONOutlineSchema();
        $make = function ($id, $parent, $order) use ($jos) {
            $item = $jos->newItem();
            $item->id = $id;
            $item->parent = $parent;
            $item->order = $order;
            $jos->addItem($item);
        };
        $make('p', null, 1);
        $make('c', 'p', 0);
        $make('d', 'r', 1);
        $make('r', null, 0);
        $ids = array_map(function ($i) { return $i->id; }, $jos->orderTree($jos->items));
        $this->assertSame(array('c', 'r', 'd', 'p'), $ids);
        // and the manifest itself is left as it was
        $this->assertSame(array('p', 'c', 'd', 'r'), array_map(function ($i) { return $i->id; }, $jos->items));
    }
    // =========================================================================
    // top-level keys survive load + save (haxcms-nodejs parity,
    // haxtheweb/issues#3292)
    // =========================================================================

    private function tempManifest(array $data): string
    {
        $tmp = sys_get_temp_dir() . '/jos_toplevel_' . uniqid() . '.json';
        file_put_contents($tmp, json_encode($data));
        return $tmp;
    }

    public function testLocationAndEveryTopLevelKeyRoundTripInKeyOrder(): void
    {
        $tmp = $this->tempManifest(array(
            'location' => '/sites/demo/index.html',
            'license' => 'by',
            'id' => 'site-uuid',
            'title' => 'Demo',
            'author' => 'Ada',
            'description' => 'About',
            'metadata' => array('site' => array('name' => 'demo')),
            'items' => array(),
        ));
        try {
            $jos = new JSONOutlineSchema();
            $this->assertTrue($jos->load($tmp));
            $jos->save();
            $raw = json_decode(file_get_contents($tmp), true);
            // same key order haxcms-nodejs writes
            $this->assertSame(
                array('id', 'title', 'author', 'description', 'license', 'metadata', 'items', 'location'),
                array_keys($raw)
            );
            $this->assertSame('/sites/demo/index.html', $raw['location']);
            $this->assertSame('site-uuid', $raw['id']);
            $this->assertSame('Demo', $raw['title']);
            $this->assertSame('Ada', $raw['author']);
            $this->assertSame('About', $raw['description']);
            $this->assertSame('by', $raw['license']);
            // a second load + save is byte-stable
            $first = file_get_contents($tmp);
            $again = new JSONOutlineSchema();
            $again->load($tmp);
            $again->save();
            $this->assertSame($first, file_get_contents($tmp));
        } finally {
            @unlink($tmp);
        }
    }

    public function testSiteJsonWithoutLocationWritesNull(): void
    {
        $tmp = $this->tempManifest(array('id' => 'x', 'title' => 'T', 'items' => array()));
        try {
            $jos = new JSONOutlineSchema();
            $jos->load($tmp);
            $jos->save();
            $raw = json_decode(file_get_contents($tmp), true);
            $this->assertArrayHasKey('location', $raw);
            $this->assertNull($raw['location']);
        } finally {
            @unlink($tmp);
        }
    }

    public function testSiteJsonCannotRedirectTheSaveTarget(): void
    {
        $elsewhere = sys_get_temp_dir() . '/jos_elsewhere_' . uniqid() . '.json';
        $tmp = $this->tempManifest(array(
            'id' => 'x',
            'file' => $elsewhere,
            'unknownKey' => 'dropped',
            'items' => array(),
        ));
        try {
            $jos = new JSONOutlineSchema();
            $jos->load($tmp);
            $this->assertSame($tmp, $jos->file);
            $jos->save();
            $this->assertFileDoesNotExist($elsewhere);
            $raw = json_decode(file_get_contents($tmp), true);
            $this->assertArrayNotHasKey('unknownKey', $raw);
            $this->assertArrayNotHasKey('file', $raw);
        } finally {
            @unlink($tmp);
            @unlink($elsewhere);
        }
    }

    public function testNormalizeItemValuesStoresHideTitleAsBoolean(): void
    {
        // parity with haxcms-nodejs json-outline-schema.test.cjs
        $on = JSONOutlineSchema::normalizeItemValues((object) array('metadata' => (object) array('hideTitle' => '1')));
        $this->assertTrue($on->metadata->hideTitle);
        $off = JSONOutlineSchema::normalizeItemValues((object) array('metadata' => (object) array('hideTitle' => '')));
        $this->assertFalse($off->metadata->hideTitle);
        $absent = JSONOutlineSchema::normalizeItemValues((object) array('metadata' => new stdClass()));
        $this->assertFalse(property_exists($absent->metadata, 'hideTitle'));
    }

    public function testANewItemGetsAGeneratedIdAndAGivenIdIsKept(): void
    {
        $a = new JSONOutlineSchemaItem();
        $b = new JSONOutlineSchemaItem();
        $this->assertMatchesRegularExpression('/^item-[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $a->id);
        $this->assertNotSame($a->id, $b->id);
        $this->assertSame('item-given', (new JSONOutlineSchemaItem('item-given'))->id);
    }

    public function testLoadKeepsEveryIdFromSiteJsonIncludingAMissingOne(): void
    {
        $tmp = sys_get_temp_dir() . '/jos_ids_' . uniqid() . '.json';
        $item = function ($id) {
            $out = array('indent' => 0, 'location' => 'pages/x/index.html', 'slug' => 'x', 'order' => 0,
                'parent' => null, 'title' => 'X', 'description' => '', 'metadata' => new stdClass());
            if ($id !== null) {
                $out['id'] = $id;
            }
            return $out;
        };
        file_put_contents($tmp, json_encode(array('id' => 's', 'title' => 'S', 'author' => '', 'description' => '',
            'license' => '', 'metadata' => new stdClass(),
            'items' => array($item('item-a'), $item(7), $item(null)))));
        $jos = new JSONOutlineSchema();
        // a missing id reads as null (and PHP warns), never a made-up id
        $this->assertTrue(@$jos->load($tmp));
        unlink($tmp);
        $this->assertSame(array('item-a', '7', null), array_map(function ($i) {
            return $i->id;
        }, array_values($jos->items)));
    }
}
