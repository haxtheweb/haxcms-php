<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/../../lib/ClientErrorMessage.php';

/**
 * Exception text sent to API clients never carries server paths.
 * Same cases as haxcms-nodejs clientSafeErrorDetail.
 */
class ClientErrorMessageTest extends TestCase
{
    public static function messages(): array
    {
        return array(
            'plain text is kept' => array('Invalid zip archive', 'Invalid zip archive'),
            'posix path' => array('Unable to open /var/www/html/_config/tmp/x.docx for reading', 'Unable to open [path] for reading'),
            'quoted path' => array('fopen("/tmp/haxcms_docx_ab12"): failed', 'fopen("[path]"): failed'),
            'file url' => array('Cannot load file:///etc/passwd now', 'Cannot load [path] now'),
            'windows path' => array('Cannot read C:\\inetpub\\haxcms\\x.pdf', 'Cannot read [path]'),
            'a web address is not a path' => array('Could not resolve https://example.com/a/b', 'Could not resolve https://example.com/a/b'),
            'first line only' => array("Parse error\n#0 /var/www/html/lib/X.php(12)", 'Parse error'),
            'empty' => array('', 'Unexpected error'),
        );
    }

    #[DataProvider('messages')]
    public function testDetail(string $message, string $expected): void
    {
        $this->assertSame($expected, HAXCMSClientErrorMessage::detail(new \RuntimeException($message)));
        $this->assertSame($expected, HAXCMSClientErrorMessage::detail($message));
    }

    public function testLongTextIsCut(): void
    {
        $detail = HAXCMSClientErrorMessage::detail(str_repeat('a', 500));
        $this->assertSame(str_repeat('a', 200) . '…', $detail);
    }

    public function testFallback(): void
    {
        $this->assertSame('Conversion failed', HAXCMSClientErrorMessage::detail(null, 'Conversion failed'));
    }

    public function testNoRouteSendsRawExceptionTextNextToAPrefix(): void
    {
        $root = realpath(__DIR__ . '/../../lib');
        $found = array();
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            $path = $file->getPathname();
            if (substr($path, -4) !== '.php' || strpos($path, '/plugins/') !== false) {
                continue;
            }
            if (preg_match('/\'(?:error|message|detail)\'\s*=>\s*(?:\'[^\']*\'\s*\.\s*)\$e->getMessage\(\)/', (string) file_get_contents($path))) {
                $found[] = substr($path, strlen($root) + 1);
            }
        }
        $this->assertSame(array(), $found, 'use HAXCMSClientErrorMessage::detail($e) for library exception text');
    }
}
