<?php
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Characterization tests for the HAXCMSFile security-guard seam.
 *
 * Expected values come from the path-containment / upload-type spec, not from
 * the implementation: a path is "within root" only after separator
 * normalization and only when it equals root or sits beneath root + '/';
 * a sibling directory that merely shares a name prefix must be rejected. The
 * MIME map must allow known media/office types (case-insensitively, with htm
 * folded into html) and must never surface executable types like php.
 */
class HAXCMSFileTest extends TestCase
{
    public static function pathWithinRootProvider(): array
    {
        return [
            'directly inside root' => ['/var/www/files/img.png', '/var/www/files', true],
            'equal to root' => ['/var/www/files', '/var/www/files', true],
            'root trailing slash equals' => ['/var/www/files/', '/var/www/files', true],
            'nested inside root' => ['/var/www/files/sub/dir/x.txt', '/var/www/files', true],
            'nested with trailing slash' => ['/var/www/files/sub/', '/var/www/files', true],
            // critical: a sibling whose name starts with the root name must NOT
            // be treated as inside (classic prefix-match containment bug).
            'sibling prefix attack rejected' => ['/var/www/files-evil/x', '/var/www/files', false],
            'completely outside' => ['/etc/passwd', '/var/www/files', false],
            'parent of root rejected' => ['/var/www', '/var/www/files', false],
            'backslash separators normalized' => ['C:/www/files/img.png', 'C:\\www\\files', true],
            'backslash sibling rejected' => ['C:/www/files-evil/x', 'C:\\www\\files', false],
        ];
    }

    #[DataProvider('pathWithinRootProvider')]
    public function testIsPathWithinRoot(string $path, string $root, bool $expected): void
    {
        $this->assertSame($expected, HAXCMSFile::isPathWithinRoot($path, $root));
    }

    public static function allowedMimeProvider(): array
    {
        return [
            'jpg' => ['jpg', ['image/jpeg']],
            'case-insensitive JPG' => ['JPG', ['image/jpeg']],
            'jpeg' => ['jpeg', ['image/jpeg']],
            'png' => ['png', ['image/png']],
            'htm folded into html' => ['htm', ['text/html', 'application/xhtml+xml', 'text/plain']],
            'html' => ['html', ['text/html', 'application/xhtml+xml', 'text/plain']],
            'mp3 has two allowed mimes' => ['mp3', ['audio/mpeg', 'audio/mp3']],
            'svg' => ['svg', ['image/svg+xml']],
            'php executable never allowed' => ['php', null],
            'phar never allowed' => ['phar', null],
            'unknown extension null' => ['totallyfake', null],
            'empty string null' => ['', null],
        ];
    }

    #[DataProvider('allowedMimeProvider')]
    public function testGetAllowedMimeByExtension(string $ext, ?array $expected): void
    {
        $this->assertSame($expected, HAXCMSFile::getAllowedMimeByExtension($ext));
    }

    public function testFormatTurnedOffMessageNamesTheFormat(): void
    {
        // same text as haxcms-nodejs HAXCMSFile.formatTurnedOffMessage
        $this->assertSame(
            '.mp4 uploads are turned off in Media settings',
            HAXCMSFile::formatTurnedOffMessage('hax-in-a-minute_1.MP4')
        );
    }

    /**
     * haxtheweb/issues#3542 F2: a refused file type names its extension,
     * says the site's accepted file types decide it and lists them; same
     * answer as haxcms-nodejs HAXCMSFile.typeRefusalData.
     */
    public function testTypeRefusalNamesTheExtensionAndTheAcceptedTypes(): void
    {
        $refusal = HAXCMSFile::typeRefusalData('evil.EXE', array());
        $this->assertSame("File type not allowed: .exe files are not among this site's accepted file types", $refusal['message']);
        $this->assertSame('UPLOAD_TYPE_NOT_ALLOWED', $refusal['code']);
        $this->assertSame('exe', $refusal['extension']);
        $this->assertSame(HAXCMSMediaSettingsService::SAFE_UPLOAD_FORMATS, $refusal['acceptedExtensions']);
        $this->assertSame(array(
            'extension' => '.exe',
            'accepted' => implode(', ', array_map(function ($f) { return '.' . $f; }, HAXCMSMediaSettingsService::SAFE_UPLOAD_FORMATS)),
        ), $refusal['params']);
        $this->assertSame("File type not allowed: files with no extension are not among this site's accepted file types", HAXCMSFile::typeRefusalData('.htaccess', array())['message']);
        // a safe type the Media settings turned off keeps its own message
        $off = HAXCMSFile::typeRefusalData('a/b.csv', array(), '.csv uploads are turned off in Media settings');
        $this->assertSame(array('message' => '.csv uploads are turned off in Media settings', 'extension' => 'csv', 'acceptedExtensions' => HAXCMSMediaSettingsService::SAFE_UPLOAD_FORMATS), $off);
        // both are refusals the sender can fix: 400
        $this->assertSame(400, HAXCMSFile::uploadRejectionStatus($refusal['message']));
        $this->assertSame('UPLOAD_TYPE_NOT_ALLOWED', HAXCMSApiMessageCodes::match($refusal['message'])['code']);
    }

    public function testUploadRejectionStatusRefusedFilesAre400FailedWritesStay500(): void
    {
        // same rule as haxcms-nodejs HAXCMSFile.uploadRejectionStatus
        $this->assertSame(400, HAXCMSFile::uploadRejectionStatus('File type not allowed'));
        $this->assertSame(400, HAXCMSFile::uploadRejectionStatus('.mp4 uploads are turned off in Media settings'));
        $this->assertSame(400, HAXCMSFile::uploadRejectionStatus('Detected MIME type text/plain does not match allowed type for .png'));
        $this->assertSame(400, HAXCMSFile::uploadRejectionStatus('Invalid image file content'));
        $this->assertSame(400, HAXCMSFile::uploadRejectionStatus('Invalid subfolder'));
        $this->assertSame(400, HAXCMSFile::uploadRejectionStatus('Invalid upload source'));
        // haxtheweb/issues#3542 A13: over the limit is 413 Content Too Large
        $this->assertSame(413, HAXCMSFile::uploadRejectionStatus('File exceeds the maximum upload size of 20MB'));
        $this->assertSame(500, HAXCMSFile::uploadRejectionStatus('Unable to save file to target location'));
        $this->assertSame(500, HAXCMSFile::uploadRejectionStatus('Failed to download remote file source'));
        $this->assertSame(500, HAXCMSFile::uploadRejectionStatus('Unable to save file'));
        $this->assertSame(500, HAXCMSFile::uploadRejectionStatus('Uploaded file is missing'));
        $this->assertSame(500, HAXCMSFile::uploadRejectionStatus(null));
    }
}
