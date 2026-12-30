<?php
include_once dirname(__FILE__) . '/../../../UnicodeTables.php';
include_once dirname(__FILE__) . '/../../../JSONOutlineSchemaItem.php';
include_once dirname(__FILE__) . '/../../../siteRoutes/SiteRouteUtils.php';
// D36: sanitize untrusted HTML in the central import helper so every caller is covered.
include_once dirname(__FILE__) . '/../../../SanitizeContent.php';
include_once dirname(__FILE__) . '/../../../SafeXml.php';

/**
 * Generate a slug from a title.
 * Uses HAXCMS::cleanTitle if available, otherwise applies a simple fallback.
 */
if (!function_exists('haxcmsImportCleanTitle')) {
    function haxcmsImportCleanTitle($title)
    {
        $haxcms = isset($GLOBALS['HAXCMS']) && is_object($GLOBALS['HAXCMS']) ? $GLOBALS['HAXCMS'] : null;
        if ($haxcms !== null && method_exists($haxcms, 'cleanTitle')) {
            return $haxcms->cleanTitle($title);
        }
        $clean = trim($title);
        $clean = str_replace(array('./', '../'), '', $clean);
        $clean = strtolower(str_replace(' ', '-', $clean));
        $clean = preg_replace(UnicodeTables::notLetterOrNumberRun('_\-\/'), '-', $clean);
        $clean = UnicodeTables::lowerCase(preg_replace('/--+/u', '-', (string) $clean));
        return $clean !== '' ? $clean : 'blank';
    }
}

/**
 * Build a JSONOutlineSchemaItem-compatible array for an import item.
 */
if (!function_exists('haxcmsImportBuildItem')) {
    function haxcmsImportBuildItem($title, $slug, $order, $parent, $indent, $contents)
    {
        $item = new JSONOutlineSchemaItem();
        return array(
            'id'          => $item->id,
            'title'       => $title,
            'slug'        => $slug,
            'order'       => $order,
            'parent'      => $parent,
            'indent'      => $indent,
            'location'    => $item->location,
            'description' => $item->description,
            'metadata'    => $item->metadata,
            'contents'    => $contents,
        );
    }
}

// The addresses an imported page had where it came from (haxtheweb/issues#3580),
// as importers put them on a page's `oldAddresses`: paths from the root of the
// old website, percent-decoded, the one visitors used most first. createSite
// makes redirects of them; what can be one is decided there
// (SiteRedirects::imported), so a path that can't be is harmless here.
// Kept the same in haxcms-nodejs (imports/oldAddresses.js).

if (!function_exists('haxcmsImportPathOnSite')) {
    /**
     * A page's web address as a path from the root of its website: '' for the
     * home page and for another website.
     */
    function haxcmsImportPathOnSite($address, $root)
    {
        $base = is_string($root) ? parse_url($root) : false;
        $url = is_string($address) && $address !== '' ? parse_url($address) : false;
        if ($base === false || $url === false || !isset($base['host'])) {
            return '';
        }
        $hostOf = function ($parts) use ($base) {
            // an address with no host is on the same website
            $of = isset($parts['host']) ? $parts : $base;
            return preg_replace('/^www\./', '', strtolower($of['host'])) . ':' . ($of['port'] ?? '');
        };
        if ($hostOf($url) !== $hostOf($base)) {
            return '';
        }
        $decode = function ($path) {
            $decoded = rawurldecode($path);
            return trim(mb_check_encoding($decoded, 'UTF-8') ? $decoded : $path, '/');
        };
        $path = $decode($url['path'] ?? '');
        $folder = $decode($base['path'] ?? '');
        if ($path === $folder) {
            return '';
        }
        return $folder !== '' && strpos($path, $folder . '/') === 0
            ? trim(substr($path, strlen($folder)), '/')
            : $path;
    }
}

if (!function_exists('haxcmsImportBuiltPageAddresses')) {
    /**
     * Where a site builder publishes the page it makes of a file.
     * @param mixed $file guide/intro.md, or the link to it
     * @param bool $clean whether guide/intro comes before guide/intro.html
     * @return array
     */
    function haxcmsImportBuiltPageAddresses($file, $clean = false)
    {
        if (!is_string($file) || preg_match('~^(?:[a-z][a-z0-9+.-]*:|//)~i', $file) === 1) {
            return array();
        }
        $path = preg_replace('~^(?:\.?/)+~', '', explode('?', explode('#', $file)[0])[0]);
        $page = preg_replace('/\.(?:md|qmd|rmd|ipynb|html?)$/iD', '', $path);
        if ($path === '' || substr($path, -1) === '/' || preg_match('~(?:^|/)(?:index|readme)$~iD', $page) === 1) {
            // the page a folder shows
            return array(trim(preg_replace('~(?:^|/)(?:index|readme)$~iD', '', $page), '/'));
        }
        return $clean ? array($page, $page . '.html') : array($page . '.html', $page);
    }
}

if (!function_exists('haxcmsImportKeepOldAddresses')) {
    /** The page with its old addresses on it; one without any gets nothing. */
    function haxcmsImportKeepOldAddresses(array $item, array $addresses)
    {
        $list = array_values(array_unique(array_filter($addresses, function ($address) {
            return is_string($address) && $address !== '';
        }), SORT_STRING));
        if (count($list) > 0) {
            $item['oldAddresses'] = $list;
        }
        return $item;
    }
}

// elements that sit inside a line of text, so text beside them belongs to the
// same paragraph. Same list as haxcms-nodejs importUtils INLINE_TAGS.
if (!defined('HAXCMS_IMPORT_INLINE_TAGS')) {
    define('HAXCMS_IMPORT_INLINE_TAGS', array(
        'a', 'abbr', 'b', 'bdi', 'bdo', 'br', 'cite', 'code', 'data', 'del', 'dfn',
        'em', 'font', 'i', 'img', 'ins', 'kbd', 'mark', 'q', 's', 'samp', 'small',
        'span', 'strong', 'sub', 'sup', 'time', 'u', 'var', 'wbr',
    ));
}
/**
 * Parse a simple HTML string into an array of element descriptors.
 * Uses body-first extraction for full HTML documents.
 */
if (!function_exists('haxcmsImportSimpleHtmlToElements')) {
    function haxcmsImportSimpleHtmlToElements($html)
    {
        $elements = array();
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        @$dom->loadHTML('<?xml encoding="UTF-8"?><div id="import-wrapper">' . $html . '</div>');
        // We always wrap the fragment in <div id="import-wrapper">, so prefer
        // that wrapper and iterate its direct children (the headings/paragraphs).
        // loadHTML() synthesizes a <body> even for fragments, and that body's
        // only child is the wrapper div itself — so preferring body would yield
        // a single DIV element and hide every heading from the hierarchy
        // builder (the bug that flattened PDF/PPTX imports). Fall back to body
        // only when the wrapper was not injected (full-document input).
        $source = $dom->getElementById('import-wrapper');
        if (!$source) {
            $source = $dom->getElementsByTagName('body')->item(0);
        }
        if (!$source) {
            return $elements;
        }
        // A whole exported site arrives wrapped in one container
        // (<haxcms-print-theme>, <main>, <article>...) holding its headings.
        // Step into a lone non-heading wrapper so those headings become pages,
        // the way the Node backend finds them (parity with haxcms-nodejs
        // importHtmlToItems).
        $source = haxcmsImportUnwrapLoneContainer($source);
        // haxtheweb/issues#3542 A9: text written straight into the body
        // ("<p>One</p> Two<br>Three") is page content too. Every run of text
        // and inline elements between blocks that holds any text becomes one
        // paragraph, so importing keeps it instead of keeping the blocks
        // only. A run with no text (an image or a link on its own) stays as
        // it was. Same rule as haxcms-nodejs importUtils wrapLooseText.
        // the source's children, grouped: a block element alone, or a run
        // of text and inline elements between blocks
        $groups = array();
        $run = null;
        foreach ($source->childNodes as $child) {
            $inline = $child->nodeType === XML_TEXT_NODE
                || ($child instanceof DOMElement && in_array(strtolower($child->tagName), HAXCMS_IMPORT_INLINE_TAGS, true));
            if ($inline) {
                if ($run === null) {
                    $run = array('nodes' => array(), 'text' => false);
                }
                $run['nodes'][] = $child;
                if ($child->nodeType === XML_TEXT_NODE && preg_replace('/[ \t\n\r\f]+/', '', $child->textContent) !== '') {
                    $run['text'] = true;
                }
                continue;
            }
            if ($run !== null) {
                $groups[] = $run;
                $run = null;
            }
            if ($child instanceof DOMElement) {
                $groups[] = array('nodes' => array($child), 'text' => false);
            }
        }
        if ($run !== null) {
            $groups[] = $run;
        }
        foreach ($groups as $group) {
            if ($group['text']) {
                $inner = '';
                $text = '';
                foreach ($group['nodes'] as $node) {
                    $inner .= $dom->saveHTML($node);
                    $text .= $node->textContent;
                }
                $elements[] = array(
                    'tagName' => 'P',
                    'html'    => '<p>' . trim($inner, " \t\n\r\f") . '</p>',
                    'text'    => trim($text),
                );
                continue;
            }
            foreach ($group['nodes'] as $node) {
                if ($node instanceof DOMElement) {
                    $elements[] = array(
                        'tagName' => strtoupper($node->tagName),
                        'html'    => $dom->saveHTML($node),
                        'text'    => trim($node->textContent),
                    );
                }
            }
        }
        return $elements;
    }
}

/**
 * Whether an element holds an h1-h6 anywhere inside it.
 */
if (!function_exists('haxcmsImportHasHeading')) {
    function haxcmsImportHasHeading(DOMElement $el): bool
    {
        for ($level = 1; $level <= 6; $level++) {
            if ($el->getElementsByTagName('h' . $level)->length > 0) {
                return true;
            }
        }
        return false;
    }
}

/**
 * Follow a chain of lone container elements down to the one holding the content.
 * A node whose only element child is a non-heading element with headings
 * inside it is a wrapper; text beside it keeps the node as the source.
 */
if (!function_exists('haxcmsImportUnwrapLoneContainer')) {
    function haxcmsImportUnwrapLoneContainer(DOMNode $source): DOMNode
    {
        while (true) {
            $only = null;
            $count = 0;
            foreach ($source->childNodes as $child) {
                if ($child->nodeType === XML_ELEMENT_NODE) {
                    $only = $child;
                    $count++;
                }
                elseif ($child->nodeType === XML_TEXT_NODE && trim($child->textContent) !== '') {
                    return $source;
                }
            }
            if ($count !== 1 || preg_match('/^h[1-6]$/i', $only->nodeName)) {
                return $source;
            }
            // only a wrapper around headings: a lone list, table or plain div
            // without headings stays whole
            if (!($only instanceof DOMElement) || !haxcmsImportHasHeading($only)) {
                return $source;
            }
            $source = $only;
        }
    }
}

/**
 * The item id -> parent id map a site export carries in data-item-parents on
 * its container, or array() when it's missing or not a JSON object of strings.
 *
 * @return array<string, string>
 */
if (!function_exists('haxcmsImportReadItemParents')) {
    function haxcmsImportReadItemParents(?DOMElement $el): array
    {
        $raw = $el !== null ? $el->getAttribute('data-item-parents') : '';
        if ($raw === '') {
            return array();
        }
        $value = json_decode($raw);
        if (!($value instanceof stdClass)) {
            return array();
        }
        $parents = array();
        foreach (get_object_vars($value) as $key => $parent) {
            if (is_string($parent)) {
                $parents[(string) $key] = $parent;
            }
        }
        return $parents;
    }
}

/**
 * Pages of a HAXcms site export, or null when the HTML isn't one.
 *
 * Two export shapes carry their pages as blocks: the document export
 * (main[data-haxcms-export="site"] > article[data-item-id], each article's
 * first heading its title) and the wrapped export (a container with
 * data-item-parents around a heading followed by div[data-jos-item-id] for
 * each page). The container's data-item-parents (exports made since it was
 * added) says each page's parent, so the outline comes back as it was; older
 * document exports import flat in order. div[data-jos-item-id] blocks without
 * that container (older wrapped exports, hand-made files) are left to the
 * heading-based import. haxcms-nodejs readSiteExportBlocks keeps the same
 * rules.
 *
 * @return array<int, array{id: string, parent: string, title: string, contents: string}>|null
 */
if (!function_exists('haxcmsImportSiteExportBlocks')) {
    function haxcmsImportSiteExportBlocks($html)
    {
        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        @$dom->loadHTML('<?xml encoding="UTF-8"?><div id="import-wrapper">' . $html . '</div>');
        $xpath = new DOMXPath($dom);
        $isHeading = function ($node) {
            return $node instanceof DOMElement && preg_match('/^h[1-6]$/i', $node->nodeName) === 1;
        };
        $blocks = array();
        $mains = $xpath->query('//main[@data-haxcms-export="site"]');
        $main = ($mains !== false && $mains->length > 0) ? $mains->item(0) : null;
        $articles = array();
        if ($main instanceof DOMElement) {
            foreach ($main->childNodes as $child) {
                if ($child instanceof DOMElement && strtolower($child->nodeName) === 'article' && $child->hasAttribute('data-item-id')) {
                    $articles[] = $child;
                }
            }
        }
        if (count($articles) > 0) {
            $parents = haxcmsImportReadItemParents($main instanceof DOMElement ? $main : null);
            foreach ($articles as $article) {
                $title = '';
                $contents = '';
                foreach ($article->childNodes as $child) {
                    if ($child->nodeType !== XML_ELEMENT_NODE) {
                        continue;
                    }
                    if ($title === '' && $isHeading($child)) {
                        $title = trim($child->textContent);
                    }
                    else {
                        $contents .= $dom->saveHTML($child);
                    }
                }
                $id = (string) $article->getAttribute('data-item-id');
                $blocks[] = array(
                    'id' => $id,
                    'parent' => isset($parents[$id]) ? $parents[$id] : '',
                    'title' => $title,
                    'contents' => $contents,
                );
            }
            return $blocks;
        }
        $containers = $xpath->query('//*[@data-item-parents]');
        $container = ($containers !== false && $containers->length > 0) ? $containers->item(0) : null;
        if (!($container instanceof DOMElement)) {
            return null;
        }
        $divs = $xpath->query('.//div[@data-jos-item-id]', $container);
        if ($divs === false || $divs->length === 0) {
            return null;
        }
        $parents = haxcmsImportReadItemParents($container);
        foreach ($divs as $div) {
            if (!($div instanceof DOMElement)) {
                continue;
            }
            $heading = $div->previousSibling;
            while ($heading !== null && $heading->nodeType !== XML_ELEMENT_NODE) {
                $heading = $heading->previousSibling;
            }
            if (!$isHeading($heading)) {
                return null;
            }
            $contents = '';
            foreach ($div->childNodes as $child) {
                if ($child->nodeType === XML_ELEMENT_NODE) {
                    $contents .= $dom->saveHTML($child);
                }
            }
            $id = (string) $div->getAttribute('data-jos-item-id');
            $blocks[] = array(
                'id' => $id,
                'parent' => isset($parents[$id]) ? $parents[$id] : '',
                'title' => trim($heading->textContent),
                'contents' => $contents,
            );
        }
        return $blocks;
    }
}

/**
 * Pages for the blocks of a site export. An export lists pages in outline
 * order, which can put a page before its parent, so every page is made first
 * and parents are linked second. In a parent chain that loops back on itself
 * the first page found becomes top level. Parity with haxcms-nodejs
 * importSiteExportBlocks.
 */
if (!function_exists('haxcmsImportSiteExportItems')) {
    function haxcmsImportSiteExportItems($blocks, $parentId, $type)
    {
        $count = count($blocks);
        $titles = array();
        $byExportId = array();
        foreach ($blocks as $i => $block) {
            $title = trim(preg_replace('/\s+/u', ' ', $block['title']));
            $titles[$i] = $title !== '' ? $title : 'Untitled';
            if ($block['id'] !== '' && !isset($byExportId[$block['id']])) {
                $byExportId[$block['id']] = $i;
            }
        }
        $parentOf = array();
        foreach ($blocks as $i => $block) {
            $p = ($block['parent'] !== '' && isset($byExportId[$block['parent']])) ? $byExportId[$block['parent']] : null;
            $parentOf[$i] = ($p !== null && $p !== $i) ? $p : null;
        }
        $depthOf = function ($i) use (&$parentOf, $count) {
            $depth = 0;
            $at = $parentOf[$i];
            while ($at !== null && $depth <= $count) {
                $depth++;
                $at = $parentOf[$at];
            }
            return $at !== null ? -1 : $depth;
        };
        foreach (array_keys($blocks) as $i) {
            if ($depthOf($i) < 0) {
                $parentOf[$i] = null;
            }
        }
        $slugOf = function ($i) use (&$slugOf, &$parentOf, $titles) {
            $p = $parentOf[$i];
            return ($p !== null ? $slugOf($p) . '/' : '') . haxcmsImportCleanTitle($titles[$i]);
        };
        $items = array();
        foreach ($blocks as $i => $block) {
            $items[$i] = haxcmsImportBuildItem($titles[$i], '', 0, null, 0, $block['contents']);
        }
        $order = array();
        foreach ($blocks as $i => $block) {
            $p = $parentOf[$i];
            $items[$i]['parent'] = $p !== null ? $items[$p]['id'] : $parentId;
            $items[$i]['indent'] = $depthOf($i);
            $items[$i]['slug'] = $slugOf($i);
            $key = (string) $items[$i]['parent'];
            $items[$i]['order'] = isset($order[$key]) ? $order[$key] : 0;
            $order[$key] = $items[$i]['order'] + 1;
            if ($items[$i]['contents'] === '') {
                $items[$i]['contents'] = $p !== null ? '<p></p>' : haxcmsImportGetFallbackContent($type);
            }
        }
        return array_values($items);
    }
}

/**
 * Collect sibling elements until a heading of the specified tag names is encountered.
 */
if (!function_exists('haxcmsImportCollectSiblingsUntil')) {
    function haxcmsImportCollectSiblingsUntil($elements, $startIndex, $stopTags)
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
}

/**
 * The elements before $index, without empty paragraphs (the blank lines Word
 * puts at the top). Splitting a document at its headings starts at the first
 * one, so what comes before it goes at the top of the first page: an import
 * never drops content. Same rule as haxcms-nodejs importUtils contentBefore.
 */
if (!function_exists('haxcmsImportContentBefore')) {
    function haxcmsImportContentBefore($elements, $index)
    {
        $before = array();
        foreach (array_slice($elements, 0, $index) as $el) {
            if (preg_match('/^<p[^>]*>[ \t\r\n]*<\/p>$/i', trim($el['html'])) !== 1) {
                $before[] = $el;
            }
        }
        return $before;
    }
}

/**
 * Find the highest (lowest numeric) heading level present in parsed elements.
 */
if (!function_exists('haxcmsImportGetHighestHeadingLevel')) {
    function haxcmsImportGetHighestHeadingLevel($elements)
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
}

/**
 * Return fallback content string based on site type.
 */
if (!function_exists('haxcmsImportGetFallbackContent')) {
    function haxcmsImportGetFallbackContent($type)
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
}

/**
 * Convert DOCX word/document.xml into a simplified HTML string using DOMDocument.
 */
/**
 * Load image relationship targets from an open DOCX ZipArchive into a map of
 * rId => data URI. Used so convertDocxXmlToHtml can emit <img src="data:...">
 * the same way mammoth does on Node (required for MaterializeInlineImages).
 *
 * @param ZipArchive $zip Open DOCX archive
 * @return array
 */
if (!function_exists('haxcmsImportLoadDocxMediaMapFromZip')) {
    function haxcmsImportLoadDocxMediaMapFromZip($zip)
    {
        $map = array();
        if (!($zip instanceof ZipArchive)) {
            return $map;
        }
        $relsXml = $zip->getFromName('word/_rels/document.xml.rels');
        if ($relsXml === false || $relsXml === '') {
            return $map;
        }
        $relsDoc = new DOMDocument();
        // Security (SEC-DOS, SEC-UPLOAD): no DOCTYPE/ENTITY, no network (SafeXml)
        if (!SafeXml::loadInto($relsDoc, $relsXml)) {
            return $map;
        }
        $relNs = 'http://schemas.openxmlformats.org/package/2006/relationships';
        $imageType = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image';
        $mimeByExt = array(
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'bmp' => 'image/bmp',
            'tif' => 'image/tiff',
            'tiff' => 'image/tiff',
        );
        $relationships = $relsDoc->getElementsByTagNameNS($relNs, 'Relationship');
        if ($relationships->length === 0) {
            // Some writers omit the default NS prefix
            $relationships = $relsDoc->getElementsByTagName('Relationship');
        }
        foreach ($relationships as $rel) {
            $type = $rel->getAttribute('Type');
            if ($type !== $imageType) {
                continue;
            }
            $id = $rel->getAttribute('Id');
            $target = $rel->getAttribute('Target');
            if ($id === '' || $target === '') {
                continue;
            }
            // Targets are relative to word/
            $target = str_replace('\\', '/', $target);
            if (strpos($target, '/') === 0) {
                $target = ltrim($target, '/');
            }
            if (strpos($target, '../') === 0) {
                // unusual; skip traversal outside package
                continue;
            }
            $zipPath = 'word/' . $target;
            // normalize ./media/foo -> word/media/foo
            $zipPath = preg_replace('#/\./#', '/', $zipPath);
            $bytes = $zip->getFromName($zipPath);
            if ($bytes === false) {
                // try Target as-is (already word/...)
                $bytes = $zip->getFromName($target);
            }
            if ($bytes === false || $bytes === '') {
                continue;
            }
            $ext = strtolower(pathinfo($target, PATHINFO_EXTENSION));
            $mime = isset($mimeByExt[$ext]) ? $mimeByExt[$ext] : 'application/octet-stream';
            // Only emit raster types MaterializeInlineImages can save
            if (strpos($mime, 'image/') !== 0 || $mime === 'image/svg+xml') {
                continue;
            }
            $map[$id] = 'data:' . $mime . ';base64,' . base64_encode($bytes);
        }
        return $map;
    }
}

/**
 * Convert DOCX word/document.xml into simplified HTML.
 * Optional $mediaMap (rId => data URI) emits inline <img> for drawings so
 * downstream MaterializeInlineImages can persist them as site files (#2945).
 *
 * @param string $xmlString
 * @param array $mediaMap
 * @return string
 */
if (!function_exists('haxcmsImportConvertDocxXmlToHtml')) {
    function haxcmsImportConvertDocxXmlToHtml($xmlString, $mediaMap = array())
    {
        if (!is_array($mediaMap)) {
            $mediaMap = array();
        }
        $doc = new DOMDocument();
        $doc->preserveWhiteSpace = false;
        // Security (SEC-DOS, SEC-UPLOAD): no DOCTYPE/ENTITY, no network (SafeXml)
        SafeXml::loadInto($doc, $xmlString);
        $ns = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
        $aNs = 'http://schemas.openxmlformats.org/drawingml/2006/main';
        $rNs = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $html = '';
        $paragraphs = $doc->getElementsByTagNameNS($ns, 'p');
        foreach ($paragraphs as $p) {
            $tag = 'p';
            $pPr = $p->getElementsByTagNameNS($ns, 'pPr')->item(0);
            if ($pPr) {
                $pStyle = $pPr->getElementsByTagNameNS($ns, 'pStyle')->item(0);
                if ($pStyle) {
                    // w:val is namespaced; getAttribute('val') always returns ''.
                    // Use getAttributeNS so headings are detected (parity with importDocx.php).
                    $styleVal = $pStyle->getAttributeNS($ns, 'val');
                    if ($styleVal === 'Heading1') {
                        $tag = 'h1';
                    }
                    elseif ($styleVal === 'Heading2') {
                        $tag = 'h2';
                    }
                    elseif ($styleVal === 'Heading3') {
                        $tag = 'h3';
                    }
                    elseif ($styleVal === 'Heading4') {
                        $tag = 'h4';
                    }
                    elseif ($styleVal === 'Heading5') {
                        $tag = 'h5';
                    }
                    elseif ($styleVal === 'Heading6') {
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

                // Inline drawings (mammoth parity): a:blip r:embed -> data URI img
                if (count($mediaMap) > 0) {
                    $blips = $r->getElementsByTagNameNS($aNs, 'blip');
                    if ($blips->length === 0) {
                        $blips = $r->getElementsByTagName('blip');
                    }
                    // an older way to place a picture, which HAX's own Word
                    // export writes too: v:imagedata r:id
                    $pictures = array_merge(
                        iterator_to_array($blips, false),
                        iterator_to_array($r->getElementsByTagNameNS('urn:schemas-microsoft-com:vml', 'imagedata'), false)
                    );
                    foreach ($pictures as $blip) {
                        $reference = $blip->localName === 'imagedata' ? 'id' : 'embed';
                        $embedId = $blip->getAttributeNS($rNs, $reference);
                        if ($embedId === '') {
                            $embedId = $blip->getAttribute('r:' . $reference);
                        }
                        if ($embedId === '' || !isset($mediaMap[$embedId])) {
                            continue;
                        }
                        $dataUri = $mediaMap[$embedId];
                        // data URIs are generated by us from package bytes; still escape quotes
                        $safeSrc = htmlspecialchars($dataUri, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                        $textContent .= '<img src="' . $safeSrc . '" alt="" />';
                    }
                }
            }
            if ($textContent !== '') {
                $html .= '<' . $tag . '>' . $textContent . '</' . $tag . '>' . "\n";
            }
            elseif ($tag === 'p') {
                $html .= '<p></p>' . "\n";
            }
        }
        return trim($html);
    }
}

/**
 * Parse HTML from an import wrapper into a JSON Outline Schema items array.
 *
 * @param string $html       Raw HTML string to parse
 * @param array  $options    Keys: titleValue, method (site|branch|page), type, parentId
 * @return array             Array of item arrays
 */
if (!function_exists('haxcmsImportHtmlToItems')) {
    function haxcmsImportHtmlToItems($html, $options = array())
    {
        $method       = isset($options['method'])       ? $options['method']       : 'site';
        $type         = isset($options['type'])         ? $options['type']         : '';
        $parentId     = isset($options['parentId'])     ? $options['parentId']     : null;
        $titleValue   = isset($options['titleValue'])   ? $options['titleValue']   : 'import';
        $skipSanitize = isset($options['skipSanitize']) ? (bool) $options['skipSanitize'] : false;

        // D36: sanitize untrusted HTML once, centrally, so all import callers are protected.
        //
        // Callers that already produce trusted, programmatically-generated markup
        // (not arbitrary untrusted HTML) may opt out via `skipSanitize`. This is used
        // by the PDF importer so that inline `<img src="data:...">` tags it emits
        // survive in the route's JSON response; `SanitizeContent` strips bare `img
        // src="data:..."` as a security measure (see SanitizeContent::DATA_IMAGE_URL_ATTRIBUTE_NAMES),
        // so sanitizing here would silently destroy the image data before a later
        // createNode/addPage call ever gets a chance to materialize it into a
        // `<media-image>` tag. The later createNode/addPage call still runs
        // MaterializeInlineImages::materialize() followed by sanitizeHTMLForStorage(),
        // so the content is sanitized before it is ever persisted.
        if (!$skipSanitize) {
            $html = SanitizeContent::sanitizeUntrustedHTML($html);
        }

        $elements = haxcmsImportSimpleHtmlToElements($html);
        $items    = array();

        switch ($method) {
            case 'site': {
                $exportBlocks = haxcmsImportSiteExportBlocks($html);
                if (is_array($exportBlocks) && count($exportBlocks) > 0) {
                    $items = haxcmsImportSiteExportItems($exportBlocks, $parentId, $type);
                    break;
                }
                $highestLevel = haxcmsImportGetHighestHeadingLevel($elements);
                $rootTag      = $highestLevel ? 'H' . $highestLevel : null;
                $childTag     = ($highestLevel && $highestLevel < 4) ? 'H' . ($highestLevel + 1) : null;

                if (!$rootTag) {
                    $contents = '';
                    foreach ($elements as $el) { $contents .= $el['html']; }
                    $items[] = haxcmsImportBuildItem($titleValue, haxcmsImportCleanTitle($titleValue), 0, $parentId, 0, $contents !== '' ? $contents : '<p></p>');
                } else {
                    $rootHeadings = array();
                    foreach ($elements as $idx => $el) {
                        if ($el['tagName'] === $rootTag) {
                            $rootHeadings[] = array('index' => $idx, 'el' => $el);
                        }
                    }
                    $rootOrder = 0;
                    foreach ($rootHeadings as $rootData) {
                        $rootHeading  = $rootData['el'];
                        $idx          = $rootData['index'];
                        $rootTitle    = $rootHeading['text'];
                        $rootSlug     = haxcmsImportCleanTitle($rootTitle);
                        $rootSiblings = haxcmsImportCollectSiblingsUntil($elements, $idx, array($rootTag));
                        $rootContents = '';
                        if (count($items) === 0) {
                            foreach (haxcmsImportContentBefore($elements, $idx) as $el) { $rootContents .= $el['html']; }
                        }
                        $childHeading = null;
                        $childStartIdx = null;
                        foreach ($rootSiblings as $sibIdx => $sib) {
                            if ($childTag && $sib['tagName'] === $childTag && $childHeading === null) {
                                $childHeading  = $sib;
                                $childStartIdx = $idx + $sibIdx + 1;
                                break;
                            } elseif ($childHeading === null) {
                                $rootContents .= $sib['html'];
                            }
                        }
                        $rootItem = haxcmsImportBuildItem($rootTitle, $rootSlug, $rootOrder, $parentId, 0, $rootContents !== '' ? $rootContents : haxcmsImportGetFallbackContent($type));
                        $items[]  = $rootItem;
                        $rootOrder++;

                        if ($childHeading !== null) {
                            $childOrder    = 0;
                            $currentChildIdx = $childStartIdx;
                            while ($currentChildIdx < count($elements)) {
                                // the next top-level heading starts the next page: its child
                                // headings belong to it (parity with haxcms-nodejs)
                                if ($elements[$currentChildIdx]['tagName'] === $rootTag) {
                                    break;
                                }
                                if ($elements[$currentChildIdx]['tagName'] !== $childTag) {
                                    $currentChildIdx++;
                                    continue;
                                }
                                $childTitle    = $elements[$currentChildIdx]['text'];
                                $childSlug     = $rootSlug . '/' . haxcmsImportCleanTitle($childTitle);
                                $childSiblings = haxcmsImportCollectSiblingsUntil($elements, $currentChildIdx, array($rootTag, $childTag));
                                $childContents = '';
                                foreach ($childSiblings as $sib) { $childContents .= $sib['html']; }
                                $items[]     = haxcmsImportBuildItem($childTitle, $childSlug, $childOrder, $rootItem['id'], 1, $childContents !== '' ? $childContents : '<p></p>');
                                $childOrder++;
                                $currentChildIdx += count($childSiblings) + 1;
                            }
                        }
                    }
                }
                break;
            }
            case 'branch': {
                $highestLevel = haxcmsImportGetHighestHeadingLevel($elements);
                $rootTag      = $highestLevel ? 'H' . $highestLevel : null;

                if (!$rootTag) {
                    $contents = '';
                    foreach ($elements as $el) { $contents .= $el['html']; }
                    $items[] = haxcmsImportBuildItem($titleValue, haxcmsImportCleanTitle($titleValue), 0, $parentId, 0, $contents !== '' ? $contents : '<p></p>');
                } else {
                    $rootHeadings = array();
                    foreach ($elements as $idx => $el) {
                        if ($el['tagName'] === $rootTag) {
                            $rootHeadings[] = array('index' => $idx, 'el' => $el);
                        }
                    }
                    $order = 0;
                    foreach ($rootHeadings as $rootData) {
                        $rootHeading  = $rootData['el'];
                        $idx          = $rootData['index'];
                        $rootTitle    = $rootHeading['text'];
                        $rootSlug     = haxcmsImportCleanTitle($rootTitle);
                        $rootSiblings = haxcmsImportCollectSiblingsUntil($elements, $idx, array($rootTag));
                        $rootContents = '';
                        if (count($items) === 0) {
                            foreach (haxcmsImportContentBefore($elements, $idx) as $el) { $rootContents .= $el['html']; }
                        }
                        foreach ($rootSiblings as $sib) { $rootContents .= $sib['html']; }
                        $items[] = haxcmsImportBuildItem($rootTitle, $rootSlug, $order, $parentId, 0, $rootContents !== '' ? $rootContents : haxcmsImportGetFallbackContent($type));
                        $order++;
                    }
                }
                break;
            }
            case 'page':
            default: {
                $contents = '';
                foreach ($elements as $el) { $contents .= $el['html']; }
                $items[] = haxcmsImportBuildItem($titleValue, haxcmsImportCleanTitle($titleValue), 0, $parentId, 0, $contents !== '' ? $contents : '<p></p>');
                break;
            }
        }

        return $items;
    }
}
