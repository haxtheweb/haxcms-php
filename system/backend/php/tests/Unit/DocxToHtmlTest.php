<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../lib/DocxToHtml.php';

/**
 * DocxToHtml mirrors haxcms-nodejs: mammoth (elephant-php here), then
 * processDocxHtml and stripMSWord from src/lib/convertUtils.js. Expected
 * strings below are what haxcms-nodejs returns for the same input.
 */
class DocxToHtmlTest extends TestCase
{
    public function testStripMSWordMatchesNode(): void
    {
        $input = "<p class=\"MsoNormal\" style=\"margin-left:1in\">Hi<br />there</p>\n\n<p>&nbsp;</p>"
            . '<b><p>Bold</p></b><span style="x">s</span><!-- c --><style>x</style><li style="a">i</li>';
        $this->assertSame('<p>Hithere</p><p>Bold</p>s<li>i</li>', DocxToHtml::stripMSWord($input));
    }

    public function testStripMSWordTreatsUnicodeSpacesLikeJavaScript(): void
    {
        $input = "<p>a</p>  \u{00A0} <p>b</p><p>\u{3000}</p>";
        $this->assertSame('<p>a</p><p>b</p>', DocxToHtml::stripMSWord($input));
    }

    public function testStripMSWordIsLinearOnUnterminatedOpeners(): void
    {
        $input = str_repeat('<!--<span<style', 20000);
        $start = microtime(true);
        DocxToHtml::stripMSWord($input);
        $this->assertLessThan(5.0, microtime(true) - $start);
    }

    public function testTopLevelElementsSerializeLikeNodeHtmlParser(): void
    {
        $elements = DocxToHtml::topLevelElements(
            '<p><img alt="a" src="b" /></p>text<p>x<br />y &amp; z</p>'
            . '<ul><li><a href="u"><a href="u">t</a></a></li></ul>'
        );
        $this->assertSame(array('P', 'P', 'UL'), array_column($elements, 'tagName'));
        $this->assertSame('<p><img alt="a" src="b" ></p>', $elements[0]['html']);
        $this->assertSame('<p>x<br>y &amp; z</p>', $elements[1]['html']);
        $this->assertSame("x\ny & z", $elements[1]['text']);
        // nested anchors are kept as written, like haxcms-nodejs
        $this->assertSame('<ul><li><a href="u"><a href="u">t</a></a></li></ul>', $elements[2]['html']);
    }

    /** a .docx with one picture held as VML, as HAX's own export writes it */
    private function vmlDocx(string $picture, string $relation): string
    {
        // defines haxcmsSystemHtmlFromEl, which each element runs through.
        // importDocx.php declares the same functions, so the tests that
        // convert a file each run in their own process
        require_once __DIR__ . '/../../lib/systemRoutes/v1/convertDocxToHtml.php';
        $path = tempnam(sys_get_temp_dir(), 'vml-docx-');
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Default Extension="png" ContentType="image/png"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/_rels/document.xml.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $relation . '</Relationships>');
        $zip->addFromString('word/media/one.png', 'PNGDATA');
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" xmlns:v="urn:schemas-microsoft-com:vml" xmlns:o="urn:schemas-microsoft-com:office:office"><w:body><w:p><w:r><w:t>Before</w:t></w:r></w:p><w:p><w:r>' . $picture . '</w:r></w:p><w:p><w:r><w:t>After</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        return $path;
    }

    #[PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testAPictureHeldAsVmlIsKept(): void
    {
        $path = $this->vmlDocx(
            '<w:pict><v:shape><v:imagedata r:id="rId7" o:title="A bird"/></v:shape></w:pict>',
            '<Relationship Id="rId7" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/one.png"/>'
        );
        $before = md5_file($path);
        $html = DocxToHtml::convertFile($path);
        $this->assertSame($before, md5_file($path), 'the uploaded file is left as it was');
        unlink($path);
        $this->assertStringContainsString('src="data:image/png;base64,' . base64_encode('PNGDATA') . '"', $html);
        $this->assertStringContainsString('alt="A bird"', $html);
        $this->assertLessThan(strpos($html, 'After'), strpos($html, '<img'));
        $this->assertGreaterThan(strpos($html, 'Before'), strpos($html, '<img'));
    }

    #[PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testAVmlPictureOutsideTheFileIsSkippedAndTheTextKept(): void
    {
        foreach (array(
            '<Relationship Id="rId7" Type="image" TargetMode="External" Target="http://127.0.0.1/x.png"/>',
            '<Relationship Id="rId7" Type="image" Target="media/missing.png"/>',
        ) as $relation) {
            $path = $this->vmlDocx('<w:pict><v:shape><v:imagedata r:id="rId7"/></v:shape></w:pict>', $relation);
            $html = DocxToHtml::convertFile($path);
            unlink($path);
            $this->assertStringNotContainsString('<img', $html);
            $this->assertStringContainsString('After', $html);
        }
    }

    /** a .docx with this body and these paragraph styles (id => name) */
    private function docx(string $body, array $styles = array()): string
    {
        $path = $this->vmlDocx('', '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>');
        $w = 'xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"';
        $defined = '';
        foreach ($styles as $id => $name) {
            $defined .= '<w:style w:type="paragraph" w:styleId="' . $id . '"><w:name w:val="' . $name . '"/></w:style>';
        }
        $zip = new ZipArchive();
        $zip->open($path);
        $zip->addFromString('word/styles.xml', '<w:styles ' . $w . '>' . $defined . '</w:styles>');
        $zip->addFromString('word/document.xml', '<w:document ' . $w . '><w:body>' . $body . '</w:body></w:document>');
        $zip->close();
        return $path;
    }

    private function paragraph(string $text, string $style = ''): string
    {
        return '<w:p>' . ($style === '' ? '' : '<w:pPr><w:pStyle w:val="' . $style . '"/></w:pPr>')
            . '<w:r><w:t>' . $text . '</w:t></w:r></w:p>';
    }

    private function block(string $gallery, string $content): string
    {
        return '<w:sdt><w:sdtPr><w:docPartObj><w:docPartGallery w:val="' . $gallery . '"/></w:docPartObj></w:sdtPr>'
            . '<w:sdtContent>' . $content . '</w:sdtContent></w:sdt>';
    }

    private function converted(string $path): string
    {
        $before = md5_file($path);
        $html = DocxToHtml::convertFile($path);
        $this->assertSame($before, md5_file($path), 'the uploaded file is left as it was');
        unlink($path);
        return $html;
    }

    #[PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testATableOfContentsWordMarksIsLeftOutAndNothingElseIs(): void
    {
        $field = '<w:p><w:r><w:fldChar w:fldCharType="begin"/><w:instrText>TOC \\o "1-3"</w:instrText>'
            . '<w:fldChar w:fldCharType="separate"/><w:t>One 1</w:t></w:r></w:p>'
            . '<w:p><w:r><w:fldChar w:fldCharType="end"/></w:r></w:p>';
        $this->assertSame(
            '<p>Cover note.</p><p>Table of Contents</p><p>Kept block</p>',
            $this->converted($this->docx(
                $this->paragraph('Cover note.')
                . $this->block('Table of Contents', $this->paragraph('Contents') . $field)
                . $this->paragraph('Table of Contents')
                . $this->block('Bibliographies', $this->paragraph('Kept block'))
            ))
        );
    }

    #[PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testABookmarkLeavesNoEmptyLinkAndARealLinkStays(): void
    {
        $this->assertSame(
            '<p><a href="#two">to two</a></p><p>Two</p>',
            $this->converted($this->docx(
                '<w:bookmarkStart w:id="1" w:name="one"/><w:bookmarkEnd w:id="1"/>'
                . '<w:p><w:hyperlink w:anchor="two"><w:r><w:t>to two</w:t></w:r></w:hyperlink></w:p>'
                . '<w:bookmarkStart w:id="2" w:name="two"/><w:bookmarkEnd w:id="2"/>'
                . $this->paragraph('Two')
            ))
        );
    }

    #[PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testATableOfContentsInsideAnotherBlockGoesAlone(): void
    {
        $toc = $this->block('Table of Contents', $this->paragraph('b') . $this->block('Table of Contents', $this->paragraph('c')));
        $this->assertSame(
            '<p>a</p><p>d</p>',
            $this->converted($this->docx($this->block('Other', $this->paragraph('a') . $toc . $this->paragraph('d'))))
        );
    }

    #[PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testLinesInWordsOwnTocStylesAreDroppedByName(): void
    {
        // a German document: the ids are translated, the names are not
        $this->assertSame(
            '<p>Kept</p>',
            $this->converted($this->docx(
                $this->paragraph('Eins 1', 'Verzeichnis1') . $this->paragraph('Zwei 2', 'V2') . $this->paragraph('Kept', 'V3'),
                array('Verzeichnis1' => 'toc 1', 'V2' => 'TOC 2', 'V3' => 'toc notes')
            ))
        );
    }
}
