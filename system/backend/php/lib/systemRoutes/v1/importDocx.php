<?php
include_once dirname(__FILE__) . '/../../UnicodeTables.php';
include_once dirname(__FILE__) . '/../../Operations.php';
include_once dirname(__FILE__) . '/imports/importUtils.php';
include_once dirname(__FILE__) . '/../../DocxToHtml.php';
include_once dirname(__FILE__) . '/../../BoundedZip.php';
include_once dirname(__FILE__) . '/../../SafeXml.php';
include_once dirname(__FILE__) . '/../../OdtToHtml.php';

/**
 * Convert DOCX word/document.xml into a simplified HTML string using DOMDocument.
 * Optional $mediaMap (rId => data URI) preserves inline images for materialize.
 */
function haxcmsSystemConvertDocxXmlToHtml($xmlString, $mediaMap = array())
{
    if (function_exists('haxcmsImportConvertDocxXmlToHtml')) {
        return haxcmsImportConvertDocxXmlToHtml($xmlString, $mediaMap);
    }
    $doc = new DOMDocument();
    $doc->preserveWhiteSpace = false;
    // Security (SEC-DOS, SEC-UPLOAD): no DOCTYPE/ENTITY, no network (SafeXml)
    SafeXml::loadInto($doc, $xmlString);
    $ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $html = '';
    $paragraphs = $doc->getElementsByTagNameNS($ns, 'p');
    foreach ($paragraphs as $p) {
        $tag = 'p';
        $pPr = $p->getElementsByTagNameNS($ns, 'pPr')->item(0);
        if ($pPr) {
            $pStyle = $pPr->getElementsByTagNameNS($ns, 'pStyle')->item(0);
            if ($pStyle) {
                // w:val is a namespaced attribute; getAttribute('val') looks up a
                // non-namespaced 'val' (which never exists) and always returns ''.
                // Use getAttributeNS so Heading1..Heading6 are detected and the
                // shared hierarchy builder receives real <h1>/<h2> tags.
                $styleVal = $pStyle->getAttributeNS($ns, 'val');
                if ($styleVal === 'Heading1') {
                    $tag = 'h1';
                } elseif ($styleVal === 'Heading2') {
                    $tag = 'h2';
                } elseif ($styleVal === 'Heading3') {
                    $tag = 'h3';
                } elseif ($styleVal === 'Heading4') {
                    $tag = 'h4';
                } elseif ($styleVal === 'Heading5') {
                    $tag = 'h5';
                } elseif ($styleVal === 'Heading6') {
                    $tag = 'h6';
                }
            }
        }
        $textContent = '';
        $runs = $p->getElementsByTagNameNS($ns, 'r');
        foreach ($runs as $r) {
            $rPr = $r->getElementsByTagNameNS($ns, 'rPr')->item(0);
            $bold = false;
            $italic = false;
            $underline = false;
            $strike = false;
            if ($rPr) {
                $bold = $rPr->getElementsByTagNameNS($ns, 'b')->length > 0;
                $italic = $rPr->getElementsByTagNameNS($ns, 'i')->length > 0;
                $underline = $rPr->getElementsByTagNameNS($ns, 'u')->length > 0;
                $strike = $rPr->getElementsByTagNameNS($ns, 'strike')->length > 0;
            }
            $tEls = $r->getElementsByTagNameNS($ns, 't');
            $runText = '';
            foreach ($tEls as $t) {
                // Security (SEC-SANITIZE): escape XML-decoded text before concatenating
                // into HTML so a crafted DOCX cannot inject markup/XSS.
                $runText .= htmlspecialchars($t->nodeValue, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }
            if ($runText !== '') {
                if ($bold) {
                    $runText = '<strong>' . $runText . '</strong>';
                }
                if ($italic) {
                    $runText = '<em>' . $runText . '</em>';
                }
                if ($underline) {
                    $runText = '<em>' . $runText . '</em>';
                }
                if ($strike) {
                    $runText = '<del>' . $runText . '</del>';
                }
                $textContent .= $runText;
            }
        }
        if ($textContent !== '') {
            $html .= '<' . $tag . '>' . $textContent . '</' . $tag . '>' . "\n";
        } elseif ($tag === 'p') {
            $html .= '<p></p>' . "\n";
        }
    }
    return trim($html);
}

/**
 * Parse a simple HTML string into an array of element descriptors.
 */
function haxcmsSystemSimpleHtmlToElements($html)
{
    $elements = array();
    $dom = new DOMDocument();
    $dom->preserveWhiteSpace = false;
    @$dom->loadHTML('<?xml encoding="UTF-8"?><div id="docx-import-wrapper">' . $html . '</div>');
    $wrapper = $dom->getElementById('docx-import-wrapper');
    if (!$wrapper) {
        return $elements;
    }
    foreach ($wrapper->childNodes as $child) {
        if ($child->nodeType === XML_ELEMENT_NODE) {
            $elements[] = array(
                'tagName' => strtoupper($child->tagName),
                'html' => $dom->saveHTML($child),
                'text' => trim($child->textContent),
            );
        }
    }
    return $elements;
}

/**
 * Collect sibling elements until a heading of the specified tag names is encountered.
 */
function haxcmsSystemCollectSiblingsUntil($elements, $startIndex, $stopTags)
{
    $siblings = array();
    for ($i = $startIndex + 1; $i < count($elements); $i++) {
        if (in_array($elements[$i]['tagName'], $stopTags, true)) {
            break;
        }
        $siblings[] = $elements[$i];
    }
    return $siblings;
}

/**
 * Find the highest (lowest numeric) heading level present in parsed elements.
 */
function haxcmsSystemGetHighestHeadingLevel($elements)
{
    for ($level = 1; $level <= 4; $level++) {
        $tag = 'H' . $level;
        foreach ($elements as $el) {
            if ($el['tagName'] === $tag) {
                return $level;
            }
        }
    }
    return null;
}

/**
 * Return fallback content based on type.
 */
function haxcmsSystemGetFallbackContent($type)
{
    switch ($type) {
        case 'portfolio':
            return "<p>Enjoy my portfolio and let me know if you have questions.</p>\n<lesson-overview>\n  <lesson-highlight smart=\"pages\"></lesson-highlight>\n</lesson-overview>";
        case 'course':
            return "<p>Welcome to the lesson.</p>\n<lesson-overview>\n  <lesson-highlight smart=\"pages\"></lesson-highlight>\n  <lesson-highlight smart=\"readTime\"></lesson-highlight>\n  <lesson-highlight smart=\"selfChecks\"></lesson-highlight>\n  <lesson-highlight smart=\"audio\"></lesson-highlight>\n  <lesson-highlight smart=\"video\"></lesson-highlight>\n</lesson-overview>\n<p>Let's begin!</p>";
        default:
            return '<p></p>';
    }
}

/**
 * Validate that a string is an http/https URL.
 */
function haxcmsSystemValidUrl($str)
{
    $s = trim((string) $str);
    if ($s === '' || !preg_match('#^https?://#i', $s)) {
        return false;
    }
    return filter_var($s, FILTER_VALIDATE_URL) !== false;
}

/**
 * Map a stand-alone media URL to the HAX web component that handles it.
 * Returns the component HTML string, or null when the URL is not a
 * recognized single-line media reference (youtube/vimeo/twitch + .mp4 ->
 * video-player, .mp3/.wav/... -> audio-player, .jpg/.png/... -> img,
 * .gif -> a11y-gif-player, .pdf -> pdf-browser-viewer).
 */
function haxcmsSystemUrlMediaComponent($url)
{
    if (!haxcmsSystemValidUrl($url)) {
        return null;
    }
    $lower = strtolower($url);
    $u = htmlspecialchars($url, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    // video
    if (
        strpos($url, 'youtube.com') !== false ||
        strpos($url, 'youtu.be') !== false ||
        strpos($url, 'youtube-nocookie.com') !== false ||
        strpos($url, 'vimeo.com') !== false ||
        strpos($url, 'twitch.tv') !== false ||
        strpos($lower, '.mp4') !== false
    ) {
        return '<video-player source="' . $u . '"></video-player>';
    }
    // audio
    if (
        strpos($lower, '.mp3') !== false ||
        strpos($lower, '.midi') !== false ||
        strpos($lower, '.mid') !== false ||
        strpos($lower, '.m4a') !== false ||
        strpos($lower, '.wav') !== false ||
        strpos($lower, '.ogg') !== false ||
        strpos($lower, '.flac') !== false ||
        strpos($lower, '.aac') !== false
    ) {
        return '<audio-player source="' . $u . '"></audio-player>';
    }
    // image
    if (
        strpos($lower, '.jpg') !== false ||
        strpos($lower, '.jpeg') !== false ||
        strpos($lower, '.png') !== false ||
        strpos($lower, '.webp') !== false
    ) {
        return '<img src="' . $u . '" loading="lazy" decoding="async" fetchpriority="high" alt="" />';
    }
    // gif
    if (strpos($lower, '.gif') !== false) {
        return '<a11y-gif-player src="' . $u . '" style="width: 300px;"><simple-img width="300" src="' . $u . '"></simple-img></a11y-gif-player>';
    }
    // pdf
    if (strpos($lower, '.pdf') !== false) {
        return '<pdf-browser-viewer file="' . $u . '" width="100%"></pdf-browser-viewer>';
    }
    return null;
}

/**
 * Convert a single parsed element into HTML, applying token processing
 * for stand-alone media URLs and [token] placeholders so a docx line
 * such as `[https://youtube.com/watch?v=...]` becomes a <video-player>.
 * Mirrors the open-api / NodeJS htmlFromEl convention.
 */
function haxcmsSystemHtmlFromEl($textValue, $fallbackHtml)
{
    $textValue = trim((string) $textValue);
    // stand-alone media URL on its own line
    $mediaComponent = haxcmsSystemUrlMediaComponent($textValue);
    if ($mediaComponent !== null) {
        return $mediaComponent;
    }
    // [token] wrapper convention
    if ($textValue !== '' && substr($textValue, 0, 1) === '[' && substr($textValue, -1) === ']') {
        $tmp = explode(':', $textValue);
        if (count($tmp) > 1) {
            $type = str_replace('[', '', array_shift($tmp));
            $text = trim(str_replace(']', '', implode(':', $tmp)));
            switch ($type) {
                case 'math':
                case 'mathjax':
                    return '<lrn-math>' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</lrn-math>';
                case 'video':
                case 'audio':
                case 'document':
                case 'text':
                case 'image':
                    return '<place-holder type="' . $type . '" text="' . htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"></place-holder>';
            }
        }
        // strip the brackets and re-test as a media URL
        $inner = trim(str_replace('[', '', str_replace(']', '', $textValue)));
        $innerComponent = haxcmsSystemUrlMediaComponent($inner);
        if ($innerComponent !== null) {
            return $innerComponent;
        }
        return '<place-holder type="text" text="' . htmlspecialchars($inner, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"></place-holder>';
    }
    // !tag-name developer shortcut for inserting a specific element
    if ($textValue !== '' && substr($textValue, 0, 1) === '!' && strpos($textValue, '-') !== false) {
        $tag = trim(str_replace('!', '', $textValue));
        // only allow custom-element style tag names (letters, digits, hyphen)
        if (preg_match('/^[a-zA-Z0-9-]+$/', $tag)) {
            return '<' . $tag . '></' . $tag . '>';
        }
    }
    // default: keep the element HTML, strip tabs, inline [math:...] -> <lrn-math>
    $content = str_replace("\t", '', (string) $fallbackHtml);
    $content = preg_replace('/\[math:(.*?)\]/', '<lrn-math>$1</lrn-math>', trim($content));
    return $content;
}

return function ($context) {
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/system/api';

    $body = $context->body;
    if (!is_array($body)) {
        $body = array();
    }

    $method = isset($body['method']) && is_string($body['method']) ? $body['method'] : 'site';
    $type = isset($body['type']) && is_string($body['type']) ? $body['type'] : '';
    $parentId = isset($body['parentId']) && $body['parentId'] !== null && $body['parentId'] !== 'null'
        ? (string) $body['parentId']
        : null;

    $fileKey = null;
    foreach (array('upload', 'file', 'file-upload') as $key) {
        if (isset($_FILES[$key]) && is_array($_FILES[$key]) && isset($_FILES[$key]['tmp_name']) && $_FILES[$key]['tmp_name'] !== '') {
            $fileKey = $key;
            break;
        }
    }

    if ($fileKey === null) {
        SiteRouteUtils::sendFormattedResponse(
            array('status' => 400, 'message' => 'No file uploaded'),
            array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }

    $file = $_FILES[$fileKey];
    $filename = isset($file['name']) ? (string) $file['name'] : 'document.docx';
    if (!preg_match('/\.docx$/i', $filename)) {
        SiteRouteUtils::sendFormattedResponse(
            array('status' => 400, 'message' => 'Invalid file type. Expected .docx, got: ' . $filename),
            array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }

    $tmpPath = $file['tmp_name'];
    $html = '';
    $error = '';

    // Follow-up #2: Validate ZIP magic number (DOCX files are ZIP archives
    // starting with PK\x03\x04 = bytes 0x50 0x4B 0x03 0x04). Reject non-ZIP
    // with a 400 error matching Node's importDocx.js:73-82 message.
    // This replaces the previous HTML-disguised detection that allowed
    // .docx files containing raw HTML.
    $firstBytes = @file_get_contents($tmpPath, false, null, 0, 4);
    if (
        $firstBytes === false || strlen($firstBytes) < 4 ||
        ord($firstBytes[0]) !== 0x50 || ord($firstBytes[1]) !== 0x4B ||
        ord($firstBytes[2]) !== 0x03 || ord($firstBytes[3]) !== 0x04
    ) {
        SiteRouteUtils::sendFormattedResponse(
            array('status' => 400, 'data' => array('error' => 'Uploaded file is not a valid .docx file (missing ZIP signature). If this is a .doc file, convert it to .docx first.')),
            array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }

    // Security (SEC-DOS, SEC-UPLOAD): measure the zip under real byte limits
    // before any reader inflates it (BoundedZip.php)
    try {
        BoundedZip::assertWithinLimits($tmpPath, 'docx');
    } catch (BoundedZipException $e) {
        // an unreadable zip keeps the message below; only size refusals stop here
        if ($e->reason === 'ZIP_BUDGET') {
            $error = 'Error converting DOCX: ' . $e->getMessage();
        }
    }

    if ($error !== '') {
        // refused above
    } elseif (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($tmpPath) === true) {
            $xmlIndex = $zip->locateName('word/document.xml');
            if ($xmlIndex !== false) {
                $xmlString = $zip->getFromIndex($xmlIndex);
                if ($xmlString === false) {
                    $error = 'Unable to read word/document.xml from uploaded DOCX';
                }
            } else {
                $error = 'Uploaded file does not contain a valid Word document structure';
            }
            $zip->close();
            if ($error === '') {
                // Same converter and clean-up as haxcms-nodejs (mammoth port).
                try {
                    $html = DocxToHtml::convertFile($tmpPath);
                } catch (\Throwable $e) {
                    $error = 'Error converting DOCX: ' . $e->getMessage();
                }
            }
        } else {
            $error = 'Unable to open uploaded file as a ZIP archive (invalid DOCX)';
        }
    } else {
        $error = 'ZipArchive extension is not available on this server';
    }

    if ($error !== '') {
        SiteRouteUtils::sendFormattedResponse(
            array('status' => 400, 'message' => $error),
            array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }

    $titleValue = preg_replace('/\.docx$/i', '', $filename);
    // Top-level elements as node-html-parser gives them in haxcms-nodejs.
    $elements = array();
    foreach (DocxToHtml::topLevelElements($html) as $el) {
        $el['text'] = OdtToHtml::jsTrim($el['text']);
        $elements[] = $el;
    }
    // Node: heading.text.trim().replace("  ", " ").replace("  ", " ")
    $titleOf = function ($el) {
        $title = $el['text'];
        for ($i = 0; $i < 2; $i++) {
            $at = strpos($title, '  ');
            if ($at !== false) {
                $title = substr_replace($title, ' ', $at, 2);
            }
        }
        return $title;
    };
    $items = array();

    $haxcms = isset($GLOBALS['HAXCMS']) && is_object($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;

    $makeSlug = function ($title) use ($haxcms) {
        if ($haxcms !== null && method_exists($haxcms, 'cleanTitle')) {
            return $haxcms->cleanTitle($title);
        }
        $clean = trim($title);
        $clean = str_replace('./', '', $clean);
        $clean = str_replace('../', '', $clean);
        $clean = strtolower(str_replace(' ', '-', $clean));
        $clean = preg_replace(UnicodeTables::notLetterOrNumberRun('_\-\/'), '-', $clean);
        $clean = UnicodeTables::lowerCase(preg_replace('/--+/u', '-', (string) $clean));
        return $clean !== '' ? $clean : 'blank';
    };

    $buildItem = function ($title, $slug, $order, $parent, $indent, $contents) {
        $item = new JSONOutlineSchemaItem();
        return array(
            'id' => $item->id,
            'title' => $title,
            'slug' => $slug,
            'order' => $order,
            'parent' => $parent,
            'indent' => $indent,
            'location' => $item->location,
            'description' => $item->description,
            'metadata' => $item->metadata,
            'contents' => $contents,
        );
    };

    switch ($method) {
        case 'site': {
            $highestLevel = haxcmsSystemGetHighestHeadingLevel($elements);
            $rootTag = $highestLevel ? 'H' . $highestLevel : null;
            $childTag = ($highestLevel && $highestLevel < 4) ? 'H' . ($highestLevel + 1) : null;
            $rootTagName = $rootTag ? $rootTag : null;
            $childTagName = $childTag ? $childTag : null;

            if (!$rootTag) {
                $contents = '';
                foreach ($elements as $el) {
                    $contents .= haxcmsSystemHtmlFromEl($el['text'], $el['html']);
                }
                $items[] = $buildItem($titleValue, $makeSlug($titleValue), 0, $parentId, 0, $contents !== '' ? $contents : '<p></p>');
            } else {
                $rootHeadings = array();
                foreach ($elements as $idx => $el) {
                    if ($el['tagName'] === $rootTagName) {
                        $rootHeadings[] = array('index' => $idx, 'el' => $el);
                    }
                }
                $rootOrder = 0;
                foreach ($rootHeadings as $rootData) {
                    $rootHeading = $rootData['el'];
                    $idx = $rootData['index'];
                    $rootTitle = $titleOf($rootHeading);
                    $rootSlug = $makeSlug($rootTitle);
                    $rootSiblings = haxcmsSystemCollectSiblingsUntil($elements, $idx, array($rootTagName));
                    $rootContents = '';
                    if (count($items) === 0) {
                        foreach (haxcmsImportContentBefore($elements, $idx) as $el) {
                            $rootContents .= haxcmsSystemHtmlFromEl($el['text'], $el['html']);
                        }
                    }
                    $childHeading = null;
                    $childStartIdx = null;
                    foreach ($rootSiblings as $sibIdx => $sib) {
                        if ($childTagName && $sib['tagName'] === $childTagName && $childHeading === null) {
                            $childHeading = $sib;
                            $childStartIdx = $idx + $sibIdx + 1;
                            break;
                        } elseif ($childHeading === null) {
                            $rootContents .= haxcmsSystemHtmlFromEl($sib['text'], $sib['html']);
                        }
                    }
                    $rootItem = $buildItem($rootTitle, $rootSlug, $rootOrder, $parentId, 0, $rootContents !== '' ? $rootContents : haxcmsSystemGetFallbackContent($type));
                    $items[] = $rootItem;
                    $rootOrder += 1;

                    if ($childHeading !== null) {
                        $childOrder = 0;
                        $currentChildIdx = $childStartIdx;
                        while ($currentChildIdx < count($elements)) {
                            // the next top-level heading starts the next page: its child
                            // headings belong to it (parity with haxcms-nodejs)
                            if ($elements[$currentChildIdx]['tagName'] === $rootTagName) {
                                break;
                            }
                            if ($elements[$currentChildIdx]['tagName'] !== $childTagName) {
                                $currentChildIdx++;
                                continue;
                            }
                            $childTitle = $titleOf($elements[$currentChildIdx]);
                            $childSlug = $rootSlug . '/' . $makeSlug($childTitle);
                            $childSiblings = haxcmsSystemCollectSiblingsUntil($elements, $currentChildIdx, array($rootTagName, $childTagName));
                            $childContents = '';
                            foreach ($childSiblings as $sib) {
                                $childContents .= haxcmsSystemHtmlFromEl($sib['text'], $sib['html']);
                            }
                            $childItem = $buildItem($childTitle, $childSlug, $childOrder, $rootItem['id'], 1, $childContents !== '' ? $childContents : '<p></p>');
                            $items[] = $childItem;
                            $childOrder += 1;
                            $currentChildIdx += count($childSiblings) + 1;
                        }
                    }
                }
            }
            break;
        }
        case 'branch': {
            $highestLevel = haxcmsSystemGetHighestHeadingLevel($elements);
            $rootTag = $highestLevel ? 'H' . $highestLevel : null;
            $rootTagName = $rootTag ? $rootTag : null;

            if (!$rootTag) {
                $contents = '';
                foreach ($elements as $el) {
                    $contents .= haxcmsSystemHtmlFromEl($el['text'], $el['html']);
                }
                $items[] = $buildItem($titleValue, $makeSlug($titleValue), 0, $parentId, 0, $contents !== '' ? $contents : '<p></p>');
            } else {
                $rootHeadings = array();
                foreach ($elements as $idx => $el) {
                    if ($el['tagName'] === $rootTagName) {
                        $rootHeadings[] = array('index' => $idx, 'el' => $el);
                    }
                }
                $order = 0;
                foreach ($rootHeadings as $rootData) {
                    $rootHeading = $rootData['el'];
                    $idx = $rootData['index'];
                    $rootTitle = $titleOf($rootHeading);
                    $rootSlug = $makeSlug($rootTitle);
                    $rootSiblings = haxcmsSystemCollectSiblingsUntil($elements, $idx, array($rootTagName));
                    $rootContents = '';
                    if (count($items) === 0) {
                        foreach (haxcmsImportContentBefore($elements, $idx) as $el) {
                            $rootContents .= haxcmsSystemHtmlFromEl($el['text'], $el['html']);
                        }
                    }
                    foreach ($rootSiblings as $sib) {
                        $rootContents .= haxcmsSystemHtmlFromEl($sib['text'], $sib['html']);
                    }
                    $rootItem = $buildItem($rootTitle, $rootSlug, $order, $parentId, 0, $rootContents !== '' ? $rootContents : haxcmsSystemGetFallbackContent($type));
                    $items[] = $rootItem;
                    $order += 1;
                }
            }
            break;
        }
        case 'page':
        default: {
            $contents = '';
            foreach ($elements as $el) {
                $contents .= haxcmsSystemHtmlFromEl($el['text'], $el['html']);
            }
            $items[] = $buildItem($titleValue, $makeSlug($titleValue), 0, $parentId, 0, $contents !== '' ? $contents : '<p></p>');
            break;
        }
    }

    SiteRouteUtils::sendFormattedResponse(
        array('status' => 200, 'data' => array('items' => $items, 'filename' => $filename)),
        array('statusCode' => 200, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
        $context->routeSuffix,
        $apiBasePath
    );
};
