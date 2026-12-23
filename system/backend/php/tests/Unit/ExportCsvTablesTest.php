<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * CSV tables in document exports (haxtheweb/issues#3559 S60). Mirrors
 * haxcms-nodejs test/unit/export-csv-tables.test.cjs.
 */
class ExportCsvTablesTest extends TestCase
{
    private $root = '';

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/haxcms_csv_' . uniqid();
        mkdir($this->root . '/site/files', 0777, true);
        file_put_contents(
            $this->root . '/site/files/drinks.csv',
            "Drink,Note\r\nLatte,\"Milk, warm\"\r\nTea,\"<b>\"\"hot\"\"</b>\"\r\n"
        );
        file_put_contents($this->root . '/outside.csv', "secret,row\n1,2\n");
    }

    protected function tearDown(): void
    {
        @unlink($this->root . '/site/files/drinks.csv');
        @unlink($this->root . '/outside.csv');
        @rmdir($this->root . '/site/files');
        @rmdir($this->root . '/site');
        @rmdir($this->root);
    }

    public function testRowsReadQuotesCommasAndLineEndings(): void
    {
        $this->assertSame(
            array(array('a', 'b'), array('c, d', 'e "f"')),
            ExportConverters::parseCsvRows("\xEF\xBB\xBFa,b\r\n\"c, d\",\"e \"\"f\"\"\"\r\n")
        );
        $this->assertSame(array(), ExportConverters::parseCsvRows(''));
    }

    public static function modes(): array
    {
        return array(array('docx'), array('pdf'), array('epub'));
    }

    #[DataProvider('modes')]
    public function testCsvTableIsWrittenAsATable(string $mode): void
    {
        $html = ExportConverters::normalizeHtmlForDocumentExport(
            '<p>Before</p><lrn-table csv-file="files/drinks.csv" title="Menu"><p>Notes</p></lrn-table><csv-render data-source="files/drinks.csv"></csv-render>',
            '/',
            array(),
            $mode,
            $this->root . '/site'
        );
        $this->assertSame(2, substr_count($html, '<table>'));
        $this->assertStringContainsString('<th>Drink</th>', $html);
        $this->assertStringContainsString('<td>Milk, warm</td>', $html);
        $this->assertStringNotContainsString('<b>', $html);
        $this->assertStringContainsString('<strong>Menu</strong>', $html);
        $this->assertStringContainsString('<p>Notes</p>', $html);
        $this->assertStringNotContainsString('lrn-table', $html);
    }

    public static function unreadable(): array
    {
        return array(
            array('../outside.csv'),
            array('files/../../outside.csv'),
            array('files/%2e%2e/%2e%2e/outside.csv'),
            array('files/missing.csv'),
            array('https://example.com/data.csv'),
        );
    }

    #[DataProvider('unreadable')]
    public function testFileOutsideTheSiteBecomesALink(string $source): void
    {
        $html = ExportConverters::normalizeHtmlForDocumentExport(
            '<lrn-table csv-file="' . $source . '" title="Data"></lrn-table>',
            '/',
            array(),
            'docx',
            $this->root . '/site'
        );
        $this->assertStringNotContainsString('secret', $html);
        $this->assertStringNotContainsString('<table', $html);
        $this->assertStringContainsString('[Table] Data', $html);
    }

    public function testDocxCarriesTheRows(): void
    {
        $html = ExportConverters::normalizeHtmlForDocumentExport(
            '<lrn-table csv-file="files/drinks.csv"></lrn-table>',
            '/',
            array(),
            'docx',
            $this->root . '/site'
        );
        $docx = ExportConverters::renderDocxFromHtml($html, sys_get_temp_dir());
        $file = $this->root . '/out.docx';
        file_put_contents($file, $docx);
        $zip = new ZipArchive();
        $zip->open($file);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        unlink($file);
        $this->assertStringContainsString('<w:tbl>', $xml);
        $this->assertStringContainsString('Milk, warm', $xml);
        $this->assertStringContainsString('Drink', $xml);
    }
}
