<?php
use PHPUnit\Framework\TestCase;

/**
 * Translatable API messages (haxtheweb/issues#3157): responses keep their
 * English message and gain a `code` (+ `params`) the editor and CLI translate.
 * The code list (lib/haxcms-api-codes.json) is shared with haxcms-nodejs and
 * @haxtheweb/haxcms-elements, so these cases mirror the Node tests.
 */
class HAXCMSApiMessageCodesTest extends TestCase
{
    private function catalog()
    {
        return json_decode(file_get_contents(dirname(__DIR__, 2) . '/lib/haxcms-api-codes.json'), true);
    }

    public function testCatalogCodesAreUniqueAndPatternsCompile()
    {
        $seen = array();
        foreach ($this->catalog()['codes'] as $entry) {
            $this->assertMatchesRegularExpression('/^[A-Z][A-Z0-9_]*$/', $entry['code']);
            $this->assertArrayNotHasKey($entry['code'], $seen, 'duplicate ' . $entry['code']);
            $seen[$entry['code']] = true;
            $this->assertNotSame('', $entry['en']);
            foreach ($entry['match'] as $source) {
                $this->assertNotFalse(@preg_match('~^(?:' . $source . ')[.!]?$~iu', ''), $entry['code'] . ': ' . $source);
            }
        }
    }

    public function testCatalogMatchesTheBundledFrontEndCopyWhenPresent()
    {
        $bundled = dirname(__DIR__, 4) . '/build/es6/node_modules/@haxtheweb/haxcms-elements/lib/haxcms-api-codes.json';
        if (!file_exists($bundled)) {
            $this->assertTrue(true);
            return;
        }
        $other = json_decode(file_get_contents($bundled), true);
        $mine = $this->catalog();
        if (!is_array($other) || $other['version'] !== $mine['version']) {
            $this->assertTrue(true);
            return;
        }
        $this->assertSame(
            array_column($other['codes'], 'code'),
            array_column($mine['codes'], 'code'),
            'lib/haxcms-api-codes.json is out of sync with @haxtheweb/haxcms-elements'
        );
    }

    public static function examples()
    {
        return array(
            array('invalid request token', 'USER_TOKEN_INVALID', array()),
            array('invalid site token', 'SITE_TOKEN_INVALID', array()),
            array('Item not found for idOrSlug "my-page"', 'ITEM_NOT_FOUND', array('idOrSlug' => 'my-page')),
            array('Invalid file type. Expected .docx, got: notes.txt', 'UPLOAD_WRONG_TYPE', array('expected' => '.docx', 'filename' => 'notes.txt')),
            array('Unable to resolve site context for /x/api/v1/files', 'SITE_CONTEXT_UNRESOLVED', array('route' => '/x/api/v1/files')),
            array('Outline operations are disabled for this site', 'FEATURE_DISABLED_OUTLINE', array()),
            array('Site does not exist', 'SITE_NOT_FOUND', array()),
            array('contact-form does not exist', 'FORM_NOT_FOUND', array('form' => 'contact-form')),
            array('missing `repoUrl` param', 'PARAM_REQUIRED', array('param' => 'repoUrl')),
            array('`repoUrl` must be an openstax.org URL, got: evil.example', 'URL_NOT_ALLOWED', array('host' => 'evil.example')),
            array('OpenStax has no book with the slug "nope"', 'IMPORT_SOURCE_INVALID', array()),
            array('OpenStax returned 503 for the book "physics"', 'IMPORT_FETCH_FAILED', array()),
            array('OpenStax returned an empty table of contents for "physics"', 'IMPORT_EMPTY', array()),
            array('Unable to fetch site.json from https://x.test/site.json: timeout', 'IMPORT_FETCH_FAILED', array('url' => 'https://x.test/site.json', 'detail' => 'timeout')),
            array('Unable to determine source image size', 'IMAGE_OP_FAILED', array()),
            array('Too many login attempts. Please retry later.', 'AUTH_RATE_LIMITED', array()),
            array('Admin access required', 'ACCESS_DENIED', array()),
            // refusals from the optional plugins this backend ships (oauth, page-feedback, quick-poll)
            array('Only site editors can read feedback', 'ACCESS_DENIED', array()),
            array('Votes can only be sent from this site', 'ACCESS_DENIED', array()),
            array('access_denied', 'ACCESS_DENIED', array()),
            array('this token may not call systemListSites', 'ACCESS_DENIED', array()),
            array('invalid, expired or revoked token', 'AUTH_TOKEN_INVALID', array()),
            array('Sign in to vote in this poll', 'AUTH_REQUIRED', array()),
            array('User access granted successfully', 'ACCESS_GRANTED', array()),
            // what a page, a setting or a job is refused for, in the old and the new words
            array('Another page already has this address', 'PAGE_ADDRESS_TAKEN', array()),
            array("A page can't be placed under itself or a page below it", 'PAGE_UNDER_ITSELF', array()),
            array('The parent page must be a page in this site', 'PAGE_PARENT_INVALID', array()),
            array('parent must be a page in this site', 'PAGE_PARENT_INVALID', array()),
            array("The address can't be blank", 'PAGE_ADDRESS_REQUIRED', array()),
            array("slug can't be blank", 'PAGE_ADDRESS_REQUIRED', array()),
            array('The position must be a whole number, 0 or more', 'PAGE_POSITION_INVALID', array()),
            array('hideInMenu must be true or false', 'VALUE_NOT_FLAG', array('name' => 'hideInMenu')),
            array('tags must be text or a list of text', 'VALUE_NOT_TEXT', array('name' => 'tags')),
            array('The home page must be a page in this site', 'HOME_PAGE_INVALID', array()),
            array('The license must be one on the list', 'LICENSE_INVALID', array()),
            array('The logo must be a file in this site or a web address', 'LOGO_INVALID', array()),
            array('The domain must be a web address', 'DOMAIN_INVALID', array()),
            array('That is not an email address', 'EMAIL_INVALID', array()),
            array('This site credits work it was remixed from, so attribution stays on', 'ATTRIBUTION_REQUIRED', array()),
            array('This HAXcms holds one site, and it already has it.', 'ONE_SITE_ONLY', array()),
            array('This site could not be found.', 'SITE_NOT_FOUND', array()),
            array('The export could not be saved.', 'EXPORT_FAILED', array()),
            array('Unsupported export format "odt"', 'EXPORT_FORMAT_UNSUPPORTED', array('format' => 'odt')),
            array('The source states all rights reserved, so it was not imported. Ask the owner for permission, or for a license that allows reuse.', 'IMPORT_RIGHTS_RESERVED', array()),
        );
    }

    /**
     * @dataProvider examples
     */
    public function testKnownMessagesGetTheExpectedCode($message, $code, $params)
    {
        $found = HAXCMSApiMessageCodes::match($message);
        $this->assertNotNull($found, 'no code for ' . $message);
        $this->assertSame($code, $found['code']);
        $this->assertSame($params, $found['params']);
    }

    public function testUnknownOrOversizedTextGetsNoCode()
    {
        $this->assertNull(HAXCMSApiMessageCodes::match('Everything worked out great today'));
        $this->assertNull(HAXCMSApiMessageCodes::match(''));
        $this->assertNull(HAXCMSApiMessageCodes::match(null));
        $this->assertNull(HAXCMSApiMessageCodes::match('Access denied' . str_repeat(' ', 2000)));
    }

    public function testEnvelopesGetCodeAndParamsNextToTheMessage()
    {
        $body = HAXCMSApiMessageCodes::annotate(array('status' => 404, 'data' => array('message' => 'Item not found for idOrSlug "intro"')), 404);
        $this->assertSame('Item not found for idOrSlug "intro"', $body['data']['message']);
        $this->assertSame('ITEM_NOT_FOUND', $body['data']['code']);
        $this->assertSame(array('idOrSlug' => 'intro'), $body['data']['params']);

        $failed = HAXCMSApiMessageCodes::annotate(array('__failed' => array('status' => 403, 'message' => 'invalid site token')), 200);
        $this->assertSame('SITE_TOKEN_INVALID', $failed['__failed']['code']);
        $this->assertArrayNotHasKey('params', $failed['__failed']);

        $top = HAXCMSApiMessageCodes::annotate(array('status' => 404, 'message' => 'Unknown site API route'), 404);
        $this->assertSame('ROUTE_NOT_FOUND', $top['code']);

        $error = HAXCMSApiMessageCodes::annotate(array('status' => 400, 'data' => array('error' => 'Error converting PDF to HTML: bad file')), 400);
        $this->assertSame('CONVERSION_FAILED', $error['data']['code']);
        $this->assertSame(array('detail' => 'bad file'), $error['data']['params']);
    }

    public function testExistingCodesAreKept()
    {
        $body = HAXCMSApiMessageCodes::annotate(array('status' => 400, 'data' => array('message' => 'Invalid request', 'code' => 'CUSTOM')), 400);
        $this->assertSame('CUSTOM', $body['data']['code']);
    }

    public function testSuccessfulResponsesOnlyGetInformationalCodes()
    {
        $ok = HAXCMSApiMessageCodes::annotate(array('status' => 200, 'data' => array('message' => 'Access denied')), 200);
        $this->assertArrayNotHasKey('code', $ok['data']);
        $saved = HAXCMSApiMessageCodes::annotate(array('status' => 200, 'data' => array('message' => 'Style guide saved successfully')), 200);
        $this->assertSame('STYLE_GUIDE_SAVED', $saved['data']['code']);
        $this->assertSame('loggedout', HAXCMSApiMessageCodes::annotate('loggedout', 200));
        $this->assertSame(array(array('message' => 'Access denied')), HAXCMSApiMessageCodes::annotate(array(array('message' => 'Access denied')), 403));
    }

    public function testTextFillsParamsIntoTheEnglishText()
    {
        $this->assertSame('The file is larger than the 25 MB upload limit.', HAXCMSApiMessageCodes::text('UPLOAD_TOO_LARGE', array('maxMb' => '25')));
        $this->assertNull(HAXCMSApiMessageCodes::text('NOT_A_CODE'));
    }

    /**
     * Every 'message' / 'error' literal under lib/ should have a code, so new
     * messages don't silently stay English-only. Add a pattern to
     * lib/haxcms-api-codes.json (and the copies in haxcms-nodejs and
     * @haxtheweb/haxcms-elements) when this fails.
     */
    public function testMessageLiteralsInLibAllHaveACode()
    {
        $root = dirname(__DIR__, 2) . '/lib';
        $missing = array();
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (substr($file->getFilename(), -4) !== '.php') {
                continue;
            }
            // lib/plugins/spec is a copy of haxtheweb/haxcms-plugins (haxtheweb/issues#3450): its test plugins' text is
            // theirs, like any plugin's
            if (strpos($file->getPathname(), '/lib/plugins/spec/') !== false) {
                continue;
            }
            // DRAFT plugin platform (haxtheweb/issues#3356): what the engine answers (`'error'`) and what its routes
            // send get codes like any API message; its log lines (`'message'` in log entries) stay English, as the
            // spec's conformance cases assert them, and text a plugin writes (vetoes, its own errors) is the plugin's
            $pluginEngine = strpos($file->getPathname(), DIRECTORY_SEPARATOR . 'plugins' . DIRECTORY_SEPARATOR) !== false
                && substr($file->getFilename(), 0, strlen('HAXCMSPluginRoutes')) !== 'HAXCMSPluginRoutes';
            $tokens = token_get_all(file_get_contents($file->getPathname()));
            $count = count($tokens);
            for ($i = 0; $i < $count; $i++) {
                if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_CONSTANT_ENCAPSED_STRING) {
                    continue;
                }
                $key = substr($tokens[$i][1], 1, -1);
                if ($key !== 'message' && $key !== 'error') {
                    continue;
                }
                if ($pluginEngine && $key !== 'error') {
                    continue;
                }
                $j = $i + 1;
                while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                    $j++;
                }
                if ($j >= $count || !is_array($tokens[$j]) || $tokens[$j][0] !== T_DOUBLE_ARROW) {
                    continue;
                }
                $j++;
                while ($j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) {
                    $j++;
                }
                $value = $this->literalValue($tokens, $j);
                if ($value === null || !preg_match('/[a-z]{3}/i', $value)) {
                    continue;
                }
                // connectionSettings sends JavaScript in 'message', not text people read
                if (strpos($value, 'window.') === 0) {
                    continue;
                }
                if (HAXCMSApiMessageCodes::match($value) === null) {
                    $missing[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $tokens[$i][2] . ' ' . json_encode($value);
                }
            }
        }
        $this->assertSame(array(), $missing, "messages without a code:\n" . implode("\n", $missing));
    }

    /**
     * The literal scan above only sees 'message' => / 'error' => pairs. A
     * 401/403/405 thrown through a helper (haxcmsImportQuartoError(403,
     * SOME_MESSAGE), ...) is sent the same way, and without a code the front
     * end treats it as a possibly expired sign-in (refresh -> retry ->
     * logout) instead of a final answer.
     */
    public function testAuthStatusMessagesPassedToHelpersAllHaveACode()
    {
        $root = dirname(__DIR__, 2) . '/lib';
        $authStatuses = array('401', '403', '405');
        $missing = array();
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (substr($file->getFilename(), -4) !== '.php') {
                continue;
            }
            // significant tokens only, so argument positions are easy to read
            $tokens = array_values(array_filter(token_get_all(file_get_contents($file->getPathname())), function ($token) {
                return !is_array($token) || !in_array($token[0], array(T_WHITESPACE, T_COMMENT, T_DOC_COMMENT), true);
            }));
            $count = count($tokens);
            // define('NAME', 'text') constants in this file
            $constants = array();
            for ($i = 0; $i + 4 < $count; $i++) {
                if (is_array($tokens[$i]) && $tokens[$i][0] === T_STRING && strtolower($tokens[$i][1]) === 'define' && $tokens[$i + 1] === '('
                    && is_array($tokens[$i + 2]) && $tokens[$i + 2][0] === T_CONSTANT_ENCAPSED_STRING && $tokens[$i + 3] === ','
                    && is_array($tokens[$i + 4]) && $tokens[$i + 4][0] === T_CONSTANT_ENCAPSED_STRING) {
                    $constants[substr($tokens[$i + 2][1], 1, -1)] = $this->literalValue($tokens, $i + 4);
                }
            }
            for ($i = 0; $i + 1 < $count; $i++) {
                if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_STRING || $tokens[$i + 1] !== '(') {
                    continue;
                }
                // the call's own top-level arguments
                $depth = 0;
                $status = null;
                $message = null;
                for ($j = $i + 1; $j < $count; $j++) {
                    $token = $tokens[$j];
                    if ($token === '(' || $token === '[') {
                        $depth++;
                        continue;
                    }
                    if ($token === ')' || $token === ']') {
                        $depth--;
                        if ($depth === 0) {
                            break;
                        }
                        continue;
                    }
                    if ($depth !== 1 || !is_array($token)) {
                        continue;
                    }
                    if ($token[0] === T_LNUMBER && in_array($token[1], $authStatuses, true)) {
                        $status = $token[1];
                    } elseif ($message === null && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                        $message = $this->literalValue($tokens, $j);
                    } elseif ($message === null && $token[0] === T_STRING && isset($constants[$token[1]])) {
                        $message = $constants[$token[1]];
                    }
                }
                if ($status === null || $message === null || !preg_match('/[a-z]{3}/i', $message)) {
                    continue;
                }
                if (HAXCMSApiMessageCodes::match($message) === null) {
                    $missing[] = substr($file->getPathname(), strlen($root) + 1) . ':' . $tokens[$i][2] . ' ' . $status . ' ' . json_encode($message);
                }
            }
        }
        $this->assertSame(array(), $missing, "auth-status messages without a code:\n" . implode("\n", $missing));
    }

    // a string literal, "interpolated $vars", or 'a' . $b . 'c' concatenation; variables become "1"
    private function literalValue($tokens, $start)
    {
        $out = '';
        $sawText = false;
        $count = count($tokens);
        for ($j = $start; $j < $count; $j++) {
            $token = $tokens[$j];
            if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $raw = $token[1];
                $out .= $raw[0] === "'" ? str_replace(array("\\'", '\\\\'), array("'", '\\'), substr($raw, 1, -1)) : stripcslashes(substr($raw, 1, -1));
                $sawText = true;
            }
            else if ($token === '"') {
                // interpolated string: collect until the closing quote
                for ($j = $j + 1; $j < $count && $tokens[$j] !== '"'; $j++) {
                    if (is_array($tokens[$j]) && $tokens[$j][0] === T_ENCAPSED_AND_WHITESPACE) {
                        $out .= stripcslashes($tokens[$j][1]);
                    }
                    else if (is_array($tokens[$j]) && $tokens[$j][0] === T_VARIABLE) {
                        $out .= '1';
                    }
                }
                $sawText = true;
            }
            else if (is_array($token) && $token[0] === T_WHITESPACE) {
                continue;
            }
            else if ($token === '.') {
                continue;
            }
            else if ($sawText && (is_array($token) && ($token[0] === T_VARIABLE || $token[0] === T_STRING))) {
                // a variable or call in a concatenation: skip to the next '.'
                $depth = 0;
                for (; $j < $count; $j++) {
                    if ($tokens[$j] === '(' || $tokens[$j] === '[') {
                        $depth++;
                    }
                    else if ($tokens[$j] === ')' || $tokens[$j] === ']') {
                        if ($depth === 0) {
                            break;
                        }
                        $depth--;
                    }
                    else if ($depth === 0 && ($tokens[$j] === '.' || $tokens[$j] === ',' || $tokens[$j] === ';')) {
                        break;
                    }
                }
                $out .= '1';
                if ($j < $count && $tokens[$j] === '.') {
                    continue;
                }
                break;
            }
            else {
                break;
            }
        }
        return $sawText ? $out : null;
    }
}
