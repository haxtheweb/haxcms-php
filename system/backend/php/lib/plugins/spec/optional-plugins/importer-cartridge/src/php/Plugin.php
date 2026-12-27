<?php
// Common Cartridge importer (PHP). Mirrors src/nodejs/index.js.
class ImporterCartridgePlugin {
  // announcements are not imported: dated messages to one class have no place in a site yet; they are counted in
  // stats.skipped.announcement (an announcement entity type is a follow-up)
  const KINDS = ['syllabus', 'page', 'assignment', 'discussion', 'quiz', 'link'];
  const GROUPS = [['assignment', 'Assignments'], ['discussion', 'Discussions'], ['quiz', 'Quizzes'], ['link', 'Links']];
  // QTI question types (Canvas question_type or IMS CC cc_profile) and the HAX question element each becomes
  const QTYPES = [
    'multiple_choice_question' => 'mc', 'cc.multiple_choice.v0p1' => 'mc',
    'multiple_answers_question' => 'ma', 'cc.multiple_response.v0p1' => 'ma',
    'true_false_question' => 'tf', 'cc.true_false.v0p1' => 'tf',
    'short_answer_question' => 'sa', 'cc.fib.v0p1' => 'sa', 'cc.pattern_match.v0p1' => 'sa',
    'numerical_question' => 'num',
    'matching_question' => 'match',
    'fill_in_multiple_blanks_question' => 'fimb',
    'multiple_dropdowns_question' => 'dd',
    'text_only_question' => 'text',
  ];
  const MEDIA = '\\.(png|jpe?g|gif|webp|svg|pdf|mp3|m4a|mp4|webm|vtt|srt|docx?|pptx?|xlsx?|csv|txt)$';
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

  private static function decode($s) {
    return str_replace(['&lt;', '&gt;', '&quot;', '&#39;', '&apos;', '&nbsp;', '&amp;'], ['<', '>', '"', "'", "'", ' ', '&'], (string) ($s ?? ''));
  }
  private static function tag($xml, $name) {
    if (!preg_match('/<' . preg_quote($name, '/') . '(?:\s[^>]*)?>([\s\S]*?)<\/' . preg_quote($name, '/') . '>/', (string) ($xml ?? ''), $m)) { return ''; }
    return trim($m[1]);
  }
  private static function attr($attrs, $name) {
    return preg_match('/(?:^|\s)' . preg_quote($name, '/') . '="([^"]*)"/', $attrs, $m) ? self::decode($m[1]) : '';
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
  private static function text($s) {
    return trim(preg_replace('/\s+/', ' ', self::decode(self::untag((string) ($s ?? '')))));
  }
  private static function body($html) {
    return trim(preg_match('/<body[^>]*>([\s\S]*)<\/body>/i', $html, $m) ? $m[1] : $html);
  }
  private static function slugify($s) {
    return substr(trim(preg_replace('/[^a-z0-9]+/', '-', strtolower((string) $s)), '-'), 0, 80);
  }
  // where a file of the cartridge lives in the new site: files/<path under web_resources>, each segment made safe
  private static function sitePath($p) {
    $parts = [];
    foreach (explode('/', preg_replace('/^web_resources\//', '', (string) $p)) as $x) {
      $x = preg_replace('/^\.+/', '', preg_replace('/[^A-Za-z0-9._-]+/', '-', $x));
      if ($x !== '') { $parts[] = $x; }
    }
    return 'files/' . implode('/', $parts);
  }
  private static function clean($html) {
    return trim(self::cleanHtml(self::body((string) ($html ?? '')), ['script', 'style'], ['html', 'head', 'meta', 'title', 'body'], false));
  }

  // A course's links to itself are tokens in place of a URL, written as $TOKEN$ or %24TOKEN%24:
  //   IMS-CC-FILEBASE/<path>                 a course file (IMS_CC_FILEBASE: an older Canvas spelling, still in exports)
  //   WIKI_REFERENCE/pages/<page>            a page (wiki_content/<page>.html)
  //   CANVAS_OBJECT_REFERENCE/<kind>/<id>    a resource by its identifier (a module has no page of its own)
  //   CANVAS_COURSE_REFERENCE/<place>        a place in the course's navigation
  const TOKEN = '/^(?:\$|%24)(IMS[-_]CC[-_]FILEBASE|WIKI_REFERENCE|CANVAS_OBJECT_REFERENCE|CANVAS_COURSE_REFERENCE)(?:\$|%24)\/([^?#]*)/';
  const MISSING = '#cartridge-missing';

  /**
   * Points a page's links at the new site: a course file at its place under files/, a page or resource at the page
   * made from it. A link that has nowhere to go (a file the export left out, a module, the course's navigation) is
   * unwrapped to its text, an image of a missing file removed, and both counted. Canvas's data-api-* attributes,
   * which hold the old course's API addresses, go.
   *
   * @param string $html   A page's cleaned content.
   * @param array  $where  [media => [path => data], slugs => [resource id => slug], pages => [wiki file => resource id]]
   * @param array  $links  Counts, added to: [pages, files, unresolved, missingFiles].
   * @return string
   */
  private static function relink($html, $where, &$links) {
    $resolve = function ($value) use ($where, &$links) {
      if (!preg_match(self::TOKEN, $value, $m)) { return $value; }
      $token = $m[1];
      $path = rawurldecode($m[2]);
      if (substr($token, -8) === 'FILEBASE') {
        // web_resources/files/<x> is how the canvas_cc gem names web_resources/<x>
        foreach (['web_resources/' . $path, strpos($path, 'files/') === 0 ? 'web_resources/' . substr($path, 6) : ''] as $p) {
          if ($p !== '' && array_key_exists($p, $where['media'])) { $links['files']++; return self::sitePath($p); }
        }
        $links['missingFiles']++;
        return self::MISSING;
      }
      $id = '';
      if ($token === 'WIKI_REFERENCE' && strpos($path, 'pages/') === 0) { $id = $where['pages']['wiki_content/' . preg_replace('/\/$/', '', substr($path, 6)) . '.html'] ?? ''; }
      if ($token === 'CANVAS_OBJECT_REFERENCE') { $id = explode('/', $path)[1] ?? ''; }
      if ($id !== '' && isset($where['slugs'][$id])) { $links['pages']++; return $where['slugs'][$id]; }
      $links['unresolved']++;
      return self::MISSING;
    };
    $html = preg_replace('/\sdata-api-[a-z-]+="[^"]*"/', '', $html);
    $html = preg_replace_callback('/(\s(?:href|src|poster|data)=)"([^"]*)"/', function ($m) use ($resolve) { return $m[1] . '"' . $resolve($m[2]) . '"'; }, $html);
    $html = preg_replace('/<a\b[^>]*\shref="#cartridge-missing"[^>]*>([\s\S]*?)<\/a\s*>/', '$1', $html);
    $html = preg_replace('/<img\b[^>]*\ssrc="#cartridge-missing"[^>]*>/', '', $html);
    return preg_replace('/\s(?:href|src|poster|data)="#cartridge-missing"/', '', $html);
  }

  /** The manifest's resources, in file order: [id, type, href, files, deps]. */
  private static function readResources($manifest) {
    $out = [];
    preg_match_all('/<resource\b([^>]*?)(?:\/>|>([\s\S]*?)<\/resource>)/', $manifest, $mm, PREG_SET_ORDER);
    foreach ($mm as $m) {
      $inner = $m[2] ?? '';
      $files = [];
      preg_match_all('/<file\b([^>]*?)\/?>/', $inner, $ff);
      foreach ($ff[1] as $f) { $h = self::attr($f, 'href'); if ($h !== '') { $files[] = $h; } }
      $deps = [];
      preg_match_all('/<dependency\b([^>]*?)\/?>/', $inner, $dd);
      foreach ($dd[1] as $d) { $h = self::attr($d, 'identifierref'); if ($h !== '') { $deps[] = $h; } }
      $out[] = ['id' => self::attr($m[1], 'identifier'), 'type' => self::attr($m[1], 'type'), 'href' => self::attr($m[1], 'href'), 'files' => $files, 'deps' => $deps];
    }
    return $out;
  }

  /** The organization tree as a flat list in document order: [title, ref, depth]; the untitled root is left out. */
  private static function readOutline($manifest) {
    $org = self::tag($manifest, 'organizations');
    $out = [];
    $depth = 0;
    $open = -1;
    preg_match_all('/<item\b([^>]*?)(\/?)>|<\/item>|<title>([\s\S]*?)<\/title>/', $org, $mm, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
    foreach ($mm as $m) {
      if ($m[0] === '</item>') { $depth--; $open = -1; continue; }
      if ($m[3] !== null) { if ($open >= 0) { $out[$open]['title'] = self::text($m[3]); $open = -1; } continue; }
      $out[] = ['title' => '', 'ref' => self::attr($m[1], 'identifierref'), 'depth' => $depth];
      if ($m[2] === '/') { continue; }
      $open = count($out) - 1;
      $depth++;
    }
    return array_values(array_filter($out, function ($n) { return $n['title'] !== ''; }));
  }

  // ---- Quizzes: QTI 1.2 items become HAX question elements (twin of the helpers in src/nodejs/index.js) ----
  private static function escAttr($s) {
    return str_replace(['&', '"', '<', '>'], ['&amp;', '&quot;', '&lt;', '&gt;'], (string) $s);
  }
  // a number as the shortest text that reads back the same, integers without a decimal point (as JavaScript writes it)
  private static function num($n) {
    $n = $n + 0;
    if (is_float($n) && floor($n) === $n && abs($n) < 1e15) { return (string) (int) $n; }
    return is_int($n) ? (string) $n : json_encode($n);
  }
  // a QTI value as a number, or null when it is empty or not numeric
  private static function toNum($v) {
    $v = trim((string) ($v ?? ''));
    return preg_match('/^[+-]?(\d+\.?\d*|\.\d+)([eE][+-]?\d+)?$/', $v) ? (float) $v : null;
  }
  private static function mattext($xml) {
    return preg_match('/<mattext\b[^>]*>([\s\S]*?)<\/mattext>/', (string) ($xml ?? ''), $m) ? trim(self::decode($m[1])) : '';
  }
  private static function qtiType($item) {
    return preg_match('/<fieldlabel>\s*(question_type|cc_profile)\s*<\/fieldlabel>\s*<fieldentry>([^<]*)<\/fieldentry>/', $item, $m) ? trim($m[2]) : '';
  }
  /** What the item's scoring conditions accept: [pairs => [[respident, value]], gte, lte]; values under <not> left out. */
  private static function qtiCorrect($item) {
    $out = ['pairs' => [], 'gte' => null, 'lte' => null];
    preg_match_all('/<respcondition\b[^>]*>([\s\S]*?)<\/respcondition>/', (string) $item, $conds, PREG_SET_ORDER);
    foreach ($conds as $c) {
      if (!preg_match('/<setvar\b[^>]*>([^<]*)<\/setvar>/', $c[1], $set)) { continue; }
      $score = self::toNum($set[1]);
      if ($score === null || !($score > 0)) { continue; }
      $cv = self::tag($c[1], 'conditionvar');
      $cond = preg_replace('/<not>[\s\S]*?<\/not>/', '', $cv !== '' ? $cv : $c[1]);
      preg_match_all('/<varequal\b([^>]*)>([^<]*)<\/varequal>/', $cond, $vs, PREG_SET_ORDER);
      foreach ($vs as $v) { $out['pairs'][] = ['respident' => self::attr($v[1], 'respident'), 'value' => trim(self::decode($v[2]))]; }
      if ($out['gte'] === null && preg_match('/<vargte\b[^>]*>([^<]*)<\/vargte>/', $cond, $g)) { $out['gte'] = trim(self::decode($g[1])); }
      if ($out['lte'] === null && preg_match('/<varlte\b[^>]*>([^<]*)<\/varlte>/', $cond, $l)) { $out['lte'] = trim(self::decode($l[1])); }
    }
    return $out;
  }
  /** The item's response_lid blocks in order: [ident, label (its own material), choices => [[ident, text]]]. */
  private static function qtiLids($item) {
    preg_match_all('/<response_lid\b([^>]*)>([\s\S]*?)<\/response_lid>/', (string) $item, $ms, PREG_SET_ORDER);
    $out = [];
    foreach ($ms as $m) {
      $own = preg_replace('/<render_choice\b[\s\S]*<\/render_choice>/', '', $m[2], 1);
      preg_match_all('/<response_label\b([^>]*)>([\s\S]*?)<\/response_label>/', $m[2], $ls, PREG_SET_ORDER);
      $choices = [];
      foreach ($ls as $l) { $choices[] = ['ident' => self::attr($l[1], 'ident'), 'text' => self::text(self::mattext($l[2]))]; }
      $out[] = ['ident' => self::attr($m[1], 'ident'), 'label' => self::text(self::mattext(self::tag($own, 'material'))), 'choices' => $choices];
    }
    return $out;
  }
  private static function feedbackOf($item, $ident) {
    return preg_match('/<itemfeedback\b[^>]*ident="' . preg_quote($ident, '/') . '"[^>]*>([\s\S]*?)<\/itemfeedback>/', (string) $item, $m) ? self::clean(self::mattext($m[1])) : '';
  }
  private static function input($value, $correct) {
    return '<input type="checkbox" value="' . self::escAttr($value) . '"' . ($correct ? ' data-correct="true"' : '') . '>';
  }
  /** One QTI item as HAX markup: [html, type] or [html, type, unconverted => true] (the prompt is kept). */
  private static function qtiItem($item) {
    $type = self::qtiType($item);
    $kind = self::QTYPES[$type] ?? '';
    $promptHtml = self::clean(self::mattext(self::tag(self::tag($item, 'presentation'), 'material')));
    $prompt = self::text($promptHtml);
    $keep = ['html' => $promptHtml, 'type' => $type !== '' ? $type : 'unknown', 'unconverted' => true];
    if ($kind === 'text') { return ['html' => $promptHtml, 'type' => $type]; }
    if ($kind === '') { return $keep; }
    $correct = self::qtiCorrect($item);
    $lids = self::qtiLids($item);
    $slots = '';
    if (preg_match('/<(img|video|audio|iframe|table|ul|ol|pre|figure|math|a|object|embed)\b/i', $promptHtml)) { $slots .= '<div slot="content">' . $promptHtml . '</div>'; }
    $good = self::feedbackOf($item, 'correct_fb');
    $bad = self::feedbackOf($item, 'general_incorrect_fb');
    if ($good !== '') { $slots .= '<div slot="feedbackCorrect">' . $good . '</div>'; }
    if ($bad !== '') { $slots .= '<div slot="feedbackIncorrect">' . $bad . '</div>'; }
    $el = function ($tagName, $attrs, $inner) use ($prompt, $slots, $type) {
      return ['html' => '<' . $tagName . ' question="' . self::escAttr($prompt) . '"' . $attrs . '>' . $slots . $inner . '</' . $tagName . '>', 'type' => $type];
    };
    $isRight = function ($lid, $choice) use ($correct) {
      foreach ($correct['pairs'] as $p) { if ($p['respident'] === $lid && $p['value'] === $choice) { return true; } }
      return false;
    };
    if ($kind === 'mc' || $kind === 'ma' || $kind === 'tf') {
      $lid = $lids[0] ?? null;
      if (!$lid || !$lid['choices']) { return $keep; }
      $any = false;
      $inner = '';
      foreach ($lid['choices'] as $c) { $ok = $isRight($lid['ident'], $c['ident']); $any = $any || $ok; $inner .= self::input($c['text'], $ok); }
      if (!$any) { return $keep; }
      return $el($kind === 'tf' ? 'true-false-question' : 'multiple-choice', $kind === 'mc' ? ' single-option' : '', $inner);
    }
    if ($kind === 'sa') {
      $answers = [];
      foreach ($correct['pairs'] as $p) { if ($p['value'] !== '' && !in_array($p['value'], $answers, true)) { $answers[] = $p['value']; } }
      if (!$answers) { return $keep; }
      return $el('short-answer-question', '', implode('', array_map(function ($a) { return self::input($a, true); }, $answers)));
    }
    if ($kind === 'num') {
      $exact = null;
      foreach ($correct['pairs'] as $p) { if (self::toNum($p['value']) !== null) { $exact = $p; break; } }
      $lo = self::toNum($correct['gte']);
      $hi = self::toNum($correct['lte']);
      $tolerance = 0;
      if ($exact !== null) {
        $value = $exact['value'];
        if ($lo !== null && $hi !== null) { $x = self::toNum($exact['value']); $tolerance = max($x - $lo, $hi - $x); }
      } elseif ($lo !== null && $hi !== null) {
        $value = self::num(($lo + $hi) / 2);
        $tolerance = ($hi - $lo) / 2;
      } else { return $keep; }
      return $el('numeric-question', ' tolerance="' . self::num($tolerance) . '" tolerance-type="absolute"', self::input($value, true));
    }
    if ($kind === 'match') {
      $pairs = '';
      foreach ($lids as $lid) {
        $right = null;
        foreach ($lid['choices'] as $c) { if ($isRight($lid['ident'], $c['ident'])) { $right = $c; break; } }
        if ($lid['label'] !== '' && $right) { $pairs .= str_replace(' type="checkbox"', '', self::input($lid['label'], true) . self::input($right['text'], false)); }
      }
      if ($pairs === '') { return $keep; }
      return $el('matching-question', '', $pairs);
    }
    // fill in blanks and dropdowns: [name] in the prompt becomes [a~b] (any of these) or [right|wrong|wrong] (pick one);
    // a blank may hold several words (haxtheweb/issues#3492); whitespace runs become one space, as the element reads them,
    // and an answer holding [ ] | or ~ cannot be written, so its question keeps its prompt
    $statement = $prompt;
    foreach ($lids as $lid) {
      $name = $lid['label'] !== '' ? $lid['label'] : preg_replace('/^response_/', '', $lid['ident']);
      $right = [];
      foreach ($lid['choices'] as $c) { if ($isRight($lid['ident'], $c['ident'])) { $right[] = self::blankText($c['text']); } }
      if (!$right) { return $keep; }
      $words = $right;
      if ($kind === 'dd') {
        $words = [$right[0]];
        foreach ($lid['choices'] as $c) { $t = self::blankText($c['text']); if ($t !== $right[0]) { $words[] = $t; } }
      }
      foreach ($words as $w) { if ($w === '' || preg_match('/[\[\]|~]/', $w)) { return $keep; } }
      if (strpos($statement, '[' . $name . ']') === false) { return $keep; }
      $statement = str_replace('[' . $name . ']', '[' . implode($kind === 'dd' ? '|' : '~', $words) . ']', $statement);
    }
    if (!$lids) { return $keep; }
    return ['html' => '<fill-in-the-blanks question="' . self::escAttr($kind === 'dd' ? 'Choose the right words' : 'Fill in the blanks') . '" statement="' . self::escAttr($statement) . '">' . $slots . '</fill-in-the-blanks>', 'type' => $type];
  }
  /**
   * A blank's answer as fill-in-the-blanks reads it: runs of whitespace as one space, trimmed. Matches
   * JavaScript's \s (ASCII whitespace, Unicode space separators and U+FEFF) so both backends agree.
   */
  private static function blankText($text) {
    $out = preg_replace('/[\s\p{Z}\x{FEFF}]+/u', ' ', (string) $text);
    if ($out === null) { $out = preg_replace('/\s+/', ' ', (string) $text); }
    return trim($out);
  }
  /** A quiz's page: its description, then each item as a question element; what converted. */
  private static function quizPage($qti, $description) {
    $blocks = [];
    $unconverted = [];
    $converted = 0;
    if ($description !== '') { $blocks[] = $description; }
    preg_match_all('/<item\b([^>]*)>([\s\S]*?)<\/item>/', (string) $qti, $ms, PREG_SET_ORDER);
    foreach ($ms as $m) {
      $q = self::qtiItem($m[2]);
      if (!empty($q['unconverted'])) { $unconverted[$q['type']] = ($unconverted[$q['type']] ?? 0) + 1; }
      elseif ($q['type'] !== 'text_only_question') { $converted++; }
      if ($q['html'] !== '') { $blocks[] = $q['html']; }
    }
    $left = array_sum($unconverted);
    if ($left) { $blocks[] = '<p>' . ($left === 1 ? '1 question' : $left . ' questions') . ' could not be made into question elements; ' . ($left === 1 ? 'its prompt is' : 'their prompts are') . ' above.</p>'; }
    return ['content' => implode("\n", $blocks), 'converted' => $converted, 'unconverted' => $unconverted];
  }

  /** One entry per importable resource: [id, kind, title, content, published, position, seq]. */
  private static function classify($resources, $texts) {
    $byId = [];
    foreach ($resources as $r) { $byId[$r['id']] = $r; }
    $entries = [];
    $skipped = ['lti' => 0, 'announcement' => 0];
    foreach ($resources as $seq => $r) {
      $main = $r['href'] !== '' ? $r['href'] : ($r['files'][0] ?? '');
      $e = ['id' => $r['id'], 'kind' => '', 'title' => '', 'content' => '', 'published' => true, 'position' => 0, 'seq' => $seq];
      if (strpos($r['type'], 'imsdt_') === 0) {
        $topic = $texts[$main] ?? '';
        $e['kind'] = 'discussion';
        $e['title'] = self::text(self::tag($topic, 'title'));
        $e['content'] = self::clean(self::decode(self::tag($topic, 'text')));
        foreach ($r['deps'] as $d) {
          $dep = $byId[$d] ?? null;
          $meta = $texts[$dep ? ($dep['href'] !== '' ? $dep['href'] : ($dep['files'][0] ?? '')) : ''] ?? '';
          if (strpos($meta, '<topicMeta') === false) { continue; }
          if (self::tag($meta, 'type') === 'announcement') { $e['kind'] = 'announcement'; }
          $e['position'] = (int) self::tag($meta, 'position');
          $state = self::tag($meta, 'workflow_state');
          if ($state !== '' && $state !== 'active') { $e['published'] = false; }
        }
      } elseif (strpos($r['type'], 'imsqti_') === 0) {
        // Canvas keeps its full question types (matching, numbers, blanks) in non_cc_assessments/<id>.xml.qti and its
        // description in assessment_meta.xml, both in a dependency; the cartridge's own QTI is the fallback
        $depFiles = [];
        foreach ($r['deps'] as $d) {
          $dep = $byId[$d] ?? null;
          if (!$dep) { continue; }
          foreach (array_merge([$dep['href']], $dep['files']) as $f) { if ($f !== '') { $depFiles[] = $f; } }
        }
        $full = null;
        $metaFile = null;
        foreach ($depFiles as $f) {
          if ($full === null && preg_match('/^non_cc_assessments\/.*\.qti$/', $f) && isset($texts[$f])) { $full = $f; }
          if ($metaFile === null && preg_match('/assessment_meta\.xml$/', $f)) { $metaFile = $f; }
        }
        $qti = $texts[$full ?? $main] ?? '';
        $meta = $metaFile !== null ? ($texts[$metaFile] ?? '') : '';
        $e['kind'] = 'quiz';
        $title = self::text(self::tag($meta, 'title'));
        $e['title'] = $title !== '' ? $title : (preg_match('/<assessment\b([^>]*)>/', $qti, $m) ? self::attr($m[1], 'title') : '');
        $page = self::quizPage($qti, self::clean(self::decode(self::tag($meta, 'description'))));
        $e['content'] = $page['content'];
        $e['questions'] = ['converted' => $page['converted'], 'unconverted' => $page['unconverted']];
        if (self::tag($meta, 'available') === 'false') { $e['published'] = false; }
      } elseif (strpos($r['type'], 'imswl_') === 0) {
        $wl = $texts[$main] ?? '';
        $url = preg_match('/<url\b([^>]*)>/', $wl, $m) ? self::attr($m[1], 'href') : '';
        if (!preg_match('/^https?:\/\//', $url)) { continue; }
        $e['kind'] = 'link';
        $title = self::text(self::tag($wl, 'title'));
        $e['title'] = $title !== '' ? $title : $url;
        $e['content'] = '<p><a href="' . str_replace(['&', '"', '<'], ['&amp;', '&quot;', '&lt;'], $url) . '">' . str_replace(['&', '<'], ['&amp;', '&lt;'], $e['title']) . '</a></p>';
      } elseif (strpos($r['type'], 'imsbasiclti_') === 0) {
        $skipped['lti']++;
        continue;
      } else {
        $settings = null;
        $page = preg_match('/\.html?$/i', $main) ? $main : null;
        $isSettings = false;
        foreach ($r['files'] as $f) {
          if (strpos($f, 'course_settings/') === 0) { $isSettings = true; }
          if ($settings === null && substr($f, -24) === '/assignment_settings.xml') { $settings = $f; }
          if ($page === null && preg_match('/\.html?$/i', $f)) { $page = $f; }
        }
        if ($isSettings) { continue; } // Canvas course settings; the syllabus is read on its own
        if ($page === null) { continue; } // a media file, a Canvas meta file, or a dependency of another resource
        $html = $texts[$page] ?? '';
        $e['kind'] = $settings !== null ? 'assignment' : 'page';
        $title = $settings !== null ? self::text(self::tag($texts[$settings] ?? '', 'title')) : '';
        if ($title === '') { $title = preg_replace('/^Assignment: /', '', self::text(self::tag($html, 'title'))); }
        if ($title === '') { $parts = explode('/', $page); $title = preg_replace('/\.html?$/i', '', end($parts)); }
        $e['title'] = $title;
        $e['content'] = self::clean($html);
        if ($settings !== null) {
          $e['position'] = (int) self::tag($texts[$settings] ?? '', 'position');
          $state = self::tag($texts[$settings] ?? '', 'workflow_state');
          if ($state !== '' && $state !== 'published') { $e['published'] = false; }
        } elseif (preg_match('/<meta name="workflow_state" content="unpublished"/', $html)) { $e['published'] = false; }
      }
      if ($e['kind'] === 'announcement') { $skipped['announcement']++; continue; }
      if ($e['title'] === '') { $e['title'] = 'Untitled'; }
      $entries[] = $e;
    }
    return [$entries, $skipped];
  }

  /**
   * Turns the text entries of a cartridge into the import.platform result.
   *
   * @param array  $texts    [path => text] for the manifest and every .xml and .html entry.
   * @param array  $media    [path => size] for the media entries (listed, never read: core copies them from the upload).
   * @param string $name     The uploaded file's name.
   * @param array  $include  The kinds to bring over; empty means all.
   * @return array  [title, items, files?, site, stats] or [error].
   */
  private function convert($texts, $media, $name, $include) {
    $manifest = $texts['imsmanifest.xml'] ?? '';
    if ($manifest === '' || strpos($manifest, '<manifest') === false) { return ['error' => 'the file is not a Common Cartridge (no imsmanifest.xml)']; }
    $want = function ($k) use ($include) { return count($include) === 0 || in_array($k, $include, true); };
    $canvas = false;
    foreach (array_keys($texts) as $k) { if (strpos((string) $k, 'course_settings/') === 0) { $canvas = true; break; } }
    $resources = self::readResources($manifest);
    [$entries, $skipped] = self::classify($resources, $texts);
    $byId = [];
    foreach ($entries as $e) { $byId[$e['id']] = $e; }
    $items = [];
    $slugs = [];
    $counts = [];
    foreach (self::KINDS as $k) { $counts[$k] = 0; }
    $itemSource = [];
    $add = function ($title, $content, $parent, $published, $kind, $source = '') use (&$items, &$slugs, &$counts, &$itemSource) {
      $slug = self::slugify($title);
      if ($slug === '') { $slug = 'page'; }
      if (isset($slugs[$slug])) { $n = 2; while (isset($slugs["$slug-$n"])) { $n++; } $slug = "$slug-$n"; }
      $slugs[$slug] = true;
      $item = ['id' => 'item-' . (count($items) + 1), 'title' => $title, 'slug' => $slug, 'parent' => $parent, 'order' => count($items), 'content' => $content];
      if (!$published) { $item['metadata'] = ['published' => false]; }
      $items[] = $item;
      if ($source !== '') { $itemSource[$item['id']] = $source; }
      if ($kind !== '') { $counts[$kind]++; }
      return $item['id'];
    };
    $syllabus = self::clean($texts['course_settings/syllabus.html'] ?? '');
    if ($syllabus !== '' && $want('syllabus')) { $add('Syllabus', $syllabus, null, true, 'syllabus'); }
    // the outline first: modules become parent pages, their items the pages under them
    $used = [];
    $parents = [];
    foreach (self::readOutline($manifest) as $n) {
      $parent = $n['depth'] > 1 ? ($parents[$n['depth'] - 1] ?? null) : null;
      if ($n['ref'] === '') { $parents[$n['depth']] = $add($n['title'], '', $parent, true, ''); continue; }
      $e = $byId[$n['ref']] ?? null;
      if (!$e || isset($used[$e['id']]) || !$want($e['kind'])) { continue; }
      $used[$e['id']] = true;
      $parents[$n['depth']] = $add($n['title'] !== '' ? $n['title'] : $e['title'], $e['content'], $parent, $e['published'], $e['kind'], $e['id']);
    }
    // then whatever no module holds: pages at the top, the rest under one parent page per kind, in the course's order
    $rest = array_values(array_filter($entries, function ($e) use ($used, $want) { return !isset($used[$e['id']]) && $want($e['kind']); }));
    usort($rest, function ($a, $b) { return ($a['position'] <=> $b['position']) ?: ($a['seq'] <=> $b['seq']); });
    foreach ($rest as $e) { if ($e['kind'] === 'page') { $add($e['title'], $e['content'], null, $e['published'], $e['kind'], $e['id']); } }
    foreach (self::GROUPS as $g) {
      $group = array_values(array_filter($rest, function ($e) use ($g) { return $e['kind'] === $g[0]; }));
      if (!$group) { continue; }
      $parent = $add($g[1], '', null, true, '');
      foreach ($group as $e) { $add($e['title'], $e['content'], $parent, $e['published'], $e['kind'], $e['id']); }
    }
    $converted = 0;
    $unconverted = [];
    foreach ($items as $it) {
      $e = isset($itemSource[$it['id']]) ? ($byId[$itemSource[$it['id']]] ?? null) : null;
      if (!$e || !isset($e['questions'])) { continue; }
      $converted += $e['questions']['converted'];
      foreach ($e['questions']['unconverted'] as $k => $n) { $unconverted[$k] = ($unconverted[$k] ?? 0) + $n; }
    }
    // links last, once every page has its slug
    $bySource = [];
    foreach ($items as $it) { $src = $itemSource[$it['id']] ?? ''; if ($src !== '' && !isset($bySource[$src])) { $bySource[$src] = $it['slug']; } }
    $pages = [];
    foreach ($resources as $r) {
      foreach (array_merge([$r['href']], $r['files']) as $p) { if ($p !== '' && strpos($p, 'wiki_content/') === 0 && !isset($pages[$p])) { $pages[$p] = $r['id']; } }
    }
    $links = ['pages' => 0, 'files' => 0, 'unresolved' => 0, 'missingFiles' => 0];
    $where = ['media' => $media, 'slugs' => $bySource, 'pages' => $pages];
    foreach ($items as $i => $it) { $items[$i]['content'] = self::relink($it['content'], $where, $links); }
    $paths = array_values(array_filter(array_map('strval', array_keys($media)), function ($p) { return strpos($p, 'course_settings/') !== 0; }));
    sort($paths, SORT_STRING);
    $files = [];
    foreach ($paths as $p) { $files[] = ['path' => self::sitePath($p), 'entry' => $p]; }
    $lom = self::tag($manifest, 'lomimscc:title');
    $course = self::text($lom !== '' ? self::tag($lom, 'lomimscc:string') : self::tag(self::tag($manifest, 'lom:title'), 'lom:string'));
    $title = trim(preg_replace('/\.(imscc|zip)$/i', '', (string) $name));
    if ($title === '') { $title = $course !== '' ? $course : 'Imported course'; }
    $out = ['title' => $title, 'items' => $items];
    if ($files) { $out['files'] = $files; }
    if ($course !== '') { $out['site'] = ['description' => $course]; }
    $out['stats'] = ['flavor' => $canvas ? 'canvas' : 'ims', 'version' => self::tag($manifest, 'schemaversion'), 'kinds' => $counts, 'files' => count($files), 'links' => $links, 'questions' => ['converted' => $converted, 'unconverted' => $unconverted ?: new \stdClass()], 'skipped' => $skipped];
    return $out;
  }

  /**
   * Implements contract import.platform, operation convert (dispatch: chosen).
   *
   * Turns a Common Cartridge (.imscc) into pages: the syllabus, the module outline, then pages, assignments, discussions, quizzes and links that no module holds, grouped by kind. Quiz questions become HAX question elements; announcements are counted, not imported. Media goes to files for core to write.
   *
   * @param object $ctx    Platform context (spec/13); archive->read reads its text and archive->list names its media, which core copies from the upload.
   * @param array  $input  [files => [[name, data (base64)]], include? => [kinds]] with one .imscc.
   * @return array  [title, items, files?, site?, stats] or [error].
   */
  public function importPlatformConvert($ctx, $input) {
    return $this->runImport($ctx, $input);
  }

  /**
   * Implements contract import.platform, operation inspect.
   *
   * Converts the cartridge the same way convert does and counts what would come over: pages of each kind, the files, the outline of page titles, and what would be left out, so a screen can show "10 pages, 5 quizzes, 120 files" before importing. No page content and no file data come back.
   *
   * @param object $ctx    Platform context (spec/13), as for convert.
   * @param array  $input  The same input as convert.
   * @return array  [title, kinds => [<kind> => count, files], selectable => [kinds], outline => [[title, children?]], warnings?] or [error].
   */
  public function importPlatformInspect($ctx, $input) {
    return self::inspectOf($this->runImport($ctx, $input));
  }

  /** convert and inspect: unpack the cartridge and convert it. */
  private function runImport($ctx, $input) {
    $f = (is_array($input['files'] ?? null) && count($input['files'])) ? ($input['files'][0] ?? []) : null;
    if ($f === null) { return ['error' => 'a Common Cartridge (.imscc) file is required']; }
    try {
      // the file entry itself goes to ctx->archive ([name, data] or [name, upload]); media is only listed
      $texts = $ctx->archive->read($f, ['match' => '(^imsmanifest\\.xml|\\.xml|\\.qti|\\.html?)$']);
      $media = $ctx->archive->list($f, ['match' => self::MEDIA]);
    } catch (\Throwable $e) { return ['error' => 'the file is not a zip archive']; }
    $asked = is_array($input['include'] ?? null) ? $input['include'] : [];
    $include = array_values(array_filter($asked, function ($k) { return in_array($k, self::KINDS, true); }));
    if ($asked && !$include) { return ['error' => 'include names no kind a cartridge has (' . implode(', ', self::KINDS) . ')']; }
    return $this->convert($texts, $media, (string) ($f['name'] ?? ''), $include);
  }

  // ---- inspect: what convert would bring over, counted, with no page content and no file data ----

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

  /** A converted cartridge counted: [title, kinds => [<kind> => count (those present), files], selectable, outline, warnings?], or the error. */
  private static function inspectOf($out) {
    if (!is_array($out) || isset($out['error'])) { return $out; }
    $s = $out['stats'];
    $kinds = [];
    foreach (self::KINDS as $k) { if (!empty($s['kinds'][$k])) { $kinds[$k] = $s['kinds'][$k]; } }
    $kinds['files'] = $s['files'];
    $warnings = [];
    foreach ((array) ($s['skipped'] ?? []) as $k => $n) { if ($n) { $warnings[] = 'not imported: ' . $k . ' (' . $n . ')'; } }
    foreach ((array) ($s['questions']['unconverted'] ?? []) as $k => $n) { $warnings[] = 'not converted: question type ' . $k . ' (' . $n . ')'; }
    if (!empty($s['links']['unresolved'])) { $warnings[] = 'links with nowhere to go become text (' . $s['links']['unresolved'] . ')'; }
    if (!empty($s['links']['missingFiles'])) { $warnings[] = 'files the course links to are missing (' . $s['links']['missingFiles'] . ')'; }
    // every kind it counts can be left out (input include); files follow the pages
    $selectable = array_values(array_filter(self::KINDS, function ($k) use ($s) { return !empty($s['kinds'][$k]); }));
    $result = ['title' => $out['title'], 'kinds' => $kinds, 'selectable' => $selectable, 'outline' => self::outlineOf($out['items'])];
    if ($warnings) { $result['warnings'] = $warnings; }
    return $result;
  }
}
