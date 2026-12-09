<?php
/**
 * Templates carry the files they use (haxtheweb/issues#3499,
 * json-outline-schema ENTITIES.md "Templates carry the files they use").
 * Mirrors haxcms-nodejs test/unit/template-files.test.cjs.
 */
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/EntityRegistry.php';
require_once __DIR__ . '/../../lib/JosIndexStorage.php';
require_once __DIR__ . '/../../lib/TemplateFiles.php';

class TemplateFilesTest extends TestCase
{
    const CONTENT = '<p><img src="files/photos/cat.png" alt="Cat"></p>'
        . '<p><a href="./files/notes%20one.pdf">Notes</a></p>'
        . '<p><img srcset="files/photos/cat.png 1x, files/photos/cat@2x.png 2x" src="files/photos/cat.png" alt="Cat"></p>'
        . '<p><a href="files/../site.json">nope</a> <a href="files/missing.png">gone</a>'
        . ' <a href="https://example.com/files/x.png">away</a></p>';

    private $base;

    protected function setUp(): void
    {
        $this->base = sys_get_temp_dir() . '/hax-template-files-' . bin2hex(random_bytes(6));
        mkdir($this->base . '/_config', 0777, true);
    }

    protected function tearDown(): void
    {
        JosIndexStorage::removeTree($this->base);
    }

    private function site(array $files = array())
    {
        $dir = $this->base . '/sites/' . bin2hex(random_bytes(6));
        mkdir($dir . '/files', 0777, true);
        foreach ($files as $name => $bytes) {
            $file = $dir . '/files/' . $name;
            if (!is_dir(dirname($file))) {
                mkdir(dirname($file), 0777, true);
            }
            file_put_contents($file, $bytes);
        }
        return array('siteDirectory' => $dir, 'id' => bin2hex(random_bytes(8)));
    }

    private function storageOf($site)
    {
        $registry = new EntityRegistry($site);
        return new JosIndexStorage($registry->getDefinition('template'), array(
            'site' => $site,
            'systemDirectory' => $this->base . '/_config',
        ));
    }

    private static function plain($value)
    {
        return json_decode(json_encode($value), true);
    }

    public function testFilesNamesInAttributeValuesAndSrcsetCandidatesOnceEachInOrder(): void
    {
        $this->assertSame(
            array('photos/cat.png', 'notes one.pdf', 'photos/cat@2x.png', 'missing.png'),
            array_column(TemplateFiles::referencedFiles(self::CONTENT), 'rel')
        );
    }

    public function testCarriesTheFilesThatExistRecordsThemAndASaveKeepsTheList(): void
    {
        $site = $this->site(array('photos/cat.png' => 'cat', 'photos/cat@2x.png' => 'cat2x', 'notes one.pdf' => 'pdf'));
        $storage = $this->storageOf($site);
        $saved = $storage->put(array(
            'title' => 'Cats',
            'metadata' => array('files' => array(array('path' => 'files/forged.png', 'size' => 1))),
            'content' => self::CONTENT,
        ), array('scope' => 'site', 'create' => true));
        // a create never takes metadata.files from the body
        $this->assertArrayNotHasKey('files', self::plain($saved['metadata']) ?: array());
        $files = TemplateFiles::carry($site, $storage, 'site', $saved['id']);
        $this->assertSame(array(
            array('path' => 'files/photos/cat.png', 'size' => 3),
            array('path' => 'files/notes one.pdf', 'size' => 3),
            array('path' => 'files/photos/cat@2x.png', 'size' => 5),
        ), $files);
        $folder = $storage->filesPath('site', $saved['id']);
        $this->assertSame('cat2x', file_get_contents($folder . '/photos/cat@2x.png'));
        $this->assertFileDoesNotExist($folder . '/missing.png');
        // a rename sends the metadata it read, or none: the stored list stays
        $storage->put(array('id' => $saved['id'], 'title' => 'Renamed', 'metadata' => array(), 'content' => self::CONTENT), array('scope' => 'site'));
        $stored = self::plain($storage->get($saved['id'], array('scope' => 'site'))['metadata']);
        $this->assertSame($files, $stored['files']);
        // deleting the template removes what it carried
        $storage->remove($saved['id'], array('scope' => 'site'));
        $this->assertDirectoryDoesNotExist($folder);
    }

    public function testALinkInFilesIsNeverRead(): void
    {
        $site = $this->site(array('real.png' => 'x'));
        file_put_contents($this->base . '/secret.txt', 'secret');
        symlink($this->base . '/secret.txt', $site['siteDirectory'] . '/files/link.png');
        $storage = $this->storageOf($site);
        $saved = $storage->put(array('title' => 'Links', 'content' => '<img src="files/link.png"><img src="files/real.png">'), array('scope' => 'site', 'create' => true));
        $files = TemplateFiles::carry($site, $storage, 'site', $saved['id']);
        $this->assertSame(array('files/real.png'), array_column($files, 'path'));
    }

    public function testMoreThanFiftyFilesIsRefusedAndWhatItCarriedStays(): void
    {
        $many = array();
        $content = '';
        for ($i = 0; $i < 51; $i++) {
            $many['f' . $i . '.png'] = 'x';
            $content .= '<img src="files/f' . $i . '.png">';
        }
        $site = $this->site($many);
        $storage = $this->storageOf($site);
        $saved = $storage->put(array('title' => 'Few', 'content' => '<img src="files/f0.png">'), array('scope' => 'site', 'create' => true));
        TemplateFiles::carry($site, $storage, 'site', $saved['id']);
        $storage->put(array('id' => $saved['id'], 'title' => 'Many', 'content' => $content), array('scope' => 'site'));
        try {
            TemplateFiles::carry($site, $storage, 'site', $saved['id']);
            $this->fail('51 files are refused');
        } catch (TemplateFilesException $e) {
            $this->assertSame('too-many-files', $e->errorCode);
            $this->assertSame(400, $e->status);
        }
        $stored = self::plain($storage->get($saved['id'], array('scope' => 'site'))['metadata']);
        $this->assertSame(array('files/f0.png'), array_column($stored['files'], 'path'));
    }

    public function testATemplateThatDoesNotExistIs404(): void
    {
        $site = $this->site();
        try {
            TemplateFiles::carry($site, $this->storageOf($site), 'site', 'template-nope');
            $this->fail('no template');
        } catch (TemplateFilesException $e) {
            $this->assertSame(404, $e->status);
        }
    }

    public function testUseCopiesTheFilesReusesAnIdenticalOneAndMovesAClashWithItsReferences(): void
    {
        $from = $this->site(array('photos/cat.png' => 'cat', 'notes one.pdf' => 'pdf', 'photos/cat@2x.png' => 'cat2x'));
        $storage = $this->storageOf($from);
        $saved = $storage->put(array('title' => 'Carried', 'content' => self::CONTENT), array('scope' => 'site', 'create' => true));
        TemplateFiles::carry($from, $storage, 'site', $saved['id']);
        $into = $this->site(array('photos/cat.png' => 'another cat', 'notes one.pdf' => 'pdf'));
        $used = TemplateFiles::useIn($into, $storage, 'site', $saved['id']);
        $this->assertSame(array(
            array('from' => 'files/photos/cat.png', 'to' => 'files/photos/cat-2.png', 'copied' => true),
            array('from' => 'files/notes one.pdf', 'to' => 'files/notes one.pdf', 'copied' => false),
            array('from' => 'files/photos/cat@2x.png', 'to' => 'files/photos/cat@2x.png', 'copied' => true),
        ), $used['files']);
        $filesOf = function ($name) use ($into) {
            return file_get_contents($into['siteDirectory'] . '/files/' . $name);
        };
        $this->assertSame('another cat', $filesOf('photos/cat.png'));
        $this->assertSame('cat', $filesOf('photos/cat-2.png'));
        $this->assertSame('cat2x', $filesOf('photos/cat@2x.png'));
        // every reference to the file that moved, srcset included; others stay
        $this->assertStringNotContainsString('src="files/photos/cat.png"', $used['content']);
        $this->assertSame(3, preg_match_all('/files\/photos\/cat-2\.png/', $used['content']));
        $this->assertStringContainsString('files/photos/cat@2x.png 2x', $used['content']);
        $this->assertStringContainsString('href="./files/notes%20one.pdf"', $used['content']);
        // used again: everything is already there
        $again = TemplateFiles::useIn($into, $storage, 'site', $saved['id']);
        $this->assertSame(array(false, false, false), array_column($again['files'], 'copied'));
    }

    public function testATemplateThatCarriesNoFilesAnswersItsContentAndWritesNothing(): void
    {
        $site = $this->site();
        $storage = $this->storageOf($site);
        $saved = $storage->put(array('title' => 'Plain', 'content' => '<p><img src="files/a.png"></p>'), array('scope' => 'site', 'create' => true));
        $into = $this->site();
        $used = TemplateFiles::useIn($into, $storage, 'site', $saved['id']);
        $this->assertSame(array(), $used['files']);
        $this->assertSame($saved['content'], $used['content']);
        $this->assertSame(array('.', '..'), scandir($into['siteDirectory'] . '/files'));
    }
}
