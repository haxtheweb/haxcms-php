<?php
// WordPress export importer (PHP). Mirrors src/nodejs/index.js: same scanner, same rules, identical results.
// Reads a WXR file (WordPress eXtended RSS, Tools > Export) as data: no document type, no entities beyond XML's own and
// numbers, so nothing in a file can make it read or fetch anything else. Comments and authors are never kept.
class ImporterWordpressPlugin {
  const MAX_PAGES = 2000;
  const KINDS = ['pages', 'posts'];
  const FILE_TYPES = '/\.(jpg|jpeg|png|gif|webp|mp4|m4v|webm|mov|mp3|m4a|ogg|wav|pdf|csv|ppt|pptx|xls|xlsx|doc|docx|rtf|txt|vtt)$/Di';
  const IMAGE = '/\.(jpg|jpeg|png|gif|webp)$/Di';
  // what WordPress keeps beside pages and posts, and its own bookkeeping: read for what they say, never pages themselves
  const INTERNAL = ['attachment', 'nav_menu_item', 'wp_block', 'revision', 'customize_changeset', 'custom_css', 'oembed_cache', 'user_request', 'wp_template', 'wp_template_part', 'wp_global_styles', 'wp_navigation', 'wp_font_family', 'wp_font_face'];
  const STATUSES = ['publish', 'draft', 'pending', 'future', 'private'];
  const TAG_NAME = '/^(\/?)([A-Za-z][A-Za-z0-9-]*)/';

  // ---- HTML clean-up by scanning, not by regex replacement (twin of the helpers in src/nodejs/index.js) ----
  // the ">" closing the tag that opens at $lt (quoted attribute values may hold ">"); -1 when it never closes, -2
  // when another "<" comes first (then the first one is text)
  private static function tagEnd($s, $lt) {
    $q = '';
    $n = strlen($s);
    for ($i = $lt + 1; $i < $n; $i++) {
      $c = $s[$i];
      if ($q !== '') { if ($c === $q) { $q = ''; } } elseif ($c === '"' || $c === "'") { $q = $c; } elseif ($c === '>') { return $i; } elseif ($c === '<') { return -2; }
    }
    return -1;
  }
  // a tag's source (between < and >) without on* event handler attributes
  private static function withoutHandlers($raw) {
    if (!preg_match('/^(\/?)([A-Za-z][A-Za-z0-9-]*)/', $raw, $m)) { return $raw; }
    $out = $m[0];
    $n = strlen($raw);
    $i = strlen($m[0]);
    $space = function ($c) { return $c === ' ' || $c === "\t" || $c === "\n" || $c === "\r" || $c === "\f" || $c === "\v"; };
    while ($i < $n) {
      $j = $i;
      while ($j < $n && ($space($raw[$j]) || $raw[$j] === '/')) { $j++; }
      if ($j >= $n) { $out .= substr($raw, $i); break; }
      $k = $j;
      while ($k < $n && !$space($raw[$k]) && $raw[$k] !== '/' && $raw[$k] !== '=') { $k++; }
      $name = substr($raw, $j, $k - $j);
      $e = $k;
      $w = $k;
      while ($w < $n && $space($raw[$w])) { $w++; }
      if ($w < $n && $raw[$w] === '=') {
        $w++;
        while ($w < $n && $space($raw[$w])) { $w++; }
        $q = $w < $n ? $raw[$w] : '';
        if ($q === '"' || $q === "'") { $close = strpos($raw, $q, $w + 1); $e = $close === false ? $n : $close + 1; }
        else { $e = $w; while ($e < $n && !$space($raw[$e])) { $e++; } }
      }
      if (strtolower(substr($name, 0, 2)) !== 'on') { $out .= substr($raw, $i, $e - $i); }
      $i = $e > $i ? $e : $i + 1;
    }
    return $out;
  }
  // drops each element in $blocks with its content, each tag in $tags (opening or closing), every on* attribute,
  // and comments when $comments is true; an unterminated tag, or a block never closed, drops the rest
  private static function cleanHtml($html, array $blocks, array $tags, $comments) {
    $s = (string) ($html ?? '');
    $lower = strtolower($s);
    $n = strlen($s);
    $out = '';
    $i = 0;
    while ($i < $n) {
      $lt = strpos($s, '<', $i);
      if ($lt === false) { $out .= substr($s, $i); break; }
      $out .= substr($s, $i, $lt - $i);
      if (substr($s, $lt, 4) === '<!--') {
        $end = strpos($s, '-->', $lt + 4);
        $next = $end === false ? $n : $end + 3;
        if (!$comments) { $out .= substr($s, $lt, $next - $lt); }
        $i = $next;
        continue;
      }
      if (!preg_match('/^(\/?)([A-Za-z][A-Za-z0-9-]*)/', substr($s, $lt + 1, 64), $m)) { $out .= '&lt;'; $i = $lt + 1; continue; }
      $gt = self::tagEnd($s, $lt);
      if ($gt === -2) { $out .= '&lt;'; $i = $lt + 1; continue; }
      if ($gt < 0) { break; }
      $name = strtolower($m[2]);
      if ($m[1] === '' && in_array($name, $blocks, true)) {
        $close = strpos($lower, '</' . $name, $gt + 1);
        if ($close === false) { break; }
        $closeGt = strpos($s, '>', $close);
        $i = $closeGt === false ? $n : $closeGt + 1;
        continue;
      }
      if (in_array($name, $blocks, true) || in_array($name, $tags, true)) { $i = $gt + 1; continue; }
      $raw = substr($s, $lt + 1, $gt - $lt - 1);
      $out .= '<' . ($m[1] !== '' ? $raw : self::withoutHandlers($raw)) . '>';
      $i = $gt + 1;
    }
    return $out;
  }

  // plain text of a fragment: everything from a "<" to the next ">" is left out by scanning (an unclosed "<" drops the
  // rest), so no tag can be left behind; entities are decoded afterwards
  private static function untag($s) {
    $out = '';
    $i = 0;
    $n = strlen($s);
    while ($i < $n) {
      $lt = strpos($s, '<', $i);
      if ($lt === false) { $out .= substr($s, $i); break; }
      $out .= substr($s, $i, $lt - $i);
      $gt = strpos($s, '>', $lt + 1);
      if ($gt === false) { break; }
      $i = $gt + 1;
    }
    return $out;
  }
  const NAMED = ['amp' => '&', 'lt' => '<', 'gt' => '>', 'quot' => '"', 'apos' => "'", 'nbsp' => "\u{a0}", 'hellip' => "\u{2026}", 'ndash' => "\u{2013}", 'mdash' => "\u{2014}", 'lsquo' => "\u{2018}", 'rsquo' => "\u{2019}", 'ldquo' => "\u{201c}", 'rdquo' => "\u{201d}", 'copy' => "\u{a9}", 'reg' => "\u{ae}", 'trade' => "\u{2122}", 'eacute' => "\u{e9}"];
  // a pattern whose \s is the space index.js's \s is: any space Unicode has, the no-break one with them
  private static function re($body, $flags = '') { return '/(*UCP)' . $body . '/u' . $flags; }
  private static function trim($s) { return (string) preg_replace(self::re('^[\s\x{FEFF}]+|[\s\x{FEFF}]+$', 'D'), '', (string) $s); }
  private static function lower($s) { return mb_strtolower((string) $s, 'UTF-8'); }
  /** Entities as text, one pass: the names above and numbers; anything else stays as written. */
  private static function decode($s) {
    return preg_replace_callback('/&(?:#([0-9]{1,7})|#[xX]([0-9a-fA-F]{1,6})|([a-zA-Z]{2,8}));/', function ($m) {
      if (($m[3] ?? '') !== '') { return self::NAMED[$m[3]] ?? $m[0]; }
      $n = $m[1] !== '' ? (int) $m[1] : hexdec($m[2]);
      return $n < 9 || $n > 0x10ffff || ($n >= 0xd800 && $n <= 0xdfff) ? $m[0] : mb_chr($n, 'UTF-8');
    }, (string) ($s ?? ''));
  }
  private static function plain($s) { return self::trim(preg_replace(self::re('[\s\x{FEFF}]+'), ' ', self::decode(self::untag((string) ($s ?? ''))))); }
  private static function escAttr($v) { return str_replace(['&', '<', '>', '"'], ['&amp;', '&lt;', '&gt;', '&quot;'], (string) $v); }
  private static function escText($v) { return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], (string) $v); }
  private static function intOf($v) { $t = self::trim($v); return preg_match('/^-?[0-9]{1,15}$/D', $t) ? (int) $t : 0; }
  private static function bump(&$map, $key, $n = 1) { $map[$key] = ($map[$key] ?? 0) + $n; }
  // percent-decoding that leaves what is not valid UTF-8 as it was
  private static function unescapePath($p) {
    if (preg_match('/%(?![0-9A-Fa-f]{2})/', $p)) { return $p; }
    $d = rawurldecode($p);
    return preg_match('//u', $d) === 1 ? $d : $p;
  }
  /** The last part of a page's address: as HAXCMS::cleanTitle, without outer dashes; "" when nothing is left of it. */
  private static function slugify($s) { return substr(trim(preg_replace('/[^a-z0-9_]+/', '-', self::lower($s)), '-'), 0, 80); }

  // ---- the export file ----

  private static function node($name, $attrs) { $n = new \stdClass(); $n->name = $name; $n->attrs = $attrs; $n->text = ''; $n->kids = []; return $n; }
  /**
   * The XML as a tree of name, attrs (as written), text and kids. CDATA is text, entities are decoded outside it.
   * Elements named in $skip are counted and left out with all they hold. Returns [root, skipped, complete]: complete is
   * false when the file ends before its elements do (an export WordPress ran out of time writing), and what was whole by
   * then is kept.
   */
  private static function parseXml($xml, array $skip) {
    $root = self::node('', '');
    $stack = [$root];
    $skipped = [];
    $quiet = 0; // how deep inside a skipped element
    $i = 0;
    $len = strlen($xml);
    $complete = true;
    while ($i < $len) {
      $lt = strpos($xml, '<', $i);
      if ($lt === false) { if (!$quiet) { $stack[count($stack) - 1]->text .= self::decode(substr($xml, $i)); } break; }
      if ($lt > $i && !$quiet) { $stack[count($stack) - 1]->text .= self::decode(substr($xml, $i, $lt - $i)); }
      if (substr_compare($xml, '<![CDATA[', $lt, 9) === 0) {
        $end = strpos($xml, ']]>', $lt + 9);
        if ($end === false) { $complete = false; break; }
        if (!$quiet) { $stack[count($stack) - 1]->text .= substr($xml, $lt + 9, $end - $lt - 9); }
        $i = $end + 3;
        continue;
      }
      $closes = substr($xml, $lt, 4) === '<!--' ? '-->' : (substr($xml, $lt, 2) === '<?' ? '?>' : '');
      if ($closes !== '') {
        $end = strpos($xml, $closes, min($len, $lt + 2));
        if ($end === false) { $complete = false; break; }
        $i = $end + strlen($closes);
        continue;
      }
      if (substr($xml, $lt, 2) === '<!') { return [null, $skipped, false]; } // a document type: no export has one
      $gt = self::tagEnd($xml, $lt);
      if ($gt < 0) { $complete = false; break; }
      $inner = substr($xml, $lt + 1, $gt - $lt - 1);
      $i = $gt + 1;
      if ($inner !== '' && $inner[0] === '/') {
        $name = self::trim(substr($inner, 1));
        $at = count($stack) - 1;
        while ($at > 0 && $stack[$at]->name !== $name) { $at--; }
        if ($at > 0) { while (count($stack) > $at) { array_pop($stack); if ($quiet) { $quiet--; } } }
        continue;
      }
      if (!preg_match('/^([A-Za-z_][A-Za-z0-9_:.-]*)([\s\S]*)$/D', $inner, $m)) { continue; }
      $alone = substr($m[2], -1) === '/';
      $node = self::node($m[1], $m[2]);
      if (!$quiet && in_array($node->name, $skip, true)) { self::bump($skipped, $node->name); if (!$alone) { $stack[] = $node; $quiet = 1; } continue; }
      if (!$quiet) { $stack[count($stack) - 1]->kids[] = $node; }
      if (!$alone) { $stack[] = $node; if ($quiet) { $quiet++; } }
    }
    if (count($stack) > 1) { $complete = false; }
    // an item the file ends inside of is not whole: it goes
    if (!$complete) {
      foreach ($stack as $n => $open) {
        if ($open->name === 'item') { $stack[$n - 1]->kids = array_values(array_filter($stack[$n - 1]->kids, function ($k) use ($open) { return $k !== $open; })); }
      }
    }
    return [$root, $skipped, $complete];
  }
  private static function kid($node, $name) { foreach ($node->kids as $k) { if ($k->name === $name) { return $k; } } return null; }
  private static function said($node, $name) { $k = self::kid($node, $name); return $k ? self::trim($k->text) : ''; }
  private static function attr($attrs, $name) {
    if (!preg_match(self::re('(?:^|\s)' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')', 'i'), $attrs, $m, PREG_UNMATCHED_AS_NULL)) { return ''; }
    return self::decode($m[1] !== null ? $m[1] : $m[2]);
  }
  /** Seconds since 1970 of "2024-05-01 10:20:30", null for WordPress's "0000-00-00 00:00:00" and anything else. */
  private static function parseDate($s) {
    if (!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2}) ([0-9]{2}):([0-9]{2}):([0-9]{2})$/D', self::trim($s), $m)) { return null; }
    list(, $y, $mo, $d, $h, $mi, $sec) = array_map('intval', $m);
    if ($y < 1970 || $mo < 1 || $mo > 12 || $d < 1 || $d > 31 || $h > 23 || $mi > 59 || $sec > 59) { return null; }
    return gmmktime($h, $mi, $sec, $mo, $d, $y);
  }
  /** One <item> as this importer uses it. */
  private static function readItem($node) {
    $meta = [];
    $terms = [];
    foreach ($node->kids as $k) {
      if ($k->name === 'wp:postmeta') { $key = self::said($k, 'wp:meta_key'); if (substr($key, 0, 1) === '_') { $meta[$key][] = self::said($k, 'wp:meta_value'); } }
      if ($k->name === 'category') { $terms[] = ['domain' => self::attr($k->attrs, 'domain'), 'slug' => self::attr($k->attrs, 'nicename'), 'name' => self::plain($k->text)]; }
    }
    $content = self::kid($node, 'content:encoded');
    return [
      'id' => self::intOf(self::said($node, 'wp:post_id')), 'type' => self::said($node, 'wp:post_type'), 'status' => self::said($node, 'wp:status'), 'title' => self::plain(self::said($node, 'title')),
      'link' => self::said($node, 'link'), 'name' => self::unescapePath(self::said($node, 'wp:post_name')), 'parent' => self::intOf(self::said($node, 'wp:post_parent')), 'order' => self::intOf(self::said($node, 'wp:menu_order')),
      'content' => str_replace(["\r\n", "\r"], "\n", $content ? $content->text : ''), 'locked' => self::said($node, 'wp:post_password') !== '',
      'created' => self::parseDate(self::said($node, 'wp:post_date_gmt')) ?? self::parseDate(self::said($node, 'wp:post_date')), 'updated' => self::parseDate(self::said($node, 'wp:post_modified_gmt')) ?? self::parseDate(self::said($node, 'wp:post_modified')),
      'url' => self::said($node, 'wp:attachment_url'), 'meta' => $meta, 'terms' => $terms, 'path' => null, 'query' => '',
    ];
  }
  private static function metaOf($item, $key) { return $item['meta'][$key][0] ?? ''; }

  // ---- addresses ----

  /** An address in parts, scheme, host, path, query and hash, on $base when it starts with one slash; else null. */
  private static function urlParts($value, $base) {
    $v = self::trim($value);
    if (substr($v, 0, 1) === '/' && substr($v, 1, 1) !== '/') { $v = $base ? "{$base['scheme']}://{$base['host']}$v" : ''; }
    if (!preg_match('/^(?:(https?):)?\/\/([^\/?#]*)([^?#]*)(?:\?([^#]*))?(?:#(.*))?$/Dis', $v, $m) || $m[2] === '') { return null; }
    return ['scheme' => strtolower($m[1] !== '' ? $m[1] : 'https'), 'host' => self::lower($m[2]), 'path' => $m[3], 'query' => $m[4] ?? '', 'hash' => $m[5] ?? ''];
  }
  private static function bareHost($h) { return preg_replace('/^www\./', '', $h); }
  // one image under any of its addresses: scheme, www and query do not tell two apart
  private static function fileKey($u) { return self::bareHost($u['host']) . self::unescapePath($u['path']); }
  /** Where a page of the old site was, as a path from the site's own root; null for another site. */
  private static function sitePath($u, $base) {
    if (!$u || !$base || self::bareHost($u['host']) !== self::bareHost($base['host'])) { return null; }
    $path = trim(self::unescapePath($u['path']), '/');
    $folder = trim(self::unescapePath($base['path']), '/');
    if ($folder === '') { return $path; }
    if ($path === $folder) { return ''; }
    return strpos($path, "$folder/") === 0 ? trim(substr($path, strlen($folder)), '/') : null;
  }
  private static function queryId($query) { return preg_match('/(?:^|&)(?:p|page_id|attachment_id)=([0-9]{1,15})(?:&|$)/D', $query, $m) ? (int) $m[1] : 0; }
  /**
   * The new site's file for an address, or null when it is no file of the old site. WordPress makes several sizes of an
   * image (cat-300x200.jpg); the one its library lists is used in place of any of them.
   */
  private static function fileFor($value, $st) {
    $u = self::urlParts($value, $st->base);
    if (!$u) { return null; }
    // WordPress.com's image proxy: i0.wp.com/<host>/<path>
    if (preg_match('/^i[0-9]\.wp\.com$/D', $u['host']) && preg_match('/^\/([^\/]+)(\/.*)$/D', $u['path'], $p)) { $u = array_merge($u, ['host' => self::lower($p[1]), 'path' => $p[2], 'query' => '']); }
    if (!preg_match(self::FILE_TYPES, $u['path'], $m)) { return null; }
    $whole = preg_replace('/-[0-9]{1,5}x[0-9]{1,5}$/D', '', substr($u['path'], 0, -strlen($m[0])));
    $known = '';
    foreach ([$u['path'], $whole . $m[0], "$whole-scaled{$m[0]}"] as $p) { if ($known === '') { $known = $st->library[self::fileKey(['host' => $u['host'], 'path' => $p])] ?? ''; } }
    if ($known === '' && (!$st->base || self::bareHost($u['host']) !== self::bareHost($st->base['host'])) && !preg_match('/(?:^|\.)files\.wordpress\.com$/D', $u['host'])) { return null; }
    $url = $known !== '' ? $known : "{$u['scheme']}://{$u['host']}{$u['path']}";
    if (!isset($st->files[$url])) {
      $at = self::urlParts($url, null)['path'];
      // uploads/2024/05/cat.jpg: the folders by year and month stay, so two images of one name stay two
      $up = strrpos($at, '/uploads/');
      $kept = $up !== false ? substr($at, $up + 9) : (preg_match('/\/([0-9]{4}\/[0-9]{2}\/[^\/]+)$/D', $at, $dated) ? $dated[1] : substr($at, strrpos($at, '/') + 1));
      $parts = [];
      foreach (explode('/', self::unescapePath($kept)) as $x) { $x = preg_replace('/^[.-]+/', '', preg_replace('/[^A-Za-z0-9._-]+/', '-', $x)); if ($x !== '') { $parts[] = $x; } }
      $path = 'files/' . implode('/', $parts);
      $dot = strrpos($path, '.');
      for ($i = 2, $p = $path; isset($st->paths[$path]); $i++) { $path = substr($p, 0, $dot) . "-$i" . substr($p, $dot); }
      $st->paths[$path] = true;
      $st->files[$url] = $path;
    }
    return $st->files[$url];
  }
  /** An address that WordPress would turn into a player: YouTube or Vimeo, else null. */
  private static function videoOf($value) {
    $v = self::trim($value);
    if (preg_match(self::re('^(?:https?:)?\/\/(?:www\.|m\.)?(?:youtube(?:-nocookie)?\.com\/(?:watch\?(?:[^#\s]*&)?v=|embed\/|shorts\/|v\/)|youtu\.be\/)([A-Za-z0-9_-]{6,20})', 'i'), $v, $m)) { return "https://www.youtube.com/watch?v={$m[1]}"; }
    return preg_match('/^(?:https?:)?\/\/(?:www\.|player\.)?vimeo\.com\/(?:video\/)?([0-9]{5,12})/i', $v, $m) ? "https://vimeo.com/{$m[1]}" : null;
  }
  /** What WordPress embeds from an address on its own: a player for a video, a link for anything else. */
  private static function embed($value) {
    $v = self::trim(self::decode($value));
    $video = self::videoOf($v);
    if ($video) { return "\n\n<video-player source=\"" . self::escAttr($video) . "\"></video-player>\n\n"; }
    return preg_match('/^https?:\/\//i', $v) ? "\n\n<p><a href=\"" . self::escAttr($v) . '">' . self::escText($v) . "</a></p>\n\n" : '';
  }

  // ---- content: blocks and shortcodes to HTML ----

  /**
   * The editor's block comments taken out. What a block holds is HTML already; one that holds nothing (a list of latest
   * posts, a search box) is drawn by WordPress when the page is read, so it is left out and counted. A synced pattern
   * stands for its own content, which is in the export too.
   */
  private static function withoutBlocks($html, $st, $depth) {
    $out = '';
    $i = 0;
    $len = strlen($html);
    while ($i < $len) {
      $at = strpos($html, '<!--', $i);
      if ($at === false) { $out .= substr($html, $i); break; }
      $out .= substr($html, $i, $at - $i);
      $end = strpos($html, '-->', min($len, $at + 4));
      if ($end === false) { break; }
      $i = $end + 3;
      if (!preg_match('/^wp:([a-z][a-z0-9_-]*(?:\/[a-z][a-z0-9_-]*)?)([\s\S]*)$/D', self::trim(substr($html, $at + 4, $end - $at - 4)), $m) || substr($m[2], -1) !== '/') { continue; }
      // a social icon is a link to a profile
      if ($m[1] === 'social-link' && preg_match('/"url"\s*:\s*"(https?:[^"\\\\]+)"/', $m[2], $profile)) {
        $service = preg_match('/"service"\s*:\s*"([a-z0-9-]+)"/', $m[2], $s) ? $s[1] : $profile[1];
        $out .= '<li><a href="' . self::escAttr($profile[1]) . '">' . self::escText($service) . '</a></li>';
        continue;
      }
      $pattern = $m[1] === 'block' && preg_match('/"ref"\s*:\s*([0-9]{1,15})/', $m[2], $ref) ? ($st->patterns[(int) $ref[1]] ?? null) : null;
      if ($pattern !== null && $depth < 4) { $out .= self::withoutBlocks($pattern, $st, $depth + 1); } else { self::bump($st->unmapped, "block:{$m[1]}"); }
    }
    return $out;
  }

  const KNOWN = ['caption', 'wp_caption', 'gallery', 'embed', 'video', 'audio', 'youtube', 'vimeo', 'playlist'];
  // the first word of a shortcode's arguments: [youtube dQw4w9WgXcQ], [audio https://.../talk.mp3]
  private static function firstWord($args) { return preg_replace('/^["\'=]+|["\']+$/D', '', preg_split(self::re('\s+'), self::trim(self::decode($args)))[0]); }
  private static function named($args, array $names) {
    foreach ($names as $n) {
      $v = self::attr($args, $n);
      if ($v !== '') { return $v; }
      if (preg_match(self::re('(?:^|\s)' . $n . '=([^\s"\'\]]+)', 'i'), $args, $bare)) { return self::decode($bare[1]); }
    }
    return '';
  }
  /** Where code samples are, [[from, to]]: a shortcode shown in one is text. */
  private static function codeRanges($html) {
    $lower = strtolower($html);
    $out = [];
    preg_match_all('/<(pre|code)\b/i', $html, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    foreach ($all as $m) { $end = strpos($lower, '</' . strtolower($m[1][0]), $m[0][1]); $out[] = [$m[0][1], $end === false ? strlen($html) : $end]; }
    return $out;
  }
  /**
   * Shortcodes to HTML. WordPress prints a [word] it has no shortcode for, and so does this: only its own, one with
   * attributes, one that is closed, and one whose name could be no word (contact-form-7) are taken for shortcodes. One
   * with no equivalent is removed, what it wraps is kept, and it is counted.
   */
  private static function withoutShortcodes($html, $post, $st) {
    $code = self::codeRanges($html);
    $tokens = [];
    $r = 0;
    preg_match_all(self::re('\[(\[?)(\/?)([A-Za-z][A-Za-z0-9_-]*)((?:[\s\/][^\[\]]*)?)\](\]?)'), $html, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
    foreach ($all as $m) {
      $at = $m[0][1];
      while ($r < count($code) && $code[$r][1] <= $at) { $r++; }
      if ($r < count($code) && $at >= $code[$r][0]) { continue; }
      $tokens[] = ['at' => $at, 'end' => $at + strlen($m[0][0]), 'shown' => $m[1][0] === '[' && $m[5][0] === ']', 'raw' => $m[0][0], 'lead' => $m[1][0], 'tail' => $m[5][0], 'close' => $m[2][0] === '/', 'name' => $m[3][0], 'key' => strtolower($m[3][0]), 'args' => $m[4][0]];
    }
    $closers = [];
    foreach ($tokens as $i => $t) { if ($t['close'] && !$t['shown']) { $closers[$t['key']] = $i; } }
    $out = '';
    $last = 0;
    foreach ($tokens as $i => $t) {
      if ($t['at'] < $last) { continue; }
      $out .= substr($html, $last, $t['at'] - $last);
      $last = $t['end'];
      if ($t['shown']) { $out .= substr($t['raw'], 1, -1); continue; }
      if (!in_array($t['key'], self::KNOWN, true) && !preg_match(self::re('(?:^|\s)[A-Za-z0-9_-]+='), $t['args']) && !isset($closers[$t['key']]) && !preg_match('/[_-]/', $t['name'])) { $out .= $t['raw']; continue; }
      // a bracket beside it is text, as in [[gallery]
      $out .= $t['lead'];
      if ($t['close']) { $out .= $t['tail']; continue; }
      $inner = null;
      if (($closers[$t['key']] ?? -1) > $i && in_array($t['key'], ['caption', 'wp_caption', 'embed'], true)) {
        for ($n = $i + 1; !($tokens[$n]['close'] && !$tokens[$n]['shown'] && $tokens[$n]['key'] === $t['key']); $n++);
        $inner = substr($html, $t['end'], $tokens[$n]['at'] - $t['end']);
        $last = $tokens[$n]['end'];
      }
      if ($t['key'] === 'caption' || $t['key'] === 'wp_caption') {
        $pic = preg_match(self::re('<a\b[^<>]*>\s*<img\b[^<>]*>\s*<\/a>|<img\b[^<>]*>', 'i'), (string) $inner, $p, PREG_OFFSET_CAPTURE) ? $p[0] : null;
        $words = self::named($t['args'], ['caption']);
        if ($words === '' && $pic) { $words = self::trim(substr($inner, $pic[1] + strlen($pic[0]))); }
        $out .= $pic ? "\n\n<figure>{$pic[0]}<figcaption>$words</figcaption></figure>\n\n" : (string) $inner;
      } elseif ($t['key'] === 'gallery') {
        $ids = array_values(array_filter(array_map([self::class, 'intOf'], explode(',', self::named($t['args'], ['ids', 'include']))), function ($x) { return $x > 0; }));
        $pictures = $ids ? array_filter(array_map(function ($id) use ($st) { return $st->attachments[$id] ?? null; }, $ids)) : ($st->attached[$post['id']] ?? []);
        foreach ($pictures as $a) { if (preg_match(self::IMAGE, $a['url'])) { $out .= "\n\n<img src=\"" . self::escAttr($a['url']) . '" alt="' . self::escAttr(self::metaOf($a, '_wp_attachment_image_alt')) . "\">\n\n"; } }
      } elseif ($t['key'] === 'embed') {
        $out .= self::embed($inner !== null ? $inner : self::named($t['args'], ['src']));
      } elseif ($t['key'] === 'youtube' || $t['key'] === 'vimeo') {
        $id = self::named($t['args'], ['id', 'v', 'url']);
        if ($id === '') { $id = self::firstWord($t['args']); }
        $out .= self::embed(preg_match('/^[A-Za-z0-9_-]+$/D', $id) ? ($t['key'] === 'youtube' ? "https://youtu.be/$id" : "https://vimeo.com/$id") : $id);
      } elseif ($t['key'] === 'video' || $t['key'] === 'audio') {
        $src = self::named($t['args'], $t['key'] === 'video' ? ['src', 'mp4', 'm4v', 'webm', 'ogv'] : ['src', 'mp3', 'm4a', 'ogg', 'wav']);
        if ($src === '' && preg_match('/^https?:\/\//i', self::firstWord($t['args']))) { $src = self::firstWord($t['args']); }
        $video = self::videoOf($src);
        if ($src !== '') { $out .= "\n\n<{$t['key']}-player source=\"" . self::escAttr($video ?: $src) . "\"></{$t['key']}-player>\n\n"; }
      } else { self::bump($st->unmapped, "shortcode:{$t['key']}"); }
      $out .= $t['tail'];
    }
    return $out . substr($html, $last);
  }

  // wrappers that only carry a theme's layout: what they hold stands on its own
  const WRAPPERS = ['div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'center', 'font'];
  const DROPPED = ['class', 'style', 'srcset', 'sizes', 'loading', 'decoding', 'fetchpriority', 'align'];
  /** A tag without what belongs to the old theme: classes and styles (a code sample keeps the one naming its language), data-*. */
  private static function withoutTheme($raw) {
    preg_match(self::TAG_NAME, $raw, $m);
    $name = strtolower($m[2]);
    $drop = ($name === 'pre' || $name === 'code') && preg_match('/\blang(?:uage)?-/i', self::attr($raw, 'class')) ? array_diff(self::DROPPED, ['class']) : self::DROPPED;
    return preg_replace_callback(self::re('\s+([A-Za-z_:][A-Za-z0-9_:.-]*)(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?'), function ($a) use ($drop) { return in_array(strtolower($a[1]), $drop, true) || preg_match('/^data-/i', $a[1]) ? '' : $a[0]; }, $raw);
  }
  /** Every tag of $html through $fn($raw, $name, $closing), which answers what stands in its place. */
  private static function eachTag($html, callable $fn) {
    $out = '';
    $i = 0;
    $len = strlen($html);
    while ($i < $len) {
      $lt = strpos($html, '<', $i);
      if ($lt === false) { $out .= substr($html, $i); break; }
      $gt = preg_match(self::TAG_NAME, substr($html, $lt + 1, 64), $m) ? self::tagEnd($html, $lt) : -1;
      if ($gt < 0) { $out .= substr($html, $i, $lt + 1 - $i); $i = $lt + 1; continue; }
      $out .= substr($html, $i, $lt - $i) . $fn(substr($html, $lt + 1, $gt - $lt - 1), strtolower($m[2]), $m[1] === '/');
      $i = $gt + 1;
    }
    return $out;
  }

  const BLOCK = ['address', 'blockquote', 'dd', 'details', 'dl', 'dt', 'fieldset', 'figure', 'figcaption', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'iframe', 'li', 'ol', 'p', 'pre', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'ul', 'summary', 'caption', 'colgroup', 'col', 'media-image', 'video-player', 'audio-player', 'video', 'audio', 'script', 'style'];
  private static function onlyQuotes(array $open) { return !array_diff($open, ['blockquote']); }
  /**
   * Paragraphs for text that has none, as WordPress makes them when it shows a page: a blank line starts a new one, and
   * a single line break is kept when $breaks is true (the classic editor). Only text outside any block, or straight in a
   * quote, is wrapped; a line that is only a video's address becomes its player.
   */
  private static function paragraphs($html, $breaks) {
    $out = '';
    $run = '';
    $open = [];
    $loose = function () use (&$open) { return self::onlyQuotes($open); };
    $flush = function () use (&$out, &$run, $loose, $breaks) {
      if ($loose()) {
        foreach (preg_split(self::re('\n[ \t]*\n\s*'), $run) as $part) {
          $p = self::trim($part);
          // nothing a reader would see: spaces, and empty tags a block drew its background with
          if (self::plain($p) === '' && !preg_match('/<(?:img|input|svg|button|[a-z]+-)/i', $p)) { continue; }
          if (preg_match(self::re('^https?:\/\/[^\s<]+$', 'Di'), $p) && self::videoOf(self::decode($p))) { $out .= self::trim(self::embed($p)) . "\n"; continue; }
          $out .= '<p>' . ($breaks ? preg_replace(self::re('(<br\s*\/?>)?[ \t]*\n', 'i'), "<br>\n", $p) : $p) . "</p>\n";
        }
      } else { $out .= $run; }
      $run = '';
    };
    $i = 0;
    $len = strlen($html);
    while ($i < $len) {
      $lt = strpos($html, '<', $i);
      if ($lt === false) { $run .= substr($html, $i); break; }
      $run .= substr($html, $i, $lt - $i);
      $gt = preg_match(self::TAG_NAME, substr($html, $lt + 1, 64), $m) ? self::tagEnd($html, $lt) : -1;
      if ($gt < 0) { $run .= '<'; $i = $lt + 1; continue; }
      $name = strtolower($m[2]);
      $tag = substr($html, $lt, $gt + 1 - $lt);
      $i = $gt + 1;
      if (!in_array($name, self::BLOCK, true)) { $run .= $tag; continue; }
      $flush();
      if ($m[1] !== '') { $at = array_keys($open, $name, true); if ($at) { $open = array_slice($open, 0, end($at)); } } elseif ($name !== 'hr' && $name !== 'col' && substr($tag, -2) !== '/>') { $open[] = $name; }
      $out .= $tag;
      if ($loose()) { $out .= "\n"; }
    }
    $flush();
    return self::trim(preg_replace('/\n{2,}/', "\n", $out));
  }

  /** Images become media-image, links go to the new pages, and files join the list core fetches. */
  private static function relink($html, $st) {
    // an image that links to its own file, or to WordPress's page about it, is the image, opened larger; media-image does
    // that itself
    $html = preg_replace_callback(self::re('<a\b[^>]*\shref=(?:"([^"]*)"|\'([^\']*)\')[^>]*>\s*(<img\b[^>]*>)\s*<\/a>', 'i'), function ($m) use ($st) {
      $u = self::urlParts(self::decode($m[1] ?? $m[2]), $st->base);
      $path = self::sitePath($u, $st->base);
      return $u && (preg_match(self::IMAGE, $u['path']) || ($path !== null && (isset($st->imagePages[$path]) || isset($st->attachments[self::queryId($u['query'])])))) ? $m[3] : $m[0];
    }, $html, -1, $count, PREG_UNMATCHED_AS_NULL);
    $image = function ($tag, $caption) use ($st) {
      $src = self::attr(substr($tag, 4), 'src');
      if ($src === '') { return ''; }
      $file = self::fileFor($src, $st);
      if ($file) { $st->links['files']++; }
      return '<media-image source="' . self::escAttr($file ?: $src) . '" alt="' . self::escAttr(self::attr(substr($tag, 4), 'alt')) . '"' . ($caption !== '' ? ' caption="' . self::escAttr($caption) . '"' : '') . '></media-image>';
    };
    $html = preg_replace_callback(self::re('<figure\b[^>]*>\s*(<img\b[^>]*>)\s*(?:<figcaption\b[^>]*>([\s\S]*?)<\/figcaption>\s*)?<\/figure>', 'i'), function ($m) use ($image) { return $image($m[1], self::plain($m[2] ?? '')); }, $html);
    $html = preg_replace_callback('/<img\b[^>]*>/i', function ($m) use ($image) { return $image($m[0], ''); }, $html);
    $html = preg_replace_callback('/<iframe\b[^>]*>(?:[\s\S]*?<\/iframe>)?/i', function ($m) { $video = self::videoOf(self::attr(substr($m[0], 7), 'src')); return $video ? '<video-player source="' . self::escAttr($video) . '"></video-player>' : $m[0]; }, $html);
    $html = preg_replace_callback(self::re('<(audio|video)\b([^>]*)>([\s\S]*?)<\/\1\s*>', 'i'), function ($m) {
      $from = self::attr($m[2], 'src');
      if ($from === '' && preg_match('/<source\b([^>]*)>/i', $m[3], $s)) { $from = self::attr($s[1], 'src'); }
      $kind = strtolower($m[1]);
      return $from === '' ? '' : "<$kind-player source=\"" . self::escAttr($from) . "\"></$kind-player>";
    }, $html);
    // a gallery is its images, one after the other, and a player needs no figure around it
    $media = '(?:<(?:media-image|video-player|audio-player)\b[^>]*><\/(?:media-image|video-player|audio-player)>\s*)';
    $html = preg_replace(self::re("<li\\b[^>]*>\\s*($media)<\\/li>", 'i'), "\n$1\n", $html);
    $html = preg_replace(self::re("<ul\\b[^>]*>\\s*($media+)<\\/ul>", 'i'), "\n$1\n", $html);
    $html = preg_replace_callback(self::re("<figure\\b[^>]*>\\s*($media+)(?:<figcaption\\b[^>]*>([\\s\\S]*?)<\\/figcaption>\\s*)?<\\/figure>", 'i'), function ($m) {
      $words = $m[2] ?? '';
      return "\n\n" . self::trim($m[1]) . "\n\n" . ($words !== '' && self::plain($words) !== '' ? '<p>' . self::trim($words) . "</p>\n\n" : '');
    }, $html);
    return self::eachTag($html, function ($raw, $name, $closing) use ($st) {
      if ($closing) { return "<$raw>"; }
      $media = $name === 'video-player' || $name === 'audio-player';
      $key = $name === 'a' ? 'href' : ($media ? 'source' : '');
      if ($key === '') { return "<$raw>"; }
      $value = self::attr($raw, $key);
      $next = $value === '' || $value[0] === '#' ? null : ($media ? self::fileFor($value, $st) : self::addressFor($value, $st));
      if ($next === null) { return "<$raw>"; }
      if ($media) { $st->links['files']++; }
      return '<' . preg_replace_callback(self::re('(\s' . $key . '\s*=\s*)(?:"[^"]*"|\'[^\']*\')', 'i'), function () use ($key, $next) { return " $key=\"" . self::escAttr($next) . '"'; }, $raw, 1) . '>';
    });
  }
  /** Where a link should go now: a page's slug, a file, the old site's full address, or null to leave it. */
  private static function addressFor($value, $st) {
    $u = self::urlParts($value, $st->base);
    if (!$u) { return null; }
    $path = self::sitePath($u, $st->base);
    $id = $path === null ? 0 : self::queryId($u['query']);
    $slug = $path === null ? null : ($id ? ($st->slugById[$id] ?? null) : ($st->slugByPath[self::lower($path)] ?? null));
    if ($slug !== null) { $st->links['pages']++; return $slug . ($u['hash'] !== '' ? "#{$u['hash']}" : ''); }
    $file = self::fileFor($value, $st);
    if ($file) { $st->links['files']++; return $file; }
    if ($path === null) { return null; }
    $st->links['oldSite']++;
    $v = self::trim($value);
    return substr($v, 0, 1) === '/' && substr($v, 1, 1) !== '/' ? "{$st->base['scheme']}://{$st->base['host']}$v" : null;
  }

  /** A page's or post's content for the new site. */
  private static function render($post, $st) {
    $blocks = strpos($post['content'], '<!-- wp:') !== false;
    $html = self::withoutBlocks($post['content'], $st, 0);
    $html = preg_replace_callback(self::re('<figure\b[^<>]*\bwp-block-embed\b[^<>]*>\s*<div\b[^<>]*>\s*(https?:\/\/[^\s<]+)\s*<\/div>\s*(?:<figcaption\b[^<>]*>([\s\S]*?)<\/figcaption>\s*)?<\/figure>', 'i'), function ($m) { $words = $m[2] ?? ''; return self::embed($m[1]) . ($words !== '' && self::plain($words) !== '' ? "<p>$words</p>\n\n" : ''); }, $html);
    // a file block's second link says "Download" for the same file
    $html = preg_replace('/<a\b[^<>]*\bwp-block-file__button\b[^<>]*>[^<]*<\/a>/i', '', $html);
    $html = self::withoutShortcodes($html, $post, $st);
    $html = self::cleanHtml($html, ['script', 'style', 'noscript', 'template'], ['html', 'head', 'body', 'meta', 'title', 'link', 'base'], true);
    $html = self::eachTag($html, function ($raw, $name, $closing) { return in_array($name, self::WRAPPERS, true) ? "\n\n" : ($closing ? "<$raw>" : '<' . self::withoutTheme($raw) . '>'); });
    $html = self::paragraphs(self::relink($html, $st), !$blocks);
    // an image on a line of its own needs no paragraph around it
    $html = preg_replace(self::re('<p>\s*((?:<media-image\b[^>]*><\/media-image>\s*)+)<\/p>'), '$1', $html);
    $html = self::trim(preg_replace(self::re('<p>(?:\s|&nbsp;)*<\/p>\n?'), '', $html));
    return $html === '' ? '<p></p>' : $html;
  }

  // ---- the new site ----

  private static function sorted($map) { ksort($map, SORT_STRING); return $map; }

  /** The export's channels as one: site, items, skipped and complete, or error. */
  private static function readExports(array &$texts) {
    $site = null;
    $items = [];
    $seen = [];
    $skipped = [];
    $complete = true;
    // each part, and each item of it, is let go once read, so a large export is not held twice over
    foreach (array_keys($texts) as $part) {
      $xml = $texts[$part];
      $texts[$part] = '';
      if (strpos($xml, '<wp:wxr_version>') === false) { continue; }
      list($root, $left, $whole) = self::parseXml($xml, ['wp:comment', 'wp:author']);
      $xml = '';
      $channel = $root ? self::kid(self::kid($root, 'rss') ?: $root, 'channel') : null;
      if (!$channel) { continue; }
      if (!$whole) { $complete = false; }
      if (!empty($left['wp:comment'])) { self::bump($skipped, 'comments', $left['wp:comment']); }
      if (!$site) { $site = ['title' => self::plain(self::said($channel, 'title')), 'description' => self::plain(self::said($channel, 'description')), 'url' => self::said($channel, 'wp:base_blog_url') ?: self::said($channel, 'link')]; }
      foreach (array_keys($channel->kids) as $n) {
        $k = $channel->kids[$n];
        unset($channel->kids[$n]);
        if ($k->name !== 'item') { continue; }
        $item = self::readItem($k);
        // a large export comes in parts, and a menu or an image can be in several
        if ($item['id'] && isset($seen[$item['id']])) { continue; }
        if ($item['id']) { $seen[$item['id']] = true; }
        $items[] = $item;
      }
    }
    return $site ? ['site' => $site, 'items' => $items, 'skipped' => $skipped, 'complete' => $complete] : ['error' => 'the file is not a WordPress export (Tools > Export in WordPress makes one)'];
  }

  /** The order a menu gives pages, [page id => place], from the menu that names the most pages. */
  private static function menuOrder($items, $pages) {
    $menus = [];
    foreach ($items as $it) {
      if ($it['type'] !== 'nav_menu_item' || $it['status'] !== 'publish' || self::metaOf($it, '_menu_item_object') !== 'page') { continue; }
      $id = self::intOf(self::metaOf($it, '_menu_item_object_id'));
      if (!isset($pages[$id])) { continue; }
      $key = '';
      foreach ($it['terms'] as $t) { if ($t['domain'] === 'nav_menu') { $key = $t['slug']; break; } }
      $menus[$key][] = ['id' => $id, 'order' => $it['order']];
    }
    $best = [];
    foreach (self::sorted($menus) as $menu) { if (count($menu) > count($best)) { $best = $menu; } }
    usort($best, function ($a, $b) { return $a['order'] <=> $b['order'] ?: $a['id'] <=> $b['id']; });
    $place = [];
    foreach ($best as $i => $x) { if (!isset($place[$x['id']])) { $place[$x['id']] = $i; } }
    return $place;
  }

  public static function convert(array &$texts, $name, array $include) {
    $read = self::readExports($texts);
    if (isset($read['error'])) { return $read; }
    $site = $read['site'];
    $skipped = $read['skipped'];
    $want = function ($kind) use ($include) { return !$include || in_array($kind, $include, true); };
    $base = self::urlParts($site['url'], null);
    $st = new \stdClass();
    $st->base = $base;
    foreach (['library', 'attachments', 'imagePages', 'attached', 'patterns', 'files', 'paths', 'slugById', 'slugByPath', 'unmapped'] as $k) { $st->$k = []; }
    $st->links = ['pages' => 0, 'files' => 0, 'oldSite' => 0];
    $found = ['pages' => [], 'posts' => []];
    foreach ($read['items'] as $it) {
      if ($it['type'] === 'attachment') {
        $u = self::urlParts($it['url'], $base);
        if (!$u) { continue; }
        $st->library[self::fileKey($u)] = $it['url'];
        $st->attachments[$it['id']] = $it;
        $page = self::sitePath(self::urlParts($it['link'], $base), $base);
        if ((string) $page !== '' && preg_match(self::IMAGE, $it['url'])) { $st->imagePages[$page] = true; }
        if ($it['parent']) { $st->attached[$it['parent']][] = $it; }
      } elseif ($it['type'] === 'wp_block') { $st->patterns[$it['id']] = $it['content']; }
      elseif ($it['type'] === 'page' || $it['type'] === 'post') {
        if (!in_array($it['status'], self::STATUSES, true)) { continue; }
        $u = self::urlParts($it['link'], $base);
        $it['path'] = $u ? self::sitePath($u, $base) : null;
        $it['query'] = $u ? $u['query'] : '';
        $found[$it['type'] . 's'][] = $it;
      } elseif (!in_array($it['type'], self::INTERNAL, true)) { self::bump($skipped, $it['type'] !== '' ? $it['type'] : 'unknown'); }
    }
    $counts = ['pages' => count($found['pages']), 'posts' => count($found['posts'])];
    $pageById = [];
    if ($want('pages')) { foreach ($found['pages'] as $p) { $pageById[$p['id']] = $p; } }
    $place = self::menuOrder($read['items'], $pageById);
    // the front page's address is the site's own; it goes first
    $isFront = function ($p) { return $p['status'] === 'publish' && $p['query'] === '' && $p['path'] === ''; };
    $pageOrder = function ($a, $b) use ($place, $isFront) {
      return ($isFront($a) ? 0 : 1) <=> ($isFront($b) ? 0 : 1) ?: ($place[$a['id']] ?? 1000000000) <=> ($place[$b['id']] ?? 1000000000) ?: $a['order'] <=> $b['order'] ?: strcmp(self::lower($a['title']), self::lower($b['title'])) ?: $a['id'] <=> $b['id'];
    };
    $children = [];
    foreach ($pageById as $p) { $children[$p['parent'] !== $p['id'] && isset($pageById[$p['parent']]) ? $p['parent'] : 0][] = $p; }

    $items = [];
    $sources = [];
    $used = [];
    $truncated = false;
    $unpublished = 0;
    $add = function ($post, $title, $seg, $parent, $order) use (&$items, &$sources, &$used, &$truncated, &$unpublished, $st) {
      if (count($items) >= self::MAX_PAGES) { $truncated = true; return null; }
      $own = self::slugify($seg);
      if ($own === '') { $own = self::slugify($title); }
      if ($own === '') { $own = $post ? "{$post['type']}-{$post['id']}" : 'page'; }
      $slug0 = $parent ? "{$parent['slug']}/$own" : $own;
      $slug = $slug0;
      for ($i = 2; isset($used[$slug]); $i++) { $slug = "$slug0-$i"; }
      $used[$slug] = true;
      $item = ['id' => 'item-' . (count($items) + 1), 'title' => $title, 'slug' => $slug, 'parent' => $parent ? $parent['id'] : null, 'order' => $order, 'indent' => $parent ? $parent['indent'] + 1 : 0, 'content' => '<p></p>', 'metadata' => ['sourceType' => 'wordpress']];
      if ($post) {
        $sources[] = [$post, count($items)];
        $item['metadata']['wordpress'] = ['id' => $post['id'], 'type' => $post['type']];
        if ($post['status'] !== 'publish' || $post['locked']) { $item['metadata']['published'] = false; $unpublished++; }
        if ($post['created'] !== null) { $item['metadata']['created'] = $post['created']; }
        if ($post['created'] !== null && $post['updated'] !== null && $post['updated'] > $post['created']) { $item['metadata']['updated'] = $post['updated']; }
        $tags = [];
        foreach ($post['terms'] as $t) { if ((($t['domain'] === 'category' && $t['slug'] !== 'uncategorized') || $t['domain'] === 'post_tag') && $t['name'] !== '' && !in_array($t['name'], $tags, true)) { $tags[] = $t['name']; } }
        if ($tags) { $item['metadata']['tags'] = $tags; }
        $st->slugById[$post['id']] = $slug;
        if ($post['path'] !== null && $post['query'] === '') {
          $old = [$post['path']];
          // WordPress itself sent visitors on from the addresses a post had before
          foreach ($post['meta']['_wp_old_slug'] ?? [] as $was) { if ($post['path'] !== '' && $was !== '') { $cut = strrpos($post['path'], '/'); $old[] = ($cut === false ? '' : substr($post['path'], 0, $cut + 1)) . self::unescapePath($was); } }
          foreach ($old as $p) { if (!isset($st->slugByPath[self::lower($p)])) { $st->slugByPath[self::lower($p)] = $slug; } }
          $list = array_values(array_filter(array_unique($old), function ($p) use ($slug) { return $p !== '' && $p !== $slug; }));
          if ($list) { $item['oldAddresses'] = $list; }
        }
      }
      $items[] = $item;
      return $item;
    };
    $top = function () use (&$items) { return count(array_filter($items, function ($x) { return $x['parent'] === null; })); };
    $seen = [];
    $walk = function ($up, $parent) use (&$walk, &$children, &$seen, $pageOrder, $add) {
      $kids = $children[$up] ?? [];
      usort($kids, $pageOrder);
      foreach ($kids as $i => $p) {
        if (isset($seen[$p['id']])) { continue; }
        $seen[$p['id']] = true;
        $item = $add($p, $p['title'] !== '' ? $p['title'] : ($p['name'] !== '' ? $p['name'] : 'Untitled'), $p['name'], $parent, $i);
        if ($item) { $walk($p['id'], $item); }
      }
    };
    $walk(0, null);
    // pages that name each other as parents hang from no one; they go to the top level
    $rest = array_values($pageById);
    usort($rest, $pageOrder);
    foreach ($rest as $p) {
      if (isset($seen[$p['id']]) || $truncated) { continue; }
      $children[-1] = [$p];
      $n = $top();
      $at = count($items);
      $walk(-1, null);
      if (isset($items[$at])) { $items[$at]['order'] = $n; }
    }
    $posts = $want('posts') ? $found['posts'] : [];
    if ($posts) {
      // WordPress's own posts page, which has no text, is the usual holder
      $none = new \stdClass();
      $none->patterns = [];
      $none->unmapped = [];
      $holder = null;
      foreach ($sources as $s) { if ($holder === null && $items[$s[1]]['parent'] === null && in_array(self::lower($s[0]['name']), ['blog', 'posts', 'news'], true) && self::plain(self::withoutBlocks($s[0]['content'], $none, 0)) === '') { $holder = $items[$s[1]]; } }
      if ($holder === null) { $holder = $add(null, 'Posts', 'posts', null, $top()); }
      if ($holder) {
        $first = count(array_filter($items, function ($x) use ($holder) { return $x['parent'] === $holder['id']; }));
        usort($posts, function ($a, $b) { return ($b['created'] ?? 1000000000000) <=> ($a['created'] ?? 1000000000000) ?: $b['id'] <=> $a['id']; });
        foreach ($posts as $i => $p) { $add($p, $p['title'] !== '' ? $p['title'] : ($p['name'] !== '' ? $p['name'] : 'Untitled'), $p['name'], $holder, $first + $i); }
      }
    }
    if (!$items) { return ['error' => 'the export has no pages or posts to import']; }

    // content last, once every page has its slug
    foreach ($sources as list($post, $at)) {
      $items[$at]['content'] = self::render($post, $st);
      $cover = $st->attachments[self::intOf(self::metaOf($post, '_thumbnail_id'))] ?? null;
      $file = $cover && preg_match(self::IMAGE, $cover['url']) ? self::fileFor($cover['url'], $st) : null;
      if ($file) { $items[$at]['metadata']['image'] = $file; }
    }
    $files = [];
    $hosts = [];
    foreach ($st->files as $url => $path) { $files[] = ['path' => $path, 'url' => (string) $url]; $hosts[self::urlParts($url, null)['host']] = true; }
    $title = $site['title'] !== '' ? $site['title'] : self::trim(preg_replace('/\.(xml|zip)$/Di', '', (string) $name));
    $out = ['title' => $title !== '' ? $title : 'Imported site', 'items' => $items];
    if ($files) { $out['files'] = $files; }
    if ($site['description'] !== '' && $site['description'] !== 'Just another WordPress site') { $out['site'] = ['description' => $site['description']]; }
    if ($truncated) { $out['truncated'] = true; }
    $out['stats'] = $counts + ['media' => count($files), 'unpublished' => $unpublished, 'links' => $st->links, 'skipped' => $skipped ? self::sorted($skipped) : new \stdClass()];
    if ($st->unmapped) { $out['stats']['unmapped'] = self::sorted($st->unmapped); }
    if (!$read['complete']) { $out['stats']['cutShort'] = true; }
    if ($files) { $out['stats']['hosts'] = array_map('strval', array_keys(self::sorted($hosts))); }
    return $out;
  }

  // ---- inspect: what convert would bring over, counted, with no page content ----

  /** The imported pages' outline, titles only: [[title, children?]], in the order convert lists them. */
  private static function outlineOf(array $items) {
    $kids = [];
    foreach ($items as $it) { $kids[$it['parent'] ?? ''][] = $it; }
    $build = function ($parent) use (&$build, $kids) {
      return array_map(function ($it) use ($build) { $node = ['title' => $it['title']]; $under = $build($it['id']); if ($under) { $node['children'] = $under; } return $node; }, $kids[$parent] ?? []);
    };
    return $build('');
  }

  /** An import counted: [title, kinds => [pages, posts, files], selectable, outline, warnings?], or the error. */
  public static function inspectOf($out) {
    if (!$out || isset($out['error'])) { return $out; }
    $s = $out['stats'];
    $kinds = [];
    foreach (self::KINDS as $k) { if ($s[$k]) { $kinds[$k] = $s[$k]; } }
    $selectable = array_keys($kinds);
    $kinds['files'] = $s['media'];
    $warnings = [];
    if (!empty($s['cutShort'])) { $warnings[] = 'the export file ends early, so what WordPress had not written yet is missing; export again to get all of it'; }
    if (!empty($out['truncated'])) { $warnings[] = 'only the first ' . self::MAX_PAGES . ' pages and posts are imported'; }
    if ($s['unpublished']) { $warnings[] = "drafts, private, scheduled and password protected pages come in unpublished: hidden from visitors, but still in the site's files, so delete what must stay secret ({$s['unpublished']})"; }
    if ($s['media']) { $warnings[] = 'images and files are fetched from ' . implode(', ', $s['hosts']) . " when the site is made; any that are gone will be missing ({$s['media']})"; }
    foreach ((array) $s['skipped'] as $k => $n) { $warnings[] = "not imported: $k ($n)"; }
    foreach ($s['unmapped'] ?? [] as $k => $n) { $warnings[] = "not converted: $k ($n)"; }
    if ($s['links']['oldSite']) { $warnings[] = "links that still go to the old site ({$s['links']['oldSite']})"; }
    $result = ['title' => $out['title'], 'kinds' => $kinds, 'selectable' => $selectable, 'outline' => self::outlineOf($out['items'])];
    if ($warnings) { $result['warnings'] = $warnings; }
    return $result;
  }

  /** convert and inspect: read the file and convert it. */
  private function runImport($ctx, $input) {
    $f = is_array($input['files'] ?? null) && count($input['files']) ? ($input['files'][0] ?? []) : null;
    if ($f === null) { return ['error' => 'a WordPress export file (.xml) is required']; }
    $name = (string) ($f['name'] ?? '');
    $asked = is_array($input['include'] ?? null) ? $input['include'] : [];
    $include = array_values(array_intersect($asked, self::KINDS));
    if ($asked && !$include) { return ['error' => 'include names no kind an export has (' . implode(', ', self::KINDS) . ')']; }
    try {
      if (preg_match('/\.zip$/Di', $name)) {
        $texts = array_values(self::sorted($ctx->archive->read($f, ['match' => '\.[xX][mM][lL]$'])));
      } else { $texts = [$ctx->upload->text($f)]; }
    } catch (\Throwable $e) { return ['error' => 'the file could not be read: ' . $e->getMessage()]; }
    return self::convert($texts, $name, $include);
  }

  /**
   * Implements contract import.platform, operation convert (dispatch: chosen).
   *
   * Turns a WordPress export file into pages: pages under their parents in the menu's order, then posts under one page, newest first, each with its dates, tags, featured image and old addresses. Drafts, private, scheduled and password protected ones come in unpublished; comments and authors are never read. Block and shortcode markup becomes HTML and HAX elements, links between pages go to the new pages, and the images and files pages use are listed for core to fetch.
   *
   * @param object $ctx    Platform context (spec/13); upload->text reads an .xml, archive->read the ones in a .zip.
   * @param array  $input  [files => [[name, data (base64)] or [name, upload, size]], include? => [pages, posts]] with one file.
   * @return array  [title, items, files?, site?, truncated?, stats] or [error].
   */
  public function importPlatformConvert($ctx, $input) {
    return $this->runImport($ctx, $input);
  }

  /**
   * Implements contract import.platform, operation inspect.
   *
   * Converts the export the same way convert does and counts what would come over: pages, posts and files, the outline of titles, and what is left out or comes in unpublished, so a screen can show it before importing. No page content comes back.
   *
   * @param object $ctx    Platform context (spec/13), as for convert.
   * @param array  $input  The same input as convert.
   * @return array  [title, kinds => [pages, posts, files], selectable => [kinds], outline => [[title, children?]], warnings?] or [error].
   */
  public function importPlatformInspect($ctx, $input) {
    return self::inspectOf($this->runImport($ctx, $input));
  }
}
