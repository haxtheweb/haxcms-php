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
}
