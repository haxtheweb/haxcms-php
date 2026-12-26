<?php
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/OperationsTestHaxcms.php';
require_once __DIR__ . '/SiteRoutesTestHelpers.php';
require_once __DIR__ . '/../../lib/FileFolderOperations.php';

/**
 * haxtheweb/issues#3525: folders under a site's files/. Listing a folder,
 * making, renaming and deleting folders, and moving files, with what names a
 * moved file (pages, page and site metadata, regions, theme settings, slide
 * decks) changed in the same commit, left alone, or only reported. Through the
 * routes, against a real site folder.
 *
 * Parity: haxcms-nodejs test/unit/file-folders.test.cjs carries the same
 * scenarios.
 */
class FileFoldersTest extends TestCase
{
    private $savedHaxcms;
    private $haxcms;
    private $tmpRoot;
    private $siteName = 'folders-site';
    private $commits = array();

    protected function setUp(): void
    {
        $this->savedHaxcms = $GLOBALS['HAXCMS'] ?? null;
        putenv('HAXCMS_PLUGINS=off');
        $_GET = array();
        $dirName = 'fixtures_folders_' . bin2hex(random_bytes(6));
        $this->tmpRoot = HAXCMS_ROOT . '/' . $dirName;
        $this->haxcms = new FileFoldersTestHaxcms();
        $this->haxcms->configDirectory = $this->tmpRoot . '/_config';
        $this->haxcms->validRequestToken = true;
        $this->haxcms->sitesDirectory = $dirName;
        mkdir($this->haxcms->configDirectory, 0777, true);
        $GLOBALS['HAXCMS'] = $this->haxcms;
        foreach (array(
            'files/a.txt' => 'aaaa',
            'files/b.txt' => 'bb',
            'files/media/c.txt' => 'ccc',
            'files/media/deep/d.txt' => 'd',
            'files/haxcms-managed/x.txt' => 'x',
        ) as $file => $text) {
            $this->write($file, $text);
        }
        $page = function ($id, $title, $html, $metadata = array()) {
            $this->write("pages/$id/index.html", $html);
            return array(
                'id' => $id, 'title' => $title, 'slug' => $id, 'location' => "pages/$id/index.html", 'parent' => null,
                'indent' => 0, 'order' => 0, 'description' => '', 'metadata' => (object) $metadata,
            );
        };
        $this->write('site.json', json_encode(array(
            'id' => '6f1c2a3b-4d5e-4f60-8a7b-9c0d1e2f3a4d', 'title' => 'Folders', 'author' => '', 'description' => '',
            'license' => 'by-sa',
            'metadata' => array(
                'site' => array('name' => $this->siteName, 'logo' => 'files/a.txt', 'settings' => array('pathauto' => false)),
                'platform' => array('features' => new stdClass()),
            ),
            'items' => array(
                $page('item-uses', 'Uses it', '<p><a href="files/a.txt?v=1#x">A</a> <a href="./files/media/c.txt">C</a> files/a.txt in text</p>', array('image' => 'files/a.txt')),
                $page('item-not', 'Does not', '<p><a href="files/b.txt">B</a></p>'),
            ),
        )));
    }

    protected function tearDown(): void
    {
        putenv('HAXCMS_PLUGINS');
        $_GET = array();
        if ($this->savedHaxcms !== null) {
            $GLOBALS['HAXCMS'] = $this->savedHaxcms;
        } else {
            unset($GLOBALS['HAXCMS']);
        }
        JosIndexStorage::removeTree($this->tmpRoot);
    }

    private function path($file)
    {
        return $this->tmpRoot . '/' . $this->siteName . '/' . $file;
    }

    private function write($file, $text)
    {
        if (!is_dir(dirname($this->path($file)))) {
            mkdir(dirname($this->path($file)), 0777, true);
        }
        file_put_contents($this->path($file), $text);
    }

    private function site()
    {
        $site = new FileFoldersTestSite();
        $site->load($this->tmpRoot, '/', $this->siteName);
        $this->haxcms->loadedSite = $site;
        return $site;
    }

    private function readSite()
    {
        return json_decode(file_get_contents($this->path('site.json')));
    }

    private function content($id)
    {
        return file_get_contents($this->path("pages/$id/index.html"));
    }

    private function uuidOf($file)
    {
        $store = new FilesDataStore($this->site());
        $store->reconcileMissingFromDisk();
        $record = $store->getByPath($file);
        return $record ? $record['uuid'] : '';
    }

    /** @return array{0: int, 1: array} the status and data a route answers */
    private function call($file, $method, array $body = array(), array $query = array(), array $params = array())
    {
        $_GET = $query;
        // each call is a request of its own, with nothing kept from the last
        foreach (array('item-uses', 'item-not') as $id) {
            $this->haxcms->staticCache("getPageContentpages/$id/index.html", null, true);
        }
        $site = $this->site();
        $context = new FileFoldersTestContext($site);
        $context->apiBasePath = '/x/api';
        $context->routeSuffix = 'v1/folders';
        $context->setRouteParams($params);
        $context->auth = array('authenticated' => true, 'userName' => 'test-user');
        $context->testBody = $body;
        $context->method = $method;
        $result = invokeSiteRouteHandler($file, $context);
        $_GET = array();
        $this->commits = $site->gitCommits;
        return array($result['data']['status'], $result['data']['data']);
    }

    private function folders($method, array $body = array(), array $query = array())
    {
        return $this->call('folders.php', $method, $body, $query);
    }

    private function listing($folder = null)
    {
        return $this->call('files.php', 'GET', array(), $folder === null ? array() : array('folder' => $folder))[1];
    }

    private function move($uuids, $folder, array $more = array())
    {
        return $this->folders('PATCH', array('operation' => 'move-files', 'files' => $uuids, 'folder' => $folder) + $more);
    }

    public function testAFolderNameFollowsOneRuleSaidInPlainWords(): void
    {
        foreach (array('', 'files', 'media', 'files/media/2026', '/a/b/', 'A.b_c-1') as $good) {
            $this->assertSame('', FileFolders::folderProblem($good), $good);
        }
        foreach (array(
            array('.hidden', FileFolders::NAME_RULE), array('a b', FileFolders::NAME_RULE), array('a//b', FileFolders::NAME_RULE),
            array('../x', FileFolders::NAME_RULE), array('a/..', FileFolders::NAME_RULE), array('a\\b', FileFolders::NAME_RULE),
            array("a\n", ''), array(5, FileFolders::NAME_RULE), array('haxcms-managed/x', FileFolders::KEPT),
            array(str_repeat('x', 65), FileFolders::TOO_LONG), array('a/b/c/d/e/f/g/h/i', FileFolders::TOO_DEEP),
        ) as $case) {
            $this->assertSame($case[1], FileFolders::folderProblem($case[0]), json_encode($case[0]));
        }
        // the words haxcms-nodejs uses, whose message codes translate them
        $codes = file_get_contents(__DIR__ . '/../../lib/haxcms-api-codes.json');
        foreach (json_decode($codes)->codes as $code) {
            if ($code->code === 'FOLDER_NAME_INVALID') {
                $this->assertSame($code->en, FileFolders::NAME_RULE . '.');
            }
        }
    }

    public function testListingTheWholeSiteOrOneFolder(): void
    {
        $all = $this->listing();
        $this->assertSame(
            array('files/a.txt', 'files/b.txt', 'files/media/c.txt', 'files/media/deep/d.txt'),
            array_column($all['files'], 'path')
        );
        $this->assertArrayNotHasKey('folders', $all);
        $top = $this->listing('');
        $this->assertSame('files', $top['folder']);
        $this->assertSame(array('a.txt', 'b.txt'), array_column($top['files'], 'name'));
        $this->assertSame(array(array(
            'path' => 'files/media', 'name' => 'media', 'parent' => 'files', 'files' => 2, 'folders' => 1, 'size' => 4,
        )), $top['folders']);
        $media = $this->listing('files/media');
        $this->assertSame(array('c.txt'), array_column($media['files'], 'name'));
        $this->assertSame(array('deep'), array_column($media['folders'], 'name'));
        $this->assertSame(array('files/media', 'files/media/deep'), array_column($this->folders('GET')[1]['folders'], 'path'));
        foreach (array('nowhere' => 404, '../pages' => 404, 'haxcms-managed' => 400, 'a.txt' => 404) as $folder => $status) {
            $this->assertSame($status, $this->call('files.php', 'GET', array(), array('folder' => $folder))[0], $folder);
        }
    }

    public function testAFolderIsMadeRenamedAndDeletedOnlyWhenEmpty(): void
    {
        $made = $this->folders('POST', array('folder' => 'photos/2026'));
        $this->assertSame(200, $made[0], json_encode($made));
        $this->assertSame(array(
            'path' => 'files/photos/2026', 'name' => '2026', 'parent' => 'files/photos', 'files' => 0, 'folders' => 0, 'size' => 0,
        ), $made[1]['folder']);
        $this->assertSame(array('Folder added: files/photos/2026'), $this->commits);
        $this->assertFileExists($this->path('files/photos/2026/.gitkeep'));
        $this->assertCount(4, $this->listing()['files']);
        foreach (array(
            'photos/2026' => FileFolders::EXISTS, '' => FileFolders::NAME_RULE, 'bad name' => FileFolders::NAME_RULE,
            'a.txt' => FileFolders::FILE_EXISTS, 'a.txt/in' => FileFolders::FILE_EXISTS,
        ) as $folder => $message) {
            $this->assertSame(array(400, $message), $this->refusal($this->folders('POST', array('folder' => $folder))), $folder);
        }
        $c = $this->uuidOf('files/media/c.txt');
        $d = $this->uuidOf('files/media/deep/d.txt');
        $renamed = $this->folders('PATCH', array('operation' => 'rename', 'folder' => 'files/media', 'newName' => 'course-a'));
        $this->assertSame(200, $renamed[0], json_encode($renamed));
        $this->assertSame('files/course-a', $renamed[1]['folder']['path']);
        $this->assertSame(2, $renamed[1]['files']);
        $this->assertSame(array('Folder renamed: files/media -> files/course-a (1 page updated)'), $this->commits);
        $this->assertSame($c, $this->uuidOf('files/course-a/c.txt'));
        $this->assertSame($d, $this->uuidOf('files/course-a/deep/d.txt'));
        $this->assertSame(array(), $this->listing()['orphans']);
        $this->assertStringContainsString('href="./files/course-a/c.txt"', $this->content('item-uses'));
        foreach (array(
            array('course-a', 'photos', 400, FileFolders::EXISTS), array('course-a', 'x/y', 400, FileFolders::NAME_RULE),
            array('course-a', 'haxcms-managed', 400, FileFolders::KEPT), array('course-a', null, 400, FileFolders::NAME_RULE),
            array('', 'x', 400, FileFolders::TOP), array('gone', 'x', 404, FileFolders::MISSING),
        ) as $case) {
            $refused = $this->folders('PATCH', array('operation' => 'rename', 'folder' => $case[0], 'newName' => $case[1]));
            $this->assertSame(array($case[2], $case[3]), $this->refusal($refused));
        }
        $this->assertSame(array(409, FileFolders::FULL), $this->refusal($this->folders('DELETE', array(), array('folder' => 'photos'))));
        $gone = $this->folders('DELETE', array(), array('folder' => 'photos/2026'));
        $this->assertSame(array(200, array('folder' => 'files/photos/2026', 'deleted' => true)), $gone);
        $this->assertFileDoesNotExist($this->path('files/photos/2026'));
        $this->assertSame(400, $this->folders('DELETE', array(), array('folder' => ''))[0]);
    }

    private function refusal(array $answer)
    {
        return array($answer[0], $answer[1]['message']);
    }

    public function testAnOlderNameCanBeOpenedAndRenamedButNothingNewGoesIn(): void
    {
        $this->write('files/My Photos/e.txt', 'e');
        $this->assertCount(1, $this->listing('My Photos')['files']);
        $this->assertSame(400, $this->move(array($this->uuidOf('files/a.txt')), 'My Photos')[0]);
        $this->assertSame(200, $this->folders('PATCH', array('operation' => 'rename', 'folder' => 'My Photos', 'newName' => 'my-photos'))[0]);
        $this->assertCount(1, $this->listing('my-photos')['files']);
    }

    public function testMovingFilesChangesEverythingThatNamesThem(): void
    {
        $site = $this->site();
        $regions = new JosIndexStorage((new EntityRegistry($site))->getDefinition('region'), array('site' => $site));
        $regions->put(array(
            'id' => 'region-foot', 'title' => 'Footer', 'metadata' => array('region' => 'footer', 'visibility' => 'everywhere'),
            'content' => '<p><a href="files/a.txt">A</a></p>',
        ), array('scope' => 'site'));
        $settings = ThemeSettingsForm::storageFor($site);
        $settings->write('clean-one', array('values' => array('banner' => 'files/a.txt')));
        $this->write('files/decks/talk/deck.json', json_encode(array(
            'title' => 'talk', 'pptx' => 'files/a.txt', 'slides' => array(array('number' => 1, 'html' => '<img src="files/a.txt" alt="">')),
        )));
        $a = $this->uuidOf('files/a.txt');
        $b = $this->uuidOf('files/b.txt');
        $before = $this->content('item-uses');
        // first only what would change
        list($status, $seen) = $this->move(array($a, $b), 'new/place', array('preview' => true));
        $this->assertSame(200, $status, json_encode($seen));
        $this->assertSame(array(
            array('from' => 'files/a.txt', 'to' => 'files/new/place/a.txt'),
            array('from' => 'files/b.txt', 'to' => 'files/new/place/b.txt'),
        ), $seen['moves']);
        $this->assertSame(array(
            array('id' => 'item-uses', 'title' => 'Uses it', 'locked' => false),
            array('id' => 'item-not', 'title' => 'Does not', 'locked' => false),
        ), $seen['pages']);
        $this->assertSame(array(
            array('type' => 'site', 'id' => '', 'title' => ''),
            array('type' => 'region', 'id' => 'region-foot', 'title' => 'Footer'),
            array('type' => 'theme-settings', 'id' => 'clean-one', 'title' => ''),
            array('type' => 'deck', 'id' => 'files/decks/talk/deck.json', 'title' => ''),
        ), $seen['otherPlaces']);
        $this->assertFileDoesNotExist($this->path('files/new'));
        $this->assertSame($before, $this->content('item-uses'));
        $this->assertSame(array(), $this->commits);
        // then the move
        list($status, $done) = $this->move(array($a, $b), 'new/place');
        $this->assertSame(200, $status, json_encode($done));
        $this->assertSame(2, $done['pagesUpdated']);
        $this->assertSame(array('2 files moved to files/new/place (2 pages updated)'), $this->commits);
        $this->assertSame(array($a, $b), array_column($done['files'], 'uuid'));
        $this->assertSame(array('files/new/place/a.txt', 'files/new/place/b.txt'), array_column($done['files'], 'path'));
        $this->assertSame($a, $this->uuidOf('files/new/place/a.txt'));
        $html = $this->content('item-uses');
        $this->assertStringContainsString('href="files/new/place/a.txt?v=1#x"', $html);
        $this->assertStringContainsString('files/a.txt in text', $html);
        $manifest = $this->readSite();
        $this->assertSame('files/new/place/a.txt', $manifest->metadata->site->logo);
        $this->assertSame('files/new/place/a.txt', $manifest->items[0]->metadata->image);
        $this->assertContains($a, (array) $manifest->items[0]->metadata->files);
        $this->assertStringContainsString('files/new/place/a.txt', $regions->get('region-foot', array('scope' => 'site'))['content']);
        $saved = json_decode(json_encode($settings->read('clean-one')), true);
        $this->assertSame('files/new/place/a.txt', $saved['values']['banner']);
        $deck = json_decode(file_get_contents($this->path('files/decks/talk/deck.json')));
        $this->assertSame('files/new/place/a.txt', $deck->pptx);
        $this->assertStringContainsString('src="files/new/place/a.txt"', $deck->slides[0]->html);
    }

    public function testMovingCanLeaveWhatNamesTheFileAlone(): void
    {
        $html = $this->content('item-uses');
        list($status, $data) = $this->move(array($this->uuidOf('files/a.txt')), 'media', array('updateReferences' => false));
        $this->assertSame(200, $status);
        $this->assertFalse($data['referencesUpdated']);
        $this->assertSame(0, $data['pagesUpdated']);
        $this->assertSame(array('item-uses'), array_column($data['pages'], 'id'));
        $this->assertSame($html, $this->content('item-uses'));
        $this->assertSame('files/a.txt', $this->readSite()->metadata->site->logo);
    }

    public function testALockedPageOrATakenNameRefusesTheMove(): void
    {
        $json = $this->readSite();
        $json->items[0]->metadata->locked = true;
        $this->write('site.json', json_encode($json));
        $a = $this->uuidOf('files/a.txt');
        $this->assertTrue($this->move(array($a), 'media', array('preview' => true))[1]['pages'][0]['locked']);
        list($status, $data) = $this->move(array($a), 'media');
        $this->assertSame(423, $status);
        $this->assertSame('locked', $data['reason']);
        $this->assertSame(array(array('id' => 'item-uses', 'title' => 'Uses it')), $data['lockedPages']);
        $this->assertFileExists($this->path('files/a.txt'));
        // a move that writes no page is not held up by a lock
        $this->assertSame(200, $this->move(array($a), 'media', array('updateReferences' => false))[0]);
        $this->write('files/media/b.txt', 'other');
        list($status, $data) = $this->move(array($this->uuidOf('files/b.txt')), 'media');
        $this->assertSame(array(400, FileFolders::FILE_EXISTS, array('files/media/b.txt')), array($status, $data['message'], $data['conflicts']));
        // the same name from two folders
        $this->write('files/two/b.txt', 'bbbbbbb');
        $this->assertSame(400, $this->move(array($this->uuidOf('files/b.txt'), $this->uuidOf('files/two/b.txt')), 'elsewhere')[0]);
        $this->assertFileDoesNotExist($this->path('files/elsewhere'));
        foreach (array(array(), 'x', array('nope'), null) as $uuids) {
            $this->assertContains($this->move($uuids, 'media')[0], array(400, 404));
        }
    }

    public function testOneFileMovesThroughItsOwnAddress(): void
    {
        $a = $this->uuidOf('files/a.txt');
        $one = function ($body) use ($a) {
            return $this->call('filesMutation.php', 'PATCH', array('operation' => 'move') + $body, array(), array('fileUuid' => $a));
        };
        list($status, $data) = $one(array('folder' => 'media'));
        $this->assertSame(200, $status, json_encode($data));
        $this->assertSame('files/media/a.txt', $data['path']);
        $this->assertSame($a, $data['file']['uuid']);
        $this->assertSame(array('File moved: files/a.txt -> files/media/a.txt (1 page updated)'), $this->commits);
        list($status, $data) = $one(array('folder' => 'files/media'));
        $this->assertSame(array(200, array(), 'files/media/a.txt'), array($status, $data['moves'], $data['path']));
        $this->assertSame(array(), $this->commits);
        $back = $one(array('folder' => ''));
        $this->assertSame('files/a.txt', $back[1]['path'], json_encode($back));
        $this->assertStringContainsString('href="files/a.txt?v=1#x"', $this->content('item-uses'));
        $this->assertSame(400, $one(array())[0]);
    }

    public function testANewFileWhereAMovedOneWasGetsItsOwnId(): void
    {
        $a = $this->uuidOf('files/a.txt');
        $this->move(array($a), 'media');
        $this->write('files/a.txt', 'aaaa');
        $fresh = $this->uuidOf('files/a.txt');
        $this->assertNotSame($a, $fresh);
        $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $fresh);
        $this->assertSame($a, $this->uuidOf('files/media/a.txt'));
    }

    public function testALinkIsNeverFollowed(): void
    {
        mkdir($this->tmpRoot . '/outside');
        file_put_contents($this->tmpRoot . '/outside/secret.txt', 's');
        symlink($this->tmpRoot . '/outside', $this->path('files/link'));
        $this->assertSame(404, $this->call('files.php', 'GET', array(), array('folder' => 'link'))[0]);
        $this->assertSame(400, $this->move(array($this->uuidOf('files/a.txt')), 'link')[0]);
        $this->assertFileExists($this->path('files/a.txt'));
        $this->assertSame(400, $this->folders('POST', array('folder' => 'link/x'))[0]);
        $this->assertSame(404, $this->folders('DELETE', array(), array('folder' => 'link'))[0]);
        $this->assertFileExists($this->tmpRoot . '/outside/secret.txt');
    }

    public function testAMovedAddressIsChangedHoweverItWasWritten(): void
    {
        $moves = array('files/my folder/a b.png' => 'files/new/a b.png');
        foreach (array(
            'files/my folder/a b.png' => 'files/new/a%20b.png',
            './files/my%20folder/a%20b.png?x=1' => './files/new/a%20b.png?x=1',
            '/_sites/s/files/my%20folder/a%20b.png#t' => '/_sites/s/files/new/a%20b.png#t',
            'files%2Fmy%20folder%2Fa%20b.png' => 'files/new/a%20b.png',
            'files/my%20folder/a%20b.png 2x' => 'files/new/a%20b.png 2x',
            'https://example.com/files/my%20folder/a%20b.png' => 'https://example.com/files/my%20folder/a%20b.png',
        ) as $was => $is) {
            $this->assertSame($is, FileReferenceRewrite::rewriteValue($was, $moves)['value']);
        }
    }
}

/** HAXCMSSite double: records git commits; skips feed and managed-file rebuilds. */
class FileFoldersTestSite extends HAXCMSSite
{
    public $gitCommits = array();

    public function gitCommit($msg = 'Committed changes')
    {
        $this->gitCommits[] = $msg;
        return true;
    }

    public function rebuildManagedFiles($templates = array())
    {
        return null;
    }

    public function updateAlternateFormats($format = null)
    {
        return null;
    }

    public function writePageAlternateFormats($page, $htmlContent = '')
    {
        return null;
    }
}

/** A request whose body the test gives. */
class FileFoldersTestContext extends SiteApiRequestContext
{
    public $testBody = array();

    public function getBody()
    {
        return $this->testBody;
    }
}

class FileFoldersTestHaxcms extends OperationsTestHaxcms
{
    public $outlineSchema;

    public function __construct()
    {
        parent::__construct();
        $this->outlineSchema = new JSONOutlineSchema();
    }
}
