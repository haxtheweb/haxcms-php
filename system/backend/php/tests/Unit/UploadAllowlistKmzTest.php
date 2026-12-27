<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests for accepting .kmz (Google Earth) files as uploads.
 *
 * A KMZ is a zip archive holding a doc.kml and the images it points at. The
 * server never unpacks it: it is stored as is and served as a download for
 * Google Earth or a map viewer. So it clears the same gates as every other
 * type: the upload extension allowlist, the bulk-import extension allowlist,
 * the rename allowlist, and the extension -> MIME table checked against the
 * type libmagic reports for the file's own bytes. These mirror the node
 * backend's uploadAllowlistKmz test.
 *
 * The case worth pinning: an upload is only accepted when its bytes really are
 * a zip, so a page or script renamed to .kmz is refused.
 */
class UploadAllowlistKmzTest extends TestCase
{
    private $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/haxcms_kmz_' . uniqid();
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        if ($this->tmpDir && is_dir($this->tmpDir)) {
            foreach (glob($this->tmpDir . '/*') as $file) {
                @unlink($file);
            }
            @rmdir($this->tmpDir);
        }
    }

    private function writeSample(string $name, string $body): string
    {
        $path = $this->tmpDir . '/' . $name;
        file_put_contents($path, $body);
        return $path;
    }

    private function package(): string
    {
        if (!class_exists('ZipArchive')) {
            $this->markTestSkipped('ext-zip is not available');
        }
        $path = $this->tmpDir . '/built-' . uniqid() . '.zip';
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('doc.kml', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<kml xmlns="http://www.opengis.net/kml/2.2"><Document>'
            . '<Placemark><name>Lascaux</name><Point>'
            . '<coordinates>1.1755,45.0544,0</coordinates></Point></Placemark>'
            . '</Document></kml>');
        $zip->close();
        return (string) file_get_contents($path);
    }

    private const MARKUP = '<html><body><script>alert(1)</script></body></html>';

    // ---------------------------------------------------------------- the map

    public static function mimeEntryProvider(): array
    {
        return [
            'kmz' => ['kmz', ['application/vnd.google-earth.kmz', 'application/zip', 'application/x-zip-compressed']],
            'uppercase KMZ' => ['KMZ', ['application/vnd.google-earth.kmz', 'application/zip', 'application/x-zip-compressed']],
            'any other zip' => ['zip', ['application/zip', 'application/x-zip-compressed']],
            'kml (the bare XML) was not added' => ['kml', null],
            'php still never allowed' => ['php', null],
        ];
    }

    #[DataProvider('mimeEntryProvider')]
    public function testMimeTableEntries(string $ext, ?array $expected): void
    {
        $this->assertSame($expected, HAXCMSFile::getAllowedMimeByExtension($ext));
    }

    public function testPackageDoesNotAcceptHtmlScriptsOrPlainText(): void
    {
        foreach (['text/html', 'text/javascript', 'text/plain'] as $mime) {
            $this->assertNotContains($mime, HAXCMSFile::getAllowedMimeByExtension('kmz'), $mime);
        }
    }

    // ------------------------------------------------------- the two patterns

    private function uploadPattern(): string
    {
        $property = new ReflectionProperty('HAXCMSFile', 'allowedUploadPattern');
        return $property->getValue(new HAXCMSFile());
    }

    private function bulkImportPattern(): string
    {
        $property = new ReflectionProperty('Operations', 'safeBulkImportFilePattern');
        return $property->getValue(new Operations());
    }

    public static function extensionGateProvider(): array
    {
        return [
            'kmz' => ['tour.kmz', true],
            'uppercase kmz' => ['TOUR.KMZ', true],
            'nested kmz' => ['files/maps/tour.kmz', true],
            'zip' => ['course.zip', true],
            'a script that is also a zip' => ['course.php.zip.php', false],
            'a type that was already allowed' => ['photo.png', true],
            'kml was not added' => ['tour.kml', false],
            'executable still refused' => ['evil.php', false],
            'double extension still refused' => ['evil.kmz.php', false],
        ];
    }

    #[DataProvider('extensionGateProvider')]
    public function testUploadExtensionGate(string $name, bool $expected): void
    {
        $this->assertSame($expected, (bool) preg_match($this->uploadPattern(), $name), $name);
    }

    #[DataProvider('extensionGateProvider')]
    public function testBulkImportExtensionGate(string $name, bool $expected): void
    {
        $this->assertSame($expected, (bool) preg_match($this->bulkImportPattern(), $name), $name);
    }

    public function testKmzCanBeRenamed(): void
    {
        $property = new ReflectionProperty('Operations', 'allowedFileRenameExtensions');
        $allowed = $property->getValue(new Operations());
        $this->assertContains('kmz', $allowed);
        // parity with the node backend's rename list
        $this->assertContains('h5p', $allowed);
    }

    public function testBothPatternsStayIdentical(): void
    {
        $this->assertSame($this->uploadPattern(), $this->bulkImportPattern());
    }

    // -------------------------------------------------- content, end to end

    private function validate(string $name, string $body, ?string &$error = null): bool
    {
        $path = $this->writeSample($name, $body);
        $method = new ReflectionMethod('HAXCMSFile', 'validateUploadMimeAndContent');
        $error = null;
        $detected = null;
        $args = [$name, $path, &$error, &$detected];
        return (bool) $method->invokeArgs(new HAXCMSFile(), $args);
    }

    public function testRealKmzIsAccepted(): void
    {
        $this->assertTrue($this->validate('tour.kmz', $this->package()));
    }

    public function testAZipIsAcceptedAndAPageRenamedToOneIsNot(): void
    {
        $this->assertTrue($this->validate('course.zip', $this->package()));
        $this->assertFalse($this->validate('fake.zip', self::MARKUP . "\n"));
    }

    public function testPageRenamedToKmzIsRefused(): void
    {
        $this->assertFalse($this->validate('fake.kmz', self::MARKUP . "\n"));
    }

    public function testScriptRenamedToKmzIsRefused(): void
    {
        $this->assertFalse($this->validate('fake.kmz', "<?php echo 'x';\n"));
    }
}
