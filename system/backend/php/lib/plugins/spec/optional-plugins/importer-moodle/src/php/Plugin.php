<?php
// Moodle course backup importer (PHP). Mirrors src/nodejs/index.js: same scanner, same rules, identical results.
// Reads a Moodle 2 or later backup (.mbz: a gzipped tar, or a zip) through ctx->archive as data. What a backup holds about
// people (users, submissions, posts, attempts, grades, logs) is never opened, or is skipped while the XML is read.
class ImporterMoodlePlugin {
  const MAX_PAGES = 2000;
  // a course of many small files: far more entries than a document or a site export has (spec/13, maxEntries)
  const MAX_ENTRIES = 50000;
  const KINDS = ['page', 'assignment', 'discussion', 'quiz', 'link'];
  // what each kind of Moodle activity becomes; '' goes into its section's own page and is part of it
  const MODULES = ['page' => 'page', 'book' => 'page', 'lesson' => 'page', 'glossary' => 'page', 'assign' => 'assignment', 'forum' => 'discussion', 'quiz' => 'quiz', 'url' => 'link', 'label' => '', 'resource' => '', 'folder' => ''];
  const FILE_TYPES = '/\.(jpg|jpeg|png|gif|webp|mp4|webm|mov|mp3|pdf|csv|ppt|pptx|xls|xlsx|doc|docx|rtf|txt|vtt)$/Di';
  const IMAGE = '/\.(jpg|jpeg|png|gif|webp)$/Di';
  // the file areas that hold what a course's makers put in it; every other area (posts, submissions, attempts) is a person's
  const AREAS = ['course' => ['section', 'legacy'], 'mod_page' => ['intro', 'content'], 'mod_book' => ['intro', 'chapter'], 'mod_label' => ['intro'], 'mod_url' => ['intro'], 'mod_resource' => ['intro', 'content'], 'mod_folder' => ['intro', 'content'], 'mod_assign' => ['intro', 'introattachment', 'activityattachment'], 'mod_quiz' => ['intro'], 'mod_forum' => ['intro'], 'mod_glossary' => ['intro', 'entry'], 'mod_lesson' => ['intro', 'page_contents'], 'question' => ['questiontext', 'generalfeedback', 'answer', 'answerfeedback', 'correctfeedback', 'incorrectfeedback'], 'qtype_match' => ['subquestion']];
  // XML elements that hold what people did, and bookkeeping this has no use for: skipped as the file is read
  const PEOPLE = ['submissions', 'grades', 'userflags', 'plugin_configs', 'overrides', 'discussions', 'subscriptions', 'digests', 'readposts', 'trackedprefs', 'attempts', 'branches', 'timers', 'ratings', 'comments', 'customfields', 'question_hints'];
  const MISSING = '#moodle-missing';
  const NONE = '$@NULL@$'; // how Moodle writes an empty field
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
      if ($n === 0x85 || $n === 0xfeff) { return ' '; }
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

  // ---- the backup's XML ----

  private static function node($name, $attrs) { $n = new \stdClass(); $n->name = $name; $n->attrs = $attrs; $n->text = ''; $n->kids = []; return $n; }
  /**
   * The XML as a tree of name, attrs (as written), text and kids. CDATA is text, entities are decoded outside it.
   * Elements named in $skip are counted and left out with all they hold. Returns [root, skipped, complete]: complete is
   * false when the text ends before its elements do; what was read by then is kept.
   */
  private static function parseXml($xml, array $skip) {
    // two marks that only one of the two runtimes takes for a space
    $xml = str_replace(["\u{85}", "\u{feff}"], ' ', $xml);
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
      if (substr($xml, $lt, 2) === '<!') { return [null, $skipped, false]; } // a document type: Moodle writes none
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
    return [$root, $skipped, $complete];
  }
  private static function kid($node, $name) { foreach ($node->kids as $k) { if ($k->name === $name) { return $k; } } return null; }
  private static function said($node, $name) { $k = self::kid($node, $name); return $k ? self::trim($k->text) : ''; }
  private static function attr($attrs, $name) {
    if (!preg_match(self::re('(?:^|\s)' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')', 'i'), $attrs, $m, PREG_UNMATCHED_AS_NULL)) { return ''; }
    return self::decode($m[1] !== null ? $m[1] : $m[2]);
  }
  // a name of Moodle's own (a kind of activity or question), or "unknown": it is shown in the summary
  private static function nameOf($s) { return preg_match('/^[a-z][a-z0-9_]{0,39}$/D', $s) ? $s : 'unknown'; }
  private static function val($node, $name) { $v = self::said($node, $name); return $v === self::NONE ? '' : $v; }
  private static function oneOf($node, array $names) { foreach ($names as $n) { $v = self::val($node, $n); if ($v !== '') { return $v; } } return ''; }
  private static function field($node, $name) { $k = self::kid($node, $name); return $k && self::trim($k->text) !== self::NONE ? $k->text : ''; }
  private static function kidsOf($node, $name) { $holder = $node ? self::kid($node, $name) : null; return $holder ? $holder->kids : []; }
  /** The one element a backup file is, or null. */
  private static function rootOf($xml, $name) { if ((string) $xml === '') { return null; } list($root) = self::parseXml($xml, self::PEOPLE); return $root ? self::kid($root, $name) : null; }
  /** Each <name ...>...</name> of a long file on its own, so a large one is never a tree as a whole. */
  private static function eachPart($xml, $name, callable $fn) {
    $i = 0;
    while (($i = strpos($xml, "<$name ", $i)) !== false) {
      $end = strpos($xml, "</$name>", $i);
      if ($end === false) { break; }
      list($root) = self::parseXml(substr($xml, $i, $end + strlen($name) + 3 - $i), self::PEOPLE);
      if ($root && $root->kids) { $fn($root->kids[0]); }
      $i = $end + 1;
    }
  }

  // wrappers that only carry a theme's layout: what they hold stands on its own
  const WRAPPERS = ['div', 'section', 'article', 'main', 'header', 'footer', 'aside', 'center', 'font'];
  const DROPPED = ['class', 'style', 'srcset', 'sizes', 'loading', 'decoding', 'fetchpriority', 'align'];
  /** A tag without what belongs to the old theme: classes and styles (a code sample keeps the one naming its language), data-*. */
  private static function withoutTheme($raw) {
    preg_match(self::TAG_NAME, $raw, $m);
    $name = strtolower($m[2]);
    $drop = ($name === 'pre' || $name === 'code') && preg_match('/\blang(?:uage)?-/i', self::attr($raw, 'class')) ? array_diff(self::DROPPED, ['class']) : self::DROPPED;
    return preg_replace_callback(self::re('\s+([A-Za-z_:][A-Za-z0-9_:.-]*)(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s"\'>]+))?'), function ($a) use ($drop) { return in_array(strtolower($a[1]), $drop, true) || preg_match('/^data-/i', $a[1]) || preg_match(self::re('^\s+id\s*=\s*["\']yui_', 'i'), $a[0]) ? '' : $a[0]; }, $raw);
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
   * Paragraphs for text that has none: a blank line starts a new one, and a single line break is kept when $breaks is
   * true (Moodle's auto-format). Only text outside any block, or straight in a quote, is wrapped.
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


  /** The address of a YouTube or Vimeo video, else null. */
  private static function videoOf($value) {
    $v = self::trim($value);
    if (preg_match(self::re('^(?:https?:)?\/\/(?:www\.|m\.)?(?:youtube(?:-nocookie)?\.com\/(?:watch\?(?:[^#\s]*&)?v=|embed\/|shorts\/|v\/)|youtu\.be\/)([A-Za-z0-9_-]{6,20})', 'i'), $v, $m)) { return "https://www.youtube.com/watch?v={$m[1]}"; }
    return preg_match('/^(?:https?:)?\/\/(?:www\.|player\.)?vimeo\.com\/(?:video\/)?([0-9]{5,12})/i', $v, $m) ? "https://vimeo.com/{$m[1]}" : null;
  }

  // ---- files ----

  /** files.xml as ["<context>/<component>/<area>/<item>" => [[hash, folder, name, main]]], a person's files left out. */
  private static function readFiles($xml) {
    $index = [];
    self::eachPart($xml, 'file', function ($f) use (&$index) {
      list($component, $area, $name, $hash) = [self::val($f, 'component'), self::val($f, 'filearea'), self::val($f, 'filename'), self::val($f, 'contenthash')];
      if ($name === '' || $name === '.' || !preg_match('/^[0-9a-f]{40}$/D', $hash) || !in_array($area, self::AREAS[$component] ?? [], true)) { return; }
      // a question's files are named by the question or answer alone
      $context = $component === 'question' || $component === 'qtype_match' ? '*' : self::intOf(self::val($f, 'contextid'));
      $index["$context/$component/$area/" . self::intOf(self::val($f, 'itemid'))][] = ['hash' => $hash, 'folder' => self::val($f, 'filepath'), 'name' => $name, 'main' => self::intOf(self::val($f, 'sortorder')) > 0];
    });
    return $index;
  }
  /** The new site's path for a file of the backup, which joins the list core copies; null for a kind HAX does not take. */
  private static function fileAt($row, $st) {
    $source = 'files/' . substr($row['hash'], 0, 2) . "/{$row['hash']}";
    if ($st->held !== null && !isset($st->held[$source])) { return null; }
    // one file used in many places is stored once, under each name it has
    $known = "{$row['hash']}{$row['folder']}{$row['name']}";
    if (!preg_match(self::FILE_TYPES, $row['name'], $m)) {
      if (!array_key_exists($known, $st->files)) { self::bump($st->refused, preg_match('/\.([A-Za-z0-9]{0,5}[A-Za-z][A-Za-z0-9]{0,5})$/D', $row['name'], $ext) ? strtolower($ext[1]) : 'unknown'); }
      $st->files[$known] = null;
      return null;
    }
    if (!isset($st->files[$known])) {
      $parts = [];
      foreach (explode('/', "{$row['folder']}/{$row['name']}") as $x) { $x = preg_replace('/^[.-]+/', '', preg_replace(self::re('[^A-Za-z0-9._-]+'), '-', $x)); if ($x !== '') { $parts[] = $x; } }
      $path = 'files/' . implode('/', $parts);
      if (!preg_match(self::FILE_TYPES, $path) || end($parts) === $m[1]) { $path = 'files/' . implode('/', array_merge(array_slice($parts, 0, -1), ["file{$m[0]}"])); }
      $dot = strrpos($path, '.');
      for ($i = 2, $p = $path; isset($st->paths[strtolower($path)]); $i++) { $path = substr($p, 0, $dot) . "-$i" . substr($p, $dot); }
      $st->paths[strtolower($path)] = true;
      $st->files[$known] = $path;
      $st->list[] = ['path' => $path, 'entry' => $source];
    }
    return $st->files[$known];
  }
  /** A file named from the content that owns $keys: "@@PLUGINFILE@@/folder/a%20cat.png". */
  private static function pluginFile($rest, array $keys, $st) {
    $want = self::unescapePath(preg_replace('/[?#].*$/Ds', '', $rest));
    foreach ($keys as $key) { foreach ($st->index[$key] ?? [] as $row) { if ($row['folder'] . $row['name'] === $want) { return self::fileAt($row, $st); } } }
    return null;
  }

  // ---- links ----

  // a link of the course to itself: $@PAGEVIEWBYID*12@$, with a second number for a part of it
  const TOKEN = '/^\$@([A-Z0-9_]+)(?:\*([0-9]{1,15}))?(?:\*([0-9]{1,15}))?@\$/';
  /** Where a value of href, src or source goes now: an address, null to leave it as it is, or MISSING. */
  private static function resolve($value, array $keys, $st) {
    $v = self::trim($value);
    $own = preg_match('/^@@PLUGINFILE@@(?:\/|%2F)/i', $v, $o);
    if ($own || strpos($v, '$@FILEPHP@$') === 0) {
      $file = $own ? self::pluginFile('/' . substr($v, strlen($o[0])), $keys, $st) : self::pluginFile(preg_replace('/\$@FORCEDOWNLOAD@\$/', '', str_replace('$@SLASH@$', '/', substr($v, 11)), 1), ["{$st->course['context']}/course/legacy/0"], $st);
      if ($file) { $st->links['files']++; return $file; }
      $st->links['missingFiles']++;
      return self::MISSING;
    }
    if (preg_match(self::TOKEN, $v, $m)) {
      $target = self::targetOf($m, substr($v, strlen($m[0])), $st);
      if ($target) { $st->links['pages']++; return $target['href']; }
      $st->links['unresolved']++;
      return self::MISSING;
    }
    if ($st->oldSite !== '' && strpos(self::lower(preg_replace('/^https?:/i', '', $v)), $st->oldSite) === 0) { $st->links['oldSite']++; }
    return null;
  }
  /** What a course link names, [href, title], or null. */
  private static function targetOf($m, $rest, $st) {
    $name = $m[1];
    $first = self::intOf($m[2] ?? '');
    $second = self::intOf($m[3] ?? '');
    $hash = preg_match(self::re('^#[^\s"<>]*'), $rest, $h) ? $h[0] : '';
    if ($name === 'COURSEVIEWBYID') {
      $part = preg_match('/(?:^|[?&;])(?:section|topic|week)=([0-9]{1,6})|^#section-([0-9]{1,6})/', $rest, $p) ? self::intOf(end($p)) : null;
      return ($part !== null ? ($st->sectionByNumber[$part] ?? null) : null) ?: $st->home;
    }
    if ($name === 'COURSESECTIONBYID') { return $st->sectionById[$first] ?? null; }
    if (($name === 'BOOKVIEWBYIDCH' || $name === 'LESSONVIEWPAGE') && isset($st->parts["$first/$second"])) { return $st->parts["$first/$second"]; }
    if (preg_match('/VIEWBYID(?:CH)?$|^LESSONVIEWPAGE$|^GLOSSARYSHOWENTRY$/D', $name)) {
      $page = $st->pageOf[$first] ?? null;
      return $page ? ['href' => $page['href'] . ($hash !== '' && strpos($page['href'], '#') === false ? $hash : ''), 'title' => $page['title']] : null;
    }
    return null;
  }

  /** Images become media-image, players their HAX elements, and links and files go to where they are now. */
  private static function relink($html, array $keys, $st) {
    // an image that links to its own file is the image, opened larger; media-image does that itself
    $html = preg_replace_callback(self::re('<a\b[^<>]*\shref=(?:"([^"<>]*)"|\'([^\'<>]*)\')[^<>]*>\s*(<img\b[^<>]*>)\s*<\/a>', 'i'), function ($m) {
      $v = preg_replace('/[?#].*$/Ds', '', self::trim(self::decode($m[1] ?? $m[2])));
      return preg_match('/^@@PLUGINFILE@@/i', $v) && preg_match(self::IMAGE, $v) ? $m[3] : $m[0];
    }, $html, -1, $count, PREG_UNMATCHED_AS_NULL);
    $image = function ($tag, $caption) use ($keys, $st) {
      $src = self::attr(substr($tag, 4), 'src');
      $next = $src === '' ? self::MISSING : self::resolve($src, $keys, $st);
      return $next === self::MISSING ? '' : '<media-image source="' . self::escAttr($next ?? $src) . '" alt="' . self::escAttr(self::attr(substr($tag, 4), 'alt')) . '"' . ($caption !== '' ? ' caption="' . self::escAttr($caption) . '"' : '') . '></media-image>';
    };
    $html = preg_replace_callback(self::re('<figure\b[^>]*>\s*(<img\b[^>]*>)\s*(?:<figcaption\b[^>]*>([\s\S]*?)<\/figcaption>\s*)?<\/figure>', 'i'), function ($m) use ($image) { return $image($m[1], self::plain($m[2] ?? '')); }, $html);
    $html = preg_replace_callback('/<img\b[^>]*>/i', function ($m) use ($image) { return $image($m[0], ''); }, $html);
    $html = preg_replace_callback('/<iframe\b[^>]*>(?:[\s\S]*?<\/iframe>)?/i', function ($m) use ($keys, $st) {
      $src = self::attr(substr($m[0], 7), 'src');
      $video = self::videoOf($src);
      if ($video) { return '<video-player source="' . self::escAttr($video) . '"></video-player>'; }
      return preg_match('/^(?:\$@|@@)/', self::trim($src)) && self::resolve($src, $keys, $st) === self::MISSING ? '<a href="' . self::MISSING . '"></a>' : $m[0];
    }, $html);
    $html = preg_replace_callback(self::re('<(audio|video)\b([^>]*)>([\s\S]*?)<\/\1\s*>', 'i'), function ($m) use ($keys, $st) {
      $from = self::attr($m[2], 'src');
      if ($from === '' && preg_match('/<source\b([^>]*)>/i', $m[3], $s)) { $from = self::attr($s[1], 'src'); }
      $next = $from === '' ? self::MISSING : self::resolve($from, $keys, $st);
      $kind = strtolower($m[1]);
      return $next === self::MISSING ? '' : "<$kind-player source=\"" . self::escAttr(self::videoOf($from) ?: ($next ?? $from)) . "\"></$kind-player>";
    }, $html);
    $html = self::eachTag($html, function ($raw, $name, $closing) use ($keys, $st) {
      if ($closing || $name !== 'a') { return "<$raw>"; }
      $value = self::attr($raw, 'href');
      $next = $value === '' || $value[0] === '#' ? null : self::resolve($value, $keys, $st);
      return $next === null ? "<$raw>" : '<' . preg_replace_callback(self::re('(\shref\s*=\s*)(?:"[^"]*"|\'[^\']*\')', 'i'), function () use ($next) { return ' href="' . self::escAttr($next) . '"'; }, $raw, 1) . '>';
    });
    // a link with nowhere to go is its text
    $html = preg_replace(self::re('<a\b[^<>]*\shref="#moodle-missing"[^<>]*>([\s\S]*?)<\/a\s*>', 'i'), '$1', $html);
    // an address written out as text is the name of what it led to
    $html = preg_replace_callback(self::re('\$@[A-Z0-9_]+(?:\*[0-9]{1,15}){0,2}@\$[^\s<"]*'), function ($t) use ($st) {
      $target = preg_match(self::TOKEN, $t[0], $m) ? self::targetOf($m, '', $st) : null;
      return $target ? self::escText($target['title']) : '';
    }, $html);
    return preg_replace_callback(self::re('@@PLUGINFILE@@[^\s<"]*'), function () use ($st) { $st->links['missingFiles']++; return ''; }, $html);
  }

  /**
   * A text field for the new site. $format is Moodle's: 1 HTML, 0 its auto-format (HTML with line breaks kept), 2 plain
   * text, 4 Markdown, which stays as typed. $keys are the file areas its files are in.
   */
  private static function rich($html, $format, array $keys, $st) {
    $s = str_replace(["\r\n", "\r"], "\n", (string) $html);
    if (self::trim($s) === '') { return ''; }
    if ($format === 2 || $format === 4) { if ($format === 4) { $st->markdown++; } $s = self::escText($s); }
    $s = self::cleanHtml($s, ['script', 'style', 'noscript', 'template'], ['html', 'head', 'body', 'meta', 'title', 'link', 'base'], true);
    $s = self::eachTag($s, function ($raw, $name, $closing) { return in_array($name, self::WRAPPERS, true) ? "\n\n" : ($closing ? "<$raw>" : '<' . self::withoutTheme($raw) . '>'); });
    $s = self::paragraphs(self::relink($s, $keys, $st), $format !== 1 && !preg_match('/<(?:p|div|ul|ol|table|h[1-6]|br|pre|blockquote)\b/i', $s));
    // an image or a player on a line of its own needs no paragraph around it
    $s = preg_replace(self::re('<p>\s*((?:<(?:media-image|video-player|audio-player)\b[^>]*><\/(?:media-image|video-player|audio-player)>\s*)+)<\/p>'), '$1', $s);
    return self::trim(preg_replace(self::re('<p>(?:\s|&nbsp;)*<\/p>\n?'), '', $s));
  }
  private static function formatOf($node, $name) { $f = self::val($node, $name); return self::intOf($f !== '' ? $f : '1'); }
  /** A field of $node with the format beside it. */
  private static function richField($node, $name, array $keys, $st) { return self::rich(self::field($node, $name), self::formatOf($node, "{$name}format"), $keys, $st); }

  // ---- questions ----

  private static function tagsOf($node) {
    return array_map(function ($t) { $name = self::oneOf($t, ['name', 'rawname', 'tagname']); return ['id' => self::intOf(self::attr($t->attrs, 'id')), 'name' => self::lower(self::plain($name))]; }, self::kidsOf($node, 'tags'));
  }
  /** Every question of the bank: byId, byEntry, byCategory and under, with what conversion needs, not the XML. */
  private static function readBank($xml) {
    $bank = new \stdClass();
    foreach (['byId', 'byEntry', 'byCategory', 'under'] as $k) { $bank->$k = []; }
    $bank->count = 0;
    $read = function ($q, $category) use ($bank) {
      $type = self::nameOf(self::val($q, 'qtype'));
      $data = null;
      foreach ($q->kids as $k) { if ($k->name === "plugin_qtype_{$type}_question") { $data = $k; break; } }
      $node = (object) ['id' => self::intOf(self::attr($q->attrs, 'id')), 'parent' => self::intOf(self::val($q, 'parent')), 'type' => $type, 'category' => $category, 'text' => self::field($q, 'questiontext'), 'format' => self::formatOf($q, 'questiontextformat'), 'general' => self::field($q, 'generalfeedback'), 'tags' => self::tagsOf($q), 'data' => $data];
      if (!$node->id) { return null; }
      $bank->byId[$node->id] = $node;
      return $node;
    };
    self::eachPart($xml, 'question_category', function ($c) use ($bank, $read) {
      $category = self::intOf(self::attr($c->attrs, 'id'));
      $list = $bank->byCategory[$category] ?? [];
      $bank->under[self::intOf(self::val($c, 'parent'))][] = $category;
      // since Moodle 4 a question has versions; before that the category held the questions
      foreach (self::kidsOf($c, 'questions') as $q) { $node = $read($q, $category); if ($node && $node->parent === 0) { $list[] = $node; } }
      foreach (self::kidsOf($c, 'question_bank_entries') as $entry) {
        $versions = [];
        foreach (self::kidsOf($entry, 'question_version') as $v) { foreach (self::kidsOf($v, 'questions') as $q) { $node = $read($q, $category); if ($node) { $versions[] = ['version' => self::intOf(self::val($v, 'version')), 'draft' => self::val($v, 'status') === 'draft', 'node' => $node]; } } }
        usort($versions, function ($a, $b) { return $a['version'] <=> $b['version']; });
        if (!$versions) { continue; }
        $ready = array_filter($versions, function ($v) { return !$v['draft']; });
        $from = $ready ?: $versions;
        $newest = end($from)['node'];
        $bank->byEntry[self::intOf(self::attr($entry->attrs, 'id'))] = ['newest' => $newest, 'versions' => $versions];
        if ($newest->parent === 0) { $list[] = $newest; }
      }
      $bank->byCategory[$category] = $list;
      $bank->count += count(array_filter($list, function ($q) { return $q->type !== 'random'; }));
    });
    return $bank;
  }
  private static function on($v) { return $v === true || $v === 1 || $v === '1' || $v === 'true'; }
  private static function numberOf($v) { return is_string($v) || is_int($v) || is_float($v) ? self::intOf((string) $v) : 0; }
  /** What a random slot draws from, as Moodle 4 writes it: [category, below, tags => names, ids => tag ids], or null. */
  private static function drawFrom($json) {
    $f = json_decode($json, true);
    if (!is_array($f)) { return null; }
    if (is_array($f['filter'] ?? null)) {
      $cat = is_array($f['filter']['category'] ?? null) ? $f['filter']['category'] : [];
      $values = is_array($cat['values'] ?? null) && array_is_list($cat['values']) ? $cat['values'] : [];
      if (count($values) !== 1) { return null; }
      $ids = $f['filter']['qtagids']['values'] ?? null;
      return ['category' => self::numberOf($values[0]), 'below' => self::on($cat['filteroptions']['includesubcategories'] ?? null), 'tags' => [], 'ids' => array_map([self::class, 'numberOf'], is_array($ids) && array_is_list($ids) ? $ids : [])];
    }
    $tags = is_array($f['tags'] ?? null) && array_is_list($f['tags']) ? $f['tags'] : [];
    return ['category' => self::numberOf($f['questioncategoryid'] ?? null), 'below' => self::on($f['includingsubcategories'] ?? null), 'tags' => array_map(function ($t) { return self::lower(self::plain(preg_replace('/^[0-9]+,/', '', is_string($t) ? $t : ''))); }, $tags), 'ids' => []];
  }
  /** The first question of a category (and those under it) with all the tags asked for that this quiz has not used. */
  private static function draw($from, $bank, array $taken) {
    $queue = $from ? [$from['category']] : [];
    $seen = [];
    while ($queue) {
      $c = array_shift($queue);
      if (isset($seen[$c])) { continue; }
      $seen[$c] = true;
      foreach ($bank->byCategory[$c] ?? [] as $q) {
        if ($q->type !== 'random' && $q->type !== 'description' && !isset($taken[$q->id]) && !array_diff($from['tags'], array_column($q->tags, 'name')) && !array_diff($from['ids'], array_column($q->tags, 'id'))) { return $q; }
      }
      if ($from['below']) { $queue = array_merge($queue, $bank->under[$c] ?? []); }
    }
    return null;
  }

  // a prompt with more than text is kept whole in the element's content slot
  const RICH = '/<(?:media-image|video-player|audio-player|iframe|table|ul|ol|pre|math|a|object|embed|h[1-6])\b/i';
  private static function input($value, $correct) { return '<input type="checkbox" value="' . self::escAttr($value) . '"' . ($correct ? ' data-correct="true"' : '') . '>'; }
  // a number as Moodle wrote it, without the zeros after its last digit; "" when it is no number
  private static function numberText($v) {
    $s = str_replace(',', '.', preg_replace('/^\+/', '', self::trim($v)));
    if (!preg_match('/^-?(?:[0-9]{1,15}(?:\.[0-9]{0,15})?|\.[0-9]{1,15})(?:[eE][+-]?[0-9]{1,3})?$/D', $s)) { return ''; }
    preg_match('/^([^eE.]*)(\.[0-9]*)?(.*)$/D', $s, $m);
    return ($m[1] === '' || $m[1] === '-' ? "{$m[1]}0" : $m[1]) . preg_replace('/\.?0*$/D', '', $m[2], 1) . $m[3];
  }
  private static function points($node) { $v = self::val($node, 'fraction'); return preg_match('/^-?[0-9]{1,9}(?:\.[0-9]{1,9})?$/D', $v) ? (float) $v : 0.0; }
  // an answer in a sentence with blanks may not hold what separates answers there
  private static function wordFit($w) { return $w !== '' && !preg_match('/[\[\]|~]/', $w); }
  private static function allFit(array $words) { foreach ($words as $w) { if (!self::wordFit($w)) { return false; } } return (bool) $words; }
  /** An answer people type: Moodle's * stands for any text, which HAX's question has no equal of; "\*" is a real one. */
  private static function typed($s) { $t = self::plain($s); return strpos(str_replace('\\*', '', $t), '*') !== false ? '' : str_replace('\\*', '*', $t); }
  private static function unique(array $list) { return array_values(array_unique($list, SORT_STRING)); }
  private static function filled(array $list) { return array_values(array_filter($list, function ($x) { return $x !== ''; })); }
  private static function firstOf(array $list, callable $fn) { foreach ($list as $x) { if ($fn($x)) { return $x; } } return null; }

  /** One question as HAX markup: [html] when it became an element, [html, left => type] when only its text could come. */
  private static function questionHtml($q, $st) {
    $keys = function ($area) use ($q) { return ["*/question/$area/{$q->id}"]; };
    $promptHtml = self::rich($q->text, $q->format, $keys('questiontext'), $st);
    $prompt = self::plain($promptHtml);
    $keep = ['html' => preg_replace('/\{#[0-9]{1,3}\}|\[\[[0-9]{1,3}\]\]/', '____', $promptHtml), 'left' => $q->type];
    if ($q->type === 'description') { return ['html' => $promptHtml, 'text' => true]; }
    $data = $q->data;
    if (!$data) { return $keep; }
    $answers = array_map(function ($a) { $raw = self::field($a, 'answertext'); return ['id' => self::intOf(self::attr($a->attrs, 'id')), 'raw' => $raw, 'text' => self::plain($raw), 'rich' => (bool) preg_match('/<(?:img|video|audio|iframe|table)\b/i', $raw), 'points' => self::points($a), 'feedback' => self::field($a, 'feedback')]; }, self::kidsOf($data, 'answers'));
    $best = $answers ? max(0.0, max(array_column($answers, 'points'))) : 0.0;
    $settings = self::firstOf($data->kids, function ($k) { return in_array($k->name, ['multichoice', 'matchoptions', 'gapselect', 'ddwtos', 'ordering'], true); }) ?: (self::kidsOf($data, 'calculated_options')[0] ?? null);
    $general = self::rich($q->general, 1, $keys('generalfeedback'), $st);
    $both = function ($own) use ($general) { return implode("\n", self::filled([$own, $general])); };
    $good = $settings ? self::rich(self::field($settings, 'correctfeedback'), 1, $keys('correctfeedback'), $st) : '';
    $bad = $settings ? self::rich(self::field($settings, 'incorrectfeedback'), 1, $keys('incorrectfeedback'), $st) : '';
    $about = function ($a) use ($st) { return $a ? self::rich($a['feedback'], 1, ["*/question/answerfeedback/{$a['id']}"], $st) : ''; };
    if ($q->type === 'truefalse') {
      $good = $about(self::firstOf($answers, function ($a) { return $a['points'] > 0; }));
      $bad = $about(self::firstOf($answers, function ($a) { return $a['points'] <= 0; }));
    } elseif ($q->type === 'shortanswer' || $q->type === 'numerical') {
      $good = $about(self::firstOf($answers, function ($a) use ($best) { return $best > 0 && $a['points'] === $best; }));
      $bad = $about(self::firstOf($answers, function ($a) { return $a['text'] === '*'; }));
    }
    $good = $both($good);
    $bad = $both($bad);
    $slots = (preg_match(self::RICH, $promptHtml) ? "<div slot=\"content\">$promptHtml</div>" : '') . ($good !== '' ? "<div slot=\"feedbackCorrect\">$good</div>" : '') . ($bad !== '' ? "<div slot=\"feedbackIncorrect\">$bad</div>" : '');
    $el = function ($tag, $attrs, $inner) use ($prompt, $slots) { return ['html' => "<$tag question=\"" . self::escAttr($prompt) . "\"$attrs>$slots$inner</$tag>"]; };
    $blanks = function ($statement, $label) use ($slots) { return ['html' => "<fill-in-the-blanks question=\"$label\" statement=\"" . self::escAttr($statement) . "\">$slots</fill-in-the-blanks>"]; };
    $plainInput = function ($v) { return '<input value="' . self::escAttr($v) . '">'; };
    if ($q->type === 'multichoice') {
      $single = $settings ? self::val($settings, 'single') !== '0' : true;
      if ($best <= 0 || self::firstOf($answers, function ($a) { return $a['text'] === '' || $a['rich']; })) { return $keep; }
      return $el('multiple-choice', $single ? ' single-option' : '', implode('', array_map(function ($a) use ($single, $best) { return self::input($a['text'], $single ? $a['points'] === $best : $a['points'] > 0); }, $answers)));
    }
    if ($q->type === 'truefalse') {
      $options = self::kid($data, 'truefalse');
      $pick = function ($name) use ($options, $answers) { return $options ? self::firstOf($answers, function ($a) use ($options, $name) { return $a['id'] === self::intOf(self::val($options, $name)); }) : null; };
      $yes = $pick('trueanswer') ?: ($answers[0] ?? null);
      $no = $pick('falseanswer') ?: ($answers[1] ?? null);
      if (!$yes || !$no || ($yes['points'] > 0) === ($no['points'] > 0)) { return $keep; }
      return $el('true-false-question', '', self::input($yes['text'] !== '' ? $yes['text'] : 'True', $yes['points'] > 0) . self::input($no['text'] !== '' ? $no['text'] : 'False', $no['points'] > 0));
    }
    if ($q->type === 'shortanswer') {
      $right = self::unique(self::filled(array_map(function ($a) { return self::typed($a['raw']); }, array_filter($answers, function ($a) use ($best) { return $best > 0 && $a['points'] === $best; }))));
      return $right ? $el('short-answer-question', '', implode('', array_map(function ($t) { return self::input($t, true); }, $right))) : $keep;
    }
    if ($q->type === 'numerical') {
      $right = self::firstOf($answers, function ($a) use ($best) { return $best > 0 && $a['points'] === $best && self::numberText($a['text']) !== ''; });
      if (!$right) { return $keep; }
      $record = self::firstOf(self::kidsOf($data, 'numerical_records'), function ($r) use ($right) { return self::intOf(self::val($r, 'answer')) === $right['id']; });
      $tolerance = self::numberText($record ? self::val($record, 'tolerance') : '');
      return $el('numeric-question', ' tolerance="' . ($tolerance !== '' ? $tolerance : '0') . '" tolerance-type="absolute"', self::input(self::numberText($right['text']), true));
    }
    if ($q->type === 'match') {
      $pairs = '';
      foreach (self::kidsOf($data, 'matches') as $m) {
        $a = self::plain(self::field($m, 'questiontext'));
        $b = self::plain(self::field($m, 'answertext'));
        if ($a !== '' && $b !== '') { $pairs .= '<input value="' . self::escAttr($a) . '" data-correct="true">' . $plainInput($b); }
      }
      return $pairs !== '' ? $el('matching-question', '', $pairs) : $keep;
    }
    if ($q->type === 'ordering') {
      $order = $answers;
      usort($order, function ($a, $b) { return $a['points'] <=> $b['points'] ?: $a['id'] <=> $b['id']; });
      if (count($order) < 2 || self::firstOf($order, function ($a) { return $a['text'] === '' || $a['rich']; })) { return $keep; }
      return $el('sorting-question', '', implode('', array_map(function ($a) use ($plainInput) { return $plainInput($a['text']); }, $order)));
    }
    if ($q->type === 'gapselect' || $q->type === 'ddwtos') {
      // [[2]] is the second choice; the wrong ones offered with it are the others of its group
      $groups = array_map(function ($a) { return preg_match('/draggroup";(?:s:[0-9]+:"|i:)([0-9]+)/', $a['feedback'], $m) ? $m[1] : self::trim($a['feedback']); }, $answers);
      $fits = (bool) $answers;
      $count = 0;
      $statement = preg_replace_callback('/\[\[([0-9]{1,3})\]\]/', function ($m) use ($answers, $groups, &$fits, &$count) {
        $at = (int) $m[1] - 1;
        $count++;
        if (!isset($answers[$at]) || !self::wordFit($answers[$at]['text'])) { $fits = false; return $m[0]; }
        $words = [$answers[$at]['text']];
        foreach ($answers as $i => $a) { if ($groups[$i] === $groups[$at] && self::wordFit($a['text'])) { $words[] = $a['text']; } }
        return '[' . implode('|', self::unique($words)) . ']';
      }, $prompt);
      return $fits && $count ? $blanks($statement, 'Choose the right words') : $keep;
    }
    if ($q->type === 'multianswer') {
      // {#1} is the first of the questions it is made of
      $options = self::kid($data, 'multianswer');
      $parts = array_map(function ($x) use ($st) { return $st->bank->byId[self::intOf($x)] ?? null; }, explode(',', $options ? self::val($options, 'sequence') : ''));
      $fits = true;
      $count = 0;
      $pick = true;
      $statement = preg_replace_callback('/\{#([0-9]{1,3})\}/', function ($m) use ($parts, &$fits, &$count, &$pick) {
        $sub = $parts[(int) $m[1] - 1] ?? null;
        $list = $sub ? array_map(function ($a) { $raw = self::field($a, 'answertext'); return ['raw' => $raw, 'text' => self::plain($raw), 'points' => self::points($a)]; }, self::kidsOf($sub->data, 'answers')) : [];
        $top = $list ? max(0.0, max(array_column($list, 'points'))) : 0.0;
        $right = array_values(array_filter($list, function ($a) use ($top) { return $top > 0 && $a['points'] === $top; }));
        $words = [];
        $count++;
        $type = $sub ? $sub->type : '';
        if ($type === 'multichoice') { $words = array_column(array_merge($right, $list), 'text'); }
        elseif ($type === 'shortanswer') { $words = array_map(function ($a) { return self::typed($a['raw']); }, $right); $pick = false; }
        elseif ($type === 'numerical' && !self::firstOf(self::kidsOf($sub->data, 'numerical_records'), function ($r) { return !in_array(self::numberText(self::val($r, 'tolerance')), ['', '0'], true); })) { $words = array_map(function ($a) { return self::numberText($a['text']); }, $right); $pick = false; }
        if (!$right || !self::allFit($words)) { $fits = false; return $m[0]; }
        return '[' . implode($type === 'multichoice' ? '|' : '~', self::unique($words)) . ']';
      }, $prompt);
      return $fits && $count ? $blanks($statement, $pick ? 'Choose the right words' : 'Fill in the blanks') : $keep;
    }
    return $keep;
  }
  /** A quiz's questions in their order, with its headings. */
  private static function quizHtml($quiz, $st) {
    $slots = [];
    $oldId = function ($s) { return self::intOf(self::oneOf($s, ['questionid', 'question'])); };
    // before Moodle 2.7 the order was a list of ids beside them
    $old = array_values(array_filter(array_map([self::class, 'intOf'], explode(',', self::val($quiz, 'questions'))), function ($x) { return $x > 0; }));
    foreach (self::kidsOf($quiz, 'question_instances') as $i => $s) {
      $at = $old ? array_search($oldId($s), $old, true) : false;
      $slots[] = [$s, $at !== false ? $at + 1 : (self::intOf(self::val($s, 'slot')) ?: $i + 1)];
    }
    usort($slots, function ($a, $b) { return $a[1] <=> $b[1]; });
    $headings = [];
    foreach (self::kidsOf($quiz, 'sections') as $h) { $headings[self::intOf(self::val($h, 'firstslot'))] = self::plain(self::val($h, 'heading')); }
    $taken = [];
    $named = [];
    foreach ($slots as list($node)) {
      $ref = self::kid($node, 'question_reference');
      if ($ref) {
        $entry = $st->bank->byEntry[self::intOf(self::val($ref, 'questionbankentryid'))] ?? null;
        $version = self::intOf(self::val($ref, 'version'));
        $at = $entry && $version ? self::firstOf($entry['versions'], function ($v) use ($version) { return $v['version'] === $version; }) : null;
        $q = $entry ? ($at ? $at['node'] : $entry['newest']) : null;
      } else { $q = $st->bank->byId[$oldId($node)] ?? null; }
      if ($q) { $taken[$q->id] = true; }
      $named[] = $q;
    }
    $out = [];
    foreach ($slots as $i => list($node, $slot)) {
      if (($headings[$slot] ?? '') !== '') { $out[] = '<h2>' . self::escText($headings[$slot]) . '</h2>'; }
      $q = $named[$i];
      $set = self::kid($node, 'question_set_reference');
      if ($set || ($q && $q->type === 'random')) {
        $q = self::draw($set ? self::drawFrom(self::val($set, 'filtercondition')) : ['category' => $q->category, 'below' => self::plain($q->text) === '1', 'tags' => array_column(self::tagsOf($node), 'name'), 'ids' => []], $st->bank, $taken);
        if (!$q) { self::bump($st->questions['unconverted'], 'random'); continue; }
        $taken[$q->id] = true;
        $st->questions['random']++;
      }
      if (!$q) { $st->questions['missing']++; continue; }
      $st->usedQuestions[$q->id] = true;
      $made = self::questionHtml($q, $st);
      if (isset($made['left'])) { self::bump($st->questions['unconverted'], $made['left']); } elseif (!isset($made['text'])) { $st->questions['converted']++; }
      if ($made['html'] !== '') { $out[] = $made['html']; }
    }
    return implode("\n", $out);
  }
  /** A question page of a lesson, its answers as a quiz's are. */
  private static function lessonQuestion($page, $prompt, $st) {
    $qtype = self::intOf(self::val($page, 'qtype'));
    $type = [1 => 'shortanswer', 2 => 'truefalse', 3 => 'multichoice'][$qtype] ?? '';
    $answers = [];
    foreach (self::kidsOf($page, 'answers') as $a) {
      $raw = self::field($a, 'answer_text');
      $text = self::plain($raw);
      $score = self::val($a, 'score');
      if ($text !== '' && strpos($text, '@#wronganswer') !== 0) { $answers[] = ['raw' => $raw, 'text' => $text, 'right' => self::intOf($score) > 0 || ($score === '0' && self::intOf(self::val($a, 'grade')) > 0)]; }
    }
    $left = [5 => 'match', 8 => 'numerical', 10 => 'essay'][$qtype] ?? ($type !== '' ? $type : 'unknown');
    $right = array_filter($answers, function ($a) { return $a['right']; });
    $words = self::filled(array_map(function ($a) { return self::typed($a['raw']); }, $right));
    if ($type === '' || !$right || ($type === 'shortanswer' && !$words)) { self::bump($st->questions['unconverted'], $left); return $prompt; }
    $st->questions['converted']++;
    $many = self::intOf(self::val($page, 'qoption')) > 0;
    $tag = $type === 'shortanswer' ? 'short-answer-question' : 'multiple-choice';
    $first = array_key_first($right);
    $inner = '';
    if ($type === 'shortanswer') { foreach (self::unique($words) as $t) { $inner .= self::input($t, true); } }
    else { foreach ($answers as $i => $a) { $inner .= self::input($a['text'], $many ? $a['right'] : $i === $first); } }
    return "<$tag question=\"" . self::escAttr(self::plain($prompt)) . '"' . ($type !== 'shortanswer' && !$many ? ' single-option' : '') . '>' . (preg_match(self::RICH, $prompt) ? "<div slot=\"content\">$prompt</div>" : '') . "$inner</$tag>";
  }
  /** A lesson's pages in the order they follow one another. */
  private static function lessonPages($lesson) {
    $pages = self::kidsOf($lesson, 'pages');
    $idOf = function ($p) { return self::intOf(self::attr($p->attrs, 'id')); };
    $byId = [];
    foreach ($pages as $p) { $byId[$idOf($p)] = $p; }
    $out = [];
    $seen = [];
    $at = self::firstOf($pages, function ($p) { return self::intOf(self::val($p, 'prevpageid')) === 0; });
    while ($at && !isset($seen[$idOf($at)])) { $seen[$idOf($at)] = true; $out[] = $at; $at = $byId[self::intOf(self::val($at, 'nextpageid'))] ?? null; }
    foreach ($pages as $p) { if (!isset($seen[$idOf($p)])) { $out[] = $p; } }
    // the ends of branches and clusters hold nothing to read
    return array_values(array_filter($out, function ($p) { return !in_array(self::intOf(self::val($p, 'qtype')), [21, 30, 31], true); }));
  }

  // ---- the course ----

  /** Conditions on who may open something, or when: Moodle keeps them as JSON, and before 2.7 as fields and elements. */
  private static function conditional($node, $name) {
    if (preg_match(self::re('"type"\s*:'), self::val($node, $name))) { return true; }
    foreach (['availablefrom', 'availableuntil', 'groupmembersonly'] as $k) { if (self::intOf(self::val($node, $k)) > 0) { return true; } }
    if ($node->name === 'section' && self::intOf(self::val($node, 'groupingid')) > 0) { return true; }
    foreach ($node->kids as $k) { if (preg_match('/^availability(?:_info|_field)?$/D', $k->name) && $k->kids) { return true; } }
    return false;
  }

  /** The backup as [info, sections, activities, ...], or [error]. */
  private static function readCourse(array $texts) {
    $manifest = self::rootOf($texts['moodle_backup.xml'] ?? '', 'moodle_backup');
    $info = $manifest ? self::kid($manifest, 'information') : null;
    if (!$info) { return ['error' => isset($texts['moodle.xml']) ? 'the file is a backup from Moodle 1, which this importer does not read; restore it in a newer Moodle and back it up again' : 'the file is not a Moodle backup (no moodle_backup.xml)']; }
    $contents = self::kid($info, 'contents');
    $course = self::rootOf($texts['course/course.xml'] ?? '', 'course');
    $people = false;
    foreach (self::kidsOf($info, 'settings') as $s) { if (self::val($s, 'level') === 'root' && self::val($s, 'name') === 'users') { $people = self::val($s, 'value') === '1'; } }
    $sections = [];
    foreach (self::kidsOf($contents, 'sections') as $s) {
      $node = self::rootOf($texts[self::val($s, 'directory') . '/section.xml'] ?? '', 'section');
      if (!$node) { continue; }
      $sections[] = (object) ['id' => self::intOf(self::attr($node->attrs, 'id')), 'number' => self::intOf(self::val($node, 'number')), 'title' => self::plain(self::val($node, 'name')), 'node' => $node, 'order' => array_map([self::class, 'intOf'], explode(',', self::val($node, 'sequence'))), 'hidden' => self::val($node, 'visible') === '0', 'held' => self::conditional($node, 'availabilityjson'), 'owner' => self::val($node, 'component') === 'mod_subsection' ? self::intOf(self::val($node, 'itemid')) : 0];
    }
    usort($sections, function ($a, $b) { return $a->number <=> $b->number ?: $a->id <=> $b->id; });
    $activities = [];
    foreach (self::kidsOf($contents, 'activities') as $a) {
      $mod = self::val($a, 'modulename');
      $dir = self::val($a, 'directory');
      $module = self::rootOf($texts["$dir/module.xml"] ?? '', 'module');
      $file = self::rootOf($texts["$dir/$mod.xml"] ?? '', 'activity');
      $node = $file ? self::kid($file, $mod) : null;
      $id = self::intOf(self::val($a, 'moduleid'));
      if (!$id) { continue; }
      $tags = [];
      foreach (self::kidsOf($module, 'tags') as $t) { $name = self::plain(self::oneOf($t, ['rawname', 'name'])); if ($name !== '' && !in_array($name, $tags, true)) { $tags[] = $name; } }
      $title = $node ? self::val($node, 'name') : '';
      $activities[] = (object) ['id' => $id, 'mod' => $mod, 'section' => self::intOf(self::val($a, 'sectionid')), 'title' => self::plain($title !== '' ? $title : self::val($a, 'title')), 'node' => $node, 'own' => $file ? self::intOf(self::attr($file->attrs, 'id')) : 0, 'context' => $file ? self::intOf(self::attr($file->attrs, 'contextid')) : 0, 'hidden' => $module && self::val($module, 'visible') === '0', 'held' => $module && self::conditional($module, 'availability'), 'unlisted' => $module && self::val($module, 'visibleoncoursepage') === '0', 'created' => $module ? self::intOf(self::val($module, 'added')) : 0, 'updated' => $node ? self::intOf(self::val($node, 'timemodified')) : 0, 'tags' => $tags];
    }
    $or = function ($a, $b) { return $a !== '' ? $a : $b; };
    return [
      'title' => self::plain($or($course ? self::val($course, 'fullname') : '', self::val($info, 'original_course_fullname'))), 'summary' => $course ? self::plain(self::field($course, 'summary')) : '', 'context' => self::intOf($course ? self::attr($course->attrs, 'contextid') : self::val($info, 'original_course_contextid')),
      'format' => $or($course ? self::val($course, 'format') : '', self::val($info, 'original_course_format')), 'release' => preg_match('/^[0-9.]{0,12}/', $or(self::val($info, 'backup_release'), self::val($info, 'moodle_release')), $v) ? $v[0] : '', 'wwwroot' => self::val($info, 'original_wwwroot'), 'people' => $people, 'sections' => $sections, 'activities' => $activities,
    ];
  }

  // ---- the new site ----

  /** A page for the new site, its place, address and dates; null once there are too many. $a is the activity it is. */
  private static function add($st, $title, $parent, $closed, $a) {
    if (count($st->items) >= self::MAX_PAGES) { $st->truncated = true; return null; }
    $own = self::slugify($title);
    if ($own === '') { $own = $a ? "{$a->mod}-{$a->id}" : 'page'; }
    $slug0 = $parent ? "{$parent->slug}/$own" : $own;
    $slug = $slug0;
    for ($i = 2; isset($st->used[$slug]); $i++) { $slug = "$slug0-$i"; }
    $st->used[$slug] = true;
    $place = $parent ? $parent->id : '';
    $item = (object) ['id' => 'item-' . (count($st->items) + 1), 'title' => $title !== '' ? $title : 'Untitled', 'slug' => $slug, 'parent' => $parent ? $parent->id : null, 'order' => $st->under[$place] ?? 0, 'indent' => $parent ? $parent->indent + 1 : 0, 'content' => '<p></p>', 'metadata' => ['sourceType' => 'moodle']];
    self::bump($st->under, $place);
    if ($closed) { $item->metadata['published'] = false; $st->unpublished++; }
    if ($a) {
      $item->metadata['moodle'] = ['id' => $a->id, 'type' => $a->mod];
      if ($a->created > 0) { $item->metadata['created'] = $a->created; }
      if ($a->created > 0 && $a->updated > $a->created) { $item->metadata['updated'] = $a->updated; }
      if ($a->unlisted && !$closed) { $item->metadata['hideInMenu'] = true; }
      if ($a->tags) { $item->metadata['tags'] = $a->tags; }
    }
    $st->items[] = $item;
    return $item;
  }
  private static function filesOf($a, $area, $st) {
    $rows = $st->index["{$a->context}/mod_{$a->mod}/$area/0"] ?? [];
    usort($rows, function ($x, $y) { return ($y['main'] ? 1 : 0) <=> ($x['main'] ? 1 : 0) ?: self::byText($x['folder'] . $x['name'], $y['folder'] . $y['name']); });
    return $rows;
  }
  private static function intro($a, $st) { return self::richField($a->node, 'intro', ["{$a->context}/mod_{$a->mod}/intro/0"], $st); }
  private static function fileHtml($row, $title, $st) {
    $path = self::fileAt($row, $st);
    if (!$path) { return ''; }
    $source = 'source="' . self::escAttr($path) . '"';
    if (preg_match(self::IMAGE, $path)) { return "<media-image $source alt=\"" . self::escAttr($title) . '"></media-image>'; }
    if (preg_match('/\.(?:mp4|webm|mov)$/Di', $path)) { return "<video-player $source></video-player>"; }
    if (preg_match('/\.mp3$/Di', $path)) { return "<audio-player $source></audio-player>"; }
    return '<p><a href="' . self::escAttr($path) . '">' . self::escText($title) . '</a></p>';
  }
  private static function listHtml(array $rows, $st) {
    $li = '';
    foreach ($rows as $r) { $path = self::fileAt($r, $st); if ($path) { $li .= '<li><a href="' . self::escAttr($path) . '">' . self::escText(substr($r['folder'], 1) . $r['name']) . '</a></li>'; } }
    return $li !== '' ? "<ul>$li</ul>" : '';
  }
  private static function join(array $parts) { return implode("\n", self::filled($parts)); }
  /** What stands in the section's own page for a label, link, file or folder. */
  private static function inline($a, $st) {
    if ($a->mod === 'label') { return self::intro($a, $st); }
    if ($a->mod === 'url') {
      $url = self::val($a->node, 'externalurl');
      $video = self::videoOf($url);
      return self::join([$video ? '<video-player source="' . self::escAttr($video) . '"></video-player>' : (preg_match('/^https?:\/\//i', $url) ? '<p><a href="' . self::escAttr($url) . '">' . self::escText($a->title !== '' ? $a->title : $url) . '</a></p>' : ''), self::intro($a, $st)]);
    }
    if ($a->mod === 'resource') { $row = self::filesOf($a, 'content', $st)[0] ?? null; return self::join([$row ? self::fileHtml($row, $a->title !== '' ? $a->title : $row['name'], $st) : '', self::intro($a, $st)]); }
    return self::join(['<h2>' . self::escText($a->title) . '</h2>', self::intro($a, $st), self::listHtml(self::filesOf($a, 'content', $st), $st)]);
  }
  private static function place($section, $parent, $closedAbove, $first, $st) {
    $course = $st->course;
    $closed = $closedAbove || $section->hidden || $section->held;
    $list = $st->bySection[$section->id] ?? [];
    $at = function ($a) use ($section) { $i = array_search($a->id, $section->order, true); return $i === false ? 1000000000 : $i; };
    usort($list, function ($a, $b) use ($at) { return $at($a) <=> $at($b); });
    $here = array_values(array_filter($list, function ($a) use ($st) { return $st->want(self::MODULES[$a->mod] ?? ''); }));
    $text = $section->node ? self::field($section->node, 'summary') : '';
    if (!$here && $section->title === '' && self::plain($text) === '' && !preg_match('/<(?:img|video|audio|iframe)\b/i', $text)) { return; }
    // the first section is what a course opens with, so it is the site's front page and carries the course's name
    $title = $section->title !== '' ? $section->title : ($first ? ($course['title'] !== '' ? $course['title'] : 'Home') : ($course['format'] === 'weeks' ? 'Week' : 'Section') . " {$section->number}");
    $page = self::add($st, $title, $parent, $closed, null);
    if (!$page) { return; }
    $target = ['href' => $page->slug, 'title' => $page->title];
    $st->sectionById[$section->id] = $target;
    if (!isset($st->sectionByNumber[$section->number])) { $st->sectionByNumber[$section->number] = $target; }
    if (!$st->home) { $st->home = $target; }
    $shut = function ($a) { return $a->hidden || $a->held; };
    $inline = array_filter($here, [self::class, 'isInline']);
    $open = array_filter($inline, function ($a) use ($closed, $shut) { return $closed || !$shut($a); });
    $away = array_filter($inline, function ($a) use ($closed, $shut) { return !$closed && $shut($a); });
    // a link to a file or an address goes straight to it
    foreach ($open as $a) {
      $row = $a->mod === 'resource' ? (self::filesOf($a, 'content', $st)[0] ?? null) : null;
      $url = $a->mod === 'url' ? self::val($a->node, 'externalurl') : '';
      $href = $row ? self::fileAt($row, $st) : (preg_match('/^https?:\/\//i', $url) ? $url : null);
      $st->pageOf[$a->id] = $href ? ['href' => $href, 'title' => $a->title !== '' ? $a->title : $href] : $target;
    }
    $st->work[] = [$page, function () use ($section, $open, $course, $st) { return self::join(array_merge([$section->node ? self::richField($section->node, 'summary', ["{$course['context']}/course/section/{$section->id}"], $st) : ''], array_map(function ($a) use ($st) { return self::inline($a, $st); }, $open))); }];
    foreach ($here as $a) {
      if (self::isInline($a)) { continue; }
      if ($a->mod === 'subsection') {
        $sub = self::firstOf($course['sections'], function ($s) use ($a) { return $s->owner === $a->own; });
        if ($sub) {
          if ($sub->title === '') { $sub->title = $a->title; }
          self::place($sub, $page, $closed || $shut($a), false, $st);
          if (isset($st->sectionById[$sub->id])) { $st->pageOf[$a->id] = $st->sectionById[$sub->id]; }
        }
        continue;
      }
      self::activity($a, $page, $closed || $shut($a), $st);
    }
    // what students could not see is kept, on a page visitors do not
    if ($away) {
      $kept = self::add($st, "Hidden: {$page->title}", $page, true, null);
      if ($kept) {
        foreach ($away as $a) { $st->pageOf[$a->id] = ['href' => $kept->slug, 'title' => $kept->title]; }
        $st->work[] = [$kept, function () use ($away, $st) { return self::join(array_map(function ($a) use ($st) { return self::inline($a, $st); }, $away)); }];
      }
    }
  }
  private static function isInline($a) { return in_array($a->mod, ['label', 'url', 'resource', 'folder'], true); }
  private static function activity($a, $parent, $closed, $st) {
    $page = self::add($st, $a->title, $parent, $closed, $a);
    if (!$page) { return; }
    $st->pageOf[$a->id] = ['href' => $page->slug, 'title' => $page->title];
    $child = function ($title, $holder, $shut, $id) use ($a, $st) { $c = self::add($st, $title, $holder, $shut, null); if ($c) { $st->parts["{$a->id}/$id"] = ['href' => $c->slug, 'title' => $c->title]; } return $c; };
    $idOf = function ($n) { return self::intOf(self::attr($n->attrs, 'id')); };
    $rest = function () { return []; };
    if ($a->mod === 'page') { $rest = function () use ($a, $st) { return [self::richField($a->node, 'content', ["{$a->context}/mod_page/content/0"], $st)]; }; }
    elseif ($a->mod === 'assign') { $rest = function () use ($a, $st) { return [self::richField($a->node, 'activity', ["{$a->context}/mod_assign/activityattachment/0"], $st), self::listHtml(self::filesOf($a, 'introattachment', $st), $st)]; }; }
    elseif ($a->mod === 'quiz') { $rest = function () use ($a, $st) { return [self::quizHtml($a->node, $st)]; }; }
    elseif ($a->mod === 'glossary') {
      // entries people added are theirs; the ones a teacher wrote are part of the course
      $rest = function () use ($a, $st, $idOf) {
        $entries = array_values(array_filter(self::kidsOf($a->node, 'entries'), function ($e) { return self::val($e, 'teacherentry') === '1' && self::val($e, 'approved') !== '0'; }));
        usort($entries, function ($x, $y) use ($idOf) { return self::byText(self::lower(self::plain(self::val($x, 'concept'))), self::lower(self::plain(self::val($y, 'concept')))) ?: $idOf($x) <=> $idOf($y); });
        return array_map(function ($e) use ($a, $st, $idOf) { return self::join(['<h2>' . self::escText(self::plain(self::val($e, 'concept'))) . '</h2>', self::richField($e, 'definition', ["{$a->context}/mod_glossary/entry/" . $idOf($e)], $st)]); }, $entries);
      };
    } elseif ($a->mod === 'book') {
      $chapter = null;
      $chapters = self::kidsOf($a->node, 'chapters');
      usort($chapters, function ($x, $y) { return self::intOf(self::val($x, 'pagenum')) <=> self::intOf(self::val($y, 'pagenum')); });
      foreach ($chapters as $c) {
        $id = $idOf($c);
        $sub = self::val($c, 'subchapter') === '1' && $chapter;
        $p = $child(self::plain(self::val($c, 'title')), $sub ? $chapter : $page, $closed || self::val($c, 'hidden') === '1', $id);
        if (!$p) { break; }
        if (!$sub) { $chapter = $p; }
        $st->work[] = [$p, function () use ($a, $c, $id, $st) { return self::richField($c, 'content', ["{$a->context}/mod_book/chapter/$id"], $st); }];
      }
    } elseif ($a->mod === 'lesson') {
      foreach (self::lessonPages($a->node) as $l) {
        $id = $idOf($l);
        $p = $child(self::plain(self::val($l, 'title')), $page, $closed, $id);
        if (!$p) { break; }
        $st->work[] = [$p, function () use ($a, $l, $id, $st) { $text = self::rich(self::field($l, 'contents'), self::formatOf($l, 'contentsformat'), ["{$a->context}/mod_lesson/page_contents/$id"], $st); return self::intOf(self::val($l, 'qtype')) === 20 ? $text : self::lessonQuestion($l, $text, $st); }];
      }
    }
    $st->work[] = [$page, function () use ($a, $rest, $st) { return self::join(array_merge([self::intro($a, $st)], $rest())); }];
  }

  public static function convert(array $texts, $name, array $include) {
    $course = self::readCourse($texts);
    if (isset($course['error'])) { return $course; }
    $st = new class($include) {
      private $include;
      public $course; public $index; public $held = null; public $files = []; public $paths = []; public $list = []; public $refused = []; public $bank; public $usedQuestions = [];
      public $questions = ['converted' => 0, 'unconverted' => [], 'random' => 0, 'missing' => 0]; public $links = ['pages' => 0, 'files' => 0, 'unresolved' => 0, 'missingFiles' => 0, 'oldSite' => 0]; public $markdown = 0;
      public $oldSite = ''; public $home = null; public $sectionById = []; public $sectionByNumber = []; public $pageOf = []; public $parts = [];
      public $items = []; public $work = []; public $used = []; public $under = []; public $truncated = false; public $unpublished = 0; public $bySection = [];
      public function __construct(array $include) { $this->include = $include; }
      public function want($kind) { return $kind === '' || !$this->include || in_array($kind, $this->include, true); }
    };
    // Moodle lists what its gzipped backups hold; one without the list is taken to hold what it names
    if (($texts['.ARCHIVE_INDEX'] ?? '') !== '') { $st->held = []; foreach (explode("\n", $texts['.ARCHIVE_INDEX']) as $line) { $st->held[explode("\t", $line)[0]] = true; } }
    $st->index = self::readFiles($texts['files.xml'] ?? '');
    $st->bank = self::readBank($st->want('quiz') ? ($texts['questions.xml'] ?? '') : '');
    $texts = [];
    $st->oldSite = self::lower(preg_replace('/^https?:/i', '', $course['wwwroot']));
    $counts = array_fill_keys(self::KINDS, 0);
    $skipped = [];
    foreach ($course['activities'] as $a) {
      if ($a->mod !== 'subsection' || !$a->node) {
        if ($a->mod === 'forum' && $a->node && self::val($a->node, 'type') === 'news') { self::bump($skipped, 'announcement'); continue; }
        if (!isset(self::MODULES[$a->mod]) || !$a->node) { self::bump($skipped, self::nameOf($a->mod)); continue; }
        if (self::MODULES[$a->mod] !== '') { $counts[self::MODULES[$a->mod]]++; }
      }
      $st->bySection[$a->section][] = $a;
    }
    // activities with no section of their own in the file: a backup of one activity
    $known = [];
    foreach ($course['sections'] as $s) { $known[$s->id] = true; }
    $loose = array_values(array_filter($course['activities'], function ($a) use ($known, $st) { return !isset($known[$a->section]) && in_array($a, $st->bySection[$a->section] ?? [], true); }));
    if ($loose) { array_unshift($course['sections'], (object) ['id' => -1, 'number' => 0, 'title' => '', 'node' => null, 'order' => [], 'hidden' => false, 'held' => false, 'owner' => 0]); $st->bySection[-1] = $loose; }
    $st->course = $course;

    $top = array_values(array_filter($course['sections'], function ($s) use ($course) { return !$s->owner || !self::firstOf($course['activities'], function ($a) use ($s) { return $a->mod === 'subsection' && $a->own === $s->owner; }); }));
    foreach ($top as $i => $s) { self::place($s, null, false, $i === 0 && $s->number === 0, $st); }
    if (!$st->items) { return ['error' => 'the backup has no pages to import']; }

    // content last, once every page has its address
    foreach ($st->work as list($item, $make)) { $html = $make(); $item->content = $html !== '' ? $html : '<p></p>'; }
    $title = $course['title'] !== '' ? $course['title'] : self::trim(preg_replace('/\.mbz$/Di', '', (string) $name));
    $out = ['title' => $title !== '' ? $title : 'Imported course', 'items' => array_map(function ($x) { return (array) $x; }, $st->items)];
    if ($st->list) { $out['files'] = $st->list; }
    if ($course['summary'] !== '') { $out['site'] = ['description' => $course['summary']]; }
    if ($st->truncated) { $out['truncated'] = true; }
    $map = function ($m) { return (object) self::sorted($m); };
    $out['stats'] = ['release' => $course['release'], 'kinds' => $counts, 'files' => count($st->list), 'unpublished' => $st->unpublished, 'links' => $st->links, 'questions' => ['converted' => $st->questions['converted'], 'unconverted' => $map($st->questions['unconverted']), 'random' => $st->questions['random'], 'missing' => $st->questions['missing'], 'unused' => $st->want('quiz') ? max(0, $st->bank->count - count($st->usedQuestions)) : 0], 'skipped' => $map($skipped), 'refused' => $map($st->refused)];
    if ($st->markdown) { $out['stats']['markdown'] = $st->markdown; }
    if ($course['people']) { $out['stats']['people'] = true; }
    return $out;
  }
  private static function sorted($map) { ksort($map, SORT_STRING); return $map; }
  private static function byText($a, $b) { return strcmp($a, $b); }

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

  /** An import counted: [title, kinds => [<kind> => count (those present), files], selectable, outline, warnings?], or the error. */
  public static function inspectOf($out) {
    if (!$out || isset($out['error'])) { return $out; }
    $s = $out['stats'];
    $kinds = array_filter($s['kinds']);
    $selectable = array_keys($kinds);
    $kinds['files'] = $s['files'];
    $warnings = [];
    if (!empty($s['people'])) { $warnings[] = 'the backup holds details of people (names, submissions, posts, grades); none of them are imported'; }
    if (!empty($out['truncated'])) { $warnings[] = 'only the first ' . self::MAX_PAGES . ' pages are imported'; }
    if ($s['unpublished']) { $warnings[] = "what was hidden from students, or open only to some of them or at some time, comes in unpublished: hidden from visitors, but still in the site's files, so delete what must stay secret ({$s['unpublished']})"; }
    foreach ((array) $s['skipped'] as $k => $n) { $warnings[] = "not imported: $k ($n)"; }
    if ($s['questions']['random']) { $warnings[] = "questions a quiz drew at random are now the same for everyone, the first ones of their category ({$s['questions']['random']})"; }
    foreach ((array) $s['questions']['unconverted'] as $k => $n) { $warnings[] = "not converted: question type $k ($n)"; }
    if ($s['questions']['missing']) { $warnings[] = "questions a quiz names are not in the backup ({$s['questions']['missing']})"; }
    if ($s['questions']['unused']) { $warnings[] = "questions in the question bank that no quiz uses are left out ({$s['questions']['unused']})"; }
    foreach ((array) $s['refused'] as $k => $n) { $warnings[] = "files of a type HAX does not take: .$k ($n)"; }
    if ($s['links']['missingFiles']) { $warnings[] = "files the course links to are missing ({$s['links']['missingFiles']})"; }
    if ($s['links']['unresolved']) { $warnings[] = "links with nowhere to go become text ({$s['links']['unresolved']})"; }
    if ($s['links']['oldSite']) { $warnings[] = "links that still go to the old site ({$s['links']['oldSite']})"; }
    if (!empty($s['markdown'])) { $warnings[] = "text written in Markdown stays as it was typed ({$s['markdown']})"; }
    $result = ['title' => $out['title'], 'kinds' => $kinds, 'selectable' => $selectable, 'outline' => self::outlineOf($out['items'])];
    if ($warnings) { $result['warnings'] = $warnings; }
    return $result;
  }

  /** convert and inspect: read the backup and convert it. */
  private function runImport($ctx, $input) {
    $f = is_array($input['files'] ?? null) && count($input['files']) ? ($input['files'][0] ?? []) : null;
    if ($f === null) { return ['error' => 'a Moodle backup (.mbz) is required']; }
    $asked = is_array($input['include'] ?? null) ? $input['include'] : [];
    $include = array_values(array_intersect($asked, self::KINDS));
    if ($asked && !$include) { return ['error' => 'include names no kind a backup has (' . implode(', ', self::KINDS) . ')']; }
    // the text files the course is in; nothing about people (users.xml, roles.xml, gradebook.xml, comments, logs) is opened
    $match = '^(?:\.ARCHIVE_INDEX|moodle\.xml|moodle_backup\.xml|files\.xml|questions\.xml|course/course\.xml|sections/[^/]+/section\.xml|activities/[^/]+/(?:module|subsection|' . implode('|', array_keys(self::MODULES)) . ')\.xml)$';
    // one call: a gzipped backup is read from its start each time
    try { $texts = $ctx->archive->read($f, ['match' => $match, 'maxEntries' => self::MAX_ENTRIES]); } catch (\Throwable $e) { return ['error' => 'the file could not be read: ' . $e->getMessage()]; }
    return self::convert($texts, (string) ($f['name'] ?? ''), $include);
  }

  /**
   * Implements contract import.platform, operation convert (dispatch: chosen).
   *
   * Turns a Moodle course backup into pages: each section a page, with its labels, links and files in it, and its pages, books, lessons, glossaries, assignments, forums and quizzes under it, in the course's order. Quiz questions become HAX question elements. What students could not see, or could only under conditions, comes in unpublished. Nothing people did in the course is read. The files the pages use are listed for core to copy from the backup.
   *
   * @param object $ctx    Platform context (spec/13); archive->read reads the backup's XML, whether it is a gzipped tar or a zip.
   * @param array  $input  [files => [[name, data (base64)] or [name, upload, size]], include? => [kinds]] with one .mbz.
   * @return array  [title, items, files?, site?, truncated?, stats] or [error].
   */
  public function importPlatformConvert($ctx, $input) {
    return $this->runImport($ctx, $input);
  }

  /**
   * Implements contract import.platform, operation inspect.
   *
   * Converts the backup the same way convert does and counts what would come over: pages of each kind and files, the outline of titles, and what is left out or comes in unpublished, so a screen can show it before importing. No page content comes back.
   *
   * @param object $ctx    Platform context (spec/13), as for convert.
   * @param array  $input  The same input as convert.
   * @return array  [title, kinds => [<kind> => count, files], selectable => [kinds], outline => [[title, children?]], warnings?] or [error].
   */
  public function importPlatformInspect($ctx, $input) {
    return self::inspectOf($this->runImport($ctx, $input));
  }
}
