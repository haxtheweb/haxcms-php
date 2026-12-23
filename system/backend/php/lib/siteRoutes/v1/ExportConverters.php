<?php
require_once dirname(__FILE__) . '/../../../vendor/autoload.php';
// Security (SEC-SSRF): SsrfGuard used by fetchCoverData to validate the cover
// image URL before fetching, blocking SSRF to internal/metadata addresses.
include_once dirname(__FILE__) . '/../../SsrfGuard.php';
// Security (SEC-SANITIZE): SanitizeContent used by sanitizeExportHtml for DOM-based
// HTML sanitization in the export path.
include_once dirname(__FILE__) . '/../../SanitizeContent.php';

class ExportConverters
{
    const ITEM_EXPORT_FORMATS = array('pdf', 'docx', 'html', 'md', 'json', 'yaml', 'xml', 'epub');

    public static function getItemExportFormats()
    {
        return self::ITEM_EXPORT_FORMATS;
    }

    public static function sanitizeDownloadFileName($value = '', $fallback = 'export')
    {
        $sanitized = preg_replace('/[^a-zA-Z0-9._-]+/', '-', (string) $value);
        $sanitized = preg_replace('/-+/', '-', $sanitized);
        $sanitized = preg_replace('/^-+/', '', $sanitized);
        $sanitized = preg_replace('/-+$/', '', $sanitized);
        if ($sanitized != '') {
            return $sanitized;
        }
        return $fallback;
    }

    public static function getSiteExportFileBaseName($site)
    {
        if (
            isset($site) &&
            isset($site->manifest) &&
            isset($site->manifest->metadata) &&
            isset($site->manifest->metadata->site) &&
            isset($site->manifest->metadata->site->name) &&
            $site->manifest->metadata->site->name != ''
        ) {
            return self::sanitizeDownloadFileName($site->manifest->metadata->site->name, 'site');
        }
        if (isset($site) && isset($site->manifest) && isset($site->manifest->title) && $site->manifest->title != '') {
            return self::sanitizeDownloadFileName($site->manifest->title, 'site');
        }
        if (isset($site) && isset($site->name) && $site->name != '') {
            return self::sanitizeDownloadFileName($site->name, 'site');
        }
        return 'site';
    }

    public static function getItemExportFileBaseName($item)
    {
        if (isset($item) && isset($item->slug) && $item->slug != '') {
            return self::sanitizeDownloadFileName($item->slug, 'item');
        }
        if (isset($item) && isset($item->title) && $item->title != '') {
            return self::sanitizeDownloadFileName($item->title, 'item');
        }
        if (isset($item) && isset($item->id) && $item->id != '') {
            return self::sanitizeDownloadFileName($item->id, 'item');
        }
        return 'item';
    }

    public static function buildSiteExportDocumentTitle($site)
    {
        if (isset($site) && isset($site->manifest) && isset($site->manifest->title) && $site->manifest->title != '') {
            return (string) $site->manifest->title;
        }
        if (isset($site) && isset($site->name) && $site->name != '') {
            return (string) $site->name;
        }
        return 'Site export';
    }

    /**
     * The data-item-parents attribute a site export's container carries, so an
     * import can rebuild the outline: a JSON object of item id to parent id
     * for every exported page whose parent is in the same export (a branch's
     * root, or a page whose parent was left out as not visible, is top level).
     * On the container, not each page, because Insights splits the document
     * export by its exact <article> markup. haxcms-nodejs
     * exportItemParentsAttribute writes the same JSON.
     *
     * @param array<int, mixed> $items the exported items, in export order
     */
    public static function exportItemParentsAttribute(array $items): string
    {
        $ids = array();
        foreach ($items as $item) {
            if ($item && isset($item->id) && $item->id !== '') {
                $ids[(string) $item->id] = true;
            }
        }
        $parents = new stdClass();
        foreach ($items as $item) {
            if ($item && isset($item->id) && $item->id !== '' && isset($item->parent) && $item->parent !== '' && isset($ids[(string) $item->parent])) {
                $parents->{(string) $item->id} = (string) $item->parent;
            }
        }
        return ' data-item-parents="' . self::escapeHtmlValue(json_encode($parents, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '"';
    }

    public static function buildItemExportDocumentTitle($item)
    {
        if (isset($item) && isset($item->title) && $item->title != '') {
            return (string) $item->title;
        }
        if (isset($item) && isset($item->slug) && $item->slug != '') {
            return (string) $item->slug;
        }
        if (isset($item) && isset($item->id) && $item->id != '') {
            return (string) $item->id;
        }
        return 'Item export';
    }

    /**
     * The CDN base an html export may load its build from: an absolute
     * http(s) URL of a host, optional port and plain path (no credentials,
     * query, fragment, quotes or other markup characters), answered ending
     * in "/". Anything else answers '' (no wrapping). haxcms-nodejs keeps
     * the same rule (exportMagicCdn in src/siteRoutes/v1/exports.js).
     */
    public static function exportMagicCdn($raw = '')
    {
        if (!is_string($raw)) {
            return '';
        }
        $value = trim($raw);
        if (
            strlen($value) > 2048 ||
            !preg_match('#^https?://[A-Za-z0-9.-]+(:[0-9]{1,5})?(/[A-Za-z0-9._~%/-]*)?$#D', $value)
        ) {
            return '';
        }
        return substr($value, -1) === '/' ? $value : $value . '/';
    }

    public static function escapeHtmlValue($value = '')
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    // Accessibility: every exported HTML document declares the site's language
    // (WCAG 3.1.1) and its text direction, so screen readers pick the right
    // voice and right-to-left sites read in order. Only BCP 47 characters are
    // kept. Mirrors haxcms-nodejs exports.js getSiteExportLang.
    const RTL_LANGUAGES = array('ar', 'arc', 'ckb', 'dv', 'fa', 'he', 'ks', 'ku', 'ps', 'sd', 'ug', 'ur', 'yi');

    public static function getSiteExportLang($site = null)
    {
        $lang = $site !== null ? (string) SiteRouteUtils::getSiteLanguage($site) : '';
        $lang = substr(preg_replace('/[^A-Za-z0-9-]/', '', $lang), 0, 35);
        return $lang != '' ? $lang : 'en';
    }

    public static function getExportLangDirAttributes($lang = 'en')
    {
        $parts = explode('-', (string) $lang);
        $primary = strtolower($parts[0]);
        $dir = in_array($primary, self::RTL_LANGUAGES, true) ? 'rtl' : 'ltr';
        return 'lang="' . self::escapeHtmlValue($lang) . '" dir="' . $dir . '"';
    }

    public static function sanitizeExportHtml($html = '')
    {
        // Security (SEC-SANITIZE): use the DOM-based SanitizeContent sanitizer instead
        // of bypassable regex stripping (the content is already sanitized on
        // write; this is defense-in-depth for the export path).
        $sanitized = SanitizeContent::sanitizeHTMLForStorage((string) $html);
        $sanitized = trim($sanitized);
        if ($sanitized == '') {
            $sanitized = '<p>No content available</p>';
        }
        return $sanitized;
    }

    public static function resolveExportMediaType($format = 'pdf')
    {
        $map = array(
            'pdf' => 'application/pdf',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'html' => 'text/html; charset=utf-8',
            'md' => 'text/markdown; charset=utf-8',
            'json' => 'application/json; charset=utf-8',
            'yaml' => 'application/yaml; charset=utf-8',
            'xml' => 'application/xml; charset=utf-8',
            'epub' => 'application/epub+zip',
        );
        $key = strtolower(trim((string) $format));
        if (array_key_exists($key, $map)) {
            return $map[$key];
        }
        return 'application/octet-stream';
    }

    public static function sendFileDownload($content, $mediaType, $filename)
    {
        $safeMediaType = (string) $mediaType;
        $safeFilename = str_replace('"', '', (string) $filename);
        $buffer = is_string($content) ? $content : (string) $content;
        http_response_code(200);
        header('Content-Type: ' . $safeMediaType);
        header('Content-Disposition: attachment; filename="' . $safeFilename . '"');
        header('Content-Length: ' . strlen($buffer));
        print $buffer;
        return;
    }

    public static function buildItemExportHtml($item, $content = '', $site = null)
    {
        $itemTitle = self::buildItemExportDocumentTitle($item);
        $itemContent = (string) $content;
        $parts = array();
        $parts[] = '<!doctype html>';
        $parts[] = '<html ' . self::getExportLangDirAttributes(self::getSiteExportLang($site)) . '>';
        $parts[] = '<head>';
        $parts[] = '<meta charset="utf-8" />';
        $parts[] = '<title>' . self::escapeHtmlValue($itemTitle) . '</title>';
        $parts[] = '</head>';
        $parts[] = '<body>';
        $parts[] = '<article data-haxcms-export="item" data-item-id="' . self::escapeHtmlValue(isset($item->id) ? (string) $item->id : '') . '" data-item-slug="' . self::escapeHtmlValue(isset($item->slug) ? (string) $item->slug : '') . '">';
        $parts[] = '<h1>' . self::escapeHtmlValue($itemTitle) . '</h1>';
        $parts[] = $itemContent;
        $parts[] = '</article>';
        $parts[] = '</body>';
        $parts[] = '</html>';
        return implode("\n", $parts);
    }

    /**
     * Drop items an anonymous visitor must not see (unpublished or hidden
     * from the menu). Applied to whole-site exports served to anonymous
     * callers so they can never reveal pages the per-item routes 404 on.
     */
    public static function filterItemsVisibleToAnonymous($items = array())
    {
        return array_values(array_filter($items, function ($item) {
            return $item && SiteRouteUtils::isItemVisibleToAnonymous($item);
        }));
    }
    /**
     * Whole site as one markdown document, in outline order: the site title
     * and description, then each page as a "## Title" section with its
     * canonical URL. Page bodies come from the pages/<id>/index.md sidecars
     * that are rebuilt on every page save (writePageAlternateFormats), so
     * this is a concatenation, not a conversion; pages without a sidecar
     * fall back to converting their HTML. $visibleOnly drops unpublished and
     * hidden pages (always on for anonymous callers and llms-full.txt).
     */
    public static function buildSiteExportMarkdown($site, $ancestor = '', $visibleOnly = false)
    {
        $itemsToExport = self::getSiteExportItems($site, $ancestor);
        if ($visibleOnly) {
            $itemsToExport = self::filterItemsVisibleToAnonymous($itemsToExport);
        }
        $siteTitle = self::buildSiteExportDocumentTitle($site);
        $parts = array();
        $parts[] = '# ' . $siteTitle;
        if (isset($site->manifest->description) && trim((string) $site->manifest->description) != '') {
            $parts[] = '';
            $parts[] = '> ' . trim(preg_replace('/\s+/', ' ', (string) $site->manifest->description));
        }
        $pageUrlBase = self::getSiteExportPageUrlBase($site);
        foreach ($itemsToExport as $item) {
            if (!$item) {
                continue;
            }
            $parts[] = '';
            $parts[] = '## ' . self::buildItemExportDocumentTitle($item);
            $parts[] = '';
            if (isset($item->slug) && $item->slug != '') {
                $parts[] = 'Source: ' . $pageUrlBase . SiteRouteUtils::encodeSlugPath((string) $item->slug);
                $parts[] = '';
            }
            $parts[] = trim(self::getItemMarkdownBody($site, $item));
        }
        return trim(implode("\n", $parts)) . "\n";
    }

    /**
     * Ordered items for a whole-site export, optionally limited to the
     * branch under $ancestor.
     */
    public static function getSiteExportItems($site, $ancestor = '')
    {
        $orderedItems = SiteRouteUtils::getOrderedItems($site);
        if (
            $ancestor == '' ||
            !isset($site) ||
            !isset($site->manifest) ||
            !method_exists($site->manifest, 'findBranch')
        ) {
            return $orderedItems;
        }
        try {
            $branch = $site->manifest->findBranch($ancestor);
            if (is_array($branch)) {
                $branchIds = array();
                foreach ($branch as $branchItem) {
                    if (isset($branchItem->id)) {
                        $branchIds[(string) $branchItem->id] = true;
                    }
                }
                return array_values(array_filter($orderedItems, function ($item) use ($branchIds) {
                    return isset($item->id) && array_key_exists((string) $item->id, $branchIds);
                }));
            }
        }
        catch (Exception $e) {
        }
        return $orderedItems;
    }

    /**
     * Absolute page URL prefix when the site has a domain, otherwise the
     * site base path; always ends with a slash.
     */
    public static function getSiteExportPageUrlBase($site)
    {
        if (
            isset($site->manifest->metadata->site->domain) &&
            is_string($site->manifest->metadata->site->domain) &&
            preg_match('/^https?:\/\//i', $site->manifest->metadata->site->domain)
        ) {
            return rtrim($site->manifest->metadata->site->domain, '/') . '/';
        }
        return rtrim(SiteRouteUtils::getSiteBasePath($site), '/') . '/';
    }

    /**
     * Markdown body for one page: the save-time sidecar when present,
     * otherwise a conversion of the page HTML.
     */
    public static function getItemMarkdownBody($site, $item)
    {
        if (
            isset($item->location) &&
            is_string($item->location) &&
            $item->location != '' &&
            isset($site->directory) &&
            isset($site->manifest->metadata->site->name) &&
            method_exists($site, 'getPageAlternateLocation')
        ) {
            $sidecar = rtrim((string) $site->directory, '/') . '/' .
                $site->manifest->metadata->site->name . '/' .
                $site->getPageAlternateLocation($item->location, 'md');
            if (strpos($sidecar, '..') === false && is_file($sidecar)) {
                $markdown = @file_get_contents($sidecar);
                if (is_string($markdown)) {
                    return $markdown;
                }
            }
        }
        return self::htmlToMarkdown((string) SiteRouteUtils::getItemContent($site, $item));
    }

    /**
     * Send a text export inline with validators so agents and proxies can
     * revalidate cheaply. $isPublic marks anonymous-view responses as
     * shareable; responses that may include unpublished pages are private.
     */
    public static function sendCacheableText($body, $mediaType, $isPublic = true)
    {
        $buffer = (string) $body;
        $etag = '"' . sha1($buffer) . '"';
        header('Content-Type: ' . (string) $mediaType);
        header('ETag: ' . $etag);
        header('Cache-Control: ' . ($isPublic ? 'public, max-age=300' : 'private, no-cache'));
        header('Vary: Authorization');
        $ifNoneMatch = isset($_SERVER['HTTP_IF_NONE_MATCH']) ? trim((string) $_SERVER['HTTP_IF_NONE_MATCH']) : '';
        if ($ifNoneMatch !== '' && ($ifNoneMatch === $etag || $ifNoneMatch === 'W/' . $etag)) {
            http_response_code(304);
            return;
        }
        http_response_code(200);
        header('Content-Length: ' . strlen($buffer));
        print $buffer;
    }

    /**
     * @param callable|null $onPage called after each page with ($done,
     *   $total), so a site-export job can report "page 12 of 40"
     *   (haxtheweb/issues#3460)
     */
    public static function buildSiteExportHtml($site, $ancestor = '', $magic = '', $visibleOnly = false, $onPage = null)
    {
        $orderedItems = SiteRouteUtils::getOrderedItems($site);
        $siteTitle = self::buildSiteExportDocumentTitle($site);

        $itemsToExport = $orderedItems;
        if (
            $ancestor != '' &&
            isset($site) &&
            isset($site->manifest) &&
            method_exists($site->manifest, 'findBranch')
        ) {
            try {
                $branch = $site->manifest->findBranch($ancestor);
                if (is_array($branch)) {
                    $branchIds = array();
                    foreach ($branch as $branchItem) {
                        if (isset($branchItem->id)) {
                            $branchIds[(string) $branchItem->id] = true;
                        }
                    }
                    $itemsToExport = array_values(array_filter($orderedItems, function ($item) use ($branchIds) {
                        return isset($item->id) && array_key_exists((string) $item->id, $branchIds);
                    }));
                }
            }
            catch (Exception $e) {
            }
        }

        if ($visibleOnly) {
            $itemsToExport = self::filterItemsVisibleToAnonymous($itemsToExport);
        }

        if ($magic != '') {
            $content = self::buildSiteExportHtmlContent($site, $ancestor, $visibleOnly);
            $parts = array();
            $parts[] = '<!DOCTYPE html>';
            $parts[] = '<html ' . self::getExportLangDirAttributes(self::getSiteExportLang($site)) . '>';
            $parts[] = '<head>';
            $parts[] = '<meta charset="utf-8">';
            $parts[] = '<link rel="preconnect" crossorigin href="' . self::escapeHtmlValue($magic) . '">';
            $parts[] = '<link rel="preload" href="' . self::escapeHtmlValue($magic) . 'build.js" as="script" />';
            $parts[] = '<link rel="preload" href="' . self::escapeHtmlValue($magic) . 'wc-registry.json" as="fetch" crossorigin="anonymous" />';
            $parts[] = '<link rel="preload" href="' . self::escapeHtmlValue($magic) . 'build/es6/node_modules/@haxtheweb/dynamic-import-registry/dynamic-import-registry.js" as="script" crossorigin="anonymous" />';
            $parts[] = '<link rel="modulepreload" href="' . self::escapeHtmlValue($magic) . 'build/es6/node_modules/@haxtheweb/dynamic-import-registry/dynamic-import-registry.js" />';
            $parts[] = '<link rel="preload" href="' . self::escapeHtmlValue($magic) . 'build/es6/node_modules/@haxtheweb/wc-autoload/wc-autoload.js" as="script" crossorigin="anonymous" />';
            $parts[] = '<link rel="modulepreload" href="' . self::escapeHtmlValue($magic) . 'build/es6/node_modules/@haxtheweb/wc-autoload/wc-autoload.js" />';
            $parts[] = '<link rel="stylesheet" href="' . self::escapeHtmlValue($magic) . 'build/es6/node_modules/@haxtheweb/haxcms-elements/lib/base.css" />';
            $parts[] = '<meta name="viewport" content="width=device-width, minimum-scale=1, initial-scale=1, user-scalable=yes">';
            $parts[] = '</head>';
            $parts[] = '<body>';
            $parts[] = '<haxcms-print-theme' . self::exportItemParentsAttribute($itemsToExport) . '>';
            $parts[] = $content;
            $parts[] = '</haxcms-print-theme>';
            $parts[] = '</body>';
            $parts[] = '<script>window.__appCDN="' . self::escapeHtmlValue($magic) . '";</script>';
            $parts[] = '<script src="' . self::escapeHtmlValue($magic) . 'build.js"></script>';
            $parts[] = '</html>';
            return implode("\n", $parts);
        }

        $parts = array();
        $parts[] = '<!doctype html>';
        $parts[] = '<html ' . self::getExportLangDirAttributes(self::getSiteExportLang($site)) . '>';
        $parts[] = '<head>';
        $parts[] = '<meta charset="utf-8" />';
        $parts[] = '<title>' . self::escapeHtmlValue($siteTitle) . '</title>';
        $parts[] = '</head>';
        $parts[] = '<body>';
        $parts[] = '<main data-haxcms-export="site" data-title="' . self::escapeHtmlValue($siteTitle) . '"' . self::exportItemParentsAttribute($itemsToExport) . '>';
        $parts[] = '<h1>' . self::escapeHtmlValue($siteTitle) . '</h1>';
        $pageNumber = 0;
        $pageTotal = count($itemsToExport);
        foreach ($itemsToExport as $item) {
            if (!$item) {
                $pageNumber++;
                continue;
            }
            $itemTitle = self::buildItemExportDocumentTitle($item);
            $itemContent = SiteRouteUtils::getItemContent($site, $item);
            $pageNumber++;
            if ($onPage !== null) {
                call_user_func($onPage, $pageNumber, $pageTotal);
            }
            $parts[] = '<article data-item-id="' . self::escapeHtmlValue(isset($item->id) ? (string) $item->id : '') . '" data-item-slug="' . self::escapeHtmlValue(isset($item->slug) ? (string) $item->slug : '') . '">';
            $parts[] = '<h2>' . self::escapeHtmlValue($itemTitle) . '</h2>';
            $parts[] = (string) $itemContent;
            $parts[] = '</article>';
        }
        $parts[] = '</main>';
        $parts[] = '</body>';
        $parts[] = '</html>';
        return implode("\n", $parts);
    }

    public static function buildSiteExportHtmlContent($site, $ancestor = '', $visibleOnly = false)
    {
        $orderedItems = SiteRouteUtils::getOrderedItems($site);
        $parts = array();
        $parts[] = '<h1>' . self::escapeHtmlValue(self::buildSiteExportDocumentTitle($site)) . '</h1>';

        $itemsToExport = $orderedItems;
        if (
            $ancestor != '' &&
            isset($site) &&
            isset($site->manifest) &&
            method_exists($site->manifest, 'findBranch')
        ) {
            try {
                $branch = $site->manifest->findBranch($ancestor);
                if (is_array($branch)) {
                    $branchIds = array();
                    foreach ($branch as $branchItem) {
                        if (isset($branchItem->id)) {
                            $branchIds[(string) $branchItem->id] = true;
                        }
                    }
                    $itemsToExport = array_values(array_filter($orderedItems, function ($item) use ($branchIds) {
                        return isset($item->id) && array_key_exists((string) $item->id, $branchIds);
                    }));
                }
            }
            catch (Exception $e) {
            }
        }

        if ($visibleOnly) {
            $itemsToExport = self::filterItemsVisibleToAnonymous($itemsToExport);
        }
        foreach ($itemsToExport as $item) {
            if (!$item) {
                continue;
            }
            $itemContent = SiteRouteUtils::getItemContent($site, $item);
            // each page's title before its content, as in the document export
            $parts[] = '<h2>' . self::escapeHtmlValue(self::buildItemExportDocumentTitle($item)) . '</h2>';
            $parts[] = '<div data-jos-item-id="' . self::escapeHtmlValue(isset($item->id) ? (string) $item->id : '') . '">';
            $parts[] = (string) $itemContent;
            $parts[] = '</div>';
        }
        return implode("\n", $parts);
    }

    /**
     * Print stylesheet for PDF exports (parity with haxcms-nodejs
     * PDF_EXPORT_PRINT_CSS). The export HTML is sanitized and theme-less, so
     * without this Dompdf prints ~12pt Times and images at their natural size:
     * a phone photo (1536x2048 at 96dpi) runs off the page, is cropped, and
     * pushes everything after it onto later pages. Injected after sanitizing
     * because it is ours, not user content. DejaVu Sans ships with Dompdf, so
     * the font is always available and embeds as TrueType (full Unicode, and
     * text extracts cleanly on a later PDF import).
     */
    const PDF_EXPORT_PRINT_CSS = '@page { size: A4; margin: 18mm 16mm; }
body { margin: 0; color: #1f2328; font-family: "DejaVu Sans", sans-serif; font-size: 10.5pt; line-height: 1.5; }
h1, h2, h3, h4, h5, h6 { line-height: 1.25; margin: 1.1em 0 0.45em; page-break-after: avoid; }
h1:first-child, h2:first-child, h3:first-child, p:first-child { margin-top: 0; }
h1 { font-size: 20pt; } h2 { font-size: 16pt; } h3 { font-size: 13pt; } h4 { font-size: 11.5pt; } h5, h6 { font-size: 10.5pt; }
p, ul, ol, dl, blockquote, pre, table, figure { margin: 0 0 0.8em; }
p, li { orphans: 3; widows: 3; }
ul, ol { padding-left: 1.4em; } li { margin: 0.2em 0; }
a { color: #0b5cad; text-decoration: underline; }
img { max-width: 100%; max-height: 130mm; width: auto; height: auto; margin: 0.6em 0; page-break-inside: avoid; }
p.hax-pdf-image { text-align: center; }
figure { page-break-inside: avoid; text-align: center; } figcaption { font-size: 9pt; color: #57606a; margin-top: 0.3em; }
blockquote { margin-left: 0; padding: 0.2em 0 0.2em 1em; border-left: 3px solid #d0d7de; color: #424a53; }
pre, code { font-family: "DejaVu Sans Mono", monospace; font-size: 9pt; }
pre { white-space: pre-wrap; padding: 0.6em 0.8em; background: #f6f8fa; page-break-inside: avoid; }
table { border-collapse: collapse; width: 100%; font-size: 9.5pt; } th, td { border: 1px solid #d0d7de; padding: 4px 8px; text-align: left; vertical-align: top; } tr { page-break-inside: avoid; }
hr { border: 0; border-top: 1px solid #d0d7de; margin: 1.2em 0; }';

    /**
     * Put the PDF export print stylesheet in the document head (creating a
     * head when the fragment has none).
     *
     * @param string $html
     * @return string
     */
    public static function withPdfExportStyles($html = '')
    {
        $styleTag = '<style>' . self::PDF_EXPORT_PRINT_CSS . '</style>';
        $html = (string) $html;
        // Dompdf ignores auto margins on images, so centre an image that is
        // alone in its paragraph through the paragraph's text-align instead
        $html = preg_replace(
            '/<p>(\s*<img\b[^>]*>\s*)<\/p>/i',
            '<p class="hax-pdf-image">$1</p>',
            $html
        );
        if (preg_match('/<head(\s[^>]*)?>/i', $html)) {
            return preg_replace_callback('/<head(\s[^>]*)?>/i', function ($m) use ($styleTag) {
                return $m[0] . $styleTag;
            }, $html, 1);
        }
        return '<head>' . $styleTag . '</head>' . $html;
    }

    /**
     * A whole-site pdf, docx or epub: what the export route sends and what a
     * site-export job saves (haxtheweb/issues#3460) are the same bytes.
     * Mirrors haxcms-nodejs exports.js buildSiteExportBinary.
     * @param callable|null $onPage called after each page with ($done, $total)
     * @return string the file's bytes
     */
    public static function buildSiteExportBinary($site, $format, $ancestor = '', $onPage = null)
    {
        $siteBasePath = SiteRouteUtils::getSiteBasePath($site);
        if ($format == 'epub') {
            return self::buildSiteEpubString($site, $siteBasePath, $ancestor, $onPage);
        }
        $siteHtml = self::buildSiteExportHtml($site, $ancestor, '', false, $onPage);
        if ($format == 'pdf') {
            return self::htmlToPdfString($siteHtml, $siteBasePath, $site);
        }
        return self::htmlToDocxString($siteHtml, $siteBasePath, $site);
    }

    public static function htmlToPdfString($html = '', $base = '/', $site = null)
    {
        $sanitized = self::sanitizeExportHtml($html);
        $tempDir = sys_get_temp_dir();
        if (!is_dir($tempDir) || !is_writable($tempDir)) {
            throw new Exception('PDF export requires a writable temp directory');
        }
        $normalizedBase = '/';
        if ($base != '') {
            $normalizedBase = SiteRouteUtils::normalizeBasePath($base);
        }
        $siteDirectory = '';
        if ($site !== null) {
            $siteDirectory = SiteRouteUtils::getSiteDirectory($site);
        }
        $chrootPaths = array();
        if ($siteDirectory != '' && is_dir($siteDirectory)) {
            $realSiteDir = realpath($siteDirectory);
            if (is_string($realSiteDir) && $realSiteDir !== '') {
                // Convert HAX media components (media-image, simple-img) into
                // real <img> elements so Dompdf can see them — same
                // normalization EPUB and DOCX exports already use.
                $normalized = self::normalizeHtmlForDocumentExport($sanitized, $normalizedBase, array(), 'pdf', $realSiteDir);
                // Resolve each img src to an absolute filesystem path under the
                // site directory so Dompdf can read the file via the file://
                // protocol. Without this, Dompdf treats the URL-space base path
                // (e.g. /aa121/) as a filesystem path via realpath(), which
                // returns false and triggers "Image not found or type unknown".
                $sanitized = self::resolvePdfImageSources($normalized, $normalizedBase, $realSiteDir);
                $chrootPaths[] = $realSiteDir;
            }
        }
        // Dompdf produces a blank, empty-page PDF when handed an HTML fragment
        // with no <head> element (sanitizeExportHtml strips the document
        // wrapper, leaving a bare fragment). Always ensure a <head> exists so
        // the body content renders. Include a <base> tag when a non-root base
        // path is available so relative URLs resolve.
        $baseTag = '';
        if ($normalizedBase != '' && $normalizedBase != '/') {
            $baseTag = '<base href="' . htmlspecialchars($normalizedBase, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '" />';
        }
        if (stripos($sanitized, '<head>') !== false) {
            if ($baseTag != '') {
                $sanitized = preg_replace('/<head>/i', '<head>' . $baseTag, $sanitized, 1);
            }
        }
        else {
            $sanitized = '<head>' . $baseTag . '<meta charset="utf-8" /></head>' . $sanitized;
        }
        $sanitized = self::withPdfExportStyles($sanitized);
        $options = array(
            'isRemoteEnabled' => false,
            'defaultFont' => 'DejaVu Sans',
            'tempDir' => $tempDir,
        );
        if (count($chrootPaths) > 0) {
            // Allow Dompdf to read local image files under the site directory.
            // Options::validateLocalUri always appends the Dompdf rootDir to
            // the chroot check, so bundled fonts still load.
            $options['chroot'] = $chrootPaths;
        }
        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->set_option('isHtml5ParserEnabled', true);
        $dompdf->loadHtml($sanitized);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();
        $output = $dompdf->output();
        if (!is_string($output) || $output == '') {
            throw new Exception('PDF export conversion returned empty output');
        }
        return $output;
    }

    /**
     * Rewrite <img> src attributes in the given HTML fragment to absolute
     * filesystem paths under the site directory so Dompdf can load them via
     * the file:// protocol. Data URIs and remote URLs are left untouched.
     *
     * @param string $html
     * @param string $basePath
     * @param string $siteDirectory Realpath-resolved site directory
     * @return string
     */
    public static function resolvePdfImageSources($html, $basePath, $siteDirectory)
    {
        if ((string) $html == '') {
            return '';
        }
        if (!is_string($siteDirectory) || $siteDirectory == '' || !is_dir($siteDirectory)) {
            return (string) $html;
        }
        $realSiteDir = realpath($siteDirectory);
        if (!is_string($realSiteDir) || $realSiteDir === '') {
            return (string) $html;
        }
        $normalizedBase = SiteRouteUtils::normalizeBasePath($basePath);
        $html5 = new \Masterminds\HTML5();
        $doc = $html5->loadHTML('<div id="haxcms-pdf-wrapper">' . (string) $html . '</div>');
        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('x', 'http://www.w3.org/1999/xhtml');
        $images = $xpath->query("//x:img[@src]");
        foreach ($images as $img) {
            $src = trim((string) $img->getAttribute('src'));
            if ($src == '') {
                continue;
            }
            // Leave data URIs, remote URLs, and protocol-relative URLs untouched.
            if (preg_match('/^(data:|https?:\/\/|\/\/)/i', $src)) {
                continue;
            }
            $resolved = self::resolveLocalImageFile($src, $normalizedBase, $realSiteDir);
            if ($resolved !== '') {
                $img->setAttribute('src', $resolved);
            }
        }
        $wrapper = $doc->getElementById('haxcms-pdf-wrapper');
        if ($wrapper) {
            $inner = '';
            foreach ($wrapper->childNodes as $child) {
                $inner .= $doc->saveXML($child);
            }
            return $inner;
        }
        return (string) $html;
    }

    /**
     * Resolve a relative or site-relative image URL to an absolute filesystem
     * path under the site directory. Returns the realpath or an empty string
     * if the file cannot be found, is unreadable, or escapes the site dir.
     *
     * @param string $src
     * @param string $normalizedBase
     * @param string $realSiteDir
     * @return string
     */
    public static function resolveLocalImageFile($src, $normalizedBase, $realSiteDir)
    {
        $value = trim((string) $src);
        if ($value == '' || strpos($value, chr(0)) !== false) {
            return '';
        }
        // Strip the base path prefix (e.g. /aa121/ → files/x.png).
        $relative = $value;
        if ($normalizedBase != '/' && strpos($relative, $normalizedBase) === 0) {
            $relative = substr($relative, strlen($normalizedBase));
        }
        $relative = ltrim($relative, '/');
        if ($relative == '' || strpos($relative, '..') !== false) {
            return '';
        }
        // Try the site root first, then the files/ subdirectory where
        // HAXcms uploads are stored.
        $candidates = array(
            $realSiteDir . '/' . $relative,
            $realSiteDir . '/files/' . $relative,
        );
        foreach ($candidates as $candidate) {
            $realCandidate = realpath($candidate);
            if ($realCandidate === false || !is_file($realCandidate) || !is_readable($realCandidate)) {
                continue;
            }
            if (strpos($realCandidate, $realSiteDir . '/') !== 0 && $realCandidate !== $realSiteDir) {
                continue;
            }
            return $realCandidate;
        }
        return '';
    }

    public static function extractBodyInnerHtml($html)
    {
        $raw = (string) $html;
        if ($raw == '') {
            return '';
        }
        try {
            $html5 = new \Masterminds\HTML5();
            $doc = $html5->loadHTML($raw);
            $body = $doc->getElementsByTagName('body')->item(0);
            if ($body) {
                $inner = '';
                foreach ($body->childNodes as $child) {
                    $inner .= $doc->saveHTML($child);
                }
                if (trim($inner) != '') {
                    return $inner;
                }
            }
        }
        catch (Exception $e) {
            // fall through and return the raw html unchanged
        }
        return $raw;
    }

    public static function htmlToDocxString($html = '', $base = '/', $site = null, $remoteImageFetcher = null, $maxTotalImageBytes = null)
    {
        // PhpWord's HTML parser expects a fragment, not a full HTML document.
        // buildItemExportHtml/buildSiteExportHtml produce full documents, so
        // extract the <body> contents first to avoid parser warnings/errors on
        // <html>/<head>/<meta>/<title>.
        $bodyHtml = self::extractBodyInnerHtml($html);
        $normalizedBase = '/';
        if ($base != '') {
            $normalizedBase = SiteRouteUtils::normalizeBasePath($base);
        }
        // Security (SEC-SSRF): PhpWord's Html::parseImage hands every <img src>
        // to a raw @file_get_contents() (remote URLs -> SSRF, local paths ->
        // cross-site / arbitrary file read). Resolve every image to an inline
        // data: URI here — site files via resolveLocalImageFile (realpath-
        // contained in the site dir), remote http(s) via SsrfGuard with the
        // byte cap — and drop everything else before PhpWord sees the HTML.
        $siteDirectory = '';
        if ($site !== null) {
            $siteDirectory = SiteRouteUtils::getSiteDirectory($site);
        }
        $normalized = self::normalizeHtmlForDocumentExport($bodyHtml, $normalizedBase, array(), 'docx', $siteDirectory);
        $normalized = self::resolveDocxImageSources($normalized, $normalizedBase, $siteDirectory, $remoteImageFetcher, $maxTotalImageBytes);
        $tempDir = sys_get_temp_dir();
        if (!is_dir($tempDir) || !is_writable($tempDir)) {
            throw new Exception('DOCX export requires a writable temp directory');
        }
        $docxContent = self::renderDocxFromHtml($normalized, $tempDir);
        if ($docxContent !== null) {
            return $docxContent;
        }
        // Fallback: the source HTML could not be converted, so emit a clean
        // notice document instead of a corrupt binary.
        $fallbackHtml = '<div><h1>Document Export</h1><p>The original document could not be fully converted. Please try exporting individual pages instead of the entire site.</p></div>';
        $fallbackContent = self::renderDocxFromHtml($fallbackHtml, $tempDir);
        if ($fallbackContent !== null) {
            return $fallbackContent;
        }
        throw new Exception('Unable to complete DOCX export conversion');
    }

    /**
     * Convert sanitized HTML into a Word2007 DOCX binary string.
     *
     * PhpWord's Html::addHtml emits E_WARNING messages on some constructs
     * (unknown elements, edge-case attributes). With display_errors enabled
     * those warnings would print to stdout and corrupt the binary DOCX stream,
     * so a local error handler suppresses them and an output buffer discards
     * any stray output. Returns null when conversion fails so callers can fall
     * back to a simpler document.
     */
    public static function renderDocxFromHtml($html, $tempDir)
    {
        // Security (SEC-SSRF): final gate. Whatever the caller passed, PhpWord
        // only ever sees <img> elements whose src is an inline base64
        // png/jpeg/gif data: URI; anything else is removed (null = the HTML
        // would not parse for PhpWord either).
        $html = self::enforceDocxImageSources((string) $html);
        if ($html === null) {
            return null;
        }
        // Security (SEC-SSRF): PhpWord writes each data: image to a temp file
        // it never deletes. Point its temp dir at a private per-export
        // directory and remove it afterwards.
        $workDir = rtrim((string) $tempDir, '/') . '/haxcms_docx_' . bin2hex(random_bytes(8));
        if (!@mkdir($workDir, 0700, true)) {
            return null;
        }
        $previousPhpWordTemp = \PhpOffice\PhpWord\Settings::getTempDir();
        \PhpOffice\PhpWord\Settings::setTempDir($workDir);
        $warnings = array();
        $previousHandler = set_error_handler(function ($severity, $message) use (&$warnings) {
            $warnings[] = $message;
            return true;
        }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
        ob_start();
        try {
            $phpWord = new \PhpOffice\PhpWord\PhpWord();
            $section = $phpWord->addSection();
            // $html here is an HTML fragment (no <html>/<body> wrapper), so
            // fullHTML must be false. PhpWord's Html::addHtml() wraps fragments
            // in a synthetic <body> tag itself when fullHTML is false; passing
            // true against a fragment left it looking for a <body> element that
            // was never present, so parseNode() received null and silently
            // produced an empty document (the bug behind blank DOCX exports).
            \PhpOffice\PhpWord\Shared\Html::addHtml($section, (string) $html, false);
            $tmpDocx = $workDir . '/export.docx';
            $objWriter = \PhpOffice\PhpWord\IOFactory::createWriter($phpWord, 'Word2007');
            $objWriter->save($tmpDocx);
            $docxContent = @file_get_contents($tmpDocx);
            @unlink($tmpDocx);
            if ($docxContent === false || $docxContent == '') {
                return null;
            }
            return $docxContent;
        }
        catch (Throwable $e) {
            return null;
        }
        finally {
            ob_end_clean();
            restore_error_handler();
            \PhpOffice\PhpWord\Settings::setTempDir($previousPhpWordTemp === sys_get_temp_dir() ? '' : $previousPhpWordTemp);
            self::removeDirectoryTree($workDir);
        }
    }

    /**
     * Recursively delete a directory this class created (no symlink follow).
     */
    private static function removeDirectoryTree($dir)
    {
        if (!is_string($dir) || $dir === '' || !is_dir($dir) || is_link($dir)) {
            return;
        }
        $entries = @scandir($dir);
        if (is_array($entries)) {
            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }
                $path = $dir . '/' . $entry;
                if (is_dir($path) && !is_link($path)) {
                    self::removeDirectoryTree($path);
                }
                else {
                    @unlink($path);
                }
            }
        }
        @rmdir($dir);
    }

    /**
     * Security (SEC-SSRF): the only <img src> form PhpWord is allowed to see.
     */
    const DOCX_SAFE_IMAGE_SRC_PATTERN = '#^data:image/(png|jpeg|gif);base64,[A-Za-z0-9+/]+={0,2}$#';

    /**
     * Security (SEC-SSRF): total decoded image bytes one DOCX export may
     * inline (50 MiB, parity with Node). Images past the budget are dropped
     * (and not fetched), so a whole-site export cannot inline hundreds of
     * 20 MiB images and exhaust memory_limit. Override per call via the
     * $maxTotalImageBytes argument of htmlToDocxString /
     * resolveDocxImageSources.
     */
    const DOCX_MAX_TOTAL_IMAGE_BYTES = 52428800; // 50 * 1024 * 1024

    /**
     * Security (SEC-SSRF): rewrite every <img> in an export HTML fragment so
     * its src is an inline data: URI PhpWord can embed without any I/O of its
     * own, and drop images that cannot be resolved safely:
     *   - data:image/(png|jpeg|gif);base64 -> re-validated (decoded bytes must
     *     be a real png/jpeg/gif) and re-encoded;
     *   - http(s):// and protocol-relative // -> fetched through SsrfGuard
     *     (private/reserved targets refused, IP pinned, redirects re-checked,
     *     byte cap) and inlined;
     *   - relative / site-absolute paths -> resolved with resolveLocalImageFile
     *     (NUL/.. rejected, realpath-contained in the site dir, tries
     *     <site>/<rel> then <site>/files/<rel>) and inlined. Absolute
     *     filesystem paths such as /var/www/other-site/x.png are therefore
     *     looked up INSIDE the site dir and normally dropped;
     *   - any other scheme (file:, php:, phar:, ftp:, data:text/..., C:\...)
     *     -> dropped.
     * srcset/sizes are removed (PhpWord ignores them; nothing should fetch
     * them). $remoteFetcher is an optional callable(url, maxBytes) returning
     * the body (used by tests); it defaults to SsrfGuard::safeFileGetContents.
     * Every inlined image (each occurrence) counts against
     * $maxTotalImageBytes (default DOCX_MAX_TOTAL_IMAGE_BYTES); once the
     * budget is spent, remaining images are dropped, and fetches/reads are
     * capped at the remaining budget.
     *
     * @return string XHTML fragment (saveXML, as normalizeHtmlForDocumentExport)
     */
    public static function resolveDocxImageSources($html, $basePath = '/', $siteDirectory = '', $remoteFetcher = null, $maxTotalImageBytes = null)
    {
        $budget = (is_int($maxTotalImageBytes) && $maxTotalImageBytes >= 0)
            ? $maxTotalImageBytes
            : self::DOCX_MAX_TOTAL_IMAGE_BYTES;
        if ((string) $html == '') {
            return '';
        }
        $realSiteDir = '';
        if (is_string($siteDirectory) && $siteDirectory !== '' && is_dir($siteDirectory)) {
            $resolvedDir = realpath($siteDirectory);
            if (is_string($resolvedDir) && $resolvedDir !== '') {
                $realSiteDir = $resolvedDir;
            }
        }
        $normalizedBase = SiteRouteUtils::normalizeBasePath($basePath);
        $html5 = new \Masterminds\HTML5();
        $doc = $html5->loadHTML('<div id="haxcms-docx-wrapper">' . (string) $html . '</div>');
        $images = array();
        foreach ($doc->getElementsByTagName('img') as $img) {
            $images[] = $img;
        }
        $cache = array();
        foreach ($images as $img) {
            $img->removeAttribute('srcset');
            $img->removeAttribute('sizes');
            $src = $img->hasAttribute('src') ? trim((string) $img->getAttribute('src')) : '';
            $dataUri = '';
            if ($budget > 0) {
                if (!array_key_exists($src, $cache)) {
                    $perImageCap = min(SsrfGuard::DEFAULT_MAX_RESPONSE_BYTES, $budget);
                    $cache[$src] = self::resolveDocxImageDataUri($src, $normalizedBase, $realSiteDir, $remoteFetcher, $perImageCap);
                }
                $dataUri = $cache[$src];
            }
            if ($dataUri !== '') {
                // decoded size of this occurrence; drop it if over budget
                $b64 = substr($dataUri, strpos($dataUri, ',') + 1);
                $imageBytes = intdiv(strlen($b64), 4) * 3 - (strlen($b64) - strlen(rtrim($b64, '=')));
                if ($imageBytes > $budget) {
                    $dataUri = '';
                }
                else {
                    $budget -= $imageBytes;
                }
            }
            if ($dataUri === '') {
                if ($img->parentNode) {
                    $img->parentNode->removeChild($img);
                }
                continue;
            }
            $img->setAttribute('src', $dataUri);
        }
        $wrapper = $doc->getElementById('haxcms-docx-wrapper');
        if (!$wrapper) {
            return '';
        }
        $inner = '';
        foreach ($wrapper->childNodes as $child) {
            $inner .= $doc->saveXML($child);
        }
        return $inner;
    }

    /**
     * Security (SEC-SSRF): resolve one <img src> to a validated data: URI, or
     * '' when it must be dropped. See resolveDocxImageSources.
     */
    public static function resolveDocxImageDataUri($src, $normalizedBase, $realSiteDir, $remoteFetcher = null, $maxBytes = null)
    {
        $src = trim((string) $src);
        if ($src === '' || strpos($src, chr(0)) !== false) {
            return '';
        }
        $maxBytes = SsrfGuard::resolveMaxBytes($maxBytes);
        // inline data: URI — only base64 png/jpeg/gif, re-validated
        if (preg_match('#^data:#i', $src)) {
            if (!preg_match('#^data:image/(png|jpe?g|gif);base64,([A-Za-z0-9+/=\s]+)$#i', $src, $m)) {
                return '';
            }
            $bytes = base64_decode(preg_replace('/\s+/', '', $m[2]), true);
            return self::docxImageBytesToDataUri($bytes, $maxBytes);
        }
        // remote http(s) or protocol-relative — through SsrfGuard only
        if (preg_match('#^(https?:)?//#i', $src)) {
            $url = (substr($src, 0, 2) === '//') ? 'https:' . $src : $src;
            try {
                if ($remoteFetcher !== null && is_callable($remoteFetcher)) {
                    $bytes = call_user_func($remoteFetcher, $url, $maxBytes);
                }
                else {
                    $bytes = SsrfGuard::safeFileGetContents($url, $maxBytes);
                }
            }
            catch (Throwable $e) {
                return '';
            }
            return self::docxImageBytesToDataUri($bytes, $maxBytes);
        }
        // any other scheme (file:, php:, phar:, ftp:, javascript:, C:\...)
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $src) || strpos($src, '\\') !== false) {
            return '';
        }
        // site-relative / relative path — must resolve inside the site dir
        if ($realSiteDir === '') {
            return '';
        }
        $path = preg_replace('/[?#].*$/s', '', $src);
        $resolved = self::resolveLocalImageFile($path, $normalizedBase, $realSiteDir);
        if ($resolved === '' && strpos($path, '%') !== false) {
            $resolved = self::resolveLocalImageFile(rawurldecode($path), $normalizedBase, $realSiteDir);
        }
        if ($resolved === '') {
            return '';
        }
        $size = @filesize($resolved);
        if ($size === false || $size <= 0 || $size > $maxBytes) {
            return '';
        }
        return self::docxImageBytesToDataUri(@file_get_contents($resolved), $maxBytes);
    }

    /**
     * Security (SEC-SSRF): bytes -> data:image/(png|jpeg|gif);base64 URI when
     * the bytes really are one of those image types, else ''.
     */
    public static function docxImageBytesToDataUri($bytes, $maxBytes = null)
    {
        if ($maxBytes === null) {
            $maxBytes = SsrfGuard::DEFAULT_MAX_RESPONSE_BYTES;
        }
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > $maxBytes) {
            return '';
        }
        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || !isset($info[2])) {
            return '';
        }
        $types = array(IMAGETYPE_PNG => 'png', IMAGETYPE_JPEG => 'jpeg', IMAGETYPE_GIF => 'gif');
        if (!isset($types[$info[2]])) {
            return '';
        }
        return 'data:image/' . $types[$info[2]] . ';base64,' . base64_encode($bytes);
    }

    /**
     * Security (SEC-SSRF): last line of defence before PhpWord. Replays
     * PhpWord Html::addHtml's own preprocessing (strip CR/LF, protect the four
     * core entities, html_entity_decode, re-escape &) and loads the result
     * with DOMDocument::loadXML exactly as PhpWord does, so the check sees the
     * same tree PhpWord will walk — including any <img> smuggled in as
     * numeric entities (&#60;img ...&#62;) that only PhpWord's decode turns
     * into markup. Every element PhpWord would treat as an image (nodeName
     * "img") must carry only src attributes matching
     * DOCX_SAFE_IMAGE_SRC_PATTERN; otherwise it is removed and the fragment is
     * re-serialised. Returns the (possibly rewritten) HTML, or null when it
     * does not parse.
     */
    public static function enforceDocxImageSources($html)
    {
        $html = (string) $html;
        $pre = str_replace(array("\n", "\r"), '', $html);
        $pre = str_replace(array('&lt;', '&gt;', '&amp;', '&quot;'), array('_lt_', '_gt_', '_amp_', '_quot_'), $pre);
        $pre = html_entity_decode($pre, ENT_QUOTES, 'UTF-8');
        $pre = str_replace('&', '&amp;', $pre);
        $pre = str_replace(array('_lt_', '_gt_', '_amp_', '_quot_'), array('&lt;', '&gt;', '&amp;', '&quot;'), $pre);
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML('<body>' . $pre . '</body>', LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (!$loaded || !$dom->documentElement) {
            return null;
        }
        $unsafe = array();
        foreach ($dom->getElementsByTagName('*') as $el) {
            if ($el->nodeName !== 'img') {
                continue;
            }
            $hasSrc = false;
            $ok = true;
            foreach ($el->attributes as $attr) {
                if ($attr->name !== 'src') {
                    continue;
                }
                $hasSrc = true;
                if (!preg_match(self::DOCX_SAFE_IMAGE_SRC_PATTERN, (string) $attr->value)) {
                    $ok = false;
                }
            }
            if (!$hasSrc || !$ok) {
                $unsafe[] = $el;
            }
        }
        if (count($unsafe) === 0) {
            return $html;
        }
        foreach ($unsafe as $el) {
            if ($el->parentNode) {
                $el->parentNode->removeChild($el);
            }
        }
        $out = '';
        foreach ($dom->documentElement->childNodes as $child) {
            $out .= $dom->saveXML($child);
        }
        return $out;
    }

    public static function htmlToMarkdown($html = '')
    {
        $body = (string) $html;
        try {
            $converter = new \League\HTMLToMarkdown\HtmlConverter(array(
                'strip_tags' => false,
                'header_style' => 'atx',
                'hard_break' => false,
                'bold_style' => '**',
                'italic_style' => '_',
                'list_item_style' => '-',
            ));
            $markdown = $converter->convert($body);
            return $markdown;
        }
        catch (Exception $e) {
            return $body;
        }
    }

    public static function convertItemHtmlToMarkdown($item, $html)
    {
        $title = self::buildItemExportDocumentTitle($item);
        $markdown = self::htmlToMarkdown((string) $html);
        $parts = array();
        $parts[] = '# ' . $title;
        $parts[] = '';
        $parts[] = $markdown;
        return trim(implode("\n", $parts));
    }

    public static function resolveUrlForEpub($attributeValue, $basePath)
    {
        $value = trim((string) $attributeValue);
        if ($value == '') {
            return '';
        }
        if (preg_match('/^(https?:)?\/\//i', $value)) {
            return $value;
        }
        $normalizedBase = SiteRouteUtils::normalizeBasePath($basePath);
        if (substr($value, 0, 1) == '/') {
            return $value;
        }
        return $normalizedBase . $value;
    }

    /** the largest CSV file, and the most rows of one, an export reads */
    const CSV_MAX_BYTES = 5242880;
    const CSV_MAX_ROWS = 5000;

    /**
     * CSV tables in document exports (haxtheweb/issues#3559 S60): lrn-table
     * and csv-render keep their rows in a .csv file and draw them in the
     * browser, so the page's HTML has none for a DOCX, PDF or EPUB to carry.
     * The rows of the site's file, or null when it is not one we may read.
     *
     * Security (SEC-PATH): only a .csv / .tsv / .txt file that resolves inside
     * the site directory is read (resolveLocalImageFile: no "..", no NUL,
     * realpath contained). Nothing is fetched.
     *
     * Mirrors haxcms-nodejs lib/exportCsvTables.js; keep the two in step.
     *
     * @return array<int, array<int, string>>|null
     */
    public static function csvExportRows($source, $basePath, $siteDirectory)
    {
        $realSiteDir = is_string($siteDirectory) && $siteDirectory !== '' ? realpath($siteDirectory) : false;
        if ($realSiteDir === false) {
            return null;
        }
        $value = rawurldecode((string) preg_replace('/[?#].*$/', '', trim((string) $source)));
        $file = self::resolveLocalImageFile($value, SiteRouteUtils::normalizeBasePath($basePath), $realSiteDir);
        if ($file === '') {
            return null;
        }
        $extension = strtolower(pathinfo($file, PATHINFO_EXTENSION));
        if (!in_array($extension, array('csv', 'tsv', 'txt'), true) || filesize($file) > self::CSV_MAX_BYTES) {
            return null;
        }
        $rows = self::parseCsvRows((string) file_get_contents($file), $extension === 'tsv' ? "\t" : ',');
        return count($rows) > 0 ? $rows : null;
    }

    /**
     * Rows of a delimited file, the way csv-render reads one: quoted cells,
     * "" for a quote, and no extra row for the line break at the end.
     *
     * @return array<int, array<int, string>>
     */
    public static function parseCsvRows($text, $delimiter = ',')
    {
        $source = (string) preg_replace('/^\xEF\xBB\xBF/', '', (string) $text);
        $rows = array();
        $row = array();
        $cell = '';
        $quoted = false;
        $length = strlen($source);
        for ($i = 0; $i < $length && count($rows) < self::CSV_MAX_ROWS; $i++) {
            $c = $source[$i];
            if ($quoted) {
                if ($c === '"' && $i + 1 < $length && $source[$i + 1] === '"') {
                    $cell .= '"';
                    $i++;
                }
                else if ($c === '"') {
                    $quoted = false;
                }
                else {
                    $cell .= $c;
                }
            }
            else if ($c === '"') {
                $quoted = true;
            }
            else if ($c === $delimiter) {
                $row[] = $cell;
                $cell = '';
            }
            else if ($c === "\n") {
                $row[] = $cell;
                $rows[] = $row;
                $row = array();
                $cell = '';
            }
            else if ($c !== "\r") {
                $cell .= $c;
            }
        }
        if (count($rows) < self::CSV_MAX_ROWS && ($cell !== '' || count($row) > 0)) {
            $row[] = $cell;
            $rows[] = $row;
        }
        return $rows;
    }

    /**
     * Replace one CSV table element with its rows as a table, or with a link
     * to the file when it is not in the site, so a table is never dropped
     * without a trace. Words placed inside the element stay with it.
     */
    private static function expandCsvElement($doc, $el, $basePath, $siteDirectory)
    {
        $xhtmlNs = 'http://www.w3.org/1999/xhtml';
        $source = $el->getAttribute('csv-file') !== '' ? $el->getAttribute('csv-file') : $el->getAttribute('data-source');
        $parent = $el->parentNode;
        if ($source === '') {
            $parent->removeChild($el);
            return;
        }
        // control characters are not allowed in XML text
        $text = function ($value) {
            $utf8 = mb_convert_encoding((string) $value, 'UTF-8', 'UTF-8');
            return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $utf8);
        };
        $caption = $el->getAttribute('caption') !== '' ? $el->getAttribute('caption') : $el->getAttribute('title');
        $rows = self::csvExportRows($source, $basePath, $siteDirectory);
        if ($rows !== null && $caption !== '') {
            $heading = $doc->createElementNS($xhtmlNs, 'p');
            $strong = $doc->createElementNS($xhtmlNs, 'strong');
            $strong->appendChild($doc->createTextNode($text($caption)));
            $heading->appendChild($strong);
            $parent->insertBefore($heading, $el);
        }
        while ($el->firstChild) {
            $parent->insertBefore($el->firstChild, $el);
        }
        if ($rows === null) {
            $segments = explode('/', $source);
            $link = $doc->createElementNS($xhtmlNs, 'a');
            $link->setAttribute('href', self::resolveUrlForEpub($source, $basePath));
            $link->appendChild($doc->createTextNode('[Table] ' . $text($caption !== '' ? $caption : end($segments))));
            $paragraph = $doc->createElementNS($xhtmlNs, 'p');
            $paragraph->appendChild($link);
            $parent->replaceChild($paragraph, $el);
            return;
        }
        $table = $doc->createElementNS($xhtmlNs, 'table');
        $head = $doc->createElementNS($xhtmlNs, 'thead');
        $body = $doc->createElementNS($xhtmlNs, 'tbody');
        foreach ($rows as $index => $row) {
            $tr = $doc->createElementNS($xhtmlNs, 'tr');
            foreach ($row as $value) {
                $cell = $doc->createElementNS($xhtmlNs, $index === 0 ? 'th' : 'td');
                $cell->appendChild($doc->createTextNode($text($value)));
                $tr->appendChild($cell);
            }
            ($index === 0 ? $head : $body)->appendChild($tr);
        }
        $table->appendChild($head);
        if ($body->firstChild) {
            $table->appendChild($body);
        }
        $parent->replaceChild($table, $el);
    }

    public static function normalizeHtmlForDocumentExport($html = '', $basePath = '/', $items = array(), $mode = 'epub', $siteDirectory = '')
    {
        if ((string) $html == '') {
            return '';
        }
        $html5 = new \Masterminds\HTML5();
        $doc = $html5->loadHTML('<div id="haxcms-export-wrapper">' . (string) $html . '</div>');

        $xpath = new DOMXPath($doc);
        $xpath->registerNamespace('x', 'http://www.w3.org/1999/xhtml');
        $xhtmlNs = 'http://www.w3.org/1999/xhtml';
        $videos = $xpath->query("//x:video-player | //x:a11y-media-player | //x:iframe[contains(@src,'youtube.com') or contains(@src,'youtube-nocookie.com') or contains(@src,'vimeo.com')] | //x:video[@src] | //x:video/x:source[@src]");
        foreach ($videos as $el) {
            $source = $el->hasAttribute('source') ? $el->getAttribute('source') : '';
            $src = $el->hasAttribute('src') ? $el->getAttribute('src') : '';
            $videoUrl = '';
            if ($source != '') {
                $videoUrl = self::resolveUrlForEpub($source, $basePath);
            }
            else if ($src != '') {
                $videoUrl = self::resolveUrlForEpub($src, $basePath);
            }

            if ($videoUrl != '') {
                $videoId = '';
                $parsedUrl = parse_url($videoUrl);
                $hostname = isset($parsedUrl['host']) ? strtolower($parsedUrl['host']) : '';
                if (
                    $hostname == 'www.youtube.com' ||
                    $hostname == 'youtube.com' ||
                    $hostname == 'www.youtube-nocookie.com'
                ) {
                    if (isset($parsedUrl['query'])) {
                        parse_str($parsedUrl['query'], $queryParams);
                        if (isset($queryParams['v']) && $queryParams['v'] != '') {
                            $videoId = $queryParams['v'];
                        }
                    }
                    if ($videoId == '' && isset($parsedUrl['path']) && strpos($parsedUrl['path'], '/embed/') === 0) {
                        $videoId = substr($parsedUrl['path'], 7);
                    }
                    if ($videoId != '') {
                        $videoId = 'https://www.youtube-nocookie.com/embed/' . $videoId;
                    }
                }
                else if ($hostname == 'youtu.be') {
                    $videoId = 'https://www.youtube-nocookie.com/embed/' . ltrim($parsedUrl['path'], '/');
                }
                else {
                    $videoId = $videoUrl;
                }

                if ($videoId != '') {
                    // Accessibility: an embedded frame needs a title (WCAG
                    // 4.1.2); use the video's own title or caption, else a
                    // generic "Video" label. Mirrors haxcms-nodejs.
                    $videoTitle = 'Video';
                    if ($el instanceof DOMElement) {
                        foreach (array('title', 'media-title', 'caption', 'aria-label') as $titleAttr) {
                            $titleValue = $el->getAttribute($titleAttr);
                            if ($titleValue != '') {
                                $videoTitle = $titleValue;
                                break;
                            }
                        }
                    }
                    $embed = $doc->createDocumentFragment();
                    $embed->appendXML(
                        '<div xmlns="' . $xhtmlNs . '" class="responsive-iframe-container"><iframe class="responsive-iframe" title="' . self::escapeHtmlValue($videoTitle) . '" width="100%" height="100%" frameborder="0" src="' . self::escapeHtmlValue($videoId) . '" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share" referrerpolicy="strict-origin-when-cross-origin" allowfullscreen="allowfullscreen"></iframe></div>'
                    );
                    $el->parentNode->replaceChild($embed, $el);
                }
                else {
                    $el->parentNode->removeChild($el);
                }
            }
            else {
                $el->parentNode->removeChild($el);
            }
        }

        $images = $xpath->query("//x:media-image | //x:simple-img | //x:img");
        foreach ($images as $el) {
            $source = $el->hasAttribute('source') ? $el->getAttribute('source') : '';
            $src = $el->hasAttribute('src') ? $el->getAttribute('src') : '';
            $imageUrl = '';
            if ($source != '') {
                $imageUrl = self::resolveUrlForEpub($source, $basePath);
            }
            else if ($src != '') {
                $imageUrl = self::resolveUrlForEpub($src, $basePath);
            }

            if ($imageUrl != '') {
                $alt = $el->hasAttribute('alt') ? $el->getAttribute('alt') : '';
                $img = $doc->createElementNS($xhtmlNs, 'img');
                $img->setAttribute('src', $imageUrl);
                $img->setAttribute('alt', $alt);
                $el->parentNode->replaceChild($img, $el);
            }
            else {
                $el->parentNode->removeChild($el);
            }
        }

        $csvTables = $xpath->query('//x:lrn-table | //x:csv-render');
        foreach ($csvTables as $el) {
            self::expandCsvElement($doc, $el, $basePath, $siteDirectory);
        }

        $tables = $xpath->query("//x:table | //x:tr | //x:td | //x:th");
        foreach ($tables as $el) {
            if ($el->hasAttribute('style')) {
                $el->removeAttribute('style');
            }
        }

        $slugSet = array();
        foreach ($items as $item) {
            if (isset($item->slug) && $item->slug != '') {
                $slugSet[(string) $item->slug] = true;
            }
        }

        $links = $xpath->query("//x:a");
        foreach ($links as $el) {
            if (!$el->hasAttribute('href')) {
                $el->parentNode->removeChild($el);
                continue;
            }
            $href = $el->getAttribute('href');
            $value = trim((string) $href);
            if ($value == '') {
                $el->parentNode->removeChild($el);
                continue;
            }
            if (strtolower($mode) == 'epub') {
                $parsedHref = parse_url($value);
                if (isset($parsedHref['scheme'])) {
                    // absolute external link - keep as-is
                    continue;
                }
                $pathname = isset($parsedHref['path']) ? ltrim($parsedHref['path'], '/') : '';
                $query = isset($parsedHref['query']) ? $parsedHref['query'] : '';
                if ($pathname != '') {
                    if (array_key_exists($pathname, $slugSet)) {
                        $el->setAttribute('href', str_replace('/', '-', $pathname) . '.xhtml');
                    }
                }
                else if ($query != '') {
                    parse_str($query, $queryParams);
                    if (isset($queryParams['q']) && array_key_exists((string) $queryParams['q'], $slugSet)) {
                        $el->setAttribute('href', str_replace('/', '-', (string) $queryParams['q']) . '.xhtml');
                    }
                }
            }
        }

        $wrapper = $doc->getElementById('haxcms-export-wrapper');
        if ($wrapper) {
            $inner = '';
            foreach ($wrapper->childNodes as $child) {
                $inner .= $doc->saveXML($child);
            }
            return $inner;
        }
        return (string) $html;
    }

    public static function buildEpubZipString($bookMeta, $chapters, $css = '')
    {
        $title = isset($bookMeta['title']) ? (string) $bookMeta['title'] : '';
        $author = isset($bookMeta['author']) ? (string) $bookMeta['author'] : 'HAX The Web';
        $publisher = isset($bookMeta['publisher']) ? (string) $bookMeta['publisher'] : 'HAX The Web';
        $description = isset($bookMeta['description']) ? (string) $bookMeta['description'] : '';
        $lang = isset($bookMeta['lang']) ? (string) $bookMeta['lang'] : 'en';
        $date = isset($bookMeta['date']) ? (string) $bookMeta['date'] : CanonicalFormat::isoDate(microtime(true));
        $identifier = isset($bookMeta['identifier']) ? (string) $bookMeta['identifier'] : 'urn:uuid:' . self::generateUUID();
        $coverPath = isset($bookMeta['coverPath']) ? (string) $bookMeta['coverPath'] : '';
        $basePath = isset($bookMeta['basePath']) ? (string) $bookMeta['basePath'] : '/';
        $siteDirectory = isset($bookMeta['siteDirectory']) ? (string) $bookMeta['siteDirectory'] : '';

        $css = $css != '' ? $css : self::defaultEpubCss();

        $tempDir = sys_get_temp_dir();
        if (!is_dir($tempDir) || !is_writable($tempDir)) {
            throw new Exception('EPUB export requires a writable temp directory');
        }
        // Security (SEC-PATH): build the archive in the file tempnam() made
        // (0600, a name nobody else holds). Adding ".epub" to that name would
        // write to a second path nothing reserved, and leave the first behind.
        $tmpEpub = tempnam($tempDir, 'haxcms_epub_');
        if ($tmpEpub === false) {
            throw new Exception('Unable to create EPUB archive');
        }
        $zip = new ZipArchive();
        if ($zip->open($tmpEpub, ZipArchive::OVERWRITE) !== true) {
            @unlink($tmpEpub);
            throw new Exception('Unable to create EPUB archive');
        }

        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->setCompressionIndex(0, ZipArchive::CM_STORE);
        $zip->addFromString('META-INF/container.xml', '<?xml version="1.0" encoding="UTF-8"?><container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container"><rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>');

        $coverId = '';
        $coverMediaType = '';
        $coverItemXml = '';
        if ($coverPath != '') {
            $coverData = self::fetchCoverData($coverPath, $basePath, $siteDirectory);
            if ($coverData != null && $coverData['data'] != '') {
                $ext = strtolower(pathinfo($coverData['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, array('png', 'jpg', 'jpeg', 'gif', 'svg', 'webp'), true)) {
                    $ext = 'jpg';
                }
                $coverName = 'cover.' . $ext;
                $coverId = 'cover-image';
                $coverMediaType = self::extensionToMimeType($ext, 'image/jpeg');
                $zip->addFromString('OEBPS/' . $coverName, $coverData['data']);
                $coverItemXml = '<item id="' . $coverId . '" href="' . $coverName . '" media-type="' . $coverMediaType . '"/>';
            }
        }

        $manifestItems = '';
        $spineItems = '';
        $navItems = '';
        $ncxItems = '';
        foreach ($chapters as $index => $chapter) {
            $chapterTitle = isset($chapter['title']) ? (string) $chapter['title'] : 'Chapter ' . ($index + 1);
            $chapterFilename = isset($chapter['filename']) ? (string) $chapter['filename'] : ('chapter-' . ($index + 1) . '.xhtml');
            $chapterId = 'chapter-' . ($index + 1);
            $chapterContent = isset($chapter['xhtmlContent']) ? (string) $chapter['xhtmlContent'] : '';
            $chapterXhtml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
                '<!DOCTYPE html>' . "\n" .
                '<html xmlns="http://www.w3.org/1999/xhtml" xml:lang="' . $lang . '" lang="' . $lang . '">' . "\n" .
                '<head>' . "\n" .
                '<meta charset="UTF-8" />' . "\n" .
                '<title>' . htmlspecialchars($chapterTitle, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</title>' . "\n" .
                '<link rel="stylesheet" type="text/css" href="styles.css" />' . "\n" .
                '</head>' . "\n" .
                '<body>' . "\n" .
                '<section>' . "\n" .
                '<h1>' . htmlspecialchars($chapterTitle, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</h1>' . "\n" .
                $chapterContent . "\n" .
                '</section>' . "\n" .
                '</body>' . "\n" .
                '</html>';
            $zip->addFromString('OEBPS/' . $chapterFilename, $chapterXhtml);
            $manifestItems .= '<item id="' . $chapterId . '" href="' . $chapterFilename . '" media-type="application/xhtml+xml"/>';
            $spineItems .= '<itemref idref="' . $chapterId . '"/>';
            $navItems .= '<li><a href="' . $chapterFilename . '">' . htmlspecialchars($chapterTitle, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</a></li>';
            $ncxItems .= '<navPoint id="' . $chapterId . '" playOrder="' . ($index + 1) . '"><navLabel><text>' . htmlspecialchars($chapterTitle, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</text></navLabel><content src="' . $chapterFilename . '"/></navPoint>';
        }

        $zip->addFromString('OEBPS/styles.css', $css);
        $manifestItems .= '<item id="styles" href="styles.css" media-type="text/css"/>';
        if ($coverItemXml != '') {
            $manifestItems .= $coverItemXml;
        }
        $coverMeta = $coverItemXml != '' ? '<meta name="cover" content="cover-image"/>' : '';

        $nav = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
            '<!DOCTYPE html>' . "\n" .
            '<html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops" xml:lang="' . $lang . '" lang="' . $lang . '">' . "\n" .
            '<head>' . "\n" .
            '<meta charset="UTF-8" />' . "\n" .
            '<title>' . htmlspecialchars($title, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</title>' . "\n" .
            '<link rel="stylesheet" type="text/css" href="styles.css" />' . "\n" .
            '</head>' . "\n" .
            '<body>' . "\n" .
            '<nav epub:type="toc" id="toc">' . "\n" .
            '<h1>Table of Contents</h1>' . "\n" .
            '<ol>' . "\n" . $navItems . "\n" . '</ol>' . "\n" .
            '</nav>' . "\n" .
            '</body>' . "\n" .
            '</html>';
        $zip->addFromString('OEBPS/nav.xhtml', $nav);
        $ncx = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
            '<ncx xmlns="http://www.daisy.org/z3986/2005/ncx/" version="2005-1">' . "\n" .
            '<head>' . "\n" .
            '<meta name="dtb:uid" content="' . htmlspecialchars($identifier, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '" />' . "\n" .
            '<meta name="dtb:depth" content="1" />' . "\n" .
            '<meta name="dtb:totalPageCount" content="0" />' . "\n" .
            '<meta name="dtb:maxPageNumber" content="0" />' . "\n" .
            '</head>' . "\n" .
            '<docTitle>' . "\n" .
            '<text>' . htmlspecialchars($title, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</text>' . "\n" .
            '</docTitle>' . "\n" .
            '<navMap>' . "\n" . $ncxItems . "\n" . '</navMap>' . "\n" .
            '</ncx>';
        $zip->addFromString('OEBPS/toc.ncx', $ncx);
        $manifestItems .= '<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>';
        $manifestItems .= '<item id="ncx" href="toc.ncx" media-type="application/x-dtbncx+xml"/>';

        $opf = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" .
            '<package version="3.0" xmlns="http://www.idpf.org/2007/opf" unique-identifier="book-id">' . "\n" .
            '<metadata xmlns:dc="http://purl.org/dc/elements/1.1/">' . "\n" .
            '<dc:title>' . htmlspecialchars($title, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</dc:title>' . "\n" .
            '<dc:creator>' . htmlspecialchars($author, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</dc:creator>' . "\n" .
            '<dc:publisher>' . htmlspecialchars($publisher, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</dc:publisher>' . "\n" .
            '<dc:description>' . htmlspecialchars($description, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</dc:description>' . "\n" .
            '<dc:language>' . htmlspecialchars($lang, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</dc:language>' . "\n" .
            '<dc:date>' . htmlspecialchars($date, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</dc:date>' . "\n" .
            '<dc:identifier id="book-id">' . htmlspecialchars($identifier, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8') . '</dc:identifier>' . "\n" .
            $coverMeta . "\n" .
            '</metadata>' . "\n" .
            '<manifest>' . "\n" . $manifestItems . "\n" . '</manifest>' . "\n" .
            '<spine toc="ncx">' . "\n" . $spineItems . "\n" . '</spine>' . "\n" .
            '</package>';
        $zip->addFromString('OEBPS/content.opf', $opf);

        $zip->close();
        $epubData = @file_get_contents($tmpEpub);
        @unlink($tmpEpub);
        if ($epubData === false || $epubData == '') {
            throw new Exception('EPUB export conversion returned empty output');
        }
        return $epubData;
    }

    public static function defaultEpubCss()
    {
        return "body { font-family: serif; line-height: 1.6; margin: 0; padding: 1em; }\n" .
            "h1, h2, h3, h4, h5, h6 { font-family: sans-serif; margin-top: 1.5em; margin-bottom: 0.5em; }\n" .
            "p { margin: 0.5em 0; }\n" .
            "img { max-width: 100%; height: auto; }\n" .
            "table { border-collapse: collapse; width: 100%; }\n" .
            "td, th { border: 1px solid #ccc; padding: 0.5em; }\n" .
            "blockquote { margin: 1em; padding: 0.5em 1em; border-left: 3px solid #ccc; }\n" .
            "pre { background: #f4f4f4; padding: 1em; overflow-x: auto; }\n" .
            ".responsive-iframe-container { position: relative; overflow: hidden; width: 100%; padding-top: 56.25%; }\n" .
            ".responsive-iframe { position: absolute; top: 0; left: 0; bottom: 0; right: 0; width: 100%; height: 100%; }";
    }

    public static function generateUUID()
    {
        // Security (SEC-EXPORT): use a CSPRNG (random_bytes) instead of mt_rand so
        // identifiers are not predictable, matching SiteRouteUtils::generateUUID.
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function fetchCoverData($coverPath, $basePath = '/', $siteDirectory = '')
    {
        $resolvedPath = self::resolveUrlForEpub($coverPath, $basePath);
        if ($resolvedPath == '') {
            return null;
        }
        $data = '';
        $name = basename($resolvedPath);
        if (preg_match('/^(https?:)?\/\//i', $resolvedPath)) {
            // Security (SEC-SSRF): validate the cover URL via SsrfGuard before
            // fetching so a crafted logo cannot SSRF internal services or cloud
            // metadata endpoints. safeFileGetContents disables redirects and
            // rejects private/loopback/link-local/metadata IPs.
            try {
                $data = SsrfGuard::safeFileGetContents($resolvedPath);
            } catch (SsrfGuardException $e) {
                return null;
            }
        }
        else {
            // Security (SEC-PATH): local file reads are constrained to the site
            // directory. Reject null bytes, '..', and absolute filesystem paths;
            // realpath-contain every candidate against the site directory so a
            // crafted logo cannot read arbitrary files (e.g. _config/config.php).
            if (strpos($resolvedPath, chr(0)) !== false || $siteDirectory === '') {
                return null;
            }
            $realSiteDir = realpath($siteDirectory);
            if (!is_string($realSiteDir) || $realSiteDir === '' || !is_dir($realSiteDir)) {
                return null;
            }
            $normalizedBase = SiteRouteUtils::normalizeBasePath($basePath);
            $relative = $resolvedPath;
            if ($normalizedBase != '/' && strpos($relative, $normalizedBase) === 0) {
                $relative = substr($relative, strlen($normalizedBase));
            }
            $relative = ltrim($relative, '/');
            if ($relative === '' || strpos($relative, '..') !== false) {
                return null;
            }
            $candidates = array(
                $realSiteDir . '/' . $relative,
                $realSiteDir . '/files/' . $relative,
            );
            foreach ($candidates as $candidate) {
                $realCandidate = realpath($candidate);
                if ($realCandidate === false || !is_file($realCandidate) || !is_readable($realCandidate)) {
                    continue;
                }
                if (strpos($realCandidate, $realSiteDir . '/') !== 0 && $realCandidate !== $realSiteDir) {
                    continue;
                }
                $data = @file_get_contents($realCandidate);
                if ($data !== false && $data !== '') {
                    break;
                }
            }
        }
        if ($data === false || $data == '') {
            return null;
        }
        return array('data' => $data, 'name' => $name);
    }

    public static function extensionToMimeType($ext, $fallback = 'application/octet-stream')
    {
        $map = array(
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'svg' => 'image/svg+xml',
            'webp' => 'image/webp',
        );
        if (array_key_exists($ext, $map)) {
            return $map[$ext];
        }
        return $fallback;
    }

    public static function getSiteAuthor($site)
    {
        if (
            isset($site) &&
            isset($site->manifest) &&
            isset($site->manifest->metadata) &&
            isset($site->manifest->metadata->author) &&
            isset($site->manifest->metadata->author->name) &&
            $site->manifest->metadata->author->name != ''
        ) {
            return (string) $site->manifest->metadata->author->name;
        }
        return 'HAX The Web';
    }

    public static function getSiteDescription($site)
    {
        if (isset($site) && isset($site->manifest) && isset($site->manifest->description) && $site->manifest->description != '') {
            return (string) $site->manifest->description;
        }
        return '';
    }

    public static function getSiteCover($site, $basePath = '/')
    {
        if (
            isset($site) &&
            isset($site->manifest) &&
            isset($site->manifest->metadata) &&
            isset($site->manifest->metadata->site) &&
            isset($site->manifest->metadata->site->logo) &&
            $site->manifest->metadata->site->logo != ''
        ) {
            return (string) $site->manifest->metadata->site->logo;
        }
        return '';
    }

    public static function getSiteUpdatedDate($site)
    {
        if (
            isset($site) &&
            isset($site->manifest) &&
            isset($site->manifest->metadata) &&
            isset($site->manifest->metadata->site) &&
            isset($site->manifest->metadata->site->updated) &&
            is_numeric($site->manifest->metadata->site->updated)
        ) {
            $unix = intval($site->manifest->metadata->site->updated);
            if ($unix > 0) {
                // toISOString's format, as haxcms-nodejs exports write it
                return CanonicalFormat::isoDate($unix);
            }
        }
        return CanonicalFormat::isoDate(microtime(true));
    }

    public static function buildSiteEpubString($site, $basePath = '/', $ancestor = '', $onPage = null)
    {
        $orderedItems = SiteRouteUtils::getOrderedItems($site);
        $itemsToExport = $orderedItems;

        if (
            $ancestor != '' &&
            isset($site) &&
            isset($site->manifest) &&
            method_exists($site->manifest, 'findBranch')
        ) {
            try {
                $branch = $site->manifest->findBranch($ancestor);
                if (is_array($branch)) {
                    $branchIds = array();
                    foreach ($branch as $branchItem) {
                        if (isset($branchItem->id)) {
                            $branchIds[(string) $branchItem->id] = true;
                        }
                    }
                    $itemsToExport = array_values(array_filter($orderedItems, function ($item) use ($branchIds) {
                        if (!isset($item->id) || !array_key_exists((string) $item->id, $branchIds)) {
                            return false;
                        }
                        return true;
                    }));
                }
            }
            catch (Exception $e) {
            }
        }

        // Exclude unpublished items and children of unpublished parents
        $itemsToExport = array_values(array_filter($itemsToExport, function ($item) use ($site) {
            if (!isset($item->id)) {
                return false;
            }
            $itemCheck = $item;
            while ($itemCheck) {
                if (!SiteRouteUtils::isItemPublished($itemCheck)) {
                    return false;
                }
                if (!isset($itemCheck->parent) || $itemCheck->parent == '') {
                    break;
                }
                $itemCheck = SiteRouteUtils::findItemByIdOrSlug($site, $itemCheck->parent);
                if (!$itemCheck) {
                    break;
                }
            }
            return true;
        }));

        $basePath = SiteRouteUtils::normalizeBasePath($basePath);
        $chapters = array();
        $pageNumber = 0;
        $pageTotal = count($itemsToExport);
        foreach ($itemsToExport as $item) {
            $pageNumber++;
            if (!$item) {
                continue;
            }
            $itemTitle = self::buildItemExportDocumentTitle($item);
            $itemContent = SiteRouteUtils::getItemContent($site, $item);
            $chapterContent = self::normalizeHtmlForDocumentExport($itemContent, $basePath, $itemsToExport, 'epub', SiteRouteUtils::getSiteDirectory($site));
            if ($onPage !== null) {
                call_user_func($onPage, $pageNumber, $pageTotal);
            }
            $chapters[] = array(
                'title' => $itemTitle,
                'content' => '',
                'filename' => (isset($item->slug) && $item->slug != '' ? str_replace('/', '-', (string) $item->slug) : (string) $item->id) . '.xhtml',
                'xhtmlContent' => $chapterContent,
            );
        }

        $siteTitle = self::buildSiteExportDocumentTitle($site);
        $author = self::getSiteAuthor($site);
        $description = self::getSiteDescription($site);
        $lang = SiteRouteUtils::getSiteLanguage($site);
        $date = self::getSiteUpdatedDate($site);
        $cover = self::getSiteCover($site, $basePath);

        $bookMeta = array(
            'title' => $siteTitle,
            'author' => $author,
            'publisher' => 'HAX The Web',
            'description' => $description,
            'lang' => $lang,
            'date' => $date,
            'identifier' => 'urn:uuid:' . self::generateUUID(),
            'coverPath' => $cover,
            'basePath' => $basePath,
            'siteDirectory' => SiteRouteUtils::getSiteDirectory($site),
        );
        return self::buildEpubZipString($bookMeta, $chapters, self::defaultEpubCss());
    }

    public static function buildItemEpubString($site, $item, $basePath = '/')
    {
        $basePath = SiteRouteUtils::normalizeBasePath($basePath);
        $itemTitle = self::buildItemExportDocumentTitle($item);
        $itemContent = SiteRouteUtils::getItemContent($site, $item);
        $chapterContent = self::normalizeHtmlForDocumentExport($itemContent, $basePath, array($item), 'epub', SiteRouteUtils::getSiteDirectory($site));
        $filename = (isset($item->slug) && $item->slug != '' ? str_replace('/', '-', (string) $item->slug) : (string) $item->id) . '.xhtml';
        $chapters = array(
            array(
                'title' => $itemTitle,
                'content' => '',
                'filename' => $filename,
                'xhtmlContent' => $chapterContent,
            ),
        );
        $author = self::getSiteAuthor($site);
        $lang = SiteRouteUtils::getSiteLanguage($site);
        $date = self::getSiteUpdatedDate($site);
        $bookMeta = array(
            'title' => $itemTitle,
            'author' => $author,
            'publisher' => 'HAX The Web',
            'description' => '',
            'lang' => $lang,
            'date' => $date,
            'identifier' => 'urn:uuid:' . self::generateUUID(),
            'coverPath' => self::getSiteCover($site, $basePath),
            'basePath' => $basePath,
            'siteDirectory' => SiteRouteUtils::getSiteDirectory($site),
        );
        return self::buildEpubZipString($bookMeta, $chapters, self::defaultEpubCss());
    }
}
