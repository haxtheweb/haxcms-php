<?php
// Notion export importer (PHP). Mirrors src/nodejs/index.js: same tree, same rules, identical results.
// Reads the zip Notion makes (HTML, or Markdown & CSV) through ctx->archive as data. Pages are read into a tree and written
// out again as HTML and HAX elements of this file's own making, so nothing else in an export (styles, scripts, people's
// comments) can reach a site. Markdown goes through core's converter first.
class ImporterNotionExportPlugin {
  const MAX_PAGES = 2000;
  const MAX_ENTRIES = 50000;
  // how deep pages stand in one another
  const MAX_NESTING = 20;
  // the zips Notion splits one export into
  const MAX_PARTS = 50;
  const FILE_TYPES = '/\.(jpg|jpeg|png|gif|webp|mp4|webm|mov|mp3|pdf|csv|ppt|pptx|xls|xlsx|doc|docx|rtf|txt|vtt)$/Di';
  const TAG_NAME = '/^(\/?)([A-Za-z][A-Za-z0-9-]*)/';
  const ID = '/^(.*?) ?([0-9a-f]{32})$/Ds';
  const PAGE = '/\.(md|html)$/Di';
  const MATH = '/\x{E000}([0-9]{1,6})\x{E001}/u';
  const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input', 'link', 'meta', 'source', 'track', 'wbr'];
  // elements that hold no text of the page: skipped to their end
  const SKIPPED = ['script', 'style', 'noscript', 'template', 'textarea', 'svg', 'object', 'title'];
  const MAX_DEPTH = 100;
  const INLINE = ['strong' => 'strong', 'b' => 'strong', 'em' => 'em', 'i' => 'em', 'del' => 'del', 's' => 'del', 'strike' => 'del', 'u' => 'u', 'code' => 'code', 'sub' => 'sub', 'sup' => 'sup', 'kbd' => 'kbd', 'small' => 'small', 'q' => 'q', 'cite' => 'cite', 'abbr' => 'abbr'];
  const BLOCK = ['address', 'article', 'aside', 'audio', 'blockquote', 'body', 'center', 'dd', 'details', 'div', 'dl', 'dt', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'html', 'iframe', 'img', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'ul', 'video'];
  const WRAPPERS = ['address', 'article', 'body', 'center', 'div', 'footer', 'form', 'header', 'html', 'main', 'section'];
  const MONTHS = ['january', 'february', 'march', 'april', 'may', 'june', 'july', 'august', 'september', 'october', 'november', 'december'];
  const CREATED = '/^(?:created|created time|created at|date created)$/Di';
  const EDITED = '/^(?:edited|last edited|last edited time|edited at|updated at)$/Di';
  const BY = '/^(?:created by|last edited by|edited by)$/Di';
  const FORMAT = 'in Notion, choose Export, then HTML or Markdown & CSV';
  const NAMED = ['amp' => '&', 'lt' => '<', 'gt' => '>', 'quot' => '"', 'apos' => "'", 'nbsp' => "\u{a0}", 'hellip' => "\u{2026}", 'ndash' => "\u{2013}", 'mdash' => "\u{2014}", 'lsquo' => "\u{2018}", 'rsquo' => "\u{2019}", 'ldquo' => "\u{201c}", 'rdquo' => "\u{201d}", 'copy' => "\u{a9}", 'reg' => "\u{ae}", 'trade' => "\u{2122}", 'eacute' => "\u{e9}"];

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
  // a pattern whose \s is the space JavaScript's is: PCRE's own knows two characters more, and lacks one
  const SPACE = '\t\n\x0B\f\r \x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';
  private static $patterns = [];
  private static function re($body, $flags = '') {
    return self::$patterns["$flags $body"] ?? (self::$patterns["$flags $body"] = '/' . preg_replace_callback('/\\\\s|\\\\S|\\\\.|\\[\\^?|\\]/s', (function () {
      $in = false;
      return function ($m) use (&$in) {
        if ($m[0] === '\\s') { return $in ? self::SPACE : '[' . self::SPACE . ']'; }
        if ($m[0] === '\\S') { return '[^' . self::SPACE . ']'; }
        if ($m[0][0] === '[') { if ($in) { return $m[0]; } $in = true; } elseif ($m[0] === ']') { $in = false; }
        return $m[0];
      };
    })(), $body) . '/u' . $flags);
  }
  private static function trim($s) { return (string) preg_replace(self::re('^\s++|(?<!\s)\s++$', 'D'), '', (string) $s); }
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
  private static function escAttr($v) { return str_replace(['&', '<', '>', '"'], ['&amp;', '&lt;', '&gt;', '&quot;'], (string) $v); }
  private static function escText($v) { return str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], (string) $v); }
  private static function bump(&$map, $key, $n = 1) { $map[$key] = ($map[$key] ?? 0) + $n; }
  // percent-decoding that leaves what is not valid UTF-8 as it was
  private static function unescapePath($p) {
    if (preg_match('/%(?![0-9A-Fa-f]{2})/', $p)) { return $p; }
    $d = rawurldecode($p);
    return preg_match('//u', $d) === 1 ? $d : $p;
  }
  /** The last part of a page's address: as HAXCMS.cleanTitle, without outer dashes; "" when nothing is left of it. */
  private static function slugify($s) { return substr(trim(preg_replace('/[^a-z0-9_]+/', '-', self::lower($s)), '-'), 0, 80); }
  private static function attr($attrs, $name) {
    if (!preg_match(self::re('(?:^|\s)' . $name . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')', 'i'), $attrs, $m, PREG_UNMATCHED_AS_NULL)) { return ''; }
    return self::decode($m[1] !== null ? $m[1] : $m[2]);
  }

  // ---- names in the archive ----

  /** A file or folder name without the id Notion ends it with: [title, id] (id '' when it has none). */
  private static function nameOf($name) { $s = self::trim($name); return preg_match(self::ID, $s, $m) ? [self::trim($m[1]), $m[2]] : [$s, '']; }
  private static function dirOf($path) { $i = strrpos($path, '/'); return $i === false ? '' : substr($path, 0, $i); }
  private static function baseOf($path) { $i = strrpos($path, '/'); return $i === false ? $path : substr($path, $i + 1); }
  /** A path without "." and ".." parts; '' when it climbs out of the archive. */
  private static function normalize($path) {
    $out = [];
    foreach (explode('/', $path) as $part) {
      if ($part === '' || $part === '.') { continue; }
      if ($part !== '..') { $out[] = $part; } elseif ($out) { array_pop($out); } else { return ''; }
    }
    return implode('/', $out);
  }
  // what a Mac's Finder and other tools add to a zip
  private static function isNoise($path) { foreach (explode('/', $path) as $part) { if ($part === '__MACOSX' || ($part !== '' && $part[0] === '.')) { return true; } } return false; }
  // titles in the order a person would file them: case aside, and "Week 2" before "Week 10"
  private static function sortKey($s) { return preg_replace_callback('/[0-9]{1,12}/', function ($d) { return str_pad($d[0], 12, '0', STR_PAD_LEFT); }, self::lower($s)); }

  // ---- HTML as a tree ----
  // Only what `flow` and `inline` write comes out of it: known elements, with attributes made here. Whatever else a file
  // holds (scripts, styles, handlers, classes) is never copied.

  private static function node($n, $a) { $x = new \stdClass(); $x->n = $n; $x->a = $a; $x->c = $n === '' ? '' : ' ' . self::lower(self::attr($a, 'class')) . ' '; $x->t = ''; $x->k = []; return $x; }
  private static function parseHtml($s) {
    $root = self::node('#root', '');
    $stack = [['#root', $root]];
    $lower = strtolower($s);
    $len = strlen($s);
    $say = function ($t) use (&$stack) {
      if ($t === '') { return; }
      $holder = $stack[count($stack) - 1][1];
      $last = $holder->k ? $holder->k[count($holder->k) - 1] : null;
      if ($last && $last->n === '') { $last->t .= $t; } else { $x = self::node('', ''); $x->t = $t; $holder->k[] = $x; }
    };
    $i = 0;
    while ($i < $len) {
      $lt = strpos($s, '<', $i);
      if ($lt === false) { $say(substr($s, $i)); break; }
      $say(substr($s, $i, $lt - $i));
      if (substr($s, $lt, 4) === '<!--') { $end = $lt + 4 > $len ? false : strpos($s, '-->', $lt + 4); $i = $end === false ? $len : $end + 3; continue; }
      if (in_array(substr($s, $lt, 2), ['<!', '<?'], true)) { $end = strpos($s, '>', $lt); $i = $end === false ? $len : $end + 1; continue; }
      $found = preg_match(self::TAG_NAME, substr($s, $lt + 1, 64), $m);
      $gt = $found ? self::tagEnd($s, $lt) : -2;
      if ($gt === -2) { $say('&lt;'); $i = $lt + 1; continue; }
      if ($gt < 0) { break; }
      $name = strtolower($m[2]);
      $i = $gt + 1;
      if ($m[1] !== '') {
        $at = count($stack) - 1;
        while ($at > 0 && $stack[$at][0] !== $name) { $at--; }
        if ($at > 0) { array_splice($stack, $at); }
        continue;
      }
      $alone = $s[$gt - 1] === '/';
      if (in_array($name, self::SKIPPED, true)) {
        if ($alone) { continue; }
        $close = $i > $len ? false : strpos($lower, "</$name", $i);
        $end = $close === false ? false : strpos($s, '>', $close);
        $i = $end === false ? $len : $end + 1;
        continue;
      }
      $from = $lt + 1 + strlen($name);
      $x = self::node($name, (string) substr($s, $from, max(0, ($alone ? $gt - 1 : $gt) - $from)));
      $holder = $stack[count($stack) - 1][1];
      $holder->k[] = $x;
      // past the limit what is nested deeper stands beside it instead
      if (!$alone && !in_array($name, self::VOID, true)) { $stack[] = [$name, count($stack) > self::MAX_DEPTH ? $holder : $x]; }
    }
    return $root;
  }
  private static function has($node, $name) { return strpos($node->c, " $name ") !== false; }
  /** The first element under $node that $test is true for, in document order, or null. */
  private static function find($node, callable $test) {
    foreach ($node->k as $k) { if ($test($k)) { return $k; } $deep = self::find($k, $test); if ($deep) { return $deep; } }
    return null;
  }
  private static function findAll($node, callable $test) {
    $out = [];
    foreach ($node->k as $k) { if ($test($k)) { $out[] = $k; } else { array_push($out, ...self::findAll($k, $test)); } }
    return $out;
  }
  private static function named(...$names) { return function ($k) use ($names) { return in_array($k->n, $names, true); }; }
  private static function classed($name) { return function ($k) use ($name) { return self::has($k, $name); }; }
  private static function kid($node, $name) { foreach ($node->k as $k) { if ($k->n === $name) { return $k; } } return null; }
  private static function isIcon($node) { return preg_match('/ (?:[a-z-]*-)?icon /', $node->c) === 1 || ($node->n === 'img' && (self::has($node, 'page-cover-image') || preg_match('/^https?:\/\/(?:www\.)?notion\.(?:so|com)\/icons\//i', self::attr($node->a, 'src')) === 1)); }
  private static function isPicture($k) { return $k->n === 'img' && !self::isIcon($k); }
  private static function isPeople($node) { return preg_match('/[ -](?:comments?|discussions?)[ -]/', $node->c) === 1; }
  private static function isMath($node) { return self::has($node, 'katex') || self::has($node, 'notion-text-equation-token') || self::has($node, 'equation'); }
  /** The formula of an equation, as the escaped text it is in the file. */
  private static function texOf($node) { $a = self::find($node, self::named('annotation')); return $a ? self::trim(self::rawText($a)) : ''; }
  private static function rawText($node) { return $node->n === '' ? $node->t : ($node->n === 'br' ? "\n" : implode('', array_map([self::class, 'rawText'], $node->k))); }
  private static function unmath($s, $st) { return preg_replace_callback(self::MATH, function ($m) use ($st) { return $st->math[(int) $m[1]] ?? ''; }, $s); }
  /** What a person reads of a node, as plain text. */
  private static function wordsOf($node, $st) {
    $read = function ($k) use (&$read) { return $k->n === '' ? self::decode($k->t) : (self::isIcon($k) || self::isPeople($k) ? '' : (self::isMath($k) ? self::decode(self::texOf($k)) : ($k->n === 'br' ? ' ' : implode('', array_map($read, $k->k))))); };
    return self::clip(self::unmath($read($node), $st));
  }

  /** The address of a YouTube or Vimeo video, else null. */
  private static function videoOf($value) {
    $v = self::trim($value);
    if (preg_match(self::re('^(?:https?:)?\/\/(?:www\.|m\.)?(?:youtube(?:-nocookie)?\.com\/(?:watch\?(?:[^#\s]*&)?v=|embed\/|shorts\/|v\/)|youtu\.be\/)([A-Za-z0-9_-]{6,20})', 'i'), $v, $m)) { return "https://www.youtube.com/watch?v={$m[1]}"; }
    return preg_match('/^(?:https?:)?\/\/(?:www\.|player\.)?vimeo\.com\/(?:video\/)?([0-9]{5,12})/i', $v, $m) ? "https://vimeo.com/{$m[1]}" : null;
  }

  // ---- files and links ----

  /** The new site's path for a file of the archive, which joins the list core copies; null for a kind HAX does not take. */
  private static function fileAt($path, $st) {
    if (array_key_exists($path, $st->taken)) { return $st->taken[$path]; }
    $name = self::baseOf($path);
    if (!preg_match(self::FILE_TYPES, $name, $m)) {
      self::bump($st->refused, preg_match('/\.([A-Za-z0-9]{0,5}[A-Za-z][A-Za-z0-9]{0,5})$/D', $name, $ext) ? strtolower($ext[1]) : 'unknown');
      $st->taken[$path] = null;
      return null;
    }
    $ext = strtolower($m[0]);
    $clean = substr(rtrim(ltrim(preg_replace('/[^A-Za-z0-9._-]+/', '-', substr($name, 0, strlen($name) - strlen($ext))), '.-'), '.-'), 0, 80);
    if ($clean === '') { $clean = 'file'; }
    $out = "files/$clean$ext";
    for ($i = 2; isset($st->paths[strtolower($out)]); $i++) { $out = "files/$clean-$i$ext"; }
    $st->paths[strtolower($out)] = true;
    $st->taken[$path] = $out;
    $st->list[] = ['path' => $out] + $st->files[$path];
    return $out;
  }
  private static function unitHref($unit) { $at = $unit ? ($unit->item ?? ($unit->shownOn ? $unit->shownOn->item : null)) : null; return $at ? $at['slug'] : null; }
  /** The page or database an address of the export leads to, or null: [unit, null] or [null, file]. */
  private static function targetOf($value, $dir, $st) {
    $v = self::trim($value);
    if (preg_match('/^(?:https?:\/\/(?:[a-z0-9-]+\.)*notion\.(?:so|site|com))?\/(?:[^?#]*[\/-])?([0-9a-f]{32})(?:[?#].*)?$/Dis', $v, $m)) { $unit = $st->byId[strtolower($m[1])] ?? null; return $unit ? [$unit, null] : null; }
    if ($v === '' || preg_match('/^(?:[a-z][a-z0-9+.-]*:|\/|#)/i', $v)) { return null; }
    $clean = preg_replace('/[?#].*$/Ds', '', $v);
    // a name with percent signs of its own is written with them escaped, or, by some exports, as it is
    $named = [self::unescapePath($clean), $clean];
    // an address starts from the page's folder; the ones in a CSV file start from a folder above it
    for ($from = $dir; ; $from = self::dirOf($from)) {
      foreach ($named as $rest) {
        $path = self::normalize("$from/$rest");
        if ($path === '') { continue; }
        $unit = preg_match('/\.(?:md|html|csv)$/Di', $path) ? ($st->byPath[preg_replace('/\.[a-z]+$/Di', '', $path)] ?? null) : null;
        if ($unit) { return [$unit, null]; }
        if (isset($st->files[$path])) { return [null, $path]; }
      }
      if ($from === '') { break; }
    }
    $id = preg_match('/\.(?:md|html|csv)$/Di', $clean) ? self::nameOf(preg_replace('/\.[a-z]+$/Di', '', self::baseOf($named[0])))[1] : '';
    return $id !== '' && isset($st->byId[$id]) ? [$st->byId[$id], null] : null;
  }
  /** Where a link goes now: an address, or null when it has nowhere to go (it is counted, and its text stays). */
  private static function hrefOf($value, $page, $st) {
    $v = self::trim($value);
    if ($v === '' || $v[0] === '#') { return null; }
    $target = self::targetOf($v, $page->dir, $st);
    if ($target && $target[0]) { $href = self::unitHref($target[0]); if ($href) { $st->links['pages']++; return $href; } $st->links['unresolved']++; return null; }
    if ($target) { $file = self::fileAt($target[1], $st); if ($file) { $st->links['files']++; } return $file; }
    if (preg_match('/^(?:https?:)?\/\//i', $v)) { if (preg_match('/^(?:https?:)?\/\/(?:[a-z0-9-]+\.)*notion\.(?:so|site)(?:\/|$)/Di', $v)) { $st->links['notion']++; } return $v; }
    if (preg_match('/^(?:mailto|tel):/i', $v)) { return substr($v, -1) === ':' ? null : $v; }
    $st->links[preg_match('/^[^?#]*\.(?:md|html|csv)(?:[?#]|$)/Di', $v) || preg_match('/^[a-z][a-z0-9+.-]*:|^\//i', $v) ? 'unresolved' : 'missingFiles']++;
    return null;
  }
  private static function captionHtml($caption) { return $caption === '' ? '' : '<p>' . self::escText($caption) . '</p>'; }
  private static function picture($source, $alt, $caption) { return '<media-image source="' . self::escAttr($source) . '" alt="' . self::escAttr($alt) . '"' . ($caption !== '' ? ' caption="' . self::escAttr($caption) . '"' : '') . '></media-image>'; }
  /** A picture, player or link for a file or an address standing on its own. */
  private static function mediaHtml($value, $label, $caption, $page, $st) {
    $video = self::videoOf($value);
    if ($video) { return ['<video-player source="' . self::escAttr($video) . '"></video-player>', self::captionHtml($caption)]; }
    $href = self::hrefOf($value, $page, $st);
    if (!$href) { return [self::captionHtml($caption !== '' ? $caption : $label)]; }
    $ext = preg_match('/\.([a-z0-9]{2,5})$/Di', preg_replace('/[?#].*$/Ds', '', $href), $m) ? strtolower($m[1]) : '';
    if (in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) { if ($caption === '') { $st->silent++; } return [self::picture($href, $caption, $caption)]; }
    if (in_array($ext, ['mp4', 'webm', 'mov'], true)) { return ['<video-player source="' . self::escAttr($href) . '"></video-player>', self::captionHtml($caption)]; }
    if ($ext === 'mp3') { return ['<audio-player source="' . self::escAttr($href) . '"></audio-player>', self::captionHtml($caption)]; }
    return ['<p><a href="' . self::escAttr($href) . '">' . self::escText($label !== '' ? $label : $href) . '</a></p>', self::captionHtml($caption)];
  }
  private static function imageHtml($img, $caption, $page, $st) {
    $src = self::attr($img->a, 'src');
    // an exported picture's alternative text is its file name when nobody wrote one
    $alt = self::trim(self::unmath(self::attr($img->a, 'alt'), $st));
    $name = self::baseOf(self::unescapePath(preg_replace('/[?#].*$/Ds', '', $src)));
    if ($alt === $name || $alt === $src || $alt === preg_replace('/\.[a-z0-9]+$/Di', '', $name) || self::lower($alt) === 'untitled') { $alt = ''; }
    $target = self::targetOf($src, $page->dir, $st);
    $href = $target && $target[1] !== null ? self::fileAt($target[1], $st) : (preg_match('/^https?:\/\//i', self::trim($src)) ? self::trim($src) : null);
    if (!$href) { if (!$target) { $st->links['missingFiles']++; } return self::captionHtml($caption); }
    if ($alt === '' && $caption === '') { $st->silent++; }
    return self::picture($href, $alt !== '' ? $alt : $caption, $caption);
  }

  // ---- a page's content ----

  private static function isBlock($node) {
    return (in_array($node->n, self::BLOCK, true) && !self::isIcon($node) && !self::has($node, 'checkbox')) || ($node->n === 'a' && (self::has($node, 'bookmark') || (self::wordsBlank($node) && self::find($node, [self::class, 'isPicture']) !== null)));
  }
  // an element that only holds others: Notion puts one around nearly every block
  private static function isWrapper($node) {
    if (!in_array($node->n, self::WRAPPERS, true) || self::isPeople($node)) { return false; }
    foreach (['callout', 'column-list', 'collection-content', 'equation', 'table_of_contents'] as $c) { if (self::has($node, $c)) { return false; } }
    return true;
  }
  private static function wordsBlank($node) { return self::trim(str_replace('&nbsp;', ' ', self::rawText($node))) === ''; }
  private static function mathHtml($tex, $display) { return $tex === '' ? '' : '<lrn-math' . ($display ? ' mode="display"' : '') . ">$tex</lrn-math>"; }
  private static function textHtml($t, $st) { return preg_replace_callback(self::MATH, function ($m) use ($st) { return self::mathHtml(self::escText($st->math[(int) $m[1]] ?? ''), false); }, $t); }

  /** Text and what may stand in a line of it. */
  private static function inline(array $nodes, $page, $st) {
    $out = '';
    $last = null;
    foreach ($nodes as $k) {
      if ($k->n === '') { $out .= self::textHtml(in_array(substr($out, -4), ["\u{2610} ", "\u{2611} "], true) ? preg_replace(self::re('^\s+'), '', $k->t) : $k->t, $st); if (self::trim($k->t) !== '') { $last = null; } continue; }
      if (self::isPeople($k)) { $st->comments++; continue; }
      if (self::isIcon($k)) { continue; }
      // values picked from a list stand side by side with only a coloured background between them
      if ($last && ((self::has($k, 'selected-value') && self::has($last, 'selected-value')) || (self::has($k, 'user') && self::has($last, 'user')))) { $out .= ', '; }
      $last = $k;
      if (self::isMath($k)) { $out .= self::mathHtml(self::texOf($k), false); continue; }
      if ($k->n === 'br') { $out .= '<br>'; continue; }
      if (self::has($k, 'checkbox') || ($k->n === 'input' && self::lower(self::attr($k->a, 'type')) === 'checkbox')) { $out .= (self::has($k, 'checkbox-on') || preg_match(self::re('(?:^|\s)checked(?:\s|=|$)', 'Di'), $k->a) ? "\u{2611}" : "\u{2610}") . ' '; continue; }
      $inner = self::inline($k->k, $page, $st);
      if ($k->n === 'a') { $href = self::trim($inner) === '' ? null : self::hrefOf(self::attr($k->a, 'href'), $page, $st); $out .= $href ? '<a href="' . self::escAttr($href) . "\">$inner</a>" : $inner; continue; }
      if ($k->n === 'time') { $out .= preg_replace('/^@/', '', $inner); continue; }
      $tag = self::INLINE[$k->n] ?? '';
      if ($k->n === 'mark' && (strpos($k->c, ' highlight-') === false || strpos($k->c, '_background ') !== false)) { $tag = 'mark'; }
      if ($k->n === 'span' && stripos(self::attr($k->a, 'style'), 'border-bottom') !== false) { $tag = 'u'; }
      $out .= $tag !== '' && self::trim($inner) !== '' ? "<$tag>$inner</$tag>" : $inner;
    }
    return $out;
  }
  private static function isSeen($html) { return preg_match('/<(?:lrn-math|br)\b/', $html) === 1 || preg_match(self::re('(?:^|>)\s*[^\s<]'), str_replace('&nbsp;', ' ', $html)) === 1; }
  private static function headingOf($node) {
    if (preg_match('/^h([1-6])$/D', $node->n, $m)) { return (int) $m[1]; }
    // a heading that opens and closes is a details element with a large summary
    $summary = $node->n === 'details' ? self::kid($node, 'summary') : null;
    return $summary && preg_match(self::re('font-size:\s*(1\.875|1\.5|1\.25|1\.125)em', 'i'), self::attr($summary->a, 'style'), $m) ? ['1.875' => 1, '1.5' => 2, '1.25' => 3, '1.125' => 4][$m[1]] : 0;
  }
  private static function heading($level, $html, $page) { $n = min(6, max(2, $level + $page->shift)); return self::isSeen($html) ? "<h$n>" . self::trim($html) . "</h$n>" : ''; }

  /** The columns of a layout, whose own wrappers may stand between. */
  private static function columnsHtml($node, $page, $st) {
    $cols = [];
    foreach (self::findAll($node, self::classed('column')) as $k) {
      $width = preg_match(self::re('width:\s*([0-9]{1,3}(?:\.[0-9]{1,6})?)%', 'i'), self::attr($k->a, 'style'), $m) ? (float) $m[1] : 0.0;
      $blocks = self::flow($k->k, true, $page, $st);
      if ($blocks) { $cols[] = [$width, $blocks]; }
    }
    $n = count($cols);
    if ($n < 2 || $n > 6) { return array_merge([], ...array_column($cols, 1)); }
    $total = 0.0;
    foreach ($cols as $c) { $total += $c[0]; }
    $share = array_map(function ($c) use ($total) { return $total > 0 ? $c[0] / $total : 0; }, $cols);
    $layout = implode('-', array_fill(0, $n, '1'));
    if ($n === 2 && $total > 0) { $layout = $share[0] > 0.7 ? '3-1' : ($share[0] > 0.58 ? '2-1' : ($share[0] < 0.3 ? '1-3' : ($share[0] < 0.42 ? '1-2' : $layout))); }
    if ($n === 3) { foreach ($share as $i => $x) { if ($x > 0.43) { $layout = ['2-1-1', '1-2-1', '1-1-2'][$i]; break; } } }
    $out = '';
    foreach ($cols as $i => $c) { foreach ($c[1] as $b) { $out .= preg_replace('/^<([a-z0-9-]+)/', '$0 slot="col-' . ($i + 1) . '"', $b); } }
    return ["<grid-plate layout=\"$layout\">$out</grid-plate>"];
  }
  private static function solid(array $kids) { return array_values(array_filter($kids, function ($k) { return $k->n !== '' || self::trim($k->t) !== ''; })); }
  /** A cell's content; chips, people, files and relations in it have nothing but space between them. */
  private static function cellHtml($cell, $page, $st) {
    $kids = self::solid($cell->k);
    if (count($kids) === 1 && self::has($kids[0], 'checkbox')) { return self::has($kids[0], 'checkbox-on') ? 'Yes' : 'No'; } // as the CSV has it
    if (count($kids) > 1 && !array_filter($kids, function ($k) { return $k->n !== 'span' && $k->n !== 'a'; })) {
      return implode(', ', array_filter(array_map(function ($k) use ($page, $st) { return self::trim(self::inline([$k], $page, $st)); }, $kids), function ($x) { return $x !== ''; }));
    }
    return implode('', self::flow($cell->k, false, $page, $st));
  }
  private static function span($cell) { $out = ''; foreach (['colspan', 'rowspan'] as $name) { $v = self::attr($cell->a, $name); if (preg_match('/^[1-9][0-9]?$/D', $v) && $v !== '1') { $out .= " $name=\"$v\""; } } return $out; }
  private static function tableHtml($table, $page, $st) {
    $head = '';
    $body = '';
    $top = [];
    foreach (self::findAll($table, self::named('thead')) as $k) { array_push($top, ...self::findAll($k, self::named('tr'))); }
    foreach (self::findAll($table, self::named('tr')) as $tr) {
      $cells = self::findAll($tr, self::named('td', 'th'));
      if (!$cells) { continue; }
      $isHead = in_array($tr, $top, true) || ($head === '' && $body === '' && !array_filter($cells, function ($c) { return $c->n !== 'th'; }));
      $row = '';
      foreach ($cells as $c) { $row .= ($isHead ? '<th scope="col"' . self::span($c) . '>' : ($c->n === 'th' ? '<th scope="row"' . self::span($c) . '>' : '<td' . self::span($c) . '>')) . self::cellHtml($c, $page, $st) . ($isHead || $c->n === 'th' ? '</th>' : '</td>'); }
      if ($isHead) { $head .= "<tr>$row</tr>"; } else { $body .= "<tr>$row</tr>"; }
    }
    if ($head === '' && $body === '') { return ''; }
    return '<table>' . ($head !== '' ? "<thead>$head</thead>" : '') . ($body !== '' ? "<tbody>$body</tbody>" : '') . '</table>';
  }
  private static function captionOf($node, $st) { $c = self::kid($node, 'figcaption'); return $c ? self::wordsOf($c, $st) : ''; }
  /** A callout: its icon, when it is a character, starts its first line. */
  private static function callout(array $kids, $page, $st) {
    $mark = count($kids) > 1 && $kids[0]->n === 'div' ? self::find($kids[0], [self::class, 'isIcon']) : null;
    $icon = $mark ? self::clip(self::decode(self::rawText($mark))) : '';
    $blocks = self::flow($mark ? array_slice($kids, 1) : $kids, true, $page, $st);
    if ($icon !== '') { if ($blocks && strncmp($blocks[0], '<p>', 3) === 0) { $blocks[0] = '<p>' . self::escText($icon) . ' ' . substr($blocks[0], 3); } else { array_unshift($blocks, '<p>' . self::escText($icon) . '</p>'); } }
    return $blocks ? ['<stop-note status="note">' . implode('', $blocks) . '</stop-note>'] : [];
  }
  private static function titleHtml($title) { return $title === '' ? '' : '<p><strong>' . self::escText($title) . '</strong></p>'; }
  /** A database whose table stands in a page because it has no pages of its own: its table, once; else null. */
  private static function shownHere($value, $page, $st) {
    $target = self::targetOf($value, $page->dir, $st);
    $unit = $target ? $target[0] : null;
    if (!$unit || $unit->shownOn !== $page || $unit->shown) { return null; }
    $unit->shown = true;
    return [self::titleHtml($unit->title), self::databaseTable($unit, $st)];
  }
  /** The only link of a paragraph or figure, when it holds nothing else a person sees. */
  private static function loneLink($node) { $kids = self::solid($node->k); return count($kids) === 1 && $kids[0]->n === 'a' ? $kids[0] : null; }

  private static function block($node, $page, $st) {
    $n = $node->n;
    if (self::isPeople($node)) { $st->comments++; return []; }
    if (self::has($node, 'table_of_contents')) { return []; } // the site has its own
    if (self::has($node, 'equation')) { return [self::mathHtml(self::texOf($node), true)]; }
    if (self::has($node, 'column-list')) { return self::columnsHtml($node, $page, $st); }
    $level = self::headingOf($node);
    if ($level && $n !== 'details') { return [self::heading($level, self::inline($node->k, $page, $st), $page)]; }
    if ($n === 'p') {
      $lone = self::loneLink($node);
      if ($lone && !self::find($lone, self::named('img'))) {
        $value = self::attr($lone->a, 'href');
        $table = self::shownHere($value, $page, $st);
        if ($table) { return $table; }
        $label = self::wordsOf($lone, $st);
        $target = self::targetOf($value, $page->dir, $st);
        if (($target && $target[1] !== null) || (self::videoOf($value) && $label === self::trim($value))) { return self::mediaHtml($value, $label, '', $page, $st); }
      }
      $words = self::wordsOf($node, $st);
      if (preg_match(self::re('^\s*\x{E000}([0-9]{1,6})\x{E001}\s*$', 'D'), self::rawText($node), $only) && !empty($st->display[(int) $only[1]])) { return [self::mathHtml(self::escText($st->math[(int) $only[1]]), true)]; }
      return $words === '' && !self::find($node, [self::class, 'isBlock']) && !self::find($node, [self::class, 'isMath']) ? [] : self::flow($node->k, true, $page, $st);
    }
    if ($n === 'hr') { return ['<hr>']; }
    if ($n === 'pre') {
      $code = self::find($node, self::named('code')) ?? $node;
      $lang = preg_match(self::re('(?:^|\s)lang(?:uage)?-([A-Za-z0-9+#.-]+)$', 'D'), self::trim(self::attr($code->a, 'class')), $m) ? ' class="language-' . self::escAttr(strtolower($m[1])) . '"' : '';
      $text = preg_replace(self::re('(?<!\s)\s++$', 'D'), '', preg_replace('/^\n/', '', self::rawText($node)));
      return self::trim($text) === '' ? [] : ["<pre><code$lang>$text</code></pre>"];
    }
    if ($n === 'blockquote') { $inner = implode('', self::flow($node->k, true, $page, $st)); return $inner === '' ? [] : ["<blockquote>$inner</blockquote>"]; }
    if ($n === 'table') { return [self::tableHtml($node, $page, $st)]; }
    if ($n === 'details') {
      $summary = self::kid($node, 'summary');
      $rest = self::flow(array_values(array_filter($node->k, function ($k) use ($summary) { return $k !== $summary; })), true, $page, $st);
      if ($level) { return array_merge([self::heading($level, self::inline($summary->k, $page, $st), $page)], $rest); }
      $title = $summary ? self::wordsOf($summary, $st) : '';
      if (!$rest) { return [self::captionHtml($title)]; }
      return ['<a11y-collapse heading="' . self::escAttr($title !== '' ? $title : 'Details') . '" heading-button>' . implode('', $rest) . '</a11y-collapse>'];
    }
    if ($n === 'aside' || self::has($node, 'callout')) { return self::callout(self::solid($node->k), $page, $st); }
    if ($n === 'img') { return [self::imageHtml($node, '', $page, $st)]; }
    if ($n === 'video' || $n === 'audio') {
      $from = self::attr($node->a, 'src');
      if ($from === '') { $from = self::attr((self::find($node, self::named('source')) ?? $node)->a, 'src'); }
      return $from === '' ? [] : self::mediaHtml($from, '', '', $page, $st);
    }
    if ($n === 'iframe') { $src = self::attr($node->a, 'src'); return preg_match('/^https?:\/\//i', self::trim($src)) ? self::mediaHtml($src, $src, '', $page, $st) : []; }
    if ($n === 'a' || ($n === 'figure' && self::find($node, self::classed('bookmark')))) {
      $link = $n === 'a' ? $node : self::find($node, self::classed('bookmark'));
      $image = $n === 'a' ? self::find($node, [self::class, 'isPicture']) : null;
      if ($image && !self::has($link, 'bookmark')) { return [self::imageHtml($image, '', $page, $st)]; }
      list($title, $about) = array_map(function ($name) use ($link, $st) { $at = self::find($link, self::classed($name)); return $at ? self::wordsOf($at, $st) : ''; }, ['bookmark-title', 'bookmark-description']);
      $value = self::attr($link->a, 'href');
      return array_merge(self::mediaHtml($value, $title !== '' ? $title : self::trim($value), '', $page, $st), [self::captionHtml($about), self::captionHtml($n === 'figure' ? self::captionOf($node, $st) : '')]);
    }
    if ($n === 'figure') {
      $caption = self::captionOf($node, $st);
      $image = self::find($node, [self::class, 'isPicture']);
      if ($image) { return [self::imageHtml($image, $caption, $page, $st)]; }
      $link = self::find($node, self::named('a'));
      if ($link) {
        $value = self::attr($link->a, 'href');
        $label = self::wordsOf($link, $st);
        $target = self::targetOf($value, $page->dir, $st);
        if ($target && $target[0]) { return self::shownHere($value, $page, $st) ?? ['<p>' . self::inline([$link], $page, $st) . '</p>', self::captionHtml($caption)]; }
        return self::mediaHtml($value, $label, $caption, $page, $st);
      }
      return array_merge(self::flow(array_values(array_filter($node->k, function ($k) { return $k->n !== 'figcaption'; })), true, $page, $st), [self::captionHtml($caption)]);
    }
    if (self::has($node, 'collection-content')) {
      // a database shown in a page: its name, then its table, or a link to the file it was saved as
      $title = self::find($node, self::classed('collection-title'));
      $table = self::find($node, self::named('table'));
      $link = $table ? null : self::find($node, self::named('a'));
      $shown = $link ? self::shownHere(self::attr($link->a, 'href'), $page, $st) : null;
      if ($shown) { return $shown; }
      return [self::titleHtml($title ? self::wordsOf($title, $st) : ''), $table ? self::tableHtml($table, $page, $st) : ($link ? '<p>' . self::inline([$link], $page, $st) . '</p>' : '')];
    }
    return self::flow($node->k, true, $page, $st);
  }

  /** One list item, or a to-do with its box. */
  private static function listItem($li, $page, $st) {
    $html = implode('', self::flow($li->k, false, $page, $st));
    if ($page->md) { $html = preg_replace_callback(self::re('^(\s*(?:<p>)?)\[([ xX])\]\s+'), function ($m) { return $m[1] . ($m[2] === ' ' ? "\u{2610}" : "\u{2611}") . ' '; }, $html); }
    return self::trim($html) === '' ? '' : "<li>$html</li>";
  }
  /**
   * The blocks in $nodes, each one element (or, with $wrap false, as in a list item or a cell, text as well). Text
   * between blocks becomes a paragraph. Notion writes every list item as a list of its own, so lists that follow one
   * another are one.
   */
  private static function flow(array $nodes, $wrap, $page, $st) {
    $at = new class { /** @var array */ public $out = []; /** @var array */ public $run = []; /** @var array|null */ public $list = null; };
    $endList = function () use ($at) { if ($at->list && $at->list['items'] !== '') { $at->out[] = "<{$at->list['n']}" . ($at->list['n'] === 'ol' && $at->list['start'] !== 1 ? " start=\"{$at->list['start']}\"" : '') . ">{$at->list['items']}</{$at->list['n']}>"; } $at->list = null; };
    $endRun = function () use ($at, $endList, $wrap, $page, $st) {
      if (!$at->run) { return; }
      $html = preg_replace(self::re('^(?:\s|<br>)++|(?<!\s|<br>)(?:\s|<br>)++$', 'D'), '', self::inline($at->run, $page, $st));
      $at->run = [];
      if (!self::isSeen($html)) { return; }
      $endList();
      $at->out[] = $wrap || $at->out ? "<p>$html</p>" : $html;
    };
    $walk = function (array $kids) use (&$walk, $at, $endList, $endRun, $page, $st) {
      foreach ($kids as $k) {
        if (!self::isBlock($k)) {
          // an inline element with a block in it (a link around a picture and words, say) is opened up
          if ($k->n !== '' && !self::isMath($k) && !self::isPeople($k) && self::find($k, [self::class, 'isBlock'])) { $walk($k->k); continue; }
          $at->run[] = $k;
          continue;
        }
        $endRun();
        if (self::isWrapper($k)) { $walk($k->k); $endRun(); continue; }
        if ($k->n === 'ul' || $k->n === 'ol') {
          $items = self::findAll($k, self::named('li'));
          if (self::has($k, 'toggle')) { $endList(); foreach ($items as $li) { array_push($at->out, ...self::flow($li->k, true, $page, $st)); } continue; }
          $start = $k->n === 'ol' && preg_match('/^[0-9]{1,6}$/D', self::attr($k->a, 'start'), $m) ? (int) $m[0] : 1;
          $kind = $k->n . (preg_match('/ (bulleted|numbered|to-do)-list /', $k->c, $m) ? $m[1] : '');
          $goesOn = $at->list && $kind !== $k->n && $at->list['kind'] === $kind && ($k->n === 'ul' || $start === $at->list['next']);
          if (!$goesOn) { $endList(); $at->list = ['n' => $k->n, 'kind' => $kind, 'start' => $start, 'next' => $start, 'items' => '']; }
          foreach ($items as $li) { $html = self::listItem($li, $page, $st); $at->list['next']++; $at->list['items'] .= $html; }
          continue;
        }
        $endList();
        array_push($at->out, ...self::block($k, $page, $st));
      }
    };
    $walk($nodes);
    $endRun();
    $endList();
    return array_values(array_filter($at->out, function ($x) { return $x !== ''; }));
  }
  private static function levelsIn($node, $least = 7) { foreach ($node->k as $k) { $level = self::headingOf($k); if ($level) { $least = min($least, $level); } $least = self::levelsIn($k, $least); } return $least; }
  /** A page's content below its title. The largest heading it uses becomes h2, since its title is the h1. */
  private static function contentHtml($root, $page, $st) { $page->shift = self::levelsIn($root) === 1 ? 1 : 0; return implode("\n", self::flow($root->k, true, $page, $st)); }

  // ---- Markdown ----

  /**
   * Markdown made ready for core's converter: callouts get the blank lines that let what is in them be read as Markdown,
   * and formulas are set aside ($st->math) so their underscores and backslashes stay. Code is left as it is.
   */
  private static function readyMarkdown($text, $st) {
    $out = [];
    $fence = '';
    $math = null;
    $keep = function ($tex, $display) use ($st) { $st->math[] = $tex; $st->display[] = $display; return "\u{E000}" . (count($st->math) - 1) . "\u{E001}"; };
    foreach (explode("\n", $text) as $line) {
      $bare = self::trim($line);
      if ($math === null && preg_match('/^(`{3,}|~{3,})/', $bare, $mark) && ($fence === '' || ($mark[1][0] === $fence[0] && strlen($mark[1]) >= strlen($fence) && $bare === $mark[1]))) { $fence = $fence === '' ? $mark[1] : ''; $out[] = $line; continue; }
      if ($fence !== '') { $out[] = $line; continue; }
      preg_match('/^[ \t]*/', $line, $indent);
      if ($math !== null) { if ($bare === '$$') { array_push($out, '', $indent[0] . $keep(self::trim(implode("\n", $math)), true), ''); $math = null; } else { $math[] = $line; } continue; }
      if ($bare === '$$') { $math = []; continue; }
      if (preg_match('/^\$\$([^$]+)\$\$$/D', $bare, $whole)) { array_push($out, '', $indent[0] . $keep(self::trim($whole[1]), true), ''); continue; }
      if (preg_match('/^<\/?aside>$/Di', $bare)) { array_push($out, '', $line, ''); continue; }
      $parts = preg_split('/(`+[^`]+`+)/', $line, -1, PREG_SPLIT_DELIM_CAPTURE);
      foreach ($parts as $i => $part) {
        if ($i % 2) { continue; }
        $parts[$i] = preg_replace_callback(self::re('(?<![\\\\$0-9A-Za-z])\$(?![\s$])([^$\n]{1,500}?)(?<![\s\\\\])\$(?![0-9A-Za-z$])'), function ($m) use ($keep) { return preg_match('/[\\\\^_{}=]/', $m[1]) && strpos($m[1], '](') === false ? $keep($m[1], false) : $m[0]; }, $part);
      }
      $out[] = implode('', $parts);
    }
    if ($math !== null) { array_push($out, '$$', ...$math); }
    return implode("\n", $out);
  }
  private static function markdown($ctx, $text) {
    if (self::trim($text) === '') { return ''; }
    $r = $ctx->contracts->call('import.file', 'convert', ['name' => 'page.md', 'data' => base64_encode("\n" . $text)]);
    if (!is_array($r) || !is_string($r['html'] ?? null)) { throw new \Exception('markdown could not be converted: ' . ((is_array($r) && !empty($r['error'])) ? $r['error'] : 'no result')); }
    return $r['html'];
  }

  // ---- databases ----

  /** A CSV file as rows of cells; a quoted cell may hold line breaks. */
  private static function readCsv($text) {
    $rows = [];
    $row = [];
    $cell = '';
    $i = 0;
    $len = strlen($text);
    while ($i < $len) {
      $c = $text[$i];
      if ($c === '"' && $cell === '') {
        $end = $i + 1;
        while (true) { $at = $end > $len ? false : strpos($text, '"', $end); $end = $at === false ? $len : $at; if ($end + 1 < $len && $text[$end + 1] === '"') { $end += 2; continue; } break; }
        $cell = str_replace('""', '"', (string) substr($text, $i + 1, max(0, $end - $i - 1)));
        $i = $end + 1;
        while ($i < $len && $text[$i] !== ',' && $text[$i] !== "\n") { $cell .= $text[$i]; $i++; }
        continue;
      }
      if ($c === ',' || $c === "\n") { $row[] = self::trim($cell); $cell = ''; if ($c === "\n") { $rows[] = $row; $row = []; } $i++; continue; }
      $n = strcspn($text, ",\n", $i);
      $cell .= substr($text, $i, $n);
      $i += $n;
    }
    if ($cell !== '' || $row) { $row[] = self::trim($cell); $rows[] = $row; }
    return array_values(array_filter($rows, function ($r) { return implode('', $r) !== ''; }));
  }
  /** A property as the export writes it in a CSV cell or above a page: relations, files and addresses become links. */
  private static function valueHtml($value, $page, $st) {
    $v = self::trim($value);
    if ($v === '') { return ''; }
    $link = function ($address, $label) use ($page, $st) { $href = self::hrefOf($address, $page, $st); return $href ? '<a href="' . self::escAttr($href) . '">' . self::escText($label) . '</a>' : self::escText($label); };
    if (preg_match(self::re('^https?:\/\/[^\s"<>]+$', 'Di'), $v)) { return $link($v, $v); }
    $related = self::re('(?:^|, )([^\n]+?) \((\S+?\.(?:md|html|csv))\)(?=, |$)', 'D');
    if (preg_match_all($related, $v, $found, PREG_SET_ORDER) && self::trim(preg_replace($related, '', $v)) === '') { return implode(', ', array_map(function ($m) use ($link) { return $link($m[2], $m[1]); }, $found)); }
    $parts = preg_split('/, ?/', $v);
    $files = array_filter($parts, function ($x) use ($page, $st) { $t = self::targetOf($x, $page->dir, $st); return $t && $t[1] !== null; });
    if (count($files) === count($parts)) { return implode(', ', array_map(function ($x) use ($link) { return $link($x, self::baseOf(self::unescapePath($x))); }, $parts)); }
    return str_replace("\n", '<br>', self::escText($v));
  }
  private static function databaseTable($unit, $st) {
    $db = $unit->db;
    if (!$db || !$db['head']) { return ''; }
    $pages = [];
    foreach ($unit->kids as $u) { $pages[$u->title][] = $u; }
    $body = '';
    foreach ($db['rows'] as $cells) {
      $body .= '<tr>';
      foreach ($db['columns'] as $n => $at) {
        $v = $cells[$at] ?? '';
        $own = $n === 0 && !empty($pages[self::clip($v)]) ? array_shift($pages[self::clip($v)]) : null;
        $href = $own ? self::unitHref($own) : null;
        $html = $href ? '<a href="' . self::escAttr($href) . '">' . self::escText($v !== '' ? $v : $own->title) . '</a>' : self::valueHtml($v, $unit, $st);
        $body .= $n === 0 ? "<th scope=\"row\">$html</th>" : "<td>$html</td>";
      }
      $body .= '</tr>';
    }
    $head = implode('', array_map(function ($at) use ($db) { return '<th scope="col">' . self::escText($db['head'][$at]) . '</th>'; }, $db['columns']));
    return "<table><thead><tr>$head</tr></thead>" . ($body !== '' ? "<tbody>$body</tbody>" : '') . '</table>';
  }

  /** A time as Notion writes it ("March 1, 2024 3:04 PM", or a date in digits), in seconds; 0 when it is none. */
  private static function timeOf($value) {
    $v = preg_replace('/^@/', '', self::trim($value));
    $at = null;
    if (preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})(?:[T ]([0-9]{2}):([0-9]{2}))?/', $v, $m)) { $at = [(int) $m[1], (int) $m[2], (int) $m[3], (int) ($m[4] ?? 0), (int) ($m[5] ?? 0)]; } elseif (preg_match('/^([A-Za-z]{3,9}) ([0-9]{1,2}), ([0-9]{4})(?:,? ([0-9]{1,2}):([0-9]{2})(?: ?([AaPp])[Mm])?)?/', $v, $m)) {
      $month = array_search(strtolower($m[1]), self::MONTHS, true);
      $half = strtolower($m[6] ?? '');
      $at = [(int) $m[3], $month === false ? 0 : $month + 1, (int) $m[2], $half === '' ? (int) ($m[4] ?? 0) : ((int) $m[4] % 12) + ($half === 'p' ? 12 : 0), (int) ($m[5] ?? 0)];
    }
    if (!$at || $at[0] < 1970 || $at[0] > 2200 || $at[1] < 1 || $at[1] > 12 || $at[2] < 1 || $at[2] > 31 || $at[3] > 23 || $at[4] > 59) { return 0; }
    return gmmktime($at[3], $at[4], 0, $at[1], $at[2], $at[0]);
  }
  /** The properties of a page: dates and tags for its metadata, and a table of them for its content. $rows is [[name, type, value, html]]. */
  private static function propertiesHtml(array $rows, $page) {
    $out = '';
    foreach ($rows as list($name, $type, $value, $html)) {
      $kind = $type !== '' ? $type : (preg_match(self::CREATED, $name) ? 'created_time' : (preg_match(self::EDITED, $name) ? 'last_edited_time' : (preg_match(self::BY, $name) ? 'created_by' : '')));
      if ($kind === 'created_by' || $kind === 'last_edited_by') { continue; }
      $time = $kind === 'created_time' || $kind === 'last_edited_time' ? self::timeOf($value) : 0;
      if ($time > 0) { $page->meta[$kind === 'created_time' ? 'created' : 'updated'] = $time; continue; }
      if (preg_match('/^tags?$/Di', $name)) { $page->meta['tags'] = array_values(array_unique(array_filter(array_map([self::class, 'trim'], explode(',', $value)), function ($x) { return $x !== ''; }))); }
      if ($html !== '') { $out .= '<tr><th scope="row">' . self::escText($name) . "</th><td>$html</td></tr>"; }
    }
    return $out !== '' ? "<table><tbody>$out</tbody></table>" : '';
  }

  // ---- the export ----

  private static function clip($s) { return self::trim(preg_replace(self::re('\s+'), ' ', $s)); }
  private static function clean($s) {
    $was = mb_substitute_character();
    mb_substitute_character(0xFFFD);
    $s = mb_scrub((string) $s, 'UTF-8');
    mb_substitute_character($was);
    return str_replace(["\r\n", "\r", "\u{85}", "\u{feff}", "\u{e000}", "\u{e001}"], ["\n", "\n", ' ', ' ', '', ''], $s);
  }
  private static function dashed($id) { return substr($id, 0, 8) . '-' . substr($id, 8, 4) . '-' . substr($id, 12, 4) . '-' . substr($id, 16, 4) . '-' . substr($id, 20); }
  private static function hasId($name) { return preg_match(self::ID, $name) === 1; }

  private static function unitAt($path, $st) {
    $base = preg_replace('/(?:_all)?\.[a-z]+$/Di', '', $path);
    if (isset($st->byPath[$base])) { return $st->byPath[$base]; }
    list($title, $id) = self::nameOf(self::baseOf($base));
    $unit = new class {
      public $base = ''; public $dir = ''; public $title = ''; public $id = ''; public $text = ''; public $md = false; public $data = ''; public $all = ''; public $db = null; public $tree = null; public $parent = null; public $kids = []; public $item = null;
      public $shownOn = null; public $shown = false; public $meta = []; public $shift = 0; public $about = ''; public $rank = []; public $links = null; public $tables = []; public $folder = false; public $empty = false;
    };
    $unit->base = $base;
    $unit->dir = self::dirOf($base);
    $unit->title = self::clip($title);
    $unit->id = $id;
    $st->byPath[$base] = $unit;
    if ($id !== '' && !isset($st->byId[$id])) { $st->byId[$id] = $unit; }
    $st->units[] = $unit;
    return $unit;
  }
  /** The page a folder belongs to, or null for one that says nothing about its pages. */
  private static function holderOf($dir, $skip, $st) {
    if ($dir === '' || count(explode('/', $dir)) <= $skip) { return null; }
    if (isset($st->holders[$dir])) { return $st->holders[$dir]; }
    $up = self::dirOf($dir);
    list($title, $id) = self::nameOf(self::baseOf($dir));
    $unit = $st->byPath[$dir] ?? null;
    if (!$unit) {
      foreach ($st->units as $u) {
        if ($u->dir !== $up) { continue; }
        if ($id !== '' ? $u->id === $id : ($u->title === self::clip($title) || self::nameOf(self::baseOf($u->base))[0] === $title)) { $unit = $u; break; }
      }
    }
    // a folder with no page of its own (a teamspace, "Private & Shared") becomes one that lists what is in it
    if (!$unit) { $unit = self::unitAt("$dir.folder", $st); $unit->folder = true; $unit->parent = self::holderOf($up, $skip, $st); }
    $st->holders[$dir] = $unit;
    return $unit;
  }
  /** Exported without folders for subpages: a page is under the first one that has it as a block, a row under its database. */
  private static function findHolders($st) {
    foreach ($st->units as $u) {
      foreach ($u->db ? $u->db['rows'] : [] as $r) {
        $title = self::clip($r[0] ?? '');
        if ($title === '') { continue; }
        foreach ($st->units as $x) { if (!$x->parent && !$x->db && $x !== $u && $x->title === $title && self::isRow($x, $u)) { $x->parent = $u; break; } }
      }
    }
    // from the pages nothing leads to, then, where two lead to each other, from the one that holds more
    $held = [];
    $into = [];
    foreach ($st->units as $u) {
      $held[$u->base] = [];
      foreach (self::blockLinks($u) as $value) { $t = self::targetOf($value, $u->dir, $st); if ($t && $t[0] && $t[0] !== $u && !$t[0]->parent) { $held[$u->base][] = $t[0]; } }
    }
    foreach ($held as $list) { foreach ($list as $kid) { $into[$kid->base] = true; } }
    $starts = array_values(array_filter($st->units, function ($u) { return !$u->parent; }));
    usort($starts, function ($a, $b) use ($held, $into) { return (isset($into[$a->base]) ? 1 : 0) <=> (isset($into[$b->base]) ? 1 : 0) ?: (count($held[$b->base]) <=> count($held[$a->base]) ?: strcmp($a->base, $b->base)); });
    $seen = [];
    foreach ($starts as $start) {
      if (isset($seen[$start->base])) { continue; }
      $seen[$start->base] = true;
      for ($queue = [$start]; $queue;) {
        $u = array_shift($queue);
        foreach (array_merge($held[$u->base], array_filter($st->units, function ($x) use ($u, $seen) { return $x->parent === $u && !isset($seen[$x->base]); })) as $kid) {
          if (isset($seen[$kid->base])) { continue; }
          $seen[$kid->base] = true;
          if (!$kid->parent) { $kid->parent = $u; }
          $queue[] = $kid;
        }
      }
    }
  }
  /** The pages and databases of the export, in a tree: [roots, title], or [error]. */
  private static function readExport(array $texts, array $files, $st) {
    $paths = array_values(array_filter(array_map('strval', array_keys($texts)), function ($p) { return !self::isNoise($p); }));
    usort($paths, 'strcmp');
    $bare = function ($p) { return preg_replace('/(?:_all)?\.[a-z]+$/Di', '', self::baseOf($p)); };
    $named = (bool) array_filter($paths, function ($p) use ($bare) { return self::hasId($bare($p)); });
    foreach ($paths as $p) {
      $index = self::baseOf($p) === 'index.html';
      $isPage = preg_match(self::PAGE, $p) && !$index && ($named ? self::hasId(preg_replace(self::PAGE, '', self::baseOf($p))) : preg_match('/\.html$/Di', $p) && preg_match('/class="page-(?:body|title)"/', $texts[$p]));
      if ($isPage) { $u = self::unitAt($p, $st); if ($u->text === '' || !$u->md) { $u->text = self::clean($texts[$p]); $u->md = preg_match('/\.md$/Di', $p) === 1; } } elseif (preg_match('/\.csv$/Di', $p) && self::hasId($bare($p))) { $u = self::unitAt($p, $st); if (preg_match('/_all\.csv$/Di', $p)) { $u->all = self::clean($texts[$p]); } else { $u->data = self::clean($texts[$p]); } } elseif (!$index) { $st->files[$p] = $files[$p]; }
    }
    if (!$st->units) { return ['error' => 'the file is not a Notion export (' . self::FORMAT . ')']; }

    foreach ($st->units as $u) {
      if ($u->data !== '' || $u->all !== '') {
        // the view that was exported says which columns to show; the other file has every row
        $all = self::readCsv($u->all !== '' ? $u->all : $u->data);
        $head = $all[0] ?? [];
        $view = $u->data !== '' && $u->all !== '' ? (self::readCsv($u->data)[0] ?? []) : $head;
        $columns = array_values(array_unique(array_filter(array_map(function ($name) use ($head) { return array_search($name, $head, true); }, $view), 'is_int')));
        $u->db = ['head' => $head, 'rows' => array_slice($all, 1), 'columns' => $columns ? $columns : array_keys($head)];
      }
      if ($u->text === '') { continue; }
      if ($u->md) {
        if (preg_match(self::re('^\s*#(?:[ \t]+([^\n]*))?(?:\n|$)', 'D'), $u->text, $m)) { $title = self::clip(preg_replace('/\\\\([!-\/:-@[-`{-~])/', '$1', $m[1] ?? '')); if ($title !== '') { $u->title = $title; } $u->text = (string) substr($u->text, strlen($m[0])); }
        continue;
      }
      $u->tree = self::parseHtml($u->text);
      $title = self::find($u->tree, self::classed('page-title'));
      if ($title && self::wordsOf($title, $st) !== '') { $u->title = self::wordsOf($title, $st); }
    }

    // a folder every page is in says nothing about them
    $skip = 0;
    $dirs = [];
    foreach ($st->units as $u) { $dirs[$u->dir] = $u->dir === '' ? [] : explode('/', $u->dir); }
    $one = $st->units[0]->dir === '' ? [] : explode('/', $st->units[0]->dir);
    while (!array_filter($dirs, function ($x) use ($skip, $one) { return count($x) <= $skip || $x[$skip] !== ($one[$skip] ?? null); }) && !isset($st->byPath[implode('/', array_slice($one, 0, $skip + 1))])) { $skip++; }
    foreach ($st->units as $u) { if (!$u->folder) { $u->parent = self::holderOf($u->dir, $skip, $st); } }
    if (!array_filter($st->units, function ($u) { return $u->parent; })) { self::findHolders($st); }

    // order: as a page names the ones under it, or as the rows stand; then as the export's own index has them; then by
    // name, the pages at the top that hold others first
    $index = [];
    foreach ($paths as $p) { if (self::baseOf($p) === 'index.html') { preg_match_all('/id="id::([0-9a-f-]{36})"/', $texts[$p], $m); foreach ($m[1] as $id) { $id = str_replace('-', '', $id); if (!isset($index[$id])) { $index[$id] = count($index); } } } }
    foreach ($st->units as $u) {
      if ($u->parent) { $u->parent->kids[] = $u; }
      foreach (self::allLinks($u) as $value) { $t = self::targetOf($value, $u->dir, $st); if ($t && $t[0] && !isset($u->rank[$t[0]->base])) { $u->rank[$t[0]->base] = count($u->rank); } }
    }
    foreach ($st->units as $u) {
      if (!$u->db) { continue; }
      $titles = [];
      foreach ($u->db['rows'] as $i => $r) { $titles[self::clip($r[0] ?? '')][] = $i; }
      foreach ($u->kids as $k) { if (!empty($titles[$k->title])) { $u->rank[$k->base] = array_shift($titles[$k->title]); } }
    }
    $sorted = function (array $list, $up) use ($index) {
      $keyed = array_map(function ($u) use ($up, $index) { return [$up ? ($up->rank[$u->base] ?? 1000000000) : 1000000000, $index[$u->id] ?? 1000000000, !$up && !$u->kids ? 1 : 0, self::sortKey($u->title), $u->base, $u]; }, array_values($list));
      usort($keyed, function ($x, $y) { return $x[0] <=> $y[0] ?: ($x[1] <=> $y[1] ?: ($x[2] <=> $y[2] ?: (strcmp($x[3], $y[3]) ?: strcmp($x[4], $y[4])))); });
      return array_column($keyed, 5);
    };
    foreach ($st->units as $u) { $u->kids = $sorted($u->kids, $u); }
    $roots = $sorted(array_filter($st->units, function ($u) { return !$u->parent; }), null);

    // a database with no pages under it stands in the page that shows it, and one with nothing in it is left out
    foreach ($st->units as $u) {
      if (!$u->db || $u->text !== '' || $u->kids) { continue; }
      $marked = function ($x) use ($u) { return $u->id !== '' && strpos($x->text, 'id="' . self::dashed($u->id) . '"') !== false; };
      $shows = function ($x) use ($u, $st, $marked) {
        if ($x === $u || $x->text === '' || $x->shownOn) { return false; }
        if ($marked($x)) { return true; }
        foreach (self::allLinks($x) as $value) { $t = self::targetOf($value, $x->dir, $st); if ($t && $t[0] === $u) { return true; } }
        return false;
      };
      $at = $u->parent && $shows($u->parent) ? $u->parent : null;
      if (!$at) { foreach ($st->units as $x) { if ($shows($x)) { $at = $x; break; } } }
      if ($at) { $u->shownOn = $at; if ($marked($at)) { $u->shown = true; } $at->tables[] = $u; } elseif (!$u->db['rows']) { $u->empty = true; }
    }
    $keep = function (array $list) { return array_values(array_filter($list, function ($u) { return !$u->shownOn && !$u->empty; })); };
    foreach ($st->units as $u) { $u->kids = $keep($u->kids); }
    $roots = $keep($roots);
    if (!$roots) { return ['error' => 'the export has no pages to import']; }
    // one page that holds all the others is the front page, and the ones under it are the site's own
    $title = count($roots) === 1 ? $roots[0]->title : '';
    if (count($roots) === 1 && !$roots[0]->db && $roots[0]->kids) { $home = $roots[0]; $roots = array_merge([$home], $home->kids); $home->kids = []; }
    if ($title === '' && $skip > 0) { $own = self::nameOf($one[$skip - 1])[0]; if (!preg_match('/^export-[0-9a-f-]{8,}/i', $own)) { $title = $own; } }
    return ['roots' => $roots, 'title' => $title];
  }
  /** Every address a page links to, as written. */
  private static function allLinks($u) {
    if ($u->links !== null) { return $u->links; }
    $u->links = $u->text !== '' && preg_match_all($u->md ? self::re('\]\((\S+?\.(?:md|csv|html))\)', 'i') : self::re('\shref="([^"<>]*)"', 'i'), $u->text, $m) ? ($u->md ? $m[1] : array_map([self::class, 'decode'], $m[1])) : [];
    return $u->links;
  }
  /** The ones that are a block of their own. */
  private static function blockLinks($u) {
    if (!$u->md) { return preg_match_all(self::re('class="link-to-page"[^<>]*>\s*<a\s[^<>]*?href="([^"<>]*)"', 'i'), $u->text, $m) ? array_map([self::class, 'decode'], $m[1]) : []; }
    $out = [];
    foreach (explode("\n", $u->text) as $line) { if (preg_match(self::re('^\[.*\]\((\S+\.(?:md|csv|html))\)$', 'Dis'), self::trim($line), $m)) { $out[] = $m[1]; } }
    return $out;
  }
  /** Whether a page starts with properties of a database: a row of it. */
  private static function isRow($u, $data) { return ($u->md ? count(self::propertyLines($u, $data)[0]) > 0 : $u->tree !== null && self::find($u->tree, self::classed('properties')) !== null) || count($data->db['head']) < 2; }
  /** The "Name: value" lines a database's row starts with, as [[name, value]], and the text after them. */
  private static function propertyLines($u, $data) {
    $lines = explode("\n", preg_replace(self::re('^\s*\n'), '', $u->text));
    $names = $data && $data->db ? array_slice($data->db['head'], 1) : [];
    $rows = [];
    for ($i = 0; $i < count($lines) && self::trim($lines[$i]) !== ''; $i++) {
      $at = strpos($lines[$i], ': ');
      $name = self::trim($at === false ? preg_replace('/:$/D', '', $lines[$i]) : substr($lines[$i], 0, $at));
      if (in_array($name, $names, true) && !in_array($name, array_column($rows, 0), true)) { $rows[] = [$name, $at === false ? '' : self::trim(substr($lines[$i], $at + 2))]; } elseif ($rows) { $rows[count($rows) - 1][1] .= "\n" . self::trim($lines[$i]); } else { return [[], $u->text]; }
    }
    return [$rows, implode("\n", array_slice($lines, $i))];
  }

  /** A picture's caption is written as its alternative text and again as the paragraph under it: one figure of the two. */
  private static function captioned($root, $st) {
    $out = [];
    $n = count($root->k);
    for ($i = 0; $i < $n; $i++) {
      $k = $root->k[$i];
      $image = $k->n === 'p' && count($k->k) === 1 && $k->k[0]->n === 'img' ? $k->k[0] : null;
      $alt = $image ? self::trim(self::attr($image->a, 'alt')) : '';
      $j = $i + 1;
      while ($j < $n && $root->k[$j]->n === '' && self::trim($root->k[$j]->t) === '') { $j++; }
      if ($alt === '' || $j >= $n || $root->k[$j]->n !== 'p' || self::wordsOf($root->k[$j], $st) !== self::clip(self::unmath($alt, $st))) { $out[] = $k; continue; }
      $figure = self::node('figure', '');
      $caption = self::node('figcaption', '');
      $caption->k = $root->k[$j]->k;
      $figure->k = [$image, $caption];
      $out[] = $figure;
      $i = $j;
    }
    $root->k = $out;
    return $root;
  }
  /** What a page says: its properties, then its text; a database its table; a folder what is in it. */
  private static function pageContent($ctx, $u, $st) {
    $parts = [];
    if ($u->md) {
      list($rows, $rest) = self::propertyLines($u, $u->parent);
      $parts[] = self::propertiesHtml(array_map(function ($r) use ($u, $st) { return [$r[0], '', $r[1], self::valueHtml($r[1], $u, $st)]; }, $rows), $u);
      $parts[] = self::contentHtml(self::captioned(self::parseHtml(self::markdown($ctx, self::readyMarkdown($rest, $st))), $st), $u, $st);
    } elseif ($u->tree) {
      $root = self::find($u->tree, self::named('article')) ?? (self::find($u->tree, self::named('body')) ?? $u->tree);
      $header = self::kid($root, 'header');
      if ($header) {
        $cover = self::find($header, function ($k) { return $k->n === 'img' && self::has($k, 'page-cover-image'); });
        $target = $cover ? self::targetOf(self::attr($cover->a, 'src'), $u->dir, $st) : null;
        $file = $target && $target[1] !== null ? self::fileAt($target[1], $st) : null;
        if ($file) { $u->meta['image'] = $file; }
        $about = self::find($header, self::classed('page-description'));
        if ($about) { $u->about = self::wordsOf($about, $st); array_push($parts, ...self::flow([$about], true, $u, $st)); }
        $table = self::find($header, self::classed('properties'));
        $parts[] = self::propertiesHtml(array_map(function ($tr) use ($u, $st) {
          $name = self::kid($tr, 'th') ?? self::node('th', '');
          $value = self::kid($tr, 'td') ?? self::node('td', '');
          $type = preg_match('/ property-row-([a-z_]+) /', $tr->c, $m) ? $m[1] : '';
          $time = self::find($value, self::named('time'));
          $chips = self::findAll($value, self::classed('selected-value'));
          $said = $time && self::attr($time->a, 'datetime') !== '' ? self::attr($time->a, 'datetime') : ($chips ? implode(',', array_map(function ($k) use ($st) { return self::wordsOf($k, $st); }, $chips)) : self::wordsOf($value, $st));
          return [self::wordsOf($name, $st), $type, $said, in_array($type, ['created_by', 'last_edited_by'], true) ? '' : self::trim(self::cellHtml($value, $u, $st))];
        }, $table ? self::findAll($table, self::named('tr')) : []), $u);
      }
      $body = clone $root;
      $body->k = array_values(array_filter($root->k, function ($k) use ($header) { return $k !== $header; }));
      $parts[] = self::contentHtml($body, $u, $st);
    }
    if ($u->db && !($u->tree && self::find($u->tree, function ($k) { return $k->n === 'table' && self::has($k, 'collection-content'); }))) { $parts[] = self::databaseTable($u, $st); }
    foreach ($u->tables as $table) { if (!$table->shown) { $table->shown = true; array_push($parts, self::titleHtml($table->title), self::databaseTable($table, $st)); } }
    if ($u->folder) {
      $li = '';
      foreach ($u->kids as $k) { $href = self::unitHref($k); if ($href) { $li .= '<li><a href="' . self::escAttr($href) . '">' . self::escText($k->title !== '' ? $k->title : 'Untitled') . '</a></li>'; } }
      if ($li !== '') { $parts[] = "<ul>$li</ul>"; }
    }
    return implode("\n", array_filter($parts, function ($x) { return $x !== ''; }));
  }
  private static function add($u, $parent, $st) {
    if (count($st->work) >= self::MAX_PAGES) { $st->truncated = true; return; }
    $n = count($st->work) + 1;
    $own = self::slugify($u->title);
    if ($own === '') { $own = 'page-' . ($u->id !== '' ? substr($u->id, 0, 8) : $n); }
    $slug0 = $parent ? "{$parent['slug']}/$own" : $own;
    $slug = $slug0;
    for ($i = 2; isset($st->used[$slug]); $i++) { $slug = "$slug0-$i"; }
    $st->used[$slug] = true;
    $place = $parent ? $parent['id'] : '';
    $u->item = ['id' => "item-$n", 'title' => $u->title !== '' ? $u->title : 'Untitled', 'slug' => $slug, 'parent' => $parent ? $parent['id'] : null, 'order' => $st->under[$place] ?? 0, 'indent' => $parent ? $parent['indent'] + 1 : 0, 'content' => '<p></p>', 'metadata' => ['sourceType' => 'notion']];
    self::bump($st->under, $place);
    $st->work[] = $u;
    // past the limit what is nested deeper stands beside it instead
    foreach ($u->kids as $k) { self::add($k, $u->item['indent'] < self::MAX_NESTING ? $u->item : $parent, $st); }
  }

  /** $texts is [path => text] of the pages and databases, $files [path => [entry, inside?]] of everything. */
  public static function convert($ctx, array $texts, array $files, $name) {
    $st = new class {
      public $byPath = []; public $byId = []; public $units = []; public $holders = []; public $files = []; public $taken = []; public $paths = []; public $list = []; public $refused = []; public $math = []; public $display = []; public $comments = 0; public $silent = 0;
      public $links = ['pages' => 0, 'files' => 0, 'unresolved' => 0, 'missingFiles' => 0, 'notion' => 0]; public $used = []; public $under = []; public $work = []; public $truncated = false;
    };
    foreach ($files as $p => $where) { if (!self::isNoise((string) $p) && !isset($texts[$p])) { $st->files[$p] = $where; } }
    $read = self::readExport($texts, $files, $st);
    if (isset($read['error'])) { return $read; }
    foreach ($read['roots'] as $u) { self::add($u, null, $st); }
    $items = [];
    $databases = 0;
    foreach ($st->work as $u) {
      $item = $u->item;
      $content = self::pageContent($ctx, $u, $st);
      if ($content !== '') { $item['content'] = $content; }
      $item['metadata'] += $u->meta;
      $u->tree = null;
      $m = $item['metadata'];
      if (isset($m['updated'], $m['created']) && $m['updated'] < $m['created']) { unset($item['metadata']['updated']); }
      if (isset($m['tags']) && !$m['tags']) { unset($item['metadata']['tags']); }
      if ($u->db) { $databases++; }
      $items[] = $item;
    }
    $file = self::trim(preg_replace('/\.zip$/Di', '', (string) $name));
    $out = ['title' => $read['title'] !== '' ? $read['title'] : (preg_match('/^(?:export-?)?[0-9a-f]{8}-[0-9a-f-]{20,}|^$/Di', $file) ? 'Imported from Notion' : $file), 'items' => $items];
    if ($st->list) { $out['files'] = $st->list; }
    if ($st->work[0]->about !== '') { $out['site'] = ['description' => $st->work[0]->about]; }
    if ($st->truncated) { $out['truncated'] = true; }
    ksort($st->refused, SORT_STRING);
    $out['stats'] = ['pages' => count($items), 'databases' => $databases, 'files' => count($st->list), 'links' => $st->links, 'refused' => $st->refused ?: new \stdClass(), 'unused' => count(array_diff_key($st->files, $st->taken))];
    if ($st->silent) { $out['stats']['withoutAlt'] = $st->silent; }
    if ($st->comments) { $out['stats']['comments'] = $st->comments; }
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

  /** An import counted: [title, kinds: [pages, files], outline, warnings?], or the error. */
  public static function inspectOf($out) {
    if (!is_array($out) || isset($out['error'])) { return $out; }
    $s = $out['stats'];
    $warnings = [];
    if (!empty($out['truncated'])) { $warnings[] = 'only the first ' . self::MAX_PAGES . ' pages are imported'; }
    if (!empty($s['comments'])) { $warnings[] = "people's comments are left out ({$s['comments']})"; }
    foreach ((array) $s['refused'] as $k => $n) { $warnings[] = "files of a type HAX does not take: .$k ($n)"; }
    if ($s['links']['missingFiles']) { $warnings[] = "files the pages use are not in the export ({$s['links']['missingFiles']})"; }
    if (!empty($s['withoutAlt'])) { $warnings[] = "pictures with no description for people who can't see them: add one after the import ({$s['withoutAlt']})"; }
    if ($s['unused']) { $warnings[] = "files no page uses are left out ({$s['unused']})"; }
    if ($s['links']['unresolved']) { $warnings[] = "links to pages that are not in the export become text ({$s['links']['unresolved']})"; }
    if ($s['links']['notion']) { $warnings[] = "links that still go to Notion ({$s['links']['notion']})"; }
    $result = ['title' => $out['title'], 'kinds' => ['pages' => $s['pages'], 'files' => $s['files']], 'outline' => self::outlineOf($out['items'])];
    if ($warnings) { $result['warnings'] = $warnings; }
    return $result;
  }

  /** convert and inspect: read the export, whichever way it is packed, and convert it. */
  private function runImport($ctx, $input) {
    $f = is_array($input['files'] ?? null) && count($input['files']) ? ($input['files'][0] ?? []) : null;
    if ($f === null) { return ['error' => 'a Notion export (.zip) is required']; }
    $texts = [];
    $files = [];
    $isText = function ($p) { return preg_match(self::PAGE, $p) || preg_match('/\.csv$/Di', $p); };
    try {
      $options = ['maxEntries' => self::MAX_ENTRIES];
      $top = array_values(array_filter(array_map('strval', array_keys($ctx->archive->list($f, $options))), function ($p) { return !self::isNoise($p); }));
      // Notion hands people a zip with the export in it as one or more zips; unpacked and zipped again it is one
      $whole = (bool) array_filter($top, $isText);
      $inner = $whole ? [] : array_values(array_filter($top, function ($p) { return preg_match('/\.zip$/Di', $p); }));
      usort($inner, 'strcmp');
      if (count($inner) > self::MAX_PARTS) { return ['error' => 'the file has more than ' . self::MAX_PARTS . ' zips in it']; }
      if (!$inner && !$whole) { return ['error' => 'the file is not a Notion export (' . self::FORMAT . ')']; }
      foreach ($inner ? $inner : [null] as $inside) {
        $source = $inside === null ? $f : ['inside' => $inside] + (is_array($f) ? $f : []);
        foreach ($inside === null ? $top : array_map('strval', array_keys($ctx->archive->list($source, $options))) as $p) { if (!isset($files[$p])) { $files[$p] = $inside === null ? ['entry' => $p] : ['entry' => $p, 'inside' => $inside]; } }
        $texts += $ctx->archive->read($source, $options + ['match' => '\.(?:[mM][dD]|[hH][tT][mM][lL]|[cC][sS][vV])$']);
      }
    } catch (\Throwable $e) { return ['error' => 'the file could not be read: ' . $e->getMessage()]; }
    try { return self::convert($ctx, $texts, $files, (string) ($f['name'] ?? '')); } catch (\Throwable $e) { return ['error' => $e->getMessage()]; }
  }

  /**
   * Implements contract import.platform, operation convert (dispatch: chosen).
   *
   * Turns a Notion export into pages: each page of the workspace with the ones under it, in Notion's order, databases as tables that link to their rows, and callouts, toggles, columns, equations, pictures and videos as HAX elements. People's comments are left out. The files the pages use are listed for core to copy out of the zip.
   *
   * @param object $ctx   Platform context (spec/13); archive->list and archive->read read the zip and the zips in it, contracts->call hands Markdown to core's import.file.
   * @param array  $input ['files' => [[name, data (base64)] | [name, upload, size]]] with one .zip, exported as HTML or as Markdown & CSV.
   * @return array [title, items, files?, site?, truncated?, stats] or [error].
   */
  public function importPlatformConvert($ctx, $input) {
    return $this->runImport($ctx, $input);
  }
  /**
   * Implements contract import.platform, operation inspect.
   *
   * Converts the export the same way convert does and counts what would come over: pages and files, the outline of titles, and what is left out, so a screen can show it before importing. No page content comes back.
   *
   * @param object $ctx   Platform context (spec/13), as for convert.
   * @param array  $input The same input as convert.
   * @return array [title, kinds: [pages, files], outline: [[title, children?]], warnings?] or [error].
   */
  public function importPlatformInspect($ctx, $input) {
    return self::inspectOf($this->runImport($ctx, $input));
  }
}
