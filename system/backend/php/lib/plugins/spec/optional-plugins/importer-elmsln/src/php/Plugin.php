<?php
// ELMS:LN importer (PHP). Mirrors src/nodejs/index.js; both return identical results.
// A published ELMS:LN (or HAXcms) site is a site.json (JSON Outline Schema) beside the pages it lists. The site.json
// gives the outline; each page's HTML is read from its location; the files a page lists in metadata.files are handed
// to core by URL. Everything is read through $ctx->fetch(), which reaches only the host the person gave.
class ImporterElmslnPlugin {
  const MAX_PAGES = 500;

  // ASCII lower case, so Node and PHP agree on every title
  private static function lower($s) { return strtolower((string) $s); }
  private static function slugify($s) { return substr(trim(preg_replace('/[^a-z0-9]+/', '-', self::lower($s)), '-'), 0, 80); }
  private static function escapeAttr($s) { return str_replace(['&', '"', '<', '>'], ['&amp;', '&quot;', '&lt;', '&gt;'], (string) $s); }
  private static function isObject($v) { return is_array($v) && ($v === [] ? false : !array_is_list($v)); }
  private static function text($v) {
    if (is_string($v)) { return $v; }
    if (is_int($v)) { return (string) $v; }
    if (is_float($v) && is_finite($v)) { return floor($v) === $v && abs($v) < 1e15 ? (string) (int) $v : (string) $v; }
    return '';
  }
  private static function whole($v, $fallback) {
    if (is_int($v)) { return $v; }
    if (is_float($v) && floor($v) === $v && abs($v) < 1e15) { return (int) $v; }
    if (is_string($v) && preg_match('/^-?\d+$/', trim($v))) { return (int) trim($v); }
    return $fallback;
  }

  /** The site's address without site.json, a trailing slash, a query or a fragment; null when it is not http(s). */
  // --- table repair -------------------------------------------------------------------------------------------------
  // ELMS:LN course tables often mark every cell of a body row as a header (<th>), so the numbers in them read, and
  // look, like headers. repairTables keeps the first cell of a row as its row header and makes the rest of a row's
  // header cells data cells (<td>), for rows that already have a data cell; a row of header cells only is a header row
  // and stays. In <thead>, a header cell marked scope="row" is a column header (scope="col"). Rows holding a nested
  // table are left as they are. Mirrors repairTables in src/nodejs/index.js.
  const NAME_END = " \t\n\r\f/>";

  private static function tagAt($lower, $k) {
    $n = strlen($lower);
    $i = $k + 1;
    $close = $i < $n && $lower[$i] === '/';
    if ($close) { $i++; }
    $j = $i;
    // a letter, then letters, digits or "-" (custom elements like lrnsys-button)
    while ($j < $n && (($lower[$j] >= 'a' && $lower[$j] <= 'z') || ($j > $i && (($lower[$j] >= '0' && $lower[$j] <= '9') || $lower[$j] === '-')))) { $j++; }
    if ($j === $i || ($j < $n && strpos(self::NAME_END, $lower[$j]) === false)) { return null; }
    $end = strpos($lower, '>', $j);
    if ($end === false) { return null; }
    return ['close' => $close, 'name' => substr($lower, $i, $j - $i), 'end' => $end + 1];
  }

  private static function withScope($tag, $scope) {
    $l = self::lower($tag);
    $at = strpos($l, ' scope=');
    $out = $tag;
    if ($at !== false) {
      $v = $at + 7;
      if ($v < strlen($tag) && ($tag[$v] === '"' || $tag[$v] === "'")) {
        $q = strpos($tag, $tag[$v], $v + 1);
        if ($q === false) { return $tag; }
        $stop = $q + 1;
      } else {
        $stop = $v;
        while ($stop < strlen($tag) && strpos(self::NAME_END, $tag[$stop]) === false) { $stop++; }
      }
      $out = substr($tag, 0, $at) . substr($tag, $stop);
    }
    if ($scope === '') { return $out; }
    return substr($out, 0, 3) . ' scope="' . $scope . '"' . substr($out, 3);
  }

  private static function repairRow($row, $inHead) {
    $l = self::lower($row);
    $hasTd = false;
    for ($k = strpos($l, '<'); $k !== false; $k = strpos($l, '<', $k + 1)) {
      $t = self::tagAt($l, $k);
      if ($t && !$t['close'] && $t['name'] === 'td') { $hasTd = true; break; }
    }
    if (!$hasTd && !$inHead) { return $row; }
    $out = '';
    $from = 0;
    $cell = 0;
    $demoting = false;
    for ($k = strpos($l, '<'); $k !== false; $k = strpos($l, '<', $k + 1)) {
      $t = self::tagAt($l, $k);
      if (!$t || ($t['name'] !== 'th' && $t['name'] !== 'td')) { continue; }
      if ($t['close']) {
        if ($t['name'] === 'th' && $demoting) {
          $out .= substr($row, $from, $k - $from) . '</td>';
          $from = $t['end'];
          $demoting = false;
        }
        continue;
      }
      $tag = substr($row, $k, $t['end'] - $k);
      if ($t['name'] === 'th' && $hasTd && $cell > 0) {
        $out .= substr($row, $from, $k - $from) . '<td' . substr(self::withScope($tag, ''), 3);
        $from = $t['end'];
        $demoting = true;
      } elseif ($t['name'] === 'th' && $inHead && strpos(self::lower($tag), ' scope="row"') !== false) {
        $out .= substr($row, $from, $k - $from) . self::withScope($tag, 'col');
        $from = $t['end'];
      }
      $cell++;
    }
    return $out . substr($row, $from);
  }

  public static function repairTables($html) {
    $src = (string) $html;
    $l = self::lower($src);
    if (strpos($l, '<table') === false) { return $src; }
    $out = '';
    $from = 0;
    $k = strpos($l, '<tr', 0);
    while ($k !== false) {
      $t = self::tagAt($l, $k);
      if (!$t || $t['close'] || $t['name'] !== 'tr') { $k = strpos($l, '<tr', $k + 3); continue; }
      $end = strpos($l, '</tr>', $t['end']);
      if ($end === false) { break; }
      $stop = $end + 5;
      $nested = strpos(substr($l, $t['end'], $end - $t['end']), '<table') !== false;
      if (!$nested) {
        $before = substr($l, 0, $k);
        $open = strrpos($before, '<thead');
        $shut = strrpos($before, '</thead>');
        $inHead = ($open === false ? -1 : $open) > ($shut === false ? -1 : $shut);
        $out .= substr($src, $from, $k - $from) . self::repairRow(substr($src, $k, $stop - $k), $inHead);
        $from = $stop;
      }
      $k = strpos($l, '<tr', $nested ? $t['end'] : $stop);
    }
    return $out . substr($src, $from);
  }

  // --- file links ---------------------------------------------------------------------------------------------------
  // ELMS:LN shows an attached file as <span class="file">, a PDF-icon <img class="file-icon"> and a lrnsys-button
  // labelled with the file name. repairFileLinks makes each such span one <worksheet-download> (link, file-size,
  // title from the file name, label "File"). A span holding anything else is left as it was. Mirrors
  // repairFileLinks in src/nodejs/index.js.
  private static function attrOf($tag, $name) {
    $l = self::lower($tag);
    $from = 0;
    while (true) {
      $at = strpos($l, $name . '=', $from);
      if ($at === false) { return null; }
      $from = $at + 1;
      if ($at === 0 || strpos(self::NAME_END, $l[$at - 1]) === false) { continue; }
      $v = $at + strlen($name) + 1;
      if ($v < strlen($tag) && ($tag[$v] === '"' || $tag[$v] === "'")) {
        $q = strpos($tag, $tag[$v], $v + 1);
        return $q === false ? null : substr($tag, $v + 1, $q - $v - 1);
      }
      $stop = $v;
      while ($stop < strlen($tag) && strpos(self::NAME_END, $tag[$stop]) === false) { $stop++; }
      return substr($tag, $v, $stop - $v);
    }
  }

  private static function quoteAttr($s) { return str_replace('"', '&quot;', (string) $s); }

  private static function fileTitle($label) {
    $name = trim((string) $label);
    $slash = strrpos($name, '/');
    if ($slash !== false) { $name = substr($name, $slash + 1); }
    $dot = strrpos($name, '.');
    if ($dot !== false && $dot > 0 && strlen($name) - $dot <= 6) { $name = substr($name, 0, $dot); }
    $out = '';
    $space = false;
    $chars = preg_split('//u', $name, -1, PREG_SPLIT_NO_EMPTY);
    foreach ($chars as $c) {
      $blank = $c === '_' || $c === '-' || $c === ' ' || $c === "\t" || $c === "\n";
      if ($blank) { $space = $out !== ''; continue; }
      if ($space) { $out .= ' '; $space = false; }
      $out .= $c;
    }
    return $out;
  }

  private static function fileSize($type) {
    $l = self::lower($type === null ? '' : $type);
    $at = strpos($l, 'length=');
    if ($at === false) { return ''; }
    $i = $at + 7;
    $digits = '';
    while ($i < strlen($l) && $l[$i] >= '0' && $l[$i] <= '9') { $digits .= $l[$i]; $i++; }
    return ltrim($digits, '0');
  }

  private static function fileLink($inner) {
    $l = self::lower($inner);
    $n = strlen($l);
    $k = 0;
    $skip = function () use (&$k, $l, $n) { while ($k < $n && strpos(" \t\n\r\f", $l[$k]) !== false) { $k++; } };
    $skip();
    $t = ($k < $n && $l[$k] === '<') ? self::tagAt($l, $k) : null;
    if ($t && !$t['close'] && $t['name'] === 'img') {
      $cls = self::attrOf(substr($inner, $k, $t['end'] - $k), 'class');
      if ($cls === null || strpos(' ' . self::lower($cls) . ' ', ' file-icon ') === false) { return null; }
      $k = $t['end'];
      $skip();
      $t = ($k < $n && $l[$k] === '<') ? self::tagAt($l, $k) : null;
    }
    if (!$t || $t['close'] || substr($l, $k + 1, 13) !== 'lrnsys-button') { return null; }
    $open = substr($inner, $k, $t['end'] - $k);
    $shut = strpos($l, '</lrnsys-button>', $t['end']);
    if ($shut === false || trim(substr($l, $t['end'], $shut - $t['end'])) !== '') { return null; }
    $k = $shut + 16;
    $skip();
    if ($k !== $n) { return null; }
    $href = self::attrOf($open, 'href');
    if ($href === null || trim($href) === '') { return null; }
    $label = self::attrOf($open, 'label');
    $title = self::fileTitle($label !== null ? $label : $href);
    $size = self::fileSize(self::attrOf($open, 'type'));
    return '<worksheet-download title="' . self::quoteAttr($title) . '" label="File"' . ($size !== '' ? ' file-size="' . $size . '"' : '') . ' link="' . self::quoteAttr(trim($href)) . '"></worksheet-download>';
  }

  public static function repairFileLinks($html) {
    $src = (string) $html;
    $l = self::lower($src);
    if (strpos($l, 'lrnsys-button') === false) { return $src; }
    $out = '';
    $from = 0;
    $k = strpos($l, '<span', 0);
    while ($k !== false) {
      $t = self::tagAt($l, $k);
      if ($t && !$t['close'] && $t['name'] === 'span') {
        $cls = self::attrOf(substr($src, $k, $t['end'] - $k), 'class');
        $end = strpos($l, '</span>', $t['end']);
        if ($cls !== null && trim(self::lower($cls)) === 'file' && $end !== false) {
          $swap = self::fileLink(substr($src, $t['end'], $end - $t['end']));
          if ($swap !== null) {
            $out .= substr($src, $from, $k - $from) . $swap;
            $from = $end + 7;
            $k = strpos($l, '<span', $from);
            continue;
          }
        }
      }
      $k = strpos($l, '<span', $k + 5);
    }
    return $out . substr($src, $from);
  }

  public static function siteBase($url) {
    $u = preg_replace('/[?#].*$/s', '', trim((string) $url));
    if (!preg_match('~^https?://[^/?#\s]+~i', $u)) { return null; }
    $u = preg_replace('~/site\.json$~i', '', $u);
    return rtrim($u, '/');
  }

  /** A relative path inside the site, or null: no scheme, no "..", no empty or dot segment. */
  private static function sitePath($p) {
    $s = ltrim(str_replace('\\', '/', (string) $p), '/');
    if ($s === '' || preg_match('/^[a-z][a-z0-9+.-]*:/i', $s)) { return null; }
    $parts = explode('/', $s);
    foreach ($parts as $x) { if ($x === '' || $x === '.' || $x === '..') { return null; } }
    return implode('/', $parts);
  }

  private static function fetchJson($ctx, $url) {
    $r = $ctx->fetch($url, ['headers' => ['Accept' => 'application/json']]);
    if (!is_array($r) || ($r['status'] ?? 500) >= 400) { return null; }
    if (array_key_exists('json', $r) && $r['json'] !== null) { return $r['json']; }
    $d = json_decode((string) ($r['body'] ?? ''), true);
    return $d;
  }

  private static function fetchText($ctx, $url) {
    try {
      $r = $ctx->fetch($url);
      if (!is_array($r) || ($r['status'] ?? 500) >= 400) { return null; }
      return (string) ($r['body'] ?? '');
    } catch (\Throwable $e) { return null; }
  }

  /** The site's site.json, read and checked: [base, json, siteName] or [error]. */
  private static function readSite($ctx, $input) {
    $base = self::siteBase($input['url'] ?? '');
    if ($base === null) { return ['error' => 'the address of an ELMS:LN or HAXcms site is required (https://...)']; }
    try { $json = self::fetchJson($ctx, $base . '/site.json'); } catch (\Throwable $e) { $json = null; }
    if (!self::isObject($json)) { return ['error' => 'no site.json could be read at ' . $base . '/site.json']; }
    if (!isset($json['items']) || !is_array($json['items']) || !array_is_list($json['items'])) { return ['error' => $base . '/site.json lists no pages (no items)']; }
    $meta = (self::isObject($json['metadata'] ?? null) && self::isObject($json['metadata']['site'] ?? null)) ? $json['metadata']['site'] : [];
    $parts = explode('/', $base);
    $siteName = self::text($meta['name'] ?? null);
    if ($siteName === '') { $siteName = end($parts); }
    return ['base' => $base, 'json' => $json, 'siteName' => $siteName];
  }

  private static function sources($json) {
    return array_values(array_filter($json['items'], [self::class, 'isObject']));
  }

  /** The addresses a page had on the old site, the one visitors used most first, without the one it keeps: core redirects them (haxtheweb/issues/3580). */
  private static function oldAddresses($list, $slug) {
    $out = [];
    foreach ($list as $a) { $a = trim((string) $a, '/'); if ($a !== '' && $a !== $slug && !in_array($a, $out, true)) { $out[] = $a; } }
    return $out;
  }

  /** The pages of the site.json, as items: ids item-N, parents mapped, slugs made safe and unique, in its own order. */
  private static function outlineItems($json) {
    $sources = array_slice(self::sources($json), 0, self::MAX_PAGES);
    $ids = [];
    foreach ($sources as $i => $s) { $id = self::text($s['id'] ?? null); if ($id !== '' && !isset($ids[$id])) { $ids[$id] = 'item-' . ($i + 1); } }
    $used = [];
    $items = [];
    foreach ($sources as $i => $s) {
      $title = trim(self::text($s['title'] ?? null));
      if ($title === '') { $title = 'Page'; }
      $given = trim(self::lower(self::text($s['slug'] ?? null)), '/');
      $slug = (preg_match('~^[a-z0-9][a-z0-9/_-]*$~', $given) && strpos($given, '//') === false) ? $given : self::slugify($title);
      if ($slug === '') { $slug = 'page'; }
      $base = $slug;
      for ($n = 2; isset($used[$slug]); $n++) { $slug = $base . '-' . $n; }
      $used[$slug] = true;
      $parentId = self::text($s['parent'] ?? null);
      $parent = ($parentId !== '' && isset($ids[$parentId]) && $ids[$parentId] !== 'item-' . ($i + 1)) ? $ids[$parentId] : null;
      $metadata = self::isObject($s['metadata'] ?? null) ? $s['metadata'] : [];
      // core lists a page's files again from what it brings into the new site
      unset($metadata['files'], $metadata['sourceType'], $metadata['elmsln']);
      $metadata['sourceType'] = 'elmsln';
      $metadata['elmsln'] = ['id' => self::text($s['id'] ?? null), 'location' => self::text($s['location'] ?? null)];
      $item = ['id' => 'item-' . ($i + 1), 'title' => $title, 'slug' => $slug, 'parent' => $parent, 'order' => self::whole($s['order'] ?? null, $i), 'indent' => self::whole($s['indent'] ?? null, 0), 'content' => '<p></p>', 'metadata' => $metadata];
      $description = self::text($s['description'] ?? null);
      if ($description !== '') { $item['description'] = $description; }
      $old = self::oldAddresses([self::text($s['slug'] ?? null)], $slug);
      if ($old) { $item['oldAddresses'] = $old; }
      $items[] = $item;
    }
    return $items;
  }

  /** Where a page's HTML is: its location under the site's address (a /<site name>/ prefix is dropped), or null. */
  private static function pageUrl($base, $siteName, $location) {
    $loc = (string) $location;
    if ($siteName !== '' && strpos($loc, '/' . $siteName . '/') === 0) { $loc = substr($loc, strlen($siteName) + 2); }
    $p = self::sitePath($loc);
    return $p === null ? null : $base . '/' . $p;
  }

  /** The files the pages list (metadata.files[].url), each once, in page order: [[path, url]]. */
  private static function listedFiles($base, $json) {
    $out = [];
    $seen = [];
    foreach (array_slice(self::sources($json), 0, self::MAX_PAGES) as $s) {
      $meta = self::isObject($s['metadata'] ?? null) ? $s['metadata'] : [];
      $files = (isset($meta['files']) && is_array($meta['files']) && array_is_list($meta['files'])) ? $meta['files'] : [];
      foreach ($files as $f) {
        $p = self::isObject($f) ? self::sitePath(self::text($f['url'] ?? null)) : null;
        if ($p === null || isset($seen[$p])) { continue; }
        $seen[$p] = true;
        $out[] = ['path' => $p, 'url' => $base . '/' . $p];
      }
    }
    return $out;
  }

  private static function importSite($ctx, $input) {
    $site = self::readSite($ctx, $input);
    if (isset($site['error'])) { return $site; }
    $base = $site['base']; $json = $site['json']; $siteName = $site['siteName'];
    $items = self::outlineItems($json);
    if (!$items) { return ['error' => $base . '/site.json lists no pages']; }
    $unreachable = 0;
    foreach ($items as $k => $it) {
      $url = self::pageUrl($base, $siteName, $it['metadata']['elmsln']['location']);
      $html = $url === null ? null : self::fetchText($ctx, $url);
      if ($html === null) {
        $unreachable++;
        // a page that could not be read keeps a link to where it was, so nothing is lost silently
        if ($url !== null) { $items[$k]['content'] = '<p>This page could not be read from <a href="' . self::escapeAttr($url) . '">' . self::escapeAttr($url) . '</a>.</p>'; }
      } elseif (trim($html) !== '') { $items[$k]['content'] = self::repairFileLinks(self::repairTables(trim($html))); }
    }
    $files = self::listedFiles($base, $json);
    $title = trim(self::text($json['title'] ?? null));
    $out = ['title' => $title !== '' ? $title : $siteName, 'items' => $items, 'files' => $files];
    $siteInfo = [];
    $description = trim(self::text($json['description'] ?? null));
    if ($description !== '') { $siteInfo['description'] = $description; }
    $license = trim(self::text($json['license'] ?? null));
    if ($license !== '') { $siteInfo['license'] = $license; }
    if ($siteInfo) { $out['site'] = $siteInfo; }
    if (count(self::sources($json)) > self::MAX_PAGES) { $out['truncated'] = true; }
    $out['stats'] = ['pages' => count($items), 'media' => count($files), 'unreachable' => $unreachable];
    return $out;
  }

  /** The imported pages' outline, titles only: [[title, children?]], in the order convert lists them. */
  private static function outlineOf($items) {
    $titles = []; $kids = []; $roots = [];
    foreach ($items as $it) {
      $titles[$it['id']] = $it['title'];
      if ($it['parent'] !== null && $it['parent'] !== $it['id'] && isset($titles[$it['parent']])) { $kids[$it['parent']][] = $it['id']; }
      else { $roots[] = $it['id']; }
    }
    $build = function ($id) use (&$build, $kids, $titles) {
      $node = ['title' => $titles[$id]];
      if (!empty($kids[$id])) { $node['children'] = array_map($build, $kids[$id]); }
      return $node;
    };
    return array_map($build, $roots);
  }

  private static function inspectSite($ctx, $input) {
    $site = self::readSite($ctx, $input);
    if (isset($site['error'])) { return $site; }
    $base = $site['base']; $json = $site['json']; $siteName = $site['siteName'];
    $items = self::outlineItems($json);
    if (!$items) { return ['error' => $base . '/site.json lists no pages']; }
    $title = trim(self::text($json['title'] ?? null));
    $result = ['title' => $title !== '' ? $title : $siteName, 'kinds' => ['pages' => count($items), 'files' => count(self::listedFiles($base, $json))], 'outline' => self::outlineOf($items)];
    if (count(self::sources($json)) > self::MAX_PAGES) { $result['warnings'] = ['only the first ' . self::MAX_PAGES . ' pages are imported']; }
    return $result;
  }

  /**
   * Implements contract import.platform, operation convert (dispatch: chosen).
   *
   * Reads a published ELMS:LN or HAXcms site from its address: the outline from its site.json (titles, slugs,
   * order, nesting and page metadata kept), each page's HTML from its location, and the files pages list handed to
   * core by URL. A page that cannot be read keeps a link to where it was and is counted in stats.unreachable.
   *
   * @param object $ctx    Platform context (spec/13); $ctx->fetch() reaches only the host of input.url.
   * @param array  $input  [url] of the site (its address, or its site.json).
   * @return array  [title, items, files, site?, truncated?, stats] or [error].
   */
  public function importPlatformConvert($ctx, $input) {
    try { return self::importSite($ctx, $input ?: []); } catch (\Throwable $e) { return ['error' => $e->getMessage()]; }
  }

  /**
   * Implements contract import.platform, operation inspect.
   *
   * Reads only the site's site.json and counts what convert would bring over (pages, the files they list), with the
   * outline of page titles; no page is fetched, so a screen can show it at once before importing.
   *
   * @param object $ctx    Platform context (spec/13), as for convert.
   * @param array  $input  The same input as convert.
   * @return array  [title, kinds => [pages, files], outline => [[title, children?]], warnings?] or [error].
   */
  public function importPlatformInspect($ctx, $input) {
    try { return self::inspectSite($ctx, $input ?: []); } catch (\Throwable $e) { return ['error' => $e->getMessage()]; }
  }
}
