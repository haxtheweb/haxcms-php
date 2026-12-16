<?php
include_once dirname(__FILE__) . '/../../siteRoutes/SiteRouteUtils.php';
include_once dirname(__FILE__) . '/imports/importUtils.php';

$__vendorAutoload = dirname(__FILE__) . '/../../../vendor/autoload.php';
if (file_exists($__vendorAutoload)) {
    require_once $__vendorAutoload;
}

/**
 * Convert a PDF into a simplified semantic HTML string using a font-size
 * heuristic — a faithful port of the Node.js pdfToSemanticHtml.js converter.
 *
 * PDF has no "heading" semantic; the base spec stores positioned glyphs with
 * font and size. Node infers headings by weighting font sizes across all text
 * runs (most-used size = body; sizes > body*1.15 = h1/h2/h3 candidates) and
 * promoting a line only when it also looks like a heading. This replicates
 * that algorithm with Smalot\PdfParser's getDataTm() (text-matrix + font id
 * + font size when Config::setDataTmFontInfoHasToBeIncluded is true), so the
 * shared hierarchy builder receives real <h1>/<h2>/<h3> tags the same way the
 * Node import does.
 *
 * Constants mirror pdfToSemanticHtml.js exactly so behavior stays in parity.
 */
if (!function_exists('haxcmsSystemConvertPdfToSemanticHtml')) {
    function haxcmsSystemConvertPdfToSemanticHtml($tmpPath)
    {
        $DEFAULT_FONT_SIZE = 12.0;
        $HEADING_TOLERANCE = 0.75;
        $Y_ALIGNMENT_TOLERANCE = 2.0;
        $MAX_HEADING_WORDS = 16;
        $MAX_HEADING_LENGTH = 140;
        // Below this size (either dimension) an extracted image is almost
        // always a decorative artifact or gradient fill. Mirrors Node's
        // MIN_IMAGE_DIMENSION in pdfToSemanticHtml.js.
        $MIN_IMAGE_DIMENSION = 16.0;
        // An image taller than a page is painted on every page it spans (same
        // image object); remember extracted images so each imports once.
        // Mirrors Node's seenImages in pdfToSemanticHtml.js.
        $seenImages = array();

        // Enable font id + size in getDataTm() rows (shape: [Tm, text, fontId, fontSize]).
        $config = new \Smalot\PdfParser\Config();
        $config->setDataTmFontInfoHasToBeIncluded(true);
        $parser = new \Smalot\PdfParser\Parser(array(), $config);
        $pdf    = $parser->parseFile($tmpPath);
        $pages  = $pdf->getPages();

        // Stage 1: per page, normalize text runs into visual lines (grouped by y).
        $pageLines = array();
        foreach ($pages as $page) {
            $dataCommands = array();
            try {
                $dataCommands = $page->getDataCommands();
            } catch (\Throwable $e) {
                $dataCommands = array();
            }
            $tmData = $page->getDataTm($dataCommands ? $dataCommands : null);
            // getDataTm() composes a cm with the earlier one in the wrong
            // order, so a page that starts with a flip (Chrome / Skia:
            // "0.24 0 0 -0.24 0 792 cm") reports y values far outside the
            // page. Where that happens and our own walk of the same commands
            // puts every line on the page, use its y instead, so lines and
            // images share one space and images interleave (#3181).
            $truePositions = haxcmsSystemPdfTruePositionsWhenNeeded($page, $tmData, $dataCommands);
            $runs   = array();
            $fontMetrics = array();
            foreach ($tmData as $rowIndex => $row) {
                if (!is_array($row) || count($row) < 4) {
                    continue;
                }
                $matrix   = $row[0];
                $text     = (string) $row[1];
                $fontSize = (float) $row[3];
                if (!is_array($matrix) || count($matrix) < 6) {
                    continue;
                }
                $x       = (float) $matrix[4];
                $y       = (float) $matrix[5];
                if ($truePositions !== null && isset($truePositions[$rowIndex])) {
                    $y = $truePositions[$rowIndex];
                }
                $vScale  = (float) $matrix[3];
                // Effective rendered size = declared font size × vertical scale
                // (the text matrix already folds in the CTM). Mirrors Node's
                // getItemFontSize fallback to transform[3].
                $effSize = $fontSize * abs($vScale);
                $clean   = trim(preg_replace('/\s+/u', ' ', $text));
                if ($clean === '') {
                    continue;
                }
                // Advance width of the run in page units, from the font's
                // glyph widths (null when the font has none we can read).
                // Without it the row builder can only guess where a run ends,
                // which scatters spaces through words in PDFs that write text
                // as many short runs (Chrome / Skia). Node parity: pdf.js
                // item.width in pdfToSemanticHtml.js.
                $fontId = (string) $row[2];
                if (!array_key_exists($fontId, $fontMetrics)) {
                    $font = null;
                    try {
                        $font = $page->getFont($fontId);
                    } catch (\Throwable $e) {
                        $font = null;
                    }
                    $fontMetrics[$fontId] = $font ? haxcmsSystemGetPdfFontMetrics($font) : null;
                }
                $units = haxcmsSystemPdfTextWidthUnits($text, $fontMetrics[$fontId]);
                $runs[] = array(
                    'text'    => $clean,
                    'x'       => $x,
                    'y'       => $y,
                    'effSize' => $effSize,
                    'width'   => $units === null ? null : ($units / 1000) * $fontSize * abs((float) $matrix[0]),
                    'spaceBefore' => (bool) preg_match('/^\s/u', $text),
                    'spaceAfter'  => (bool) preg_match('/\s$/u', $text),
                );
            }

            // Group runs into rows by y (within tolerance), then concat each row
            // left-to-right by x, tracking the max effective size on the line.
            $rows = array();
            foreach ($runs as $r) {
                $matched = false;
                foreach ($rows as &$row) {
                    if (abs($row['y'] - $r['y']) <= $Y_ALIGNMENT_TOLERANCE) {
                        $row['items'][] = $r;
                        $matched = true;
                        break;
                    }
                }
                unset($row);
                if (!$matched) {
                    $rows[] = array('y' => $r['y'], 'items' => array($r));
                }
            }
            foreach ($rows as &$row) {
                usort($row['items'], function ($a, $b) {
                    return $a['x'] <=> $b['x'];
                });
                $lineText = '';
                // Node starts a line's size at the default (12) and takes the
                // largest run, so no line measures smaller than that
                $maxEff   = $DEFAULT_FONT_SIZE;
                $prev     = null;
                foreach ($row['items'] as $it) {
                    if ($prev) {
                        // A space glyph at the end or start of a run is a word
                        // break. Otherwise measure the gap from where the
                        // previous run really ends; without its width, fall
                        // back to the old estimate.
                        if ($prev['width'] !== null) {
                            $gap = $it['x'] - ($prev['x'] + $prev['width']);
                        } else {
                            $gap = $it['x'] - ($prev['x'] + $it['effSize'] * 0.5);
                        }
                        $wordBreak = $prev['spaceAfter'] || $it['spaceBefore'] || $gap > $it['effSize'] * 0.2;
                        if ($wordBreak && !preg_match('/ $/', $lineText)) {
                            $lineText .= ' ';
                        }
                    }
                    $lineText .= $it['text'];
                    if ($it['effSize'] > $maxEff) {
                        $maxEff = $it['effSize'];
                    }
                    $prev = $it;
                }
                $row['text'] = trim(preg_replace('/\s+/u', ' ', $lineText));
                $row['effSize'] = $maxEff;
            }
            unset($row);

            // PDF origin is bottom-left; higher y = higher on page, so sort
            // descending to read top-to-bottom.
            usort($rows, function ($a, $b) {
                return $b['y'] <=> $a['y'];
            });
            // Images with a known position go in reading order between the
            // lines around them (a line whose baseline is below an image's
            // top edge comes after it); any without one keep the old place
            // after the page text. Node parity: linesToSemanticHtml.
            $pageImages = haxcmsSystemExtractPdfPageImages($page, $MIN_IMAGE_DIMENSION, $seenImages);
            $placedImages = array();
            $trailingImages = array();
            foreach ($pageImages as $image) {
                if ($image['top'] !== null) {
                    $placedImages[] = $image;
                } else {
                    $trailingImages[] = $image;
                }
            }
            usort($placedImages, function ($a, $b) {
                return $b['top'] <=> $a['top'];
            });
            // getDataTm() does not always apply a transform set before the
            // text objects (Chrome/Skia flips the page with a top-level cm),
            // which leaves line y values in a different space than the image
            // tops. Only interleave when every line sits inside the page box;
            // otherwise keep images after the page text.
            $pageTop = haxcmsSystemGetPdfPageTop($page);
            $positionsAgree = ($pageTop !== null);
            if ($positionsAgree) {
                foreach ($rows as $row) {
                    if ($row['y'] < -1 || $row['y'] > $pageTop + 1) {
                        $positionsAgree = false;
                        break;
                    }
                }
            }
            if (!$positionsAgree) {
                $trailingImages = array_merge($placedImages, $trailingImages);
                $placedImages = array();
            }
            foreach ($rows as $row) {
                if ($row['text'] === '') {
                    continue;
                }
                $before = array();
                while (count($placedImages) > 0 && $placedImages[0]['top'] > $row['y']) {
                    $image = array_shift($placedImages);
                    $before[] = $image['tag'];
                }
                if (count($before) > 0) {
                    $pageLines[] = array('text' => '', 'effSize' => 0, 'images' => $before);
                }
                $pageLines[] = array('text' => $row['text'], 'effSize' => $row['effSize']);
            }
            $after = array();
            foreach (array_merge($placedImages, $trailingImages) as $image) {
                $after[] = $image['tag'];
            }
            if (count($after) > 0) {
                $pageLines[] = array('text' => '', 'effSize' => 0, 'images' => $after);
            }
            // Node builds each page's HTML on its own: a paragraph or list
            // never runs on into the next page
            $pageLines[] = array('pageEnd' => true);
        }

        $hasContent = false;
        foreach ($pageLines as $line) {
            if (!isset($line['pageEnd'])) {
                $hasContent = true;
                break;
            }
        }
        if (!$hasContent) {
            return '<p></p>';
        }

        // Stage 2: font stats → body size → heading candidates (Node parity).
        $stats = array();
        foreach ($pageLines as $line) {
            if (isset($line['images']) || isset($line['pageEnd'])) {
                continue;
            }
            $size = haxcmsSystemNormalizePdfFontSize($line['effSize']);
            $stats[$size] = (isset($stats[$size]) ? $stats[$size] : 0) + max(1, haxcmsSystemPdfJsLength($line['text']));
        }
        $bodySize   = $DEFAULT_FONT_SIZE;
        $maxWeight  = 0;
        // Node keeps these in a JS object, which lists whole-number keys
        // first (ascending) and the rest in insertion order; walk them in
        // that order so a tie picks the same body size.
        $wholeSizes = array();
        $otherSizes = array();
        foreach ($stats as $size => $weight) {
            if (fmod((float) $size, 1.0) == 0.0) {
                $wholeSizes[$size] = $weight;
            } else {
                $otherSizes[$size] = $weight;
            }
        }
        uksort($wholeSizes, function ($a, $b) {
            return (float) $a <=> (float) $b;
        });
        foreach ($wholeSizes + $otherSizes as $size => $weight) {
            if ($weight > $maxWeight) {
                $maxWeight = $weight;
                $bodySize  = (float) $size;
            }
        }
        $candidates = array();
        foreach (array_keys($stats) as $size) {
            if ((float) $size > $bodySize * 1.15) {
                $candidates[] = (float) $size;
            }
        }
        rsort($candidates);
        $headingSizes = array();
        if (isset($candidates[0])) {
            $headingSizes['h1'] = $candidates[0];
        }
        if (isset($candidates[1])) {
            $headingSizes['h2'] = $candidates[1];
        }
        if (isset($candidates[2])) {
            $headingSizes['h3'] = $candidates[2];
        }

        // Stage 3: emit semantic HTML, as Node's linesToSemanticHtml does.
        // Paragraphs merge across consecutive lines that don't end a sentence
        // (shouldMergeParagraph); list lines group into <ul>/<ol>; headings
        // only emit when the size matches AND looksLikeHeading passes.
        $htmlParts = array();
        /** @var string $paragraphBuffer */
        $paragraphBuffer = '';
        /** @var string|null $activeListType */
        $activeListType = null;
        $flushParagraph = function () use (&$htmlParts, &$paragraphBuffer) {
            if ($paragraphBuffer !== '') {
                $htmlParts[] = '<p>' . haxcmsSystemEscapePdfHtml($paragraphBuffer) . '</p>';
                $paragraphBuffer = '';
            }
        };
        $closeList = function () use (&$htmlParts, &$activeListType) {
            if ($activeListType !== null) {
                $htmlParts[] = '</' . $activeListType . '>';
                $activeListType = null;
            }
        };
        foreach ($pageLines as $line) {
            if (isset($line['pageEnd'])) {
                $flushParagraph();
                $closeList();
                continue;
            }
            if (isset($line['images'])) {
                $flushParagraph();
                $closeList();
                foreach ($line['images'] as $imgTag) {
                    $htmlParts[] = $imgTag;
                }
                continue;
            }
            $info = haxcmsSystemGetPdfLineInfo($line, $headingSizes, $HEADING_TOLERANCE, $MAX_HEADING_WORDS, $MAX_HEADING_LENGTH);
            if ($info['type'] === 'paragraph') {
                $closeList();
                if ($paragraphBuffer === '') {
                    $paragraphBuffer = $info['content'];
                } elseif (haxcmsSystemShouldMergePdfParagraph($paragraphBuffer, $info['content'])) {
                    $paragraphBuffer .= ' ' . $info['content'];
                } else {
                    $flushParagraph();
                    $paragraphBuffer = $info['content'];
                }
            } else {
                $flushParagraph();
                if ($info['type'] === 'list') {
                    if ($activeListType !== $info['listType']) {
                        $closeList();
                        $activeListType = $info['listType'];
                        $htmlParts[] = '<' . $activeListType . '>';
                    }
                    $htmlParts[] = '<li>' . haxcmsSystemEscapePdfHtml($info['content']) . '</li>';
                } else {
                    $closeList();
                    $htmlParts[] = '<' . $info['type'] . '>' . haxcmsSystemEscapePdfHtml($info['content']) . '</' . $info['type'] . '>';
                }
            }
        }
        $flushParagraph();
        $closeList();
        $html = implode("\n", $htmlParts);
        if ($html === '') {
            $html = '<p></p>';
        }
        return $html;
    }
}

if (!function_exists('haxcmsSystemExtractPdfPageImages')) {
    /**
     * Extract the DCTDecode (JPEG) images painted on a page.
     *
     * smalot/pdfparser's RawDataParser only decodes a filter whitelist
     * (ASCIIHexDecode, ASCII85Decode, LZWDecode, FlateDecode, RunLengthDecode)
     * — any other filter name, including DCTDecode, is left untouched in
     * getContent(). Since DCTDecode streams ARE complete, valid JPEG file
     * bytes per the PDF spec, that raw content can be used directly as a
     * data URI. Any other filter (FlateDecode raw samples, JPXDecode,
     * CCITTFaxDecode, JBIG2Decode, no filter) is skipped silently — v1 does
     * not attempt bitmap reconstruction from raw samples. Never throws: a
     * corrupt/unusual image object must not fail the whole import.
     *
     * Returns a list of array('tag' => '<img ...>', 'top' => float|null), in
     * paint order. 'top' is the image's top edge in PDF user space (larger is
     * higher on the page) when the content stream could be read.
     *
     * $seenImages (by reference) holds hashes of images already extracted on
     * earlier pages: a photo taller than a page is painted on each page it
     * spans and must import once (Node parity: pdfToSemanticHtml.js).
     */
    function haxcmsSystemExtractPdfPageImages($page, $minDimension, &$seenImages = null)
    {
        $images = array();
        $inherited = false;
        $xobjects = haxcmsSystemGetPdfPageXObjects($page, $inherited);
        if (count($xobjects) === 0) {
            return $images;
        }
        // Which images this page actually paints, and where. Resources can
        // be inherited from the page tree (Dompdf puts every image of the
        // document there), so the dictionary alone over-reports.
        $paints = haxcmsSystemGetPdfImagePaints($page);
        $candidates = array();
        if ($paints === null || (count($paints) === 0 && !$inherited)) {
            // content stream unreadable, or no paints found for the page's
            // own resources: fall back to every image in those resources,
            // unpositioned (previous behavior). Inherited resources never
            // fall back: they list images that belong to other pages.
            foreach ($xobjects as $xobject) {
                $candidates[] = array('xobject' => $xobject, 'top' => null);
            }
        } else {
            foreach ($paints as $paint) {
                $name = $paint['name'];
                $xobject = null;
                if (isset($xobjects[$name])) {
                    $xobject = $xobjects[$name];
                } else {
                    $cleaned = preg_replace('/[^0-9\.\-_]/', '', $name);
                    if ($cleaned !== '' && isset($xobjects[$cleaned])) {
                        $xobject = $xobjects[$cleaned];
                    }
                }
                if ($xobject !== null) {
                    $candidates[] = array('xobject' => $xobject, 'top' => $paint['top']);
                }
            }
        }
        if (!is_array($seenImages)) {
            $seenImages = array();
        }
        // Page::getXObjects() stores each XObject under both its original
        // resource name (e.g. "Im1") and a numeric-cleaned alias (e.g. "1"),
        // so the same object instance can appear twice in the table. Dedupe
        // by object identity within the page, and by content across pages.
        $seenObjects = array();
        foreach ($candidates as $candidate) {
            $xobject = $candidate['xobject'];
            try {
                if (!($xobject instanceof \Smalot\PdfParser\XObject\Image)) {
                    continue;
                }
                $objectId = spl_object_id($xobject);
                if (isset($seenObjects[$objectId])) {
                    continue;
                }
                $seenObjects[$objectId] = true;
                $filter = haxcmsSystemGetPdfImageFilter($xobject);
                if ($filter !== 'DCTDecode' && $filter !== 'FlateDecode' && $filter !== null) {
                    continue;
                }
                $width  = (float) $xobject->get('Width')->getContent();
                $height = (float) $xobject->get('Height')->getContent();
                if (($width > 0 && $width < $minDimension) || ($height > 0 && $height < $minDimension)) {
                    continue;
                }
                $content = $xobject->getContent();
                if (!is_string($content) || $content === '') {
                    continue;
                }
                $hash = sha1($content);
                if (isset($seenImages[$hash])) {
                    continue;
                }
                $seenImages[$hash] = true;
                if ($filter === 'DCTDecode') {
                    // DCTDecode streams are complete JPEG files
                    $jpeg = haxcmsSystemDownscalePdfJpeg($content, $width, $height);
                } else {
                    // raw / Flate samples (PNGs embedded by Chrome and Dompdf)
                    $jpeg = haxcmsSystemDecodePdfRasterImage($xobject, $content, (int) $width, (int) $height);
                    if ($jpeg === null) {
                        continue;
                    }
                }
                $images[] = array(
                    'tag' => haxcmsSystemPdfImageTag(
                        $jpeg['data'],
                        $jpeg['width'],
                        $jpeg['height'],
                        isset($jpeg['mime']) ? $jpeg['mime'] : 'image/jpeg'
                    ),
                    'top' => $candidate['top'],
                );
            } catch (\Throwable $e) {
                continue;
            }
        }
        return $images;
    }
}

if (!function_exists('haxcmsSystemGetPdfPageXObjects')) {
    /**
     * XObject table for a page, honoring PDF resource inheritance: when the
     * page has no XObject resources of its own, use the nearest ancestor in
     * the page tree that does (PDF 32000 7.7.3.4). smalot only reads the
     * page's own /Resources, which loses every image in Dompdf output.
     */
    function haxcmsSystemGetPdfPageXObjects($page, &$inherited = null)
    {
        $inherited = false;
        try {
            $own = $page->getXObjects();
            if (is_array($own) && count($own) > 0) {
                return $own;
            }
        } catch (\Throwable $e) {
            // fall through to the page tree
        }
        $node = $page;
        for ($depth = 0; $depth < 32; $depth++) {
            try {
                $parent = $node->get('Parent');
            } catch (\Throwable $e) {
                break;
            }
            if (!is_object($parent) || !method_exists($parent, 'get') || $parent === $node) {
                break;
            }
            try {
                $resources = $parent->get('Resources');
                if (is_object($resources) && method_exists($resources, 'has') && $resources->has('XObject')) {
                    $xobjectElement = $resources->get('XObject');
                    $elements = ($xobjectElement instanceof \Smalot\PdfParser\Header)
                        ? $xobjectElement->getElements()
                        : $xobjectElement->getHeader()->getElements();
                    $table = array();
                    foreach ($elements as $id => $xobject) {
                        $table[$id] = $xobject;
                        $cleaned = preg_replace('/[^0-9\.\-_]/', '', $id);
                        if ($cleaned !== '') {
                            $table[$cleaned] = $xobject;
                        }
                    }
                    $inherited = true;
                    return $table;
                }
            } catch (\Throwable $e) {
                // keep climbing
            }
            $node = $parent;
        }
        return array();
    }
}

if (!function_exists('haxcmsSystemGetPdfPageTop')) {
    /**
     * Upper y of a page's MediaBox (inherited from the page tree when the
     * page has none), or null when it cannot be read.
     */
    function haxcmsSystemGetPdfPageTop($page)
    {
        $node = $page;
        for ($depth = 0; $depth < 32 && is_object($node) && method_exists($node, 'get'); $depth++) {
            try {
                $box = $node->get('MediaBox');
                if (is_object($box) && method_exists($box, 'getContent')) {
                    $values = $box->getContent();
                    if (is_array($values) && count($values) === 4) {
                        $numbers = array();
                        foreach ($values as $value) {
                            $numbers[] = (float) ((is_object($value) && method_exists($value, 'getContent')) ? $value->getContent() : $value);
                        }
                        return max($numbers[1], $numbers[3]);
                    }
                }
                $parent = $node->get('Parent');
            } catch (\Throwable $e) {
                return null;
            }
            if ($parent === $node) {
                break;
            }
            $node = $parent;
        }
        return null;
    }
}

if (!function_exists('haxcmsSystemGetPdfTextShowYs')) {
    /**
     * Walk the text commands getDataTm() reads (Page::getDataCommands) with
     * the transform math done in the right order (operand matrix applied
     * first, PDF 32000 8.3.4) and return the page-space y of the origin of
     * every text show (Tj, TJ, ' and "), in the order getDataTm() emits its
     * rows. Returns null when the commands cannot be read.
     *
     * @return float[]|null
     */
    function haxcmsSystemGetPdfTextShowYs($commands)
    {
        if (!is_array($commands)) {
            return null;
        }
        $multiply = function ($n, $m) {
            // n x m: n applied first, then m
            return array(
                $n[0] * $m[0] + $n[1] * $m[2],
                $n[0] * $m[1] + $n[1] * $m[3],
                $n[2] * $m[0] + $n[3] * $m[2],
                $n[2] * $m[1] + $n[3] * $m[3],
                $n[4] * $m[0] + $n[5] * $m[2] + $m[4],
                $n[4] * $m[1] + $n[5] * $m[3] + $m[5],
            );
        };
        $numbers = function ($args, $count) {
            $parts = preg_split('/\s+/', trim(is_array($args) ? implode(' ', $args) : (string) $args));
            if (!is_array($parts) || count($parts) < $count) {
                return null;
            }
            $values = array();
            for ($i = 0; $i < $count; $i++) {
                if (!is_numeric($parts[$i])) {
                    return null;
                }
                $values[] = (float) $parts[$i];
            }
            return $values;
        };
        $identity = array(1.0, 0.0, 0.0, 1.0, 0.0, 0.0);
        $ctm = $identity;
        $stack = array();
        $tm = $identity;
        $tlm = $identity;
        $leading = 0.0;
        $ys = array();
        $nextLine = function () use (&$tm, &$tlm, &$leading, $multiply) {
            $tlm = $multiply(array(1.0, 0.0, 0.0, 1.0, 0.0, -$leading), $tlm);
            $tm = $tlm;
        };
        foreach ($commands as $command) {
            if (!is_array($command) || !isset($command['o'])) {
                continue;
            }
            $op = $command['o'];
            $args = isset($command['c']) ? $command['c'] : '';
            if ($op === 'q') {
                $stack[] = $ctm;
            } elseif ($op === 'Q') {
                if (count($stack) > 0) {
                    $ctm = array_pop($stack);
                }
            } elseif ($op === 'cm') {
                $n = $numbers($args, 6);
                if ($n !== null) {
                    $ctm = $multiply($n, $ctm);
                }
            } elseif ($op === 'BT') {
                $tm = $identity;
                $tlm = $identity;
            } elseif ($op === 'Tm') {
                $n = $numbers($args, 6);
                if ($n !== null) {
                    $tm = $n;
                    $tlm = $n;
                }
            } elseif ($op === 'Td' || $op === 'TD') {
                $n = $numbers($args, 2);
                if ($n !== null) {
                    if ($op === 'TD') {
                        $leading = -$n[1];
                    }
                    $tlm = $multiply(array(1.0, 0.0, 0.0, 1.0, $n[0], $n[1]), $tlm);
                    $tm = $tlm;
                }
            } elseif ($op === 'TL') {
                $n = $numbers($args, 1);
                if ($n !== null) {
                    $leading = $n[0];
                }
            } elseif ($op === 'T*') {
                $nextLine();
            } elseif ($op === 'Tj' || $op === 'TJ' || $op === "'" || $op === '"') {
                if ($op === "'" || $op === '"') {
                    $nextLine();
                }
                $ys[] = $tm[4] * $ctm[1] + $tm[5] * $ctm[3] + $ctm[5];
            }
        }
        return $ys;
    }
}

if (!function_exists('haxcmsSystemPdfTruePositionsWhenNeeded')) {
    /**
     * The y of each getDataTm() row from haxcmsSystemGetPdfTextShowYs(),
     * keyed like $tmData, but only when getDataTm() put a row outside the
     * page box, our walk found a y for every row, and every one of those is
     * on the page. Otherwise null, and getDataTm()'s own values are used
     * (Dompdf and other PDFs that position text without a flip are
     * unchanged).
     *
     * @return array<int, float>|null
     */
    function haxcmsSystemPdfTruePositionsWhenNeeded($page, $tmData, $commands)
    {
        if (!is_array($tmData) || !$tmData || !$commands) {
            return null;
        }
        $pageTop = haxcmsSystemGetPdfPageTop($page);
        if ($pageTop === null) {
            return null;
        }
        $onPage = function ($y) use ($pageTop) {
            return $y >= -1 && $y <= $pageTop + 1;
        };
        $outside = false;
        foreach ($tmData as $row) {
            if (is_array($row) && isset($row[0][5]) && !$onPage((float) $row[0][5])) {
                $outside = true;
                break;
            }
        }
        if (!$outside) {
            return null;
        }
        $ys = haxcmsSystemGetPdfTextShowYs($commands);
        if ($ys === null || count($ys) < count($tmData)) {
            return null;
        }
        $positions = array();
        $index = 0;
        foreach ($tmData as $key => $row) {
            $y = $ys[$index];
            $index++;
            if (!$onPage($y)) {
                return null;
            }
            $positions[$key] = $y;
        }
        return $positions;
    }
}

if (!function_exists('haxcmsSystemGetPdfImagePaints')) {
    /**
     * Walk a page's content stream tracking the current transform matrix
     * (q / Q / cm) and return every XObject paint (Do) with the top edge of
     * the unit square it is drawn into, in paint order. Returns null when the
     * content stream cannot be read. Node parity: getPageImageTops.
     */
    function haxcmsSystemGetPdfImagePaints($page)
    {
        try {
            $commands = $page->extractDecodedRawData();
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($commands)) {
            return null;
        }
        $ctm = array(1.0, 0.0, 0.0, 1.0, 0.0, 0.0);
        $stack = array();
        $paints = array();
        foreach ($commands as $command) {
            if (!is_array($command) || !isset($command['o'])) {
                continue;
            }
            $op = $command['o'];
            $args = isset($command['c']) ? $command['c'] : '';
            if ($op === 'q') {
                $stack[] = $ctm;
            } elseif ($op === 'Q') {
                if (count($stack) > 0) {
                    $ctm = array_pop($stack);
                }
            } elseif ($op === 'cm') {
                $parts = preg_split('/\s+/', trim(is_array($args) ? implode(' ', $args) : (string) $args));
                if (is_array($parts) && count($parts) === 6) {
                    $n = array_map('floatval', $parts);
                    $m = $ctm;
                    // new CTM = n x m (operand matrix applied first)
                    $ctm = array(
                        $n[0] * $m[0] + $n[1] * $m[2],
                        $n[0] * $m[1] + $n[1] * $m[3],
                        $n[2] * $m[0] + $n[3] * $m[2],
                        $n[2] * $m[1] + $n[3] * $m[3],
                        $n[4] * $m[0] + $n[5] * $m[2] + $m[4],
                        $n[4] * $m[1] + $n[5] * $m[3] + $m[5],
                    );
                }
            } elseif ($op === 'Do') {
                $name = ltrim(trim(is_array($args) ? implode(' ', $args) : (string) $args), '/');
                if ($name === '') {
                    continue;
                }
                // the image fills the unit square; its top is the largest y
                // of the transformed corners
                $top = max(
                    $ctm[5],
                    $ctm[3] + $ctm[5],
                    $ctm[1] + $ctm[5],
                    $ctm[1] + $ctm[3] + $ctm[5]
                );
                $paints[] = array('name' => $name, 'top' => $top);
            }
        }
        return $paints;
    }
}

if (!function_exists('haxcmsSystemDownscalePdfJpeg')) {
    /**
     * Downscale a JPEG to at most 1600px on its longest edge (Node parity:
     * MAX_IMAGE_EDGE). PDF exports embed photos at print resolution and the
     * import stores them inline in page HTML. Without GD, or on any failure,
     * the original bytes are returned unchanged.
     *
     * @return array{data: string, width: float, height: float}
     */
    function haxcmsSystemDownscalePdfJpeg($jpeg, $width, $height)
    {
        $maxEdge = 1600;
        $result = array('data' => $jpeg, 'width' => $width, 'height' => $height);
        if ($width <= $maxEdge && $height <= $maxEdge) {
            return $result;
        }
        if (!function_exists('imagecreatefromstring') || !function_exists('imagescale') || !function_exists('imagejpeg')) {
            return $result;
        }
        $source = @imagecreatefromstring($jpeg);
        if ($source === false) {
            return $result;
        }
        $srcWidth = imagesx($source);
        $srcHeight = imagesy($source);
        if ($srcWidth < 1 || $srcHeight < 1) {
            return $result;
        }
        $scale = min($maxEdge / $srcWidth, $maxEdge / $srcHeight, 1);
        $newWidth = max(1, (int) round($srcWidth * $scale));
        $newHeight = max(1, (int) round($srcHeight * $scale));
        $scaled = imagescale($source, $newWidth, $newHeight, IMG_BICUBIC);
        if ($scaled === false) {
            return $result;
        }
        ob_start();
        $ok = imagejpeg($scaled, null, 90);
        $data = ob_get_clean();
        if (!$ok || !is_string($data) || $data === '') {
            return $result;
        }
        return array('data' => $data, 'width' => (float) $newWidth, 'height' => (float) $newHeight);
    }
}

if (!function_exists('haxcmsSystemGetPdfColorModel')) {
    /**
     * Describe an image XObject's /ColorSpace (or one nested inside
     * [/Indexed ...]) as a PNG-compatible colour model:
     *   array('type' => 'gray'|'rgb', 'components' => 1|3)
     *   array('type' => 'indexed', 'components' => 1, 'palette' => RGB bytes)
     * DeviceGray / DeviceRGB, [/ICCBased ref] with /N 1 or 3 (Chrome writes
     * every PNG this way) and [/Indexed base hival lookup] over one of those
     * (Dompdf writes palettes this way when ImageMagick is installed). Null
     * for anything else (CMYK, Lab, Separation, DeviceN, pattern).
     */
    function haxcmsSystemGetPdfColorModel($colorSpace)
    {
        $value = function ($el) {
            return (is_object($el) && method_exists($el, 'getContent')) ? $el->getContent() : $el;
        };
        if ($colorSpace instanceof \Smalot\PdfParser\Element\ElementArray) {
            $items = $colorSpace->getContent();
            if (!is_array($items) || count($items) < 2) {
                return null;
            }
            $family = (string) $value($items[0]);
            if ($family === 'ICCBased') {
                $components = 3;
                $profile = $items[1];
                if (is_object($profile) && method_exists($profile, 'has') && $profile->has('N')) {
                    $components = (int) $profile->get('N')->getContent();
                }
                if ($components === 1) {
                    return array('type' => 'gray', 'components' => 1);
                }
                return $components === 3 ? array('type' => 'rgb', 'components' => 3) : null;
            }
            if ($family === 'Indexed' && count($items) >= 4) {
                $base = haxcmsSystemGetPdfColorModel($items[1]);
                $hival = (int) $value($items[2]);
                $lookup = $value($items[3]);
                if ($base === null || $base['type'] === 'indexed' || !is_string($lookup) || $hival < 0 || $hival > 255) {
                    return null;
                }
                $entries = $hival + 1;
                $need = $entries * $base['components'];
                // a hex string lookup may come back undecoded
                if (strlen($lookup) === 2 * $need && ctype_xdigit($lookup)) {
                    $lookup = hex2bin($lookup);
                }
                if (strlen($lookup) < $need) {
                    return null;
                }
                $lookup = substr($lookup, 0, $need);
                if ($base['components'] === 1) {
                    $rgb = '';
                    for ($i = 0; $i < $entries; $i++) {
                        $rgb .= str_repeat($lookup[$i], 3);
                    }
                    $lookup = $rgb;
                }
                return array('type' => 'indexed', 'components' => 1, 'palette' => $lookup);
            }
            return null;
        }
        $name = $value($colorSpace);
        if ($name === 'DeviceRGB') {
            return array('type' => 'rgb', 'components' => 3);
        }
        if ($name === 'DeviceGray') {
            return array('type' => 'gray', 'components' => 1);
        }
        return null;
    }
}

if (!function_exists('haxcmsSystemPdfSamplesToPng')) {
    /**
     * Wrap PDF image samples in a PNG file. $samples is what smalot hands
     * back for a FlateDecode/unfiltered stream: either raw rows (Chrome) or
     * rows already carrying a PNG filter byte (Dompdf, /Predictor 15 —
     * smalot inflates but does not undo predictors). Either way it is valid
     * PNG IDAT payload once each row has its filter byte, so no per-pixel
     * work happens in PHP. PDF and PNG pack sub-byte samples the same way
     * (big-endian, rows padded to a byte), and 16-bit samples are
     * big-endian in both. Returns null for a bit depth PNG cannot express
     * for this colour model, or a length that fits neither row shape.
     */
    function haxcmsSystemPdfSamplesToPng($samples, $width, $height, $model, $bitsPerComponent)
    {
        $allowed = array(
            'gray' => array(1, 2, 4, 8, 16),
            'rgb' => array(8, 16),
            'indexed' => array(1, 2, 4, 8),
        );
        if (!is_array($model) || !isset($allowed[$model['type']]) || !in_array($bitsPerComponent, $allowed[$model['type']], true)) {
            return null;
        }
        $rowBytes = (int) ceil($width * $model['components'] * $bitsPerComponent / 8);
        $length = strlen($samples);
        if ($width < 1 || $height < 1 || $rowBytes < 1) {
            return null;
        }
        if ($length === $height * ($rowBytes + 1)) {
            $filtered = $samples;
        } elseif ($length === $height * $rowBytes) {
            $rows = array();
            for ($y = 0; $y < $height; $y++) {
                $rows[] = "\0" . substr($samples, $y * $rowBytes, $rowBytes);
            }
            $filtered = implode('', $rows);
        } else {
            return null;
        }
        $chunk = function ($type, $data) {
            return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        };
        // PNG colour types: 0 greyscale, 2 truecolour, 3 palette
        $colorTypes = array('gray' => 0, 'rgb' => 2, 'indexed' => 3);
        $ihdr = pack('NNCCCCC', $width, $height, $bitsPerComponent, $colorTypes[$model['type']], 0, 0, 0);
        $png = "\x89PNG\r\n\x1a\n" . $chunk('IHDR', $ihdr);
        if ($model['type'] === 'indexed') {
            $png .= $chunk('PLTE', $model['palette']);
        }
        return $png . $chunk('IDAT', gzcompress($filtered, 6)) . $chunk('IEND', '');
    }
}

if (!function_exists('haxcmsSystemDecodePdfRasterImage')) {
    /**
     * Decode a FlateDecode / unfiltered image XObject (how Chrome and Dompdf
     * embed PNGs) into JPEG, flattening an /SMask (transparency) onto
     * white and downscaling to the 1600px max edge. Node parity:
     * pdfToSemanticHtml.js extractPageImages (pdf.js decode + sharp).
     * Without GD the image is returned as an opaque PNG instead.
     * Returns null for anything it cannot decode (CMYK / Lab / Separation
     * colour, /Decode arrays, image masks, bit depths PNG cannot express,
     * odd sample lengths).
     *
     * @return array{data: string, width: float, height: float, mime: string}|null
     */
    function haxcmsSystemDecodePdfRasterImage($xobject, $samples, $width, $height)
    {
        if ($xobject->has('Decode') || $xobject->has('ImageMask')) {
            return null;
        }
        $bitsPerComponent = (int) $xobject->get('BitsPerComponent')->getContent();
        try {
            $model = haxcmsSystemGetPdfColorModel($xobject->get('ColorSpace'));
        } catch (\Throwable $e) {
            return null;
        }
        if ($model === null) {
            return null;
        }
        $png = haxcmsSystemPdfSamplesToPng($samples, $width, $height, $model, $bitsPerComponent);
        if ($png === null) {
            return null;
        }
        if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            return array('data' => $png, 'width' => (float) $width, 'height' => (float) $height, 'mime' => 'image/png');
        }
        $image = @imagecreatefromstring($png);
        if ($image === false) {
            return null;
        }
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        haxcmsSystemFlattenPdfSoftMask($image, $xobject, $width, $height);
        ob_start();
        $ok = imagejpeg($image, null, 90);
        $jpeg = ob_get_clean();
        if (!$ok || !is_string($jpeg) || $jpeg === '') {
            return null;
        }
        $result = haxcmsSystemDownscalePdfJpeg($jpeg, (float) $width, (float) $height);
        $result['mime'] = 'image/jpeg';
        return $result;
    }
}

if (!function_exists('haxcmsSystemFlattenPdfSoftMask')) {
    /**
     * Composite a GD truecolor image onto white using the XObject's /SMask
     * (DeviceGray alpha at any PNG greyscale depth, same size). Transparent regions otherwise
     * come out in whatever colour the encoder stored under them — black
     * for Chrome — which hides dark line art. Very large images skip the
     * per-pixel pass (kept as-is) to bound import time.
     */
    function haxcmsSystemFlattenPdfSoftMask($image, $xobject, $width, $height)
    {
        if (!$xobject->has('SMask') || $width * $height > 4000000) {
            return;
        }
        try {
            $mask = $xobject->get('SMask');
            if (!is_object($mask) || !method_exists($mask, 'getContent')) {
                return;
            }
            if ((int) $mask->get('Width')->getContent() !== $width || (int) $mask->get('Height')->getContent() !== $height) {
                return;
            }
            $alpha = $mask->getContent();
        } catch (\Throwable $e) {
            return;
        }
        $maskBits = 8;
        try {
            $maskBits = (int) $mask->get('BitsPerComponent')->getContent();
        } catch (\Throwable $e) {
            // default 8
        }
        $maskPng = is_string($alpha)
            ? haxcmsSystemPdfSamplesToPng($alpha, $width, $height, array('type' => 'gray', 'components' => 1), $maskBits)
            : null;
        $maskImage = $maskPng !== null ? @imagecreatefromstring($maskPng) : false;
        if ($maskImage === false) {
            return;
        }
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $a = imagecolorat($maskImage, $x, $y);
                if (!imageistruecolor($maskImage)) {
                    $a = imagecolorsforindex($maskImage, $a)['red'];
                } else {
                    $a = $a & 0xFF;
                }
                if ($a === 255) {
                    continue;
                }
                $rgb = imagecolorat($image, $x, $y);
                $k = $a / 255;
                $r = (int) round((($rgb >> 16) & 0xFF) * $k + 255 * (1 - $k));
                $g = (int) round((($rgb >> 8) & 0xFF) * $k + 255 * (1 - $k));
                $b = (int) round(($rgb & 0xFF) * $k + 255 * (1 - $k));
                imagesetpixel($image, $x, $y, ($r << 16) | ($g << 8) | $b);
            }
        }
    }
}

if (!function_exists('haxcmsSystemPdfImageTag')) {
    /**
     * <img> for an imported image with a display width that keeps it within
     * 800x600 CSS px (Node parity: getImageDisplayWidth / imageToHtml), so a
     * portrait phone photo doesn't fill several screens.
     */
    function haxcmsSystemPdfImageTag($jpeg, $width, $height, $mime = 'image/jpeg')
    {
        $src = 'data:' . $mime . ';base64,' . base64_encode($jpeg);
        if (!($width > 0) || !($height > 0)) {
            return '<img src="' . $src . '">';
        }
        $display = max(1, (int) round(min($width, 800, (600 * $width) / $height)));
        return '<img src="' . $src . '" width="' . $display . '">';
    }
}

if (!function_exists('haxcmsSystemGetPdfImageFilter')) {
    /**
     * Resolve an XObject's /Filter entry, which per PDF spec may be a single
     * name (ElementName) or an array of names applied in sequence
     * (ElementArray) — the image-coding filter is the last one applied.
     */
    function haxcmsSystemGetPdfImageFilter($xobject)
    {
        $filterElement = $xobject->get('Filter');
        if ($filterElement instanceof \Smalot\PdfParser\Element\ElementArray) {
            $filters = array();
            foreach ($filterElement->getContent() as $el) {
                $filters[] = (is_object($el) && method_exists($el, 'getContent')) ? (string) $el->getContent() : (string) $el;
            }
            return count($filters) > 0 ? end($filters) : null;
        }
        if (method_exists($filterElement, 'getContent')) {
            $content = $filterElement->getContent();
            if (is_string($content)) {
                return $content;
            }
        }
        return null;
    }
}

if (!function_exists('haxcmsSystemGetPdfFontMetrics')) {
    /**
     * Glyph widths of a PDF font, keyed by the text each glyph decodes to.
     * Simple fonts read /FirstChar + /Widths; Type0 (CID) fonts, which is
     * what Chrome / Skia embed, read the descendant font's /W array and /DW.
     * Widths are in glyph space (1/1000 of the font size). Returns
     * array('widths' => array(text => width), 'maxLength' => int,
     * 'default' => float|null), or null when the font has no widths.
     */
    function haxcmsSystemGetPdfFontMetrics($font)
    {
        try {
            $table = $font->loadTranslateTable();
            $details = $font->getDetails();
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($table)) {
            $table = array();
        }
        $codeWidths = array();
        $default = null;
        $subtype = isset($details['Subtype']) ? (string) $details['Subtype'] : '';
        if ($subtype === 'Type0') {
            // The descendant CIDFont's own details: the Type0 font's
            // flattened details leave its /W array out.
            $descendant = null;
            try {
                $list = $font->get('DescendantFonts');
                $content = is_object($list) && method_exists($list, 'getContent') ? $list->getContent() : null;
                $first = is_array($content) ? reset($content) : null;
                if (is_object($first) && method_exists($first, 'getDetails')) {
                    $descendant = $first->getDetails();
                }
            } catch (\Throwable $e) {
                $descendant = null;
            }
            if (!is_array($descendant)) {
                return null;
            }
            // CIDFonts default to 1000 when /DW is absent (PDF 32000 9.7.4.3).
            $default = isset($descendant['DW']) && is_numeric($descendant['DW']) ? (float) $descendant['DW'] : 1000.0;
            $w = isset($descendant['W']) && is_array($descendant['W']) ? array_values($descendant['W']) : array();
            $count = count($w);
            $i = 0;
            // /W is a list of "c [w1 w2 ...]" and "cFirst cLast w" entries.
            while ($i < $count) {
                if (!is_numeric($w[$i])) {
                    break;
                }
                $first = (int) $w[$i];
                if ($i + 1 < $count && is_array($w[$i + 1])) {
                    foreach (array_values($w[$i + 1]) as $offset => $width) {
                        if (is_numeric($width)) {
                            $codeWidths[$first + $offset] = (float) $width;
                        }
                    }
                    $i += 2;
                } elseif ($i + 2 < $count && is_numeric($w[$i + 1]) && is_numeric($w[$i + 2])) {
                    $last = (int) $w[$i + 1];
                    // Bound a range so a malformed entry can't allocate
                    // millions of codes (CIDs are 16-bit).
                    $last = min($last, $first + 65535);
                    for ($code = $first; $code <= $last; $code++) {
                        $codeWidths[$code] = (float) $w[$i + 2];
                    }
                    $i += 3;
                } else {
                    break;
                }
            }
        } else {
            if (!isset($details['Widths']) || !is_array($details['Widths']) || !isset($details['FirstChar'])) {
                return null;
            }
            $first = (int) $details['FirstChar'];
            foreach (array_values($details['Widths']) as $offset => $width) {
                if (is_numeric($width)) {
                    $codeWidths[$first + $offset] = (float) $width;
                }
            }
            if (isset($details['FontDescriptor']['MissingWidth']) && is_numeric($details['FontDescriptor']['MissingWidth'])) {
                $default = (float) $details['FontDescriptor']['MissingWidth'];
            }
        }
        if (!$codeWidths && $default === null) {
            return null;
        }
        $widths = array();
        $maxLength = 1;
        foreach ($codeWidths as $code => $width) {
            if (isset($table[$code]) && is_string($table[$code]) && $table[$code] !== '') {
                $text = $table[$code];
            } elseif ($subtype !== 'Type0' && $code >= 32 && $code < 127) {
                // a simple font without /ToUnicode: plain ASCII codes
                $text = chr($code);
            } else {
                continue;
            }
            // first glyph for a text wins, like a ligature-free layout would
            if (!isset($widths[$text])) {
                $widths[$text] = $width;
                $maxLength = max($maxLength, mb_strlen($text));
            }
        }
        if (!$widths) {
            return null;
        }
        return array('widths' => $widths, 'maxLength' => min($maxLength, 8), 'default' => $default);
    }

    /**
     * Width of decoded text in glyph space, matching the longest glyph text
     * first so ligatures (one glyph that decodes to "ffi") count once.
     * Returns null when no metrics are known or a character has no width
     * and the font has no default.
     */
    function haxcmsSystemPdfTextWidthUnits($text, $metrics)
    {
        if (!is_array($metrics)) {
            return null;
        }
        $chars = preg_split('//u', (string) $text, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chars)) {
            return null;
        }
        $count = count($chars);
        $total = 0.0;
        $i = 0;
        while ($i < $count) {
            $matched = false;
            for ($len = min($metrics['maxLength'], $count - $i); $len >= 1; $len--) {
                $piece = implode('', array_slice($chars, $i, $len));
                if (isset($metrics['widths'][$piece])) {
                    $total += $metrics['widths'][$piece];
                    $i += $len;
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                if ($metrics['default'] === null) {
                    return null;
                }
                $total += $metrics['default'];
                $i++;
            }
        }
        return $total;
    }

}

if (!function_exists('haxcmsSystemNormalizePdfFontSize')) {
    function haxcmsSystemNormalizePdfFontSize($size)
    {
        // Return a string with one decimal place so it can be used as an array
        // key (in the font-stats table) without triggering PHP 8.1+ "Implicit
        // conversion from float to int loses precision" — a float array key is
        // truncated to int, which would collapse 13.5 and 13.0 into the same
        // key and corrupt the heading-size stats. String keys preserve
        // precision; PHP coerces them back to float for the arithmetic
        // comparisons in getHeadingLevel/body-size selection. Mirrors Node's
        // Math.round(x*10)/10 which is naturally string-keyed in JS objects.
        return number_format((float) $size, 1, '.', '');
    }
}

if (!function_exists('haxcmsSystemPdfJsLength')) {
    /** JavaScript's string length (UTF-16 code units), as Node measures text */
    function haxcmsSystemPdfJsLength($text)
    {
        $utf16 = mb_convert_encoding((string) $text, 'UTF-16LE', 'UTF-8');
        return intdiv(strlen($utf16), 2);
    }
}

if (!function_exists('haxcmsSystemGetPdfLineInfo')) {
    function haxcmsSystemGetPdfLineInfo($line, $headingSizes, $tolerance, $maxWords, $maxLength)
    {
        $rawText   = trim($line['text']);
        // List detection (mirrors Node getListMatch).
        $listMatch = haxcmsSystemGetPdfListMatch($rawText);
        if ($listMatch) {
            return array('type' => 'list', 'listType' => $listMatch['listType'], 'content' => $listMatch['content']);
        }
        $level = haxcmsSystemGetPdfHeadingLevel($line['effSize'], $headingSizes, $tolerance);
        if ($level !== null && haxcmsSystemPdfLooksLikeHeading($rawText, $maxWords, $maxLength)) {
            return array('type' => $level, 'content' => $rawText);
        }
        return array('type' => 'paragraph', 'content' => $rawText);
    }
}

if (!function_exists('haxcmsSystemGetPdfHeadingLevel')) {
    function haxcmsSystemGetPdfHeadingLevel($effSize, $headingSizes, $tolerance)
    {
        $normalized = haxcmsSystemNormalizePdfFontSize($effSize);
        foreach (array('h1', 'h2', 'h3') as $level) {
            if (isset($headingSizes[$level]) && abs($normalized - $headingSizes[$level]) <= $tolerance) {
                return $level;
            }
        }
        return null;
    }
}

if (!function_exists('haxcmsSystemPdfLooksLikeHeading')) {
    function haxcmsSystemPdfLooksLikeHeading($text, $maxWords, $maxLength)
    {
        $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (count($words) === 0) {
            return false;
        }
        if (count($words) > $maxWords) {
            return false;
        }
        if (haxcmsSystemPdfJsLength($text) > $maxLength) {
            return false;
        }
        if (preg_match('/[.!?]$/u', $text)) {
            return false;
        }
        return true;
    }
}

if (!function_exists('haxcmsSystemGetPdfListMatch')) {
    function haxcmsSystemGetPdfListMatch($text)
    {
        // Unordered: leading bullet/dash markers.
        if (preg_match('/^[-\x{2022}\x{25CF}\x{25AA}\x{25E6}]\s+/u', $text)) {
            return array(
                'listType' => 'ul',
                'content'  => preg_replace('/^[-\x{2022}\x{25CF}\x{25AA}\x{25E6}]\s+/u', '', $text),
            );
        }
        // Ordered: leading "N." or "N)" (optionally parenthesized).
        if (preg_match('/^\(?\d+[\.)]\s+/u', $text)) {
            return array(
                'listType' => 'ol',
                'content'  => preg_replace('/^\(?\d+[\.)]\s+/u', '', $text),
            );
        }
        return null;
    }
}

if (!function_exists('haxcmsSystemShouldMergePdfParagraph')) {
    function haxcmsSystemShouldMergePdfParagraph($currentText, $nextText)
    {
        if (!preg_match('/[.!?:;]$/u', $currentText)) {
            return true;
        }
        if (preg_match('/^[a-z]/u', $nextText)) {
            return true;
        }
        return false;
    }
}

if (!function_exists('haxcmsSystemEscapePdfHtml')) {
    function haxcmsSystemEscapePdfHtml($value)
    {
        // Node's escapeHtml: & < > only. (Runs now carry glyph widths, so
        // the row builder places word breaks itself; the old pass that joined
        // a lone trailing letter onto the word before it turned real words
        // like "Lesson A" and "and a" into "LessonA" and "anda".)
        return str_replace(array('&', '<', '>'), array('&amp;', '&lt;', '&gt;'), (string) $value);
    }
}

return function ($context) {
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/system/api';

    $fileKey = null;
    foreach (array('upload', 'file', 'file-upload') as $key) {
        if (isset($_FILES[$key]) && is_array($_FILES[$key]) && isset($_FILES[$key]['tmp_name']) && $_FILES[$key]['tmp_name'] !== '') {
            $fileKey = $key;
            break;
        }
    }

    if ($fileKey === null) {
        SiteRouteUtils::sendFormattedResponse(
            array('status' => 400, 'data' => array('error' => 'No file uploaded', 'items' => array(), 'filename' => null)),
            array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }

    $file     = $_FILES[$fileKey];
    $filename = isset($file['name']) ? (string) $file['name'] : 'file.pdf';

    if (!preg_match('/\.pdf$/i', $filename)) {
        SiteRouteUtils::sendFormattedResponse(
            array('status' => 400, 'data' => array('error' => 'Invalid file type. Expected .pdf, got: ' . $filename, 'items' => array(), 'filename' => $filename)),
            array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }

    $tmpPath    = $file['tmp_name'];
    $firstBytes = @file_get_contents($tmpPath, false, null, 0, 4);
    if ($firstBytes === false || substr($firstBytes, 0, 4) !== '%PDF') {
        SiteRouteUtils::sendFormattedResponse(
            array('status' => 400, 'data' => array('error' => 'Uploaded file is not a valid PDF', 'items' => array(), 'filename' => $filename)),
            array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
            $context->routeSuffix,
            $apiBasePath
        );
        return;
    }

    $body     = $context->body;
    $method   = (is_array($body) && isset($body['method'])) ? (string) $body['method'] : 'site';
    $type     = (is_array($body) && isset($body['type']))   ? (string) $body['type']   : '';
    $parentId = (is_array($body) && isset($body['parentId']) && $body['parentId'] !== null && $body['parentId'] !== 'null')
        ? (string) $body['parentId']
        : null;

    try {
        $html = haxcmsSystemConvertPdfToSemanticHtml($tmpPath);

        // The PDF converter produces trusted, programmatically-generated markup
        // (not arbitrary untrusted HTML), including inline `<img src="data:...">`
        // tags for extracted page images. Skip the centralized sanitize-on-import
        // step here so those tags survive in this route's JSON response; the
        // content is still sanitized later, when a client round-trips an item
        // through createNode/addPage (which run MaterializeInlineImages::materialize()
        // followed by SanitizeContent::sanitizeHTMLForStorage()).
        $items = haxcmsImportHtmlToItems($html, array(
            'titleValue'   => preg_replace('/\.pdf$/i', '', $filename),
            'method'       => $method,
            'type'         => $type,
            'parentId'     => $parentId,
            'skipSanitize' => true,
        ));
        SiteRouteUtils::sendFormattedResponse(
            array('status' => 200, 'data' => array('items' => $items, 'filename' => $filename)),
            array('statusCode' => 200, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
            $context->routeSuffix,
            $apiBasePath
        );
    } catch (\Exception $e) {
        SiteRouteUtils::sendFormattedResponse(
            array('status' => 400, 'data' => array('error' => 'Error processing PDF import: ' . HAXCMSClientErrorMessage::detail($e), 'items' => array(), 'filename' => $filename)),
            array('statusCode' => 400, 'allowedFormats' => array('json'), 'defaultFormat' => 'json', 'envelope' => false),
            $context->routeSuffix,
            $apiBasePath
        );
    }
};
